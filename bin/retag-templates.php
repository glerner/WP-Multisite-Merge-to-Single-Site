#!/usr/bin/env php
<?php

/**
 * Retags stale wp_template/wp_template_part rows on one SOURCE
 * multisite site to that site's active theme.
 *
 * A row is dormant when its post_name still holds the old
 * "theme//slug" storage format (resolution only matches bare
 * slugs), or when its wp_theme term is not the active stylesheet
 * (or is missing). Pages that resolve to a dormant row render
 * nothing. Retagging the row -- not editing each page -- fixes
 * every page that resolves to that slug at once: post_name becomes
 * the bare slug and the wp_theme term points at the active theme.
 * See src/Migration/TemplateRetagger.php for the exact changes.
 *
 * This is the Mode B repair from docs/template-troubleshooting.md.
 * It cannot fix a stale `template` option (Mode A) -- that is an
 * option update, not a retag -- so the script warns when it finds
 * one instead of silently reporting "no stale rows". That check
 * resolves the theme's `Template:` header against the DEPLOY themes
 * dir (destination.uploads_path's sibling, or --themes=<dir>) --
 * the theme version the merge will serve, not the source's copy.
 *
 * Without --apply the script only prints the plan; every row is
 * annotated so a human can decide:
 *   CONFIRMED PRESENT : a live row (same slug, active term) already
 *                       exists, so retagging creates a duplicate.
 *                       Decide which template should win first, or
 *                       exclude the row with --only.
 *   UNCONFIRMED       : no live row covers that slug, so this row
 *                       becomes the live template for that slug.
 * wp_global_styles rows are reported only -- they are dormant theme
 * customizations, not page templates.
 *
 * Reads and writes go straight to the source database through the
 * configured Connection, so no wp-cli or lando binary is needed.
 * After applying, flush the site's caches (`lando wp cache flush`)
 * so WP re-resolves templates from the updated rows.
 *
 * Usage:
 *   php bin/retag-templates.php --site=<blog_id> [--apply] [--only=<slug,...>] [--themes=<dir>] [--config=<dir>] [--help]
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\Db\Connection;
use MergeMultisite\Db\ConnectionException;
use MergeMultisite\Migration\TemplateContextCollector;
use MergeMultisite\Migration\TemplateRetagger;
use MergeMultisite\Support\CliArguments;
use MergeMultisite\Support\CliUsage;
use MergeMultisite\Support\Logger;

$projectRoot = dirname( __DIR__ );
$args        = new CliArguments( $argv );

if ( $args->has( 'help' ) ) {
	CliUsage::printFileDocblock( __FILE__ );
	exit( 0 );
}

CliUsage::printUsage( __FILE__ );

$logger = new Logger( 'info' );

$siteId = $args->getInt( 'site' );
if ( $siteId === null || $siteId < 1 ) {
	$logger->error( 'Required: --site=<blog_id> of the SOURCE multisite site to retag.' );
	exit( 1 );
}

$configDir = $args->get( 'config', $projectRoot . '/config' );

try {
	$config = ( new ConfigLoader( $configDir ) )->load();
} catch ( ConfigException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$source   = new Connection( $config->source );
$retagger = new TemplateRetagger( $source, $siteId );

try {
	$plan = $retagger->plan();
} catch ( ConnectionException | \RuntimeException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$operations = $plan['operations'];
$active     = $plan['active'];

$logger->info( sprintf( 'Site %d active theme (stylesheet): %s', $siteId, $active ) );

// A `template` option that disagrees with the header-resolved parent
// is Mode A, not something retag can fix -- warn so "no stale rows"
// below is not mistaken for "no issues" (docs/template-troubleshooting.md).
$themesDir      = $args->get( 'themes' );
$collector      = $themesDir !== null
	? new TemplateContextCollector( $themesDir )
	: TemplateContextCollector::fromUploadsPath( $config->destination->uploadsPath );
$templateOption = $retagger->templateOption();
$parent         = $collector->parentThemeFor( $active, $templateOption );
$siteUrl        = $retagger->siteUrl();
$urlArg         = $siteUrl !== '' ? '"' . $siteUrl . '"' : '<site-url>';
if ( ! $collector->styleCssExists( $active ) ) {
	$logger->info(
		sprintf(
			'note: no style.css for "%s" in the deploy themes dir -- `template` option correctness unverifiable.',
			$active
		)
	);
} elseif ( $templateOption !== $active && $templateOption !== $parent ) {
	$logger->warning(
		sprintf(
			'`template` option mismatch: option="%s" but the active theme header resolves parent="%s".',
			$templateOption,
			$parent ?? 'none'
		)
	);
	$logger->warning(
		sprintf(
			'  retag does not fix this -- set the option instead: wp option update template "%s" --url=%s,'
			. ' then wp cache flush --url=%s'
			. ' (docs/template-troubleshooting.md, "### Mode A: stale `template` option").',
			$parent ?? $active,
			$urlArg,
			$urlArg
		)
	);
	if ( $siteId !== 1 ) {
		$logger->warning(
			'  scope: only this subsite\'s own rendering is affected -- its `template` option does not migrate.'
		);
	}
}

if ( $operations === array() ) {
	$logger->info( 'No stale wp_template/wp_template_part rows found.' );
}

foreach ( $operations as $operation ) {
	$logger->info(
		sprintf(
			'post %d "%s" (%s, theme "%s") -> "%s" (theme "%s")',
			$operation['id'],
			$operation['oldName'],
			$operation['postType'],
			$operation['oldTheme'] !== '' ? $operation['oldTheme'] : '(none)',
			$operation['newName'],
			$active
		)
	);
	if ( $operation['activeExists'] ) {
		$logger->info(
			sprintf(
				'  CONFIRMED PRESENT: a live "%s" row already exists -- retagging makes a duplicate slug;'
				. ' pick a winner first ("Picking the winner" in docs/template-troubleshooting.md, "### Mode B"):',
				$operation['slug']
			)
		);
		$logger->info(
			sprintf( '    wp post get %d --field=post_content --url=%s > dormant.html', $operation['id'], $urlArg )
		);
		$logger->info(
			sprintf( '    wp post get %d --field=post_content --url=%s > live.html', $operation['activeId'], $urlArg )
		);
		$logger->info(
			'    sed \'s/<!--/\n<!--/g\' dormant.html > dormant.lines && sed \'s/<!--/\n<!--/g\' live.html > live.lines; diff dormant.lines live.lines'
		);
	} else {
		$logger->info(
			sprintf( '  UNCONFIRMED: no live "%s" row -- this row becomes the live template for that slug.', $operation['slug'] )
		);
	}
	$logger->info(
		sprintf( '  _wp_page_template refs to "%s": %d', $operation['oldId'] !== '' ? $operation['oldId'] : '(none)', $operation['metaRefs'] )
	);
}

foreach ( $plan['dormantGlobalStyles'] as $globalStyles ) {
	if ( $globalStyles['empty'] ) {
		$logger->info(
			sprintf(
				'note: wp_global_styles post %d "%s" is dormant and EMPTY (no customizations) -- nothing to keep.',
				$globalStyles['id'],
				$globalStyles['name']
			)
		);
		continue;
	}
	$logger->info(
		sprintf(
			'note: wp_global_styles post %d "%s" is dormant theme data. Revive by hand only if that theme\'s'
			. ' customizations are wanted (docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme").',
			$globalStyles['id'],
			$globalStyles['name']
		)
	);
	if ( $siteUrl !== '' ) {
		$logger->info(
			sprintf( '  wp post get %d --field=post_content --url="%s"', $globalStyles['id'], $siteUrl )
		);
	}
}

if ( ! $args->has( 'apply' ) ) {
	$logger->info(
		$operations === array()
			? 'Nothing to apply.'
			: sprintf( 'Plan only -- re-run with --apply to retag %d row(s), or --only=<slug-or-postid,...> to apply a subset (docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme").', count( $operations ) )
	);
	exit( 0 );
}

if ( $operations === array() ) {
	exit( 0 );
}

$onlyCsv = $args->get( 'only' );
if ( $onlyCsv !== null ) {
	$wanted     = array_filter( array_map( 'trim', explode( ',', $onlyCsv ) ) );
	$operations = array_values(
		array_filter(
			$operations,
			static fn ( array $operation ) => in_array( $operation['slug'], $wanted, true )
				|| in_array( $operation['oldName'], $wanted, true )
				|| in_array( (string) $operation['id'], $wanted, true )
		)
	);

	if ( $operations === array() ) {
		$logger->error( sprintf( '--only=%s matched none of the planned rows; nothing applied.', $onlyCsv ) );
		exit( 1 );
	}
}

try {
	$retagger->apply( $operations );
} catch ( \Throwable $exception ) {
	$logger->error( sprintf( 'Retag failed, rolled back: %s', $exception->getMessage() ) );
	exit( 1 );
}

$logger->info(
	sprintf(
		'Retagged %d row(s) to theme "%s". Flush the site\'s caches (e.g. `lando wp cache flush --url=<site-url>`) so WP re-resolves templates.'
		. ' Then rewrite leftover "theme":"<old-theme>" attributes in the retagged rows\' post_content'
		. ' -- docs/template-troubleshooting.md, "### Mode B: customizations scoped to an inactive theme".',
		count( $operations ),
		$active
	)
);

exit( 0 );

#!/usr/bin/env php
<?php

/**
 * Read-only template diagnostic for SOURCE multisite sites: dumps the
 * pieces of block-theme resolution that retag-templates.php does not
 * show -- the stylesheet/template options vs the header-resolved
 * parent, every wp_template/wp_template_part row's name and wp_theme
 * term, a content preview, and any wp:pattern / wp:template-part
 * references inside the row.
 *
 * Flags:
 *   OLD-FORMAT -- post_name still holds the whole "theme//slug" ID
 *                 (resolution only matches bare slugs; dormant).
 *   STALE-TERM -- bare post_name whose wp_theme term is not the
 *                 active stylesheet (dormant).
 *   NO-TERM    -- bare post_name with no wp_theme term (dormant).
 * A `template` option that differs from the header-resolved parent
 * is printed as a warning: file lookup follows the option while
 * pattern registration follows the header (leading to an empty footer
 * or header or similar mistakes).
 *
 * Sites with none of these issues are listed as clean at the end.
 * Fixes: docs/template-troubleshooting.md (Modes A and B), then
 * bin/retag-templates.php for dormant rows.
 *
 * Reads go straight to the source database through the configured
 * Connection, so no wp-cli or lando binary is needed.
 *
 * Usage:
 *   php bin/inspect-templates.php [--site=<blog_id>] [--config=<dir>] [--help]
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\SiteSelector;
use MergeMultisite\Migration\TemplateContextCollector;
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

$configDir = $args->get( 'config', $projectRoot . '/config' );

try {
	$config = ( new ConfigLoader( $configDir ) )->load();
} catch ( ConfigException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$source = new Connection( $config->source );
$sites  = ( new SiteSelector( $source ) )->listIncludedSites( $config );

$onlyId = $args->getInt( 'site' );
if ( $onlyId !== null ) {
	$sites = array_values(
		array_filter(
			$sites,
			static fn ( $site ): bool => $site->blogId === $onlyId
		)
	);
	if ( $sites === array() ) {
		$logger->error( sprintf( 'No included site with --site=%d.', $onlyId ) );
		exit( 1 );
	}
}

$collector   = TemplateContextCollector::fromUploadsPath( $config->source->uploadsPath );
$cleanTitles = array();
$issueCount  = 0;

foreach ( $sites as $site ) {
	$posts = $source->siteTable( 'posts', $site->blogId );
	$rel   = $source->siteTable( 'term_relationships', $site->blogId );
	$tax   = $source->siteTable( 'term_taxonomy', $site->blogId );
	$terms = $source->siteTable( 'terms', $site->blogId );

	$rows = $source->fetchAll(
		"SELECT p.ID, p.post_name, p.post_type, p.post_status,
			(SELECT t.name FROM {$rel} r JOIN {$tax} x ON r.term_taxonomy_id=x.term_taxonomy_id
			 JOIN {$terms} t ON x.term_id=t.term_id
			 WHERE r.object_id=p.ID AND x.taxonomy='wp_theme' LIMIT 1) AS theme,
			p.post_content
		 FROM {$posts} p WHERE p.post_type IN ('wp_template','wp_template_part')
		 AND p.post_status NOT IN ('trash','auto-draft')
		 ORDER BY p.post_type, p.post_name"
	);

	$context    = $collector->collect( $source, $site, $rows );
	$stylesheet = $context->stylesheet;
	$issues     = 0;

	$logger->info(
		sprintf(
			'=== site %d "%s": stylesheet=%s, template option=%s, resolved parent=%s ===',
			$site->blogId,
			$site->title,
			$stylesheet !== '' ? $stylesheet : '(missing)',
			$context->templateOption !== '' ? $context->templateOption : '(missing)',
			$context->parentStylesheet ?? 'none'
		)
	);

	if ( $context->templateOption !== ''
		&& $context->templateOption !== $stylesheet
		&& $context->templateOption !== $context->parentStylesheet ) {
		$issues++;
		$logger->warning(
			'  template option mismatch -- part files follow the option while'
			. ' patterns register for the header-resolved parent; split resolution'
			. ' can render parts empty (Mode A)'
		);
	}

	foreach ( $rows as $row ) {
		$slug  = (string) $row['post_name'];
		$theme = $row['theme'] !== null ? (string) $row['theme'] : '';

		$flags       = array();
		$pluginOwned = str_contains( $theme, '/' );
		if ( str_contains( $slug, '//' ) ) {
			$flags[] = 'OLD-FORMAT';
		} elseif ( ! $pluginOwned ) {
			// Plugin-owned rows are not dormant leftovers.
			if ( $theme === '' ) {
				$flags[] = 'NO-TERM';
			} elseif ( $theme !== $stylesheet ) {
				$flags[] = 'STALE-TERM';
			}
		}
		$issues += count( $flags );

		$logger->info(
			sprintf(
				'  #%d %s "%s" theme=%s%s',
				$row['ID'],
				$row['post_type'],
				$slug,
				$theme !== '' ? $theme : '(none)',
				$flags === array() ? '' : '  <<< ' . implode( ', ', $flags )
			)
		);

		$content = (string) $row['post_content'];
		preg_match_all( '/wp:pattern \{"slug":"([^"]+)"\}/', $content, $patternRefs );
		preg_match_all( '/wp:template-part \{"slug":"([^"]+)"/', $content, $partRefs );
		foreach ( array_unique( $patternRefs[1] ) as $ref ) {
			$logger->info( sprintf( '    wp:pattern ref: %s', $ref ) );
		}
		foreach ( array_unique( $partRefs[1] ) as $ref ) {
			$logger->info( sprintf( '    wp:template-part ref: %s', $ref ) );
		}

		$head = substr( trim( $content ), 0, 160 );
		if ( $head !== '' ) {
			$logger->info( '    ' . str_replace( "\n", ' ', $head ) );
		}
	}

	// Dormant wp_global_styles rows are theme customizations, not
	// templates -- informational only (Mode B).
	$dormantStyles = $source->fetchAll(
		sprintf(
			"SELECT ID, post_name FROM %s WHERE post_type = 'wp_global_styles'"
			. ' AND post_name <> :active ORDER BY post_name',
			$posts
		),
		array( 'active' => 'wp-global-styles-' . $stylesheet )
	);
	foreach ( $dormantStyles as $globalStyles ) {
		$logger->info(
			sprintf(
				'  #%d wp_global_styles "%s" -- dormant theme data, not a template (retag does not touch it)',
				$globalStyles['ID'],
				$globalStyles['post_name']
			)
		);
	}

	if ( $issues === 0 ) {
		$cleanTitles[] = sprintf( '%d "%s"', $site->blogId, $site->title );
	} else {
		$issueCount += $issues;
	}
}

if ( $cleanTitles !== array() ) {
	$logger->info( 'No template issues on: ' . implode( ', ', $cleanTitles ) );
}
$logger->info(
	sprintf(
		'%d flagged issue(s). See docs/template-troubleshooting.md for how to fix them (Mode A: option, Mode B: dormant rows).',
		$issueCount
	)
);

exit( 0 );

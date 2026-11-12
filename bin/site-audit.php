#!/usr/bin/env php
<?php

/**
 * Content/plugin-usage audit tool. Scans every page/post of a site (a
 * single subsite, or an entire multisite) and reports every non-core
 * block type and content-affecting plugin footprint in use, so
 * duplicate plugins (e.g. multiple contact-form plugins) can be
 * identified and consolidated. See PLAN.md §8.
 *
 * Usage:
 *   php bin/site-audit.php --site=7 [--help]
 *   php bin/site-audit.php            # bare invocation = --all-sites
 *   php bin/site-audit.php --all-sites
 *   php bin/site-audit.php --post-types=post,page
 *   php bin/site-audit.php --search=cialis,viagra
 *
 * Options:
 *   --site=<blog_id>     Scan only this one subsite.
 *   --all-sites          Scan every non-deleted, included site (the
 *                        default when no --site is given).
 *   --post-types=a,b,c   Restrict to these post types (default: all
 *                        except config.php "audit_excluded_post_types").
 *   --search=a,b,c       Instead of the detector pass, do a plain
 *                        case-insensitive content search for these
 *                        terms across the selected sites and write a
 *                        CSV of matching posts (handy for finding
 *                        spam-hack injections like "cialis").
 *   --config=<dir>       Directory containing config.php etc. Defaults to ../config.
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\ContentAudit\ContentAuditRow;
use MergeMultisite\ContentAudit\Detectors\BlockDetector;
use MergeMultisite\ContentAudit\Detectors\DetectorExtras;
use MergeMultisite\ContentAudit\Detectors\EcommerceDetector;
use MergeMultisite\ContentAudit\Detectors\FormPluginDetector;
use MergeMultisite\ContentAudit\Detectors\GalleryDetector;
use MergeMultisite\ContentAudit\Detectors\NavMenuItemDetector;
use MergeMultisite\ContentAudit\Detectors\NeedsReviewDetector;
use MergeMultisite\ContentAudit\Detectors\PageBuilderDetector;
use MergeMultisite\ContentAudit\Detectors\SeoPluginDetector;
use MergeMultisite\ContentAudit\Detectors\ShortcodeDetector;
use MergeMultisite\ContentAudit\Detectors\VideoEmbedDetector;
use MergeMultisite\ContentAudit\PluginUsageRollup;
use MergeMultisite\ContentAudit\PostScanner;
use MergeMultisite\Db\Connection;
use MergeMultisite\Db\ConnectionException;
use MergeMultisite\Migration\PageTemplateResolver;
use MergeMultisite\Migration\PluginFootprintDetector;
use MergeMultisite\Migration\PluginInventory;
use MergeMultisite\Migration\SiteSelector;
use MergeMultisite\Migration\TemplateContextCollector;
use MergeMultisite\Migration\TemplateInventory;
use MergeMultisite\Migration\TermInventory;
use MergeMultisite\Migration\TermMergeResolver;
use MergeMultisite\Report\ContentAuditReportWriter;
use MergeMultisite\Report\NeedsReviewReportWriter;
use MergeMultisite\Support\CliArguments;
use MergeMultisite\Support\CliUsage;
use MergeMultisite\Support\Logger;

$projectRoot = dirname( __DIR__ );
$args = new CliArguments( $argv );

if ( $args->has( 'help' ) ) {
	CliUsage::printFileDocblock( __FILE__ );
	exit( 0 );
}

CliUsage::printUsage( __FILE__ );

$configDir = $args->get( 'config', $projectRoot . '/config' );
$logger = new Logger( 'info', $projectRoot . '/var/logs/site-audit-' . date( 'Ymd-His' ) . '.log' );

try {
	$config = ( new ConfigLoader( $configDir ) )->load();
} catch ( ConfigException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$source = new Connection( $config->source );

try {
	$source->pdo();
	$siteSelector = new SiteSelector( $source );

	if ( $args->has( 'site' ) ) {
		$blogId = (int) $args->get( 'site' );
		$sites  = array_values(
			array_filter(
				$siteSelector->listAllSites( $config ),
				static fn ( $site ): bool => $site->blogId === $blogId
			)
		);

		if ( $sites === array() ) {
			$logger->error( sprintf( 'No site found with blog_id=%d.', $blogId ) );
			exit( 1 );
		}
	} else {
		// Bare invocation (or --all-sites) scans every non-deleted,
		// included site.
		$sites = $siteSelector->listIncludedSites( $config );
	}
} catch ( ConnectionException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$postTypesOption = $args->get( 'post-types' );
$postTypes = $postTypesOption !== null
	? array_map( 'trim', explode( ',', $postTypesOption ) )
	: array();

$scanner = new PostScanner( array() );

$searchOption = $args->get( 'search' );
if ( $searchOption !== null ) {
	$needles = array_map( 'trim', explode( ',', $searchOption ) );
	$needles = array_values( array_filter( $needles, static fn ( string $n ): bool => $n !== '' ) );

	if ( $needles === array() ) {
		$logger->error( '--search needs at least one term, e.g. --search=cialis,viagra' );
		exit( 1 );
	}

	$logger->info(
		'NOTE: this is a whole-word keyword sweep, not a thorough spam/malware scan -- '
		. 'generic single words can still false-positive on unrelated legitimate content '
		. '(e.g. a very specific/distinctive term is far more reliable than a common word). '
		. 'Treat matches as a starting point for manual review, not a verdict.'
	);
	$logger->info( sprintf( 'Searching %d site(s) for: %s', count( $sites ), implode( ', ', $needles ) ) );

	$hits = $scanner->searchContent( $source, $sites, $needles, $postTypes, $config->auditExcludedPostTypes, $config->excludedPostStatuses );

	$outputPath = $projectRoot . '/var/reports/search-' . date( 'Ymd-His' ) . '.csv';
	if ( ! is_dir( dirname( $outputPath ) ) ) {
		mkdir( dirname( $outputPath ), 0775, true );
	}

	$handle = fopen( $outputPath, 'w' );
	fputcsv( $handle, array( 'blog_id', 'domain', 'post_id', 'post_type', 'post_status', 'post_title', 'slug', 'matched_needle' ), ',', '"', '\\' );

	$domains = array();
	foreach ( $sites as $site ) {
		$domains[ $site->blogId ] = $site->domain;
	}

	foreach ( $hits as $hit ) {
		fputcsv(
			$handle,
			array(
				(string) $hit['blog_id'],
				(string) ( $domains[ $hit['blog_id'] ] ?? '' ),
				(string) $hit['post_id'],
				$hit['post_type'],
				$hit['post_status'],
				$hit['post_title'],
				$hit['post_name'],
				$hit['matched_needle'],
			),
			',',
			'"',
			'\\'
		);
	}

	fclose( $handle );

	$logger->info( sprintf( '%d matching post(s). CSV: %s', count( $hits ), $outputPath ) );
	exit( 0 );
}

// 'detector_extras' (plugin-roles.php) augments the table-driven
// detectors' built-in signature lists, keyed by each detector's
// category(); detectors without signature tables take no extras.
$extrasFor = static fn ( string $category ): array => DetectorExtras::forCategory( $config->detectorExtras, $category );

$shortcodeExtras = $extrasFor( 'shortcodes' );
$extraIgnoredTags = is_array( $shortcodeExtras['ignored_tags'] ?? null ) ? $shortcodeExtras['ignored_tags'] : array();

$detectors = array(
	new BlockDetector(),
	new ShortcodeDetector( array_merge( $config->ignoredShortcodes, array_map( 'strval', $extraIgnoredTags ) ) ),
	new PageBuilderDetector(),
	new FormPluginDetector( $extrasFor( 'form_plugin' ) ),
	new GalleryDetector( $extrasFor( 'gallery' ) ),
	new VideoEmbedDetector(),
	new SeoPluginDetector( $extrasFor( 'seo_plugin' ) ),
	new EcommerceDetector(),
	new NavMenuItemDetector(),
	new NeedsReviewDetector(),
);

// Resolve the cross-site term merge up front so nav-menu findings can
// show "category \"hello\" (#4) -> \"Hello\"" -- what a site's own term
// becomes on the merged destination -- not just a site-local ID.
$termInventory = new TermInventory();
$termMergeTargets = array();
foreach (
	( new TermMergeResolver( $config->mainSite ) )->resolve(
		$termInventory->candidates( $termInventory->collect( $source, $sites ) )
	) as $key => $group
) {
	$termMergeTargets[ $key ] = $group->canonicalLabel;
}

// Per-site template contexts (active theme + parent, template-part
// usage, option/post-derived URLs) so each scanned post can be labeled
// with the template it renders through and whether that template needs
// rebuilding or just retagging after the merge.
$templateInventory = ( new TemplateInventory() )->collect( $source, $sites );
// Theme facts resolve against the deploy themes dir (the theme the
// merge will serve), not the source's deployed copy.
$contextCollector = TemplateContextCollector::fromUploadsPath( $config->destination->uploadsPath );
$templateContexts = array();
foreach ( $sites as $site ) {
	$context = $contextCollector->collect( $source, $site, $templateInventory[ $site->blogId ] ?? array() );
	$templateContexts[ $site->blogId ] = $context;

	if ( $context->templateOption !== ''
		&& $context->templateOption !== $context->stylesheet
		&& $context->templateOption !== $context->parentStylesheet ) {
		$logger->warning(
			sprintf(
				'Site %d `template` option mismatch: option="%s" but the active theme header resolves parent="%s"'
				. ' -- file lookup follows the option while patterns register for the header theme;'
				. ' split resolution can render parts empty.'
				. ' See docs/template-troubleshooting.md, "### Mode A: stale `template` option".',
				$site->blogId,
				$context->templateOption,
				$context->parentStylesheet ?? 'none'
			)
		);
	}
}

$logger->info( sprintf( 'Scanning %d site(s) with %d detector(s)...', count( $sites ), count( $detectors ) ) );

$scanner = new PostScanner( $detectors, $termMergeTargets, new PageTemplateResolver( $templateContexts ) );
$details = $scanner->scanWithDetails( $source, $sites, $postTypes, $config->auditExcludedPostTypes, $config->excludedPostStatuses );
$rows = array_map( static fn ( array $d ): ContentAuditRow => $d['row'], $details );

// Which installed plugins the detected content signals actually map
// to, and which installed plugins left no content footprint at all --
// the summary's "can I uninstall this?" section. Network-active
// plugins count as active on every scanned site.
$inventory = PluginInventory::fromUploadsPath( $config->source->uploadsPath );
// Keyed by blog_id so a plugin that is BOTH network-active and
// site-active on the same blog records that site once, not twice.
$activeBySlug = array();
foreach ( $inventory->networkActiveSlugs( $source ) as $slug ) {
	foreach ( $sites as $site ) {
		$activeBySlug[ $slug ][ $site->blogId ] = $site->blogId;
	}
}
foreach ( $sites as $site ) {
	foreach ( $inventory->activeSlugsForSite( $source, $site->blogId ) as $slug ) {
		$activeBySlug[ $slug ][ $site->blogId ] = $site->blogId;
	}
}
$footprintDetector = new PluginFootprintDetector();
$allBlogIds = array_map( static fn ( $site ): int => $site->blogId, $sites );
$pluginUsage = ( new PluginUsageRollup( $config->pluginRoles ) )->build(
	$rows,
	$inventory->installedSlugs(),
	$activeBySlug,
	static function ( string $slug ) use ( $footprintDetector, $source, $config, $allBlogIds ): array {
		$footprint = $footprintDetector->detect( $source, $config, $slug, $allBlogIds );
		return array(
			'has_data' => $footprint['options'] !== array()
				|| $footprint['postmeta'] !== array()
				|| $footprint['posts'] !== array()
				|| $footprint['tables'] !== array(),
			'summary'  => $footprintDetector->describe( $footprint ),
		);
	}
);

$categories = array_map(
	static fn ( $detector ): string => $detector->category(),
	$detectors
);

$paths = ( new ContentAuditReportWriter() )->write(
	$rows,
	$categories,
	$projectRoot . '/var/reports',
	'site-audit-' . date( 'Ymd-His' ),
	$pluginUsage,
	$config->spreadsheetFormat,
	$details,
	$config->destinationUrl
);

// The "needs review" CSV: only pages carrying a page-builder /
// slideshow / complex-plugin footprint, with original + guessed
// destination URL and raw data dumps for each plugin found.
$needsReviewPath = ( new NeedsReviewReportWriter() )->write(
	$details,
	$config->destinationUrl,
	$projectRoot . '/var/reports',
	'site-audit-needs-review-' . date( 'Ymd-His' )
);

$needsReviewCount = count(
	array_filter(
		$rows,
		static fn ( ContentAuditRow $row ): bool => ( $row->categoryFindings['needs_review'] ?? array() ) !== array()
	)
);

$logger->info( sprintf( 'Scanned %d post(s)/page(s).', count( $rows ) ) );
if ( $paths['csv'] !== null ) {
	$logger->info( sprintf( 'CSV: %s', $paths['csv'] ) );
}
$logger->info( sprintf( 'JSON: %s', $paths['json'] ) );
$logger->info( sprintf( 'Summary: %s', $paths['summary'] ) );
if ( $paths['xlsx'] !== null ) {
	$logger->info( sprintf( 'XLSX: %s', $paths['xlsx'] ) );
} elseif ( $config->spreadsheetFormat !== 'csv' ) {
	$logger->info( 'XLSX skipped: install ext-zip (sudo apt install php8.4-zip php8.4-gd) for spreadsheet output.' );
}
$logger->info( sprintf( '%d page(s) likely needing manual review after migration. CSV: %s', $needsReviewCount, $needsReviewPath ) );

exit( 0 );

#!/usr/bin/env php
<?php

/**
 * Read-only pre-flight integrity checker for a WordPress multisite
 * network, run before `migrate.php`. See PLAN.md §9.
 *
 * Usage:
 *   php bin/multisite-integrity-checker.php [--strict] [--config=/path/to/config/dir] [--help]
 *   php bin/multisite-integrity-checker.php --list-sites
 *   php bin/multisite-integrity-checker.php --list-sites-php > config/sites.php
 *
 * Options:
 *   --strict          Exit non-zero on warnings too, not just errors.
 *   --config          Directory containing config.php/sites.php/etc. Defaults to ../config.
 *   --list-sites      Paste-ready sites.php entries (one multi-line
 *                     array(...) block per site, include/category_name
 *                     included; deleted sites appear too, marked
 *                     'include' => false + 'deleted' => true) to drop
 *                     into config/sites.php.
 *   --list-sites-php  Complete sites.php file (see SitesPhpExporter) --
 *                     preserves any include/category overrides already in
 *                     sites.php, so re-running this after editing it is safe.
 *   --include-deleted Also audit sites WordPress marks as deleted
 *                     (wp_blogs.deleted = 1), so you can see what
 *                     content they still hold before deciding whether
 *                     to un-delete one. They are listed in the report
 *                     like any other site; they are NEVER migrated.
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Audit\AuditFinding;
use MergeMultisite\Audit\AuditRunner;
use MergeMultisite\Audit\Checks\ContactPageDiscoveryCheck;
use MergeMultisite\Audit\Checks\DivergentSiteOptionCheck;
use MergeMultisite\Audit\Checks\MalwareIndicatorCheck;
use MergeMultisite\Audit\Checks\MediaFileCheck;
use MergeMultisite\Audit\Checks\MediaFilenameCheck;
use MergeMultisite\Audit\Checks\MenuWidgetIntegrityCheck;
use MergeMultisite\Audit\Checks\OrphanedMediaFileCheck;
use MergeMultisite\Audit\Checks\OrphanedMetaCheck;
use MergeMultisite\Audit\Checks\OrphanedPostAuthorCheck;
use MergeMultisite\Audit\Checks\OrphanedPostParentCheck;
use MergeMultisite\Audit\Checks\PluginDataCheck;
use MergeMultisite\Audit\Checks\PluginRepoCheck;
use MergeMultisite\Audit\Checks\PluginTableCheck;
use MergeMultisite\Audit\Checks\PodsDetectionCheck;
use MergeMultisite\Audit\Checks\TemplateSlugCollisionCheck;
use MergeMultisite\Audit\Checks\TermCaseCollisionCheck;
use MergeMultisite\Audit\Checks\ThemeResolutionCheck;
use MergeMultisite\Audit\Checks\UserConflictCheck;
use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\Db\Connection;
use MergeMultisite\Db\ConnectionException;
use MergeMultisite\Migration\SiteSelector;
use MergeMultisite\Migration\SitesPhpExporter;
use MergeMultisite\Migration\TermMergeResolver;
use MergeMultisite\Migration\UploadsPathResolver;
use MergeMultisite\Report\AuditReportWriter;
use MergeMultisite\Report\DivergentOptionsReportWriter;
use MergeMultisite\Report\MediaFilenameReportWriter;
use MergeMultisite\Report\MissingMediaCopyScriptWriter;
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
$logger = new Logger( 'info', $projectRoot . '/var/logs/integrity-checker-' . date( 'Ymd-His' ) . '.log' );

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

	if ( $args->has( 'list-sites-php' ) ) {
		// Deliberately prints ONLY the generated PHP (no log lines mixed
		// in), so `... > config/sites.php` produces a valid file.
		echo ( new SitesPhpExporter() )->export( $siteSelector->listAllSites( $config ) );
		exit( 0 );
	}

	if ( $args->has( 'list-sites' ) ) {
		// Paste-ready sites.php entries (one array(...) per site), so
		// they can be dropped straight into config/sites.php. For the
		// complete file (with the <?php header), use --list-sites-php.
		foreach ( ( new SitesPhpExporter() )->exportEntries( $siteSelector->listAllSites( $config ) ) as $entry ) {
			echo '    ' . $entry . ',' . PHP_EOL;
		}
		exit( 0 );
	}

	if ( $args->has( 'include-deleted' ) ) {
		// All sites, deleted ones included. They remain marked
		// deleted/included=false (SitesPhpExporter exports them with
		// 'include' => false + 'deleted' => true); this only affects what
		// the AUDIT looks at, never what the migrator would write.
		$sites = $siteSelector->listAllSites( $config );
		$logger->info( sprintf( 'Running integrity checks against %d site(s), INCLUDING deleted ones.', count( $sites ) ) );
	} else {
		$sites = $siteSelector->listIncludedSites( $config );
		$logger->info( sprintf( 'Running integrity checks against %d included site(s).', count( $sites ) ) );
	}
} catch ( ConnectionException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$checks = array(
	new OrphanedPostAuthorCheck(),
	new OrphanedPostParentCheck(),
	new OrphanedMetaCheck(),
	new UserConflictCheck(),
	new MediaFileCheck(),
	new MediaFilenameCheck(),
	new TermCaseCollisionCheck( new TermMergeResolver( $config->mainSite ) ),
	new TemplateSlugCollisionCheck(),
	new ThemeResolutionCheck(),
	new PluginDataCheck(),
	new PluginRepoCheck(),
	new PluginTableCheck(),
	new PodsDetectionCheck(),
	new MenuWidgetIntegrityCheck(),
	new ContactPageDiscoveryCheck(),
	new MalwareIndicatorCheck(),
	new OrphanedMediaFileCheck(),
	new DivergentSiteOptionCheck(),
);

$runner = new AuditRunner( $checks, $logger );

$findings = $runner->run( $source, $config, $sites );

$baseName = 'integrity-' . date( 'Ymd-His' );

// The divergent-site-options .truncated finding carries the complete
// uncapped map (option => value => site ids) in its context; write it
// into the report's .xlsx workbook (divergent-options tab) so long
// divergent lists are spreadsheet-reviewable -- CSV when ext-zip is
// missing so a spreadsheet always lands.
$divergentXlsxPath = null;
foreach ( $findings as $finding ) {
	if ( $finding->checkName === 'divergent-site-options.truncated' && isset( $finding->context['divergent_options'] ) ) {
		$divergentXlsxPath = ( new DivergentOptionsReportWriter() )->write(
			$finding->context['divergent_options'],
			$projectRoot . '/var/reports',
			$baseName
		);
		$logger->info( sprintf( 'Full divergent-options detail written to %s', $divergentXlsxPath ) );
	}
}

// The media-filename findings ride the SAME workbook: appending a
// "media-filenames" tab keeps the integrity report in one file.
$filenameFindings = array_values(
	array_filter(
		$findings,
		static fn ( AuditFinding $finding ): bool => str_starts_with( $finding->checkName, 'media-filenames.' )
	)
);
if ( $filenameFindings !== array() ) {
	$mediaPath = ( new MediaFilenameReportWriter() )->write(
		$filenameFindings,
		$projectRoot . '/var/reports',
		$baseName,
		$divergentXlsxPath
	);
	$logger->info( sprintf( 'Media-filename rename suggestions written to %s', $mediaPath ) );
}

if ( $config->mediaSearchPaths !== array() ) {
	$copyScript = ( new MissingMediaCopyScriptWriter() )->generate(
		$findings,
		$config->mediaSearchPaths,
		new UploadsPathResolver( $config->source->uploadsPath )
	);
	if ( $copyScript !== null ) {
		$scriptPath = $projectRoot . '/var/reports/copy-missing-media-' . date( 'Ymd-His' ) . '.sh';
		file_put_contents( $scriptPath, $copyScript );
		chmod( $scriptPath, 0750 );
		$logger->info( sprintf( 'Missing-media copy script written to %s (review before running).', $scriptPath ) );
	}
}

$checkDescriptions = array();
foreach ( $checks as $check ) {
	$checkDescriptions[ $check->name() ] = $check->description();
}

$paths = ( new AuditReportWriter() )->write(
	$findings,
	$projectRoot . '/var/reports',
	$baseName,
	$checkDescriptions
);

$errorCount = count( array_filter( $findings, static fn ( AuditFinding $f ): bool => $f->severity === AuditFinding::SEVERITY_ERROR ) );
$warningCount = count( array_filter( $findings, static fn ( AuditFinding $f ): bool => $f->severity === AuditFinding::SEVERITY_WARNING ) );

$logger->info( sprintf( 'Report written to %s and %s', $paths['markdown'], $paths['json'] ) );
$logger->info( sprintf( '%d error(s), %d warning(s).', $errorCount, $warningCount ) );

if ( $errorCount > 0 || ( $args->has( 'strict' ) && $warningCount > 0 ) ) {
	exit( 1 );
}

exit( 0 );

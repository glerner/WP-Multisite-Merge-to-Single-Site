#!/usr/bin/env php
<?php

/**
 * Migration entry point. Runs the implemented phases in dependency
 * order (PLAN.md §5): Users, Terms, Media, Posts/pages/CPTs,
 * Comments (+ commentmeta), Menus (+ widgets), generic Options
 * (+ per-plugin option rules), then URL rewriting + the redirect map
 * (PLAN.md §7.6): source domains in destination content/postmeta/
 * options collapse onto destination_url, and the six redirect-map
 * files are written when `generate_redirect_files` is on.
 *
 * Usage:
 *   php bin/migrate.php [--move-media-only] [--dry-run] [--site=<blog_id>] [--migrate-admin-emails] [--config=<dir>] [--help]
 *
 * Options:
 *   --dry-run          Plan the whole run: resolve every destination
 *                      path and ID, log every planned write and copy,
 *                      but write nothing to the destination DB and
 *                      copy no files. Reports still reflect what WOULD
 *                      happen, so review them before a real run.
 *   --move-media-only  Run only the media phase (PLAN.md §7.2):
 *                      copy/dedupe files and recreate attachment posts,
 *                      without touching users/terms/etc.
 *   --site=<blog_id>   Restrict to one subsite. Default: every included
 *                      (non-deleted) site. Useful for very large
 *                      networks -- run one site at a time.
 *   --migrate-admin-emails  Finalize the destination admin's email:
 *                      writes destination.admin_user_email to that
 *                      account's user_email. Testing runs keep a
 *                      local-only address (e.g. *@*.lndo.site) so real
 *                      inboxes never get dev-site mail; pass this flag
 *                      on the production-final run.
 *   --config=<dir>     Directory containing config.php etc. Defaults to ../config.
 *                      (this script is in <program root>/bin, so <program root>/config
 *                      is the expected location)
 *
 * Idempotency / resume (PLAN.md §10): every migrated row's origin is
 * recorded in the destination's `{prefix}merge_migration_map` table,
 * and the IdMap is prewarmed from it at startup, so re-running (or
 * resuming after an interruption) skips already-migrated rows instead
 * of double-inserting. There is deliberately no separate --resume flag.
 *
 * DDL caveat: the migration-map table is created BEFORE any batch
 * transaction opens (MySQL implicitly commits around DDL, which would
 * otherwise silently commit pending writes and break rollBack()).
 *
 * @package MergeMultisite
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MergeMultisite\Config\ConfigException;
use MergeMultisite\Config\ConfigLoader;
use MergeMultisite\Db\Connection;
use MergeMultisite\Db\ConnectionException;
use MergeMultisite\Destination\AdminAccountUpdater;
use MergeMultisite\Migration\CommentMigrator;
use MergeMultisite\Migration\IdMap;
use MergeMultisite\Migration\MediaMigrator;
use MergeMultisite\Migration\MenuMigrator;
use MergeMultisite\Migration\MigrationTable;
use MergeMultisite\Migration\OptionsMigrator;
use MergeMultisite\Migration\PostMigrator;
use MergeMultisite\Migration\Site;
use MergeMultisite\Migration\SiteSelector;
use MergeMultisite\Migration\TermMigrator;
use MergeMultisite\Migration\UploadsPathResolver;
use MergeMultisite\Migration\UrlRewriteMigrator;
use MergeMultisite\Migration\UserMigrator;
use MergeMultisite\Migration\WidgetMigrator;
use MergeMultisite\Migration\PluginTableMigrator;
use MergeMultisite\Report\MenuOverviewReportWriter;
use MergeMultisite\Report\PostMigrationTodoWriter;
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

$dryRun = $args->has( 'dry-run' );
$mediaOnly = $args->has( 'move-media-only' );

$logPath = $projectRoot . '/var/logs/migrate-' . date( 'Ymd-His' ) . '.log';
$logger = new Logger( 'info', $logPath );

try {
	$config = ( new ConfigLoader( $configDir ) )->load();
} catch ( ConfigException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$source = new Connection( $config->source );
$destination = new Connection( $config->destination );

try {
	$source->pdo();
	$destination->pdo();

	$siteSelector = new SiteSelector( $source );
	if ( $args->has( 'site' ) ) {
		$blogId = (int) $args->get( 'site' );
		$sites = array_values(
			array_filter(
				$siteSelector->listIncludedSites( $config ),
				static fn ( Site $site ): bool => $site->blogId === $blogId
			)
		);
		if ( $sites === array() ) {
			$logger->error( sprintf( 'No included site with blog_id %d found.', $blogId ) );
			exit( 1 );
		}
	} else {
		$sites = $siteSelector->listIncludedSites( $config );
	}

	if ( $sites === array() ) {
		$logger->error( 'No included sites selected -- check config/sites.php.' );
		exit( 1 );
	}
} catch ( ConnectionException $exception ) {
	$logger->error( $exception->getMessage() );
	exit( 1 );
}

$mapTable = new MigrationTable();
$idMap = new IdMap();

try {
	// The map table is DDL: create it before any batch transaction
	// opens (see docblock). Prewarm the IdMap so a re-run/resume skips
	// already-migrated rows.
	if ( ! $dryRun ) {
		$mapTable->ensure( $destination );
	}
	$prewarmed = $mapTable->prewarm( $destination, $idMap );
	if ( $prewarmed > 0 ) {
		$logger->info( sprintf( 'Resuming: %d already-migrated row(s) found in the migration map.', $prewarmed ) );
	}

	$reports = array();

	if ( ! $mediaOnly ) {
		$reports['users'] = ( new UserMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['terms'] = ( new TermMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
	}

	$reports['media'] = ( new MediaMigrator(
		new UploadsPathResolver( $config->source->uploadsPath ),
		$config->destination->uploadsPath
	) )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );

	if ( ! $mediaOnly ) {
		$reports['plugin_tables'] = ( new PluginTableMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['posts'] = ( new PostMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['comments'] = ( new CommentMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['menus'] = ( new MenuMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['widgets'] = ( new WidgetMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['options'] = ( new OptionsMigrator() )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
		$reports['urls'] = ( new UrlRewriteMigrator( $projectRoot . '/var/reports' ) )->migrate( $source, $destination, $config, $sites, $idMap, $mapTable, $dryRun, $logger );
	}

	// --migrate-admin-emails: finalize the destination admin's email
	// for production (see the file docblock). Runs outside the
	// $mediaOnly guard so a media-only finalizing run can do it too.
	if ( $args->has( 'migrate-admin-emails' ) ) {
		$adminEmail = $config->destination->adminUserEmail;
		$adminId    = $config->destination->adminUserId;
		if ( $adminEmail === null || $adminId === null ) {
			$logger->warning( '--migrate-admin-emails needs destination.admin_user_id and destination.admin_user_email set in config.php -- skipped.' );
		} elseif ( filter_var( $adminEmail, FILTER_VALIDATE_EMAIL ) === false ) {
			$logger->error( sprintf( 'destination.admin_user_email "%s" is not a valid email address.', $adminEmail ) );
			exit( 1 );
		} elseif ( $dryRun ) {
			$logger->info( sprintf( '[dry-run] Would set admin user #%d email to %s.', $adminId, $adminEmail ) );
		} else {
			( new AdminAccountUpdater() )->setEmail( $destination, $adminId, $adminEmail );
			$logger->info( sprintf( 'Finalized admin user #%d email -> %s.', $adminId, $adminEmail ) );
		}
	}

	if ( ! $dryRun ) {
		$idMap->save( $projectRoot . '/var/state/idmap-' . date( 'Ymd-His' ) . '.json' );
	}

	// Always write a machine-readable run report (dry-run included, so
	// the plan can be reviewed before committing to a real run).
	$reportDir = $projectRoot . '/var/reports';
	if ( ! is_dir( $reportDir ) ) {
		mkdir( $reportDir, 0775, true );
	}
	$reportPath = $reportDir . '/migrate-' . date( 'Ymd-His' ) . ( $dryRun ? '-dryrun' : '' ) . '.json';
	file_put_contents(
		$reportPath,
		json_encode(
			array(
				'run'      => array(
					'dry_run'    => $dryRun,
					'media_only' => $mediaOnly,
					'sites'      => array_map(
						static fn ( Site $site ): array => array(
							'blog_id' => $site->blogId,
							'domain'  => $site->domain,
						),
						$sites
					),
				),
				'reports'  => $reports,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		)
	);

	// The menus-overview reference (§7.5) is written next to the run
	// report whenever the menu phase ran.
	$overviewPaths = array();
	if ( isset( $reports['menus']['overview'] ) && $reports['menus']['overview'] !== array() ) {
		foreach ( ( new MenuOverviewReportWriter() )->writeAll( $reports['menus']['overview'], $reportDir ) as $name ) {
			$overviewPaths[] = $reportDir . '/' . $name;
		}
	}

	// The post-migration to-do list turns the run's decisions into
	// the destination-side steps the user must still do (§10).
	if ( isset( $reports['options'] ) && ! $mediaOnly ) {
		$reportPaths = array( $reportPath );
		$reportPaths = array_merge( $reportPaths, $overviewPaths );

		// $reports is a per-phase union of report shapes; widening the
		// options report to a general array keeps PHPStan from flagging
		// optional offsets (front_page) on the closed literal key set.
		/** @var array<string, mixed> $optionsReport */
		$optionsReport = $reports['options'];

		( new PostMigrationTodoWriter() )->writeAll(
			array(
				'generated_at'         => date( 'Y-m-d H:i:s' ),
				'destination_admin_url' => rtrim( $config->destinationUrl, '/' ) . '/wp-admin/',
				'login_note'           => 'Log in with the destination admin account you created (the same login as your source admin).',
				'front_page'           => $optionsReport['front_page'] ?? null,
				'active_plugins_union' => $optionsReport['active_plugins_union'],
				'report_paths'         => $reportPaths,
				'log_path'             => $logPath,
			),
			$reportDir
		);
	}

	$logger->info( sprintf( 'Migration run complete%s; report: %s', $dryRun ? ' (dry run)' : '', $reportPath ) );
} catch ( \Throwable $exception ) {
	$logger->error( sprintf( 'Migration aborted: %s', $exception->getMessage() ) );
	foreach ( explode( "\n", $exception->getTraceAsString() ) as $traceLine ) {
		$logger->error( '  ' . $traceLine );
	}
	exit( 1 );
}

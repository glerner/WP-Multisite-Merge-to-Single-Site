<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Integration;

use MergeMultisite\Config\PluginTableRule;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\IdMap;
use MergeMultisite\Migration\MigrationTable;
use MergeMultisite\Migration\PluginInventory;
use MergeMultisite\Migration\PluginTableMigrator;
use MergeMultisite\Migration\Site;
use MergeMultisite\Support\Logger;
use MergeMultisite\Tests\Support\SqliteTestCase;
use MergeMultisite\Tests\Support\WpTestSchema;
use PDO;

/**
 * SQLite-backed tests for PluginTableMigrator: schema intersection,
 * primary-key collision remapping, obvious pointer-column remapping,
 * active/inactive/configured table selection, and dry-run behaviour.
 *
 * @package MergeMultisite
 */
final class PluginTableMigratorTest extends SqliteTestCase {

	private string $pluginsDir = '';

	protected function tearDown(): void {
		if ( $this->pluginsDir !== '' ) {
			$this->removeDirectory( $this->pluginsDir );
			$this->pluginsDir = '';
		}
		parent::tearDown();
	}

	public function testCopiesRowsAndRemapsCollidingPrimaryKeys(): void {
		list( $source, $destination, $pdoSrc, $pdoDst ) = $this->fixture( withCollision: true );

		$report = $this->runMigrator( $source, $destination );

		// wsf_form, wsf_form_meta and wsf_group all belong to ws-form.
		$this->assertSame( 3, $report['tables_copied'] );
		// 2 form rows + 1 meta row + 1 group row.
		$this->assertSame( 4, $report['rows_copied'] );
		$this->assertSame( 1, $report['ids_remapped'] );

		$rows = $pdoDst->query( 'SELECT id, label FROM wp_wsf_form ORDER BY label' )->fetchAll();
		$this->assertCount( 3, $rows ); // 1 pre-existing + 2 copied.

		$byLabel = array();
		foreach ( $rows as $row ) {
			$byLabel[ $row['label'] ] = (int) $row['id'];
		}
		// Source form "alpha" (src id 1) collided with dest id 1 and
		// received a fresh ID; "beta" (src id 2) kept its ID because
		// kept IDs are reserved before collisions are allocated.
		$this->assertSame( 1, $byLabel['one'] );
		$this->assertSame( 3, $byLabel['alpha'] );
		$this->assertSame( 2, $byLabel['beta'] );
	}

	public function testRemapsObviousPointerColumns(): void {
		list( $source, $destination, , $pdoDst ) = $this->fixture( withCollision: true );

		$idMap = new IdMap();
		$idMap->set( 'user', 0, 7, 3 );

		$report = $this->runMigrator( $source, $destination, idMap: $idMap );

		$this->assertSame( 0, count( $report['ambiguous_columns'] ) );

		// wsf_group.form_id pointed at source form id 1, which was
		// remapped on collision -- the pointer must follow the IdMap.
		$group = $pdoDst->query( 'SELECT form_id, user_id FROM wp_wsf_group LIMIT 1' )->fetch();
		$this->assertNotNull( $group );
		$this->assertNotSame( 1, (int) $group['form_id'] );
		// user_id 7 maps to destination user 3.
		$this->assertSame( 3, (int) $group['user_id'] );

		// wsf_form_meta.parent_id follows the *_meta convention.
		$meta = $pdoDst->query( 'SELECT parent_id FROM wp_wsf_form_meta LIMIT 1' )->fetch();
		$this->assertNotNull( $meta );
		$this->assertNotSame( 1, (int) $meta['parent_id'] );
	}

	public function testInactivePluginTablesCopyByDefaultUnlessExcluded(): void {
		$pdoSrc = $this->newSqlitePdo( 'wp_', array( 1, 20 ) );
		$pdoSrc->exec( 'CREATE TABLE wp_20_sib_model_forms (id INTEGER PRIMARY KEY, email TEXT)' );
		$pdoSrc->exec( "INSERT INTO wp_20_sib_model_forms (email) VALUES ('a@example.test')" );

		$source      = $this->sqliteConnection( 'wp_', array( 1, 20 ), '/tmp/uploads', null, $pdoSrc );
		$destination = $this->sqliteConnection( 'wp_', array( 1 ) );
		$pdoDst      = $destination->pdo();
		$pdoDst->exec( 'CREATE TABLE wp_sib_model_forms (id INTEGER PRIMARY KEY, email TEXT)' );

		// Include-by-default: an inactive plugin's table copies even
		// with no active_plugins row and no config entry.
		$report = $this->runMigrator( $source, $destination );
		$this->assertSame( 1, $report['tables_copied'] );
		$this->assertSame( 1, (int) $pdoDst->query( 'SELECT COUNT(*) c FROM wp_sib_model_forms' )->fetch()['c'] );

		// An exclude rule drops it.
		$report = $this->runMigrator(
			source: $source,
			destination: $destination,
			configOverrides: array(
				'plugin_table_rules' => array(
					'mailin' => new PluginTableRule( pluginSlug: 'mailin', mode: PluginTableRule::MODE_EXCLUDE, tables: array( 'sib_*' ) ),
				),
			)
		);
		$this->assertSame( 0, $report['tables_copied'] );
	}

	public function testBuiltInExcludedTablesNeverCopy(): void {
		$pdoSrc = $this->newSqlitePdo( 'wp_', array( 1, 20 ) );
		$pdoSrc->exec( 'CREATE TABLE wp_20_actionscheduler_actions (action_id INTEGER PRIMARY KEY, hook TEXT)' );
		$pdoSrc->exec( "INSERT INTO wp_20_actionscheduler_actions (hook) VALUES ('a'),('b')" );
		$pdoSrc->exec( 'CREATE TABLE wp_20_actionscheduler_logs (log_id INTEGER PRIMARY KEY, message TEXT)' );
		$pdoSrc->exec( "INSERT INTO wp_20_actionscheduler_logs (message) VALUES ('x')" );
		$pdoSrc->exec( 'CREATE TABLE wp_20_actionscheduler_claims (claim_id INTEGER PRIMARY KEY)' );

		$source      = $this->sqliteConnection( 'wp_', array( 1, 20 ), '/tmp/uploads', null, $pdoSrc );
		$destination = $this->sqliteConnection( 'wp_', array( 1 ) );
		$pdoDst      = $destination->pdo();
		$pdoDst->exec( 'CREATE TABLE wp_actionscheduler_actions (action_id INTEGER PRIMARY KEY, hook TEXT)' );
		$pdoDst->exec( 'CREATE TABLE wp_actionscheduler_logs (log_id INTEGER PRIMARY KEY, message TEXT)' );
		$pdoDst->exec( 'CREATE TABLE wp_actionscheduler_claims (claim_id INTEGER PRIMARY KEY)' );

		$report = $this->runMigrator( $source, $destination );

		// Pending actions migrate; logs and worker claims are
		// built-in excludes.
		$this->assertSame( 1, $report['tables_copied'] );
		$this->assertSame( 2, $report['rows_copied'] );
	}

	public function testDryRunCountsWithoutWriting(): void {
		list( $source, $destination, , $pdoDst ) = $this->fixture();

		$report = $this->runMigrator( $source, $destination, dryRun: true );

		$this->assertSame( 4, $report['rows_copied'] );
		$this->assertSame( 0, (int) $pdoDst->query( 'SELECT COUNT(*) c FROM wp_wsf_form' )->fetch()['c'] );
	}

	public function testMissingDestinationTableIsCreatedFromSourceSchema(): void {
		list( $source, $destination, , $pdoDst ) = $this->fixture();
		// Drop the destination table to simulate an inactive/uninstalled plugin.
		$pdoDst->exec( 'DROP TABLE wp_wsf_form' );

		$report = $this->runMigrator( $source, $destination );

		// All 3 tables copy because wp_wsf_form is created from source schema.
		$this->assertSame( 3, $report['tables_copied'] );
		$this->assertSame( 4, $report['rows_copied'] );
		$this->assertSame( 2, (int) $pdoDst->query( 'SELECT COUNT(*) c FROM wp_wsf_form' )->fetch()['c'] );
		$this->assertNotSame( array(), $report['warnings'] );
	}

	public function testNonNumericPrimaryKeyCollisionIsSkippedNotFatal(): void {
		list( $source, $destination, $pdoSrc, $pdoDst ) = $this->fixture();
		// Wordfence-style config table: string primary key that cannot
		// be renumbered. A colliding key must be skipped, not crash.
		$pdoSrc->exec( 'CREATE TABLE wp_20_wfconfig (name TEXT PRIMARY KEY, val TEXT)' );
		$pdoSrc->exec( "INSERT INTO wp_20_wfconfig (name, val) VALUES ('kept_key', 'x'), ('dup_key', 'y')" );
		$pdoDst->exec( 'CREATE TABLE wp_wfconfig (name TEXT PRIMARY KEY, val TEXT)' );
		$pdoDst->exec( "INSERT INTO wp_wfconfig (name, val) VALUES ('dup_key', 'existing')" );

		$report = $this->runMigrator( $source, $destination );

		$this->assertSame( 1, $report['rows_skipped'] );
		$this->assertSame(
			array(
				array( 'dup_key', 'existing' ),
				array( 'kept_key', 'x' ),
			),
			$pdoDst->query( 'SELECT name, val FROM wp_wfconfig ORDER BY name' )->fetchAll( PDO::FETCH_NUM )
		);
		$this->assertNotSame( array(), $report['warnings'] );
	}

	/**
	 * Build source + destination fixtures. Source site 20 has ws-form
	 * tables; site 20's active_plugins activates ws-form. Destination
	 * (single site, blog 1) already has the plugin's tables, including
	 * one pre-existing wsf_form row with id 1 when $withCollision.
	 *
	 * @return array{0: Connection, 1: Connection, 2: PDO, 3: PDO}
	 */
	private function fixture( bool $withCollision = false ): array {
		$pdoSrc = $this->newSqlitePdo( 'wp_', array( 1, 20 ) );
		$pdoSrc->exec( 'CREATE TABLE wp_20_wsf_form (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER)' );
		$pdoSrc->exec( "INSERT INTO wp_20_wsf_form (id, label, user_id) VALUES (1, 'alpha', 7), (2, 'beta', 8)" );
		$pdoSrc->exec( 'CREATE TABLE wp_20_wsf_form_meta (id INTEGER PRIMARY KEY, parent_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		$pdoSrc->exec( "INSERT INTO wp_20_wsf_form_meta (parent_id, meta_key, meta_value) VALUES (1, 'k', 'v')" );
		$pdoSrc->exec( 'CREATE TABLE wp_20_wsf_group (id INTEGER PRIMARY KEY, form_id INTEGER, user_id INTEGER)' );
		$pdoSrc->exec( 'INSERT INTO wp_20_wsf_group (form_id, user_id) VALUES (1, 7)' );
		WpTestSchema::insertOption(
			$pdoSrc,
			'wp_20_options',
			array(
				'option_name'  => 'active_plugins',
				'option_value' => serialize( array( 'ws-form/ws-form.php' => 1 ) ),
			)
		);

		$source = $this->sqliteConnection( 'wp_', array( 1, 20 ), '/tmp/uploads', null, $pdoSrc );

		$destination = $this->sqliteConnection( 'wp_', array( 1 ) );
		$pdoDst      = $destination->pdo();
		$pdoDst->exec( 'CREATE TABLE wp_wsf_form (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER)' );
		$pdoDst->exec( 'CREATE TABLE wp_wsf_form_meta (id INTEGER PRIMARY KEY, parent_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		$pdoDst->exec( 'CREATE TABLE wp_wsf_group (id INTEGER PRIMARY KEY, form_id INTEGER, user_id INTEGER)' );
		if ( $withCollision ) {
			$pdoDst->exec( "INSERT INTO wp_wsf_form (id, label, user_id) VALUES (1, 'one', 1)" );
		}

		return array( $source, $destination, $pdoSrc, $pdoDst );
	}

	/**
	 * Run the migrator against the fixture.
	 *
	 * @param array<string, mixed> $configOverrides
	 * @return array<string, mixed>
	 */
	private function runMigrator(
		Connection $source,
		Connection $destination,
		?IdMap $idMap = null,
		bool $dryRun = false,
		array $configOverrides = array()
	): array {
		$idMap ??= new IdMap();
		$mapTable = new MigrationTable();
		$mapTable->ensure( $destination );

		$sites = array(
			new Site( blogId: 20, domain: 'twenty.test', path: '/', title: 'Twenty', deleted: false, included: true ),
		);

		return ( new PluginTableMigrator( $this->fakePluginInventory() ) )->migrate(
			$source,
			$destination,
			$this->testConfig( overrides: $configOverrides ),
			$sites,
			$idMap,
			$mapTable,
			$dryRun,
			new Logger( 'error' )
		);
	}

	/**
	 * A PluginInventory backed by a temp plugins dir containing a
	 * fake ws-form plugin that declares its `wsf_` table prefix the
	 * way real plugins do via `$wpdb->prefix`.
	 */
	private function fakePluginInventory(): PluginInventory {
		if ( $this->pluginsDir === '' ) {
			$this->pluginsDir = sys_get_temp_dir() . '/mm-ptm-' . uniqid();
			$dir              = $this->pluginsDir . '/ws-form';
			mkdir( $dir, 0755, true );
			file_put_contents(
				$dir . '/ws-form.php',
				"<?php\n/**\n * Plugin Name: WS Form\n */\n\$table = \$wpdb->prefix . 'wsf_';\n"
			);
		}

		return new PluginInventory( $this->pluginsDir, '' );
	}
}

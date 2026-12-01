<?php

declare(strict_types=1);

namespace MergeMultisite\Tests\Integration;

use MergeMultisite\Audit\Checks\PluginTableCheck;
use MergeMultisite\Config\PluginTableRule;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\PluginInventory;
use MergeMultisite\Migration\PluginTableInventory;
use MergeMultisite\Migration\Site;
use MergeMultisite\Tests\Support\SqliteTestCase;
use MergeMultisite\Tests\Support\WpTestSchema;
use PDO;

/**
 * SQLite-backed tests for PluginTableCheck: custom-table enumeration,
 * plugin attribution, and the active/inactive/unattributed/configured
 * classification that drives the plugin-tables.php suggestions.
 *
 * @package MergeMultisite
 */
final class PluginTableCheckTest extends SqliteTestCase {

	private string $pluginsDir = '';

	protected function tearDown(): void {
		if ( $this->pluginsDir !== '' ) {
			$this->removeDirectory( $this->pluginsDir );
			$this->pluginsDir = '';
		}
		parent::tearDown();
	}

	public function testClassifiesActiveInactiveUnattributedAndConfiguredTables(): void {
		$pdo = $this->newSqlitePdo( 'wp_', array( 1, 20 ) );

		// Site 20 custom tables.
		$pdo->exec( 'CREATE TABLE wp_20_wsf_form (id INTEGER PRIMARY KEY, label TEXT)' );
		$pdo->exec( "INSERT INTO wp_20_wsf_form (label) VALUES ('one'),('two')" );
		$pdo->exec( 'CREATE TABLE wp_20_redirection_items (id INTEGER PRIMARY KEY, url TEXT)' );
		$pdo->exec( 'CREATE TABLE wp_20_sib_model_forms (id INTEGER PRIMARY KEY)' );
		$pdo->exec( 'CREATE TABLE wp_20_mystery_cache (id INTEGER PRIMARY KEY)' );
		// Site 1 custom table (bare prefix).
		$pdo->exec( 'CREATE TABLE wp_legacy_import (id INTEGER PRIMARY KEY)' );

		// active_plugins on site 20: ws-form + redirection only.
		WpTestSchema::insertOption(
			$pdo,
			'wp_20_options',
			array(
				'option_name'  => 'active_plugins',
				'option_value' => serialize(
					array(
						'ws-form/ws-form.php'     => 1,
						'redirection/redirection.php' => 1,
					)
				),
			)
		);

		$source = $this->sqliteConnection( 'wp_', array( 1, 20 ), '/tmp/uploads', null, $pdo );
		$sites  = array(
			new Site( blogId: 1, domain: 'one.test', path: '/', title: 'One', deleted: false, included: true ),
			new Site( blogId: 20, domain: 'twenty.test', path: '/', title: 'Twenty', deleted: false, included: true ),
		);

		$config = $this->testConfig(
			overrides: array(
				'plugin_table_rules' => array(
					'misc'    => new PluginTableRule( pluginSlug: 'misc', tables: array( 'mystery_*', 'legacy_*' ) ),
					'mailin'  => new PluginTableRule( pluginSlug: 'mailin', mode: PluginTableRule::MODE_EXCLUDE, tables: array( 'sib_*' ) ),
				),
			)
		);

		$check    = new PluginTableCheck( $this->fakePluginInventory(), new PluginTableInventory() );
		$findings = $check->run( $source, $config, $sites );

		$byName = array();
		foreach ( $findings as $finding ) {
			$byName[ $finding->checkName ] = $finding;
		}

		$this->assertArrayHasKey( 'plugin-tables.inventory', $byName );
		$this->assertArrayHasKey( 'plugin-tables.configured', $byName );
		// mailin is configured-exclude and mystery/legacy are
		// configured-include, so nothing should be "inactive" or
		// "unattributed" here.
		$this->assertArrayNotHasKey( 'plugin-tables.inactive-plugin-tables', $byName );
		$this->assertArrayNotHasKey( 'plugin-tables.unattributed', $byName );

		$inventoryRows = $byName['plugin-tables.inventory']->context['rows'];
		$byTable       = array();
		foreach ( $inventoryRows as $row ) {
			$byTable[ $row['blog_id'] . ':' . $row['table'] ] = $row;
		}

		$this->assertSame( 'active', $byTable['20:wsf_form']['status'] );
		$this->assertSame( 'active', $byTable['20:redirection_items']['status'] );
		$this->assertSame( 'configured-exclude', $byTable['20:sib_model_forms']['status'] );
		$this->assertSame( 'configured-include', $byTable['20:mystery_cache']['status'] );
		$this->assertSame( 'configured-include', $byTable['1:legacy_import']['status'] );
		// Core tables never appear.
		$this->assertArrayNotHasKey( '20:options', $byTable );
		$this->assertArrayNotHasKey( '1:posts', $byTable );
		// Row counts are exact on SQLite.
		$this->assertSame( 2, $byTable['20:wsf_form']['rows'] );
	}

	public function testInactivePluginTablesProducePasteReadyConfigSuggestion(): void {
		$pdo = $this->newSqlitePdo( 'wp_', array( 1, 20 ) );
		$pdo->exec( 'CREATE TABLE wp_20_sib_model_forms (id INTEGER PRIMARY KEY)' );
		$pdo->exec( 'CREATE TABLE wp_20_orphan_data (id INTEGER PRIMARY KEY)' );

		// active_plugins on site 20: ws-form only; mailin installed but inactive.
		WpTestSchema::insertOption(
			$pdo,
			'wp_20_options',
			array(
				'option_name'  => 'active_plugins',
				'option_value' => serialize( array( 'ws-form/ws-form.php' => 1 ) ),
			)
		);

		$source = $this->sqliteConnection( 'wp_', array( 1, 20 ), '/tmp/uploads', null, $pdo );
		$sites  = array(
			new Site( blogId: 20, domain: 'twenty.test', path: '/', title: 'Twenty', deleted: false, included: true ),
		);

		$check    = new PluginTableCheck( $this->fakePluginInventory(), new PluginTableInventory() );
		$findings = $check->run( $source, $this->testConfig(), $sites );

		$byName = array();
		foreach ( $findings as $finding ) {
			$byName[ $finding->checkName ] = $finding;
		}

		$this->assertArrayHasKey( 'plugin-tables.inactive-plugin-tables', $byName );
		$this->assertArrayHasKey( 'plugin-tables.unattributed', $byName );

		$inactive = $byName['plugin-tables.inactive-plugin-tables'];
		$this->assertStringContainsString( "'mailin'", $inactive->message );
		$this->assertStringContainsString( 'sib_model_forms', $inactive->message );
		$this->assertStringContainsString( 'WILL be copied', $inactive->message );
		$this->assertStringContainsString( "'mode'   => 'exclude'", $inactive->message );

		$unattributed = $byName['plugin-tables.unattributed'];
		$this->assertStringContainsString( 'orphan_data', $unattributed->message );
		$this->assertStringNotContainsString( 'sib_model_forms', $unattributed->message );
	}

	public function testPluginTableInventorySkipsCoreAndForeignBlogTables(): void {
		$pdo = $this->newSqlitePdo( 'wp3_', array( 1, 20, 58 ) );
		// Blog-1-scoped scan must not pick up other blogs' tables.
		$inventory = new PluginTableInventory();
		$source    = $this->sqliteConnection( 'wp3_', array( 1, 20, 58 ), '/tmp/uploads', null, $pdo );

		$blog1Tables = $inventory->customTablesForBlog( $source, 1 );
		$names       = array_column( $blog1Tables, 'base' );

		$this->assertNotContains( 'posts', $names );
		$this->assertNotContains( 'users', $names );
		// wp3_20_* / wp3_58_* tables must not leak into blog 1's list.
		foreach ( $names as $name ) {
			$this->assertDoesNotMatchRegularExpression( '/^\d+_/', $name );
		}

		$blog20Tables = $inventory->customTablesForBlog( $source, 20 );
		$this->assertSame( array(), $blog20Tables );
	}

	/**
	 * Declared `$wpdb->prefix` literals per fake plugin, mirroring how
	 * real plugins name their tables (ws-form -> wsf_form, mailin ->
	 * sib_model_forms).
	 */
	private const PLUGIN_TABLE_NAMES = array(
		'ws-form'      => 'wsf_form',
		'redirection'  => 'redirection_items',
		'mailin'       => 'sib_model_forms',
		'wpforms-lite' => 'wpforms_logs',
	);

	/**
	 * A PluginInventory backed by a temp plugins dir containing
	 * fake plugin headers AND `$wpdb->prefix` table declarations.
	 */
	private function fakePluginInventory(): PluginInventory {
		$this->pluginsDir = sys_get_temp_dir() . '/mm-plugin-tables-' . uniqid();

		foreach ( self::PLUGIN_TABLE_NAMES as $slug => $tableName ) {
			$dir = $this->pluginsDir . '/' . $slug;
			mkdir( $dir, 0755, true );
			file_put_contents(
				$dir . '/' . $slug . '.php',
				"<?php\n/**\n * Plugin Name: " . ucfirst( $slug ) . "\n */\n"
			);
			// A second file plays the role of the plugin's activator,
			// where table names are usually declared.
			file_put_contents(
				$dir . '/activator.php',
				"<?php\n\$table = \$wpdb->prefix . '" . $tableName . "';\n"
			);
		}

		return new PluginInventory( $this->pluginsDir );
	}
}

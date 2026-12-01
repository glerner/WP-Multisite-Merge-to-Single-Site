<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Config\PluginTableRule;
use MergeMultisite\Db\Connection;
use MergeMultisite\Support\Logger;

/**
 * Generic plugin-table migrator.
 *
 * Copies every custom `{prefix}{blog_id}_*` table on an included
 * site -- include-by-default, so inactive-plugin and unattributed
 * tables travel too. Only tables matched by an exclude-mode
 * `config/plugin-tables.php` rule are left behind.
 *
 * For each table this migrator:
 *
 *  - Requires the table to already exist on the destination (the
 *    destination plugin creates its own schema on activation).
 *  - Copies rows in bulk, intersecting source/destination columns.
 *  - Keeps the primary key value when it is free on the destination.
 *  - Allocates a fresh ID on collision so two source sites using the
 *    same plugin IDs cannot overwrite each other.
 *  - Records every ID change in IdMap under `pt_{base}` so content
 *    references can be rewritten later.
 *  - Remaps only "obvious" pointer columns: `user_id`-style columns to
 *    the user IdMap, `blog_id` to 1, `{x}_id` columns to a uniquely
 *    matching plugin table, and `parent_id` in `*_meta` tables to the
 *    table the meta rows describe. Ambiguous columns are reported,
 *    never guessed.
 *
 * @package MergeMultisite
 */
final class PluginTableMigrator {

	/**
	 * Rows per multi-row INSERT statement.
	 */
	private const INSERT_CHUNK = 200;

	/**
	 * IdMap entity prefix for plugin-table primary keys.
	 */
	private const ENTITY_PREFIX = 'pt_';

	/**
	 * @param PluginInventory|null $pluginInventory Source plugin inventory.
	 *        Defaults to one derived from the source uploads path.
	 */
	public function __construct( private readonly ?PluginInventory $pluginInventory = null ) {
	}

	/**
	 * Migrate plugin tables for every included site.
	 *
	 * @param Site[] $sites Included sites only.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \Throwable When destination database writes fail (rolled back first).
	 */
	public function migrate(
		Connection $source,
		Connection $destination,
		MergeConfig $config,
		array $sites,
		IdMap $idMap,
		MigrationTable $mapTable,
		bool $dryRun,
		Logger $logger
	): array {
		$inventory   = new PluginTableInventory();
		$matcher     = new PluginTableMatcher();
		$pluginInv  = $this->pluginInventory ?? PluginInventory::fromUploadsPath( $config->source->uploadsPath );
		$installed  = $pluginInv->installedSlugs();
		$matchers   = $matcher->buildMatchers( $installed, $pluginInv );

		// Include-by-default: every custom table migrates unless an
		// exclude rule in plugin-tables.php drops it. Include-mode
		// rules are accepted for documentation but change nothing.
		$excludeRules = array();
		foreach ( $config->pluginTableRules as $rule ) {
			if ( $rule->mode !== PluginTableRule::MODE_INCLUDE ) {
				$excludeRules[] = $rule;
			}
		}

		$report    = array(
			'tables_copied'     => 0,
			'rows_copied'       => 0,
			'ids_remapped'      => 0,
			'tables_skipped'    => 0,
			'rows_skipped'      => 0,
			'warnings'          => array(),
			'ambiguous_columns' => array(),
		);

		foreach ( $sites as $site ) {
			$blogId = $site->blogId;

			$custom = $inventory->customTablesForBlog( $source, $blogId );
			if ( $custom === array() ) {
				continue;
			}

			$tables = array();
			foreach ( $custom as $table ) {
				$base  = $table['base'];
				$slugs = $matcher->attributeSlugs( $base, $matchers );
				$keep   = $this->shouldMigrate( $base, $excludeRules );
				$tables[ $base ] = array(
					'base'   => $base,
					'full'   => $table['full'],
					'slugs'  => $slugs,
					'keep'   => $keep,
					'reason' => $keep ? 'include-by-default' : 'plugin-tables.php exclude rule',
				);
			}

			if ( ! $dryRun ) {
				$destination->beginTransaction();
			}

			try {
				foreach ( $tables as $entry ) {
					if ( ! $entry['keep'] ) {
						$report['tables_skipped']++;
						$logger->info( sprintf( 'Site %d: skipping plugin table %s (%s).', $blogId, $entry['base'], $entry['reason'] ) );
						continue;
					}

					$this->migrateTable(
						$source,
						$destination,
						$entry['base'],
						$entry['full'],
						$blogId,
						$tables,
						$idMap,
						$mapTable,
						$dryRun,
						$report,
						$logger
					);
				}

				if ( ! $dryRun ) {
					$destination->commit();
				}
			} catch ( \Throwable $e ) {
				if ( ! $dryRun && $destination->inTransaction() ) {
					$destination->rollBack();
				}
				throw $e;
			}
		}

		return $report;
	}

	/**
	 * Decide whether one custom table migrates.
	 *
	 * Include-by-default: every custom table copies unless an
	 * exclude-mode plugin-tables.php rule matches its base name.
	 * Include-mode rules are documentation only.
	 *
	 * @param PluginTableRule[] $excludeRules Exclude-mode table rules.
	 */
	private function shouldMigrate( string $base, array $excludeRules ): bool {
		if ( PluginTableRule::isBuiltInExcludedTableName( $base ) ) {
			return false;
		}

		foreach ( $excludeRules as $rule ) {
			if ( $rule->matchesTableName( $base ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Copy one table's rows, remapping IDs and obvious pointers.
	 *
	 * @param array<string, array<string, mixed>> $tables  All custom tables on this site, keyed by base.
	 * @param array<string, mixed>                $report  Running report, mutated in place.
	 */
	private function migrateTable(
		Connection $source,
		Connection $destination,
		string $base,
		string $srcTable,
		int $blogId,
		array $tables,
		IdMap $idMap,
		MigrationTable $mapTable,
		bool $dryRun,
		array &$report,
		Logger $logger
	): void {
		$destTable = $destination->siteTable( $base, 1 );
		if ( ! $destination->tableExists( $destTable ) ) {
			if ( $dryRun ) {
				$logger->info( sprintf( 'Site %d: [dry-run] would create destination table %s from source schema.', $blogId, $destTable ) );
			} elseif ( $this->createTableLike( $source, $destination, $srcTable, $destTable ) ) {
				$logger->info( sprintf( 'Site %d: created destination table %s from source schema; plugin update routines will reconcile drift on activation.', $blogId, $destTable ) );
				$report['warnings'][] = sprintf(
					'Site %d: plugin table "%s" did not exist on the destination; created it from the source schema. Activate or update the plugin on the destination so its schema routines can reconcile differences.',
					$blogId,
					$base
				);
			} else {
				$report['tables_skipped']++;
				$report['warnings'][] = sprintf(
					'Site %d: plugin table "%s" has no destination table %s and could not be created from source schema.',
					$blogId,
					$base,
					$destTable
				);
				$logger->warning( $report['warnings'][ array_key_last( $report['warnings'] ) ] );
				return;
			}
		}

		if ( preg_match( '/submit|entr|response|log/i', $base ) === 1 ) {
			$report['warnings'][] = sprintf(
				'Site %d: plugin table "%s" looks like it stores form submissions or entries. If those records matter, export them through the plugin\'s own admin UI before discarding the source.',
				$blogId,
				$base
			);
		}

		$rows = $source->fetchAll( "SELECT * FROM {$srcTable}" );
		if ( $dryRun ) {
			$report['rows_copied'] += count( $rows );
			$report['tables_copied']++;
			return;
		}

		$srcInfo = $this->tableInfo( $source, $srcTable );
		$dstInfo = $this->tableInfo( $destination, $destTable );
		if ( $srcInfo === null || $dstInfo === null ) {
			$report['tables_skipped']++;
			$report['warnings'][] = sprintf( 'Site %d: could not read schema for plugin table "%s" -- skipped.', $blogId, $base );
			return;
		}

		$srcCols = $srcInfo['columns'];
		$dstCols = array_fill_keys( $dstInfo['columns'], true );
		$common  = array_values( array_filter( $srcCols, fn( string $c ) => isset( $dstCols[ $c ] ) ) );
		if ( $common === array() ) {
			$report['tables_skipped']++;
			return;
		}

		$srcPk     = $srcInfo['pk'];
		$dstPk     = $dstInfo['pk'];
		$pkColumn  = count( $srcPk ) === 1 && count( $dstPk ) === 1 ? $srcPk[0] : null;
		$entity    = self::ENTITY_PREFIX . $base;
		$ownSlugs  = $tables[ $base ]['slugs'] ?? array();
		list( $remappers, $ambiguous ) = $this->buildRemappers( $base, $common, $tables, $pkColumn, $ownSlugs );
		foreach ( $ambiguous as $column => $true ) {
			$report['ambiguous_columns'][] = sprintf(
				'Site %d: plugin table "%s" column "%s" looks like an ID pointer but matches multiple tables -- left unchanged.',
				$blogId,
				$base,
				$column
			);
		}

		$pkInCommon = $pkColumn !== null && in_array( $pkColumn, $common, true );
		$existingPks = $pkInCommon
			? $this->existingPkSet( $destination, $destTable, $pkColumn )
			: array();

		// First pass, keep-decisions: reserve every source PK that is
		// free on the destination before allocating any replacement
		// IDs, so a collision can never steal a kept row's ID.
		// Numeric PKs can be renumbered on collision; non-numeric PKs
		// (e.g. wordfence wfconfig's string keys) cannot, so a
		// colliding row is skipped and reported instead of crashing
		// the whole migration on a duplicate-key error.
		$pkPlan      = array();
		$toMigrate   = array();
		$pkConflicts = 0;
		foreach ( $rows as $index => $row ) {
			$pkValue = $pkInCommon ? ( $row[ $pkColumn ] ?? null ) : null;
			$pkKey   = $pkValue !== null ? $this->pkKey( $pkValue ) : null;

			if ( $pkKey !== null && is_numeric( $pkValue ) && $idMap->has( $entity, $blogId, (int) $pkValue ) ) {
				$report['rows_skipped']++;
				continue;
			}

			if ( $pkInCommon && $pkKey !== null && ! isset( $existingPks[ $pkKey ] ) ) {
				$pkPlan[ $index ]              = is_numeric( $pkValue ) ? (int) $pkValue : null;
				$existingPks[ $pkKey ]         = true;
				$toMigrate[]                   = $index;
				continue;
			}

			if ( $pkInCommon && $pkKey !== null && ! is_numeric( $pkValue ) ) {
				// Non-numeric PK already on the destination: skip.
				$report['rows_skipped']++;
				$pkConflicts++;
				continue;
			}

			$toMigrate[] = $index;
		}

		if ( $pkConflicts > 0 ) {
			$report['warnings'][] = sprintf(
				'Site %d: plugin table "%s": %d row(s) skipped -- non-numeric primary key already exists on the destination.',
				$blogId,
				$base,
				$pkConflicts
			);
			$logger->warning( $report['warnings'][ array_key_last( $report['warnings'] ) ] );
		}

		// Second pass: colliding numeric PKs get fresh IDs above the current max.
		$nextId = $pkInCommon ? $this->maxPk( $destination, $destTable, $pkColumn ) : 0;
		foreach ( $toMigrate as $index ) {
			$row     = $rows[ $index ];
			$pkValue = $pkInCommon ? ( $row[ $pkColumn ] ?? null ) : null;
			if ( $pkInCommon && $pkValue !== null && is_numeric( $pkValue ) && ! isset( $pkPlan[ $index ] ) ) {
				do {
					$nextId++;
				} while ( isset( $existingPks[ (string) $nextId ] ) );
				$pkPlan[ $index ]                = $nextId;
				$existingPks[ (string) $nextId ] = true;
				$report['ids_remapped']++;
			}
		}

		$pending = array();
		foreach ( $toMigrate as $index ) {
			$row       = $rows[ $index ];
			$pkValue   = $pkInCommon ? ( $row[ $pkColumn ] ?? null ) : null;
			$insertRow = $row;
			if ( $pkInCommon && $pkValue !== null && is_numeric( $pkValue ) && isset( $pkPlan[ $index ] ) ) {
				$insertRow[ $pkColumn ] = $pkPlan[ $index ];
			}

			foreach ( $remappers as $column => $remap ) {
				if ( ! array_key_exists( $column, $insertRow ) || $insertRow[ $column ] === null ) {
					continue;
				}
				$insertRow[ $column ] = $remap( $insertRow[ $column ], $blogId, $idMap );
			}

			$pending[] = array(
				'row'   => $insertRow,
				'oldPk' => $pkValue !== null && is_numeric( $pkValue ) ? (int) $pkValue : null,
				'newPk' => $pkInCommon && $pkValue !== null && is_numeric( $pkValue ) && isset( $pkPlan[ $index ] ) ? $pkPlan[ $index ] : null,
			);
		}

		foreach ( array_chunk( $pending, self::INSERT_CHUNK ) as $chunk ) {
			$this->bulkInsert( $destination, $destTable, $common, $chunk );
		}

		foreach ( $pending as $item ) {
			if ( $item['oldPk'] !== null && $item['newPk'] !== null ) {
				$idMap->set( $entity, $blogId, $item['oldPk'], $item['newPk'] );
				if ( $item['oldPk'] !== $item['newPk'] ) {
					$mapTable->record( $destination, $entity, $blogId, $item['oldPk'], $item['newPk'] );
				}
			}
		}

		$report['tables_copied']++;
		$report['rows_copied'] += count( $pending );
		$logger->info( sprintf( 'Site %d: copied %d row(s) into plugin table %s.', $blogId, count( $pending ), $base ) );
	}

	/**
	 * Create the destination table with the source table's schema.
	 *
	 * Source and destination are separate connections, so MySQL's
	 * `CREATE TABLE ... LIKE` cannot be used directly; the CREATE
	 * statement is read as text and replayed with the destination
	 * table name substituted.
	 */
	private function createTableLike( Connection $source, Connection $destination, string $srcTable, string $destTable ): bool {
		if ( $source->driverName() === 'sqlite' ) {
			$sql = $source->fetchScalar(
				"SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :name",
				array( 'name' => $srcTable )
			);
		} else {
			$row = $source->fetchAll( "SHOW CREATE TABLE `{$srcTable}`" );
			$sql = $row[0]['Create Table'] ?? null;
		}
		if ( ! is_string( $sql ) || $sql === '' ) {
			return false;
		}

		// Replace the first quoted/unquoted occurrence of the source
		// table name with the destination name.
		$sql = (string) preg_replace(
			'/([`"\']?)' . preg_quote( $srcTable, '/' ) . '\1(?![A-Za-z0-9_])/',
			'`' . $destTable . '`',
			$sql,
			1
		);

		try {
			$destination->execute( $sql );
		} catch ( \Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Build per-column value remappers for the obvious ID pointers.
	 *
	 * @param string[]             $common   Source columns present on destination.
	 * @param array<string, mixed> $tables    All custom tables on this site, keyed by base.
	 * @param string|null          $pkColumn  Single-column primary key, if any.
	 * @param string[]             $ownSlugs  Plugin slugs attributed to this table.
	 *
	 * @return array{0: array<string, callable>, 1: array<string, bool>}
	 *         Remappers keyed by column, plus ambiguous columns left unchanged.
	 */
	private function buildRemappers( string $base, array $common, array $tables, ?string $pkColumn, array $ownSlugs ): array {
		$remappers  = array();
		$ambiguous  = array();

		foreach ( $common as $column ) {
			if ( $column === $pkColumn ) {
				continue;
			}

			$lower = strtolower( $column );

			if ( in_array( $lower, array( 'user_id', 'userid', 'user_id_', 'author_id', 'uid' ), true ) ) {
				$remappers[ $column ] = fn( $v, $blogId, $idMap ) => $this->remapUser( $v, $idMap );
				continue;
			}

			if ( $lower === 'blog_id' ) {
				$remappers[ $column ] = fn( $v ) => 1;
				continue;
			}

			$stem = null;
			if ( $lower === 'parent_id' && str_ends_with( $base, '_meta' ) ) {
				$stem = substr( $base, 0, -5 );
			} elseif ( str_ends_with( $lower, '_id' ) ) {
				$stem = substr( $lower, 0, -3 );
			}

			if ( $stem === null || $stem === '' || $stem === 'parent' ) {
				continue;
			}

			$target = $this->resolveTableStem( $stem, $tables, $ownSlugs );
			if ( $target === null ) {
				continue;
			}
			if ( $target === false ) {
				$ambiguous[ $column ] = true;
				continue;
			}

			$entity = self::ENTITY_PREFIX . $target;
			$remappers[ $column ] = function ( $v, $blogId, $idMap ) use ( $entity ) {
				$mapped = $idMap->get( $entity, $blogId, (int) $v );
				return $mapped ?? $v;
			};
		}

		return array( $remappers, $ambiguous );
	}

	/**
	 * Resolve an ID-column stem ("form" from "form_id") to a custom
	 * table base. Tables attributed to the same plugin as the source
	 * table win over foreign-plugin matches. Returns the base on a
	 * unique match, false on an ambiguous match, null on no match.
	 *
	 * @param array<string, array<string, mixed>> $tables    Custom tables on this site, keyed by base.
	 * @param string[]                            $ownSlugs  Plugin slugs of the source table.
	 *
	 * @return string|false|null
	 */
	private function resolveTableStem( string $stem, array $tables, array $ownSlugs ): string|false|null {
		$matches = array();
		foreach ( array_keys( $tables ) as $base ) {
			if (
				$base === $stem
				|| $base === $stem . 's'
				|| str_ends_with( $base, '_' . $stem )
				|| str_ends_with( $base, '_' . $stem . 's' )
			) {
				$matches[ $base ] = $tables[ $base ]['slugs'] ?? array();
			}
		}

		if ( count( $matches ) === 1 ) {
			return array_key_first( $matches );
		}
		if ( count( $matches ) > 1 && $ownSlugs !== array() ) {
			$preferred = array();
			foreach ( $matches as $base => $slugs ) {
				if ( array_intersect( $slugs, $ownSlugs ) !== array() ) {
					$preferred[ $base ] = true;
				}
			}
			if ( count( $preferred ) === 1 ) {
				return array_key_first( $preferred );
			}
		}
		if ( count( $matches ) > 1 ) {
			return false;
		}

		return null;
	}

	/**
	 * Remap a user-ID value through the shared user IdMap.
	 */
	private function remapUser( mixed $value, IdMap $idMap ): mixed {
		if ( ! is_numeric( $value ) || (int) $value <= 0 ) {
			return $value;
		}
		$mapped = $idMap->get( 'user', 0, (int) $value );

		return $mapped ?? $value;
	}

	/**
	 * Column names and primary-key columns for one table.
	 *
	 * @return array{columns: string[], pk: string[]}|null
	 */
	private function tableInfo( Connection $conn, string $table ): ?array {
		if ( $conn->driverName() === 'sqlite' ) {
			$rows = $conn->fetchAll( "PRAGMA table_info( \"{$table}\" )" );
			if ( $rows === array() ) {
				return null;
			}
			$columns = array();
			$pk      = array();
			foreach ( $rows as $row ) {
				$columns[] = (string) $row['name'];
				if ( (int) $row['pk'] > 0 ) {
					$pk[] = (string) $row['name'];
				}
			}

			return array(
			'columns' => $columns,
			'pk' => $pk,
			);
		}

		$columns = $conn->fetchAll(
			'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name ORDER BY ORDINAL_POSITION',
			array( 'name' => $table )
		);
		if ( $columns === array() ) {
			return null;
		}
		$pkRows = $conn->fetchAll(
			"SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION",
			array( 'name' => $table )
		);

		return array(
			'columns' => array_map( fn( array $r ) => (string) $r['COLUMN_NAME'], $columns ),
			'pk'      => array_map( fn( array $r ) => (string) $r['COLUMN_NAME'], $pkRows ),
		);
	}

	/**
	 * Normalized lookup key for a primary-key value: numeric PKs are
	 * int-cast (so "01" and 1 collide correctly), everything else is
	 * kept verbatim.
	 */
	private function pkKey( mixed $pkValue ): string {
		return is_numeric( $pkValue ) ? (string) (int) $pkValue : (string) $pkValue;
	}

	/**
	 * All existing primary-key values on the destination table.
	 *
	 * @return array<string, true>
	 */
	private function existingPkSet( Connection $destination, string $destTable, string $pkColumn ): array {
		$set = array();
		foreach ( $destination->fetchAll( "SELECT {$pkColumn} AS pk FROM {$destTable}" ) as $row ) {
			$set[ $this->pkKey( $row['pk'] ) ] = true;
		}

		return $set;
	}

	/**
	 * Highest current primary-key value on the destination table.
	 */
	private function maxPk( Connection $destination, string $destTable, string $pkColumn ): int {
		return (int) $destination->fetchScalar( "SELECT MAX({$pkColumn}) FROM {$destTable}" );
	}

	/**
	 * Multi-row INSERT of one chunk. Column list is fixed per table;
	 * every pending row carries the same common columns.
	 *
	 * @param array<int, array{row: array<string, mixed>, oldPk: ?int, newPk: ?int}> $chunk
	 */
	private function bulkInsert( Connection $destination, string $destTable, array $columns, array $chunk ): void {
		$columnList = implode( ', ', array_map( fn( string $c ) => "`{$c}`", $columns ) );
		$placeholders = array();
		$params        = array();
		$paramIndex    = 0;
		foreach ( $chunk as $item ) {
			$rowPlaceholders = array();
			foreach ( $columns as $column ) {
				$key               = 'p' . $paramIndex;
				$rowPlaceholders[] = ':' . $key;
				$params[ $key ]    = $item['row'][ $column ] ?? null;
				$paramIndex++;
			}
			$placeholders[] = '( ' . implode( ', ', $rowPlaceholders ) . ' )';
		}

		$destination->execute(
			"INSERT INTO {$destTable} ( {$columnList} ) VALUES " . implode( ', ', $placeholders ),
			$params
		);
	}
}

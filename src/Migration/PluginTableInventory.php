<?php

declare(strict_types=1);

namespace MergeMultisite\Migration;

use MergeMultisite\Db\Connection;

/**
 * Enumerates a site's custom (non-core) database tables -- the
 * `{prefix}{blog_id}_*` tables plugins create outside the WordPress
 * schema -- with approximate row counts.
 *
 * Used by the plugin-tables audit check today and intended as the
 * discovery layer for the generic plugin-table migrator: whatever
 * this lists is what a plugin could store data in.
 *
 * Row counts are exact on SQLite and an InnoDB estimate
 * (information_schema.TABLES.TABLE_ROWS) on MySQL -- close enough
 * for an inventory, and it avoids a full COUNT(*) scan per table.
 *
 * @package MergeMultisite
 */
final class PluginTableInventory {

	/**
	 * WordPress core base table names (network-wide and per-site).
	 * Anything else under the site's table prefix is "custom".
	 *
	 * @var string[]
	 */
	private const CORE_TABLES = array(
		'posts',
		'postmeta',
		'comments',
		'commentmeta',
		'options',
		'terms',
		'term_taxonomy',
		'term_relationships',
		'termmeta',
		'links',
		'users',
		'usermeta',
		'blogs',
		'blog_versions',
		'signups',
		'site',
		'sitemeta',
		'registration_log',
	);

	/**
	 * All custom tables for one site, sorted by base name.
	 *
	 * @return array<int, array{full: string, base: string, rows: int}>
	 *         Each entry: full prefixed name, base name (prefix
	 *         stripped), and row count (exact on SQLite, approximate
	 *         on MySQL).
	 */
	public function customTablesForBlog( Connection $source, int $blogId ): array {
		$prefix = $source->siteTable( '', $blogId );
		$tables = array();

		foreach ( $this->rawTables( $source ) as $row ) {
			$full = (string) $row['name'];
			if ( ! str_starts_with( $full, $prefix ) ) {
				continue;
			}

			$base = substr( $full, strlen( $prefix ) );
			if ( $base === '' || $this->isCoreOrForeignBlogTable( $base, $blogId ) ) {
				continue;
			}

			$tables[] = array(
				'full' => $full,
				'base' => $base,
				'rows' => $this->rowCount( $source, $full, $row ),
			);
		}

		usort(
			$tables,
			static fn ( array $a, array $b ): int => strcmp( $a['base'], $b['base'] )
		);

		return $tables;
	}

	/**
	 * A remainder is not this site's custom table when it is a core
	 * table name, empty, or -- for the bare-prefix main site --
	 * another blog's prefixed table (`wp3_20_posts` seen while
	 * scanning blog 1's `wp3_` prefix leaves "20_posts"). Plugin
	 * tables starting with `digits_` on the main site are a known,
	 * accepted blind spot of this heuristic.
	 */
	private function isCoreOrForeignBlogTable( string $base, int $blogId ): bool {
		if ( in_array( $base, self::CORE_TABLES, true ) ) {
			return true;
		}

		return $blogId <= 1 && preg_match( '/^\d+_/', $base ) === 1;
	}

	/**
	 * Every table in the database as `array{name: string, rows: ?int}`.
	 * `rows` is the engine's estimate on MySQL, null on SQLite (exact
	 * counts are taken per-table instead).
	 *
	 * @return array<int, array{name: string, rows: int|null}>
	 */
	private function rawTables( Connection $source ): array {
		if ( $source->driverName() === 'sqlite' ) {
			$rows = $source->fetchAll(
				"SELECT name FROM sqlite_master WHERE type = 'table'"
			);

			return array_map(
				static fn ( array $row ): array => array(
					'name' => (string) $row['name'],
					'rows' => null,
				),
				$rows
			);
		}

		// TABLE_ROWS is aliased because ROWS is a reserved word in
		// MySQL 8 and cannot be used as a bare column alias.
		$rows = $source->fetchAll(
			'SELECT TABLE_NAME AS name, TABLE_ROWS AS table_rows FROM information_schema.TABLES '
			. 'WHERE TABLE_SCHEMA = :schema',
			array( 'schema' => $source->config->database )
		);

		return array_map(
			static fn ( array $row ): array => array(
				'name' => (string) $row['name'],
				'rows' => isset( $row['table_rows'] ) ? (int) $row['table_rows'] : null,
			),
			$rows
		);
	}

	/**
	 * Row count for one table: the estimate gathered during listing
	 * on MySQL, an exact COUNT(*) on SQLite.
	 *
	 * @param array{name: string, rows: int|null} $raw
	 */
	private function rowCount( Connection $source, string $full, array $raw ): int {
		if ( $raw['rows'] !== null ) {
			return $raw['rows'];
		}

		$count = $source->fetchScalar( "SELECT COUNT(*) FROM {$full}" );

		return $count === null ? 0 : (int) $count;
	}
}

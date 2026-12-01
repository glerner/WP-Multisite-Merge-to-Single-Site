<?php

declare(strict_types=1);

namespace MergeMultisite\Audit\Checks;

use MergeMultisite\Audit\AuditCheckInterface;
use MergeMultisite\Audit\AuditFinding;
use MergeMultisite\Config\MergeConfig;
use MergeMultisite\Config\PluginTableRule;
use MergeMultisite\Db\Connection;
use MergeMultisite\Migration\PluginInventory;
use MergeMultisite\Migration\PluginTableInventory;
use MergeMultisite\Migration\PluginTableMatcher;

/**
 * Inventories every included site's custom plugin tables
 * (`{prefix}{blog_id}_*` tables outside the WordPress core schema)
 * and classifies each one:
 *
 *  - "active"        -- attributed to a plugin active on that site.
 *  - "inactive"      -- attributed to an installed plugin that is NOT
 *                       active on that site; its tables still migrate
 *                       (include-by-default) but the plugin must be
 *                       reinstalled/activated on the destination.
 *  - "unattributed"  -- no installed plugin's name matches the table
 *                       prefix; needs review (a dropped plugin, or a
 *                       prefix too abbreviated to derive from the slug,
 *                       e.g. ws-form -> wsf_*). Still migrates.
 *  - "configured-*"  -- matched by a plugin-tables.php entry;
 *                       'configured-exclude' is the only status that
 *                       stops a table from migrating.
 *
 * The check never guesses: unattributed tables are reported, not
 * silently assigned. Attribution uses two signals, declared first:
 * `$wpdb->prefix` literals found in the plugin's own PHP source
 * (PluginInventory::declaredTableNames -- authoritative, catches
 * abbreviated prefixes like ws-form -> wsf_), then slug-spelling
 * candidates (underscored/condensed, plus the slug minus its last
 * dash segment for names like "wpforms-lite" -> "wpforms").
 *
 * @package MergeMultisite
 */
final class PluginTableCheck implements AuditCheckInterface {

	/**
	 * Status values used in findings and context.
	 */
	private const STATUS_ACTIVE        = 'active';
	private const STATUS_INACTIVE      = 'inactive';
	private const STATUS_UNATTRIBUTED  = 'unattributed';
	private const STATUS_CONFIG_INCLUDE = 'configured-include';
	private const STATUS_CONFIG_EXCLUDE = 'configured-exclude';

	/**
	 * @param PluginInventory|null      $inventory      Injected for tests; when null,
	 *                                                built from config.source.uploadsPath.
	 * @param PluginTableInventory|null $tableInventory Injected for tests.
	 */
	public function __construct(
		private readonly ?PluginInventory $inventory = null,
		private readonly ?PluginTableInventory $tableInventory = null,
		private readonly ?PluginTableMatcher $matcher = null,
	) {
	}

	public function name(): string {
		return 'plugin-tables';
	}

	public function description(): string {
		return 'Custom plugin tables per site: active/inactive/unattributed classification. Everything migrates by default; only plugin-tables.php exclude entries drop data.';
	}

	/**
	 * @param \MergeMultisite\Migration\Site[] $sites
	 *
	 * @return AuditFinding[]
	 */
	public function run( Connection $source, MergeConfig $config, array $sites ): array {
		$inventory     = $this->inventory ?? PluginInventory::fromUploadsPath( $config->source->uploadsPath );
		$tableInventory = $this->tableInventory ?? new PluginTableInventory();

		$networkActive = $inventory->networkActiveSlugs( $source );
		$mustUse       = $inventory->mustUseSlugs();
		$installed     = array_unique( array( ...$inventory->installedSlugs(), ...$mustUse ) );

		// slug => matchers, computed once: 'derived' are slug-spelling
		// candidates, 'declared' are `$wpdb->prefix` literals found in
		// the plugin's own source (authoritative when present).
		$matcher  = $this->matcher ?? new PluginTableMatcher();
		$matchers = $matcher->buildMatchers( $installed, $inventory );

		// plugin-tables.php rules, for config overrides.
		$rules = $config->pluginTableRules;

		$rows            = array();
		$inactiveBySlug  = array();
		$unattributed    = array();
		$configuredKept  = array();

		foreach ( $sites as $site ) {
			$blogId = $site->blogId;
			$active = array_unique( array( ...$networkActive, ...$inventory->activeSlugsForSite( $source, $blogId ), ...$mustUse ) );

			foreach ( $tableInventory->customTablesForBlog( $source, $blogId ) as $table ) {
				$base      = $table['base'];
				$status    = null;
				$ruleSlug  = null;
				$plugins   = $matcher->attributeSlugs( $base, $matchers );

				$builtInExcluded = PluginTableRule::isBuiltInExcludedTableName( $base );
				foreach ( $rules as $slug => $rule ) {
					if ( $rule->matchesTableName( $base ) ) {
						$ruleSlug = $slug;
						$status   = $rule->mode === PluginTableRule::MODE_EXCLUDE
							? self::STATUS_CONFIG_EXCLUDE
							: self::STATUS_CONFIG_INCLUDE;
						break;
					}
				}

				if ( $status === null && $builtInExcluded ) {
					$status  = self::STATUS_CONFIG_EXCLUDE;
					$ruleSlug = '(built-in)';
				}

				if ( $status === null ) {
					$activeHits = array_values( array_intersect( $plugins, $active ) );
					if ( $activeHits !== array() ) {
						$status  = self::STATUS_ACTIVE;
						$plugins = $activeHits;
					} elseif ( $plugins !== array() ) {
						$status = self::STATUS_INACTIVE;
					} else {
						$status = self::STATUS_UNATTRIBUTED;
					}
				}

				$rows[] = array(
					'blog_id' => $blogId,
					'table'   => $base,
					'full'    => $table['full'],
					'rows'    => $table['rows'],
					'plugins' => $plugins,
					'status'  => $status,
					'rule'    => $ruleSlug,
				);

				if ( $status === self::STATUS_INACTIVE ) {
					foreach ( $plugins as $slug ) {
						$inactiveBySlug[ $slug ][ $blogId ][] = $base;
					}
				} elseif ( $status === self::STATUS_UNATTRIBUTED ) {
					$unattributed[ $blogId ][] = $base;
				} elseif ( $status === self::STATUS_CONFIG_INCLUDE || $status === self::STATUS_CONFIG_EXCLUDE ) {
					$configuredKept[ $ruleSlug ][ $blogId ][] = $status . ':' . $base;
				}
			}
		}

		$findings = array();

		if ( $rows !== array() ) {
			$findings[] = $this->inventoryFinding( $rows );
		}
		if ( $inactiveBySlug !== array() ) {
			$findings[] = $this->inactiveTablesFinding( $inactiveBySlug );
		}
		if ( $unattributed !== array() ) {
			$findings[] = $this->unattributedTablesFinding( $unattributed );
		}
		if ( $configuredKept !== array() ) {
			$findings[] = $this->configuredTablesFinding( $configuredKept );
		}

		return $findings;
	}

	/**
	 * The full inventory as one Markdown table.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	private function inventoryFinding( array $rows ): AuditFinding {
		$table = array(
			'  | Site | Table | ~Rows | Plugin(s) | Status |',
			'  |---|---|---|---|---|',
		);
		$contextRows = array();

		foreach ( $rows as $row ) {
			$pluginList = $row['plugins'] === array() ? '—' : implode( ', ', $row['plugins'] );
			$ruleNote   = $row['rule'] !== null ? ' (' . $row['rule'] . ')' : '';
			$table[]    = sprintf(
				'  | %d | `%s` | %d | %s | %s%s |',
				$row['blog_id'],
				$row['table'],
				$row['rows'],
				$pluginList,
				$row['status'],
				$ruleNote
			);
			$contextRows[] = $row;
		}

		return AuditFinding::info(
			$this->name() . '.inventory',
			"Custom plugin tables found on included sites.\n"
			. "  EVERYTHING migrates by default (include-by-default); only a\n"
			. "  plugin-tables.php 'exclude' entry drops a table. 'inactive' means\n"
			. "  the plugin is not active on that site -- reinstall/activate it on\n"
			. "  the destination to use its data. 'unattributed' needs review.\n"
			. "  'configured-*' follows the plugin-tables.php entry shown in parentheses.\n\n"
			. implode( "\n", $table ),
			array( 'rows' => $contextRows )
		);
	}

	/**
	 * Tables attributed to plugins that are installed but inactive on
	 * the site -- they still migrate (include-by-default), but the
	 * plugin must be reinstalled/activated on the destination to use
	 * the data. Paste-ready EXCLUDE entries are offered for plugins
	 * whose data should be dropped instead.
	 *
	 * @param array<string, array<int, string[]>> $inactiveBySlug Slug to blog ID to base tables.
	 */
	private function inactiveTablesFinding( array $inactiveBySlug ): AuditFinding {
		ksort( $inactiveBySlug );

		$message = "Plugin tables belonging to INACTIVE plugins -- they WILL be copied to the\n"
			. "  destination (include-by-default). Reinstall/activate the plugin there to\n"
			. "  use the data. To DROP a plugin's tables instead, add an exclude entry to\n"
			. "  config/plugin-tables.php:\n\n";

		$context = array();
		foreach ( $inactiveBySlug as $slug => $perSite ) {
			$allTables = array();
			$siteList  = array();
			ksort( $perSite );
			foreach ( $perSite as $blogId => $tables ) {
				$siteList[]  = $blogId;
				$allTables   = array_merge( $allTables, $tables );
			}
			$allTables = array_values( array_unique( $allTables ) );
			sort( $allTables );

			$message .= sprintf(
				"    // %s -- inactive on site(s) %s\n    '%s' => array(\n        'mode'   => 'exclude',\n        'tables' => array( '%s' ),\n    ),\n\n",
				$slug,
				implode( ', ', $siteList ),
				$slug,
				implode( "', '", $allTables )
			);

			$context[] = array(
				'plugin'   => $slug,
				'site_ids' => $siteList,
				'tables'   => $allTables,
			);
		}

		return AuditFinding::warning(
			$this->name() . '.inactive-plugin-tables',
			$message,
			array( 'plugins' => $context )
		);
	}

	/**
	 * Custom tables no installed plugin claims -- possibly a removed
	 * plugin's leftovers, or a table prefix too abbreviated to derive
	 * from the plugin slug. They still migrate (include-by-default);
	 * an exclude entry drops them if they are cruft.
	 *
	 * @param array<int, string[]> $unattributed Blog ID to base tables.
	 */
	private function unattributedTablesFinding( array $unattributed ): AuditFinding {
		ksort( $unattributed );

		$lines   = array();
		$context = array();
		foreach ( $unattributed as $blogId => $tables ) {
			sort( $tables );
			$lines[]   = sprintf( '  site %d: %s', $blogId, implode( ', ', $tables ) );
			$context[] = array(
			'blog_id' => $blogId,
			'tables' => $tables,
			);
		}

		return AuditFinding::warning(
			$this->name() . '.unattributed',
			"Custom tables that no installed plugin claims -- they WILL be copied to the\n"
			. "  destination as-is (include-by-default). They may belong to a removed\n"
			. "  plugin, or use a prefix too abbreviated to derive from the plugin slug\n"
			. "  (e.g. ws-form -> wsf_*). Identify the owner; add a plugin-tables.php\n"
			. "  'exclude' entry if the data is cruft (the slug key is only a label\n"
			. "  for unattributed tables):\n"
			. "    'misc' => array( 'mode' => 'exclude', 'tables' => array( '<base-table-name>' ) ),\n\n"
			. implode( "\n", $lines ),
			array( 'sites' => $context )
		);
	}

	/**
	 * Tables kept or dropped by an explicit plugin-tables.php entry --
	 * confirmation that a config decision is in effect.
	 *
	 * @param array<string, array<int, string[]>> $configured Slug to blog ID to base tables.
	 */
	private function configuredTablesFinding( array $configured ): AuditFinding {
		ksort( $configured );

		$lines   = array();
		$context = array();
		foreach ( $configured as $slug => $perSite ) {
			$allTables = array();
			foreach ( $perSite as $tables ) {
				$allTables = array_merge( $allTables, $tables );
			}
			$allTables = array_values( array_unique( $allTables ) );
			sort( $allTables );
			$lines[]   = sprintf( '  %s: %s', $slug, implode( ', ', $allTables ) );
			$context[] = array(
			'plugin' => $slug,
			'tables' => $allTables,
			);
		}

		return AuditFinding::info(
			$this->name() . '.configured',
			'Tables governed by plugin-tables.php entries '
			. "(prefix 'include:' = kept, 'exclude:' = dropped):\n" . implode( "\n", $lines ),
			array( 'plugins' => $context )
		);
	}
}

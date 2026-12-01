<?php

declare(strict_types=1);

namespace MergeMultisite\Config;

/**
 * One entry from `config/plugin-tables.php`: how a single plugin's
 * custom database tables should be treated during migration/audit.
 *
 * This is the table-level counterpart of PluginOptionRule
 * (option-keys.php): options cover `wp_options` rows, this covers
 * `{prefix}{blog_id}_*` tables a plugin creates outside the core
 * schema (forms, entries, redirect rules, indexes, ...).
 *
 * @package MergeMultisite
 */
final class PluginTableRule {

	public const MODE_INCLUDE = 'include';
	public const MODE_EXCLUDE = 'exclude';

	/**
	 * Base table-name patterns that are ALWAYS excluded, on every
	 * site, with no config entry needed -- the Action Scheduler
	 * equivalent of PluginOptionRule::BUILT_IN_EXCLUDED_OPTION_PATTERNS.
	 * Only genuinely universal runtime state belongs here (logs and
	 * worker claims, which the plugin recreates); pending actions
	 * themselves still migrate. Plugin-specific runtime/cache/log
	 * tables belong in config/plugin-tables.php instead.
	 *
	 * @var string[]
	 */
	public const BUILT_IN_EXCLUDED_TABLE_PATTERNS = array(
		'actionscheduler_logs',
		'actionscheduler_claims',
	);

	/**
	 * @param string      $pluginSlug Plugin directory/slug, e.g. "ws-form".
	 *                                Any slug key works -- including one for
	 *                                a plugin that is not installed -- so
	 *                                unattributed tables can still be kept.
	 * @param string      $mode       One of the MODE_* constants. Migration
	 *                                is include-by-default, so 'exclude' is
	 *                                the only mode that changes behavior;
	 *                                'include' entries are accepted for
	 *                                documentation.
	 * @param string[]    $tables     Base table-name patterns (the part after
	 *                                the blog prefix, e.g. "wsf_*"), same
	 *                                wildcard syntax as option_keys.
	 * @param string|null $reason  Human-readable reason, shown in reports.
	 */
	public function __construct(
		public readonly string $pluginSlug,
		public readonly string $mode = self::MODE_INCLUDE,
		public readonly array $tables = array(),
		public readonly ?string $reason = null,
	) {
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray( string $pluginSlug, array $data ): self {
		return new self(
			pluginSlug: $pluginSlug,
			mode: (string) ( $data['mode'] ?? self::MODE_INCLUDE ),
			tables: array_map( 'strval', $data['tables'] ?? array() ),
			reason: isset( $data['reason'] ) ? (string) $data['reason'] : null,
		);
	}

	/**
	 * Whether a base table name (no blog prefix) matches one of this
	 * rule's configured `tables` patterns.
	 */
	public function matchesTableName( string $baseTableName ): bool {
		return PluginOptionRule::matchesAnyPattern( $baseTableName, $this->tables );
	}

	/**
	 * Whether a base table name matches a built-in always-exclude
	 * pattern (see BUILT_IN_EXCLUDED_TABLE_PATTERNS).
	 */
	public static function isBuiltInExcludedTableName( string $baseTableName ): bool {
		return PluginOptionRule::matchesAnyPattern( $baseTableName, self::BUILT_IN_EXCLUDED_TABLE_PATTERNS );
	}
}

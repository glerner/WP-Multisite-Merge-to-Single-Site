<?php

/**
 * Custom-table migration rules, keyed by plugin slug.
 *
 * Copy to config/plugin-tables.php (gitignored) and uncomment the
 * plugins whose custom tables you want to keep or drop.
 *
 * INCLUDE-BY-DEFAULT: every custom `{prefix}{blog_id}_*` table on an
 * included site is copied to the destination, whether its plugin is
 * active there or not. Discarding inactive-plugin data silently
 * caused real problems (e.g. forms that vanished because the site
 * was not yet standardized on one form plugin), so the only decision
 * this file asks for is EXCLUDE.
 *
 * Consequences of the default:
 *
 *  - Tables of inactive plugins migrate too. If the destination does
 *    not yet have the table (plugin not activated there), the
 *    migrator creates it from the source schema and copies the rows.
 *    When you install or activate the plugin on the destination later,
 *    WordPress and the plugin's own update routines (dbDelta) will
 *    reconcile any schema differences.
 *  - Tables no installed plugin claims ("unattributed") also migrate
 *    as-is. The audit lists them so you can identify the owner and
 *    exclude them if they are cruft.
 *  - A small built-in list
 *    (PluginTableRule::BUILT_IN_EXCLUDED_TABLE_PATTERNS -- currently
 *    only Action Scheduler logs/claims) is always excluded with no
 *    entry needed.
 *
 * Entry shape:
 *
 *   'plugin-slug' => array(
 *       'mode'   => 'exclude',       // the only mode that changes
 *                                    // behavior; 'include' (default)
 *                                    // is accepted for documentation.
 *       'tables' => array( 'prefix*' ), // base table names (after the blog
 *                                    // prefix), same wildcard syntax as
 *                                    // option-keys.php: 'foo*' prefix,
 *                                    // '*foo' suffix, '*foo*' substring.
 *       'reason' => 'why this decision was made',
 *   ),
 *
 * The audit (bin/multisite-integrity-checker.php, "plugin-tables"
 * check) prints paste-ready EXCLUDE entries for every inactive or
 * unattributed table, so dropping data is always an explicit choice.
 *
 * @package MergeMultisite
 */

// Compact one-line table lists are deliberate in this file.
// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine

return array(
	// --- Abandoned or superseded plugins --------------------------
	// 'paid-memberships-pro' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'pmpro_*' ),
	// 'reason' => 'Plugin abandoned; membership data is not migrated.',
	// ),
	// 'ninja-forms' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'nf3_*' ),
	// 'reason' => 'Inactive and broken on the source; 0 entries; SureForms is the standard.',
	// ),

	// --- Runtime / cache / log tables: rebuilt by the plugin -------
	// These carry no user data worth keeping; the plugin regenerates
	// them on the destination.
	// 'wordfence' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array(
	// 'wfhits', 'wflivetraffichuman', 'wftrafficrates', 'wfsnipcache',
	// 'wfreversecache', 'wffilechanges', 'wfknownfilelist',
	// 'wfpendingissues', 'wfissues', 'wfstatus', 'wfnotifications',
	// ),
	// 'reason' => 'Traffic/scan/cache runtime state; wordfence rebuilds it.',
	// ),
	// 'redirection' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'redirection_logs', 'redirection_404' ),
	// 'reason' => 'Hit/404 logs. NOTE: the 404 log feeds redirect suggestions -- export first if wanted.',
	// ),
	// 'wpforms-lite' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array(
	// 'wpforms_logs', 'wpforms_analytics_*', 'wpforms_product_events_queue',
	// 'wpforms_tasks_meta',
	// ),
	// 'reason' => 'Analytics/logs/queue runtime. wpforms_payments* still migrate.',
	// ),
	// 'surecart' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'surecart_telemetry_events' ),
	// 'reason' => 'Telemetry pings, not site data.',
	// ),
	// 'ai-engine' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'mwai_tasklogs', 'mwai_tasks' ),
	// 'reason' => 'Task queue/logs runtime. mwai_chats/files still migrate.',
	// ),
	// 'woocommerce' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array(
	// 'wc_admin_note*', 'wc_category_lookup', 'wc_customer_lookup',
	// 'wc_download_log', 'wc_order_coupon_lookup', 'wc_order_operational_data',
	// 'wc_order_product_lookup', 'wc_order_stats', 'wc_product_*_lookup',
	// 'wc_rate_limits', 'wc_reserved_stock', 'woocommerce_log',
	// 'woocommerce_sessions',
	// ),
	// 'reason' => 'Lookup tables (rebuilt by wc tool), logs, sessions, cart reservations. Orders/customers/products still migrate.',
	// ),
	// 'litespeed-cache' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'litespeed_*' ),
	// 'reason' => 'Page/avatar/image/URL caches, rebuilt by the plugin.',
	// ),
	// 'wp-rocket' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'wpr_rocket_cache', 'wpr_rucss_used_css' ),
	// 'reason' => 'Cache tables, rebuilt by the plugin.',
	// ),
	// 'wordpress-seo' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array(
	// 'yoast_indexable', 'yoast_indexable_hierarchy', 'yoast_migrations',
	// 'yoast_expiring_store', 'yoast_prominent_words', 'yoast_seo_links',
	// ),
	// 'reason' => 'Indexables/link index/migration state -- rebuilt by SEO reindex. yoast_seo_meta and yoast_primary_term still migrate.',
	// ),
	// 'relevanssi' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'relevanssi', 'relevanssi_log' ),
	// 'reason' => 'Search index + log, rebuilt by the plugin. relevanssi_stopwords (user config) still migrates.',
	// ),
	// 'accessibility-checker' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'accessibility_checker' ),
	// 'reason' => 'Scan results, regenerated by rescan.',
	// ),
	// 'phoenix-media-rename' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'pmr_status' ),
	// 'reason' => 'Rename-operation log.',
	// ),
	// 'wp-mail-smtp' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'wpmailsmtp_debug_events', 'wpmailsmtp_tasks_meta' ),
	// 'reason' => 'Debug log + task queue runtime.',
	// ),
	// 'mailin' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'mailchimp_jobs' ),
	// 'reason' => 'Sync job queue runtime. mailchimp_carts still migrates.',
	// ),
	// 'infinitewp' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'iwp_backup_status', 'iwp_processed_iterator' ),
	// 'reason' => 'Backup-job state from the old server, meaningless on the destination.',
	// ),
	// 'jetpack' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array( 'jetpack_sync_queue' ),
	// 'reason' => 'Sync queue runtime.',
	// ),

	// --- Migration Results Uncertain ------------------------------
	// Complex serialized definitions embedding field IDs or logic.
	// Rows are copied by default, but consider extracting to a single site
	// instead or remaking elements on the destination.
	// 'gravityforms' => array(
	// 'mode'   => 'include',
	// 'tables' => array( 'gf_*' ),
	// 'reason' => 'Migration results uncertain -- serialized form definitions may not resolve correctly. Extract to single-site or remake elements.',
	// ),

	// --- Unattributed / leftover runtime tables -------------------
	// Tables no installed plugin claims (slug keys are descriptive labels).
	// 'misc-runtime' => array(
	// 'mode'   => 'exclude',
	// 'tables' => array(
	// 'mediafromftp_log', 'asa_log',
	// 'wordbook_errorlogs', 'wordbook_postlogs',
	// 'wordbooker_errorlogs', 'wordbooker_postlogs', 'wordbooker_fb_friend_lists',
	// 'wpaicg_image_logs', 'wpaicg_promptbase_logs', 'wpaicg_token_logs',
	// 'et_social_stats',
	// ),
	// 'reason' => 'Log/stat tables with no live plugin owner.',
	// ),
);

// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine

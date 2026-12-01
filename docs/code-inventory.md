# merge-multisite — Code Inventory

Lookup reference for files, classes, and design decisions. For the phased plan
see `PLAN.md`; for coding standards see `docs/editor-coding-standards.md`.

## Overview

Standalone PHP CLI tooling (no WordPress runtime dependency) to audit a
WordPress multisite network and migrate it into a single-site WordPress
install. PHP 8.2+, Composer autoload `MergeMultisite\` → `src/`, tests under
`tests/Unit/` (PHPUnit 11), code style via `phpcs.xml` (WordPress standard +
Slevomat), static analysis via `phpstan.neon` (PHPStan 2.x).

Verify everything with: `composer test && composer phpcs && composer phpstan`.

## Entry points (`bin/`)

| File                                  | Purpose                                                                                                                                                                                                                                                                                         |
| ------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `bin/migrate.php`                     | Migration entry point: runs the implemented phases in dependency order (users → terms → media → posts). `--dry-run`, `--move-media-only`, `--site=`, `--migrate-admin-emails` (writes `destination.admin_user_email` onto the admin account — the production-finalizing step), `--config=`. Writes run reports to `var/reports/`, logs to `var/logs/`, ID-map snapshots to `var/state/`.                                  |
| `bin/site-audit.php`                  | Content/plugin-usage audit: scans posts across included sites, reports blocks/shortcodes/plugin footprints per page. Options: `--site=<id>`, `--all-sites`, `--post-types=…`, `--search=…`, `--config=<dir>`. Writes CSV + JSON + summary.md + XLSX to `var/reports/`, plus a needs-review CSV. |
| `bin/multisite-integrity-checker.php` | Read-only pre-flight audit: runs every `AuditCheckInterface` check. `--strict`, `--list-sites`, `--config=`. Writes Markdown + JSON to `var/reports/` and a media-recovery script to `var/`.                                                                                                    |
| `bin/harden-admin-id.php`             | Renumbers destination admin user away from ID 1 (run once, before migration; see `AdminIdRenumberer`) and/or renames its `user_login`/`user_nicename` to the configured `destination.admin_user_login` (`--rename-login` runs the rename alone; see `AdminAccountUpdater`).                             |
| `bin/reset-destination.php`           | Returns the destination DB to a known starting state: `--snapshot` dumps all `{prefix}*` tables to `var/state/destination-baseline.sql`; default drops them and re-imports that baseline (confirm prompt, `--yes` to skip); `--drop-only` empties the schema for `wp core install`. Uses resolved config credentials + `mysqldump`/`mysql`, no WP-CLI needed. |
| `bin/check-connections.php`           | Pre-flight connection check: verifies both source and destination databases and uploads directories simultaneously in one PHP process.                                                                                                                                                           |
| `bin/run-wpscan.php`                  | Optional wrapper around external `wpscan` CLI (Ruby gem) for vulnerability checks against a live URL.                                                                                                                                                                                           |
| `bin/template-screenshots.php`        | Plans and takes per-template screenshots via `shot-scraper` for visual before/after comparison (see `TemplateShotPlan`). `--site=<id>`, `--dry-run`, `--config=`. Writes `shots.yml` + PNGs to `var/reports/template-shots/`. |
| `bin/retag-templates.php`             | Repairs one SOURCE site: lists stale `wp_template`/`wp_template_part` rows owned by a dormant theme and retags them to the active stylesheet (`--apply`, optional `--only=<slug,...>` filter). Plain SQL on the source DB via `TemplateRetagger` — no WP-CLI needed. Supersedes `bin/retag-templates.sh`. |
| `bin/inspect-templates.php`           | Read-only template diagnostic: per SOURCE site dumps stylesheet/`template` options vs the header-resolved parent, every `wp_template`/`wp_template_part` row's name + `wp_theme` term + content preview + `wp:pattern`/`wp:template-part` refs, flagging OLD-FORMAT / STALE-TERM / NO-TERM rows and option mismatches. `--site=<id>`, `--config=`. Lists issue-free sites at the end and points to `docs/template-troubleshooting.md`. |
| `bin/bootstrap.php`                   | Not an entry point. Required first by every `bin/*.php`: loads the Composer autoloader and points PHP's error channel at `var/logs/php-errors.log` (all severities, stack traces untruncated, still echoed to STDERR).                                                                                |

## Configuration (`config/`)

`ConfigLoader` reads `config.php` (required) plus optional
`sites.php`, `option-keys.php`, `term-overrides.php`, `shortcode-ignore.php`,
`plugin-roles.php`, `divergent-options.php` and produces one `MergeConfig`.
All real config files are gitignored; each has a `*.sample.php` committed.

- `config.php` — DB endpoints, `destination_url`,
  `audit_excluded_post_types` (audit/report suppression only — does
  NOT stop migration), `migration_excluded_post_types` (the only thing
  that stops migration: junk/leftover types; everything else migrates),
  `excluded_post_statuses`, `term_merge_rule`, `main_site` (blog_id
  whose variant wins merge conflicts), `contact_page_paths`,
  `suppressions` (finding-suppression rules; merged with
  plugin-roles.php's `suppressions` section), `media_search_paths`,
  `spreadsheet_format`, `wpscan_api_token`, `author_mapping`
  (old user_login → destination user_login, or the token `'admin'` for
  `admin_user_id`; aliased users are not copied, their posts are
  attributed to the target).
- `sites.php` — per-site `include` bool + `category_name`/`category_slug`
  overrides, keyed by blog_id. `deleted` may appear on exported entries
  as an informational marker; it is ignored on load.
- `option-keys.php` — per-plugin option-key EXCEPTION list
  (`PluginOptionRule`). Options migrate by default; entries only say
  "not this one" or "only partly": `exclude`, `include_partial` +
  `exclude_subkeys`, `exclude_option_keys` for individual drops under
  an included prefix, `needs_adapter`. Credential-named options/sub-keys
  (`PluginOptionRule::isSensitiveKeyName` — password/secret/key/token/
  salt/nonce/license/credential as `_`-separated segments) DO migrate —
  the destination plugin needs them — but are flagged in the report so
  no secret travels invisibly. Runtime state never needs an entry:
  `PluginOptionRule::BUILT_IN_EXCLUDED_OPTION_PATTERNS`
  (Action Scheduler locks/demarkation, `_transient_*`/`_site_transient_*`
  cache rows) is applied by the migrator on every site.
- `shortcode-ignore.php` — shortcode tag names the audit should not report
  (prose/dump noise), one per line, brackets optional.
- `term-overrides.php` — manual term-label merge decisions.
- `plugin-tables.php` — per-plugin custom-table rules
  (`PluginTableRule`), the table-level counterpart of `option-keys.php`.
  INCLUDE-BY-DEFAULT: every custom `{prefix}{blog_id}_*` table on an
  included site migrates, active plugin or not; `exclude` is the only
  mode that drops data, plus a small built-in list
  (`PluginTableRule::BUILT_IN_EXCLUDED_TABLE_PATTERNS` — Action
  Scheduler logs/claims). Unattributed tables migrate as-is and are
  reported so nothing disappears silently.
- `plugin-roles.php` — overrides for `PluginUsageRollup`: add/extend
  `conflict_families` (`'-slug'` removes a built-in member), `signal_map`
  aliases, and `not_a_plugin` tokens; plus `detector_extras` —
  per-detector signature-table additions keyed by each detector's
  `category()` (`seo_plugin`, `form_plugin`, `gallery`, `shortcodes`);
  plus `suppressions` — plugin-specific finding suppressions (long form,
  or `'check' => array( slug, ... )` shorthand), merged with config.php's
  `suppressions`. Augments the built-ins.
- `divergent-options.php` — extra `wp_options.option_name` exclusions
  for the `divergent-site-options` check, on top of the built-in
  `EXCLUDED_OPTION_NAMES` list.

### DB endpoints (`src/Config/Endpoint/`)

`config.php` `"connection"` spec → `EndpointResolvers::forDriver()` → resolver
(`StaticEndpointResolver`, `LandoEndpointResolver`, `LocalEndpointResolver`)
→ `Endpoint` (host/port/socket) → `DatabaseConfig` → `Db\Connection` (PDO,
lazy). Adding a provider = one new resolver class + registration.

`Db\Connection` is `final`; its test-only `forTesting(PDO)` factory injects a
pre-built PDO (skipping the `mysql:` DSN path) so SQLite fixtures can drive
every consumer. It is driver-aware where SQL dialects differ:
`driverName()`, `tableExists()` (`information_schema` on MySQL,
`sqlite_master` on SQLite), and `insertIgnore()` (`INSERT IGNORE` /
`INSERT OR IGNORE`, used by `MigrationTable::record()`). Every MySQL
connect applies `WORDPRESS_SESSION_SQL_MODE` — strips the session
`NO_ZERO_DATE`/`NO_ZERO_IN_DATE` modes like wpdb does for WP itself, so
legitimate `'0000-00-00 00:00:00'` values (draft `post_date_gmt`,
`user_registered`, `comment_date_gmt`) insert instead of dying on
error 1292 under MySQL 8's default strict mode. Strict modes are kept
so real data problems still surface as errors.

## Audit pipeline (`src/Audit/`)

Flow: `AuditRunner` runs each `AuditCheckInterface` check →
`AuditFinding` list → `SuppressionFilter` applies `suppressions` from
config.php + plugin-roles.php (merged; a suppressed finding emits an
`audit.suppressed` summary, never dropped silently) →
`AuditReportWriter` renders Markdown + JSON.

Checks in `src/Audit/Checks/`:

- `MediaFileCheck` — missing files; name/content collisions.
- `OrphanedMediaFileCheck` — files with no attachment post.
- `OrphanedMetaCheck`
- `OrphanedPostAuthorCheck`
- `OrphanedPostParentCheck`
- `PluginDataCheck` — option-keys rules vs. real data.
  - Footprint probing is delegated to `PluginFootprintDetector`.
- `PluginTableCheck` — inventories every custom `{prefix}{blog_id}_*`
  table per site and classifies it active / inactive / unattributed /
  configured-include / configured-exclude. Everything migrates by
  default; the check exists so excludes stay an explicit choice, with
  paste-ready `plugin-tables.php` exclude suggestions for inactive and
  unattributed tables.
  - Table-to-plugin attribution is delegated to `PluginTableMatcher`
    (declared `$wpdb->prefix` literals win over slug-derived guesses).
- `PluginRepoCheck` — installed ∪ DB-active plugin slugs vs. the
  wordpress.org directory.
  - `plugin_information` API per slug; HTTP 404 = absent.
  - `premium_plugins` allowlist (plugin-roles.php) stays silent.
  - Injectable lookup keeps tests offline.
  - Offline/transport failure → `plugin-repo.skipped` info finding.
- `MenuWidgetIntegrityCheck`
- `UserConflictCheck`
- `TermCaseCollisionCheck` — previews `TermMergeResolver`.
- `TemplateSlugCollisionCheck` — same-slug wp_template/wp_template_part
  across sites; `main_site` wins.
- `ThemeResolutionCheck` — per-site theme health via
  `TemplateContextCollector`. `.option-mismatch` warning when the
  `template` option disagrees with the header-resolved parent
  (the split-resolution trap); `.dormant-rows` info listing
  unresolvable template rows (old `theme//slug` post_name format, or
  bare name tagged to an inactive/missing theme);
  `.classic-theme` info when the stylesheet ships no block templates.
  Every finding references `docs/template-troubleshooting.md`.
- `DivergentSiteOptionCheck` — autoloaded options that differ across
  sites.
  - Markdown shows 50; the uncapped option/value/site map rides the
    `.truncated` finding's context into the `divergent-options` tab of
    `integrity-*.xlsx`.
- `ContactPageDiscoveryCheck`
- `PodsDetectionCheck`
- `MalwareIndicatorCheck` — backed by pure `MalwareHeuristics`.
- `MediaFilenameCheck` — problematic filename characters (non-ASCII,
  spaces, Windows-illegal, length).
  - Suggested safe names via `MediaFilenameSuggester`.
  - Alt/caption/title/where-used context feeds the `media-filenames`
    xlsx tab.

## Content audit pipeline (`src/ContentAudit/`)

`PostScanner` queries `wp_{blogId}_posts` (+ postmeta grouped by post) with
`audit_excluded_post_types` / explicit `--post-types` → `ScannedPost` (content +
`meta` as `meta_key => string[]` — values are arrays) → each
`ContentDetectorInterface` emits labels under its category → `ContentAuditRow`
(one row per post: blog_id, domain, post_id, post_type, post_status,
post_title, slug, original_url, then one column per detector category).
`excluded_post_statuses` config is merged over a built-in trash/auto-draft
exclusion (`postStatusClause()`).

Gotcha: MySQL caps a prepared statement at ~65535 placeholders — always
chunk `IN (...)` ID lists (see `fetchMetaForPosts()`, 5000/batch); a single
unbounded IN over a large site's posts fails outright.

Detectors (`src/ContentAudit/Detectors/`):

- `BlockDetector` — `<!-- wp:ns/name -->` comments; `core/*` and legacy
  `core-embed/*` filtered unless constructed with `includeCoreBlocks: true`.
- `ShortcodeDetector` — `[tag ...]` names; strips `<pre>/<code>`, requires
  lowercase first letter, skips `] =>` dump keys, merges built-in
  `IGNORED_TAGS` with `config/shortcode-ignore.php`.
- `PageBuilderDetector` — Elementor/Divi/Beaver/10Web meta + content sigs.
- `FormPluginDetector` — known form-plugin shortcodes/meta/classes; generic
  `<form>` labels carry the `action` URL; core search forms skipped.
- `GalleryDetector`, `VideoEmbedDetector`, `SeoPluginDetector`,
  `EcommerceDetector` — signature-based detectors for those plugin families.
- `NavMenuItemDetector` — for `nav_menu_item` rows only: reads
  `_menu_item_*` meta to report the link target (`page #123`,
  `custom: url`, `archive: x`). Labels are menu targets, not plugins — the
  rollup skips this category.
- `NeedsReviewDetector` — derived category: page builders, slideshow
  shortcodes, ecommerce/LMS post types, and any non-core block namespace
  (a page full of `uagb/*` breaks if Spectra isn't installed).
- `DetectorExtras` — merge helpers for `plugin-roles.php`
  `detector_extras`: `patternMap` (label → regex[], appends; validates
  every merged pattern compiles under `/…​/i` and throws
  `InvalidArgumentException` naming the label + pattern, so a config
  regex typo like an unescaped `/` fails at startup instead of
  flooding "Unknown modifier" warnings and silently never matching),
  `tupleMap` (label → [meta_key, needle], replaces per label),
  `prefixMap` (prefix → label, replaces per prefix). The table-driven
  detectors (`SeoPluginDetector`, `FormPluginDetector`, `GalleryDetector`)
  merge extras over their built-in signature constants in the
  constructor; `ShortcodeDetector`'s `ignored_tags` extra merges into
  `ignoredShortcodes` at the call site in `bin/site-audit.php`.

`PluginUsageRollup` groups detector labels into plugin entities via
`SIGNAL_MAP` (token → `name` + `slugs` candidates), `NOT_A_PLUGIN`
(core/platform labels), then slug-prefix matching against installed plugins.
All three built-in lists are augmented by `config/plugin-roles.php`
(constructor arg). Output: `used` / `not_installed` / `not_detected`
(each entry carries `has_data` + footprint summary from the callable) /
`conflicts` (`CONFLICT_FAMILIES`: same-role plugins co-active per site —
SMTP, forms, SEO, comment spam, caching, image optimization, CDN,
security, backups, page builders).

## Migration support (`src/Migration/`, `src/Destination/`)

- `SiteSelector` — `wp_blogs` rows → `Site` objects merged with `sites.php`
  include/exclude + category overrides.
- `UserMigrator` — network users → destination, highest-role resolution
  (`RoleResolver`), same-login+email linking, conflict skipping, and
  `author_mapping` aliases (old login → destination login or the
  `'admin'` token; the account isn't copied, its posts land on the
  target via the IdMap).
  - Alias targets may be source users migrating in the same run: an
    unresolved target is deferred to a post-loop pass that retries
    after every user is mapped, then falls back to normal migration
    with a warning.
- `PluginInventory` — installed slugs from `wp-content/plugins/` on disk +
  per-site/network `active_plugins` (serialized options; `wp_sitemeta` for
  network-active).
- `PluginFootprintDetector` — probes a slug's spellings across wp_options,
  postmeta, post types, and custom tables; `describe()` renders one line.
- `UploadsPathResolver` — `_wp_attached_file` → absolute path, both modern
  (`uploads/sites/{id}/`) and legacy `blogs.dir` layouts.
- `MediaInventory` — per-site attachment collection: `_wp_attached_file`
  rows → `{found, missing}` with resolved disk paths, plus once-per-file
  fingerprinting (used by `MediaFileCheck`; `MediaMigrator` fetches its
  own post rows + meta so it can recreate the posts).
- `MediaCollisionPlan` — pure, DB-free dedup/rename decisions: groups files
  by basename or fingerprint, resolves destination-relative targets, and
  applies `{basename}_site{blog_id}.{ext}` renames (including `-{W}x{H}`
  thumbnail variants).
- `MediaFilenameSuggester` — pure filename hygiene: `problems()`
  catalogs URL/browser/Windows-illegal characters (non-ASCII, `<>:"/\|?*`,
  spaces, control chars, trailing dots, reserved device names, >150 chars);
  `suggest()` proposes a safe name (strips upload dates/timestamps and
  `-e{unix_ms}` suffixes, replaces illegal chars, caps at a word boundary,
  falls back to alt → caption → title for generic names). Shared by
  `MediaFilenameCheck`; the migrator never renames on its own.
- `MediaMigrator` — Phase 4 (§7.2): copies files (fingerprint dedup +
  collision renames, destination-aware), recreates `attachment` posts +
  postmeta (`_wp_attached_file`/`_wp_attachment_metadata` rewritten via
  `SerializedDataRewriter`), records mappings in IdMap/MigrationTable.
  Missing generated size variants warn once per attachment (basename
  list kept in the message) rather than once per file — regenerable
  source drift, often 8+ sizes per image. The run's final log line
  prints the destination attachment IDs plus the `wp media regenerate`
  command when variants were missing.
  Pure planning (`planTargets`, `rewriteAttachmentMetadata`,
  `variantBasenames`, `collisionAlternatives`) unit-tested; the DB +
  filesystem execution paths are exercised end-to-end by
  `tests/Integration/MediaMigratorEndToEndTest.php` on the SQLite fixture
  schema.
- `PostMigrator` — Phase 5 (§7.1): copies posts/pages/CPTs + postmeta +
  term_relationships. Destination slug dedup (WP-style `-2`/`-3`) +
  `/contact/` canonicalization via `ContactPageCanonicalizer`
  (`destinationSlug()` is public pure logic, unit-tested); block
  attributes remapped via `BlockAttributeRewriter` (`ref`→post,
  `id`/`ids`→attachment); `_thumbnail_id` remapped via IdMap; every
  post gets its site category + original categories/tags (deduped on
  destination term_taxonomy_id — a source category sharing the site's
  normalized name merges onto the site-category tt, so the
  site-category insert must not re-add it); two-pass
  parent fixups (posts + attachment parents MediaMigrator deferred);
  per-site `term_taxonomy.count` refresh; trash discarded (counted as
  `trash_skipped`), drafts migrate, `future` posts listed in
  `future_posts` for the §7.1 schedule-future-posts workflow.
  Type exclusion comes only from `migration_excluded_post_types`
  (+ built-ins owned by other phases) — `audit_excluded_post_types` is
  audit-only and does not block migration.
  Idempotent via 'post' entries in IdMap/MigrationTable.
- `MenuInventory` — per-site `nav_menu` terms + `nav_menu_item` posts with
  their `_menu_item_*` meta (type/object/object_id/url/parent) and menu
  `term_taxonomy_id`; shared by `MenuWidgetIntegrityCheck`/`MenuMigrator`.
- `WidgetInventory` — parses `sidebars_widgets` + all `widget_%` options
  (`{sidebars, sidebars_corrupt, widget_options}`); `parseWidgetId()` splits
  `{type}-{index}` IDs. Shared by `MenuWidgetIntegrityCheck`/`MenuMigrator`.
- `PostHierarchyResolver` — `slugPath()` walks same-post-type
  `post_parent` chains into `parent/child` paths; `PostScanner` uses it for
  `ContentAuditRow.path` → accurate `original_url`.
- `CommentQueryHelper` — keyset-paginated comment batches +
  chunked `commentmeta` fetching (mirrors `PostQueryHelper`).
- `CommentMigrator` — Phase 6 (§7.4): copies comments + commentmeta.
  - `comment_post_ID` resolves through the posts IdMap.
    Attachments are the fallback.
  - Registered `user_id` resolves through the users IdMap.
    Unmapped users fall back to guest 0, counted.
  - Threaded `comment_parent` is fixed in a per-site second pass,
    like `PostMigrator`'s post_parent.
  - Approval policy:
    - approved (`'1'`) and pending (`'0'`) migrate;
    - spam and trash are discarded and counted
      (`spam_skipped`/`trash_skipped`), never silent;
    - comments on unmigrated posts are dropped and counted
      (`comments_post_unmapped`).
  - Commentmeta copies through `SerializedDataRewriter::rewriteAny()`.
    Serialized `comment_id`/`user_id` references (Akismet
    `akismet_history`) are remapped.
    Non-ID integers are left untouched.
  - Idempotent via 'comment' entries in IdMap/MigrationTable.
- `MenuMigrator` — Phase 7 (§7.5): copies nav menus as DATA.
  - Menus arrive as nav_menu terms + nav_menu_item posts +
    wp_navigation block menus.
  - They are deliberately not assigned to any theme location.
  - `_menu_item_object_id` is remapped by type.
    post_type resolves through the posts/attachments IdMaps.
    taxonomy resolves through the terms IdMap.
  - `_menu_item_menu_item_parent` is fixed in a per-site second pass.
  - nav_menu term relationships and counts are written.
  - wp_navigation `ref`/`id`/`ids` block attributes go through
    `BlockAttributeRewriter`.
  - The report carries an `overview` tree (labels, targets, nesting
    per site) for `MenuOverviewReportWriter`.
  - Idempotent via 'nav_menu', 'nav_menu_taxonomy', 'menu_item', and
    'wp_navigation' entries.
- `WidgetMigrator` — Phase 7 (§7.5): copies classic widget storage as
  inactive/orphaned data.
  - `widget_{type}` instances are renumbered past the destination's
    current max per type.
    Cross-site collisions are avoided.
    The destination's own widgets are preserved.
  - The Navigation Menu widget's `nav_menu` term id is remapped via
    IdMap.
  - `sidebars_widgets` gains one namespaced area per source sidebar
    (`site{blogId}_{sidebarId}`, incl. the source's
    `wp_inactive_widgets`).
    Destination areas stay untouched.
  - Corrupt sidebars skip the site and are reported.
  - Idempotent via 'widget' and 'sidebars_widgets' entries.
- `OptionsMigrator` — Phase 7 (§7.5): migrate-by-default for every
  `wp_options` row.
  - Built-in never-migrate list: destination identity, install state,
    runtime/transients, filesystem paths, and options owned by other
    phases (widgets, active_plugins union, theme/front-page decisions,
    `{prefix}user_roles`).
  - option-keys.php rules: exclude, include_partial sub-key
    stripping, exclude_option_keys, needs_adapter reporting.
  - Cross-site conflict resolution: main_site wins, else lowest
    blog_id.
    Identical values are merged.
    Every divergence is recorded.
  - `site_icon`/`default_category` IDs are remapped.
  - Sensitive-named options and sub-keys are flagged.
    They still migrate, never silent.
  - Idempotent via 'option' entries (site ID 0, keyed by option name).
- `ContactPageCanonicalizer` — shared "contact" slug detection
  (`isContactLike()`/`candidateClause()`) + variant→`/contact/` mapping
  (`isVariant()`/`canonicalPath()`); used by `ContactPageDiscoveryCheck`.
- `RedirectMap` — builds the old-permalink => new-permalink map for
  every migrated post.
  - Old URLs come from source hierarchy (PostHierarchyResolver).
  - New URLs come from destination rows + IdMap, so contact
    canonicalization and `-2` dedupes are reflected exactly.
  - Produces the exported `entries` plus the `host|path => new_url`
    and `?p=` lookup maps Phase 8 consumes.
- `UrlRewriter` — pure string rewriter for one text value.
  - Matches `http(s)://` and JSON-escaped `http(s):\/\/` tokens.
  - Resolution order: redirect-map hit → `?p=`/`page_id`/
    `attachment_id` query remap → uploads-path transform (modern
    `sites/{id}`, bare main-site, legacy `blogs.dir`/`files/`, with
    the old→new file rename map) → domain-collapse fallback.
  - Emits the destination scheme, so `http://` source links upgrade
    to `https://`. Foreign hosts return untouched.
  - Per-run replacement counters in `stats`.
- `UrlRewriteMigrator` — Phase 8 (runs last).
  - Builds the redirect + media maps (media renames reconstructed by
    diffing source vs. destination attachment meta).
  - LIKE-scans destination posts/postmeta/options rows for source
    domains and rewrites in place.
  - SerializedDataRewriter keeps serialized byte lengths valid.
  - Writes the 6 redirect files via RedirectMapBuilder when
    `generate_redirect_files` is on.
  - Resumable by nature: rewritten rows no longer match the domain
    filter, so an interrupted run re-scans and finishes what is left.
- `RedirectMapBuilder` — pure redirect-map formatters for all 6 exports
  (JSON, Markdown, Redirection CSV, Yoast CSV, .htaccess, nginx.conf) +
  `writeAll()`.

## Plugin tables

Generic custom-table migration (PLAN.md §7.5). No per-plugin adapters:
one engine copies every custom table on an included site —
include-by-default — and remaps only obvious ID pointers. Only
exclude-mode `plugin-tables.php` rules drop tables.

- `PluginTableInventory` — lists a site's non-core tables with row
  counts (exact on SQLite, approximate on MySQL).
- `PluginTableMatcher` — attributes a table's base name to plugin
  slug(s): `$wpdb->prefix` literals declared in plugin source
  (`PluginInventory::declaredTableNames`) win over slug-spelling
  guesses. Shared by `PluginTableCheck` and `PluginTableMigrator`.
- `PluginTableMigrator` — runs before `PostMigrator` in `bin/migrate.php`.
  - Copies all custom tables by default. When the destination table does
    not yet exist, it is created directly from the source table's schema,
    allowing plugin update routines (dbDelta) to reconcile drift on activation.
  - Copies rows in bulk (200-row multi-row INSERTs) over the
    source/destination column intersection.
  - Keeps a row's primary key when free; allocates `MAX(pk)+1`-style
    fresh IDs on collision for numeric primary keys so two source sites
    cannot overwrite each other. Kept IDs are reserved before collisions
    are allocated. Non-numeric primary key collisions (e.g. string config
    keys) are kept from destination and duplicate source rows are skipped.
  - Records every ID in `IdMap` under `pt_{base}` (siteId = blog_id)
    plus `MigrationTable` for resume; already-mapped rows are skipped.
  - Remaps obvious pointers only: `user_id`-style columns → user IdMap,
    `blog_id` → 1, `{x}_id` → a uniquely matching plugin table
    (same-plugin matches preferred), `parent_id` in `*_meta` tables →
    the described table. Ambiguous or unmatched columns are reported,
    never guessed; serialized/JSON blobs are copied byte-identical.
  - Tables whose names look like submission/entry stores
    (`submit|entr|response|log`) produce a report warning suggesting a
    plugin-UI export for the user's records.
- `BlockAttributeRewriter` — rewrites `<!-- wp:name {json} -->` block
  attributes (default `ref`) via `IdMap` for PostMigrator/MenuMigrator.
- `ShortcodeIdRewriter` — remaps attachment IDs inside whitelisted
  core shortcodes only: `[gallery ids=]`/`include=`, `[playlist ids=]`
  (comma lists), `[caption id="attachment_N"]`.
  - Same `($content, $blogId, $idMap)` contract as the block rewriter.
  - Applied by PostMigrator after media runs, so mappings exist.
  - `stats` counts remapped/unmapped IDs; unmapped IDs are left in
    place and surface as a post-migration warning.
- `GuidGenerator` — destination post GUIDs: `?p={id}` for posts, uploads
  URL for attachments.
- `TermMergeResolver` + `TermMergeGroup` — pure, DB-free case-collision
  merge decisions (shared by the audit check and the future TermMigrator).
- `SitesPhpExporter` — Site list → paste-ready `sites.php` source
  (deleted sites included, marked `include=false` + `deleted=true`).
  Emits phpcs-clean tab-indented multi-line arrays, so generated
  output lints clean when used as config/sites.php directly.
- `Destination/AdminIdRenumberer` — SQL to move the admin off user ID 1.
- `Destination/AdminAccountUpdater` — destination admin identity:
  - validates the configured `admin_user_login`;
  - UPDATEs `user_login` + `user_nicename` directly (WordPress
    refuses login changes through wp-admin/WP-CLI);
  - `setEmail()` for the `admin_user_email` finalize step.
- `Destination/DestinationReset` — baseline snapshot/restore for the
  destination DB:
  - prefix-filtered table listing (MySQL `SHOW TABLES`, SQLite
    `sqlite_master`);
  - prefixed-table drop (FK checks off);
  - `mysqldump`/`mysql` command builders (host+port or socket;
    password via `MYSQL_PWD`, never `--password` on the command line).
- `TemplateInventory` — wp_template/wp_template_part rows per site, each
  with its `wp_theme` term (active stylesheet, stale theme, or
  "plugin/file") and post_content.
- `TemplateContext` + `TemplateContextCollector` — per-site template
  environment; the collector reads options/posts and theme files:
  - stylesheet/parent, show_on_front, front/posts page;
  - child+parent theme template slugs;
  - part→template usage map, slug→URL map.
  Parent theme comes from the child theme's `Template:` style.css
  header, not the `template` option (which can be stale after a
  manual theme switch — the raw option is kept on the context so
  the bin scripts can warn on mismatch).
- `TemplateShotPlan` — pure shot planner for `bin/template-screenshots.php`;
  shoots only templates/parts that actually render on a reachable page.
- `TemplateRetagger` — plans and applies retagging of dormant
  `wp_template`/`wp_template_part` rows to the active stylesheet on
  one source site, behind `bin/retag-templates.php`. Retags
  `post_name`, the `wp_theme` term relationship, and
  `_wp_page_template` refs.
  - `theme//slug` is the template *ID* format, not the `post_name`
    format: resolution matches `post_name = bare slug` + `wp_theme`
    term = theme. Two dormant shapes are detected: `post_name` still
    holding the whole `oldtheme//slug` ID (early-FSE storage), and a
    bare `post_name` whose `wp_theme` term is not the active
    stylesheet (or missing). Retagging normalizes `post_name` to the
    bare slug and points the term at the active theme; rows that are
    already live (bare + active term) are never touched.
- `PageTemplateResolver` — per-post template resolution
  (`_wp_page_template` or hierarchy) + status for the audit's
  `template`/`template_status` columns.
  Sites whose effective theme has no `templates/index.html` (child
  or parent) are labeled `classic theme`/`classic-theme` instead of
  guessing.
- `TemplatePartRefs` — parses `wp:template-part` slug refs out of block
  markup (DB rows and theme .html files).

## Reports (`src/Report/`)

- `AuditReportWriter` — findings → Markdown + JSON.
- `DivergentOptionsReportWriter` — the uncapped divergent-options map →
  `integrity-*.xlsx` "divergent-options" tab (option_name / key / value /
  site_ids); falls back to same-named CSV when ext-zip is missing.
  Options whose values are all serialized arrays are exploded into one
  row per *diverging* sub-key (identical keys skipped, missing keys
  shown `(absent)`); scalar options stay one row per whole value.
  .xlsx rows are height-capped at 4″ (`MAX_ROW_HEIGHT_PT`).
- `ContentAuditReportWriter` — rows → CSV, JSON, `-summary.md`, `.xlsx`
  (PhpSpreadsheet: wrapped text, ~5"-capped widths, bold filtered header,
  `blog_id`+`original_url` frozen; skipped when ext-zip is missing).
  Summary renders the `## Plugin usage` section first (used /
  not-installed / never-detected split by has_data / role conflicts).
- `NeedsReviewReportWriter` — focused CSV of pages needing manual edits:
  original URL, guessed destination URL, plugin labels, raw data via
  `RawContentExtractor`.
- `MissingMediaCopyScriptWriter` — missing-media findings + configured
  `media_search_paths` → bash `install -D` recovery script.
- `MediaFilenameReportWriter` — media-filename findings → spreadsheet:
  appends a `media-filenames` tab to the integrity .xlsx (same workbook
  as `divergent-options`), CSV fallback when ext-zip is missing.
  Columns: site/attachment/file/issues/suggested name+source/alt/
  caption/title/where-used.
- `SpreadsheetRowHeight` — shared .xlsx row-height cap (4″): estimates
  wrapped lines per cell and fixes the row height only when content
  would exceed the cap; applied by both report writers on every
  worksheet.
- `MenuOverviewReportWriter` — renders MenuMigrator's `overview` data
  into `menus-overview.md` (indented tree) and `menus-overview.json`.
  The overview holds per-site menus: labels, targets, nesting, and
  source IDs.
  It is the §7.5 manual-rebuild reference.
  Pure formatting.
  `tree()` builds the parent/child nesting sorted by menu_order.
- `PostMigrationTodoWriter` — renders the run's decisions into
  `var/reports/to-do-list.md` (PLAN.md §10).
  - Destination admin URL.
  - Permalink-flush step.
  - Static-front-page step.
    The migrated front page's destination post ID comes from the
    options report's `front_page`.
  - Theme step.
  - Per-plugin install commands for `active_plugins_union`:
    `wp plugin install <slug> --force` and
    `wp plugin install <slug> --force --activate`.
  - Paths of every report and log written this run.
  Pure formatting, unit-tested.

## Support (`src/Support/`)

`CliArguments` (`--key=value`/`--key value`/`--flag` parsing), `Logger`
(STDOUT/STDERR + `var/logs/`), `FileHasher`/`FileFingerprint` (size+hash
media dedup), `CliUsage` (per-entry-point `Usage:` line every run +
full docblock on `--help`, parsed from the file's own docblock so the
text never drifts).

## Tests

`tests/Unit/` mirrors `src/`. Key convention: `ScannedPost` meta fixtures
are `meta_key => array('value')` — scalars make `metaValue()` return the
first character. `tests/bootstrap.php` sets up the autoloader.

`tests/Support/` holds the SQLite test harness that lets DB-bound classes
run their real SQL against a throwaway in-memory database instead of the
configured Source/Destination: `WpTestSchema` builds
WordPress-shaped schemas (`wp_posts`, `wp_postmeta`, `wp_terms`,
`wp_term_taxonomy`, `wp_term_relationships`, `wp_options`, `wp_comments`,
`wp_commentmeta`, plus `{prefix}{blogId}_*` multisite variants and the
network `users`/`usermeta`/`blogs`/`sitemeta`) on `new PDO('sqlite::memory:')`
with row-insert helpers, and `SqliteTestCase` skips cleanly when pdo_sqlite
is absent while providing connection/config factories.

`tests/Integration/` exercises the DB-bound classes against those
fixtures (they never touch configured Source/Destination databases).
Covered end-to-end:
- inventory queries: `MediaInventory`, `MenuInventory`,
  `WidgetInventory::collect`;
- chunked meta fetching: `PostQueryHelper`, `CommentQueryHelper`,
  incl. the 5000-id IN() boundary;
- `MigrationTable`: dialect-split DDL + `INSERT OR IGNORE`
  idempotency;
- `MediaMigrator`: collision renames + variants, hash dedup, dry-run,
  resume;
- `PostMigrator`: slug dedup, contact canonicalization,
  `_thumbnail_id`/block remapping, parent fixups, term counts,
  trash/future, dry-run, resume;
- `CommentMigrator`: post/user/parent IdMap remapping, threaded
  second-pass fixups, spam/trash discard + counts, comments on
  unmigrated posts dropped + counted, serialized commentmeta
  rewriting, dry-run, resume;
- `MenuMigrator`: nav_menu terms, item target remapping by type,
  second-pass item parents, orphaned items, wp_navigation block refs,
  trash discard, overview tree, dry-run, resume;
- `WidgetMigrator`: cross-site instance renumbering, nav_menu widget
  term remap, namespaced sidebars, corrupt-data skip, dry-run, resume;
- `OptionsMigrator`: migrate-by-default, built-in + rule exclusions,
  include_partial stripping, conflict resolution incl. main_site, ID
  remapping, sensitive flagging, destination upsert, dry-run, resume.

`MenuOverviewReportWriter`'s tree building and Markdown rendering are
unit-tested.

# Code Review — 2026-11-13

## Summary

- Scope: Verification of destination database after migration, analysis of testing errors reported on `https://destination.lndo.site/`, and review of template resolution, block attribute rewriting, navigation menus, and form plugins.
- Date: 2026-11-13
- Status counts: 12 Items (CR-501 through CR-512)

## Decisions / Constraints

- The migration tool operates strictly on the database and uploads directory.
- Plugins (the PHP files themselves) are not exported or installed by merge-multisite. Destination plugins are installed and activated by hand on the destination site, as recorded in `PLAN.md` §2 and output in `var/reports/to-do-list.md`.
- Merge Multisite v1 migrates standard WordPress core tables (`users`, `usermeta`, `posts`, `postmeta`, `terms`, `term_taxonomy`, `term_relationships`, `comments`, `commentmeta`, `options`). Custom database tables are not migrated without a dedicated plugin adapter in `src/Plugins/`.
- Rebuilding or converting contact forms across plugins is an intentional manual step per `PLAN.md` §7.1 and §8.
- The destination database credentials and configuration remain secret per `AGENTS.md`.

## Unified Action Checklist

- CR-501 — Status: Open · Priority: HIGH
  - **Finding.** Contact forms fail to render on `https://destination.lndo.site/contact/`, displaying "Unable to read published form data" after the user manually installed the WS Form plugin.
  - **Why it happened.**
    1. WS Form stores form definitions, fields, settings, and form submissions in custom database tables (`{prefix}{blog_id}_wsf_form`, `_wsf_form_folder`, `_wsf_form_meta`, `_wsf_form_stat`). It does not store form structures in `wp_posts` or `wp_options`.
    2. On source site 20 (`website-tech`), form ID 1 ("Contact George") exists in table `wp3_20_wsf_form`.
    3. In `config/option-keys.sample.php`, `ws-form` was configured only under `wp_options` rules (`ws_form_*`). Because Merge Multisite v1 does not migrate custom tables, table `wp3_20_wsf_form` was never exported or copied.
    4. When WS Form was installed and activated on destination, it created empty tables (`wpdhweif_wsf_form`, etc.).
    5. The migrated Contact page (destination post ID 496) contains the block `<!-- wp:wsf-block/form-add {"form_id":"1","form_element_id":""} /-->`.
    6. WS Form queries `wpdhweif_wsf_form` for `id = 1`, finds no rows, and outputs "Unable to read published form data".
    7. No plugins were blocked from export. Merge Multisite does not export or install plugin files; it reports the union of active source plugins in `var/reports/to-do-list.md`.
  - **Correction needed.**
    - Short term (manual): Export the form JSON from the source site via WP Admin (WS Form → Forms → Export) on `https://website-tech.lc.lndo.site/wp-admin/`, then import it into WS Form on `https://destination.lndo.site/wp-admin/`. Verify the imported form ID matches `form_id="1"` or update the block on the Contact page.
    - Long term (tooling): If WS Form is retained as the standard form plugin, create a `WsFormAdapter` in `src/Plugins/` to copy form definitions from `{prefix}{blog_id}_wsf_form` into `{dest_prefix}wsf_form`. If standardizing on another form plugin (such as SureForms), rebuild the form in that plugin as planned in `PLAN.md` §7.1.

- CR-502 — Status: Open · Priority: HIGH
  - **Finding.** The header on `https://destination.lndo.site/contact/` renders the site logo, site name, and search bar, but the navigation menu is completely missing.
  - **Why it happened.**
    1. In the destination database, the active `header` template part (post ID 595) contains: `<!-- wp:navigation {"ref":1409} /-->`.
    2. Post ID 1409 was the ID of the `wp_navigation` post ("Top menu") on source site 20.
    3. On destination, that navigation menu was migrated as post ID 1208.
    4. Post ID 1409 does not exist on destination.
    5. WordPress Gutenberg cannot resolve `{"ref":1409}` and renders an empty navigation block.
    6. This happened because `PostMigrator` migrated `wp_template_part` posts before `MenuMigrator` migrated `wp_navigation` posts.
    7. In addition, `PostMigrator` only looked up `'ref'` under entity type `'post'`, whereas `MenuMigrator` registered navigation menu IDs under entity type `'wp_navigation'`.
    8. `MenuMigrator` never rewrote `wp:navigation` block attributes in existing template parts.
  - **Correction needed.**
    - Short term (database fix): Update post ID 595 and post ID 578 (`complementary-header`) in destination `wp_posts` to replace `{"ref":1409` with `{"ref":1208`. Also update post ID 1121 (`header-2`) to replace `{"ref":1255` with `{"ref":1308`.
    - Long term (migrator fix): See CR-505 below for automated remapping.

- CR-503 — Status: Open · Priority: MEDIUM
  - **Finding.** In Twenty Twenty-Five (TT5) and the `website-tech` child theme, the header container has classes `has-primary-light-background has-base-background-color has-background`. The class `.has-base-background-color` has `!important` background color styling, causing unwanted background colors to bleed into the header and navigation menu links.
  - **Why it happened.**
    1. The header template part (post ID 595) has `"backgroundColor":"base"`, which generates the `.has-base-background-color` utility class.
    2. An earlier version of `~/sites/website-tech/style.css` (present in `destination-wp` as of Nov 6) had broad `:is(:root, body) :is(..., .has-base-background-color) { ... & a { background-color: var(--accent-lighter) !important; } }` rules.
    3. The user has recently updated `~/sites/website-tech/style.css` (lines 100-131) to remap the CSS variables (`--wp--preset--color--base: var(--bg-light);`) and eliminate the legacy `!important` overrides.
    4. Destination `destination-wp/wp-content/themes/website-tech/style.css` has not yet received the latest `style.css` from `~/sites/website-tech/style.css`.
    5. Furthermore, `destination-wp`'s database option `template` is still set to `twentytwentyfour`, even though `style.css` declares `Template: twentytwentyfive`. As documented in `docs/template-troubleshooting.md`, WordPress does not update the database `template` option when `style.css` is edited; it requires an explicit update.
  - **Correction needed.**
    - Copy the latest `style.css` from `~/sites/website-tech/style.css` into `~/sites/destination-wp/wp-content/themes/website-tech/style.css`.
    - In `~/sites/destination-wp`, update the database template option: `wp option update template twentytwentyfive`.
    - Flush the cache: `wp cache flush`.

- CR-504 — Status: Open · Priority: HIGH
  - **Finding.** The destination main page (`https://destination.lndo.site/`) does not show any header or footer.
  - **Why it happened.**
    1. In destination `wp_options`, `show_on_front` is still `posts` and `page_on_front` is `0`.
    2. The post-migration setup step in `var/reports/to-do-list.md` ("Homepage (Settings → Reading)") has not yet been executed on the destination site.
    3. Because `show_on_front` is `posts`, WordPress resolves the root URL to the blog posts index template (`home`).
    4. In destination `wp_posts`, post ID 308 is the `home` template (migrated from site 1).
    5. Post ID 308 contains: `<!-- wp:template-part {"slug":"header","theme":"twentytwentyfive","tagName":"header"} /-->` and `<!-- wp:template-part {"slug":"footer","theme":"twentytwentyfive","tagName":"footer"} /-->`.
    6. Because the active theme is `website-tech` (parent `twentytwentyfour`), WordPress looks for template parts owned by `twentytwentyfive`, finds none, and renders an empty header and empty footer.
    7. The intended homepage is post ID 495 ("Unlock Your Course's Potential", from site 20).
    8. Direct request to `https://destination.lndo.site/home/` renders the page with both header and footer intact.
  - **Correction needed.**
    - Run the post-migration commands in `~/sites/destination-wp`:
      `wp option update show_on_front page`
      `wp option update page_on_front 495`
      `wp cache flush`
    - Also rewrite the hardcoded `"theme":"twentytwentyfive"` attributes in template post ID 308 to `"theme":"website-tech"` (or remove the `"theme":` attribute) so that the blog index template can render properly if used.

- CR-505 — Status: Open · Priority: HIGH
  - **Finding.** `BlockAttributeRewriter` only runs inline during post insertion in `PostMigrator`. Forward references and cross-phase block references are left unmapped.
  - **Why it happened.**
    1. In `PostMigrator`, posts are migrated in ascending ID order. When post A references post B via `<!-- wp:block {"ref":1687} /-->`, post B has not been inserted into `IdMap` yet if its ID is higher.
    2. Example: Post ID 520 references reusable block ID 1687 (`gl-article-close`). Post 1687 was migrated as destination post ID 521. Because 1687 was inserted after 520, the ref was never rewritten.
    3. `wp_navigation` posts are migrated in Phase 7 (`MenuMigrator`), after `PostMigrator` (Phase 5). Any `<!-- wp:navigation {"ref":...} /-->` in a `wp_template_part` or post cannot resolve at `PostMigrator` time.
    4. `PostMigrator` only configured `'ref' => 'post'`, while `MenuMigrator` registered its IDs under `'wp_navigation'`.
  - **Correction needed.**
    - Add a second pass in the migration pipeline: after both `PostMigrator` and `MenuMigrator` have finished, run a block-attribute fixup pass across all migrated posts, pages, templates, and template parts.
    - Remap `'ref'` against both the `'post'` and `'wp_navigation'` entity types in `IdMap`.
    - Add integration tests covering forward block references and navigation menu references inside template parts.

- CR-506 — Status: Open · Priority: MEDIUM
  - **Finding.** Template slug collisions between subsites resulted in site 1's templates overwriting or displacing site 20's templates.
  - **Why it happened.**
    1. Both site 1 and site 20 had templates named `home`, `page`, `single`, and template parts named `header` and `footer`.
    2. Site 1's `home` template became destination post ID 308 (`home`), while site 20's `home` template was renamed to destination post ID 579 (`home-2`).
    3. Site 1's templates contained hardcoded `"theme":"twentytwentyfive"` attributes inside block comments, while site 20's templates contained `"theme":"website-tech"`.
    4. When site 1's template won the slug `home`, any request falling back to `home` attempted to load `twentytwentyfive` template parts, which are missing under `website-tech`.
  - **Correction needed.**
    - Ensure `main_site => 20` (or the chosen primary design site) is set in `config.php` so that the primary site's templates win the canonical slugs (`home`, `header`, `footer`).
    - Add an automated rewrite step in template migration that updates any hardcoded `"theme":"<old-theme>"` attribute in `wp_template` and `wp_template_part` block comments to match the destination stylesheet or removes the `"theme":` attribute so it inherits the active theme.

- CR-507 — Status: Open · Priority: LOW
  - **Finding.** Destination site categories (e.g. `George Lerner - Website Tech`, `WP Website Mastery`) were added as term relationships to `wp_template` and `wp_template_part` posts in `wp_term_relationships`.
  - **Why it happened.**
    1. In `PostMigrator`, `writeRelationships()` automatically attaches the site's top-level category (`$siteCategoryTtId`) to every post migrated by `PostMigrator`.
    2. `PostMigrator` does not filter out `wp_template` and `wp_template_part` from site-category assignment.
    3. While WordPress block-template resolution ignores taxonomy terms other than `wp_theme` and `wp_template_part_area`, assigning content categories to internal block templates creates unnecessary database clutter.
  - **Correction needed.**
    - In `PostMigrator::migrate()`, exclude `wp_template` and `wp_template_part` from receiving the site category term relationship.
    - Add a unit/integration test verifying that block templates and template parts only receive their native theme and template-part-area terms.

- CR-508 — Status: Open · Priority: LOW
  - **Finding.** No inventory exists of the CSS custom properties and hard-coded color values used across migrated content.
  - **Why it matters.** Pages, templates, and template parts may reference `var(--something)` or carry literal `#hex`/`rgb()`/`hsl()`/`oklch()` colors that only resolve correctly under the source theme's stylesheet. When the destination theme differs, those colors silently fall back or disappear.
  - **Future use.** The author intends to make an app to let user assign Guaranteed-Contrast Color Engine (GCE) variables to each discovered color so hard-coded site colors can be reworked into theme variables.
  - **Correction needed (not yet implemented).**
    - Add an audit/migration step that scans all migrated content (posts, `wp_template`, `wp_template_part`, block attributes, inline styles, and stylesheet files where relevant) and produces a report listing:
      - every referenced CSS variable name (`var(--...)`), and
      - every literal color found: HEX (`#rgb`, `#rrggbb`, `#rrggbbaa`), `RGB()`, `RGBA()`, `HSL()`, `HSLA()`, and `OKLCH()`/`OKLAB()` values.
    - Group findings by variable/color value and by post/template so duplicates collapse.
    - Leave the report as input for a later pass that maps each entry to a GCE theme variable.

- CR-509 — Status: Open · Priority: HIGH
  - **Finding.** `PluginTableMigrator` aborts the whole migration with `SQLSTATE[23000]: 1062 Duplicate entry '84-1' for key 'wpdhweif_wordbooker_userstatus.PRIMARY'`. `wordbooker_userstatus` has a composite (multi-column) primary key, and composite keys get no dedup handling at all.
  - **Why it happened.**
    1. In `migrateTable()` (`src/Migration/PluginTableMigrator.php` line 264), `$pkColumn` is set only when both source and destination report exactly one primary-key column. For a composite PK it stays `null`, so `$pkInCommon` is false and every row flows straight into `bulkInsert()` with no collision check.
    2. Checking raw source key values would not be enough even if it existed. The remappers rewrite `blog_id` to 1 and `user_id` through the user IdMap after the keep/skip pass runs. Two source rows like `(84, 7)` and `(84, 20)` collapse to `(84, 1)` on the destination. The dedup check must run on post-remap row values.
    3. Every included site writes to the same destination table (`siteTable($base, 1)`), so composite keys from different source blogs converge on one key space.
    4. The exception propagates out of `migrateTable()` and aborts the entire run at the plugin-tables phase (`bin/migrate.php` line 166). Correction (2026-11-30, verified): the rollback did NOT undo site 1's earlier tables. `createTableLike()` issues `CREATE TABLE`, and MySQL implicitly commits around DDL — each "created destination table" line in the log silently committed all prior inserts. The last implicit commit happened at `wpdhweif_wordbooker_userstatus`'s own CREATE, so everything through `wordbooker_userdata` survived; only the failed `userstatus` insert rolled back. The real damage is that `userstatus` stayed empty, sites 2+ never ran, and the posts/comments/menus/widgets/options/URL phases never ran. Note this also means the current "one transaction per site" is already broken in practice — DDL commits inside it.
  - **Audit of every other destination write path** (done 2026-11-30):
    - `term_relationships` composite PK `(object_id, term_taxonomy_id)`: safe. `PostMigrator::writeRelationships()` dedupes via `$seen`, `MenuMigrator` writes one relationship per freshly inserted post, `TemplateRetagger` uses `INSERT IGNORE`.
    - `wp_options.option_name` UNIQUE: safe. `OptionsMigrator::upsertOption()` and `WidgetMigrator::upsertOption()` both check-then-insert.
    - `wp_users.user_login` UNIQUE: safe. `UserMigrator` resolves login conflicts and aliases before `insertUser()` runs. `bin/harden-admin-id.php` pre-checks both the target ID and the target login before writing.
    - `merge_migration_map` composite PK: safe. `MigrationTable::record()` uses `INSERT IGNORE`.
    - `terms`/`term_taxonomy` inserts: safe. `TermMigrator` dedupes on taxonomy+name and always inserts fresh auto-increment IDs.
    - `posts`, `postmeta`, `comments`, `commentmeta`, `usermeta`: safe. All inserts use auto-increment keys with fresh `lastInsertId()` values.
    - The only vulnerable write path in the codebase is `PluginTableMigrator::bulkInsert()`.
  - **Correction needed (implementation plan).**
    - Add a `uniqueIndexColumns( Connection $conn, string $table ): array` helper next to `tableInfo()`. It returns every unique index's ordered column list, keyed by index name. MySQL: `information_schema.STATISTICS WHERE NON_UNIQUE = 0`, grouped by `INDEX_NAME`, ordered by `SEQ_IN_INDEX`. SQLite: `PRAGMA index_list()` filtered on `unique`, then `PRAGMA index_info()` per index. PRIMARY is included in the result.
    - Extract reusable helpers so the dedup logic lives in one place:
      - `compositeKey( array $row, array $columns ): ?string` — joins per-column `pkKey()` values on a non-printable separator (so `'a|b'` and `'a','b|'` cannot alias). Returns `null` when any component is `null`, because MySQL and SQLite both permit repeated NULLs inside a unique index — those rows can never collide.
      - `existingKeySet( Connection $destination, string $table, array $columns ): array` — generalizes `existingPkSet()` to any column list.
      - `filterUniqueViolations( array $pending, array $indexColumns, array $existingSets ): array` — walks the pending (post-remap) rows once, claims each key tuple, and returns the kept rows plus per-index skip counts and a sample offending key for the warning.
    - In `migrateTable()`, keep the existing single-numeric-PK keep/renumber plan untouched (IdMap `pt_{base}` recording depends on it). After the `$pending` rows are built with remapped values, run `filterUniqueViolations()` over every unique index not handled by the renumber path: composite PRIMARY keys, single-column non-numeric PKs (absorbing the current pre-insert pass), and secondary UNIQUE indexes whose columns are all present in `$common`.
    - Skipped rows increment `rows_skipped` and produce one warning per table per index, same shape as the existing message: `Site %d: plugin table "%s": %d row(s) skipped -- duplicate value on unique key "%s" (e.g. %s).`
    - A unique index whose columns are not all in `$common` cannot be checked. Emit a warning naming the index instead of silently ignoring it, per the never-silently-drop-findings convention.
    - Composite-keyed rows cannot be renumbered and cannot be recorded in the `pt_{base}` IdMap (there is no single integer key). That matches the existing string-PK behavior; document it in the class docblock.
    - Narrow transaction scope to one table. Move `beginTransaction()`/`commit()` from the per-site level into the per-table loop so each `migrateTable()` is its own transaction. This also makes transaction boundaries honest: `createTableLike()`'s `CREATE TABLE` implicitly commits in MySQL, so a site-wide transaction never actually existed once a table needed creating. Inside a per-table transaction the CREATE runs first, so its implicit commit lands harmlessly at the start.
    - Per-table failure handling (decided 2026-11-30: continue, do not abort). With per-table scope, wrap each `migrateTable()` in try/catch: on failure roll back just that table, log an error, count it under a new `tables_failed` report key, and continue with the next table. This matches the per-item catch-and-continue pattern already used for `menu_items_failed` in MenuMigrator.
    - Tests (`tests/Integration/PluginTableMigratorTest.php`): composite PK collapse via `blog_id` remap (the wordbooker case: source rows `(1,1)`, `(1,20)`, `(1,35)` all remap to `(84,1)` — one insert, two skips, one warning), composite PK pre-existing on the destination, secondary UNIQUE index collision, NULL-component exemption, source/destination single-PK column-name mismatch, and a failing table not rolling back a previously committed table.

- CR-510 — Status: Open · Priority: MEDIUM
  - **Finding.** `PluginTableMigrator` only inspects each table's PRIMARY key. A plugin table with an auto-increment PK plus a secondary `UNIQUE` index (slug columns, name columns, lookup keys) will hit the identical 1062 crash the moment a source value already exists on the destination.
  - **Why it happened.** The dedup path added for `wfconfig`/`wfls_settings` fixed the observed index type (single-column PRIMARY) but the underlying model is "check the PK," not "check every constraint MySQL will enforce."
  - **Correction needed.** Covered by the `uniqueIndexColumns()` + `filterUniqueViolations()` plan in docs/code-review-2026-11-13.md CR-509 — the same pass handles PRIMARY (single or composite) and every secondary UNIQUE index uniformly. No separate fix required.

- CR-511 — Status: Open · Priority: LOW
  - **Finding.** Two minor issues surfaced by the same audit, neither an active crash.
  - **Details.**
    1. Single-column PK name mismatch: `$pkColumn` takes the source's PK column name (line 264) and `existingPkSet()`/`maxPk()` query that name on the destination. If a plugin's destination schema renamed the column, the check silently inspects the wrong column or fails outright. Fix: require `$srcPk === $dstPk` for the renumber path, otherwise treat the PK as non-renumberable and let the unique-key pass handle it.
    2. `insertRelationshipRow()` is duplicated verbatim in `PostMigrator` (line 660) and `MenuMigrator` (line 932). Extraction candidate — e.g. into `PostQueryHelper` or a small shared writer — when the next change touches either file. Not urgent.

- CR-512 — Status: Open · Priority: MEDIUM
  - **Finding.** Plugin-table schema drift across source sites — and between source and destination — is invisible in the migration output. `migrateTable()` silently intersects source and destination columns (`$common`), so source-only columns are dropped without a word and destination-only columns silently take defaults.
  - **Why it happens.**
    1. Plugin update routines run per-site. On multisite, a plugin that is not multisite-aware upgrades only the site where its admin screens were used. Two source sites can therefore have different structures for the same plugin's table (`wp3_20_x` vs `wp3_49_x`). WordPress does not detect this — multisite has no registry of a plugin's expected schema, and Upgrade Network applies only core's own upgrades.
    2. The destination table's schema comes from one of two places: the destination plugin's own activation schema when the plugin is installed there, or — when the destination table is missing — `createTableLike()` copies the source schema of the first site processed that has the table. That site is chosen by site order, not by schema recency, and there is no way to know which source site's structure is the latest.
    3. The correct operational fix on the source side is to update the plugin, then apply its upgrade across the network so every site's schema aligns — but the migrator never tells the user drift exists, so there is nothing to act on.
  - **Correction needed.**
    - In `migrateTable()`, once `$srcInfo`/`$dstInfo` are read, emit a schema-diff warning when the two differ: list source columns not copied (dropped data), destination columns left at defaults, and primary/unique-key differences. Suggested text: `Site %d: plugin table "%s": source and destination schemas differ (source-only columns: %s; destination-only columns: %s; key differences: %s). Run the plugin's update routine and a network upgrade on the source, or update the plugin on the destination, if these differences matter.`
    - Emit the same alert in dry runs — that is exactly the "run network upgrade and see if it fixes it" review workflow.
    - Track the first-seen schema signature per base table across sites and warn once when a later site's schema for the same table differs (`Site %d: plugin table "%s" has a different structure than on site %d`), which is the literal cross-site drift case.
    - Reuse the `uniqueIndexColumns()` introspection helper from docs/code-review-2026-11-13.md CR-509 for the key-difference comparison.
    - When the destination table must be created and source schemas differ across sites, create it from the site whose schema is a superset of the others (if one exists) instead of blindly the first site processed. Note which site's schema was used in the existing "created destination table" log line.
    - Tests: schema-drift warning fires on column mismatch, fires in dry-run, dedupes repeated warnings across sites, and table creation prefers the superset schema.

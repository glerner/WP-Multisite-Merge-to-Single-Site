# Merge Multisite

Standalone PHP CLI tools to audit, inventory, and merge a WordPress
multisite network into a single WordPress site. See [`PLAN.md`](PLAN.md)
for the full design and rationale.

The destination must be a standard single-site WordPress installation;
multisite-to-multisite merging is not supported. All destination schema
operations and content migrations target single-site tables (`wp_users`,
`wp_posts`, `wp_comments`, `wp_options`).

This is **not** a WordPress plugin. It has no admin UI and does not run
inside WordPress at all -- it's a set of Composer/PSR-4 autoloaded PHP
CLI scripts that connect directly (via PDO) to your source multisite's
database and your destination single-site's database.

Future-direction notes (no committed code):
[`docs/static-site-conversion-ideas.md`](docs/static-site-conversion-ideas.md)
explores publishing individual sites as static copies on free hosting.

## Requirements

- PHP 8.2+
- Composer
- Read access to the source multisite's database and
  `wp-content` directory (uploads for media checks, `themes/` for
  template detection)
- (Optional, for template screenshots) `shot-scraper` -- see
  `docs/making-screenshots.md`
- (Once the migrator is used) write access to a destination
  WordPress database and `wp-content/uploads` directory

## Setup

```bash
composer install
cp config/config.sample.php config/config.php
cp config/sites.sample.php config/sites.php
cp config/option-keys.sample.php config/option-keys.php
```

Then fill in the two files:

- `config/config.php` — source/destination database credentials and
  table prefixes. The network's table prefix is never assumed to be
  `wp_`; it is always read from config.
- `config/sites.php` — flip `'include' => false` on any subsite you
  do not want merged.

`config.php`, `sites.php`, `option-keys.php`, and `term-overrides.php`
are gitignored (they contain real credentials/site data); only the
`*.sample.php` versions are committed.

### Creating the Destination WordPress Site (WP-CLI)

The destination must be a clean, standard single-site WordPress
installation. For environment guides covering **Lando**, **Local by
Flywheel**, and **WordPress Studio**, see
[`docs/local-environments.md`](docs/local-environments.md).

The standard way to create it via WP-CLI:

```bash
# 1. Download WordPress core into your destination directory
# If you have all your sites in ~/sites/, you might have WordPress source in ~/sites/wp-multisite/ and the destination in ~/sites/wp-destination/
wp core download --path=/path/to/destination

# 2. Create wp-config.php
# Substitute your values for dbname, dbuser, dbpass.
# Use the value your local development expects for dbhost
# Use the same path for the destination as the previous step
wp config create \
  --dbname=destination_db \
  --dbuser=db_user \
  --dbpass=db_password \
  --dbhost=localhost \
  --path=/path/to/destination

# 3. Create the database (if not already created by your local development environment)
wp db create --path=/path/to/destination

# 4. Install WordPress as a single site with an initial admin user
# Substitute the value you will use for the URL of your production site
# Alternate procedure: enter the URL For your local development, test everything works, and rerun this migration with a new database with the URL of the production site
# Use your choice of other values, except the same destination path
wp core install \
  --url="https://destination.example.com" \
  --title="Merged Site" \
  --admin_user="initial_admin" \
  --admin_password="choose-a-strong-password" \
  --admin_email="admin@example.com" \
  --path=/path/to/destination

# 5. Renumber the initial admin user ID (prevents ID 1 collision)
php bin/harden-admin-id.php
```

After running `harden-admin-id.php`, set `'admin_user_id'` in `config/config.php` to the assigned ID.

### Baseline snapshot for re-testing (one time)

`bin/reset-destination.php` restores a **snapshot** of the
destination, captured once at the known-good starting state: fresh
install + hardened admin + any plugins/theme you set up afterwards.
It does not reinstall WordPress itself. Capture that state once,
right after step 5:

```bash
# A. (only if the destination DB already contains migrated data or
#    other state) empty the schema from the merge-multisite folder:
php bin/reset-destination.php --drop-only --yes

# B. Reinstall into the now-empty schema — must run from the
#    destination folder (or use --path), because WP-CLI/Lando operate
#    on a WordPress install:
cd ~/sites/destination-wp        # your destination folder
wp core install \
  --url="https://destination.example.com" \
  --title="Merged Site" \
  --admin_user="initial_admin" \
  --admin_password="choose-a-strong-password" \
  --admin_email="admin@example.com"

# C. Back in the merge-multisite folder, harden the new admin to the
#    SAME ID that config.php already expects, then snapshot:
cd ~/sites/merge-multisite
php bin/harden-admin-id.php --new-id=83     # your config's admin_user_id
php bin/reset-destination.php --snapshot   # -> var/state/destination-baseline.sql
```

**From now on, no folder changes are needed.** Resetting and
re-testing is entirely from the merge-multisite folder:

```bash
php bin/reset-destination.php --yes   # drop {prefix}* tables, import baseline
php bin/migrate.php                   # fresh full migration
```

Notes:

- The folder-hopping above is only the *one-time* baseline build.
- Repeat steps B–C whenever you want to recreate the starting state
  from scratch — e.g. after installing plugins/theme or changing
  settings the baseline should include.
- Re-run `--snapshot` after such changes to refresh the baseline.
  A reset always restores the latest snapshot.

## Tools

### `bin/check-connections.php`

Pre-flight connection verification. In one PHP process it:

- connects to both the source multisite and destination single-site
  databases simultaneously;
- verifies the table prefixes match real tables;
- checks user and site counts;
- validates that `admin_user_id` in `config.php` matches a real
  destination user;
- tests readability/writeability of the uploads directories.

```bash
php bin/check-connections.php
```

**Connection refused?** `SQLSTATE[HY000] [2002]` / `[2003]` means the
host and port answered but no MySQL server is listening. Your settings
are correct; the database server simply isn't running. Start the
site's environment first, then re-run:

- `lando start` in that site's own folder;
- start the site in Local/Studio;
- `docker compose up -d`;
- or `sudo systemctl start mysql`.

The error output prints the same hints plus the config-review steps
for other failures.

### `bin/multisite-integrity-checker.php`

Read-only pre-flight audit of the source multisite. It flags:

- orphaned post authors/parents;
- missing or colliding media files;
- user login/email conflicts;
- category/tag case-collisions (preview of the merge);
- plugin data with no configured migration rule;
- and more.

Run this first, before ever touching the migrator.

```bash
php bin/multisite-integrity-checker.php --list-sites
php bin/multisite-integrity-checker.php
php bin/multisite-integrity-checker.php --strict
```

`--list-sites` prints every subsite as paste-ready `sites.php`
entries:

- one multi-line `array( ... )` block per site;
- `include` and `category_name` (the site's title) already filled in;
- drop them straight into `config/sites.php`.

Deleted sites are listed too, marked `'include' => false, 'deleted'
=> true`. `deleted` is informational only (`SiteConfig` ignores it);
review those lines and correct any site that shouldn't be deleted.
To generate the complete file instead, redirect the PHP variant:

```bash
php bin/multisite-integrity-checker.php --list-sites-php > config/sites.php
```

Then edit `config/sites.php`:

- `'include' => false` on any subsite to leave out of the merge.
- `'category_name'` — defaults to the site's title; shorten it if
  you want a shorter destination category name. That name becomes
  the WordPress category the site's content merges under, so keep it
  to 1-3 words. The full site title is preserved automatically in
  the category's description.
- `'category_slug'` — derived from the name unless you set it.

Re-running `--list-sites-php` is safe — it keeps the
include/category overrides already in the file.

Reports go to `var/reports/`:

- `integrity-*.md` and `integrity-*.json` — same information, two
  formats.
- When the divergent-site-options section is truncated (more than 50
  divergent options), the complete uncapped list — every option,
  every distinct value, and the sites holding each — is written to a
  `divergent-options` tab in `integrity-*.xlsx` (or a same-named
  `.csv` when ext-zip is missing). Sort/filter the whole list in a
  spreadsheet.

**Media filenames.** The `media-filenames` check flags attachment
filenames whose characters are problematic in URLs, browsers, or on
Windows:

- non-ASCII (e.g. `DALL·E-...`);
- spaces or `<>:"/\|?*`;
- trailing dots;
- reserved device names;
- very long names.

For each it suggests a safe replacement (noise like upload dates and
WordPress's `-e{unix_ms}` suffix stripped, length capped). Every
flagged attachment is listed in the `media-filenames` tab of
`var/reports/integrity-*.xlsx` with its alt text, caption, title,
where it is used as a featured image, and the suggested name.

The tool only *suggests* — renaming must also update
`_wp_attached_file`, `_wp_attachment_metadata`, and content
references. Apply renames at the source with a media-rename plugin
(e.g. Phoenix Media Rename) using the suggested names.

### `bin/site-audit.php`

Read-only content/plugin-usage inventory. It scans every post/page
(one subsite, or a whole multisite) for:

- non-core Gutenberg blocks;
- raw shortcodes;
- page-builder usage;
- contact-form plugins;
- galleries and video embeds;
- SEO plugin;
- ecommerce plugins.

The point: see exactly which pages use which duplicate plugins (e.g.
three different contact-form plugins across three subsites) before
deciding what to standardize on.

```bash
php bin/site-audit.php --site=7
php bin/site-audit.php            # bare invocation = --all-sites
php bin/site-audit.php --all-sites
php bin/site-audit.php --post-types=post,page
```

Running bare is equivalent to `--all-sites` (every non-deleted,
included site); use `--site=<blog_id>` to scan a single subsite.

Each scanned page also gets `template` / `template_status` columns:
which template it renders through (resolved via `_wp_page_template`
or the block-theme hierarchy, including child→parent inheritance),
and a status:

- `stock` — the theme's own template;
- `customized` — a DB row overriding it;
- `stale-customization` — a dormant row owned by an inactive theme
  (retagging it to the active stylesheet restores it);
- `missing-template`;
- `plugin-template`;
- `classic-theme` — the site runs a PHP-templated classic theme, so
  per-page block-template detail doesn't apply.

Stale template options are flagged too: when a theme's `Template:`
style.css header disagrees with the `template` option (e.g. after a
manual theme switch), the header wins and a warning is logged.

Output goes to `var/reports/`:

- `site-audit-*.csv` and `site-audit-*.json`;
- `site-audit-*.xlsx` when ext-zip is available;
- `site-audit-*-summary.md` — a tally, e.g. "12 pages use Contact
  Form 7, 3 use WPForms", plus a "Page templates needing work"
  section listing stale/customized/missing templates by site;
- `site-audit-needs-review-*.csv` — pages likely needing manual
  post-merge edits.

### Output to Spreadsheet format .xlsx

The `.xlsx` workbook has extra tabs:

- `block-inventory` — every (non-core) block usage, one row per
  block found on a page, with owning plugin, occurrence total, and
  the page's URL. Filter "Used On URL" to see every block on a page;
  filter the block column to see every page that uses a given block.
- `needs-review` — the same rows as the `site-audit-needs-review`
  CSV (original + guessed destination URL, detected plugins, raw
  data dumps).

The workbook opens in any app that reads the Open XML format:
Google Sheets, Microsoft Excel, LibreOffice / OpenOffice Calc, WPS
Office, and Apple Numbers.

On a very large network the block tab can run to thousands of rows —
pass `--site=<blog_id>` to audit one subsite at a time when that's
all you need.

The `.xlsx` requires PHP's `zip` extension (`php -m | grep zip` to
check). If it's missing:

- Debian/Ubuntu: `sudo apt install php-zip` (or `php8.x-zip`
  matching your PHP version);
- macOS Homebrew PHP: ships it enabled;
- Windows: uncomment `extension=zip` in `php.ini`.

The CSV is written regardless, so a missing extension degrades
gracefully instead of failing.

### `bin/template-screenshots.php`

Read-only visual inventory: screenshots of each included site's
templates and template parts (header/footer/sidebar) with
shot-scraper, so theme output can be compared across sites before
the merge. Requires `shot-scraper` (see
`docs/making-screenshots.md`).

Where each shot comes from:

- Each template is shot on a page that actually renders it —
  resolved via `show_on_front`/`page_on_front`/`page_for_posts`,
  WooCommerce page-ID options, or a sample published post.
- Each part is shot on a page whose template includes it (parsed
  from `wp:template-part` refs in DB rows and theme files).
- Templates with no reachable rendering page are skipped with a
  reason.
- Parts without a reliable CSS selector are covered by the
  full-page shots of the templates that include them.
- Rows customized under an inactive theme are reported as retag
  candidates, not screenshotted.

When screenshots reveal an old or wrong template, the diagnostic
playbook is `docs/template-troubleshooting.md`. It covers three
failure modes with three different fixes: stale `template` option,
inactive-theme rows, and stale DB content.

```bash
php bin/template-screenshots.php            # all included sites
php bin/template-screenshots.php --site=20  # one site
php bin/template-screenshots.php --dry-run  # write shots.yml plan only
```

Output goes to `var/reports/template-shots/{blogId}-{slug}.png` with the
plan in `shots.yml`.

#### Found a block/shortcode/plugin this doesn't detect yet?

The detectors in `src/ContentAudit/Detectors/` are a best-effort
starting list, not an exhaustive survey of every plugin/page-builder
combination — by design:

- guessing every possible signature up front doesn't work;
- running `site-audit.php` against real data surfaces what's
  actually out there;
- `ShortcodeDetector`'s raw shortcode list catches anything the
  specific detectors don't recognize yet;
- specific detectors get refined from evidence, not guesswork.

You don't need to wait for a code change to teach the audit a new
signal -- `config/plugin-roles.php` (see
`config/plugin-roles.sample.php`) is read at runtime:

- `signal_map` — map a block namespace or shortcode to a plugin's
  display name and directory slug (e.g. `'wsf' => array('name' =>
  'WS Form', 'slugs' => array('ws-form'))`).
- `detector_extras` — add signature-table entries for the
  table-driven detectors (`form_plugin`, `seo_plugin`, `gallery`,
  `shortcodes`), matching raw content signatures like
  `wp:uagb\/forms\b`.

If a signature is genuinely new (not just missing from your config),
please also report it at
**[glerner.com/contact](https://glerner.com/contact)** so it can be
added to the built-in lists for everyone.

### `bin/harden-admin-id.php`

Renumbers the destination site's admin user away from ID 1 — defense
in depth against username-enumeration scripts that probe `?author=1`
(WordPress's default author-archive redirect reveals that user's
login name to anyone). This is unrelated to SQL injection, which the
project's parameterized queries already prevent regardless of user
ID.

Run this once, right after creating the destination site, before
setting `admin_user_id` in `config.php` or running `migrate.php`.

```bash
php bin/harden-admin-id.php --dry-run
php bin/harden-admin-id.php
php bin/harden-admin-id.php --new-id=42
php bin/harden-admin-id.php --rename-login
```

The same run can also rename the admin's `user_login` — useful when
the login was misspelled or simply unwanted, since WP-CLI refuses to
change it ("User logins can't be changed"):

- Set `admin_user_login` in `config.php`'s `destination` section;
  a normal renumber run applies it to the new ID.
- `--rename-login` applies it alone, any time, to the configured
  `admin_user_id`.
- Both `user_login` and `user_nicename` are updated directly in
  `wp_users`; posts reference the user by ID, so no other rows need
  to change.
- If `admin_user_login` is not set, `--rename-login` aborts rather
  than inventing a login.

### `bin/reset-destination.php`

Returns the destination database to a known "fresh install" state
without reinstalling WordPress:

- snapshot the documented starting state once (fresh install +
  `harden-admin-id`);
- any time after that, drop every `{prefix}*` table and re-import
  the baseline to re-test a migration from scratch;
- the restore preserves the renumbered `admin_user_id`, which a
  plain `wp core install` would lose;
- uses the resolved destination credentials plus `mysqldump`/`mysql`
  — no WP-CLI needed.

```bash
php bin/reset-destination.php --snapshot   # once, at the clean starting state
php bin/reset-destination.php              # confirm, drop {prefix}*, import baseline
php bin/reset-destination.php --yes        # same, no prompt
php bin/reset-destination.php --drop-only  # empty schema (for wp core install)
```

Only the database is touched:

- `wp-config.php`, `wp-content`, and `config/config.php` are
  unaffected;
- copied media files stay on disk and are deduped on the next run.

See `docs/local-environments.md`.

### `bin/migrate.php` (Phases 3–8 implemented)

The migration itself. Runs the implemented phases in dependency order
(PLAN.md §5):

1. **Users** — source users mapped onto destination accounts.
2. **Terms** — categories/tags per site, case-collisions merged.
3. **Media** — files + attachment posts, cross-site dedup and
   `_site{id}` collision renames.
4. **Posts** — pages/CPTs + postmeta + term_relationships.
   Attachment IDs in `wp:image`/`wp:gallery` block attributes and in
   the `[gallery]`/`[playlist]`/`[caption]` shortcodes are remapped
   to the new media IDs.
5. **Comments**.
6. **Menus + Widgets**.
7. **Options**.
8. **URL rewriting + redirect map** (§7.6).

```bash
php bin/migrate.php --dry-run                      # plan the whole run
php bin/migrate.php --move-media-only --dry-run    # plan media only
php bin/migrate.php --move-media-only              # media first (PLAN.md §7.2)
php bin/migrate.php                                # real run, all built phases
```

- `--dry-run` — resolves every destination path and ID and logs every
  planned write and file copy, but writes nothing and copies nothing.
  The JSON run report (`var/reports/migrate-*-dryrun.json`) shows
  exactly what a real run would do; review it first.
- `--move-media-only` — runs just the media phase:
  - copies files with size + SHA-256 dedup (identical files collapse
    to one physical file, files already on the destination reused);
  - renames same-name/different-content collisions to
    `{basename}_site{blog_id}.{ext}` (thumbnails keep `-{W}x{H}`
    last, e.g. `logo_site7-150x150.png`);
  - recreates `attachment` posts with `_wp_attached_file` and
    `_wp_attachment_metadata` rewritten to the destination paths.
- `--site=<blog_id>` — restrict to one subsite; handy for very large
  networks (run one site at a time).
- `--migrate-admin-emails` — opt-in finalization step: writes the
  `destination.admin_user_email` config value onto the admin account.
  - Leave it off during local testing: admin mail keeps going to the
    local-development address (e.g. `*@*.lndo.site`), and the real
    mailbox never gets test mail.
  - Pass it once testing is done.
- **Idempotent / resumable** — every migrated row's origin is
  recorded in the destination's `{prefix}merge_migration_map` table,
  so re-running (or resuming after an interruption) skips
  already-migrated rows instead of double-inserting. No separate
  `--resume` flag.
- Run reports land in `var/reports/migrate-*.json`, logs in
  `var/logs/migrate-*.log`, and the in-memory ID map is snapshotted
  to `var/state/idmap-*.json` after a real run.

**URL rewriting + redirects (Phase 8).** The final phase collapses
each included subsite's own domain onto `destination_url` wherever it
still appears:

- posts: `post_content`, `post_excerpt`;
- postmeta: menu-item URLs, page-builder data;
- options: migrated plugin settings, `widget_*`/`sidebars_widgets`
  payloads (serialized values stay byte-length-safe).

Each URL resolves in order:

1. the migrated post's exact new permalink (covers `/contact-me/` →
   `/contact/` and `-2` slug dedupes);
2. a `?p=`/`page_id`/`attachment_id` remap;
3. the uploads-path transform (including `sites/{id}` → `uploads/`
   and `_site{id}` collision renames);
4. a domain-collapse fallback that keeps path+query.

Links to excluded or foreign domains are untouched. Because
resolution is by host+path rather than "did the domain change", a
main site whose domain equals `destination_url` still gets every
path fix that applies:

| What changes on a same-domain source site | How it is caught |
|---|---|
| Renamed slugs (`/about/` → `/about-2/` on dedup) | Redirect-map hit |
| Contact canonicalization (`/contact-me/` → `/contact/`) | Redirect-map hit |
| `?p=` / `?page_id=` post-ID links | Query remap via the post map |
| `?attachment_id=` links | Attachment-ID map |
| Collision-renamed media (`logo.png` → `logo_site1.png`) | Old→new media-file map |
| `http://` → `https://`, `www.` → canonical host | Corrected on every rewrite |
| URLs that moved nothing | Identical string, row untouched |

When `generate_redirect_files` is on, six redirect formats land in
`var/reports/` (`redirects.json`, `.md`, `.csv`, `-yoast.csv`,
`.htaccess`, `-nginx.conf`) — pick whichever your final host or
plugin needs.

**Missing image sizes.** When the source is missing generated size
variants — thumbnails referenced in `_wp_attachment_metadata` but not
on disk, common after thumbnails were deleted — the media phase
warns per attachment, and the run's final log line prints the
destination attachment IDs. Regenerate them on the destination from
the copied originals with WP-CLI:

```bash
# from the destination folder (or add --path=...):
wp media regenerate 2031 2037 2040
# or, for a large list, regenerate everything:
wp media regenerate
```

Files whose *original* is missing entirely cannot be regenerated —
those are only reported, matching their state on the source.

## Development

```bash
composer test          # PHPUnit
composer phpcs         # Coding-standards check
composer phpcbf        # Auto-fix what's fixable
composer analyze       # PHPStan
```

This project's `phpcs.xml` intentionally does not enforce full
WordPress Coding Standards:

- no forced snake_case;
- no Yoda conditions;
- no per-parameter prose docblocks.

See `phpcs.xml`'s comments and `PLAN.md` §3/§3.1 for why. If your
editor's linter shows different warnings than `composer phpcs` does,
see
[`docs/editor-coding-standards.md`](docs/editor-coding-standards.md).

## License

GPL-2.0-or-later.

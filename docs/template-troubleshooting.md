# Block-theme template troubleshooting

Playbook for "the site renders an old or wrong template after a theme
change" — written from the real failure modes found while verifying
a merge and planning site screenshots.

## TLDR — proper procedure for changing a site's theme

Changing the `Template:` header in the child's `style.css` is **not**
enough. The header only declares intent; the `template` *option* in the
database is what theme-file resolution actually uses, and it is only
written at theme-activation time.

Set these first — every command in this procedure uses them:

    siteid=58                            # blog id on the multisite
    siteurl='https://example.lndo.site'  # that site's URL
    stylesheet='website-tech'            # active child theme (stylesheet option)
    parent='twentytwentyfour'            # declared parent (the child's Template: header)
    posts="wp_${siteid}_posts"           # posts table; adjust the wp_ prefix if yours
                                         # differs (blog 1 is just wp_posts)

1. Install the new parent theme (its directory must exist).
2. Set the child's `Template:` header in `style.css` to the new parent.
3. Activate the child theme. WP then writes `stylesheet=<child>` and
   `template=<header value>` together:

       wp theme activate "$stylesheet" --url="$siteurl"

   If the child is *already* active this is a no-op — WP will not
   rewrite `template` for an already-active theme. Either switch away
   and back:

       wp theme activate "$parent" --url="$siteurl"
       wp theme activate "$stylesheet" --url="$siteurl"

   (activating the parent first makes the child's re-activation a
   real switch, so both options get rewritten), or set the option by
   hand (step 4).
4. Manual alternative — set the `template` option directly, then flush
   caches so WP re-resolves templates:

       wp option update template "$parent" --url="$siteurl"
       wp cache flush --url="$siteurl"

5. Inventory leftover customizations:

       php bin/retag-templates.php --site="$siteid"

   or by hand:

       wp db query "SELECT ID, post_name, post_type \
         FROM $posts \
         WHERE post_type IN ('wp_template','wp_template_part') \
         AND post_status NOT IN ('trash','auto-draft')" --url="$siteurl"
       wp db query "SELECT ID, post_name FROM $posts \
         WHERE post_type='wp_global_styles' \
         AND post_name <> 'wp-global-styles-${stylesheet}'" --url="$siteurl"

   Any `post_name` containing `//` is dormant regardless of its
   term — that is the old "theme//slug" storage format. Any bare
   `post_name` (`footer`) whose `wp_theme` term is not the active
   stylesheet is dormant too.
   After `--apply`, also rewrite leftover `"theme":"<old-theme>"`
   attributes inside the retagged rows' `post_content` — retag
   does not touch content (Mode B, below).
6. Verify visually — `php bin/template-screenshots.php --site="$siteid"`
   is the fastest proof the parts render.

"Does WordPress need a 'change parent' function?" Arguably yes —
the only sanctioned path (re-activation) deliberately skips already-
active themes, so the documented fix for the common case is a manual
option update. The steps above cover it.

**Why this matters more than it looks:** theme and template ownership
is a mess almost nobody documents. A classic symptom is per-term
template duplication — a designer builds 37 identical product-category
templates instead of one `taxonomy-product_cat` template that covers
all terms. It *works* until a WP or plugin update changes resolution
precedence, and then nothing is obviously wrong except that pages
render the wrong template. Template hierarchy and part ownership are
what this doc is for.

## How WordPress resolves a template

Three moving parts decide what actually renders:

1. `stylesheet` option — the *active* theme (e.g. `website-tech`).
2. `template` option — the *parent* theme the active theme extends
   (e.g. `twentytwentyfour`). For a child theme this must match the
   child's `Template:` style.css header. For a parentless theme it is
   the theme itself.
3. `wp_template` / `wp_template_part` posts — database customizations
   whose `post_name` is the bare slug (`footer`) and whose `wp_theme`
   term names the owning theme. A row's template *ID* is
   `{term}//{post_name}` (e.g. `website-tech//footer`) — the `//`
   format exists only in IDs, not in `post_name`. A row only wins
   over the theme *file* when its term is the active theme;
   otherwise it sits dormant.

Resolution order for a given template slug: a DB row tagged to the
active theme → the active theme's file → the parent's file.

## Failure modes seen so far

Each needs a different fix. Diagnose before repairing — two of these
produce identical symptoms.

### Mode A: stale `template` option — including the split-resolution trap

Site was once on a different parent (or standalone theme);
`stylesheet` was updated but `template` was not. The damage is worse
than "resolves from the wrong parent": WordPress splits the
resolution.

- Theme-object lookups and **block-pattern registration** follow the
  child theme's declared `Template:` header.
- Block template **file** lookup (`parts/*.html`, `templates/*.html`)
  falls back through `get_template_directory()`, which reads the
  `template` option.

When the two disagree, a part file can come from the *option's* theme
while patterns register from the *header's* theme. Default-theme part
files are often just a pattern reference, e.g.
`<!-- wp:pattern {"slug":"twentytwentythree/footer-default"} -->`,
so the rendered part is an unregistered pattern reference → empty.

Real case (site 58): `stylesheet=website-tech`,
`template=twentytwentythree`, child header says `twentytwentyfour`.
Symptoms: the Site Editor showed the footer part as a bare "Pattern
Placeholder", the page source contained an *empty*
`<footer class="wp-block-template-part"></footer>`, and the
screenshot timed out with "element is not visible" — the element
existed, it just rendered nothing. Meanwhile
`wp_get_theme()->get_template()` correctly returned
`twentytwentyfour` and `twentytwentyfour/footer` *was* registered —
only `twentytwentythree/footer-default` was missing, which is exactly
the pattern the option-resolved `footer.html` referenced.

Detect — `stylesheet` vs active theme, `template` vs the active
theme's declared `Template:` header. `bin/template-screenshots.php`
warns on this mismatch. To check by hand:

    siteurl='https://example.lndo.site'            # site being checked
    stylesheet='website-tech'                      # active theme dir
    wp option get stylesheet --url="$siteurl"      # active theme dir
    wp option get template --url="$siteurl"        # must equal the
                                                   # child's Template:
                                                   # header (or the
                                                   # stylesheet itself
                                                   # if standalone)
    grep -i '^Template:' \
      "wp-content/themes/$stylesheet/style.css"    # declared parent

    # Is the rendered part empty?  <footer class="wp-block-template-part">
    # with nothing inside is the signature of a split-resolved part.
    curl -s "$siteurl" | grep -A2 'wp-block-template-part'

    # Which patterns actually registered? Use the slug the part's
    # wp:pattern block references, e.g. twentytwentyfour/footer:
    pattern='twentytwentyfour/footer'
    wp eval "var_dump( WP_Block_Patterns_Registry::get_instance()->is_registered( \"$pattern\" ) );" \
      --url="$siteurl"

    # Or dump every registered pattern name + title:
    wp eval 'foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p ) { echo $p["name"], " | ", $p["title"], "\n"; }' \
      --url="$siteurl"

Fix (per site, on BOTH source and destination — the stale value
migrates verbatim). Note `wp theme activate` is a NO-OP when the
stylesheet is already correct — it will not rewrite `template`, so
set the option directly:

    siteurl='https://example.lndo.site'   # site being fixed
    parent='twentytwentyfive'             # the child's Template: header value
    wp option update template "$parent" --url="$siteurl"
    wp cache flush --url="$siteurl"

### Mode B: customizations scoped to an inactive theme — or stored in the old post_name format

`wp_template`/`wp_template_part` rows are dormant when resolution
cannot match them — two shapes:

1. **Bare `post_name` + wrong or missing `wp_theme` term.** The row
   is in the format WP writes today (every template row on this
   multisite is already bare) but its theme tag points at a theme
   that is no longer active — e.g. site 58's `footer` (post 1246)
   tagged `twentytwentythree` while the site runs `website-tech`. The
   same bare name with the active term is *live*: site 58's `header`
   (post 1308, tagged `website-tech`) is its real, rendering header.
2. **`post_name` still holding the whole ID** (`oldtheme//slug`).
   Resolution splits the template ID `theme//slug` and matches
   `post_name = slug` — so a `//` inside `post_name` never matches,
   whatever the term. These come from an earlier storage
   convention, or a tool that wrote the template ID verbatim;
   core never migrated them.

Where does `theme//slug` come from? It is the template **ID** format:
`get_block_template('website-tech//footer')` splits it into theme +
slug, then queries `post_name = 'footer'` + `wp_theme = 'website-tech'`.
Current WP writes `post_name = slug` only and builds the ID from the
term (see `WP_REST_Templates_Controller`). Rows with `//` inside
`post_name` stored the whole ID — the early-FSE-era convention, or a
tool that wrote the ID verbatim. The multisite's bare rows date to
January 2023 (WP 6.1 era) — already the current format — so any
prefixed row is older still or an import artifact.

Detect — the retag tool's plan mode lists both shapes (plus dormant
`wp_global_styles`):

    siteid=58                             # blog id on the multisite
    php bin/retag-templates.php --site="$siteid"

Or by hand: any `post_name` containing `//` is dormant regardless of
term; a bare `post_name` is dormant only when its `wp_theme` term is
not the active stylesheet (or missing):

    siteid=58                             # blog id on the multisite
    siteurl='https://example.lndo.site'   # that site's URL
    posts="wp_${siteid}_posts"            # adjust the wp_ prefix if yours differs
    wp db query "SELECT ID, post_name, post_type \
      FROM $posts \
      WHERE post_type IN ('wp_template','wp_template_part')" \
      --url="$siteurl"

Fix: `php bin/retag-templates.php --site="$siteid"` to plan, `--apply` to
retag (post_name normalized to the bare slug, `wp_theme` term
re-pointed at the active stylesheet, `_wp_page_template` IDs
rewritten — one transaction). `--only=<slug,...>` narrows it. Watch
for the tool's "CONFIRMED PRESENT" warnings: if a live row already
covers that slug, retagging creates a duplicate — resolve by hand
first. `wp_global_styles` rows are only reported, never retagged.

The dormant `wp_global_styles` rows the tools report need no action
in the usual case — they are the inactive theme's Site Editor
customizations (theme.json overrides: colors, fonts, layout), inert
while that theme is off. Reviving one under the active theme is a
manual job today (PLAN.md lists it as a possible follow-up feature);
deleting is safe only when the customizations are unwanted. Rows
holding just the untouched skeleton marker JSON
(`{"version": N, "isGlobalStylesUserThemeJSON": true}`) carry no
customizations at all — the tools mark them `empty` and there is
nothing to keep.

**Picking the winner on CONFIRMED PRESENT.** A listing cannot tell
a stale duplicate from a real customization (Mode C's judgment
call), so dump both rows' content and diff. The retag plan prints
the two post IDs on the CONFIRMED PRESENT line — copy them into
`dormantid`/`liveid` below. Block markup is nearly
one line — split before `<!--` first, one block per line, or the
diff just says "line 1 changed":

    siteurl='https://example.lndo.site'   # site being checked
    dormantid=1246                        # dormant row's post ID
    liveid=1247                           # live row's post ID
    wp post get "$dormantid" --field=post_content --url="$siteurl" > dormant.html
    wp post get "$liveid"    --field=post_content --url="$siteurl" > live.html
    sed 's/<!--/\n<!--/g' dormant.html > dormant.lines
    sed 's/<!--/\n<!--/g' live.html    > live.lines
    meld dormant.lines live.lines   # or code --diff, diff -u

Compare against the same `parts/` file in child and parent too — when
both rows are junk, deleting both restores the file (check it
exists first; see "Before deleting" in Mode C). Default to the
live row: it is what renders today. Retag the dormant one only
when its content clearly wins, then delete the loser:
`wp post delete "$postid" --force --url="$siteurl"` —
`wp_template`/`wp_template_part` posts do not support trash, so
the delete is permanent; dump the loser's `post_content` first if
you want a fallback copy.

**Retag does not fix `theme` attributes inside `post_content`.** It
rewrites `post_name`, the `wp_theme` term, and `_wp_page_template`
IDs — nothing else. A retagged template's inner references keep
naming the old theme:
`<!-- wp:template-part {"slug":"header","theme":"<old-theme>"} /-->`.
Once the template is live, that block asks for
`<old-theme>//header`: no DB row matches (the part's term moved
too), so it falls back to the *old theme's* part file — or renders
empty when that theme is gone or its pattern is unregistered. The
Site Editor does not expose a block's `theme` attribute; fix by
wp-cli, per retagged row:

    siteurl='https://example.lndo.site'   # site being fixed
    postid=1246                           # a retagged row's post ID
    oldtheme='twentytwentythree'          # the theme the row was tagged to
    stylesheet='website-tech'             # active theme dir
    wp post get "$postid" --field=post_content --url="$siteurl" \
      | grep -o '"theme":"[^"]*"'         # list the theme attrs
    wp post get "$postid" --field=post_content --url="$siteurl" > t.html
    sed -i "s/\"theme\":\"$oldtheme\"/\"theme\":\"$stylesheet\"/g" t.html
    wp post update "$postid" t.html --url="$siteurl"
    rm t.html

Keep the temp file inside the project dir: `lando wp` runs wp-cli
inside the container, which sees only the app root (`/app`) — a
host path like `/tmp/t.html` fails with "Unable to read content".
Redirects (`wp post get ... > /tmp/x`) are fine; the shell does
those on the host. Only file *arguments* to `wp` must be under the
project dir.

Also check `wp:pattern` refs whose slug namespaces the old theme
(`"slug":"<old-theme>/foo"`) — those resolve to patterns that only
register while that theme is active, i.e. never. Finish with
`wp cache flush --url="$siteurl"` and a screenshot pass.

### Mode C: correctly-scoped rows with stale content — the trap

A DB customization is tagged to the *active* theme but its
`post_content` is old markup that no longer matches what the site
should show. Neither Mode A nor Mode B fixes this — the row is already winning
resolution; it is just wrong.

Site 20's header (post 1459) was exactly this: tagged
`website-tech`, referencing `theme="website-tech"` — but containing a
stale header with a site-logo and no search block, shadowing the good
`parts/header.html` in Twenty Twenty-Four.

The danger: a *legitimate* customization looks identical in every
listing. Site 20's footer (post 1466) was the same row type — but it
holds a Contact link, social-share blocks, and a taxonomy list, i.e.
real user content. Only a content inspection separates "stale" from
"intentional".

Detect — dump the row's markup and compare it to what the theme file
supplies. `bin/inspect-templates.php --site="$siteid"` prints
`siteurl`, `stylesheet`, and `parent` on its `vars:` line and labels
every row `postid=` — copy them straight into these variables:

    siteurl='https://example.lndo.site'   # site being checked
    postid=1459                           # the suspicious row's post ID
    slug='header'                         # the part or template slug
    stylesheet='website-tech'             # child (the stylesheet option)
    parent='twentytwentyfour'             # parent (the template option)
    wp post get "$postid" --field=post_content --url="$siteurl"
    cat "wp-content/themes/$stylesheet/parts/$slug.html"   # child
    cat "wp-content/themes/$parent/parts/$slug.html"       # parent

Stale signals: old plugin shortcodes, outdated nav links, a layout
that pre-dates the current design. Intentional signals: custom links,
plugin blocks, styled structure the theme file does not have.

Fix, when the row is confirmed stale: delete it. Resolution falls back
to the theme file (child first, then parent — which is the correct,
current header/footer) — **but only after confirming a file actually
exists to fall back to** (see "Before deleting" below):

    siteurl='https://example.lndo.site'   # site being fixed
    postid=1459                           # the stale row's post ID
    wp post delete "$postid" --force --url="$siteurl"
    wp cache flush --url="$siteurl"

**Before deleting, verify the theme really ships that slug.** If
neither child nor parent has the file, deleting the row removes the
part entirely instead of restoring a good one:

```bash
stylesheet='website-tech'      # child (the stylesheet option)
parent='twentytwentyfour'      # parent (the template option)
templateslug='page'
for theme in "$stylesheet" "$parent"; do
  ls "wp-content/themes/$theme/parts/$templateslug.html" 2>/dev/null
  ls "wp-content/themes/$theme/templates/$templateslug.html" 2>/dev/null
done
```

With no file fallback, a deleted `wp_template_part` leaves that area
empty (no header at all — worse than an old one), and a deleted
`wp_template` falls back through the hierarchy (single → singular →
index) or breaks the page if nothing usable exists. In that case fix
the content in the Site Editor, or create the theme file, rather
than deleting.

Then `bin/reset-destination.php` + `php bin/migrate.php` so the stale
row is not recreated on the destination (the migration only copies
what exists; deleting at source before a fresh migrate is cleanest).

### Mode D: malformed markup inside a customization

Observed: a stray close comment `<!-- /acp-commands:group -->` where
`<!-- /wp:group -->` belonged. Harmless — it renders as an HTML
comment — but it is a sign the part was hand-edited. Fix in the Site
Editor or `wp post update` when convenient; not a blocker.

Detect — dump the content and list every close-tag name; anything
whose namespace isn't `wp:` or a known plugin block, or that doesn't
pair with an opener of the same name, is malformed:

    siteurl='https://example.lndo.site'   # site being checked
    postid=1459                           # the row's post ID
    wp post get "$postid" --field=post_content --url="$siteurl" \
      | grep -o '<!-- /[a-zA-Z0-9:_-]* -->'

### Mode E: classic theme — nothing to diagnose

If the site's `stylesheet` is a classic (PHP-template) theme, none of
the above applies: there are no `wp_template`/`wp_template_part`/
`wp_global_styles` rows to go stale. Classic themes render from PHP
files, which never migrate (copy the files manually if needed). For
the merge this is fine — the destination consolidates on a single block
theme and classic-theme sites contribute content only.

## Template names at a glance

When a repair means *creating* a template (or judging whether a theme
should have one), the valid `wp_template` slugs are the WordPress
template-hierarchy names: `index`, `home`, `front-page`, `single`,
`singular`, `page`, `archive`, `category`, `tag`, `taxonomy`,
`author`, `date`, `search`, `404`, `attachment`, `privacy-policy`.
The Site Editor's "Add template" dialog offers exactly these types —
a name outside the hierarchy (e.g. `page-about`) is a per-page
selectable template instead.

For `wp_template_part` the "type" is the part area, not the slug:
`header`, `footer`, or `uncategorized` (the `wp_template_part_area`
taxonomy term). A header named `banner` still renders in the header
slot because the area is what matters.

## Diagnostic checklist

Run in order — each step rules out a mode. Commands use the TLDR
variables (`siteid`, `siteurl`, `stylesheet`, `parent`):

1. `stylesheet` vs `template` options (Mode A). Remember: the merge
   only uses the MAIN site's `template` value — do not sweep subsites
   for this specific staleness for migration purposes; a subsite's
   own value only matters for viewing that subsite.
2. `php bin/retag-templates.php --site="$siteid"` in plan mode (Mode B;
   also lists dormant `wp_global_styles`). On CONFIRMED PRESENT,
   diff the dormant row against the live one and pick a winner
   before applying (Mode B).
3. For any suspicious row, dump `post_content` and compare against
   what the theme file supplies (Mode C). Presence of intentional
   content (custom links, plugin blocks, styled layout) means KEEP.
4. After any retag: rewrite leftover `"theme":"<old-theme>"` attributes
   in the retagged rows' `post_content` (Mode B), then re-run the
   retag plan — it should report no dormant rows.
5. Re-screenshot: `php bin/template-screenshots.php --site="$siteid"`
   before and after any repair — it is the fastest visual proof.

## Do not auto-repair (for now)

Several modes, several different fixes — and Mode C requires a
judgment call a tool cannot make (delete vs keep). The checklist
above is the documented starting point; if new failure modes
appear, extend this doc. A detection pass in the integrity checker
or automated repair can be revisited once the catalogue of modes
is bigger.

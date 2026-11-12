# Static-site conversion — future enhancement ideas

Status: **idea exploration; direction decided, details open**. No code
is committed for this yet. Decisions recorded so far are marked
**decided** inline.

## The scenario

Take one **single site** and stop serving it from WordPress/PHP
hosting. Keep writing and maintaining the site in WordPress locally
(Lando). Publish a static copy to free static hosting (Cloudflare,
Netlify, GitHub Pages, ...). WordPress stays the source of truth; the
public site is just a regenerated snapshot of it.

**Decided**: output is always one standalone site. There is no
"static multisite" concept — one export run produces one site.

**Decided**: the authoring WP is always a **local single site** made
by a dedicated `bin/migrate.php` run for that one subsite. The
multisite itself is retired — kept only as an archived SQL zip for
reference. Crawling a live multisite subsite in place is not needed,
so multisite-awareness is not a requirement for the export tool.

The local single-site WP is scaffolding for the export — it never
goes public. This is the practical meaning of "merge-multisite export
directly to static pages": building a WP-less HTML renderer inside
this project would mean re-implementing theme/block rendering, which
is not worth it when the crawl-based plugins below already exist.

**First candidate (decided)**: the Molten Salt Reactor subsite
(already excluded from the merge via config). It is a clear "should
be its own site" case, gets only infrequent comments, and needs a
separate domain name either way. The fallback if static proves
awkward: make it a plain non-static single site on the same hosting
account as glerner.com, keeping `molten-salt-reactor.glerner.com` —
DNS already works there.

In scope: brochure/blog-style subsites — posts, pages, media, menus,
a contact form, page comments.
Out of scope: anything that needs per-visitor server state —
WooCommerce, membership/logins, paid plugins that render via AJAX,
live search backed by the DB.

## Why it fits this project

- `bin/site-audit.php` already inventories block types and plugin
  footprints per site. Run it on a candidate subsite first to flag
  dynamic plugins that will not survive static export (form plugins,
  ecommerce, membership, AJAX-driven widgets). A "static-readiness"
  report could become a new audit category.
- The migration already rewrites a subsite's domain to a canonical
  `destination_url` and produces a 301 redirect map. The same map can
  seed Cloudflare Bulk Redirects or a `_redirects` file when the
  static copy goes live on the old domain.
- Comment migration tooling already exists, which matters for the
  round-trip comment idea below.

## End-to-end workflow (strawman)

1. The site lives as a local single-site WordPress in Lando (created
   by a dedicated merge run; the source multisite survives only as an
   archived SQL zip). The local WP is private scaffolding — it never
   serves public traffic.
2. Run the static export against the local site. It crawls every URL
   and emits HTML/CSS/JS/media plus sitemap, RSS, 404 page.
3. Deploy the output directory to the static host (git push, Wrangler,
   or zip upload depending on host).
4. Point DNS at the static host. Attach the redirect map for any URL
   changes.
5. Repeat steps 2–4 after each content change or comment-approval
   batch. Export+deploy is the "publish" button.

**Decided — trigger**: re-export fires on publish, not by hand. A
manual "rebuild now" stays available as an escape hatch, but the
normal flow is automatic. Implementation routes, cheapest first:
a WP `save_post`/`transition_post_status` hook that invokes the
export plugin's WP-CLI command (Staatic and Simply Static both have
one); Staatic Premium's change-based publications; or Simply Static
Pro's built-in auto-deploy integrations. Worth a short debounce so a
burst of edits triggers one export, not five.

## Export options (local generation)

- **Staatic** (free + Premium). Promising fit: ships a WP-CLI command
  (scriptable, matches this project's CLI style) and deploys to a
  local directory, S3-compatible, GitHub, Netlify, SFTP, or zip —
  local dir → `wrangler deploy` covers the Cloudflare target.
  Premium adds forms integration, search integration, and
  change-based publications. (Also Multisite-aware, though moot now
  that the source is always a single site.)
- **Simply Static** (free; Pro ~$99/yr). The mainstream option
  (~30k+ installs). Free version exports ZIP/local dir; Pro adds
  GitHub deployment, forms/comments/search integrations, incremental
  exports, and "hide WordPress" URL scrubbing.
- **WP2Static** — effectively dead (last release Jan 2023, pulled
  from wordpress.org). Do not build on it.
- **Plain crawl fallback** — `wget --mirror` / HTTrack against the
  Lando URL. Zero dependencies, but no URL-scrubbing, no incremental
  runs, no deploy plumbing. Reasonable for a one-shot experiment, not
  a maintained workflow.
- **Headless SSG** (Astro/Hugo reading WP REST/WPGraphQL) — rejected:
  re-implements themes/templating for zero benefit on a site that
  already renders correctly. The crawl-based plugins are the right
  layer.

## Export options (hosted service)

If "convert with a service" is preferred over local generation:

- **Staatic Cloud** — hosts the paused WP origin privately, serves
  static from CloudFront, supports hybrid routing (a few paths stay
  live).
- **Strattic, Shifter, Simply Static Studio, HardyPress** — similar
  "WP on pause behind a static front" services. Paid; worth
  considering only if local generation turns out fragile.

Either way, the local-WP authoring model is unchanged; a hosted
service just moves the export off your machine.

## Hosting targets

| Host | Notes |
|---|---|
| Cloudflare Workers static assets | Cloudflare's recommended path for new projects (Pages still supported). Free static requests; a Worker can also handle `/api/*` form/comment posts. |
| Cloudflare Pages | Works fine; less future investment than Workers. Free, unlimited static requests, `_redirects` file support. |
| Netlify | Free tier; killer feature is built-in form handling + deploy previews from git. |
| GitHub Pages | Free, pure static, but no serverless escape hatch for forms/comments. |
| BunnyCDN static / R2 + Workers | Cheap storage + CDN; needs a Worker anyway for dynamic bits. |

Every host above offers a free vendor subdomain
(`*.workers.dev`, `*.pages.dev`, `*.netlify.app`, `*.vercel.app`,
`*.github.io`), so no domain purchase is ever *required*. For a real
public site a proper domain is still the plan — any registrar works;
the nameservers just point at Cloudflare so the domain attaches to
the Worker.

**Decided**: Cloudflare Workers static assets as the hosting target,
with the same Worker handling form and comment POSTs on `/api/*` and
Cloudflare Turnstile for spam checks. One platform covers static
files, the comment queue, and the contact endpoint, all inside the
free tier for this traffic level. The other hosts above stay in the
table only as context if Cloudflare ever falls out.

Side note: a Vercel account already exists, and Vercel is fine for
static hosting — but it adds nothing here the Worker doesn't already
do, and its serverless model is a poor fit for a comment engine that
wants a persistent process (e.g. Remark42). Splitting the site across
two platforms would be extra moving parts for no gain.

## The dynamic bits

### Contact form

The exported HTML form cannot POST to WordPress — wp-admin is not
public. Options:

- **Worker endpoint**: `POST /api/contact` on the same Cloudflare
  Worker → verify Turnstile token → forward to a transactional email
  API (Resend, Mailgun, SendGrid — note the old free MailChannels
  path ended) or store in KV/D1. No third-party form vendor needed.
- **Netlify Forms**: if hosted on Netlify, forms work by adding
  `data-netlify="true"` — zero backend code, 100 submissions/mo free.
- **Form-endpoint services** (Formspree, Web3Forms, FabForm, ...):
  paste an `action=` URL, submissions arrive by email. Fastest to
  wire up; adds a vendor dependency and their free-tier limits.
- **Self-hosted endpoint**: a tiny PHP script on existing hosting.
  Works, but reintroduces a live PHP surface for one form.

### Comments — decided: round-trip into WP (Option A)

**Decided**: comments are **not visible until approved**, and waiting
for the next re-export is acceptable. The queue can live outside
WordPress; submissions (and the owner's own replies, which are
written in wp-admin anyway) come back to WP periodically so WP stays
the source of truth. A "check the comment queue" pull — WP-CLI
command or MCP tool — is the desired moderation entry point.

**A. Round-trip into WP (chosen).**
Static comment form POSTs to an API endpoint (Worker + KV/D1, or any
small receiver) that queues submissions. A pull step — a `bin/` script
or WP-CLI command run from Lando — fetches the queue and inserts each
entry as a *pending* `wp_comments` row against the right post. You
moderate in wp-admin; the next static export bakes approved comments
into the HTML, exactly as today. Your own replies are written as
normal WP comment replies, so they ride the same export.

- Needs a stable page→post key in the form (embed the post ID or slug
  in a hidden field at export time; the pull script maps it back).
- Needs spam defense at the edge: Turnstile + honeypot before anything
  reaches the queue.
- On "MCP trigger": an MCP tool is plausible UX for "check the comment
  queue", but the actual transport is just an HTTPS endpoint + bearer
  token. A `bin/pull-comments.php` or `wp pull-comments` command does
  the same job with zero new infrastructure. MCP is optional sugar on
  top, not a requirement.
- The comment store itself is free to be non-WordPress: Workers KV,
  D1, or even forwarded email + a parse step. Choice is deferred —
  whatever the Worker finds cheapest for append-and-list.

**B. Store + client-side render. — rejected for now.**
Same Worker endpoint, but approved comments are also served as JSON
and rendered by JS on the page. Not needed: the approval+re-export
lag is explicitly accepted, and server-rendered comments are better
for SEO/no-JS/RSS. Could be revived later if the lag becomes
annoying.

**C. Third-party embed — fallback option, with caveats.**
Paste a `<script>` tag; comments are stored and moderated in that
system. Still viable because external comment storage is accepted and
periodic export back into WP preserves the source-of-truth story.
Per-service notes:

- **Cusdis** — deprecated. Repo is archived with an official
  deprecation notice and a manual data-export contact. Do not adopt.
- **Remark42** — a single Go binary or Docker container (~80 MiB RAM,
  one embedded data file, social/email/anonymous login). Needs a host
  that runs a persistent process: a VPS, container host, or
  always-on box. It does **not** run on ordinary shared PHP/MySQL
  WordPress hosting such as the glerner.com account. If used, it
  would live on separate infrastructure or a free container tier.
- **giscus / utterances** — free, GitHub-backed, but every commenter
  needs a GitHub account. Wrong audience for a non-technical site.
- **Hyvor Talk** — polished hosted option, but paid (~€5/mo).
- **Disqus** — free tier adds ads and tracking. Last resort.

**D. Staticman-style git round-trip.**
Submission API writes each comment as a data file into a git repo →
CI rebuilds the site. Elegant for SSG-native sites; poor fit here
because the "build" is a WP crawl, so each comment would trigger a
full re-export.

**E. No comments / mailto link.** Always available as a fallback.

### Search

DB-backed search dies with the export. Options: Pagefind or FlexSearch
(static index built at export time), Simply Static Pro / Staatic
Premium's bundled search integrations, or a site-scoped external
search engine. Only needed if the site actually exposes a search box.

### Odds and ends

- RSS feeds, sitemap.xml, robots.txt: generate during export (both
  Staatic and Simply Static handle these).
- Custom 404 page: supported by all the static hosts above.
- Redirects: `_redirects` (Pages/Netlify), Bulk Redirects or a Worker
  (Cloudflare), or baked `.htaccess`-style rules — reuse the
  migration's redirect-map output.
- WP-version leaks: strip `wp-*` URL fingerprints and `?ver=` params
  where the export tool supports it ("hide WordPress" features exist
  for exactly this).

## Open questions for the eventual implementation

Decided already: single-site output only, produced from a dedicated
merge run into a local single-site WP (the multisite itself is
archived as a SQL zip); Molten Salt Reactor is the first candidate
and gets a new domain; Cloudflare Workers hosts the static files plus
the `/api/*` endpoints, with Turnstile for spam; comments round-trip
through WP with approve-to-publish semantics; re-export fires on
publish.

- Staatic vs Simply Static — decide after a trial export of the
  candidate site. (Multisite support no longer a factor.)
- Which Cloudflare piece holds comment submissions: Workers KV, D1,
  or just forward-to-email with no queue at all?
- Who runs the comment pull — manual `lando wp` invocation, a cron,
  or an MCP tool that surfaces pending submissions in an agent
  session?
- New domain for the site, and whether the old
  `molten-salt-reactor.glerner.com` subdomain redirects there or
  stays a live (non-static) sibling. Note: a purchased domain is a
  preference, not a requirement — Workers serves free
  `<name>.workers.dev` URLs with no domain needed. A real domain from
  any registrar just needs its nameservers pointed at Cloudflare to
  attach to the Worker.
- Incremental vs full exports (Staatic Premium / Simply Static Pro)
  — matters once the site is more than a few hundred URLs; probably
  not for this candidate.

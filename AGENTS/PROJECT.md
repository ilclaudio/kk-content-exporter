# PROJECT.md


## Project Overview

KK Content Exporter is a WordPress plugin, installed on a source site, that exposes published
content as configurable, read-only JSON feeds for an external importer. An administrator configures
one or more feeds; each feed reads one or more post types and maps their fields freely to JSON keys.
The plugin queries WordPress directly: the post types do not need `show_in_rest`, and the native REST
API is not changed.

The plugin is only an exporter. The consumer (the importer) is responsible for upserts, image
downloads, timeouts, import logs and scheduling.


## Identity and requirements

| Property | Value |
|---|---|
| Name | KK Content Exporter |
| Slug and text domain | `kk-content-exporter` (also the folder name) |
| Prefix | `KKCE_` for constants; `kkce_` for functions, options, meta, hooks, capabilities, post types; `KKCE\` namespace for classes |
| License | GPL-3.0-or-later (`LICENSE`) |
| Requirements | WordPress 6.4 or later, PHP 8.3 or later |
| Current version | `VERSION.txt` (see *Version alignment* in `AGENTS/GIT_WORKFLOW.md`) |
| Distribution | Public Git repository and the official WordPress.org Plugin Directory |
| Languages | English source strings; translations from translate.wordpress.org (no bundled files, `AGENTS/I18N.md`) |


## Scope of version 1.0.0 (summary)

- Feeds stored in the private administrative post type `kkce_feed` (not exposed in REST): title for the
  name, post meta for mapping and options; no revisions (the post type supports only the title, and core
  revisions do not store post meta): a restore of the configuration is not a requirement.
- One public, read-only REST endpoint per feed: `GET /wp-json/kkce/v1/<feed-slug>`; slug unique and changed only
  by the feed editor (a feed restored from the trash while another feed uses its slug comes back without one), feed
  can be enabled or disabled; new and restored feeds start disabled.
- Post types per feed: one or more (one is the particular case). Items of different types share the
  response, its order and its pagination; a field with the post type of the item is always selectable.
- Mapping rows, starting from the output: free JSON key (proposed equal to the source name), a **value
  rule** with a declared kind, expected type (`auto`, string, HTML, number, boolean, date/time, URL,
  simple list). The mapping is a contract: every row writes its key in every item, with `null` when there is
  no value (an empty text stays `""`, an empty list `[]`); there is no option to leave a key out
  (decision of 2026-11-11). The mapping format is versioned and
  has one evaluation point, shared by the preview and the endpoint. Rule kinds of V1: Field (a source per
  post type, with a fallback chain: the first value that is present wins, so `0` and `false` stay values),
  Fixed value (also per post type), Template (text with placeholders, for concatenation), Lookup table
  (value to output, the switch) and Condition (simple if-then-else). Rules are structures filled in by the
  admin interface, not text to parse: there is no expression language in V1.
- Sources: WordPress fields shared by every post type (ID, title, content, excerpt, permalink,
  featured image as the absolute URL of the original image, `null` without one; ID, alt and modified date of
  the image may be added later; publish/modified dates, public author attributes) listed once; the language
  of the site and, with Polylang, the language of each item (code, locale or W3C code) and its translation group
  (a language fixed per feed is a Fixed value row; WPML is not supported); per post type, explicitly selected
  post meta (ACF and CMB2 fields are read as post meta, with their stored value) and the public taxonomies (a JSON
  list of the names of the terms, and the first term as a text). Fields of different post types are never merged by
  name:
  the administrator decides when they correspond. Rules can only use these selectable sources.
  Repeater, flexible content, groups, relationships and serialized structures are out of V1.
- Response: `{ "items": [...], "pagination": {...}, "meta": {...} }`; dates in ISO 8601 UTC (date-only
  fields keep `YYYY-MM-DD`); pagination `page` / `per_page` (default 50 per feed; maximum set in the plugin settings, 100 by default, no ceiling); stable order by
  modified date GMT and ID; date filters `modified_after`, `modified_before` and `published_after`,
  each of which can be turned off in the settings (a disabled filter gives HTTP 400); optional `lang` with
  Polylang (the items of one language and those of post types it does not translate; without it, every
  language).
- Access: public (anonymous, published data only) or authenticated (HTTPS + Application Password of a
  technical user with the dedicated capability `kkce_read_export`).
- Never exported: drafts, private or password-protected content, unmapped meta, author e-mail or login.
  Sources whose name looks sensitive (passwords, tokens, keys of services, sessions, capabilities, e-mail,
  login) are exported only after an explicit confirmation of the administrator for that source. The plugin never writes to
  source content and makes no external request.
- Source post types: public ones only (`public => true`), `attachment` excluded.
- Settings page (Settings API), submenu "Settings" of the Content Exporter menu, option `kkce_settings`:
  master switch of the endpoints, listing of the feed endpoint in the REST API index (on by default; it hides
  nothing from a request), authentication required for every feed, maximum items per page (100 by
  default, no ceiling; a feed cannot exceed it), removal of data on uninstall (off by default). Log retention
  is added in 1.1.0, together with the log. The page also reports what could keep the feeds from working
  (REST API blocked for anonymous requests, Application Passwords unavailable); it changes nothing by itself.
- Uninstall: nothing is removed unless the setting is on; then feeds with their meta, the settings and the
  capability `kkce_read_export` (roles and users) are deleted, along with database-backed editor error transients.
- Admin interface: native WordPress markup and vanilla JavaScript, no build step. A "Guide" page, after
  "Settings", explains the rows of a mapping, one tab per rule, with examples.
- Multisite: network activation is not supported in V1 (single-site operation).

Planned for 1.1.0 (scope of 1.0 reduced on 2026-11-24 to publish earlier): conversion of meta dates (format and
time zone of the source), ACF and CMB2 fields with their labels and formats, duplication and configuration
export/import of feeds, the IDs-only mode of the endpoint (moved from 1.0 on 2026-11-25) and the `ids` parameter, the map of the translations of an item, the diagnostics of the mapping
(aggregated log of the export errors, reasons of empty values in the preview).

Out of V1 (after the 1.0.0 release): taxonomy/meta filters, cache with ETag/Last-Modified, WPML, an
endpoint outside `/wp-json/`, cursors, network activation, and an Expression rule kind (a real expression
language), which is added only for a concrete case that the other rule kinds cannot solve.

Done: foundations, the rule mapping with its editor and preview, core and post meta sources, the feed
endpoint (pages, public and authenticated access, date filters, constant query cost per page), a test with the
real importer, the featured image, the redesigned mapping editor, the language (sources, `lang` parameter, proposed
rows), the taxonomies, the guide page, the protection of feed slugs, the documentation of a user that only reads the
feeds and the code clean-ups. The guide for the developers of an importer is `docs/reading-a-feed.md` (repository
only, not in the package). Status: 1.0.0 (2026-11-27) and 1.0.1 (2026-11-28) were submitted to WordPress.org and
reviewed, not published; 1.0.2 (2026-12-03) answered the second review (refused mappings not stored, free texts of a
mapping sanitized, damaged settings on the safe side). 1.0.3, with stricter configuration validation and clearer
notices for disabled feeds, was approved and published on WordPress.org on 2026-12-14
(https://wordpress.org/plugins/kk-content-exporter/). Next: the 1.1.0 roadmap.


## REST API interoperability requirement

**Non-interference is a mandatory requirement.** The plugin must not alter the execution or standard
behavior of WordPress core, the native REST API, or routes owned by other plugins. Its settings and
response changes apply only to its own registered routes. Global hooks must return unrelated requests
and responses unchanged, preserve existing headers, authentication and permission decisions, and never
enable or disable WordPress features globally. Temporary filters and user/post context changes must
be restored. Verify this isolation with focused regression tests whenever shared REST hooks change.

The exported API must conform to all applicable HTTP, JSON and authentication standards and follow
WordPress REST API conventions. This is a project requirement for existing endpoints and future work,
not a claim that every aspect of the development version has already been verified. The concrete
review and implementation checklist is in `AGENTS/CODING_STANDARDS.md`, *REST API standards*.

Distinguish mandatory protocol rules from recommended practices and the plugin's documented contract.
REST has no single certification or universal response, pagination or error format. Preserve the
WordPress error format and the feed response contract; do not silently introduce a competing format
or require optional features such as ETags ahead of their planned phase. Review implemented behavior
against primary sources, record confirmed deviations and test coverage gaps, and state what remains
unverified. Any intentional exception requires an explicit operator decision with its reason recorded.


## Optional integrations (read-only)

ACF, CMB2 and Polylang are **optional** and never required: the plugin may *read* simple fields of
other post types when those plugins are active, and must work without them. The plugin never uses
ACF or CMB2 for its own fields or meta: its own configuration (for example of `kkce_feed`) uses core
APIs (`register_post_meta()`, native meta boxes, the Settings API). See *Optional integrations* in
`AGENTS/CODING_STANDARDS.md`.


## Private reference documents

Available only on the maintainer machine through the `DEV/` symlink (ignored by Git, never copied
into public documentation):

- `DEV/TODO/PLANS/Archived/Plugin_WordPress_Export.md`: functional specification (what the plugin does).
- `DEV/TODO/PLANS/TODO_KKCE_Roadmap_1.1.md`: the next plan, the ordered work towards 1.1.0; the roadmap to the first
  public release (`DEV/TODO/PLANS/Archived/TODO_KKCE_Roadmap_1.0.md`, closed on 2026-12-14) and the earlier plans are
  in `DEV/TODO/PLANS/Archived/`.
- `DEV/TODO/PLANS/README.md`: index of the operational plans (read at bootstrap); each plan is a
  `DEV/TODO/PLANS/TODO_<Name>.md` file (rules: *Operational plans* in `AGENTS/AI_BEHAVIOR.md`).
- `DEV/TODO/PROCEDURES/README.md`: index of the release and publication procedures (`PROC_<Name>.md`).

When the specification and the code disagree, stop and ask the operator which one is right.


## Development site

The maintainer runs a Local (by Flywheel) site `kkce` at http://kkce.local with `WP_DEBUG` enabled;
the plugin folder is its working copy, for manual checks. The automated tests never use the site: the
integration and end-to-end suites run in their own Docker environments (wp-env; see `tests/README.md`).


## License

See `LICENSE` (GNU General Public License v3.0 or later).

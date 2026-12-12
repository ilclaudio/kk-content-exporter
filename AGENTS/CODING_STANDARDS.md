# CODING_STANDARDS.md


## Purpose
Coding rules for this plugin. Write code according to the official WordPress Coding Standards, the
WordPress.org Plugin Directory guidelines and the project conventions below.


## Quality Priorities
- Correctness and robustness (especially of what is exported: types, dates, missing values).
- Security and privacy first: never expose non-public or sensitive data.
- Accessibility of the admin screens (WCAG 2.2 AA oriented, native controls first).
- Readability and maintainability.
- Compliance with WordPress Coding Standards and WordPress.org guidelines.


## Compatibility
- WordPress: minimum 6.4; PHP: minimum 8.3 (header, `readme.txt`, `composer.json`, `phpcs.xml.dist`,
  `phpstan.neon.dist`; kept aligned by `KKCE_Release_Version_Unit_Test`).
- PHP 8.3 features are allowed and encouraged where they help: scalar and union types, `readonly`
  properties and classes, enums, `match`, typed class constants, first-class callables.
- Do not call WordPress functions introduced after 6.4 without a guard (`function_exists()`) and a
  fallback; check the `@since` of the function. Do not raise a minimum version without the operator's
  confirmation.


## Core PHP/WordPress Rules

### Formatting and documentation
- Tabs for indentation; LF line endings (`.editorconfig`, `.gitattributes`).
- File header docblock with `@package KKCE`; docblocks for every class, method and function, with
  `@param` / `@return` types precise enough for PHPStan level 8 (`array<string, mixed>`, `list<int>`, ...).
- Comments and docblocks in English.

### Naming conventions
- Namespace: `KKCE\` for every class, with sub-namespaces by area (`KKCE\Admin`, `KKCE\Rest`,
  `KKCE\Sources`, `KKCE\Output`).
- Classes: `Class_Name_With_Underscores`; file `class-class-name-with-underscores.php` in the folder of
  its sub-namespace (for example `KKCE\Admin\Feed_Editor` in includes/admin/class-feed-editor.php).
  Interfaces and traits: `interface-*.php`, `trait-*.php` (extend the autoloader when the first one is added).
- Functions, methods, variables: `snake_case`. Constants: `UPPER_CASE`.
- Everything global carries the project prefix: constants `KKCE_`; functions, options, transients,
  post meta keys, hooks (actions and filters), capabilities, post types, taxonomies, nonces,
  REST namespace and script/style handles `kkce_` / `kkce-` / `kkce/v1`.
- Post meta of the plugin's own objects use a leading underscore when they must not appear in the
  Custom Fields box (`_kkce_mapping`).

### Code structure
- Small, focused classes and methods; early returns; shallow nesting.
- Keep WordPress-dependent code (queries, hooks, options) separate from pure logic (mapping,
  normalization, validation), so that the pure logic is unit-testable without WordPress. Pure-logic
  classes receive their data as arguments and call no WordPress function; their tests use no mocks.
  Brain Monkey is reserved for the wiring layer (see *When to use which level* in `AGENTS/AI_BEHAVIOR.md`).
- Class loading is a deliberate decision (2026-11-07): WPCS file names (`class-*.php`) loaded by
  `KKCE\Autoloader`, no PSR-4 and no Composer autoloader at runtime, so that the whole plugin passes
  `WordPress.Files.FileName` without exclusions and the release ZIP contains no `vendor/`. The plugin
  has no runtime Composer dependencies; revisit this decision only if one becomes necessary (it would
  then need prefixing, for example with Strauss).
- Register hooks only from `KKCE\Plugin::boot()` or a class it wires; never as side effects of including
  a file.
- Prefer existing shared code or a scoped refactor over copying logic; do not create an abstraction
  until at least two concrete consumers need it.


## WordPress Security Checklist

### Sanitize early, escape late, always validate (mandatory on every change)
*Adopted on 2026-12-08 after the third WordPress.org review. The rest of this subsection is
project-independent and can be copied as it is into any WordPress plugin (see the portable texts of
Trigger E in `AGENTS/TRIGGERS.md`).*

These rules apply **every time code is written or changed** that adds or modifies a read of external data
or a write to the outside, not only before a release. Code that breaks them is not finished.

- **External data read**: `$_GET`, `$_POST`, `$_REQUEST`, `$_FILES`, `$_COOKIE`, `$_SERVER`, `php://input`,
  REST parameters and bodies, AJAX, decoded JSON and every field inside it, imported files, options, post/user
  meta, transients, database rows, hook arguments, data of optional plugins and browser input in JavaScript.
- **Write to the outside**: database, options, meta, transients, HTML text, attributes, URLs, textareas,
  JavaScript and DOM, JSON responses, headers, redirects, SQL, file paths and logs.

For every datum, and for every field, key, list element and option of structured data (never the
container only), the change answers the three questions in code:

1. **VALIDATE** (always, no matter what): exact type, allowed values (allow-list for closed sets),
   format and limits. A value that is not exactly an allowed one, a wrong type (a string for a boolean,
   an object for a list) or an unknown name is refused, never repaired or carried forward. An
   `is_scalar()` check, a cast, `absint()` or `sanitize_key()` is not a validation of the submitted value.
2. **SANITIZE** (as early as possible): free text is cleaned on input with the function of its context
   (`sanitize_text_field()`, `sanitize_textarea_field()`, `sanitize_key()`, `sanitize_email()`,
   `esc_url_raw()`, `absint()`, `wp_kses_post()`, ...) and validated again when sanitizing can change it.
   A value that strict validation reduces to a closed set (for example `true`/`false`) needs no further
   sanitizing; a JSON document is decoded and sanitized field by field, never as one text.
3. **ESCAPE** (as late as possible): every output is escaped at the point of output, by its context
   (`esc_html()`, `esc_attr()`, `esc_url()`, `esc_textarea()`, `wp_kses_post()`, `wp_json_encode()`,
   `textContent` in JavaScript), translated strings included (`esc_html__()`, `esc_attr_e()`, ...).

In the same change: a unit or integration test for every new or changed field that sends hostile values
(HTML/script, wrong type, unknown name, empty, too long) and expects refusal or sanitization, plus a valid
value that must survive. A comment or docblock that says a value "is already checked" is verified against
the code, never trusted. References: https://developer.wordpress.org/apis/security/sanitizing/,
https://developer.wordpress.org/apis/security/validating/, https://developer.wordpress.org/apis/security/escaping/.

### Detailed rules
- **Data-flow evidence**: validate every nested field and option against its exact type and allowed
  values; scalar checks and safe container shapes do not validate their contents. Verify comments
  claiming closed-list validation against the implementation. Record unverified flows instead of
  inferring safety from passing tools. Before a release, the complete audit of Trigger E
  (`/audit-data`, `AGENTS/TRIGGERS.md`) checks every flow.
- **Input**: `wp_unslash()` then sanitize every `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_SERVER`
  value (`sanitize_text_field()`, `sanitize_key()`, `absint()`, `esc_url_raw()`, ...). Validate against
  allow-lists where possible (post types, mapping types, JSON key pattern). A value that is not exactly an
  allowed one is refused, never repaired (`sanitize_key()` would turn `PUBLIC` into `public`).
- **Structured input** (the JSON of a mapping; WordPress.org reviews of 2026-11-28 and 2026-12-02): never store the
  submitted text. A valid mapping is rebuilt by the validator from closed lists (rules, types, sources, options);
  its free texts (values, templates, texts to match, fixed outputs) are sanitized for every user, also with
  `unfiltered_html` (`Feed_Meta::sanitize_free_texts()`; operator decision of 2026-12-08): HTML texts through `wp_kses_post()`, as WordPress does for
  post content; the result is validated again. The same function runs on save, on preview and on every read of
  the meta (`Feed_Meta::mapping()`), so a text written to the database without the sanitizer is never exported
  unsanitized. **Plain texts** (operator decision of 2026-12-11): a free text that is not HTML is kept as typed
  (`<`, `&`, entities, quotes and tags are plain characters); only the null byte and the other control characters
  go (tab and line feed stay) and line breaks become line feeds. Such a text is never written as HTML: it is
  compared, or converted to its type on output (`Normalizer`) and encoded in JSON, which is what protects the
  readers of the feed. Lookups and conditions compare both sides with the basic entities decoded
  (`Rule_Evaluator::comparable()`), so `R&amp;D` stored by WordPress matches the typed `R&D`.
  A refused mapping is not stored at all: only its errors, reduced to a row number and two keys, without the
  names the user typed. Numbers must be finite (`1e400` is refused).
  **Exception to VALIDATE** (operator decision of 2026-12-08): the mapping JSON is decoded as PHP arrays
  (`Mapping::decode()`), which cannot tell an object with keys `"0"`, `"1"`, ... from a list, nor an empty object
  from an empty list. Where a list is expected (rows, chains of sources, cases, matches, `confirmed`) such an
  object is accepted and rewritten as a list; where a map is expected (a row, the maps by post type, `options`)
  a non-empty list is refused, and an empty `[]` counts as an empty map (accepted for `options`, refused where
  the map must not be empty). A `null` `confirmed` is read as absent (no confirmation); a `null` `options`, like
  every other `null` field, is refused (`format`). The editor never sends these shapes and the stored mapping is
  always rebuilt from closed lists. Every other wrong type is refused.
- **Forms** (feed editor, settings page): a container that is not a set of fields (`kkce_feed` or`n  `kkce_settings` sent as a text) is refused as a whole and reported, and the saved values stay.
  **Exception to VALIDATE** (operator decision of 2026-12-08): unknown names inside the container are ignored,
  without an error. Only the known fields are read, so nothing unknown is ever stored.
- **Stored options**: a stored value that is damaged goes to the safe side (feeds not served, authentication
  required, no data removal), never back to the permissive defaults of a new installation.
- **Output**: escape late and by context (`esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`,
  `wp_json_encode()`); i18n with escaping helpers (`esc_html__()`, `esc_attr_e()`, ...).
- **Authorization**: `current_user_can()` before every privileged operation; admin screens and saves
  need a dedicated capability check (not only being logged in).
- **Intent**: nonces (`wp_nonce_field()` / `check_admin_referer()` / `wp_verify_nonce()`) on every
  state-changing admin action. A nonce is not authorization: always check capabilities too.
- **REST**: every route has an explicit `permission_callback`; `__return_true` only for intentionally
  public, read-only feeds with validated and bounded arguments (`args` with `type`, `minimum`,
  `maximum`, `sanitize_callback`, `validate_callback`). Authenticated feeds require the capability
  `kkce_read_export`; distinguish 401 (not authenticated) from 403 (not allowed). Errors use
  `WP_Error` with a proper `status`.
- **Export safety** (core rule of this plugin):
  - query only `publish` status, exclude password-protected posts (`has_password => false`), also for
    authenticated requests;
  - export only the mapped fields, never the whole meta set;
  - sensitive sources (names that look like passwords, tokens, keys of services, secrets, sessions,
    capabilities, user levels, e-mail, login; `Output\Sensitive_Keys`) are exported only with an explicit
    confirmation of the administrator, source by source, checked when the mapping is saved and again at
    output time; an imported mapping never carries confirmations (decision of 2026-11-10, replacing the
    plain block);
  - author: only selected public attributes (display name, ID, URL), never e-mail or login;
  - no write to source content; the endpoints are read-only.
- **SQL**: prefer `WP_Query` / meta and term APIs; for dynamic SQL use `$wpdb->prepare()`.
- **Never**: `eval`, `extract`, `unserialize()` on untrusted data, shell commands, arbitrary PHP in
  the admin UI, remote requests without the operator's decision and user consent.
- **Files**: every PHP file under `includes/` starts with `defined( 'ABSPATH' ) || exit;`;
  `uninstall.php` checks `WP_UNINSTALL_PLUGIN`.
- **Logs**: never log credentials, Application Passwords, personal data or exported content.


## REST API standards

Apply this checklist to both feed endpoints and administrative REST routes, within their different
access contracts. Use the official `wp-rest-api` skill and primary sources; separate MUST-level rules
from recommendations and plugin-specific choices. Do not describe untested behavior as compliant.

- **Isolation (mandatory):** never change core or third-party routes, global authentication, CORS,
  discovery or response handling to implement a KKCE feature. Shared hooks must verify ownership of
  the registered endpoint, not just a namespace prefix, and leave unrelated status, headers and body
  unchanged. Preserve existing authentication challenges. Do not force Application Passwords to be
  available when WordPress disables them. Restore scoped hooks and globals, including on exceptions.
  Include core/third-party response sentinels in targeted tests of changes to shared REST hooks.
- **HTTP semantics:** follow RFC 9110 for methods, status codes and required headers. GET and HEAD
  must be safe; HEAD must not send a response body. Check OPTIONS/discovery, advertised methods and
  unsupported-method handling through WordPress's actual serving pipeline, not route callbacks alone.
- **Authentication:** follow RFC 7617 for Basic authentication with Application Passwords over HTTPS,
  subject to WordPress's documented local-environment exception. A 401 must include an applicable
  `WWW-Authenticate` challenge; distinguish missing/invalid required credentials from a 403 permission
  refusal. Check upstream WordPress authentication failures as well as permission callbacks. Preserve
  resource-hiding 404 behavior and never include credentials or private details in errors or realms.
- **Representations:** emit valid interoperable JSON (RFC 8259, UTF-8) with the appropriate media type.
  Keep errors in WordPress's `code`, `message`, `data` form with the correct HTTP status. The feed
  container remains `items`, `pagination`, `meta`; RFC 9457 Problem Details and JSON:API are not required
  merely because this is a REST API. Document any explicit content-negotiation behavior.
- **Contract:** validate and describe accepted arguments, defaults, bounds and error behavior; check
  invalid JSON, invalid parameter types, collection/object shapes, empty and out-of-range pages,
  ordering and date/URL formats. Use RFC 3339-compatible timestamps for API metadata and the existing
  date-only contract where applicable. Pagination names, limits and total headers are documented
  conventions, not universal HTTP requirements; the global maximum remains operator-configurable.
- **Caching and browser clients:** inspect inherited Content-Type, cache directives, CORS and discovery
  behavior. Apply RFC 9111 when caching is used; do not allow shared caches to expose authenticated or
  administrative responses. Assess WordPress's defaults before adding custom headers. ETag and
  Last-Modified support remain a later feature, not a prerequisite for the current release.
- **Verification:** prefer integration tests for WordPress dispatch, authentication and serialization;
  capture served headers/body when dispatch alone cannot prove compliance. Use actual HTTP checks to
  assess web-server/proxy behavior. Unit tests cover pure decisions; E2E tests are unnecessary for
  protocol-only checks. Run tests only when authorized by the operator; record unexecuted checks.

Primary references:

- https://www.rfc-editor.org/rfc/rfc9110.html (HTTP semantics).
- https://www.rfc-editor.org/rfc/rfc9111.html (HTTP caching).
- https://www.rfc-editor.org/rfc/rfc7617.html (Basic authentication).
- https://www.rfc-editor.org/rfc/rfc8259.html (JSON).
- https://www.rfc-editor.org/rfc/rfc3339.html (timestamps).
- https://developer.wordpress.org/rest-api/extending-the-rest-api/routes-and-endpoints/.
- https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/.


## WordPress.org Plugin Directory Rules
(Guidelines: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/; use the
`wp-plugin-directory-guidelines` skill.)
- GPL-compatible code and assets only; record the license of every bundled third-party file.
- No external calls, tracking or remote assets without explicit user consent; no remote code.
- No obfuscated code; human-readable source shipped.
- Prefix everything global; do not pollute or override other plugins' data.
- No admin nags or upsells that hijack the dashboard; notices only when relevant and dismissible.
- `readme.txt` in the WordPress.org format, with `Stable tag` equal to the released version.
- The release ZIP contains no development tools or test data (see *Release package* in
  `AGENTS/GIT_WORKFLOW.md`).
- **Plugin Check** (https://wordpress.org/plugins/plugin-check/) complements PHPCS: run it on the
  Local site before every release and fix every error. Run it on the **built package**, not on the
  working folder: after `composer run build:zip`, from the site root,
  `wp plugin check <plugin-root>/build/kk-content-exporter`. On the working folder
  (`wp plugin check kk-content-exporter`, or Tools → Plugin Check) it also reports the development
  files (`bin/`, `tests/`, dotfiles, `AGENTS.md`), which `.distignore` keeps out of the package.
  The package must have no error and no warning.


## Optional integrations (ACF, CMB2, Polylang)
- They are optional and never required: the plugin activates and works without them, and never
  declares them in `Requires Plugins`.
- Detect them at runtime (`function_exists( 'get_field' )`, `class_exists( 'CMB2' )`,
  `function_exists( 'pll_get_post_language' )`) inside a dedicated source provider class; never call
  their functions outside it (Polylang: `Sources\Language_Provider`, which also serves the `lang` parameter of
  the endpoint).
- A mapping saved with their sources keeps working when the plugin is turned off: those sources give
  `null` and the feed is still served.
- Read only simple fields (text, HTML, number, boolean, date/time, URL, select, simple lists).
  Repeater, flexible content, groups, relationships and serialized structures are rejected with a clear
  message in V1.
- When the CMB2 configuration cannot be detected, fall back to manual entry of the meta key.
- **Never use ACF or CMB2 for the plugin's own fields or meta**: the configuration of `kkce_feed` and
  every plugin setting use core APIs (`register_post_type()`, `register_post_meta()` with
  `show_in_rest => false` and an `auth_callback`, native meta boxes, the Settings API).
- PHPStan stubs for these plugins are added together with the first code that uses them, in
  `tests/phpstan/` (`scanFiles` of `phpstan.neon.dist`): only the functions the code calls, copied from the
  version used by the integration tests (Polylang 3.9.2 in `polylang-stubs.php`), or the official stubs
  package when it has that version.
- Integration tests with the real plugin run in their own suite and process (`tests/integration/polylang/`,
  see `tests/integration/README.md`); the plugin is downloaded from WordPress.org only into the test
  environment.


## Internationalization (i18n)
- Source language: English. Every user-facing string goes through an i18n function with the
  **literal** text domain `'kk-content-exporter'` (never a variable or constant).
- Use the escaping variants when printing (`esc_html__()`, `esc_html_e()`, `esc_attr__()`).
- Use `sprintf()` / `printf()` with placeholders, never concatenated sentences; add a
  `/* translators: ... */` comment right before every call whose string has placeholders, explaining
  each one; use numbered placeholders (`%1$s`) when there is more than one; use `_n()` for plurals and
  `_x()` when a word needs context.
- Do not translate before `init` (WordPress 6.7+ reports `_load_textdomain_just_in_time` notices).
- Loading: none in the plugin. It ships no translation files and does not call `load_plugin_textdomain()`:
  WordPress loads the language packs of translate.wordpress.org by itself (decision of 2026-11-28, after
  the first review of WordPress.org; it replaces the bundled `it_IT` translation of 2026-11-06).
- Translation workflow (new strings, new language, JavaScript): `AGENTS/I18N.md`.


## Admin UI and accessibility
- No CSS framework; the layout choice is pending. Prefer native WordPress admin markup and classes
  (`wrap`, `form-table`, `notice`, `button`), native controls before ARIA.
- Every control has a visible label; errors are announced in text, not only by color; keyboard
  operable, visible focus, logical heading order.
- Enqueue assets only on the plugin's own screens, with versioned handles prefixed `kkce-`.


## Verification

Operator-approved PHPCS policy (2026-11-11): `WordPress.DB.SlowDBQuery` is disabled centrally in
`phpcs.xml.dist`; do not add inline suppressions for it. It flags meta-query arguments without measuring
their cost. Assess performance through query counts and representative data instead. Other database
security and coding-standard checks remain active. This specific decision is an exception to the rule
against weakening quality gates, not permission to disable other checks.

Pick the checks that match the change, run them, and report the ones that could not run and why.
Never state that something was verified when the check did not run. The canonical command list is in
`AGENTS/ARCHITECTURE.md` (*Quality checks*).

| Change | Check | Notes |
|---|---|---|
| Any PHP file | `composer run lint` (or `php -l <file>`) | Syntax |
| Any PHP file | `composer run phpcs` | 0 errors and 0 warnings; fix with `composer run phpcbf`; never weaken the ruleset |
| Any PHP file | `composer run phpstan` | Level 8, no baseline, no `ignoreErrors` |
| PHP, configuration or release files | `composer run test:unit` | Also run by the pre-commit hook |
| WordPress behavior (hooks firing, post types, meta, capabilities, queries, REST, activation, translations) | `composer run test:integration` | In Docker (wp-env), dedicated database `kkce_wordpress_test`; see `tests/integration/README.md` |
| Admin screens and their JavaScript (mapping editor, feed editor, settings, list of the feeds) | `composer run test:e2e` | Playwright on the wp-env development environment (started by the command when needed); includes the axe-core check of the elements of the plugin; see `tests/e2e/README.md` |
| New or changed strings | Review of the strings | English source, literal text domain, `translators:` comments; translated on translate.wordpress.org (`AGENTS/I18N.md`) |
| Runtime behavior | Activate/use the plugin on http://kkce.local with `WP_DEBUG` | No notices, warnings or deprecations in `wp-content/debug.log` |
| Before a release | Plugin Check, `composer audit` | See *WordPress.org Plugin Directory Rules* |
| Before every release and every WordPress.org submission/resubmission | Complete Trigger E (`/audit-data`) | Independent data-flow review, per-field test evidence and explicit coverage gaps; include in pre-submission evidence |

### PHPStan quality gate
Level 8 on every first-party PHP file (`phpstan.neon.dist`; `KKCE_PHPStan_Config_Unit_Test` fails when
a PHP file or folder is not analyzed, when the level is lowered or when a baseline appears). Model
WordPress's dynamic APIs with precise PHPDoc, runtime guards and, when needed, stubs in `tests/phpstan/`.
Any unavoidable exception is limited to one identifier and path, documented with its reason.

### Tests
- Choose the level of a new test in this order: unit, integration, end-to-end. End-to-end tests are the most
  expensive and are written only when strictly necessary (*Order of the test levels* in
  `AGENTS/AI_BEHAVIOR.md`).
- Unit tests in `tests/unit/`, named `KKCE_<Name>_Unit_Test.php` with a class of the same name extending
  `KKCE_Unit_Test_Case` (Brain Monkey set up and torn down for every test). Pure-logic tests do not
  use Brain Monkey expectations; mock WordPress functions only in tests of the wiring layer.
- Integration tests in `tests/integration/`, named `KKCE_<Name>_Integration_Test.php`, extending
  `WP_UnitTestCase` (each test runs in a transaction that is rolled back).
- `tests/` and `bin/` are excluded from PHPCS: follow the style of the surrounding files and `.editorconfig`.
- Do not add `phpcs:ignore` comments to `tests/`: they have no effect under the project ruleset.
  Keep plain comments when they explain intentional test setup or direct database access.
- A failing contract test (versions, requirements, PHPStan coverage, AGENTS documents) means a file
  was updated and another one forgotten: fix the data, not the test.

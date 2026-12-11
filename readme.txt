=== KK Content Exporter ===
Contributors: ioclaudio
Tags: export, json, rest-api, feed, content
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Share WordPress content with other websites and applications through custom JSON feeds with a consistent structure.

== Description ==

KK Content Exporter publishes WordPress content as custom JSON feeds. Choose the content and fields, name the output fields, and adapt their values to the structure you need.

Display articles on another website, supply a mobile app or let an importer copy content into another WordPress site or external system.

Combine posts, pages and public custom post types in one feed. Shared mapping rules and exceptions for each post type let different source fields use the same output names.

Feeds are available through dedicated, read-only REST API endpoints. The original content stays unchanged.

= Features =

* Combine multiple post types in one feed, with shared mapping rules and exceptions for each type.
* Select WordPress fields, the featured image URL, categories, tags, other taxonomies and custom fields (post meta).
* On multilingual sites with Polylang, include the language of each item and the group of its translations, or read one language only.
* Rename fields and build values using fixed text, templates, lookup tables and conditions.
* Preview the JSON before saving your feed.
* Learn every rule from the built-in guide, with examples, under **Content Exporter > Guide**.
* Share public feeds or require an Application Password, with pagination and a configurable page limit.
* Let applications read only what changed, with date filters.

Only published, non-password-protected content and selected fields are exposed. Media attachments cannot be selected as a source; images are shared as URLs. The plugin makes no requests to external services. Importing or synchronizing a separate copy is optional and handled by the receiving application.

== Installation ==

= Install and activate =

1. Upload the `kk-content-exporter` folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen.
2. Activate the plugin through the Plugins screen.

= Create your first feed =

Create a public feed of post titles and links. To see sample data, you need a published post without a password.

1. In the WordPress admin, open **Content Exporter**, add a new feed and name it **News**.
2. In **Feed settings**, enter `news` in **Slug** and select **Posts** under **Source**.
3. Under **Access**, choose **Public: anyone can read the feed**. For this public example, **Require authentication for all feeds** must be off in **Content Exporter > Settings**.
4. In **Mapping**, click **Add row**. Use **Rule** = **Field**, choose **Title**, and set **JSON key** to `title`.
5. Add a second row with **Rule** = **Field**, **Permalink** as the field, and `url` as the **JSON key**.
6. Check the preview, then turn on **Enable the feed** and click **Publish** (or **Update** for an existing feed). The feed must be both published and enabled.

For mapping examples, open **Content Exporter > Guide** or the guide links in the Mapping box.

= Read the feed =

Copy the feed URL shown below **Slug** and open it in your browser. For the example above:

`https://example.com/wp-json/kkce/v1/news`

Replace `https://example.com` with your site's address. Applications use HTTP `GET`:

    curl 'https://example.com/wp-json/kkce/v1/news?page=1&per_page=10'

Increase `page` to continue; `per_page` cannot exceed the maximum in the settings.

The JSON contains `items`, `pagination` and `meta`. Items are ordered by modification date, oldest first, then ID. Content changes during reading can move items between pages.

= Global settings =

Open **Content Exporter > Settings** to configure all feeds, then click **Save Changes**.

* **Serve the feeds** (default: on): switch all endpoints on or off; each feed must also be published and enabled.
* **Show the feed endpoint in the REST API index** (default: on): allow discovery through `/wp-json/`; hiding it does not restrict access.
* **Require authentication for all feeds** (default: off): require an authorized user's Application Password even for public feeds.
* **Maximum items per page** (default: 100): reject requests above this limit. Large pages may slow down the site.
* **Date filters** (default: all on): allow `modified_after`, `modified_before` and `published_after`; disabled filters return an error.
* **Delete all the data of the plugin when the plugin is deleted** (default: off): delete feeds, settings and the plugin's access permission on uninstall. Deactivation keeps them; source content is always kept.

= Diagnostic messages =

The settings page warns about blocked anonymous REST access, unavailable Application Passwords and enabled feeds exporting fields confirmed as sensitive or personal. Check that sharing these fields is intended, especially for public feeds. These messages do not change settings automatically.

== Frequently Asked Questions ==

= Which custom fields can I export? =

Select simple post meta values (text, numbers, booleans), or enter a meta key manually. ACF and CMB2 fields can be read as stored post meta; repeaters, groups, relationships and other complex structures are not supported.

= Which author details can I export? =

Only mapped author fields: ID, display name and archive URL (the URL requires confirmation), never e-mail. The preview warns when the display name matches the login or the archive URL may reveal it.

= What happens when a field has no value? =

Every item includes every JSON key configured in the mapping. A missing value is returned as `null`; an empty text stays `""` and an empty list stays `[]`.

= How do I read an authenticated feed? =

Choose **Authenticated** under **Access** and save the feed. Your application must use HTTPS and a WordPress Application Password for an authorized user. Administrators receive access when the plugin is activated. Being logged into WordPress in a browser is not enough.

= Which user should an application use to read authenticated feeds? =

Use a dedicated user with only the `kkce_read_export` capability. With WP-CLI:

    wp role create kkce_reader "Feed reader"
    wp cap add kkce_reader kkce_read_export
    wp user create feed-reader feed-reader@example.com --role=kkce_reader
    wp user application-password create feed-reader "Importer" --porcelain

The last command prints the Application Password. Send it with the user name using HTTP Basic authentication over HTTPS. This role cannot access the dashboard. Without WP-CLI, create the role with a role editor plugin, then create an Application Password in the user's profile as an administrator.

Revoke the password or delete the user when no longer needed. The plugin never generates or stores passwords. Uninstall cleanup removes its capability, but keeps the custom role.

= How can an application read only what changed? =

Use `modified_after` with a time zone, for example `?modified_after=2026-11-01T10:00:00Z`. Add `modified_before` for a fixed time window. Process all pages before advancing the saved time. The other date filter is `published_after`.

Saving an item updates its modification date. Code changes only to custom fields, terms or the featured image may leave that date unchanged: date filters miss them until the item is saved again. Deleted or unpublished items disappear without a deletion notification. Read the whole feed periodically to reconcile any imported copy.

= Does it work on a multilingual site? =

Yes, with Polylang. Use `?lang=en` to select a language; without `lang`, all languages are returned. Items of post types that Polylang does not translate are always included. Map **Language code** and **Translation group** to identify each item's language and connect translations. WPML is not supported.

= Why does my feed answer "not found"? =

A feed must be published, enabled and have mapping rows, with **Serve the feeds** on in the settings. Draft, pending and scheduled feeds answer "not found" even when enabled. The URL must match the feed's lowercase slug exactly.

A restored feed starts disabled. If another feed took its slug, the editor reports it: choose a new slug.

Other errors: a wrong parameter (for example a page size above the maximum, a date without a time zone or an unknown language) gives "bad request" with an explanation; an authenticated feed read without an Application Password gives "unauthorized", and one read by a user without access gives "forbidden".

= Does the plugin change my content or WordPress's REST API? =

No. It leaves the original content, its visibility and WordPress's existing REST API unchanged. Feeds have their own addresses and configuration.

= Is the plugin available in my language? =

The plugin is written in English. Anyone can contribute on translate.wordpress.org. WordPress installs available language packs automatically for the site's language.

= Does the plugin work on a multisite network? =

It works on a single site. Network activation is not supported in this version: activate the plugin on each site where you need it.

== Screenshots ==

1. The Mapping box: each row writes one JSON key, with a live preview of the items a reader will receive.
2. Feed settings: address, source content types, public or authenticated access, items per page and status.
3. The list of feeds with their address, source, access and status.
4. Global settings: serving the feeds, REST API index, authentication, page limit and date filters.
5. The built-in guide that explains every mapping rule with examples.
6. The JSON of a public feed, read with a plain GET request without authentication.

== Changelog ==

= 1.0.3 =
* First public release.

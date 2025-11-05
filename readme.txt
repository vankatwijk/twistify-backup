- Backup

Dumps only the current site’s DB tables (multisite-safe using get_blog_prefix()).

Zips uploads/, plugins/, themes/, mu-plugins/ (togglable).

Skips cache directories by default.

Adds a manifest.json for sanity.

Streams the ZIP to your browser for download.

- Restore

Upload a ZIP produced by this plugin.

Choose what to restore (uploads/plugins/themes/mu-plugins/database).

Database restore only touches current site tables (prefix-checked).

Requires typing a confirmation sentence to proceed.

- Multisite

A Network Admin page lets you pick a blog_id and operate on that site.

All DB operations are scoped to the selected blog’s tables.
# Changelog

## 1.1.0

**Security. If you use 1.0, update every site that has the connector: run `wp_connector_update` on it.**

- 1.0 saved backups as `<file>.wpmcp-bak` beside the original, where a browser could open them as plain text. Backups now go to private storage, and updating moves the old ones there. If you ever edited a file holding passwords or keys through 1.0 (such as `wp-config.php` with full access on), change those credentials.
- 1.0's rescue token never expired. Rescue now accepts only the current connection token and stops when it is revoked or expires.
- The token is no longer passed along if a site redirects to another host, and plain `http` addresses are refused.
- Deleting a folder no longer follows symbolic links. Folders the site needs cannot be deleted.

**Added**

- `wp_updates`, `wp_upgrade`: core, plugin and theme updates with a database backup, a copy of each plugin or theme, a check after each one, and automatic rollback of a plugin or theme that breaks the site.
- `wp_rollback`, `wp_backup`: put a plugin or theme back; create, list, download and delete backups.
- `wp_check`: visits the main pages, and optionally fills a test WooCommerce cart, and compares with the last check.
- `wp_file_upload`, `wp_file_download`: files and folders straight between your computer and the site.
- `wp_file_versions`: ten versions per file, always including the original.
- `wp_log`: every change made through the connection, also shown in Settings → WP MCP.
- `wp_connector_update`: updates the plugin on the site over the existing connection.
- `wp_media_upload` takes a folder.

**Changed**

- PHP with a syntax error is refused, and a PHP change that stops the site working is undone.
- New PHP code takes effect at once instead of when the server's code cache expires.
- `wp_cache_purge` uses each cache plugin's own purge and no longer deletes the whole `wp-content/cache` folder.
- Deleting the plugin in wp-admin removes its options and its backups.

## 1.0.0

First version.

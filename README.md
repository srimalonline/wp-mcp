# wp-mcp

![wp-mcp](assets/thumbnail.png)

Look after WordPress sites from Claude Code, or any MCP client, on ordinary shared
hosting: no SSH, no WP-CLI. Edit content and theme files, and run **updates that
back up first, check the site after each step, and undo themselves if it breaks**.

> **Using 1.0?** Update every connected site with `wp_connector_update`. 1.0 left
> backup files where a browser could read them. See the [changelog](CHANGELOG.md).

## How it works

- **The connector** (`wp-mcp-connector.zip`): a small WordPress plugin, installed
  once per site. It issues the token and does the work on the server.
- **The MCP server** (`server.mjs`): runs on your computer and talks to the
  connector and to WordPress's own REST API.

## Set up

```sh
git clone https://github.com/srimalonline/wp-mcp.git
cd wp-mcp && npm install
claude mcp add --scope user wordpress -- node "$PWD/server.mjs"
```

Then, for each site:

1. Download `wp-mcp-connector.zip` from [Releases](https://github.com/srimalonline/wp-mcp/releases)
   and upload it in Plugins → Add New → Upload. Activate it.
2. Settings → **WP MCP** → *Generate token* (1 hour, 8 hours, 24 hours or 7 days). It is shown once.
3. Tell Claude: `connect to https://example.com with token wpmcp_xxx, call it "clientx"`.
4. When finished: `disconnect from clientx`. The token stops working on the site and is removed from your computer.

Needs Node 20+, and on the site WordPress 5.9+ and PHP 7.4+. Tested on WordPress 7.1 and 7.2.

## Tools

| tool | does |
|---|---|
| `wp_connect` `wp_disconnect` `wp_sites` | connections |
| `wp_connector_update` | update the connector on a site |
| `wp_updates` | list waiting core, plugin and theme updates |
| `wp_upgrade` | back up, update one at a time, check, roll back what breaks |
| `wp_rollback` | put a plugin or theme back from a saved copy |
| `wp_backup` | database, plugin or theme: create, list, download, delete |
| `wp_check` | visit the main pages, fill a test WooCommerce cart, compare with last time |
| `wp_log` | what was changed through the connection |
| `wp_content_list/get/create/update/delete` | posts, pages, any custom post type |
| `wp_media_upload` | a file or a whole folder to the media library |
| `wp_plugins` `wp_themes` | list, install, activate, delete |
| `wp_file_list/read/write/delete` | files under `wp-content` |
| `wp_file_upload` `wp_file_download` | files and folders to and from your computer |
| `wp_file_versions` `wp_file_restore` | undo, even when the site is down |
| `wp_cache_purge` | clear page caches |
| `wp_api` | any other REST request (settings, WooCommerce, menus, users) |

## What you should know about safety

**A token is administrator access.** Whoever holds it can change files and run code
on the site until it expires. Keep it short-lived, and disconnect when you finish.

- Tokens are stored hashed on the site. On your computer they sit in `sites.json`
  (readable only by you, ignored by git) until you disconnect.
- File access stops at `wp-content`. `define('WPMCP_ALLOW_FULL', true);` in
  `wp-config.php` opens the whole WordPress folder. Turn it off again afterwards.
- Backups live in a folder with a random name, outside the public folder when the
  host allows it, otherwise in `wp-content` with deny rules. nginx ignores
  those rules, so there the random name is the protection.
- Database backups contain customer data. Delete them when you no longer need
  them; Settings → WP MCP lists them and has a button.
- `rescue.php` can be called without WordPress, so that a crashed site can be
  repaired. It only puts back saved versions, and only with a live token.
- Rolling back a plugin restores its files. Database changes made by the newer
  version stay; the database backup is for that, and restoring it is up to you
  (phpMyAdmin or your host's import tool).
- `wp_upgrade` does not roll back WordPress core itself.

## Test

`test/e2e.mjs` runs the whole thing against a throwaway local WordPress, broken
updates included. See the top of the file.

## Licence

GPL-2.0-or-later.

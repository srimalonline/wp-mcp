<?php
/** Site operations: updates, upgrades, rollback, database backup, page caches. */

if (!defined('ABSPATH')) exit;

final class WPMCP_Ops {

	private static function err($code, $msg, $status = 400) {
		return new WP_Error($code, $msg, ['status' => $status]);
	}

	private static function load() {
		foreach (['class-wp-upgrader', 'file', 'misc', 'update', 'plugin', 'theme'] as $f) require_once ABSPATH . "wp-admin/includes/$f.php";
	}

	/* ------------------------------------------------------------- updates */

	public static function ep_updates() {
		self::load();
		wp_clean_plugins_cache(true);
		wp_clean_themes_cache(true);
		wp_version_check([], true);
		wp_update_plugins();
		wp_update_themes();

		$core = [];
		foreach ((array) get_core_updates() as $u) {
			if (is_object($u) && $u->response === 'upgrade') $core[] = ['version' => $u->current, 'locale' => $u->locale];
		}
		$plugins = [];
		$t = get_site_transient('update_plugins');
		foreach ((array) ($t->response ?? []) as $file => $r) {
			if (!is_file(WP_PLUGIN_DIR . "/$file")) continue;
			$d = get_plugin_data(WP_PLUGIN_DIR . "/$file", false, false);
			$plugins[] = [
				'plugin' => $file, 'name' => $d['Name'], 'from' => $d['Version'], 'to' => $r->new_version ?? null,
				'active' => is_plugin_active($file), 'needs_php' => $r->requires_php ?? null, 'needs_wp' => $r->requires ?? null,
				'tested_to' => $r->tested ?? null, 'package' => !empty($r->package),
			];
		}
		$themes = [];
		$t = get_site_transient('update_themes');
		foreach ((array) ($t->response ?? []) as $slug => $r) {
			$themes[] = ['theme' => $slug, 'from' => wp_get_theme($slug)->get('Version'), 'to' => $r['new_version'] ?? null, 'active' => get_stylesheet() === $slug || get_template() === $slug];
		}
		return [
			'wp_version' => get_bloginfo('version'), 'php_version' => PHP_VERSION,
			'core' => $core, 'plugins' => $plugins, 'themes' => $themes,
			'database_upgrade_pending' => self::db_pending(),
			'can_update' => ['core' => current_user_can('update_core'), 'plugins' => current_user_can('update_plugins'), 'themes' => current_user_can('update_themes'), 'filesystem' => get_filesystem_method()],
		];
	}

	private static function db_pending() {
		global $wp_db_version;
		return (int) get_option('db_version') !== (int) $wp_db_version;
	}

	/** One item per call. Plugins and themes are copied first, and the copy's id is returned for rollback. */
	public static function ep_upgrade($req) {
		self::load();
		@set_time_limit(300);
		ignore_user_abort(true);
		$type = $req['type'];
		$item = (string) ($req['item'] ?? '');
		$caps = ['core' => 'update_core', 'plugin' => 'update_plugins', 'theme' => 'update_themes'];
		if (!isset($caps[$type])) return self::err('wpmcp_upgrade', 'type must be core, plugin or theme.');
		if (!current_user_can($caps[$type])) return self::err('wpmcp_upgrade', 'Updates are switched off on this site, or this user may not run them.', 403);
		if (get_filesystem_method() !== 'direct') return self::err('wpmcp_upgrade', 'WordPress cannot write its own files here, so it would ask for FTP details.', 501);

		$skin = new Automatic_Upgrader_Skin();

		if ($type === 'core') {
			wp_version_check([], true);
			$u = null;
			foreach ((array) get_core_updates() as $c) {
				if (is_object($c) && $c->response === 'upgrade' && ($item === '' || $c->current === $item)) { $u = $c; break; }
			}
			if (!$u) return self::err('wpmcp_upgrade', $item ? "WordPress $item is not on offer." : 'WordPress is already up to date.', 404);
			$from = get_bloginfo('version');
			$res  = (new Core_Upgrader($skin))->upgrade($u, ['attempt_rollback' => true]);
			if (is_wp_error($res)) return self::err($res->get_error_code(), $res->get_error_message() . ' | ' . implode(' | ', $skin->get_upgrade_messages()), 500);
			if (!$res) return self::err('wpmcp_upgrade', 'Upgrade failed: ' . implode(' | ', $skin->get_upgrade_messages()), 500);
			return ['upgraded' => 'core', 'from' => $from, 'to' => $u->current, 'next' => 'POST /upgrade-db'];
		}

		if ($type === 'plugin') {
			if (!array_key_exists($item, get_plugins())) return self::err('wpmcp_upgrade', 'Plugin not found. Use the file name from the updates list, e.g. akismet/akismet.php.', 404);
			wp_update_plugins();
			$offer = get_site_transient('update_plugins')->response[$item] ?? null;
			if (!$offer) return self::err('wpmcp_upgrade', "$item has no update waiting.", 404);
			if (!empty($offer->requires_php) && version_compare(PHP_VERSION, $offer->requires_php, '<')) return self::err('wpmcp_upgrade', "Needs PHP {$offer->requires_php}; this site runs " . PHP_VERSION . '.', 409);
			if (!empty($offer->requires) && !is_wp_version_compatible($offer->requires)) return self::err('wpmcp_upgrade', "Needs WordPress {$offer->requires}.", 409);
			$from   = get_plugin_data(WP_PLUGIN_DIR . "/$item", false, false)['Version'];
			$was    = is_plugin_active($item);
			$slug   = dirname($item);
			$backup = $slug === '.' ? WPMCP_Store::snapshot(WP_PLUGIN_DIR . "/$item") : WPMCP_Store::zip(WP_PLUGIN_DIR . "/$slug", 'plugin', "$slug-$from");
			if (is_wp_error($backup)) return $backup;
			$res = (new Plugin_Upgrader($skin))->bulk_upgrade([$item]);
			wp_clean_plugins_cache(true);
			clearstatcache();
			$to = is_file(WP_PLUGIN_DIR . "/$item") ? get_plugin_data(WP_PLUGIN_DIR . "/$item", false, false)['Version'] : null;
			return self::result($res, $item, $skin, ['upgraded' => $item, 'from' => $from, 'to' => $to, 'was_active' => $was, 'active' => is_plugin_active($item), 'rollback' => is_array($backup) ? $backup['id'] : null]);
		}

		$theme = wp_get_theme($item);
		if ($item === '' || !$theme->exists()) return self::err('wpmcp_upgrade', 'Theme not found.', 404);
		wp_update_themes();
		if (empty(get_site_transient('update_themes')->response[$item])) return self::err('wpmcp_upgrade', "$item has no update waiting.", 404);
		$from   = $theme->get('Version');
		$backup = WPMCP_Store::zip($theme->get_stylesheet_directory(), 'theme', "$item-$from");
		if (is_wp_error($backup)) return $backup;
		$res = (new Theme_Upgrader($skin))->bulk_upgrade([$item]);
		wp_clean_themes_cache(true);
		clearstatcache();
		return self::result($res, $item, $skin, ['upgraded' => $item, 'from' => $from, 'to' => wp_get_theme($item)->get('Version'), 'rollback' => $backup['id']]);
	}

	private static function result($res, $item, $skin, $out) {
		if (function_exists('opcache_reset')) @opcache_reset();
		$r = is_array($res) ? ($res[$item] ?? null) : $res;
		if (is_wp_error($r)) return self::err($r->get_error_code(), $r->get_error_message() . (empty($out['rollback']) ? '' : " (previous copy: {$out['rollback']})"), 500);
		if (!is_array($r) || $out['from'] === $out['to']) return self::err('wpmcp_upgrade', 'Update did not complete: ' . implode(' | ', $skin->get_upgrade_messages()) . (empty($out['rollback']) ? '' : " (previous copy: {$out['rollback']})"), 500);
		return $out;
	}

	/** Runs in its own request, after the new core code is the code being loaded. */
	public static function ep_upgrade_db() {
		if (!current_user_can('update_core')) return self::err('wpmcp_upgrade', 'Not allowed.', 403);
		@set_time_limit(300);
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$from = get_option('db_version');
		if (self::db_pending()) { wp_upgrade(); wp_cache_flush(); }
		return ['from' => $from, 'to' => get_option('db_version'), 'wp_version' => get_bloginfo('version')];
	}

	/** Put a plugin or theme folder back from its saved copy. Files only: database changes stay. */
	public static function ep_rollback($req) {
		self::load();
		@set_time_limit(300);
		$id   = (string) $req['id'];
		$file = WPMCP_Store::backup_path($id);
		if (is_wp_error($file)) return $file;
		if (!is_file($file)) return self::err('wpmcp_rollback', 'No such backup.', 404);
		$kind = strtok($id, '-');
		if ($kind !== 'plugin' && $kind !== 'theme') return self::err('wpmcp_rollback', 'Only plugin and theme copies can be put back this way.');
		if (!current_user_can($kind === 'plugin' ? 'update_plugins' : 'update_themes')) return self::err('wpmcp_rollback', 'File changes are switched off on this site.', 403);

		$zip = new ZipArchive();
		if ($zip->open($file) !== true || !$zip->numFiles) return self::err('wpmcp_rollback', 'The backup cannot be opened.', 500);
		$slug = strtok($zip->getNameIndex(0), '/');
		$root = $kind === 'plugin' ? WP_PLUGIN_DIR : get_theme_root($slug);
		$dest = $root . '/' . $slug;
		$rand = strtolower(wp_generate_password(8, false, false));
		$tmp  = $root . '/.wpmcp-new-' . $rand; // dot folders are ignored by WordPress
		$old  = $root . '/.wpmcp-old-' . $rand;

		$saved = is_dir($dest) ? WPMCP_Store::zip($dest, $kind, $slug . '-before-rollback') : null;
		if (is_wp_error($saved)) return $saved;
		if (!$zip->extractTo($tmp) || !is_dir("$tmp/$slug")) { if (is_dir($tmp)) WPMCP_Store::rrmdir($tmp); return self::err('wpmcp_rollback', 'Could not unpack the backup.', 500); }
		$zip->close();
		if (is_dir($dest) && !@rename($dest, $old)) { WPMCP_Store::rrmdir($tmp); return self::err('wpmcp_rollback', 'Could not move the current folder aside.', 500); }
		if (!@rename("$tmp/$slug", $dest)) { if (is_dir($old)) @rename($old, $dest); WPMCP_Store::rrmdir($tmp); return self::err('wpmcp_rollback', 'Could not put the backup in place; the current version is untouched.', 500); }
		WPMCP_Store::rrmdir($tmp);
		if (is_dir($old)) WPMCP_Store::rrmdir($old);
		if (function_exists('opcache_reset')) @opcache_reset();
		$kind === 'plugin' ? wp_clean_plugins_cache(true) : wp_clean_themes_cache(true);
		return ['rolled_back' => $slug, 'from_backup' => $id, 'undo' => $saved ? $saved['id'] : null, 'note' => 'Files only. Any database change the newer version made is still there.'];
	}

	/* ------------------------------------------------------------- backups */

	public static function ep_backups() {
		$d = WPMCP_Store::dir();
		if (is_wp_error($d)) return $d;
		return ['location' => WPMCP_Store::outside_web() ? 'outside the public folder' : 'private folder in wp-content', 'path' => $d, 'backups' => WPMCP_Store::backups()];
	}

	public static function ep_backup_folder($req) {
		$type = $req['type'] === 'theme' ? 'theme' : 'plugin';
		$slug = (string) $req['slug'];
		if (!preg_match('/^[A-Za-z0-9._-]+$/', $slug) || trim($slug, '.') === '') return self::err('wpmcp_backup', 'Provide the folder name.');
		return WPMCP_Store::zip(($type === 'theme' ? get_theme_root($slug) : WP_PLUGIN_DIR) . "/$slug", $type, $slug);
	}

	public static function ep_backup_read($req) {
		$f = WPMCP_Store::backup_path($req['id']);
		if (is_wp_error($f)) return $f;
		if (!is_file($f)) return self::err('wpmcp_backup', 'No such backup.', 404);
		$off = max(0, (int) $req['offset']);
		$raw = (string) file_get_contents($f, false, null, $off, 2097152);
		return ['id' => $req['id'], 'size' => filesize($f), 'offset' => $off, 'length' => strlen($raw), 'content_b64' => base64_encode($raw)] + ($off === 0 ? ['md5' => md5_file($f)] : []);
	}

	public static function ep_backup_delete($req) {
		$ids  = !empty($req['all']) ? array_column(WPMCP_Store::backups(), 'id') : (array) ($req['ids'] ?? []);
		$done = [];
		foreach ($ids as $id) {
			$f = WPMCP_Store::backup_path($id);
			if (is_wp_error($f)) return $f;
			if (!is_file($f)) return self::err('wpmcp_backup', "No such backup: $id", 404);
			if (!@unlink($f)) return self::err('wpmcp_backup', "Could not delete $id", 500);
			$done[] = $id;
		}
		return ['deleted' => $done];
	}

	/**
	 * Database dump in steps, so a slow host never hits its time limit.
	 * Call with no id to start, then repeat with the returned id until done is true.
	 */
	public static function ep_backup_db($req) {
		global $wpdb;
		$d = WPMCP_Store::dir();
		if (is_wp_error($d)) return $d;
		@set_time_limit(300);
		$start = microtime(true);

		$id = (string) ($req['id'] ?? '');
		if ($id === '') {
			$id     = WPMCP_Store::backup_name('db', wp_parse_url(home_url(), PHP_URL_HOST) ?: 'site', '.sql.gz');
			$tables = [];
			$views  = 0;
			foreach ($wpdb->get_results('SHOW FULL TABLES', ARRAY_N) as $r) {
				if (empty($req['all_tables']) && strpos($r[0], $wpdb->base_prefix) !== 0) continue;
				if ($r[1] === 'BASE TABLE') $tables[] = $r[0]; else $views++;
			}
			$state = ['tables' => $tables, 'next' => 0, 'rows' => 0, 'views_skipped' => $views];
			$head  = "-- WP MCP Connector database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n";
		} else {
			$path = WPMCP_Store::backup_path($id);
			if (is_wp_error($path)) return $path;
			$state = json_decode((string) @file_get_contents("$d/tmp/$id.json"), true);
			if (!$state) return self::err('wpmcp_backup', 'No backup in progress with that id.', 404);
			$head = '';
		}
		$path = "$d/tmp/$id"; // moves to backups/ only when complete
		$gz   = gzopen($path, $head ? 'wb6' : 'ab6');
		if (!$gz) return self::err('wpmcp_backup', 'Cannot write the backup file.', 500);
		@chmod($path, 0600);
		if ($head) gzwrite($gz, $head);

		while ($state['next'] < count($state['tables'])) {
			$n = self::dump_table($gz, $state['tables'][$state['next']]);
			if (is_wp_error($n)) { gzclose($gz); @unlink($path); @unlink("$d/tmp/$id.json"); return $n; }
			$state['rows'] += $n;
			$state['next']++;
			if (microtime(true) - $start > 15) break;
		}
		$done = $state['next'] >= count($state['tables']);
		if ($done) gzwrite($gz, "\nSET UNIQUE_CHECKS=1;\nSET FOREIGN_KEY_CHECKS=1;\n-- complete\n");
		if (!gzclose($gz)) return self::err('wpmcp_backup', 'Writing failed, the disk may be full.', 500);

		if (!$done) {
			file_put_contents("$d/tmp/$id.json", wp_json_encode($state));
			return ['id' => $id, 'done' => false, 'tables_done' => $state['next'], 'tables' => count($state['tables'])];
		}
		@unlink("$d/tmp/$id.json");
		$tail = '';
		$h = gzopen($path, 'rb');
		while (!gzeof($h)) $tail = substr($tail . gzread($h, 262144), -20);
		gzclose($h);
		if (strpos($tail, '-- complete') === false || !rename($path, "$d/backups/$id")) { @unlink($path); return self::err('wpmcp_backup', 'The backup did not verify and was removed.', 500); }
		return ['id' => $id, 'done' => true, 'tables' => count($state['tables']), 'rows' => $state['rows'], 'views_skipped' => $state['views_skipped'], 'bytes' => filesize("$d/backups/$id")];
	}

	private static function dump_table($gz, $t) {
		global $wpdb;
		$db = $wpdb->dbh;
		$q  = '`' . str_replace('`', '``', $t) . '`';
		$c  = $wpdb->get_row("SHOW CREATE TABLE $q", ARRAY_N);
		if (!$c) return self::err('wpmcp_backup', "Could not read the structure of $t.", 500);
		gzwrite($gz, "\nDROP TABLE IF EXISTS $q;\n{$c[1]};\n");

		$cols = []; // generated columns cannot be inserted
		foreach ($wpdb->get_results("SHOW COLUMNS FROM $q", ARRAY_A) as $col) {
			if (stripos($col['Extra'], 'VIRTUAL GENERATED') === false && stripos($col['Extra'], 'STORED GENERATED') === false) $cols[] = '`' . str_replace('`', '``', $col['Field']) . '`';
		}
		$list = implode(',', $cols);
		$r    = mysqli_query($db, "SELECT $list FROM $q", MYSQLI_USE_RESULT);
		if (!$r) return self::err('wpmcp_backup', "Could not read $t: " . mysqli_error($db), 500);
		$kinds = [];
		foreach (mysqli_fetch_fields($r) as $f) {
			$text    = in_array($f->type, [249, 250, 251, 252, 253, 254, 255], true);
			$kinds[] = $f->type === 16 ? 'bit' : ($text && $f->charsetnr === 63 ? 'bin' : 'str');
		}
		$rows = 0; $buf = []; $len = 0; $failed = false;
		$flush = function () use (&$buf, &$len, &$failed, $gz, $q, $list) {
			if ($buf && !gzwrite($gz, "INSERT INTO $q ($list) VALUES\n" . implode(",\n", $buf) . ";\n")) $failed = true;
			$buf = []; $len = 0;
		};
		while ($row = mysqli_fetch_row($r)) {
			$v = [];
			foreach ($row as $i => $x) {
				if ($x === null) $v[] = 'NULL';
				elseif ($kinds[$i] === 'bit') $v[] = (string) (int) $x;
				elseif ($kinds[$i] === 'bin') $v[] = $x === '' ? "''" : '0x' . bin2hex($x);
				else $v[] = "'" . mysqli_real_escape_string($db, $x) . "'";
			}
			$s     = '(' . implode(',', $v) . ')';
			$buf[] = $s;
			$len  += strlen($s);
			$rows++;
			if ($len > 500000) $flush();
		}
		$errno = mysqli_errno($db);
		mysqli_free_result($r);
		$flush();
		if ($errno || $failed) return self::err('wpmcp_backup', "Backup stopped at $t.", 500);
		return $rows;
	}

	/* --------------------------------------------------------------- caches */

	public static function ep_cache_purge() {
		$done = [];
		$call = function ($label, $fn) use (&$done) { if (function_exists($fn)) { $fn(); $done[] = $label; } };
		$call('WP Super Cache', 'wp_cache_clear_cache');
		$call('W3 Total Cache', 'w3tc_flush_all');
		$call('WP Rocket', 'rocket_clean_domain');
		$call('SiteGround Optimizer', 'sg_cachepress_purge_cache');
		if (defined('LSCWP_V')) { do_action('litespeed_purge_all'); $done[] = 'LiteSpeed Cache'; }
		foreach (['boost-cache/cache' => 'Jetpack Boost', 'cache/supercache' => 'WP Super Cache files', 'cache/page_enhanced' => 'W3 Total Cache files'] as $p => $label) {
			$dir = WP_CONTENT_DIR . '/' . $p;
			if (is_dir($dir) && !is_link($dir)) { WPMCP_Store::rrmdir($dir); $done[] = $label; }
		}
		wp_cache_flush();
		$done[] = 'WordPress object cache';
		return ['purged' => $done, 'note' => 'A CDN such as Cloudflare in front of the site keeps its own copy.'];
	}
}

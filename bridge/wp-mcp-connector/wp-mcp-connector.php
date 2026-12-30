<?php
/**
 * Plugin Name: WP MCP Connector
 * Description: Connect this site to an MCP client with a token that expires. While connected: content, media, plugins, themes, files, updates and backups. Disconnect any time.
 * Version: 1.1.0
 * Requires at least: 5.9
 * Requires PHP: 7.4
 * Author: Srimal Fernando
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/inc/store.php';
require_once __DIR__ . '/inc/ops.php';

final class WPMCP_Connector {

	const NS         = 'wp-mcp/v1';
	const OPT_TOKENS = 'wpmcp_tokens';
	const VERSION    = '1.1.0';
	const MAX_READ   = 4194304; // 4 MB per file read

	private static $via_token = false;

	public static function boot() {
		add_filter('determine_current_user', [__CLASS__, 'auth'], 20);
		add_action('rest_api_init', [__CLASS__, 'routes']);
		add_filter('rest_post_dispatch', [__CLASS__, 'log_request'], 10, 3);
		add_action('admin_init', [__CLASS__, 'maybe_migrate']);
		add_action('rest_api_init', [__CLASS__, 'maybe_migrate'], 5);
		add_action('admin_menu', [__CLASS__, 'menu']);
		add_action('admin_post_wpmcp_generate', [__CLASS__, 'handle_generate']);
		add_action('admin_post_wpmcp_disconnect', [__CLASS__, 'handle_disconnect']);
		add_action('admin_post_wpmcp_clear', [__CLASS__, 'handle_clear']);
		register_deactivation_hook(__FILE__, [__CLASS__, 'revoke_all']);
	}

	/* ---------------------------------------------------------------- setup */

	/** First run of a new version: move 1.0's public backups away and retire its permanent rescue token. */
	public static function maybe_migrate() {
		if (get_option('wpmcp_version') !== self::VERSION) {
			$r = WPMCP_Store::sweep_legacy();
			if (is_wp_error($r)) return;
			delete_option('wpmcp_rescue_token');
			@unlink(__DIR__ . '/.rescue-secret');
			update_option('wpmcp_version', self::VERSION, false);
			self::write_rescue_config();
		} elseif (get_option(self::OPT_TOKENS) && !is_file(__DIR__ . '/rescue-config.php')) {
			self::write_rescue_config(); // reinstalling the plugin removes the file
		}
	}

	/**
	 * What rescue.php needs when WordPress cannot run. A .php file that only
	 * returns an array, so opening it in a browser shows nothing.
	 */
	public static function write_rescue_config() {
		$file = __DIR__ . '/rescue-config.php';
		$rec  = get_option(self::OPT_TOKENS, []);
		$rec  = is_array($rec) ? reset($rec) : null;
		if (!$rec || empty($rec['hash']) || time() > (int) $rec['expires']) {
			if (is_file($file)) @unlink($file);
			WPMCP_Store::fresh($file);
			return false;
		}
		$store = WPMCP_Store::dir();
		if (is_wp_error($store)) return false;
		$cfg = ['hash' => $rec['hash'], 'expires' => (int) $rec['expires'], 'store' => $store, 'base' => self::base_dir(), 'plugins' => wp_normalize_path(WP_PLUGIN_DIR), 'themes' => wp_normalize_path(get_theme_root())];
		$ok  = @file_put_contents($file, '<?php return ' . var_export($cfg, true) . ";\n") !== false;
		@chmod($file, 0600);
		WPMCP_Store::fresh($file);
		return $ok;
	}

	public static function revoke_all() {
		delete_option(self::OPT_TOKENS);
		self::write_rescue_config();
	}

	/** Every change made through the token is recorded: what and when, never the content. */
	public static function log_request($response, $server, $request) {
		if (self::$via_token && !in_array($request->get_method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
			$row = ['time' => gmdate('Y-m-d H:i:s'), 'action' => $request->get_method() . ' ' . $request->get_route(), 'status' => $response->get_status()];
			foreach (['path', 'item', 'slug', 'id', 'type', 'plugin'] as $k) {
				if (is_scalar($request[$k] ?? null) && $request[$k] !== '') $row[$k] = substr((string) $request[$k], 0, 200);
			}
			if ($request->get_route() !== '/' . self::NS . '/fs/upload' || !empty($request['done'])) WPMCP_Store::log($row);
		}
		return $response;
	}

	/* ----------------------------------------------------------------- auth */

	private static function request_token() {
		if (!empty($_SERVER['HTTP_X_WPMCP_TOKEN'])) {
			return trim($_SERVER['HTTP_X_WPMCP_TOKEN']);
		}
		$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
		if (stripos($auth, 'Bearer wpmcp_') === 0) {
			return trim(substr($auth, 7));
		}
		return null;
	}

	public static function auth($user_id) {
		if ($user_id) return $user_id;
		$token = self::request_token();
		if (!$token || strpos($token, 'wpmcp_') !== 0) return $user_id;

		$records = get_option(self::OPT_TOKENS, []);
		if (!is_array($records)) return $user_id;

		foreach ($records as $i => $rec) {
			if (empty($rec['hash']) || empty($rec['user'])) continue;
			if (!empty($rec['expires']) && time() > (int) $rec['expires']) continue;
			if (password_verify($token, $rec['hash'])) {
				if (empty($rec['last_used']) || time() - (int) $rec['last_used'] > 60) {
					$records[$i]['last_used'] = time();
					update_option(self::OPT_TOKENS, $records, false);
				}
				self::$via_token = true;
				return (int) $rec['user'];
			}
		}
		return $user_id;
	}

	public static function can() {
		return current_user_can('manage_options');
	}

	/* --------------------------------------------------------------- routes */

	public static function routes() {
		$route = function ($path, $methods, $cb) {
			register_rest_route(self::NS, $path, [
				'methods'             => $methods,
				'callback'            => [__CLASS__, $cb],
				'permission_callback' => [__CLASS__, 'can'],
			]);
		};
		$route('/info',       'GET',  'ep_info');
		$route('/disconnect', 'POST', 'ep_disconnect');
		$route('/fs/list',    'GET',  'ep_fs_list');
		$route('/fs/read',    'GET',  'ep_fs_read');
		$route('/fs/write',   'POST', 'ep_fs_write');
		$route('/fs/delete',  'POST', 'ep_fs_delete');
		$route('/fs/restore', 'POST', 'ep_fs_restore');
		$route('/install',    'POST', 'ep_install');
		$route('/theme',      'POST', 'ep_theme');
		$route('/fs/upload',  'POST', 'ep_fs_upload');
		$route('/fs/versions','GET',  'ep_fs_versions');
		$route('/log',        'GET',  'ep_log');

		$ops = function ($path, $methods, $cb) {
			register_rest_route(self::NS, $path, ['methods' => $methods, 'callback' => ['WPMCP_Ops', $cb], 'permission_callback' => [__CLASS__, 'can']]);
		};
		$ops('/updates',        'GET',  'ep_updates');
		$ops('/upgrade',        'POST', 'ep_upgrade');
		$ops('/upgrade-db',     'POST', 'ep_upgrade_db');
		$ops('/rollback',       'POST', 'ep_rollback');
		$ops('/backups',        'GET',  'ep_backups');
		$ops('/backups/db',     'POST', 'ep_backup_db');
		$ops('/backups/folder', 'POST', 'ep_backup_folder');
		$ops('/backups/read',   'GET',  'ep_backup_read');
		$ops('/backups/delete', 'POST', 'ep_backup_delete');
		$ops('/cache/purge',    'POST', 'ep_cache_purge');
	}

	/* ------------------------------------------------------------ fs helpers */

	private static function base_dir() {
		$full = defined('WPMCP_ALLOW_FULL') && WPMCP_ALLOW_FULL;
		return wp_normalize_path($full ? untrailingslashit(ABSPATH) : WP_CONTENT_DIR);
	}

	/** Resolve a relative path safely inside the allowed base. */
	private static function resolve($rel) {
		$rel = trim(wp_normalize_path(trim((string) $rel)), '/');
		if (strpos($rel, "\0") !== false || array_intersect(['.', '..'], explode('/', $rel))) {
			return new WP_Error('wpmcp_path', 'Path traversal is not allowed.', ['status' => 403]);
		}
		return $rel === '' ? self::base_dir() : self::base_dir() . '/' . $rel;
	}

	private static function err($code, $msg, $status = 400) {
		return new WP_Error($code, $msg, ['status' => $status]);
	}

	/* ------------------------------------------------------------- endpoints */

	public static function ep_info() {
		$theme = wp_get_theme();
		$user  = wp_get_current_user();
		return [
			'connected'    => true,
			'plugin'       => 'wp-mcp-connector ' . self::VERSION,
			'site_name'    => get_bloginfo('name'),
			'site_url'     => home_url(),
			'wp_version'   => get_bloginfo('version'),
			'php_version'  => PHP_VERSION,
			'active_theme' => ['name' => $theme->get('Name'), 'stylesheet' => $theme->get_stylesheet()],
			'multisite'    => is_multisite(),
			'fs_scope'     => (defined('WPMCP_ALLOW_FULL') && WPMCP_ALLOW_FULL) ? 'wordpress-root' : 'wp-content',
			'fs_base'      => self::base_dir(),
			'rescue_ready' => is_file(__DIR__ . '/rescue-config.php'),
			'token_expires' => self::expiry(),
			'file_changes_allowed' => current_user_can('update_plugins'),
			'user'         => $user ? $user->user_login : null,
		];
	}

	private static function expiry() {
		$rec = get_option(self::OPT_TOKENS, []);
		$rec = is_array($rec) ? reset($rec) : null;
		return $rec ? gmdate('Y-m-d H:i:s', (int) $rec['expires']) . ' UTC' : null;
	}

	public static function ep_disconnect() {
		self::revoke_all();
		return ['disconnected' => true, 'backups_left_on_site' => count(WPMCP_Store::backups()), 'note' => 'All connection tokens revoked. Generate a new one in Settings → WP MCP to reconnect.'];
	}

	public static function ep_fs_list($req) {
		$dir = self::resolve($req['path'] ?? '');
		if (is_wp_error($dir)) return $dir;
		if (!is_dir($dir)) return self::err('wpmcp_not_dir', 'Not a directory: ' . ($req['path'] ?? '/'), 404);

		$entries = [];
		foreach (scandir($dir) as $name) {
			if ($name === '.' || $name === '..') continue;
			$p = $dir . '/' . $name;
			$entries[] = [
				'name'     => $name,
				'type'     => is_dir($p) ? 'dir' : 'file',
				'size'     => is_file($p) ? filesize($p) : null,
				'modified' => gmdate('Y-m-d H:i:s', filemtime($p)),
				'writable' => is_writable($p),
			];
		}
		usort($entries, fn($a, $b) => [$a['type'] !== 'dir', $a['name']] <=> [$b['type'] !== 'dir', $b['name']]);
		return ['base' => self::base_dir(), 'path' => $req['path'] ?? '', 'entries' => $entries];
	}

	public static function ep_fs_read($req) {
		$file = self::resolve($req['path'] ?? '');
		if (is_wp_error($file)) return $file;
		if (!is_file($file)) return self::err('wpmcp_not_file', 'Not a file: ' . ($req['path'] ?? ''), 404);
		$size = filesize($file);
		$ranged = isset($req['offset']);
		if (!$ranged && $size > self::MAX_READ) return self::err('wpmcp_too_big', "File is {$size} bytes; limit is " . self::MAX_READ . '. Read it in parts with offset.', 413);
		$raw = $ranged ? (string) file_get_contents($file, false, null, max(0, (int) $req['offset']), 2097152) : file_get_contents($file);
		return [
			'path'        => $req['path'],
			'size'        => $size,
			'modified'    => gmdate('Y-m-d H:i:s', filemtime($file)),
			'md5'         => md5($raw),
			'content_b64' => base64_encode($raw),
			'versions'    => count(WPMCP_Store::versions($file)),
			'has_backup'  => (bool) WPMCP_Store::versions($file),
		];
	}

	public static function ep_fs_write($req) {
		$file = self::resolve($req['path'] ?? '');
		if (is_wp_error($file)) return $file;
		if (is_dir($file)) return self::err('wpmcp_is_dir', 'Target is a directory.', 400);

		if (isset($req['content_b64'])) {
			$content = base64_decode($req['content_b64'], true);
			if ($content === false) return self::err('wpmcp_b64', 'content_b64 is not valid base64.');
		} elseif (isset($req['content'])) {
			$content = (string) $req['content'];
		} else {
			return self::err('wpmcp_no_content', 'Provide content or content_b64.');
		}

		return self::put($file, $content, $req);
	}

	/** The one way a file gets written: syntax check, save the old version, write, refresh PHP's code cache. */
	private static function put($file, $content, $req) {
		$self = wp_normalize_path(__DIR__) . '/';
		if (preg_match('/\.php$/i', $file) && empty($req['force']) && strpos($file, $self) !== 0) {
			try {
				token_get_all($content, TOKEN_PARSE);
			} catch (ParseError $e) {
				return self::err('wpmcp_php_syntax', 'Not written: PHP syntax error on line ' . $e->getLine() . ': ' . $e->getMessage(), 422);
			}
		}
		$existed = is_file($file);
		$version = null;
		if (empty($req['no_backup'])) {
			$version = WPMCP_Store::snapshot($file);
			if (is_wp_error($version)) return $version;
		}
		if (!wp_mkdir_p(dirname($file))) return self::err('wpmcp_mkdir', 'Could not create parent directory.', 500);
		$bytes = file_put_contents($file, $content);
		if ($bytes === false || $bytes !== strlen($content)) return self::err('wpmcp_write', 'Write failed: check permissions and disk space.', 500);
		WPMCP_Store::fresh($file);
		return ['path' => $req['path'], 'bytes' => $bytes, 'created' => !$existed, 'saved_version' => $version];
	}

	/** Large files in parts: same upload_id each time, done=true on the last part with the md5 of the whole. */
	public static function ep_fs_upload($req) {
		$file = self::resolve($req['path'] ?? '');
		if (is_wp_error($file)) return $file;
		if (is_dir($file)) return self::err('wpmcp_is_dir', 'Target is a directory.');
		$id = (string) $req['upload_id'];
		if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) return self::err('wpmcp_upload', 'Bad upload_id.');
		$store = WPMCP_Store::dir();
		if (is_wp_error($store)) return $store;
		$tmp  = "$store/tmp/up-$id";
		$off  = (int) $req['offset'];
		$part = base64_decode((string) $req['content_b64'], true);
		if ($part === false) return self::err('wpmcp_b64', 'content_b64 is not valid base64.');
		clearstatcache(true, $tmp);
		$have = is_file($tmp) ? filesize($tmp) : 0;
		if ($off === 0) { @unlink($tmp); $have = 0; }
		if ($off !== $have) return self::err('wpmcp_upload', "Expected offset $have.", 409);
		if (file_put_contents($tmp, $part, FILE_APPEND) !== strlen($part)) return self::err('wpmcp_upload', 'Write failed: the disk may be full.', 500);
		if (empty($req['done'])) return ['received' => $have + strlen($part)];

		if (md5_file($tmp) !== $req['md5']) { @unlink($tmp); return self::err('wpmcp_upload', 'The file did not arrive intact. Nothing was changed.', 422); }
		$is_php = preg_match('/\.php$/i', $file);
		if ($is_php) { $r = self::put($file, file_get_contents($tmp), $req); @unlink($tmp); return $r; }
		$existed = is_file($file);
		$version = null;
		if (empty($req['no_backup'])) {
			$version = WPMCP_Store::snapshot($file);
			if (is_wp_error($version)) { @unlink($tmp); return $version; }
		}
		if (!wp_mkdir_p(dirname($file)) || !@copy($tmp, $file)) { @unlink($tmp); return self::err('wpmcp_write', 'Write failed: check permissions and disk space.', 500); }
		@unlink($tmp);
		@chmod($file, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
		return ['path' => $req['path'], 'bytes' => filesize($file), 'created' => !$existed, 'saved_version' => $version];
	}

	public static function ep_fs_versions($req) {
		$file = self::resolve($req['path'] ?? '');
		return is_wp_error($file) ? $file : ['path' => $req['path'], 'versions' => WPMCP_Store::versions($file)];
	}

	public static function ep_log($req) {
		return ['entries' => WPMCP_Store::read_log(min(500, max(1, (int) ($req['limit'] ?: 50))))];
	}

	public static function ep_fs_delete($req) {
		$target = self::resolve($req['path'] ?? '');
		if (is_wp_error($target)) return $target;
		if ($target === self::base_dir()) return self::err('wpmcp_base', 'Refusing to delete the base directory.', 403);
		$store = WPMCP_Store::dir();
		if (is_wp_error($store)) return $store;
		foreach ([__DIR__, $store, WP_CONTENT_DIR, WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root(), wp_upload_dir(null, false)['basedir'], ABSPATH . 'wp-admin', ABSPATH . 'wp-includes'] as $keep) {
			$keep = untrailingslashit(wp_normalize_path($keep));
			if ($target === $keep || strpos($keep . '/', $target . '/') === 0) return self::err('wpmcp_keep', 'Refusing to delete a folder the site or this plugin needs.', 403);
		}

		if (is_link($target)) return self::err('wpmcp_link', 'That is a symbolic link; it is left alone.', 403);
		if (is_file($target)) {
			$version = null;
			if (empty($req['no_backup'])) {
				$version = WPMCP_Store::snapshot($target);
				if (is_wp_error($version)) return $version;
			}
			if (!@unlink($target)) return self::err('wpmcp_delete', 'Delete failed.', 500);
			WPMCP_Store::fresh($target);
			return ['deleted' => $req['path'], 'type' => 'file', 'saved_version' => $version];
		}
		if (is_dir($target)) {
			if (empty($req['recursive'])) return self::err('wpmcp_dir', 'Target is a directory; pass recursive=true to delete it.', 400);
			$backup = null;
			if (empty($req['no_backup'])) {
				$backup = WPMCP_Store::zip($target, 'folder', basename($target));
				if (is_wp_error($backup)) return $backup;
			}
			if (!WPMCP_Store::rrmdir($target)) return self::err('wpmcp_delete', 'Some files could not be deleted.', 500);
			return ['deleted' => $req['path'], 'type' => 'dir', 'backup' => $backup ? $backup['id'] : null];
		}
		return self::err('wpmcp_not_found', 'Not found: ' . ($req['path'] ?? ''), 404);
	}

	public static function ep_fs_restore($req) {
		$file = self::resolve($req['path'] ?? '');
		if (is_wp_error($file)) return $file;
		$r = WPMCP_Store::restore($file, $req['version'] ?? null);
		return is_wp_error($r) ? $r : ['restored' => $req['path']] + $r;
	}

	public static function ep_install($req) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$type = ($req['type'] ?? 'plugin') === 'theme' ? 'theme' : 'plugin';
		if (!current_user_can($type === 'theme' ? 'install_themes' : 'install_plugins')) return self::err('wpmcp_install', 'Installing is switched off on this site.', 403);
		@set_time_limit(300);
		$url  = $req['zip_url'] ?? null;
		$slug = $req['slug'] ?? null;

		if (!$url) {
			if (!$slug) return self::err('wpmcp_install', 'Provide slug (wp.org) or zip_url.');
			if ($type === 'plugin') {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
				$api = plugins_api('plugin_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
			} else {
				require_once ABSPATH . 'wp-admin/includes/theme-install.php';
				$api = themes_api('theme_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
			}
			if (is_wp_error($api)) return $api;
			$url = is_object($api) ? $api->download_link : $api['download_link'];
		}

		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = $type === 'plugin' ? new Plugin_Upgrader($skin) : new Theme_Upgrader($skin);
		$result   = $upgrader->install($url, ['overwrite_package' => true]);
		if (is_wp_error($result)) return $result;
		if (is_wp_error($skin->result)) return $skin->result;
		if (!$result) return self::err('wpmcp_install', 'Install failed: ' . implode(' | ', $skin->get_upgrade_messages()), 500);

		$out = ['installed' => true, 'type' => $type, 'messages' => $skin->get_upgrade_messages()];

		if ($type === 'plugin') {
			$file = $upgrader->plugin_info();
			$out['plugin'] = $file;
			if (!empty($req['activate']) && $file) {
				$act = activate_plugin($file);
				if (is_wp_error($act)) return $act;
				$out['activated'] = true;
			}
		} else {
			$info = $upgrader->theme_info();
			$stylesheet = $info ? $info->get_stylesheet() : null;
			$out['theme'] = $stylesheet;
			if (!empty($req['activate']) && $stylesheet) {
				switch_theme($stylesheet);
				$out['activated'] = true;
			}
		}
		return $out;
	}

	public static function ep_theme($req) {
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		$action     = $req['action'] ?? '';
		$stylesheet = $req['stylesheet'] ?? '';
		if (!$stylesheet) return self::err('wpmcp_theme', 'Provide stylesheet.');

		if ($action === 'activate') {
			if (!wp_get_theme($stylesheet)->exists()) return self::err('wpmcp_theme', 'Theme not found: ' . $stylesheet, 404);
			switch_theme($stylesheet);
			return ['activated' => $stylesheet];
		}
		if ($action === 'delete') {
			if (get_stylesheet() === $stylesheet) return self::err('wpmcp_theme', 'Refusing to delete the active theme.', 403);
			$res = delete_theme($stylesheet);
			if (is_wp_error($res)) return $res;
			return ['deleted' => $stylesheet];
		}
		return self::err('wpmcp_theme', 'Unknown action: ' . $action);
	}

	/* ------------------------------------------------------------- admin UI */

	public static function menu() {
		add_options_page('WP MCP', 'WP MCP', 'manage_options', 'wpmcp', [__CLASS__, 'page']);
	}

	public static function handle_generate() {
		if (!current_user_can('manage_options')) wp_die('Forbidden');
		check_admin_referer('wpmcp_generate');

		$hours  = (float) ($_POST['expiry'] ?? 24);
		$hours  = in_array($hours, [1.0, 8.0, 24.0, 168.0], true) ? $hours : 24.0;
		$token  = 'wpmcp_' . wp_generate_password(40, false, false);

		// One active connection at a time: a new token replaces all previous ones.
		update_option(self::OPT_TOKENS, [[
			'hash'    => password_hash($token, PASSWORD_DEFAULT),
			'user'    => get_current_user_id(),
			'created' => time(),
			'expires' => time() + (int) ($hours * 3600),
		]], false);

		self::write_rescue_config();

		set_transient('wpmcp_show_token_' . get_current_user_id(), $token, 300);
		wp_safe_redirect(admin_url('options-general.php?page=wpmcp'));
		exit;
	}

	public static function handle_disconnect() {
		if (!current_user_can('manage_options')) wp_die('Forbidden');
		check_admin_referer('wpmcp_disconnect');
		self::revoke_all();
		wp_safe_redirect(admin_url('options-general.php?page=wpmcp&disconnected=1'));
		exit;
	}

	public static function handle_clear() {
		if (!current_user_can('manage_options')) wp_die('Forbidden');
		check_admin_referer('wpmcp_clear');
		foreach (array_column(WPMCP_Store::backups(), 'id') as $id) @unlink(WPMCP_Store::backup_path($id));
		wp_safe_redirect(admin_url('options-general.php?page=wpmcp'));
		exit;
	}

	public static function page() {
		$records   = get_option(self::OPT_TOKENS, []);
		$active    = [];
		foreach ((array) $records as $rec) {
			if (!empty($rec['expires']) && time() > (int) $rec['expires']) continue;
			$active[] = $rec;
		}
		$new_token = get_transient('wpmcp_show_token_' . get_current_user_id());
		if ($new_token) delete_transient('wpmcp_show_token_' . get_current_user_id());
		?>
		<div class="wrap">
			<h1>WP MCP Connector</h1>
			<?php if (!empty($_GET['disconnected'])) : ?>
				<div class="notice notice-success"><p>Disconnected. All tokens revoked.</p></div>
			<?php endif; ?>

			<?php if ($new_token) : ?>
				<div class="notice notice-warning">
					<p><strong>Connection token — copy it now, it is shown only once:</strong></p>
					<p><input type="text" readonly value="<?php echo esc_attr($new_token); ?>" style="width:100%;max-width:640px;font-family:monospace" onclick="this.select()"></p>
					<p>Then tell your assistant: <code>connect to <?php echo esc_html(home_url()); ?> with this token</code></p>
				</div>
			<?php endif; ?>

			<h2>Status</h2>
			<?php if ($active) : $rec = $active[0]; ?>
				<table class="widefat" style="max-width:640px">
					<tr><td>Connection</td><td><strong style="color:green">Token active</strong></td></tr>
					<tr><td>Created</td><td><?php echo esc_html(gmdate('Y-m-d H:i', $rec['created'])); ?> UTC by <?php echo esc_html(get_userdata($rec['user'])->user_login ?? '?'); ?></td></tr>
					<tr><td>Expires</td><td><?php echo esc_html(gmdate('Y-m-d H:i', $rec['expires'])); ?> UTC</td></tr>
					<tr><td>Last used</td><td><?php echo !empty($rec['last_used']) ? esc_html(gmdate('Y-m-d H:i', $rec['last_used'])) . ' UTC' : 'never'; ?></td></tr>
				</table>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px">
					<?php wp_nonce_field('wpmcp_disconnect'); ?>
					<input type="hidden" name="action" value="wpmcp_disconnect">
					<?php submit_button('Disconnect (revoke token)', 'delete', 'submit', false); ?>
				</form>
			<?php else : ?>
				<p>No active connection. Generate a token to connect.</p>
			<?php endif; ?>

			<h2 style="margin-top:24px">Generate connection token</h2>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<?php wp_nonce_field('wpmcp_generate'); ?>
				<input type="hidden" name="action" value="wpmcp_generate">
				<label>Valid for:
					<select name="expiry">
						<option value="1">1 hour</option>
						<option value="8">8 hours</option>
						<option value="24" selected>24 hours</option>
						<option value="168">7 days</option>
					</select>
				</label>
				<?php submit_button('Generate token', 'primary', 'submit', false); ?>
			</form>
			<p class="description" style="margin-top:8px">A new token replaces any previous one — one connection at a time. Generating and disconnecting are the whole lifecycle.</p>

			<?php $backups = WPMCP_Store::backups(); $store = WPMCP_Store::dir(); ?>
			<h2 style="margin-top:24px">Backups on this site</h2>
			<?php if ($backups) : ?>
				<table class="widefat striped" style="max-width:900px"><tbody>
				<?php foreach ($backups as $b) : ?>
					<tr><td><code><?php echo esc_html($b['id']); ?></code></td><td><?php echo esc_html(size_format($b['bytes'], 1)); ?></td><td><?php echo esc_html($b['created']); ?> UTC</td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p class="description">Database backups contain customer data. Delete them once the site has run well for a while.</p>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Delete every backup listed here?');">
					<?php wp_nonce_field('wpmcp_clear'); ?>
					<input type="hidden" name="action" value="wpmcp_clear">
					<?php submit_button('Delete all backups', 'delete', 'submit', false); ?>
				</form>
			<?php else : ?>
				<p>None.</p>
			<?php endif; ?>
			<p class="description">Stored in <code><?php echo esc_html(is_wp_error($store) ? $store->get_error_message() : $store); ?></code></p>

			<h2 style="margin-top:24px">Activity</h2>
			<?php $log = WPMCP_Store::read_log(30); if ($log) : ?>
				<table class="widefat striped" style="max-width:900px"><tbody>
				<?php foreach ($log as $l) : ?>
					<tr><td><?php echo esc_html($l['time'] ?? ''); ?></td><td><code><?php echo esc_html($l['action'] ?? ''); ?></code></td><td><?php echo esc_html($l['path'] ?? $l['item'] ?? $l['slug'] ?? $l['plugin'] ?? $l['id'] ?? ''); ?></td><td><?php echo esc_html($l['status'] ?? ''); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php else : ?>
				<p>Nothing yet. Every change made through a token is listed here.</p>
			<?php endif; ?>

			<h2 style="margin-top:24px">Scope</h2>
			<p class="description">
				File access is limited to <code>wp-content</code>. To allow the whole WordPress root
				(e.g. to edit <code>wp-config.php</code>), add <code>define('WPMCP_ALLOW_FULL', true);</code> to wp-config.php.
			</p>
		</div>
		<?php
	}
}

WPMCP_Connector::boot();

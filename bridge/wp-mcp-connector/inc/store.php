<?php
/**
 * Private storage: file versions, plugin/theme copies, database dumps, activity log.
 *
 * Lives beside the WordPress folder when that place is writable and not served
 * by the web server, otherwise in wp-content. Either way the folder name is
 * random and carries deny rules, so nothing in it can be fetched by URL guess.
 */

if (!defined('ABSPATH')) exit;

final class WPMCP_Store {

	const OPT  = 'wpmcp_store';
	const KEEP = 10; // versions per file: the oldest (the original) plus the latest nine

	public static function dir() {
		static $dir = null;
		if ($dir !== null && is_dir($dir)) return $dir;

		$saved = get_option(self::OPT);
		if ($saved && @is_dir($saved) && @is_writable($saved)) return $dir = $saved;

		$name = 'wpmcp-' . strtolower(wp_generate_password(24, false, false));
		foreach (self::parents() as $parent) {
			$try = wp_normalize_path($parent . '/' . $name);
			if (!@mkdir($try, 0700)) continue;
			@mkdir($try . '/files', 0700);
			@mkdir($try . '/backups', 0700);
			@mkdir($try . '/tmp', 0700);
			@file_put_contents($try . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
			@file_put_contents($try . '/web.config', '<?xml version="1.0"?><configuration><system.webServer><authorization><remove users="*" roles="" verbs=""/><add accessType="Deny" users="*"/></authorization></system.webServer></configuration>');
			@file_put_contents($try . '/index.php', "<?php // Nothing here.\n");
			update_option(self::OPT, $try, false);
			WPMCP_Connector::write_rescue_config();
			return $dir = $try;
		}
		return new WP_Error('wpmcp_store', 'No writable place for private backups.', ['status' => 500]);
	}

	private static function parents() {
		$out    = [];
		$above  = dirname(untrailingslashit(ABSPATH));
		$root   = !empty($_SERVER['DOCUMENT_ROOT']) ? @realpath($_SERVER['DOCUMENT_ROOT']) : false;
		$real   = @realpath($above);
		$served = !$root || !$real || strpos(trailingslashit($real), trailingslashit($root)) === 0;
		if (!$served && @is_writable($above)) $out[] = $above;
		$out[] = WP_CONTENT_DIR;
		return $out;
	}

	public static function outside_web() {
		$d = self::dir();
		return !is_wp_error($d) && strpos($d, wp_normalize_path(untrailingslashit(ABSPATH)) . '/') !== 0 && strpos($d, wp_normalize_path(WP_CONTENT_DIR) . '/') !== 0;
	}

	private static function stamp() {
		$t = microtime(true);
		return gmdate('Ymd-His', (int) $t) . '-' . sprintf('%06d', ($t - floor($t)) * 1000000);
	}

	/* ------------------------------------------------------- file versions */

	public static function file_dir($abs) {
		$d = self::dir();
		return is_wp_error($d) ? $d : $d . '/files/' . md5(wp_normalize_path($abs));
	}

	/** Save the current state of a file. A file that does not exist yet is saved as "absent". */
	public static function snapshot($abs, $source = null) {
		$dir = self::file_dir($abs);
		if (is_wp_error($dir)) return $dir;
		if (!is_dir($dir)) {
			if (!@mkdir($dir, 0700, true)) return new WP_Error('wpmcp_store', 'Could not create the version folder.', ['status' => 500]);
			file_put_contents($dir . '/path.txt', wp_normalize_path($abs));
		}
		$from = $source ?: $abs;
		$id   = self::stamp() . (is_file($from) ? '.bak' : '.absent');
		$ok   = is_file($from) ? @copy($from, "$dir/$id") : @touch("$dir/$id");
		if (!$ok) return new WP_Error('wpmcp_store', 'Could not save the previous version, so nothing was changed.', ['status' => 500]);
		@chmod("$dir/$id", 0600);

		$all = self::versions($abs);
		while (count($all) > self::KEEP) { // drop the second oldest; the original stays
			$drop = array_splice($all, count($all) - 2, 1);
			@unlink("$dir/{$drop[0]['version']}");
		}
		return $id;
	}

	/** Newest first. */
	public static function versions($abs) {
		$dir = self::file_dir($abs);
		if (is_wp_error($dir) || !is_dir($dir)) return [];
		$out = [];
		foreach (scandir($dir, SCANDIR_SORT_DESCENDING) as $n) {
			if (!preg_match('/^\d{8}-\d{6}-\d{6}\.(bak|absent)$/', $n)) continue;
			$out[] = ['version' => $n, 'size' => filesize("$dir/$n"), 'state' => substr($n, -4) === '.bak' ? 'content' : 'file did not exist'];
		}
		return $out;
	}

	public static function restore($abs, $version = null) {
		$all = self::versions($abs);
		if (!$all) return new WP_Error('wpmcp_no_backup', 'No saved version exists for this file.', ['status' => 404]);
		$id = $version ?: $all[0]['version'];
		if (!in_array($id, array_column($all, 'version'), true)) return new WP_Error('wpmcp_no_backup', 'No such version.', ['status' => 404]);
		$src = self::file_dir($abs) . '/' . $id;

		// Read first: saving the current state may rotate versions.
		$absent = substr($id, -7) === '.absent';
		$data   = $absent ? null : file_get_contents($src);
		$saved  = self::snapshot($abs);
		if (is_wp_error($saved)) return $saved;
		if ($absent) {
			if (is_file($abs) && !@unlink($abs)) return new WP_Error('wpmcp_restore', 'Restore failed.', ['status' => 500]);
		} elseif ($data === false || (!is_dir(dirname($abs)) && !wp_mkdir_p(dirname($abs))) || file_put_contents($abs, $data) === false) {
			return new WP_Error('wpmcp_restore', 'Restore failed.', ['status' => 500]);
		}
		self::fresh($abs);
		return ['version' => $id, 'result' => $absent ? 'file removed (it did not exist at that point)' : 'content restored', 'replaced_state_saved_as' => $saved];
	}

	/** Make PHP run the new code now, not when the opcode cache next looks. */
	public static function fresh($abs) {
		clearstatcache(true, $abs);
		if (substr($abs, -4) === '.php' && function_exists('opcache_invalidate')) @opcache_invalidate($abs, true);
	}

	/* -------------------------------------------------------- big backups */

	public static function backup_name($kind, $label, $ext) {
		$label = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $label), '-.');
		return $kind . '-' . $label . '-' . gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(6, false, false)) . $ext;
	}

	public static function backup_path($id) {
		if (!is_string($id) || !preg_match('/^(db|plugin|theme|folder)-[A-Za-z0-9._-]+\.(sql\.gz|zip)$/', $id) || strpos($id, '..') !== false) {
			return new WP_Error('wpmcp_backup', 'Not a backup id.', ['status' => 400]);
		}
		$d = self::dir();
		return is_wp_error($d) ? $d : $d . '/backups/' . $id;
	}

	public static function backups() {
		$d = self::dir();
		if (is_wp_error($d)) return [];
		$out = [];
		foreach (glob($d . '/backups/*') ?: [] as $f) {
			$id    = basename($f);
			$out[] = ['id' => $id, 'kind' => strtok($id, '-'), 'bytes' => filesize($f), 'created' => gmdate('Y-m-d H:i:s', filemtime($f))];
		}
		usort($out, function ($a, $b) { return strcmp($b['created'], $a['created']); });
		return $out;
	}

	/** Zip a folder. The archive holds one top-level folder with the same name. */
	public static function zip($src, $kind, $label) {
		if (!class_exists('ZipArchive')) return new WP_Error('wpmcp_zip', 'This server has no PHP zip support.', ['status' => 501]);
		if (!is_dir($src)) return new WP_Error('wpmcp_zip', 'Folder not found.', ['status' => 404]);
		@set_time_limit(300);
		$id   = self::backup_name($kind, $label, '.zip');
		$file = self::backup_path($id);
		if (is_wp_error($file)) return $file;
		$zip = new ZipArchive();
		if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return new WP_Error('wpmcp_zip', 'Could not create the archive.', ['status' => 500]);
		$top = basename($src);
		$zip->addEmptyDir($top);
		$n  = 1;
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $p) {
			if ($p->isLink()) continue;
			$rel = $top . '/' . str_replace('\\', '/', substr($p->getPathname(), strlen($src) + 1));
			$ok  = $p->isDir() ? $zip->addEmptyDir($rel) : $zip->addFile($p->getPathname(), $rel);
			if (!$ok) { $zip->close(); @unlink($file); return new WP_Error('wpmcp_zip', 'Could not add ' . $rel, ['status' => 500]); }
			$n++;
		}
		$closed = $zip->close();
		$check  = new ZipArchive();
		if (!$closed || $check->open($file) !== true || $check->numFiles !== $n) { @unlink($file); return new WP_Error('wpmcp_zip', 'The archive did not verify.', ['status' => 500]); }
		$check->close();
		@chmod($file, 0600);
		return ['id' => $id, 'entries' => $n, 'bytes' => filesize($file)];
	}

	/* --------------------------------------------------------------- log */

	public static function log($row) {
		$d = self::dir();
		if (is_wp_error($d)) return;
		$f = $d . '/activity.log';
		if (@filesize($f) > 1048576) @rename($f, $d . '/activity.1.log');
		@file_put_contents($f, wp_json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
		@chmod($f, 0600);
	}

	/** Newest first. */
	public static function read_log($limit) {
		$d = self::dir();
		if (is_wp_error($d)) return [];
		$lines = [];
		foreach (['/activity.1.log', '/activity.log'] as $f) {
			if (is_file($d . $f)) $lines = array_merge($lines, file($d . $f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
		}
		return array_values(array_filter(array_map(function ($l) { return json_decode($l, true); }, array_reverse(array_slice($lines, -$limit)))));
	}

	/* --------------------------------------------------------- housekeeping */

	/** Deletes a tree without following symlinks. */
	public static function rrmdir($dir) {
		foreach (scandir($dir) ?: [] as $name) {
			if ($name === '.' || $name === '..') continue;
			$p = $dir . '/' . $name;
			(is_dir($p) && !is_link($p)) ? self::rrmdir($p) : @unlink($p);
		}
		return @rmdir($dir);
	}

	/**
	 * 1.0 kept backups as <file>.wpmcp-bak next to the original, which a browser
	 * could open as plain text. Move every one of them into private storage.
	 */
	public static function sweep_legacy() {
		$d = self::dir();
		if (is_wp_error($d)) return $d;
		@set_time_limit(300);
		$moved = 0; $left = [];
		$roots = [untrailingslashit(ABSPATH)];
		if (strpos(wp_normalize_path(WP_CONTENT_DIR) . '/', wp_normalize_path(ABSPATH)) !== 0) $roots[] = WP_CONTENT_DIR;
		foreach ($roots as $root) {
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
			foreach ($it as $p) {
				$f = wp_normalize_path($p->getPathname());
				if (substr($f, -10) !== '.wpmcp-bak' || strpos($f, $d . '/') === 0) continue;
				$r = self::snapshot(substr($f, 0, -10), $f);
				if (!is_wp_error($r) && @unlink($f)) $moved++; else $left[] = $f;
			}
		}
		return ['moved' => $moved, 'left' => $left];
	}
}

<?php
/**
 * WP MCP Connector: standalone rescue endpoint.
 *
 * Does NOT load WordPress, so it keeps working when a broken theme or plugin
 * file has crashed the site. It does two things: put a file back to a saved
 * version, or put a plugin/theme folder back from its saved copy. It accepts
 * the current connection token only, and stops working the moment that token
 * is revoked or expires.
 *
 * POST: token=<connection token>&path=<relative path>[&version=<id>]
 *   or: token=<connection token>&backup=<plugin or theme backup id>
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

function wpmcp_out($code, $data) {
	http_response_code($code);
	echo json_encode($data);
	exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wpmcp_out(405, ['error' => 'POST only']);

$file = __DIR__ . '/rescue-config.php';
$cfg  = is_file($file) ? include $file : null;
$tok  = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
$path = isset($_POST['path']) && is_string($_POST['path']) ? $_POST['path'] : '';
$ver  = isset($_POST['version']) && is_string($_POST['version']) ? $_POST['version'] : '';

if (!is_array($cfg) || $tok === '' || time() > (int) $cfg['expires'] || !password_verify($tok, $cfg['hash'])) {
	wpmcp_out(403, ['error' => 'Invalid or expired token']);
}

function wpmcp_rrmdir($dir) {
	foreach (scandir($dir) ?: [] as $n) {
		if ($n === '.' || $n === '..') continue;
		$p = "$dir/$n";
		(is_dir($p) && !is_link($p)) ? wpmcp_rrmdir($p) : @unlink($p);
	}
	@rmdir($dir);
}

$backup = isset($_POST['backup']) && is_string($_POST['backup']) ? $_POST['backup'] : '';
if ($backup !== '') {
	if (!preg_match('/^(plugin|theme)-[A-Za-z0-9._-]+\.zip$/', $backup, $m) || strpos($backup, '..') !== false) wpmcp_out(400, ['error' => 'Not a plugin or theme backup id']);
	@set_time_limit(300);
	$zip = class_exists('ZipArchive') ? new ZipArchive() : null;
	if (!$zip || $zip->open($cfg['store'] . '/backups/' . $backup) !== true || !$zip->numFiles) wpmcp_out(404, ['error' => 'Backup not found or unreadable']);
	$slug = strtok($zip->getNameIndex(0), '/');
	$root = $m[1] === 'plugin' ? $cfg['plugins'] : $cfg['themes'];
	$rand = bin2hex(random_bytes(4));
	$new  = "$root/.wpmcp-new-$rand";
	$old  = "$root/.wpmcp-old-$rand";
	if (!$zip->extractTo($new) || !is_dir("$new/$slug")) { if (is_dir($new)) wpmcp_rrmdir($new); wpmcp_out(500, ['error' => 'Could not unpack the backup']); }
	$zip->close();
	if (is_dir("$root/$slug") && !@rename("$root/$slug", $old)) { wpmcp_rrmdir($new); wpmcp_out(500, ['error' => 'Could not move the current folder aside']); }
	if (!@rename("$new/$slug", "$root/$slug")) { if (is_dir($old)) @rename($old, "$root/$slug"); wpmcp_rrmdir($new); wpmcp_out(500, ['error' => 'Could not put the backup in place']); }
	wpmcp_rrmdir($new);
	if (is_dir($old)) wpmcp_rrmdir($old);
	if (function_exists('opcache_reset')) @opcache_reset();
	wpmcp_out(200, ['rolled_back' => $slug, 'from_backup' => $backup]);
}

$path = preg_replace('#/+#', '/', ltrim(str_replace('\\', '/', trim($path)), '/'));
if ($path === '' || strpos($path, "\0") !== false || array_intersect(['.', '..'], explode('/', $path))) {
	wpmcp_out(400, ['error' => 'Invalid path']);
}

$target = $cfg['base'] . '/' . $path;
$dir    = $cfg['store'] . '/files/' . md5($target);
$all    = [];
foreach (is_dir($dir) ? scandir($dir, 1) : [] as $n) {
	if (preg_match('/^\d{8}-\d{6}-\d{6}\.(bak|absent)$/', $n)) $all[] = $n;
}
$pick = $ver !== '' ? $ver : ($all[0] ?? '');
if ($pick === '' || !in_array($pick, $all, true)) wpmcp_out(404, ['error' => 'No saved version found for that path']);

// Keep the broken file for inspection, outside the version list.
if (is_file($target)) @copy($target, $cfg['store'] . '/tmp/rescued-' . md5($target));

$absent = substr($pick, -7) === '.absent';
$ok     = $absent ? (!is_file($target) || @unlink($target)) : @copy("$dir/$pick", $target);
if (!$ok) wpmcp_out(500, ['error' => 'Restore failed, check file permissions']);
if (function_exists('opcache_invalidate')) @opcache_invalidate($target, true);

wpmcp_out(200, ['restored' => $path, 'version' => $pick, 'result' => $absent ? 'file removed (it did not exist before)' : 'content restored']);

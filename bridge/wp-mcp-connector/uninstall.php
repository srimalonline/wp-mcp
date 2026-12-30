<?php
/** Plugin deleted from wp-admin: remove its options and its private storage, backups included. */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

$wpmcp_store = get_option('wpmcp_store');
if ($wpmcp_store && preg_match('#/wpmcp-[a-z0-9]{24}$#', $wpmcp_store) && is_dir($wpmcp_store) && !is_link($wpmcp_store)) {
	require_once __DIR__ . '/inc/store.php';
	WPMCP_Store::rrmdir($wpmcp_store);
}
foreach (['wpmcp_tokens', 'wpmcp_store', 'wpmcp_version', 'wpmcp_rescue_token'] as $wpmcp_opt) delete_option($wpmcp_opt);

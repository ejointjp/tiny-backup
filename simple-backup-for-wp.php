<?php
/*
Plugin Name: Simple Backup for WP
Description: Create database and files backups with minimal setup.
Version: 0.1.0
Author: Takashi Fujisaki
Plugin URI: https://wordpress.org/plugins/simple-backup-for-wp/
Author URI: https://yuiami.jp
Text Domain: simple-backup-for-wp
Domain Path: /languages
Requires at least: 6.0.0
Requires PHP: 8.3
Tested up to: 6.8.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if (!defined('ABSPATH')) {
	exit;
}

// テキストドメイン読み込み
add_action('plugins_loaded', function () {
	load_plugin_textdomain(
		'simple-backup-for-wp',
		false,
		dirname(plugin_basename(__FILE__)) . '/languages'
	);
});

// クラスファイルを読み込み
require_once plugin_dir_path(__FILE__) . 'includes/class-utilities.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-progress-manager.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-database-backup.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-file-backup.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-admin-interface.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-ajax-handler.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-core.php';


// プラグイン初期化
SBWP_Core::init();

// 有効化フック（WPの定石としてメインファイルで登録）
register_activation_hook(__FILE__, ['SBWP_Core', 'on_activate']);
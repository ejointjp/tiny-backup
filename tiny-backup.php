<?php
/*
Plugin Name: Tiny Backup
Description: Create database and files backups with minimal setup.
Version: 0.1.0
Author: Takashi Fujisaki
Plugin URI: https://wordpress.org/plugins/tiny-backup/
Author URI: https://yuiami.jp
Text Domain: tiny-backup
Domain Path: /languages
Requires at least: 6.0.0
Requires PHP: 7.4
Tested up to: 6.8.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if (!defined('ABSPATH')) {
	exit;
}

// クラスファイルを読み込み
require_once plugin_dir_path(__FILE__) . 'includes/class-utilities.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-progress-manager.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-database-backup.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-file-backup.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-admin-interface.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-ajax-handler.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-core.php';


// プラグイン初期化
TNBU_Core::init();

// 有効化フック（WPの定石としてメインファイルで登録）
register_activation_hook(__FILE__, ['TNBU_Core', 'on_activate']);
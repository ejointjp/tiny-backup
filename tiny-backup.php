<?php
/*
Plugin Name: Tiny Backup
Description: Create database and files backups with minimal setup.
Version: 0.1.2
Author: Takashi Fujisaki 
Plugin URI: https://wordpress.org/plugins/tiny-backup/
Author URI: https://yuiami.jp
Text Domain: tiny-backup
Domain Path: /languages
Requires at least: 6.0
Requires PHP: 7.4
Tested up to: 6.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// クラスファイルを読み込み
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-utilities.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-progress-manager.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-database-backup.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-file-backup.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-admin-interface.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-ajax-handler.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-core.php';


// プラグイン初期化
TNBU_Core::init();

// 有効化フック（WPの定石としてメインファイルで登録）
register_activation_hook( __FILE__, array( 'TNBU_Core', 'on_activate' ) );

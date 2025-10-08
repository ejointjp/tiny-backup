<?php
/*
Plugin Name: Simple Backup for WP (DB Only - Minimal)
Description: シンプルなデータベースバックアップ（SQL）プラグイン。ファイル名テンプレート、圧縮形式、保存先を設定可能。
Version: 0.1.0
Author: Your Name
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
SBWP_Core::init();

// 有効化フック（WPの定石としてメインファイルで登録）
register_activation_hook(__FILE__, ['SBWP_Core', 'on_activate']);
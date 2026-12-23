<?php
/**
Plugin Name: Tiny Backup
Description: Create database and files backups with minimal setup.
Version: 1.5.2
Author: Takashi Fujisaki
Plugin URI: https://wordpress.org/plugins/tiny-backup/
Author URI: https://yuiami.jp
Text Domain: tiny-backup
Domain Path: /languages
Requires at least: 6.0
Requires PHP: 7.4
Tested up to: 7.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// クラスファイルを読み込み
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-utilities.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-storage.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-progress-manager.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-database-backup.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-file-backup.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-admin-interface.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-ajax-handler.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-core.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-cron.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-dropbox.php';


// WP-CLIコマンド（wp tiny-backup）
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-cli-command.php';
	WP_CLI::add_command( 'tiny-backup', 'TNBU_CLI_Command' );
}

// プラグイン初期化
TNBU_Core::init();
TNBU_Storage::init();
TNBU_Cron::init();
TNBU_Dropbox::init();

// カスタム cron スケジュール（monthly）を登録
// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- interval は TNBU_Cron::add_cron_schedules() で定数式（30 * DAY_IN_SECONDS）を使うためスニファが値を解決できない
add_filter( 'cron_schedules', array( 'TNBU_Cron', 'add_cron_schedules' ) );

// 有効化フック（WPの定石としてメインファイルで登録）
register_activation_hook( __FILE__, array( 'TNBU_Core', 'on_activate' ) );

// 無効化フック（cronスケジュール解除）
register_deactivation_hook( __FILE__, array( 'TNBU_Cron', 'unschedule_all' ) );

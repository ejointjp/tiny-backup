<?php
/**
 * Tiny Backup アンインストール処理
 *
 * プラグインがアンインストールされた時に実行されます。
 * 設定のみを削除し、バックアップファイルはユーザーの資産として保持します。
 *
 * @package Tiny_Backup
 */

// WordPressからの直接呼び出しでない場合は終了
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// 定数を利用するためクラスを読み込み
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-core.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-cron.php';

// cronスケジュールを解除
TNBU_Cron::unschedule_all();

// プラグインの設定を削除
delete_option( TNBU_Core::OPTION_KEY );

// 注: バックアップファイルは削除しません
// ユーザーが作成したバックアップは貴重なデータとして wp-content/tiny-backup に保持されます
// 必要に応じて手動で削除してください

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
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-storage.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-dropbox.php';

// cronスケジュールを解除
TNBU_Cron::unschedule_all();

// プラグインの設定と、保存形式のバージョン・公開チェックの結果・マルチサイトでのDropbox接続の解除の記録を削除
delete_option( TNBU_Core::OPTION_KEY );
delete_option( TNBU_Storage::OPTION_VERSION );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
delete_option( TNBU_Dropbox::MS_RESET_OPTION_KEY );

// 注: バックアップファイルは削除しません
// ユーザーが作成したバックアップは貴重なデータとしてwp-content/uploads/tiny-backup-datasに保持されます
// （wp-config.phpのTNBU_BACKUP_DIRで保存先を変えている場合はそのディレクトリ）
// それを守る.htaccessとindex.phpも残します。必要に応じて手動で削除してください

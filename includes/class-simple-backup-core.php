<?php
/**
 * メインクラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class SBWP_Core {
	const OPTION_KEY = 'sbwp_settings';	// プラグインの設定を保存するためのオプションキー
	const NONCE_ACTION = 'sbwp_backup_now';	// バックアップ実行時のnonceアクション名
	const NONCE_NAME = 'sbwp_backup_now_nonce';	// バックアップ実行時のnonceフィールド名

	/**
	 * 設定の初期値（編集しやすいよう上部に集約）
	 * 必要に応じてここだけ変更すれば全体に反映されます。
	 */
	const DEFAULT_DB_FILENAME_TEMPLATE = '{db}-{date}-db';
	const DEFAULT_FILES_FILENAME_TEMPLATE = '{db}-{date}-files';
	const DEFAULT_DIR_SUFFIX = 'simple-backup-for-wp'; // wp-content直下にこのサブフォルダを作成

	// 圧縮・I/O のチューニング値（フィルタで上書き可能）
	const ZIP_LEVEL = 7; // 0-9（大きいほど高圧縮・低速）
	const DUMP_MAX_ALLOWED_PACKET = '256M'; // mysqldump用（空で無効化）
	const FILE_BATCH_SIZE = 1000; // 大規模ディレクトリ対応：バッチサイズ
	const PREVIEW_SAMPLE_SIZE = 1000; // 事前集計のサンプルサイズ

	/**
	 * 圧縮レベルを取得（フィルタ対応）
	 */
	public static function get_zip_level() {
		return (int) apply_filters('sbwp_zip_level', self::ZIP_LEVEL);
	}

	/**
	 * プラグインを初期化し、必要なフックを登録する
	 *
	 * @return void
	 */
	public static function init() {
		add_action('admin_menu', [__CLASS__, 'add_menu']);
		add_action('admin_init', [__CLASS__, 'register_settings']);
		add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
		add_action('admin_post_sbwp_backup_now', [__CLASS__, 'handle_backup_now']);
		add_action('admin_post_sbwp_download_backup', [__CLASS__, 'handle_download_backup']);
		add_action('admin_post_sbwp_delete_backup', [__CLASS__, 'handle_delete_backup']);
		add_action('admin_post_sbwp_delete_selected_backups', [__CLASS__, 'handle_delete_selected_backups']);
		add_action('admin_post_sbwp_reset_settings', [__CLASS__, 'handle_reset_settings']);
		add_action('admin_notices', [__CLASS__, 'show_admin_notices']);
		add_action('wp_ajax_sbwp_progress', [__CLASS__, 'ajax_progress']);
		add_action('wp_ajax_sbwp_start_backup', [__CLASS__, 'ajax_start_backup']);
		// Files list endpoint for selection UI
		add_action('wp_ajax_sbwp_list_wpcontent', [__CLASS__, 'ajax_list_wpcontent']);
		register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);
	}

	/**
	 * 管理画面にメニューページを追加する
	 *
	 * @return void
	 */
	public static function add_menu() {
		SBWP_Admin_Interface::add_menu();
	}

	/**
	 * 設定フィールドを登録する
	 *
	 * @return void
	 */
	public static function register_settings() {
		SBWP_Admin_Interface::register_settings();
	}

	/**
	 * プラグインのデフォルト設定値を取得する
	 *
	 * @return array デフォルト設定の配列
	 */
	public static function defaults() {
		return [
			// filename_template is fixed by code to DEFAULT_DB_FILENAME_TEMPLATE
			'target_dir' => self::DEFAULT_DIR_SUFFIX,
			'backup_db' => 1,
			'backup_files' => 1,
			// files filename template is fixed by code to DEFAULT_FILES_FILENAME_TEMPLATE
			'selected_items' => ['uploads'],
		];
	}

	/**
	 * プラグイン有効化時の処理
	 * デフォルト設定を保存し、保存先ディレクトリを作成する
	 *
	 * @return void
	 */
	public static function on_activate() {
		$defaults = self::defaults();
		$opts = get_option(self::OPTION_KEY);
		if (!is_array($opts)) {
			$opts = [];
		}
		$opts = wp_parse_args($opts, $defaults);
		update_option(self::OPTION_KEY, $opts);
		// Ensure directory exists
		if (!empty($opts['target_dir'])) {
			wp_mkdir_p($opts['target_dir']);
		}
	}

	/**
	 * 設定オプションを取得する（キャッシュ付き）
	 *
	 * @return array 設定オプションの配列
	 */
	public static function get_options() {
		static $opts = null;
		if ($opts === null) {
			$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		}
		return $opts;
	}

	/**
	 * 管理画面のメインページをレンダリングする
	 *
	 * @return void
	 */
	public static function render_page() {
		SBWP_Admin_Interface::render_page();
	}

	/**
	 * バックアップ実行リクエストを処理する
	 * 権限チェック、nonce検証、バックアップ実行、リダイレクトを行う
	 *
	 * @return void
	 */
	public static function handle_backup_now() {
		SBWP_Ajax_Handler::handle_backup_now();
	}

	/**
	 * 設定をデフォルトに初期化する
	 *
	 * @return void
	 */
	public static function handle_reset_settings() {
		SBWP_Ajax_Handler::handle_reset_settings();
	}

	/**
	 * 管理画面に通知メッセージを表示する
	 *
	 * @return void
	 */
	public static function show_admin_notices() {
		SBWP_Admin_Interface::show_admin_notices();
	}

	/**
	 * バックアップ開始のAJAX処理
	 */
	public static function ajax_start_backup() {
		SBWP_Ajax_Handler::ajax_start_backup();
	}

	/**
	 * プログレス取得のAJAX処理
	 */
	public static function ajax_progress() {
		SBWP_Ajax_Handler::ajax_progress();
	}

	/**
	 * wp-content 配下の項目を列挙する（AJAX）
	 */
	public static function ajax_list_wpcontent() {
		SBWP_Ajax_Handler::ajax_list_wpcontent();
	}

	/**
	 * バックアップファイルのダウンロードを処理する
	 *
	 * @return void
	 */
	public static function handle_download_backup() {
		SBWP_Ajax_Handler::handle_download_backup();
	}

	/**
	 * バックアップファイルの削除を処理する
	 *
	 * @return void
	 */
	public static function handle_delete_backup() {
		SBWP_Ajax_Handler::handle_delete_backup();
	}

	/**
	 * 選択されたバックアップファイルを削除する
	 */
	public static function handle_delete_selected_backups() {
		SBWP_Ajax_Handler::handle_delete_selected_backups();
	}

	/**
	 * 管理画面のスタイルとスクリプトを読み込む
	 */
	public static function enqueue_admin_assets() {
		$screen = get_current_screen();
		if ($screen->id === 'tools_page_sbwp') {
			wp_enqueue_style(
				'sbwp-style',
				plugin_dir_url(dirname(__FILE__)) . 'assets/css/admin.css',
				[],
				SBWP_Utilities::get_version()
			);
			wp_enqueue_script(
				'sbwp-admin',
				plugin_dir_url(dirname(__FILE__)) . 'assets/js/admin.js',
				[],
				SBWP_Utilities::get_version(),
				true
			);
		}
	}
}

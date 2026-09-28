<?php
/**
 * メインクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * プラグイン全体の初期化と設定値を管理するクラス
 *
 * 設定の初期値定義、オプションの取得・キャッシュ、有効化時の初期処理、
 * 各機能クラスのフック登録をまとめて受け持つ。
 */
class TNBU_Core {
	const OPTION_KEY = 'tnbu_settings'; // プラグインの設定を保存するためのオプションキー

	/**
	 * 設定の初期値（編集しやすいよう上部に集約）
	 * 必要に応じてここだけ変更すれば全体に反映されます。
	 */
	// {token}は推測できない16桁の16進数。保存先がWebから読める環境でもファイル名を当てられないようにする
	const DEFAULT_DB_FILENAME_TEMPLATE    = '{db}-{date}-db-{token}';
	const DEFAULT_FILES_FILENAME_TEMPLATE = '{db}-{date}-files-{token}';
	const DEFAULT_DIR_SUFFIX              = 'tiny-backup-datas'; // uploadsにこのサブフォルダを作成

	// 圧縮・I/O のチューニング値（フィルタで上書き可能）
	const ZIP_LEVEL               = 7; // 0-9（大きいほど高圧縮・低速）
	const DUMP_MAX_ALLOWED_PACKET = '256M'; // mysqldump用（空で無効化）
	const FILE_BATCH_SIZE         = 1000; // 大規模ディレクトリ対応：バッチサイズ
	const PREVIEW_SAMPLE_SIZE     = 1000; // 事前集計のサンプルサイズ

	/**
	 * 圧縮レベルを取得（フィルタ対応）
	 */
	public static function get_zip_level() {
		return (int) apply_filters( 'tnbu_zip_level', self::ZIP_LEVEL );
	}

	/**
	 * 既定のバックアップディレクトリのパスを取得する
	 * wp_upload_dir()のuploads配下にDEFAULT_DIR_SUFFIXを付けたもの
	 *
	 * @return string 既定のバックアップディレクトリの絶対パス
	 */
	public static function get_default_backup_dir() {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . self::DEFAULT_DIR_SUFFIX;
	}

	/**
	 * アップロード先（wp_upload_dir()のbasedir）の絶対パスを取得する
	 * UPLOADS定数・upload_pathオプション・マルチサイトのサブサイト・upload_dirフィルターで
	 * WP_CONTENT_DIR/uploadsから移したサイトでも、実際のアップロード先を返す
	 *
	 * @return string アップロード先の絶対パス（末尾のスラッシュなし）
	 */
	public static function get_uploads_dir() {
		return untrailingslashit( wp_get_upload_dir()['basedir'] );
	}

	/**
	 * wp-config.phpのTNBU_BACKUP_DIRで指定された保存先を取得する
	 * 絶対パスのときだけ採用する。リクエストの種類ごとにカレントディレクトリが変わり、
	 * 相対パスでは保存先が定まらないため
	 *
	 * @return string 保存先の絶対パス（末尾のスラッシュなし）。指定がない・使えないときは空文字列
	 */
	public static function get_custom_backup_dir() {
		if ( ! defined( 'TNBU_BACKUP_DIR' ) ) {
			return '';
		}
		$dir = trim( (string) TNBU_BACKUP_DIR );
		if ( '' === $dir || ! path_is_absolute( $dir ) ) {
			return '';
		}
		// 画面に表示される既定の保存先をそのまま定義しても、保護ファイルと公開チェックを止めない
		if ( wp_normalize_path( untrailingslashit( $dir ) ) === wp_normalize_path( untrailingslashit( self::get_default_backup_dir() ) ) ) {
			return '';
		}
		return untrailingslashit( $dir );
	}

	/**
	 * 独自の保存先（TNBU_BACKUP_DIR）を使っているか
	 *
	 * @return bool
	 */
	public static function is_custom_backup_dir() {
		return '' !== self::get_custom_backup_dir();
	}

	/**
	 * TNBU_BACKUP_DIRが定義されているのに使えない値（相対パス）か
	 * 管理画面で注意を出すために使う
	 *
	 * @return bool
	 */
	public static function has_invalid_backup_dir_constant() {
		if ( ! defined( 'TNBU_BACKUP_DIR' ) ) {
			return false;
		}
		$dir = trim( (string) TNBU_BACKUP_DIR );
		return '' !== $dir && ! path_is_absolute( $dir );
	}

	/**
	 * バックアップディレクトリのパスを取得する
	 * TNBU_BACKUP_DIRが絶対パスで定義されていればそれを、なければ既定の保存先を返す
	 *
	 * @return string バックアップディレクトリの絶対パス
	 */
	public static function get_backup_dir() {
		$custom = self::get_custom_backup_dir();
		return '' !== $custom ? $custom : self::get_default_backup_dir();
	}

	/**
	 * Tiny Backupを使うのに要る権限
	 * マルチサイトではネットワーク全体のDBと全サイトのバックアップを扱うため、スーパー管理者だけに許す。
	 * manage_network_optionsはどのロールにも入っておらず、スーパー管理者だけが持つ
	 *
	 * @return string 権限名
	 */
	public static function get_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * このサイトでDBバックアップを実行できるか
	 * DBのダンプはどのサイトで作ってもネットワーク全体を含むため、マルチサイトではメインネットワークのメインサイトでだけ実行する。
	 * スーパー管理者はネットワークごとに決まるので、ほかのネットワークのスーパー管理者には取らせない。
	 * サブサイトに以前の自動バックアップの予定が残っていても、ダンプを作らない
	 *
	 * @return bool
	 */
	public static function is_db_backup_available() {
		return ! is_multisite() || is_main_site( null, get_main_network_id() );
	}

	/**
	 * DBバックアップを実行できないサイト（マルチサイトのサブサイト）で出す文言
	 *
	 * @return string 翻訳済みの文言
	 */
	public static function get_db_backup_unavailable_message() {
		return __( 'Database backups include every site in the network, so they can be run only on the main site.', 'tiny-backup' );
	}

	/**
	 * プラグインを初期化し、必要なフックを登録する
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( 'TNBU_Admin_Interface', 'add_menu' ) );
		add_action( 'admin_init', array( 'TNBU_Admin_Interface', 'register_settings' ) );
		// 設定の保存（options.php）にも画面と同じ権限を求める
		add_filter( 'option_page_capability_tnbu_settings_group', array( 'TNBU_Core', 'get_capability' ) );
		add_action( 'admin_enqueue_scripts', array( 'TNBU_Admin_Interface', 'enqueue_admin_assets' ) );
		add_action( 'admin_post_tnbu_download_backup', array( 'TNBU_Ajax_Handler', 'handle_download_backup' ) );
		add_action( 'admin_post_tnbu_delete_selected_backups', array( 'TNBU_Ajax_Handler', 'handle_delete_selected_backups' ) );
		add_action( 'admin_notices', array( 'TNBU_Admin_Interface', 'show_admin_notices' ) );
		add_action( 'wp_ajax_tnbu_progress', array( 'TNBU_Ajax_Handler', 'ajax_progress' ) );
		add_action( 'wp_ajax_tnbu_start_backup', array( 'TNBU_Ajax_Handler', 'ajax_start_backup' ) );
		// Files list endpoint for selection UI
		add_action( 'wp_ajax_tnbu_list_wpcontent', array( 'TNBU_Ajax_Handler', 'ajax_list_wpcontent' ) );
		// プラグイン一覧画面にアクションリンクを追加
		add_filter( 'plugin_action_links_tiny-backup/tiny-backup.php', array( 'TNBU_Admin_Interface', 'add_plugin_action_links' ) );
	}

	// 自動バックアップのファイル名テンプレート（手動名の種別の後ろに-autoを付ける。末尾はトークン）
	const DEFAULT_AUTO_DB_FILENAME_TEMPLATE    = '{db}-{date}-db-auto-{token}';
	const DEFAULT_AUTO_FILES_FILENAME_TEMPLATE = '{db}-{date}-files-auto-{token}';

	// 自動バックアップの最大保存数デフォルト（古いものから順に自動削除）
	const DEFAULT_AUTO_DB_MAX_FILES    = 10;
	const DEFAULT_AUTO_FILES_MAX_FILES = 3;

	/**
	 * プラグインのデフォルト設定値を取得する
	 *
	 * @return array デフォルト設定の配列
	 */
	public static function defaults() {
		return array(
			// filename_template is fixed by code to DEFAULT_DB_FILENAME_TEMPLATE
			'target_dir'                        => self::DEFAULT_DIR_SUFFIX,
			// files filename template is fixed by code to DEFAULT_FILES_FILENAME_TEMPLATE
			'selected_items'                    => array( 'uploads' ),

			// 自動バックアップ設定
			'auto_backup_db_schedule'           => '',   // '' | 'daily' | 'weekly' | 'monthly'
			'auto_backup_db_time'               => '03:00', // '00:00'〜'23:30'
			'auto_backup_db_day_of_week'        => '0',  // 0(日)〜6(土)
			'auto_backup_db_day'                => '1',  // 1〜28
			'auto_backup_files_schedule'        => '',
			'auto_backup_files_time'            => '03:00',
			'auto_backup_files_day_of_week'     => '0',
			'auto_backup_files_day'             => '1',
			'auto_backup_db_max_generations'    => self::DEFAULT_AUTO_DB_MAX_FILES,
			'auto_backup_files_max_generations' => self::DEFAULT_AUTO_FILES_MAX_FILES,
			// Dropbox 上の保存数（接続済みのときのみ UI に出す。デフォルトはローカルと同じ値）
			'auto_backup_db_max_dropbox'        => self::DEFAULT_AUTO_DB_MAX_FILES,
			'auto_backup_files_max_dropbox'     => self::DEFAULT_AUTO_FILES_MAX_FILES,
			'auto_backup_email_failure'         => false,

			// Dropbox 連携設定
			'dropbox_use'                       => false, // 「Dropbox バックアップを使う」マスタースイッチ
			'dropbox_app_key'                   => '',
			// 同じ App を複数サイトで使い回しても衝突しないよう、ホスト名ベースの初期値を使用
			'dropbox_remote_folder'             => TNBU_Dropbox::default_remote_folder(),
			'dropbox_keep_local'                => true,
		);
	}

	/**
	 * プラグイン有効化時の処理
	 * デフォルト設定を保存し、保存先ディレクトリを作成する
	 *
	 * @return void
	 */
	public static function on_activate() {
		$defaults = self::defaults();
		$opts     = get_option( self::OPTION_KEY );
		if ( ! is_array( $opts ) ) {
			$opts = array();
		}
		$opts = wp_parse_args( $opts, $defaults );
		update_option( self::OPTION_KEY, $opts );
		// 保存先を作り、保護ファイル（.htaccess / index.php）を置く
		$ensure = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $ensure ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 有効化時は画面に出せないため
			error_log( 'Tiny Backup: ' . $ensure->get_error_message() );
		}
	}

	/**
	 * 設定オプションを取得する（キャッシュ付き）
	 *
	 * @param bool $force_refresh キャッシュを無視して強制的に再読み込みするか
	 * @return array 設定オプションの配列
	 */
	public static function get_options( $force_refresh = false ) {
		static $opts = null;
		if ( null === $opts || $force_refresh ) {
			$opts = wp_parse_args( get_option( self::OPTION_KEY, array() ), self::defaults() );
		}
		return $opts;
	}
}

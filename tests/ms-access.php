<?php
/**
 * マルチサイトの権限（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * スーパー管理者だけがTiny Backupを使えることを確かめる。サイトの管理者（manage_optionsを持つが
 * スーパー管理者ではない）には、メニューも「設定」リンクも出さず、設定の保存も、AJAX・admin-post・Dropboxの
 * どの入口も拒否する。入口は有効なnonceを付けて呼び、nonceではなく権限で止まることを確かめる
 */
require_once __DIR__ . '/ms-lib.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$site       = is_main_site() ? 'メインサイト' : 'サブサイト';
$super      = tnbu_ms_user( 'tnbutestsuper' );
$site_admin = tnbu_ms_user( is_main_site() ? 'tnbutestmainadmin' : 'tnbutestsubadmin' );
tnbu_check( "{$site}: 前提: マルチサイト", is_multisite() );
tnbu_check( "{$site}: 前提: 検証用のユーザーがいる", $super > 0 && $site_admin > 0 );

/**
 * メニューを登録し直し、ツールの下にTiny Backupが入ったかを返す
 *
 * @return bool
 */
function tnbu_ms_menu_registered() {
	$GLOBALS['submenu']            = array();
	$GLOBALS['_wp_submenu_nopriv'] = array();
	TNBU_Admin_Interface::add_menu();
	return in_array( 'tnbu', array_column( $GLOBALS['submenu']['tools.php'] ?? array(), 2 ), true );
}

/**
 * options.phpと同じ手順で、設定を保存できるかを返す
 * options.phpは既定のmanage_optionsをoption_page_capability_{$option_page}で絞ってから確かめる
 *
 * @return bool
 */
function tnbu_ms_can_save_settings() {
	return current_user_can( apply_filters( 'option_page_capability_tnbu_settings_group', 'manage_options' ) );
}

// スーパー管理者
wp_set_current_user( $super );
tnbu_check( "{$site}: スーパー管理者は権限を満たす", current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( "{$site}: スーパー管理者にはメニューを出す", tnbu_ms_menu_registered() );
tnbu_check( "{$site}: スーパー管理者は設定を保存できる", tnbu_ms_can_save_settings() );
tnbu_check( "{$site}: スーパー管理者には「設定」リンクを付ける", 1 === count( TNBU_Admin_Interface::add_plugin_action_links( array() ) ) );
$res = tnbu_ms_call(
	array( 'TNBU_Ajax_Handler', 'ajax_list_wpcontent' ),
	array(
		'nonce' => wp_create_nonce( 'tnbu_files_ops' ),
		'path'  => '',
	)
);
tnbu_check( "{$site}: スーパー管理者はuploadsの一覧を取れる", is_array( $res['json'] ) && true === $res['json']['success'], $res['output'] );

// サイトの管理者
wp_set_current_user( $site_admin );
tnbu_check( "{$site}: 前提: サイトの管理者はmanage_optionsを持つ", current_user_can( 'manage_options' ) );
tnbu_check( "{$site}: サイトの管理者は権限を満たさない", ! current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( "{$site}: サイトの管理者にはメニューを出さない", ! tnbu_ms_menu_registered() );
tnbu_check( "{$site}: サイトの管理者は設定を保存できない", ! tnbu_ms_can_save_settings() );
tnbu_check( "{$site}: サイトの管理者には「設定」リンクを付けない", array() === TNBU_Admin_Interface::add_plugin_action_links( array() ) );

// AJAX。拒否したうえで、スーパー管理者としてログインするよう案内する
$forbidden = 'You do not have permission to manage backups. Log in as a super admin and try again.';
$ajax      = array(
	'ajax_start_backup'   => array(
		'nonce'       => wp_create_nonce( 'tnbu_start_backup' ),
		'backup_type' => 'db',
	),
	'ajax_progress'       => array(),
	'ajax_list_wpcontent' => array(
		'nonce' => wp_create_nonce( 'tnbu_files_ops' ),
		'path'  => '',
	),
);
foreach ( $ajax as $method => $post ) {
	$res = tnbu_ms_call( array( 'TNBU_Ajax_Handler', $method ), $post );
	tnbu_check( "{$site}: サイトの管理者は{$method}を使えない", $forbidden === tnbu_ms_error_message( $res ), $res['output'] );
}

// admin-postとDropbox。wp_die()で止める
$denied   = 'You do not have permission.';
$handlers = array(
	'handle_download_backup'         => array(
		array( 'TNBU_Ajax_Handler', 'handle_download_backup' ),
		array(),
		array(
			'tnbu_download_nonce' => wp_create_nonce( 'tnbu_download_backup' ),
			'file'                => 'tnbutest.zip',
		),
	),
	'handle_delete_selected_backups' => array(
		array( 'TNBU_Ajax_Handler', 'handle_delete_selected_backups' ),
		array(
			'tnbu_delete_selected_nonce' => wp_create_nonce( 'tnbu_delete_selected_backups' ),
			'files'                      => array( 'tnbutest.zip' ),
		),
		array(),
	),
	'Dropboxのhandle_connect'         => array(
		array( 'TNBU_Dropbox', 'handle_connect' ),
		array( 'tnbu_dropbox_connect_nonce' => wp_create_nonce( 'tnbu_dropbox_connect' ) ),
		array(),
	),
	'Dropboxのhandle_disconnect'      => array(
		array( 'TNBU_Dropbox', 'handle_disconnect' ),
		array( 'tnbu_dropbox_disconnect_nonce' => wp_create_nonce( 'tnbu_dropbox_disconnect' ) ),
		array(),
	),
	'Dropboxのhandle_download'        => array(
		array( 'TNBU_Dropbox', 'handle_download' ),
		array(),
		array(
			'tnbu_dropbox_download_nonce' => wp_create_nonce( 'tnbu_dropbox_download' ),
			'file'                        => 'tnbutest.zip',
		),
	),
	'Dropboxのhandle_delete_selected' => array(
		array( 'TNBU_Dropbox', 'handle_delete_selected' ),
		array(
			'tnbu_dropbox_delete_nonce' => wp_create_nonce( 'tnbu_dropbox_delete_selected' ),
			'files'                     => array( 'tnbutest.zip' ),
		),
		array(),
	),
);
foreach ( $handlers as $label => $args ) {
	$res = tnbu_ms_call( $args[0], $args[1], $args[2] );
	tnbu_check( "{$site}: サイトの管理者は{$label}を使えない", $denied === $res['die'], (string) $res['die'] );
}

// Dropboxのコールバック（admin_initで動く）。進行中の接続があっても、権限がなければ何もしない
$requests = 0;
$count    = static function () use ( &$requests ) {
	++$requests;
	return new WP_Error( 'tnbutest', 'blocked' );
};
add_filter( 'pre_http_request', $count );
set_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin, 'tnbutest-state', MINUTE_IN_SECONDS );
set_transient( TNBU_Dropbox::PKCE_TRANSIENT_KEY . '_' . $site_admin, 'tnbutest-verifier', MINUTE_IN_SECONDS );
tnbu_ms_call(
	array( 'TNBU_Dropbox', 'maybe_handle_callback' ),
	array(),
	array(
		'code'  => 'tnbutest-code',
		'state' => 'tnbutest-state',
	)
);
tnbu_check( "{$site}: サイトの管理者のDropboxのコールバックは外部へリクエストしない", 0 === $requests );
tnbu_check( "{$site}: サイトの管理者の進行中の接続を消費しない", 'tnbutest-state' === get_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin ) );
remove_filter( 'pre_http_request', $count );

// 後始末
delete_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin );
delete_transient( TNBU_Dropbox::PKCE_TRANSIENT_KEY . '_' . $site_admin );
delete_transient( 'tnbu_flash_' . $site_admin );
delete_transient( 'tnbu_progress_' . $site_admin );

tnbu_ms_finish();

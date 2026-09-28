<?php
/**
 * 単一サイトの権限（今までどおり管理者が使える）
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '前提: 単一サイト', ! is_multisite() );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
tnbu_check( '管理者は権限を満たす', current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( '管理者は設定を保存できる（options.phpと同じ手順）', current_user_can( apply_filters( 'option_page_capability_tnbu_settings_group', 'manage_options' ) ) );
tnbu_check( '管理者には「設定」リンクを付ける', 1 === count( TNBU_Admin_Interface::add_plugin_action_links( array() ) ) );
tnbu_check( 'DBバックアップを実行できる', TNBU_Core::is_db_backup_available() );

// Dropbox: 単一サイトでは接続を解除しない。開発サイトの接続を壊さないよう、元の値を退避して最後に戻す
$orig_tokens = get_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
register_shutdown_function(
	static function () use ( $orig_tokens ) {
		if ( false === $orig_tokens ) {
			delete_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
		} else {
			update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, $orig_tokens, false );
		}
	}
);
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest', false );
TNBU_Dropbox::maybe_reset_for_multisite();
tnbu_check( '単一サイトではDropbox接続を解除しない', 'enc:tnbutest' === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );
tnbu_check( '単一サイトでは解除済みの印を残さない', false === get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );

tnbu_finish();

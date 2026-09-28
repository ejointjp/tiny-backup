<?php
/**
 * マルチサイトでのDropbox接続の解除（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * 修正前にサイトの管理者がつないだ接続へバックアップが送られ続けないよう、更新後の最初のリクエストで1回だけ解除する。
 * App keyなどの設定は残し、つなぎ直した接続は解除しない
 */
require_once __DIR__ . '/ms-lib.php';

$site = is_main_site() ? 'メインサイト' : 'サブサイト';
$orig = get_option( TNBU_Core::OPTION_KEY );
tnbu_check( "{$site}: このリクエストのinitで、解除済みの印が付いている", false !== get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );

// 修正前の状態（接続あり・印なし）を作る
update_option(
	TNBU_Core::OPTION_KEY,
	array_merge(
		TNBU_Core::defaults(),
		array(
			'dropbox_app_key' => 'tnbutestkey',
			'dropbox_use'     => true,
		)
	)
);
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest', false );
delete_option( TNBU_Dropbox::MS_RESET_OPTION_KEY );

$log     = tempnam( sys_get_temp_dir(), 'tnbutest' );
$old_log = ini_set( 'error_log', $log );
TNBU_Dropbox::maybe_reset_for_multisite();
ini_set( 'error_log', (string) $old_log );
$logged = (string) file_get_contents( $log );
unlink( $log );
tnbu_check( "{$site}: 修正前の接続を解除する", false === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );
tnbu_check( "{$site}: 解除済みの印を残す", false !== get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );
tnbu_check( "{$site}: App keyなどの設定は残す", 'tnbutestkey' === TNBU_Core::get_options( true )['dropbox_app_key'] );
tnbu_check( "{$site}: 解除したことをログに残す", false !== strpos( $logged, 'disconnected Dropbox' ), $logged );

// つなぎ直した後
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest-again', false );
TNBU_Dropbox::maybe_reset_for_multisite();
tnbu_check( "{$site}: つなぎ直した接続は解除しない", 'enc:tnbutest-again' === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );

// 後始末
delete_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
if ( false === $orig ) {
	delete_option( TNBU_Core::OPTION_KEY );
} else {
	update_option( TNBU_Core::OPTION_KEY, $orig );
}

tnbu_ms_finish();

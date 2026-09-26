<?php
/**
 * TNBU_BACKUP_DIRが相対パスのときの注意
 */
require_once __DIR__ . '/lib.php';

// テスト環境のサイトは日本語。通知の文言を英語の原文で照合するため英語に切り替える
switch_to_locale( 'en_US' );

// 公開チェックが実際のループバックに頼らないよう、常に403を返す偽のレスポンスに差し替える
$fake_forbidden = function () {
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 403,
			'message' => 'Forbidden',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $fake_forbidden );

$found = false;
foreach ( TNBU_Storage::get_admin_notices() as $n ) {
	if ( 'warning' === $n['type'] && false !== strpos( $n['html'], 'TNBU_BACKUP_DIR' ) && false !== strpos( $n['html'], 'absolute path' ) ) {
		$found = true;
	}
}
tnbu_check( '相対パスの定数: 既定の保存先を使う旨のwarningが出る', $found );
tnbu_check( '相対パスの定数: 既定の保存先に保護ファイルができる', file_exists( TNBU_Core::get_default_backup_dir() . '/.htaccess' ) );

remove_filter( 'pre_http_request', $fake_forbidden );
// このテストが残すtransientを片付ける
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );

tnbu_finish();

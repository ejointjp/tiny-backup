<?php
/**
 * 公開チェックと警告（既定の保存先）
 *
 * コンテナ内からhome_url()のポート（8080）には届かないので、cURLの接続先を127.0.0.1:80に差し替える。
 * Hostヘッダーはそのままなので、Apacheは通常どおりのバーチャルホストで応答する。
 */
require_once __DIR__ . '/lib.php';

// テスト環境のサイトは日本語。通知の文言を英語の原文で照合するため英語に切り替える
switch_to_locale( 'en_US' );

$host = wp_parse_url( home_url(), PHP_URL_HOST );
$port = wp_parse_url( home_url(), PHP_URL_PORT );
add_action(
	'http_api_curl',
	function ( $handle ) use ( $host, $port ) {
		curl_setopt( $handle, CURLOPT_CONNECT_TO, array( $host . ':' . ( $port ? $port : 80 ) . ':127.0.0.1:80' ) );
	}
);

/**
 * 通知の中に文字列を含むものがあるか
 *
 * @param array  $notices get_admin_notices()の戻り値
 * @param string $type    通知の種類
 * @param string $needle  探す文字列
 * @return bool
 */
function tnbu_test_has_notice( $notices, $type, $needle ) {
	foreach ( $notices as $n ) {
		if ( $type === $n['type'] && false !== strpos( $n['html'], $needle ) ) {
			return true;
		}
	}
	return false;
}

$dir = TNBU_Core::get_default_backup_dir();
TNBU_Storage::ensure_backup_dir();
$htaccess = "$dir/.htaccess";
$original = file_get_contents( $htaccess );

// 保護が効いている
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '.htaccessあり: protected', 'protected' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( 'protectedはtransientに残る', 'protected' === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
tnbu_check( '保護されていれば通知なし', array() === TNBU_Storage::get_admin_notices() );

// 公開状態を再現（.htaccessの中身を空にする。ファイルは残るのでensure_backup_dir()は作り直さない）
file_put_contents( $htaccess, '' );
tnbu_check( 'transientが残っている間は再検査しない', 'protected' === TNBU_Storage::get_public_access_status() );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '.htaccessが効かない: exposed', 'exposed' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( 'exposedはtransientに残らない', false === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
$notices = TNBU_Storage::get_admin_notices();
tnbu_check( '公開状態の警告がerrorで出る', tnbu_test_has_notice( $notices, 'error', 'downloaded directly' ) );
tnbu_check( '警告にnginxの設定例が入る', tnbu_test_has_notice( $notices, 'error', 'deny all' ) );
tnbu_check( '警告のnginxの例に保存先のパスが入る', tnbu_test_has_notice( $notices, 'error', 'location ^~ /wp-content/uploads/tiny-backup-datas/' ) );
// esc_html()がクォートを&#039;に変えるので、クォートを含まない部分で探す
tnbu_check( '警告にTNBU_BACKUP_DIRの例が入る', tnbu_test_has_notice( $notices, 'error', '/path/outside/public/folder/tiny-backup' ) );

// 自サイトへのリクエストが通らない: unknown。警告は出さない
$block = function () {
	return new WP_Error( 'tnbu_test', 'blocked' );
};
add_filter( 'pre_http_request', $block );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
// 失敗の理由がログに残ることを確かめるため、一時的にエラーログの出力先を差し替える
$log      = wp_tempnam( 'tnbu-log' );
$prev_log = ini_get( 'error_log' );
ini_set( 'error_log', $log );
tnbu_check( 'リクエストに失敗: unknown', 'unknown' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
ini_set( 'error_log', $prev_log );
tnbu_check( 'unknownのとき失敗をログに残す', false !== strpos( (string) file_get_contents( $log ), 'access check request failed' ) );
unlink( $log );
tnbu_check( 'unknownはtransientに残る', 'unknown' === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
tnbu_check( 'unknownのときは通知なし', array() === TNBU_Storage::get_admin_notices() );
remove_filter( 'pre_http_request', $block );

// 復旧
file_put_contents( $htaccess, $original );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '復旧後: protected', 'protected' === TNBU_Storage::get_public_access_status() );
tnbu_check( '復旧後: 通知なし', array() === TNBU_Storage::get_admin_notices() );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );

tnbu_finish();

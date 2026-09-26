<?php
/**
 * TNBU_BACKUP_DIRが相対パスのときの注意
 */
require_once __DIR__ . '/lib.php';

// テスト環境のサイトは日本語。通知の文言を英語の原文で照合するため英語に切り替える
switch_to_locale( 'en_US' );

$found = false;
foreach ( TNBU_Storage::get_admin_notices() as $n ) {
	if ( 'warning' === $n['type'] && false !== strpos( $n['html'], 'TNBU_BACKUP_DIR' ) && false !== strpos( $n['html'], 'absolute path' ) ) {
		$found = true;
	}
}
tnbu_check( '相対パスの定数: 既定の保存先を使う旨のwarningが出る', $found );
tnbu_check( '相対パスの定数: 既定の保存先に保護ファイルができる', file_exists( TNBU_Core::get_default_backup_dir() . '/.htaccess' ) );

tnbu_finish();

<?php
/**
 * TNBU_BACKUP_DIRを使うときの保存・保護・公開チェック
 */
require_once __DIR__ . '/lib.php';

$custom = TNBU_Core::get_backup_dir();
$db     = preg_quote( DB_NAME, '/' );

tnbu_check( '独自の保存先: ensure_backup_dir()はtrue', true === TNBU_Storage::ensure_backup_dir() );
tnbu_check( '独自の保存先: ディレクトリができる', is_dir( $custom ) );
tnbu_check( '独自の保存先: .htaccessを置かない', ! file_exists( "$custom/.htaccess" ) );
tnbu_check( '独自の保存先: index.phpを置かない', ! file_exists( "$custom/index.php" ) );
tnbu_check( '独自の保存先: 公開チェック用ファイルを置かない', ! file_exists( "$custom/tnbu-access-check.txt" ) );
tnbu_check( '独自の保存先: 公開チェックはskipped', 'skipped' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( '独自の保存先: 通知なし', array() === TNBU_Storage::get_admin_notices() );

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( '独自の保存先: DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	tnbu_check( '独自の保存先: DBバックアップが独自の保存先に置かれる', 0 === strpos( $result, "$custom/" ), $result );
	tnbu_check( '独自の保存先: 名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}\.sql\.zip$/", basename( $result ) ), basename( $result ) );
	unlink( $result );
}

// 後始末
foreach ( scandir( $custom ) as $name ) {
	if ( '.' !== $name && '..' !== $name ) {
		unlink( "$custom/$name" );
	}
}
rmdir( $custom );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

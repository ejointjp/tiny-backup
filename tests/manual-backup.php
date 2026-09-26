<?php
/**
 * 手動バックアップの実行（実際にDBとファイルをバックアップする）
 */
require_once __DIR__ . '/lib.php';

$backup_dir = TNBU_Core::get_backup_dir();
$db         = preg_quote( DB_NAME, '/' );

// 検証用の対象フォルダー（小さいファイル1つ）
$target_dir = trailingslashit( WP_CONTENT_DIR ) . 'uploads/tnbutest-files';
wp_mkdir_p( $target_dir );
file_put_contents( $target_dir . '/hello.txt', 'hello' );

$created = array();

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( 'DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	$created[] = $result;
	tnbu_check( 'DBバックアップは保存先に置かれる', 0 === strpos( $result, trailingslashit( $backup_dir ) ), $result );
	tnbu_check( 'DBバックアップの名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}\.sql\.zip$/", basename( $result ) ), basename( $result ) );
	tnbu_check( 'DBバックアップの平文の.sqlは残らない', ! file_exists( preg_replace( '/\.zip$/', '', $result ) ) );
	tnbu_check( 'DBバックアップの.partは残らない', ! file_exists( $result . '.part' ) );
}

$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-files' ) );
tnbu_check( 'ファイルバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	$created[] = $result;
	tnbu_check( 'ファイルバックアップの名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-[0-9a-f]{16}\.zip$/", basename( $result ) ), basename( $result ) );
	tnbu_check( 'ファイルバックアップの.partは残らない', ! file_exists( $result . '.part' ) );
}

// 後始末
foreach ( $created as $f ) {
	unlink( $f );
}
unlink( $target_dir . '/hello.txt' );
rmdir( $target_dir );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

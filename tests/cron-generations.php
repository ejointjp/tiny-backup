<?php
/**
 * 自動バックアップの世代管理（DB・ファイルとも保存数2で3回実行する）
 */
require_once __DIR__ . '/lib.php';

$backup_dir = TNBU_Core::get_backup_dir();
$saved      = get_option( TNBU_Core::OPTION_KEY );

// 検証用の対象フォルダー（小さいファイル1つ）
$target_dir = trailingslashit( WP_CONTENT_DIR ) . 'uploads/tnbutest-files';
wp_mkdir_p( $target_dir );
file_put_contents( $target_dir . '/hello.txt', 'hello' );

// 手動バックアップの名前は世代管理の対象外であること（消えずに残る）
wp_mkdir_p( $backup_dir );
tnbu_test_clean_dir( $backup_dir );
$manual = trailingslashit( $backup_dir ) . 'tnbutest-20200101-000000-db-0123456789abcdef.sql.zip';
file_put_contents( $manual, 'dummy' );

// 後始末で「この検証が作ったファイル」だけを消すため、実行前の一覧を控える
$before = array_flip( scandir( $backup_dir ) );

$opts                                      = wp_parse_args( is_array( $saved ) ? $saved : array(), TNBU_Core::defaults() );
$opts['auto_backup_db_schedule']           = 'daily';
$opts['auto_backup_files_schedule']        = 'daily';
$opts['auto_backup_db_max_generations']    = 2;
$opts['auto_backup_files_max_generations'] = 2;
$opts['selected_items']                    = array( 'uploads/tnbutest-files' );
$opts['dropbox_use']                       = false;
$opts['auto_backup_email_failure']         = false;
update_option( TNBU_Core::OPTION_KEY, $opts );
TNBU_Core::get_options( true );

for ( $i = 0; $i < 3; $i++ ) {
	TNBU_Cron::run_db_backup();
	TNBU_Cron::run_files_backup();
	sleep( 1 ); // 更新日時で並べるため
}

$db_files    = glob( trailingslashit( $backup_dir ) . '*-db-auto-*.zip' );
$files_files = glob( trailingslashit( $backup_dir ) . '*-files-auto-*.zip' );
tnbu_check( 'DBの自動バックアップは保存数（2）だけ残る', 2 === count( $db_files ), (string) count( $db_files ) );
tnbu_check( 'ファイルの自動バックアップは保存数（2）だけ残る', 2 === count( $files_files ), (string) count( $files_files ) );
foreach ( array_merge( $db_files, $files_files ) as $f ) {
	tnbu_check( 'トークン付きの名前: ' . basename( $f ), 1 === preg_match( '/-(?:db|files)-auto-[0-9a-f]{16}(?:\.sql)?\.zip$/', basename( $f ) ) );
}
tnbu_check( '手動バックアップは世代管理で消えない', file_exists( $manual ) );

// 後始末（実行前になかったファイルは、名前の形式にかかわらずこの検証が作ったもの）
foreach ( scandir( $backup_dir ) as $name ) {
	if ( ! isset( $before[ $name ] ) && is_file( "$backup_dir/$name" ) ) {
		unlink( "$backup_dir/$name" );
	}
}
unlink( $manual );
unlink( $target_dir . '/hello.txt' );
rmdir( $target_dir );
if ( false === $saved ) {
	delete_option( TNBU_Core::OPTION_KEY );
} else {
	update_option( TNBU_Core::OPTION_KEY, $saved );
}
TNBU_Core::get_options( true );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

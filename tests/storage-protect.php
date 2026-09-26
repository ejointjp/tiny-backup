<?php
/**
 * 保護ファイルの設置と作業ファイルの後片付け
 */
require_once __DIR__ . '/lib.php';

$dir = TNBU_Core::get_default_backup_dir();
wp_mkdir_p( $dir );
tnbu_test_clean_dir( $dir );

// 保護ファイルがない状態から始める
foreach ( array( '.htaccess', 'index.php', 'tnbu-access-check.txt' ) as $name ) {
	if ( file_exists( "$dir/$name" ) ) {
		unlink( "$dir/$name" );
	}
}

// 作業ファイルのダミー: 2日前（消える）、1時間前（残る）、最終ZIP（残る）、パターン外（残る）
$old_sql   = "$dir/tnbutest-20200101-000000-db.sql";
$old_part  = "$dir/tnbutest-20200101-000000-files-auto.zip.part.abc123.part";
$new_sql   = "$dir/tnbutest-20200101-000001-db-0123456789abcdef.sql";
$final_zip = "$dir/tnbutest-20200101-000000-db.sql.zip";
$other     = "$dir/other-tool-dump.sql";
foreach ( array( $old_sql, $old_part, $new_sql, $final_zip, $other ) as $f ) {
	file_put_contents( $f, 'dummy' );
}
touch( $old_sql, time() - 2 * DAY_IN_SECONDS );
touch( $old_part, time() - 2 * DAY_IN_SECONDS );
touch( $new_sql, time() - HOUR_IN_SECONDS );
touch( $final_zip, time() - 2 * DAY_IN_SECONDS );
touch( $other, time() - 2 * DAY_IN_SECONDS );

$result = TNBU_Storage::ensure_backup_dir();
tnbu_check( 'ensure_backup_dir()はtrue', true === $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
tnbu_check( '.htaccessができる', file_exists( "$dir/.htaccess" ) );
tnbu_check( '.htaccessはRequire all deniedとDeny from allを含む', false !== strpos( (string) file_get_contents( "$dir/.htaccess" ), 'Require all denied' ) && false !== strpos( (string) file_get_contents( "$dir/.htaccess" ), 'Deny from all' ) );
tnbu_check( 'index.phpができる', file_exists( "$dir/index.php" ) );
tnbu_check( '公開チェック用ファイルができ、目印を含む', 'tiny-backup-access-check' === trim( (string) file_get_contents( "$dir/tnbu-access-check.txt" ) ) );
tnbu_check( '2日前の.sqlは消える', ! file_exists( $old_sql ) );
tnbu_check( '2日前のlibzipの一時ファイルは消える', ! file_exists( $old_part ) );
tnbu_check( '1時間前の.sqlは残る', file_exists( $new_sql ) );
tnbu_check( '最終ZIPは残る', file_exists( $final_zip ) );
tnbu_check( 'パターンに合わない古いファイルは残る', file_exists( $other ) );

// 既存の.htaccessは上書きしない
file_put_contents( "$dir/.htaccess", "# custom\n" );
TNBU_Storage::ensure_backup_dir();
tnbu_check( '既存の.htaccessは上書きしない', "# custom\n" === file_get_contents( "$dir/.htaccess" ) );

// 後始末（.htaccessは作り直す）
unlink( "$dir/.htaccess" );
TNBU_Storage::ensure_backup_dir();
foreach ( array( $new_sql, $final_zip, $other ) as $f ) {
	if ( file_exists( $f ) ) {
		unlink( $f );
	}
}

tnbu_finish();

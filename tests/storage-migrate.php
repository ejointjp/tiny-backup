<?php
/**
 * 旧形式の名前のファイルの移行
 */
require_once __DIR__ . '/lib.php';

$dir = TNBU_Core::get_default_backup_dir();
wp_mkdir_p( $dir );
tnbu_test_clean_dir( $dir );
$past = strtotime( '2020-01-01 00:00:00' );

/**
 * 保存先にあるtnbutest-のファイル名のうち、正規表現に一致するものを返す
 *
 * @param string $dir     保存先
 * @param string $pattern 正規表現
 * @return array
 */
function tnbu_test_find( $dir, $pattern ) {
	$found = array();
	foreach ( scandir( $dir ) as $name ) {
		if ( preg_match( $pattern, $name ) ) {
			$found[] = $name;
		}
	}
	return $found;
}

$legacy = array(
	'tnbutest-20200101-000000-db.sql.zip',
	'tnbutest-20200101-000000-files.zip',
	'tnbutest-20200101-000000-db-auto.sql.zip',
	'tnbutest-20200101-000000-files-auto.zip',
	'tnbutest-20200101-000001-db.sql', // 1時間前の作業ファイル（残してリネーム）
);
$stale  = array(
	'tnbutest-20200101-000002-db.sql', // 2日前（消える）
	'tnbutest-20200101-000002-files.zip.part.abc123.part', // 2日前（消える）
);
$modern = 'tnbutest-20200101-000003-db-0123456789abcdef.sql.zip'; // 新形式（そのまま）
$other  = 'other-tool-dump.sql.zip'; // 対象外（そのまま）

foreach ( array_merge( $legacy, $stale, array( $modern, $other ) ) as $name ) {
	file_put_contents( "$dir/$name", 'dummy' );
	touch( "$dir/$name", $past );
}
touch( "$dir/{$legacy[4]}", time() - HOUR_IN_SECONDS );
if ( file_exists( "$dir/.htaccess" ) ) {
	unlink( "$dir/.htaccess" );
}

delete_option( TNBU_Storage::OPTION_VERSION );
TNBU_Storage::maybe_migrate();

tnbu_check( 'バージョンが記録される', TNBU_Storage::STORAGE_VERSION === (int) get_option( TNBU_Storage::OPTION_VERSION ), (string) get_option( TNBU_Storage::OPTION_VERSION ) );
tnbu_check( '.htaccessができる', file_exists( "$dir/.htaccess" ) );
foreach ( $stale as $name ) {
	tnbu_check( "古い作業ファイルが消える: $name", ! file_exists( "$dir/$name" ) );
}
foreach ( $legacy as $name ) {
	tnbu_check( "旧形式の名前がなくなる: $name", ! file_exists( "$dir/$name" ) );
}

$renamed = tnbu_test_find( $dir, '/^tnbutest-\d{8}-\d{6}-(?:db|files)(?:-auto)?-[0-9a-f]{16}(?:\.sql\.zip|\.zip|\.sql)$/' );
tnbu_check( 'トークン付きの名前が旧形式の5つ＋新形式の1つ', 6 === count( $renamed ), implode( ',', $renamed ) );
tnbu_check( '新形式の名前はそのまま', file_exists( "$dir/$modern" ) );
tnbu_check( '対象外のファイルはそのまま', file_exists( "$dir/$other" ) );

$db_zip = tnbu_test_find( $dir, '/^tnbutest-20200101-000000-db-[0-9a-f]{16}\.sql\.zip$/' );
tnbu_check( 'DBのZIPは1つだけリネームされる', 1 === count( $db_zip ), implode( ',', $db_zip ) );
tnbu_check( 'リネーム後も更新日時が変わらない', 1 === count( $db_zip ) && filemtime( "$dir/{$db_zip[0]}" ) === $past );
$auto_zip = tnbu_test_find( $dir, '/^tnbutest-20200101-000000-db-auto-[0-9a-f]{16}\.sql\.zip$/' );
tnbu_check( '自動バックアップは-db-auto-を保ってリネームされる', 1 === count( $auto_zip ), implode( ',', $auto_zip ) );

// 2回目は何もしない（バージョンが記録済み）
$before = scandir( $dir );
TNBU_Storage::maybe_migrate();
tnbu_check( '2回目は名前が変わらない', $before === scandir( $dir ) );

// 後始末
foreach ( scandir( $dir ) as $name ) {
	if ( 0 === strpos( $name, 'tnbutest-' ) || $name === $other ) {
		unlink( "$dir/$name" );
	}
}

tnbu_finish();

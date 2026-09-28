<?php
/**
 * ZIP内の名前（シンボリックリンクを解決する前の位置で付ける）
 *
 * wp-contentの外を指すリンクを対象にしても、ZIP内の名前はwp-contentから見たリンクの位置になることを確かめる。
 * 解決後のパスから名前を作ると、長さだけで切られて名前が壊れ、同じ名前になったファイルはZIPの中で上書きされる。
 * require-symlinked-content-dir.phpを先に読むと、WP_CONTENT_DIRもシンボリックリンクを含むパスになる。
 * require-uploads-const.phpを先に読むと、アップロード先そのものがwp-contentの外へのシンボリックリンクになる
 */
require_once __DIR__ . '/lib.php';

$uploads = untrailingslashit( wp_get_upload_dir()['basedir'] );
if ( wp_normalize_path( $uploads ) !== wp_normalize_path( WP_CONTENT_DIR . '/uploads' ) ) {
	$label = 'アップロード先を変えた構成: ';
} elseif ( wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) !== wp_normalize_path( WP_CONTENT_DIR ) ) {
	$label = 'シンボリックリンク経由: ';
} else {
	$label = '通常: ';
}

$ext     = '/tmp/tnbutest-ext'; // wp-contentの外に置くリンク先
$link    = $uploads . '/tnbutest-link'; // $extへのリンク
$real    = $uploads . '/tnbutest-real'; // 中に$extのファイルへのリンクを置く
$file    = $uploads . '/tnbutest-file-link.txt'; // $extのファイルへのリンク（ファイルそのものを選ぶ）

/**
 * 検証用のファイルとリンクを消す（前回の検証が途中で止まって残したものも）
 *
 * @param string $ext  リンク先のフォルダー
 * @param string $link $extへのリンク
 * @param string $real リンクを中に置くフォルダー
 * @param string $file $extのファイルへのリンク
 */
function tnbu_test_zip_names_clean( $ext, $link, $real, $file ) {
	foreach ( array( $link, $file, "$real/inner-file.txt", "$real/a.txt", "$ext/sub/world.txt", "$ext/hello.txt" ) as $f ) {
		if ( is_link( $f ) || is_file( $f ) ) {
			unlink( $f );
		}
	}
	foreach ( array( $real, "$ext/sub", $ext ) as $d ) {
		if ( is_dir( $d ) && ! is_link( $d ) ) {
			rmdir( $d );
		}
	}
}

tnbu_test_zip_names_clean( $ext, $link, $real, $file );
wp_mkdir_p( "$ext/sub" );
file_put_contents( "$ext/hello.txt", 'hello' );
file_put_contents( "$ext/sub/world.txt", 'world' );
symlink( $ext, $link );
wp_mkdir_p( $real );
file_put_contents( "$real/a.txt", 'a' );
symlink( "$ext/hello.txt", "$real/inner-file.txt" );
symlink( "$ext/hello.txt", $file );

$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-link', 'uploads/tnbutest-real', 'uploads/tnbutest-file-link.txt' ) );
tnbu_check( "{$label}ファイルバックアップが成功する", ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );

$names = array();
$hello = null;
$inner = null;
$zip   = new ZipArchive();
if ( ! is_wp_error( $result ) && true === $zip->open( $result ) ) {
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$names[] = $zip->getNameIndex( $i );
	}
	$hello = $zip->getFromName( 'uploads/tnbutest-link/hello.txt' );
	$inner = $zip->getFromName( 'uploads/tnbutest-real/inner-file.txt' );
	$zip->close();
}
sort( $names );
$detail = implode( ', ', $names );

tnbu_check(
	"{$label}wp-contentの外を指すリンクの中身は、リンクの位置の名前で入る",
	in_array( 'uploads/tnbutest-link/hello.txt', $names, true ) && in_array( 'uploads/tnbutest-link/sub/world.txt', $names, true ),
	$detail
);
tnbu_check( "{$label}フォルダーの中にある外へのファイルリンクも、リンクの位置の名前で入る", in_array( 'uploads/tnbutest-real/inner-file.txt', $names, true ), $detail );
tnbu_check( "{$label}選んだファイルが外へのリンクでも、リンクの位置の名前で入る", in_array( 'uploads/tnbutest-file-link.txt', $names, true ), $detail );
tnbu_check( "{$label}中身はリンク先のファイル", 'hello' === $hello && 'hello' === $inner );
tnbu_check( "{$label}リンクでないファイルの名前は変わらない", in_array( 'uploads/tnbutest-real/a.txt', $names, true ), $detail );
tnbu_check(
	"{$label}ZIPには検証用の5件だけが入る（名前が重なって消えない）",
	array( 'uploads/tnbutest-file-link.txt', 'uploads/tnbutest-link/hello.txt', 'uploads/tnbutest-link/sub/world.txt', 'uploads/tnbutest-real/a.txt', 'uploads/tnbutest-real/inner-file.txt' ) === $names,
	$detail
);

// 後始末
if ( ! is_wp_error( $result ) ) {
	unlink( $result );
}
tnbu_test_zip_names_clean( $ext, $link, $real, $file );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

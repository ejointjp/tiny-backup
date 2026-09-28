<?php
/**
 * 読めないフォルダーに当たったとき（www-dataで実行する）
 *
 * 選んだフォルダーの中の読めないフォルダー、読めないフォルダーへのリンク、読めないフォルダーそのものを選んだ場合の3つで、
 * 例外で止まらずに残りをバックアップし、飛ばしたフォルダーをエラーログに残すことを確かめる。
 * ログもなくZIPから抜けていたもの（壊れたリンク、途中を辿れないリンク先、読めないファイル、選んだ項目そのものが
 * ない・壊れたリンク）も、エラーログに残すことを確かめる。
 * 名前付きパイプなど通常のファイルでないものは、読まずに飛ばしてエラーログに残す（読みに行くとバックアップが止まる）。
 * rootは読み取り権限のないフォルダーも読めてしまうので、verify.shはこのケースをwww-dataで実行する。
 * アップロード先はホストのフォルダーをマウントしていて権限が効かないため、実体はコンテナ内の/tmpに作り、
 * アップロード先からのリンクで選ぶ
 */
require_once __DIR__ . '/lib.php';

$uploads    = untrailingslashit( wp_get_upload_dir()['basedir'] );
$root       = '/tmp/tnbutest-dlu-root'; // 選ぶフォルダーの実体
$locked     = "$root/locked"; // 選んだフォルダーの中の読めないフォルダー
$locked_ext = '/tmp/tnbutest-dlu-locked-ext'; // 読めない外のフォルダー（$root/locked-linkから指す）
$closed     = '/tmp/tnbutest-dlu-closed'; // 読めないフォルダーそのものを選ぶ
$noexec     = '/tmp/tnbutest-dlu-noexec'; // 通れない（xのない）フォルダー。中へのリンクは途中を辿れない
$nowhere    = '/tmp/tnbutest-dlu-nowhere'; // 存在しないリンク先
$pick       = "$uploads/tnbutest-dlu"; // $rootへのリンク
$pick_close = "$uploads/tnbutest-dlu-closed"; // $closedへのリンク
$pick_gone  = "$uploads/tnbutest-dlu-missing"; // 選んだが存在しない項目
$pick_break = "$uploads/tnbutest-dlu-broken"; // 選んだが壊れたリンク
$secret     = '/tmp/tnbutest-dlu-secret.txt'; // 読めないファイルそのものを選ぶ
$pick_file  = "$uploads/tnbutest-dlu-secret.txt"; // $secretへのリンク
$pipe       = '/tmp/tnbutest-dlu-pipe'; // 名前付きパイプそのものを選ぶ
$pick_pipe  = "$uploads/tnbutest-dlu-pipe"; // $pipeへのリンク
$log        = '/tmp/tnbutest-dlu-error.log';

/**
 * 検証用のファイル・フォルダー・リンクを消す（前回の検証が途中で止まって残したものも）
 *
 * @param string[] $paths 消すパス
 */
function tnbu_test_dir_links_unreadable_clean( array $paths ) {
	foreach ( $paths as $path ) {
		// 名前付きパイプはis_file()もis_dir()もfalseなので、ディレクトリでなければ消す
		if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
			unlink( $path );
			continue;
		}
		if ( ! is_dir( $path ) ) {
			continue;
		}
		chmod( $path, 0755 );
		foreach ( scandir( $path ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				tnbu_test_dir_links_unreadable_clean( array( "$path/$name" ) );
			}
		}
		rmdir( $path );
	}
}

$cleanup = array( $pick, $pick_close, $pick_break, $pick_file, $pick_pipe, $root, $locked_ext, $closed, $noexec, $secret, $pipe, $log );
tnbu_test_dir_links_unreadable_clean( $cleanup );

wp_mkdir_p( $locked );
file_put_contents( "$root/a.txt", 'a' );
file_put_contents( "$locked/x.txt", 'x' );
wp_mkdir_p( $locked_ext );
file_put_contents( "$locked_ext/y.txt", 'y' );
wp_mkdir_p( $closed );
file_put_contents( "$closed/z.txt", 'z' );
wp_mkdir_p( "$noexec/inner" );
file_put_contents( "$noexec/inner/n.txt", 'n' );
file_put_contents( "$root/secret.txt", 's' );
file_put_contents( $secret, 's' );
posix_mkfifo( "$root/pipe", 0644 );
posix_mkfifo( $pipe, 0644 );
symlink( $locked_ext, "$root/locked-link" );
symlink( $nowhere, "$root/broken" );
symlink( "$noexec/inner", "$root/noexec-link" );
symlink( $root, $pick );
symlink( $closed, $pick_close );
symlink( $nowhere, $pick_break );
symlink( $secret, $pick_file );
symlink( $pipe, $pick_pipe );
chmod( $locked, 0 );
chmod( $locked_ext, 0 );
chmod( $closed, 0 );
chmod( $noexec, 0600 );
chmod( "$root/secret.txt", 0 );
chmod( $secret, 0 );
// 作るときに解決したパスがrealpath()のキャッシュに残り、通れなくなった後も解決できてしまうので消す
clearstatcache( true );

$ready = ! is_readable( $locked ) && ! is_readable( $locked_ext ) && ! is_readable( $closed )
	&& ! is_readable( "$root/secret.txt" ) && ! is_readable( $secret ) && false === realpath( "$root/noexec-link" )
	&& 'fifo' === filetype( "$root/pipe" ) && 'fifo' === filetype( $pipe );
tnbu_check( '前提: 読めないフォルダー・ファイル、辿れないリンク、名前付きパイプを作れた（rootで実行すると権限が効かない）', $ready );
if ( ! $ready ) {
	tnbu_test_dir_links_unreadable_clean( $cleanup );
	tnbu_finish();
}

// 飛ばしたフォルダーの記録を読むため、エラーログの出力先をファイルにする
ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

$error = '';
try {
	$result = TNBU_File_Backup::perform_files_backup_selected(
		array( 'uploads/tnbutest-dlu', 'uploads/tnbutest-dlu-closed', 'uploads/tnbutest-dlu-missing', 'uploads/tnbutest-dlu-broken', 'uploads/tnbutest-dlu-secret.txt', 'uploads/tnbutest-dlu-pipe' )
	);
	if ( is_wp_error( $result ) ) {
		$error = $result->get_error_message();
	}
} catch ( Throwable $e ) {
	$result = null;
	$error  = get_class( $e ) . ': ' . $e->getMessage();
}
tnbu_check( '読めないフォルダーがあっても、例外で止まらずにバックアップが成功する', '' === $error, $error );

$names = array();
$zip   = new ZipArchive();
if ( is_string( $result ) && true === $zip->open( $result ) ) {
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$names[] = $zip->getNameIndex( $i );
	}
	$zip->close();
	unlink( $result );
}
sort( $names );
tnbu_check( '読めるファイルはすべて入る', array( 'uploads/tnbutest-dlu/a.txt' ) === $names, implode( ', ', $names ) );

/**
 * ログにパスが出ているか（$root/lockedが$root/locked-linkの一部に当たらないよう、パスの切れ目まで見る）
 *
 * @param string $logged ログの中身
 * @param string $path   探すパス
 * @return bool
 */
function tnbu_test_logged( $logged, $path ) {
	return 1 === preg_match( '#' . preg_quote( $path, '#' ) . '(?![\w.-])#', $logged );
}

$logged = is_file( $log ) ? (string) file_get_contents( $log ) : '';
tnbu_check( '選んだフォルダーの中の読めないフォルダーをログに残す', tnbu_test_logged( $logged, $locked ), $logged );
tnbu_check( '読めないフォルダーへのリンクをログに残す', tnbu_test_logged( $logged, "$root/locked-link" ), $logged );
tnbu_check(
	'読めないフォルダーそのものを選んだときもログに残す',
	tnbu_test_logged( $logged, $closed ) || tnbu_test_logged( $logged, $pick_close ),
	$logged
);
tnbu_check( '壊れたリンク（リンク先がない）をログに残す', tnbu_test_logged( $logged, "$root/broken" ), $logged );
tnbu_check( '途中を辿れないリンク先（通れないフォルダーの中を指す）をログに残す', tnbu_test_logged( $logged, "$root/noexec-link" ), $logged );
tnbu_check( '読めないファイルをログに残す', tnbu_test_logged( $logged, "$root/secret.txt" ), $logged );
tnbu_check( '選んだ項目そのものがないときもログに残す', tnbu_test_logged( $logged, $pick_gone ), $logged );
tnbu_check( '選んだ項目が壊れたリンクのときもログに残す', tnbu_test_logged( $logged, $pick_break ), $logged );
tnbu_check(
	'選んだ項目そのものが読めないファイルのときもログに残す',
	tnbu_test_logged( $logged, $secret ) || tnbu_test_logged( $logged, $pick_file ),
	$logged
);
tnbu_check( '選んだフォルダーの中の名前付きパイプは、読まずに飛ばしてログに残す', tnbu_test_logged( $logged, "$root/pipe" ), $logged );
tnbu_check(
	'選んだ項目そのものが名前付きパイプのときも、読まずに飛ばしてログに残す',
	tnbu_test_logged( $logged, $pipe ) || tnbu_test_logged( $logged, $pick_pipe ),
	$logged
);

// 後始末
tnbu_test_dir_links_unreadable_clean( $cleanup );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

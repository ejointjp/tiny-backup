<?php
/**
 * ZIPに追加した後、書き出す前にファイルが消えたとき（バックアップ中にキャッシュが掃除されたなど）
 *
 * ZipArchiveは閉じるときに初めてファイルを読むので、追加した後で消えたファイルが1つでもあると閉じるのに失敗し、
 * バックアップ全体が失敗していた。消えたファイルを除いてZIPを仕上げ、除いたファイルをログに残すことを確かめる。
 * 1. 追加し終えてから閉じるまでに消える: 進捗の最後の「2/2」を保存するときに1つ消す
 * 2. 閉じている最中に開けなくなる: 消える瞬間は狙えないので、閉じるときだけ開けないファイルを権限で作る。
 *    is_readable()が使うaccess()は実ユーザーIDで、ZipArchiveがファイルを開くときは実効ユーザーIDで判定されるため、
 *    rootのまま実効ユーザーIDだけwww-dataにすると、www-dataが開けないファイルもis_readable()はtrueを返す
 * rootで実行する（verify.shのrun_case）。権限が効くよう、実体はコンテナ内の/tmpに作り、アップロード先からリンクで選ぶ
 */
require_once __DIR__ . '/lib.php';

$uploads  = untrailingslashit( wp_get_upload_dir()['basedir'] );
$root     = '/tmp/tnbutest-zv-root'; // 選ぶフォルダーの実体
$pick     = "$uploads/tnbutest-zv"; // $rootへのリンク
$log      = '/tmp/tnbutest-zv-error.log';
$www_data = 33;

/**
 * 検証用のファイル・フォルダー・リンクを消す（前回の検証が途中で止まって残したものも）
 *
 * @param string[] $paths 消すパス
 */
function tnbu_test_zip_vanished_clean( array $paths ) {
	foreach ( $paths as $path ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			continue;
		}
		if ( ! is_dir( $path ) ) {
			continue;
		}
		foreach ( scandir( $path ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				tnbu_test_zip_vanished_clean( array( "$path/$name" ) );
			}
		}
		rmdir( $path );
	}
}

/**
 * uploads/tnbutest-zvをバックアップし、ZIP内の名前（並べ替え済み）とエラーを返す。ZIPは消す
 *
 * @param int $euid バックアップするときの実効ユーザーID
 * @return array{error: string, names: string[]}
 */
function tnbu_test_zip_vanished_backup( $euid ) {
	$out = array(
		'error' => '',
		'names' => array(),
	);
	posix_seteuid( $euid );
	try {
		$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-zv' ) );
	} catch ( Throwable $e ) {
		$result       = null;
		$out['error'] = get_class( $e ) . ': ' . $e->getMessage();
	}
	posix_seteuid( 0 );
	if ( is_wp_error( $result ) ) {
		$out['error'] = $result->get_error_code() . ': ' . $result->get_error_message();
	}
	$zip = new ZipArchive();
	if ( is_string( $result ) && true === $zip->open( $result ) ) {
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$out['names'][] = $zip->getNameIndex( $i );
		}
		$zip->close();
		unlink( $result );
	}
	sort( $out['names'] );
	return $out;
}

/**
 * ログにパスが出ているか（パスの切れ目まで見る）
 *
 * @param string $log  ログファイル
 * @param string $path 探すパス
 * @return bool
 */
function tnbu_test_zip_vanished_logged( $log, $path ) {
	$logged = is_file( $log ) ? (string) file_get_contents( $log ) : '';
	return 1 === preg_match( '#' . preg_quote( $path, '#' ) . '(?![\w.-])#', $logged );
}

$cleanup = array( $pick, $root, $log );
tnbu_test_zip_vanished_clean( $cleanup );

// 飛ばしたファイルの記録を読むため、エラーログの出力先をファイルにする。www-dataでも書けるようにしておく
touch( $log );
chmod( $log, 0666 );
ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

// 1. 追加し終えてから閉じるまでに消える
wp_mkdir_p( $root );
file_put_contents( "$root/a.txt", 'a' );
file_put_contents( "$root/b.txt", 'b' );
symlink( $root, $pick );
$deleted = false;
$hook    = 'set_transient_tnbu_progress_' . get_current_user_id();
$vanish  = function ( $value ) use ( $root, &$deleted ) {
	// 「ファイルを圧縮中: 2/2」のように、追加した件数が全体に達したら（すべて追加し終えたら）a.txtを消す
	if ( ! $deleted && preg_match( '#(\d+)/(\d+)#', (string) $value['message'], $m ) && $m[1] === $m[2] ) {
		unlink( "$root/a.txt" );
		$deleted = true;
	}
};
add_action( $hook, $vanish );
$r = tnbu_test_zip_vanished_backup( 0 );
remove_action( $hook, $vanish );
tnbu_check( '前提: ZIPへ追加し終えてから閉じるまでにファイルを消せた', $deleted );
tnbu_check( '追加した後で消えたファイルがあっても、バックアップが成功する', '' === $r['error'], $r['error'] );
tnbu_check( '消えたファイルを除いて、残りのファイルは入る', array( 'uploads/tnbutest-zv/b.txt' ) === $r['names'], implode( ', ', $r['names'] ) );
tnbu_check( '消えたファイルをログに残す', tnbu_test_zip_vanished_logged( $log, "$root/a.txt" ) );
tnbu_check(
	'閉じる前に外すので、書き出しに失敗して全体を圧縮し直すことはない',
	false === strpos( (string) file_get_contents( $log ), 'could not write the ZIP file' ),
	(string) file_get_contents( $log )
);

// 2. 閉じている最中に開けなくなる（作り直す）
file_put_contents( "$root/a.txt", 'a' );
file_put_contents( "$root/c.txt", 'c' );
chmod( "$root/c.txt", 0 );
posix_seteuid( $www_data );
$handle = @fopen( "$root/c.txt", 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
$ready  = is_readable( "$root/c.txt" ) && false === $handle;
if ( $handle ) {
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
}
posix_seteuid( 0 );
tnbu_check( '前提: 読めると判定されるのに開けないファイルを作れた（rootで実行する）', $ready );
if ( $ready ) {
	$r = tnbu_test_zip_vanished_backup( $www_data );
	tnbu_check( '閉じている最中に開けなくなったファイルがあっても、作り直してバックアップが成功する', '' === $r['error'], $r['error'] );
	tnbu_check(
		'開けなかったファイルを除いて、残りのファイルは入る',
		array( 'uploads/tnbutest-zv/a.txt', 'uploads/tnbutest-zv/b.txt' ) === $r['names'],
		implode( ', ', $r['names'] )
	);
	tnbu_check( '開けなかったファイルをログに残す', tnbu_test_zip_vanished_logged( $log, "$root/c.txt" ) );
}

// 後始末
tnbu_test_zip_vanished_clean( $cleanup );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

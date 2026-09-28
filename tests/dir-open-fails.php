<?php
/**
 * 読めると確かめた直後にフォルダーを開けなくなったとき（バックアップ中にフォルダーが消えた、権限が変わった）
 *
 * フォルダーは読めるか確かめてから中へ入る。その間に消されると開くときに失敗し、RecursiveDirectoryIteratorの
 * 例外でバックアップ全体が止まっていた。消える瞬間は狙って作れないので、同じ「確かめると読めるのに開けない」状態を
 * 権限で作る。is_readable()が使うaccess()は実ユーザーIDで、フォルダーを開くときは実効ユーザーIDで判定されるため、
 * rootのまま実効ユーザーIDだけwww-dataにすると、www-dataが開けないフォルダーもis_readable()はtrueを返す。
 * rootで実行する（verify.shのrun_case）。権限が効くよう、実体はコンテナ内の/tmpに作り、アップロード先からリンクで選ぶ
 */
require_once __DIR__ . '/lib.php';

$uploads     = untrailingslashit( wp_get_upload_dir()['basedir'] );
$root        = '/tmp/tnbutest-dof-root'; // 選ぶフォルダーの実体
$locked      = "$root/locked"; // 選んだフォルダーの中の、開けないフォルダー
$closed      = '/tmp/tnbutest-dof-closed'; // 開けないフォルダーそのものを選ぶ
$pick        = "$uploads/tnbutest-dof"; // $rootへのリンク
$pick_closed = "$uploads/tnbutest-dof-closed"; // $closedへのリンク
$log         = '/tmp/tnbutest-dof-error.log';
$www_data    = 33;

/**
 * 検証用のファイル・フォルダー・リンクを消す（前回の検証が途中で止まって残したものも）
 *
 * @param string[] $paths 消すパス
 */
function tnbu_test_dir_open_fails_clean( array $paths ) {
	foreach ( $paths as $path ) {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			continue;
		}
		if ( ! is_dir( $path ) ) {
			continue;
		}
		chmod( $path, 0755 );
		foreach ( scandir( $path ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				tnbu_test_dir_open_fails_clean( array( "$path/$name" ) );
			}
		}
		rmdir( $path );
	}
}

/**
 * 実効ユーザーIDだけwww-dataにしてバックアップし、ZIP内の名前（並べ替え済み）とエラーを返す。ZIPは消す
 *
 * @param string[] $items    選ぶ項目
 * @param int      $www_data www-dataのユーザーID
 * @return array{error: string, names: string[]}
 */
function tnbu_test_dir_open_fails_backup( array $items, $www_data ) {
	$out = array(
		'error' => '',
		'names' => array(),
	);
	posix_seteuid( $www_data );
	try {
		$result = TNBU_File_Backup::perform_files_backup_selected( $items );
	} catch ( Throwable $e ) {
		$result       = null;
		$out['error'] = get_class( $e ) . ': ' . $e->getMessage();
	}
	posix_seteuid( 0 );
	if ( is_wp_error( $result ) ) {
		$out['error'] = $result->get_error_message();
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
function tnbu_test_dir_open_fails_logged( $log, $path ) {
	$logged = is_file( $log ) ? (string) file_get_contents( $log ) : '';
	return 1 === preg_match( '#' . preg_quote( $path, '#' ) . '(?![\w.-])#', $logged );
}

$cleanup = array( $pick, $pick_closed, $root, $closed, $log );
tnbu_test_dir_open_fails_clean( $cleanup );

wp_mkdir_p( $locked );
file_put_contents( "$root/a.txt", 'a' );
file_put_contents( "$locked/x.txt", 'x' );
wp_mkdir_p( $closed );
file_put_contents( "$closed/z.txt", 'z' );
symlink( $root, $pick );
symlink( $closed, $pick_closed );
chmod( $locked, 0 );
chmod( $closed, 0 );

// 前提: 実効ユーザーIDをwww-dataにすると、is_readable()はtrueなのにフォルダーを開けない
$ready = 0 === posix_geteuid();
if ( $ready ) {
	posix_seteuid( $www_data );
	$handle = @opendir( $locked ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$ready  = is_readable( $locked ) && is_readable( $closed ) && false === $handle;
	if ( $handle ) {
		closedir( $handle );
	}
	posix_seteuid( 0 );
}
tnbu_check( '前提: 読めると判定されるのに開けないフォルダーを作れた（rootで実行する）', $ready );
if ( ! $ready ) {
	tnbu_test_dir_open_fails_clean( $cleanup );
	tnbu_finish();
}

// 飛ばしたフォルダーの記録を読むため、エラーログの出力先をファイルにする
ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

// 1. 選んだフォルダーの中のフォルダーを開けない
$r = tnbu_test_dir_open_fails_backup( array( 'uploads/tnbutest-dof' ), $www_data );
tnbu_check( '中のフォルダーを開けなくても、例外で止まらずにバックアップが成功する', '' === $r['error'], $r['error'] );
tnbu_check( '中のフォルダーを開けなくても、残りのファイルは入る', array( 'uploads/tnbutest-dof/a.txt' ) === $r['names'], implode( ', ', $r['names'] ) );
tnbu_check( '開けなかった中のフォルダーをログに残す', tnbu_test_dir_open_fails_logged( $log, $locked ) );

// 2. 選んだフォルダーそのものを開けない（ほかに選んだファイルはバックアップする）
$r = tnbu_test_dir_open_fails_backup( array( 'uploads/tnbutest-dof-closed', 'uploads/tnbutest-dof/a.txt' ), $www_data );
tnbu_check( '選んだフォルダーを開けなくても、例外で止まらずにバックアップが成功する', '' === $r['error'], $r['error'] );
tnbu_check( '選んだフォルダーを開けなくても、ほかに選んだファイルは入る', array( 'uploads/tnbutest-dof/a.txt' ) === $r['names'], implode( ', ', $r['names'] ) );
tnbu_check(
	'開けなかった選んだフォルダーをログに残す',
	tnbu_test_dir_open_fails_logged( $log, $closed ) || tnbu_test_dir_open_fails_logged( $log, $pick_closed )
);

// 後始末
tnbu_test_dir_open_fails_clean( $cleanup );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

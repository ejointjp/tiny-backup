<?php
/**
 * 見つけてからZIPに追加するまでの間に、ファイルが消えた・読めなくなったとき（www-dataで実行する）
 *
 * フォルダーを走査してファイルを集め、あとから名前の順にまとめてZIPに追加する。その間に消えたり読めなくなったり
 * したファイルは、何も記録されずにZIPから抜けていた。抜けたファイルをエラーログに残すことを確かめる。
 * 進捗はZIPへの追加100件ごとに保存されるので、101件のうち100件を追加し終えた時点で、まだ追加していない最後の
 * ファイルを消す（読めなくする）。読めなくする場合は権限を使うので、verify.shはこのケースをwww-dataで実行する。
 * 権限が効くよう、実体はコンテナ内の/tmpに作り、アップロード先からリンクで選ぶ
 */
require_once __DIR__ . '/lib.php';

$uploads = untrailingslashit( wp_get_upload_dir()['basedir'] );
$root    = '/tmp/tnbutest-zva-root'; // 選ぶフォルダーの実体
$pick    = "$uploads/tnbutest-zva"; // $rootへのリンク
$log     = '/tmp/tnbutest-zva-error.log';
$last    = "$root/f101.txt"; // 名前の順で最後に追加されるファイル

/**
 * 検証用のファイル・フォルダー・リンクを消す（前回の検証が途中で止まって残したものも）
 *
 * @param string[] $paths 消すパス
 */
function tnbu_test_zva_clean( array $paths ) {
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
				tnbu_test_zva_clean( array( "$path/$name" ) );
			}
		}
		rmdir( $path );
	}
}

/**
 * uploads/tnbutest-zvaをバックアップする。101件のうち100件をZIPに追加し終えた時点で$changeを1回だけ呼ぶ
 *
 * @param callable $change  まだ追加していない最後のファイルを変える処理
 * @param bool     $changed $changeを呼んだらtrueにする
 * @return array{error: string, names: string[]} ZIP内の名前（並べ替え済み）とエラー。ZIPは消す
 */
function tnbu_test_zva_backup( callable $change, &$changed ) {
	$out  = array(
		'error' => '',
		'names' => array(),
	);
	$hook = 'set_transient_tnbu_progress_' . get_current_user_id();
	$fire = function ( $value ) use ( $change, &$changed ) {
		// 「ファイルを圧縮中: 100/101」を保存するのは、100件目を追加した直後で、101件目を追加する前
		if ( ! $changed && preg_match( '#(\d+)/(\d+)#', (string) $value['message'], $m ) && '100' === $m[1] && '101' === $m[2] ) {
			$change();
			$changed = true;
		}
	};
	add_action( $hook, $fire );
	$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-zva' ) );
	remove_action( $hook, $fire );
	if ( is_wp_error( $result ) ) {
		$out['error'] = $result->get_error_code() . ': ' . $result->get_error_message();
		return $out;
	}
	$zip = new ZipArchive();
	if ( true === $zip->open( $result ) ) {
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$out['names'][] = $zip->getNameIndex( $i );
		}
		$zip->close();
	}
	unlink( $result );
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
function tnbu_test_zva_logged( $log, $path ) {
	$logged = is_file( $log ) ? (string) file_get_contents( $log ) : '';
	return 1 === preg_match( '#' . preg_quote( $path, '#' ) . '(?![\w.-])#', $logged );
}

$cleanup = array( $pick, $root, $log );
tnbu_test_zva_clean( $cleanup );

wp_mkdir_p( $root );
for ( $i = 1; $i <= 101; $i++ ) {
	file_put_contents( sprintf( '%s/f%03d.txt', $root, $i ), (string) $i );
}
symlink( $root, $pick );
// 101件を走査し終えてから追加が始まるよう、1回にまとめる件数を101件より多くしておく
add_filter(
	'tnbu_file_batch_size',
	function () {
		return 1000;
	}
);
ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

// 1. 追加する前に消える
$changed = false;
$r       = tnbu_test_zva_backup(
	function () use ( $last ) {
		unlink( $last );
	},
	$changed
);
tnbu_check( '前提: 見つけた後、ZIPに追加する前にファイルを消せた', $changed );
tnbu_check( '追加する前に消えたファイルがあっても、バックアップが成功する', '' === $r['error'], $r['error'] );
tnbu_check( '消えたファイルを除く100件が入る', 100 === count( $r['names'] ) && ! in_array( 'uploads/tnbutest-zva/f101.txt', $r['names'], true ), count( $r['names'] ) . '件' );
tnbu_check( '追加する前に消えたファイルをログに残す', tnbu_test_zva_logged( $log, $last ) );

// 2. 追加する前に読めなくなる
file_put_contents( $log, '' );
file_put_contents( $last, '101' );
$changed = false;
$r       = tnbu_test_zva_backup(
	function () use ( $last ) {
		chmod( $last, 0 );
	},
	$changed
);
tnbu_check( '前提: 見つけた後、ZIPに追加する前にファイルを読めなくできた（rootでは権限が効かない）', $changed && ! is_readable( $last ) );
tnbu_check( '追加する前に読めなくなったファイルがあっても、バックアップが成功する', '' === $r['error'], $r['error'] );
tnbu_check( '読めなくなったファイルを除く100件が入る', 100 === count( $r['names'] ) && ! in_array( 'uploads/tnbutest-zva/f101.txt', $r['names'], true ), count( $r['names'] ) . '件' );
tnbu_check( '追加する前に読めなくなったファイルをログに残す', tnbu_test_zva_logged( $log, $last ) );

// 後始末
tnbu_test_zva_clean( $cleanup );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

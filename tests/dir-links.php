<?php
/**
 * 選んだフォルダーの中にあるディレクトリへのシンボリックリンク
 *
 * リンクは辿り、中身をリンクの位置の名前でZIPに入れる。同じ実体は1回だけ入れ、循環するリンクでは止まる。
 * ケースごとに作って消すので、ほかのケースのリンクが混ざって結果が変わることはない。
 * 読めないフォルダーの扱いはdir-links-unreadable.php（www-dataで実行する）で確かめる。
 * require-symlinked-content-dir.phpやrequire-uploads-const.phpを先に読むと、
 * WP_CONTENT_DIRやアップロード先そのものがシンボリックリンクを含むパスになる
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

$sel  = $uploads . '/tnbutest-dl'; // 選ぶフォルダー（uploads/tnbutest-dl）
$ext  = '/tmp/tnbutest-dl-ext'; // wp-contentの外に置くリンク先
$ext2 = '/tmp/tnbutest-dl-ext2';

/**
 * 検証用のファイル・フォルダー・リンクを消す。リンクは辿らず、リンクそのものを消す
 *
 * @param string $path 消すパス
 */
function tnbu_test_dir_links_remove( $path ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) as $name ) {
		if ( '.' !== $name && '..' !== $name ) {
			tnbu_test_dir_links_remove( "$path/$name" );
		}
	}
	rmdir( $path );
}

/**
 * 検証用のファイルとリンクを作る（途中のフォルダーも作る）
 *
 * @param array $files パス => 中身
 * @param array $links リンクのパス => リンク先
 */
function tnbu_test_dir_links_make( array $files, array $links ) {
	foreach ( $files as $path => $content ) {
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $content );
	}
	foreach ( $links as $path => $target ) {
		wp_mkdir_p( dirname( $path ) );
		symlink( $target, $path );
	}
}

/**
 * uploads/tnbutest-dlをバックアップし、ZIP内の名前（並べ替え済み）と中身を返す。ZIPは消す
 *
 * @return array{error: string, names: string[], contents: array<string, string>}
 */
function tnbu_test_dir_links_backup() {
	$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-dl' ) );
	$out    = array(
		'error'    => is_wp_error( $result ) ? $result->get_error_message() : '',
		'names'    => array(),
		'contents' => array(),
	);
	if ( is_wp_error( $result ) ) {
		return $out;
	}
	$zip = new ZipArchive();
	if ( true === $zip->open( $result ) ) {
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name                     = $zip->getNameIndex( $i );
			$out['names'][]           = $name;
			$out['contents'][ $name ] = $zip->getFromIndex( $i );
		}
		$zip->close();
	}
	unlink( $result );
	sort( $out['names'] );
	return $out;
}

/**
 * 前回の検証が途中で止まって残したものも含めて片付ける
 *
 * @param string[] $paths 消すパス
 */
function tnbu_test_dir_links_clean( array $paths ) {
	foreach ( $paths as $path ) {
		tnbu_test_dir_links_remove( $path );
	}
	delete_transient( 'tnbu_progress_' . get_current_user_id() );
}

$cleanup = array( $sel, $ext, $ext2 );
tnbu_test_dir_links_clean( $cleanup );

// 1. 外のディレクトリへのリンク: 中身がリンクの位置の名前で入る
tnbu_test_dir_links_make(
	array(
		"$sel/a.txt"      => 'a',
		"$ext/b.txt"      => 'b',
		"$ext/deep/c.txt" => 'c',
	),
	array( "$sel/ext-link" => $ext )
);
$r = tnbu_test_dir_links_backup();
tnbu_check( "{$label}外へのリンク: バックアップが成功する", '' === $r['error'], $r['error'] );
tnbu_check(
	"{$label}外へのリンク: 中身がリンクの位置の名前で入る",
	array( 'uploads/tnbutest-dl/a.txt', 'uploads/tnbutest-dl/ext-link/b.txt', 'uploads/tnbutest-dl/ext-link/deep/c.txt' ) === $r['names'],
	implode( ', ', $r['names'] )
);
tnbu_check( "{$label}外へのリンク: 中身はリンク先のファイル", 'b' === ( $r['contents']['uploads/tnbutest-dl/ext-link/b.txt'] ?? null ) );
tnbu_test_dir_links_clean( $cleanup );

// 2. 選んだフォルダー自身を指すリンク（self -> .）: 循環せず、実体の位置に1回だけ入る
tnbu_test_dir_links_make(
	array(
		"$sel/a.txt"     => 'a',
		"$sel/sub/s.txt" => 's',
	),
	array( "$sel/self" => '.' )
);
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}自分を指すリンク: 循環せず、実体の位置に1回だけ入る",
	'' === $r['error'] && array( 'uploads/tnbutest-dl/a.txt', 'uploads/tnbutest-dl/sub/s.txt' ) === $r['names'],
	$r['error'] . implode( ', ', array_slice( $r['names'], 0, 5 ) ) . ( count( $r['names'] ) > 5 ? ' …(' . count( $r['names'] ) . '件)' : '' )
);
tnbu_test_dir_links_clean( $cleanup );

// 3. 選んだフォルダーの親を指すリンク（up -> ..）: 選んでいないuploadsの残りを取り込まない
tnbu_test_dir_links_make( array( "$sel/a.txt" => 'a' ), array( "$sel/up" => '..' ) );
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}親を指すリンク: 辿らず、選んだフォルダーの中身だけが入る",
	'' === $r['error'] && array( 'uploads/tnbutest-dl/a.txt' ) === $r['names'],
	$r['error'] . implode( ', ', array_slice( $r['names'], 0, 5 ) ) . ( count( $r['names'] ) > 5 ? ' …(' . count( $r['names'] ) . '件)' : '' )
);
tnbu_test_dir_links_clean( $cleanup );

// 4. 同じ外のフォルダーを指すリンクが2本: 中身は1回だけ入る
tnbu_test_dir_links_make(
	array( "$ext/x.txt" => 'x' ),
	array(
		"$sel/dup1" => $ext,
		"$sel/dup2" => $ext,
	)
);
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}同じ先を指す2本のリンク: 中身は片方の位置に1回だけ入る",
	'' === $r['error'] && ( array( 'uploads/tnbutest-dl/dup1/x.txt' ) === $r['names'] || array( 'uploads/tnbutest-dl/dup2/x.txt' ) === $r['names'] ),
	$r['error'] . implode( ', ', $r['names'] )
);
tnbu_test_dir_links_clean( $cleanup );

// 5. 外の2つのフォルダーが互いを指す（ext/loop -> ext2, ext2/back -> ext）: 循環せず、それぞれ1回だけ入る
tnbu_test_dir_links_make(
	array(
		"$ext/e.txt"  => 'e',
		"$ext2/f.txt" => 'f',
	),
	array(
		"$sel/out"   => $ext,
		"$ext/loop"  => $ext2,
		"$ext2/back" => $ext,
	)
);
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}外で輪になるリンク: 循環せず、それぞれ1回だけ入る",
	'' === $r['error'] && array( 'uploads/tnbutest-dl/out/e.txt', 'uploads/tnbutest-dl/out/loop/f.txt' ) === $r['names'],
	$r['error'] . implode( ', ', array_slice( $r['names'], 0, 5 ) ) . ( count( $r['names'] ) > 5 ? ' …(' . count( $r['names'] ) . '件)' : '' )
);
tnbu_test_dir_links_clean( $cleanup );

// 6. 外のフォルダーの中のフォルダーを、別のリンクも指す（ext-link -> ext, sub-link -> ext/sub）: 中身は1回だけ入る
tnbu_test_dir_links_make(
	array( "$ext/sub/s.txt" => 's' ),
	array(
		"$sel/ext-link" => $ext,
		"$sel/sub-link" => "$ext/sub",
	)
);
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}リンクの先の中を別のリンクも指す: 中身は片方の位置に1回だけ入る",
	'' === $r['error'] && ( array( 'uploads/tnbutest-dl/ext-link/sub/s.txt' ) === $r['names'] || array( 'uploads/tnbutest-dl/sub-link/s.txt' ) === $r['names'] ),
	$r['error'] . implode( ', ', $r['names'] )
);
tnbu_test_dir_links_clean( $cleanup );

// 7. 選んだフォルダーの中を指すリンク（aaa -> zzz）: 実体の位置にだけ入り、リンクの位置には入らない
tnbu_test_dir_links_make( array( "$sel/zzz/z.txt" => 'z' ), array( "$sel/aaa" => 'zzz' ) );
$r = tnbu_test_dir_links_backup();
tnbu_check(
	"{$label}選んだフォルダーの中を指すリンク: 実体の位置にだけ入る",
	'' === $r['error'] && array( 'uploads/tnbutest-dl/zzz/z.txt' ) === $r['names'],
	$r['error'] . implode( ', ', $r['names'] )
);
tnbu_test_dir_links_clean( $cleanup );

tnbu_finish();

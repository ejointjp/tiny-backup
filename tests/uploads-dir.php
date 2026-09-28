<?php
/**
 * アップロード先を変えたサイトのファイルバックアップ（require-uploads-const.phpを先に読む）
 *
 * UPLOADS定数でアップロード先（wp_upload_dir()のbasedir）をWP_CONTENT_DIR/uploadsから移し、
 * verify.shがそこをwp-contentの外へのシンボリックリンクにする。uploadsを選ぶと実際のアップロード先を
 * バックアップし、ZIP内の名前は既定の構成と同じuploads/から始まることを確かめる。
 * 1.2.0以前に保存されたuploads以外の項目（pluginsなど）は、今までどおりwp-contentからの位置で解決する
 */
require_once __DIR__ . '/lib.php';

$uploads = untrailingslashit( wp_get_upload_dir()['basedir'] );
$unused  = trailingslashit( WP_CONTENT_DIR ) . 'uploads'; // このサイトでは使われていない既定のアップロード先
$legacy  = trailingslashit( WP_CONTENT_DIR ) . 'tnbutest-legacy'; // 1.2.0以前に選べたwp-content直下の項目
$similar = trailingslashit( WP_CONTENT_DIR ) . 'uploads-tnbutest'; // 名前がuploadsで始まる、アップロード先ではない項目

$moved = wp_normalize_path( $uploads ) !== wp_normalize_path( $unused );
tnbu_check( '前提: アップロード先がWP_CONTENT_DIR/uploadsではない', $moved, $uploads );
tnbu_check(
	'前提: アップロード先はwp-contentの外へのシンボリックリンク',
	is_link( $uploads ) && 0 !== strpos( wp_normalize_path( (string) realpath( $uploads ) ), wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) . '/' ),
	(string) realpath( $uploads )
);
if ( ! $moved ) {
	// 既定のアップロード先に検証用のファイルを作ってしまうので、ここで止める
	tnbu_finish();
}

// 検証用のファイル
wp_mkdir_p( "$uploads/tnbutest-media" );
file_put_contents( "$uploads/tnbutest-media/photo.txt", 'photo' );
file_put_contents( "$uploads/tnbutest-top.txt", 'top' );
file_put_contents( "$unused/tnbutest-unused.txt", 'unused' );
wp_mkdir_p( $legacy );
file_put_contents( "$legacy/old.txt", 'old' );
wp_mkdir_p( $similar );
file_put_contents( "$similar/similar.txt", 'similar' );

$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads', 'tnbutest-legacy', 'uploads-tnbutest' ) );
tnbu_check( 'ファイルバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );

$names = array();
$photo = null;
$old   = null;
$zip   = new ZipArchive();
if ( ! is_wp_error( $result ) && true === $zip->open( $result ) ) {
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$names[] = $zip->getNameIndex( $i );
	}
	$photo = $zip->getFromName( 'uploads/tnbutest-media/photo.txt' );
	$old   = $zip->getFromName( 'tnbutest-legacy/old.txt' );
	$zip->close();
}
sort( $names );
$detail = implode( ', ', $names );

tnbu_check(
	'uploadsを選ぶと、実際のアップロード先のファイルがuploads/から始まる名前で入る',
	in_array( 'uploads/tnbutest-media/photo.txt', $names, true ) && in_array( 'uploads/tnbutest-top.txt', $names, true ),
	$detail
);
tnbu_check( '中身は実際のアップロード先のファイル', 'photo' === $photo );
tnbu_check( '使われていないWP_CONTENT_DIR/uploadsのファイルは入らない', ! in_array( 'uploads/tnbutest-unused.txt', $names, true ), $detail );
tnbu_check(
	'アップロード先の中にある既定の保存先は入らない',
	array() === preg_grep( '#^uploads/' . preg_quote( TNBU_Core::DEFAULT_DIR_SUFFIX, '#' ) . '/#', $names ),
	$detail
);
tnbu_check( '1.2.0以前に保存されたuploads以外の項目は、wp-contentからの位置で入る', in_array( 'tnbutest-legacy/old.txt', $names, true ) && 'old' === $old, $detail );
tnbu_check( 'uploadsで始まる別の項目（uploads-oldなど）は、アップロード先と取り違えない', in_array( 'uploads-tnbutest/similar.txt', $names, true ), $detail );
tnbu_check( 'ZIP内の名前はすべてuploads/か選んだ項目から始まる', array() === preg_grep( '#^(?:uploads|tnbutest-legacy|uploads-tnbutest)/#', $names, PREG_GREP_INVERT ), $detail );

// 後始末
if ( ! is_wp_error( $result ) ) {
	unlink( $result );
}
unlink( "$uploads/tnbutest-media/photo.txt" );
rmdir( "$uploads/tnbutest-media" );
unlink( "$uploads/tnbutest-top.txt" );
unlink( "$unused/tnbutest-unused.txt" );
unlink( "$legacy/old.txt" );
rmdir( $legacy );
unlink( "$similar/similar.txt" );
rmdir( $similar );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

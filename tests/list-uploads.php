<?php
/**
 * uploadsフォルダーの一覧（AJAX: tnbu_list_wpcontent）
 *
 * require-symlinked-content-dir.phpを先に読むと、WP_CONTENT_DIRがシンボリックリンクを含むパスになる。
 * uploadsやその親がシンボリックリンクのサーバーでも一覧を返せることを確かめる。
 * require-uploads-const.phpを先に読むと、アップロード先がWP_CONTENT_DIR/uploadsの外になる。
 * 実際のアップロード先（wp_upload_dir()のbasedir）の中身を返すことを確かめる
 */
require_once __DIR__ . '/lib.php';

// wp_send_json_*()でプロセスが終わらないよう、wp_die()を例外に置き換える
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter(
	'wp_die_ajax_handler',
	static function () {
		return static function () {
			throw new RuntimeException( 'wp_die' );
		};
	}
);

/**
 * 一覧のAJAXハンドラーを呼び、返したJSONを配列で受け取る
 *
 * @param string $path POSTするpath
 * @return array|null JSONでなければnull
 */
function tnbu_test_list( $path ) {
	$_POST = array(
		'nonce' => wp_create_nonce( 'tnbu_files_ops' ),
		'path'  => $path,
	);
	ob_start();
	try {
		TNBU_Ajax_Handler::ajax_list_wpcontent();
	} catch ( RuntimeException $e ) {
		// wp_send_json_*()がwp_die()で止めた
	}
	$_POST = array();
	return json_decode( ob_get_clean(), true );
}

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );

$uploads = untrailingslashit( wp_get_upload_dir()['basedir'] );
if ( wp_normalize_path( $uploads ) !== wp_normalize_path( WP_CONTENT_DIR . '/uploads' ) ) {
	$label = 'アップロード先を変えた構成: ';
} elseif ( wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) !== wp_normalize_path( WP_CONTENT_DIR ) ) {
	$label = 'シンボリックリンク経由: ';
} else {
	$label = '通常: ';
}

// 検証用の項目（フォルダーとファイル）。既定の保存先がまだないアップロード先でも、一覧から外すことを確かめられるよう作っておく
wp_mkdir_p( $uploads . '/tnbutest-list-dir' );
file_put_contents( $uploads . '/tnbutest-list-file.txt', 'hello' );
wp_mkdir_p( TNBU_Core::get_default_backup_dir() );

$res   = tnbu_test_list( '' );
$ok    = is_array( $res ) && true === $res['success'];
$items = $ok ? array_column( $res['data']['items'], null, 'name' ) : array();
tnbu_check( "{$label}一覧を返す", $ok, is_array( $res ) ? wp_json_encode( $res['data'] ) : 'JSONでない応答' );
tnbu_check(
	"{$label}フォルダーはdirで、relはuploads/から始まる",
	isset( $items['tnbutest-list-dir'] ) && 'dir' === $items['tnbutest-list-dir']['type'] && 'uploads/tnbutest-list-dir' === $items['tnbutest-list-dir']['rel']
);
tnbu_check( "{$label}ファイルはfile", isset( $items['tnbutest-list-file.txt'] ) && 'file' === $items['tnbutest-list-file.txt']['type'] );
tnbu_check( "{$label}既定の保存先は一覧に出さない", $ok && ! isset( $items[ TNBU_Core::DEFAULT_DIR_SUFFIX ] ) );

$res = tnbu_test_list( 'tnbutest-list-dir' );
tnbu_check( "{$label}下の階層は一覧にしない", is_array( $res ) && false === $res['success'] );

// 後始末
unlink( $uploads . '/tnbutest-list-file.txt' );
rmdir( $uploads . '/tnbutest-list-dir' );

tnbu_finish();

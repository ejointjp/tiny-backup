<?php
/**
 * マルチサイトの検証ケースの共通処理（ms-env.shが作る一時的なマルチサイトで使う）
 *
 * ハンドラーのwp_die()とwp_send_json_*()でプロセスが終わらないよう、wp_die()を例外に置き換える。
 * ハンドラーが途中でexitした（リダイレクトやダウンロードまで進んだ）ときは、NGを出して終了コード1で終える。
 * WP-CLIの中ではヘッダーが送信済みになり、wp_send_json_*()はステータスコードを付けないため、応答は本文で確かめる
 */
require_once __DIR__ . '/lib.php';

// wp_send_json_*()もwp_die()で終わるよう、AJAXとして扱う。WP-CLI自身のハンドラーより後に効かせる
add_filter( 'wp_doing_ajax', '__return_true' );
$tnbu_ms_thrower = static function () {
	return static function ( $message ) {
		throw new RuntimeException( is_string( $message ) ? $message : '' );
	};
};
add_filter( 'wp_die_ajax_handler', $tnbu_ms_thrower, PHP_INT_MAX );
add_filter( 'wp_die_handler', $tnbu_ms_thrower, PHP_INT_MAX );

$GLOBALS['tnbu_ms_done'] = false;
register_shutdown_function(
	static function () {
		if ( ! $GLOBALS['tnbu_ms_done'] ) {
			echo "NG 検証が最後まで進まなかった（ハンドラーが途中でexitした）\n";
			exit( 1 );
		}
	}
);

/**
 * 検証を終える（tnbu_finish()の代わりに呼ぶ）
 */
function tnbu_ms_finish() {
	$GLOBALS['tnbu_ms_done'] = true;
	tnbu_finish();
}

/**
 * 検証用のユーザーのIDを取得する
 *
 * @param string $login ユーザー名
 * @return int ユーザーID（いなければ0）
 */
function tnbu_ms_user( $login ) {
	$user = get_user_by( 'login', $login );
	return $user ? (int) $user->ID : 0;
}

/**
 * ハンドラーを呼び、応答を受け取る
 *
 * @param callable $handler 呼ぶハンドラー
 * @param array    $post    $_POSTに入れる値
 * @param array    $get     $_GETに入れる値
 * @return array 'json'（JSONの応答。JSONでなければnull）、'die'（wp_die()のメッセージ。呼ばれなければnull）、'output'（出力）
 */
function tnbu_ms_call( $handler, $post = array(), $get = array() ) {
	$_POST    = $post;
	$_GET     = $get;
	$_REQUEST = array_merge( $get, $post );
	$die      = null;
	ob_start();
	try {
		call_user_func( $handler );
	} catch ( RuntimeException $e ) {
		$die = $e->getMessage();
	}
	$output   = (string) ob_get_clean();
	$_POST    = array();
	$_GET     = array();
	$_REQUEST = array();
	return array(
		'json'   => json_decode( $output, true ),
		'die'    => $die,
		'output' => $output,
	);
}

/**
 * JSONのエラー応答のメッセージ
 *
 * @param array $res tnbu_ms_call()の戻り値
 * @return string|null エラー応答でなければnull
 */
function tnbu_ms_error_message( $res ) {
	if ( ! is_array( $res['json'] ) || false !== ( $res['json']['success'] ?? null ) ) {
		return null;
	}
	return isset( $res['json']['data']['message'] ) ? (string) $res['json']['data']['message'] : '';
}

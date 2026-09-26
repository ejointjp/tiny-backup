<?php
/**
 * 検証スクリプト共通の判定ヘルパー
 *
 * wp eval-file から読み込む。OK / NG を1行ずつ出力し、tnbu_finish() で NG があれば終了コード 1 を返す。
 */

$GLOBALS['tnbu_test_fail'] = 0;

/**
 * 判定結果を1行出力する
 *
 * @param string $label  何を確かめたか
 * @param bool   $ok     成否
 * @param string $detail 失敗時に添える情報
 */
function tnbu_check( $label, $ok, $detail = '' ) {
	if ( ! $ok ) {
		++$GLOBALS['tnbu_test_fail'];
	}
	printf( "%s %s%s\n", $ok ? 'OK ' : 'NG ', $label, ( ! $ok && '' !== $detail ) ? " ({$detail})" : '' );
}

/**
 * NG があれば終了コード 1 で終える
 */
function tnbu_finish() {
	if ( $GLOBALS['tnbu_test_fail'] > 0 ) {
		exit( 1 );
	}
}

/**
 * 前回の検証が途中で止まって残した検証用ファイル（tnbutest- / other-tool-dump）を消す
 * 本物のバックアップ（DB 名で始まる）には触らない
 *
 * @param string $dir 保存先
 */
function tnbu_test_clean_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $name ) {
		if ( 0 === strpos( $name, 'tnbutest-' ) || 0 === strpos( $name, 'other-tool-dump' ) ) {
			unlink( "$dir/$name" );
		}
	}
}

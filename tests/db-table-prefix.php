<?php
/**
 * DBのダンプの対象（テーブル接頭辞で始まるテーブルだけ）
 *
 * 同じDBにある接頭辞の違うテーブル（別のWordPressや他のアプリ）はダンプに入れない。
 * 入れると、そのデータを渡してしまううえ、ダンプはテーブルごとにDROP TABLE IF EXISTSを含むため、
 * 復元したときに同居するテーブルを古い内容で上書きしてしまう
 */
require_once __DIR__ . '/lib.php';

global $wpdb;
$other = 'tnbutest_other'; // 接頭辞の違うテーブル

$wpdb->query( "DROP TABLE IF EXISTS `{$other}`" ); // 前回の検証が途中で止まった残り
$wpdb->query( "CREATE TABLE `{$other}` ( id INT NOT NULL PRIMARY KEY, secret VARCHAR(32) NOT NULL )" );
$wpdb->query( "INSERT INTO `{$other}` VALUES ( 1, 'tnbutest-secret' )" );
tnbu_check( '前提: 接頭辞の違うテーブルが同じDBにある', $other === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $other ) ) );
tnbu_check( '前提: 検証用のテーブルは接頭辞で始まらない', 0 !== strpos( $other, $wpdb->base_prefix ) );

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( 'DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );

$sql = '';
$zip = new ZipArchive();
if ( ! is_wp_error( $result ) && true === $zip->open( $result ) ) {
	$sql = (string) $zip->getFromIndex( 0 );
	$zip->close();
}
preg_match_all( '/^CREATE TABLE `([^`]+)`/m', $sql, $m );
$tables  = $m[1];
$foreign = array_values(
	array_filter(
		$tables,
		static function ( $table ) use ( $wpdb ) {
			return 0 !== strpos( $table, $wpdb->base_prefix );
		}
	)
);
tnbu_check( '接頭辞の付いたテーブルが入る', in_array( $wpdb->options, $tables, true ), implode( ', ', $tables ) );
tnbu_check( 'ダンプのテーブルはすべて接頭辞で始まる', array() === $foreign, implode( ', ', $foreign ) );
tnbu_check( '接頭辞の違うテーブルの中身は入らない', false === strpos( $sql, 'tnbutest-secret' ) );

// 後始末
if ( ! is_wp_error( $result ) ) {
	unlink( $result );
}
$wpdb->query( "DROP TABLE IF EXISTS `{$other}`" );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

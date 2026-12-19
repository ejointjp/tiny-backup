<?php
/**
 * DBの値の往復（1/2）: 検証用のテーブルを作り、プラグインのDBバックアップで書き出してから、テーブルを消す
 */
require_once __DIR__ . '/db-values-lib.php';

global $wpdb;
foreach ( array( TNBU_VAL_SQL, TNBU_VAL_SNAPSHOT ) as $file ) {
	if ( file_exists( $file ) ) {
		unlink( $file ); // 前回の検証が途中で止まった残り
	}
}
tnbu_val_drop();

$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' ); // 親より先に子のテーブルを作るため
$snapshot = array();
foreach ( tnbu_val_tables() as $name => $table ) {
	$table_name  = TNBU_VAL_PREFIX . $name;
	$definitions = array( 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY' );
	foreach ( $table['columns'] as $column => $type ) {
		$definitions[] = "{$column} {$type} NULL";
	}
	if ( isset( $table['constraint'] ) ) {
		$definitions[] = $table['constraint'];
	}
	$wpdb->query( "CREATE TABLE `{$table_name}` ( " . implode( ', ', $definitions ) . ' ) DEFAULT CHARSET=utf8mb4' );
	$columns = implode( ', ', array_keys( $table['columns'] ) );
	foreach ( $table['rows'] as $values ) {
		$wpdb->query( "INSERT INTO `{$table_name}` ( {$columns} ) VALUES ( " . implode( ', ', $values ) . ' )' );
	}
	if ( '9zeroid' === $name ) {
		$wpdb->query( "UPDATE `{$table_name}` SET id = 0 WHERE id = 1" );
	}
	$snapshot[ $name ] = tnbu_val_read( $name );
	tnbu_check( "前提: {$name}に全部の行が入る", count( $table['rows'] ) === count( $snapshot[ $name ] ), $wpdb->last_error );
}
$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );

$wrong = array();
$index = 0;
foreach ( tnbu_val_strings() as $label => $value ) {
	$hex = null === $value ? null : bin2hex( $value );
	if ( array_fill( 0, 4, $hex ) !== array_slice( array_values( $snapshot['4strings'][ $index ] ?? array() ), 1 ) ) {
		$wrong[] = $label;
	}
	++$index;
}
tnbu_check( '前提: 文字列の列に、書いたとおりのバイト列が入る', array() === $wrong, implode( ', ', $wrong ) );

// 検証用のテーブルだけを書き出す
$base_prefix       = $wpdb->base_prefix;
$wpdb->base_prefix = TNBU_VAL_PREFIX;
$result            = TNBU_Database_Backup::perform_backup();
$wpdb->base_prefix = $base_prefix;
tnbu_check( 'DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );

$sql = '';
$zip = new ZipArchive();
if ( ! is_wp_error( $result ) && true === $zip->open( $result ) ) {
	$sql = (string) $zip->getFromIndex( 0 );
	$zip->close();
	unlink( $result );
}

// 取り込むと開発サイトのテーブルを上書きしてしまうSQLは、渡さない
preg_match_all( '/^(?:DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `([^`]+)`/m', $sql, $m );
$dumped = array_values( array_unique( $m[1] ) );
$wanted = array_map(
	static function ( $name ) {
		return TNBU_VAL_PREFIX . $name;
	},
	array_keys( tnbu_val_tables() )
);
$safe   = $wanted === $dumped;
tnbu_check( '検証用のテーブルだけを書き出す', $safe, implode( ', ', $dumped ) );
if ( $safe ) {
	file_put_contents( TNBU_VAL_SQL, $sql );
	file_put_contents( TNBU_VAL_SNAPSHOT, json_encode( $snapshot ) );
}

tnbu_val_drop();
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();

<?php
/**
 * DBの値の往復（2/2）: 取り込んだテーブルの値が、書き出す前とバイト単位で同じことを確かめ、後始末をする
 */
require_once __DIR__ . '/db-values-lib.php';

$snapshot = file_exists( TNBU_VAL_SNAPSHOT ) ? json_decode( file_get_contents( TNBU_VAL_SNAPSHOT ), true ) : null;
tnbu_check( '前提: 書き出す前の値がある', is_array( $snapshot ) );

foreach ( tnbu_val_tables() as $name => $table ) {
	$actual = tnbu_val_read( $name );
	foreach ( array_keys( $table['rows'] ) as $index => $label ) {
		$expected = $snapshot[ $name ][ $index ] ?? array( 'id' => null );
		$diff     = tnbu_val_diff( $expected, $actual[ $index ] ?? array() );
		tnbu_check( "{$name}: {$label}", '' === $diff, $diff );
	}
}

// 後始末
tnbu_val_drop();
foreach ( array( TNBU_VAL_SQL, TNBU_VAL_SNAPSHOT ) as $file ) {
	if ( file_exists( $file ) ) {
		unlink( $file );
	}
}

tnbu_finish();

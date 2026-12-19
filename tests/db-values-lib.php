<?php
/**
 * DBの値の往復（書き出す→取り込む→比べる）の検証の共通処理
 *
 * db-values-dump.phpがテーブルを作って書き出し、verify.shがmysqlクライアントで取り込み、db-values-check.phpが比べる。
 * 開発サイトのテーブルに触らないよう、接頭辞がtnbutestval_のテーブルだけを作り、それだけを書き出す。
 * wpdockerのwordpressユーザーにはDBを作る権限がないため、書き出したあとにテーブルを消し、空の状態へ取り込む
 */
require_once __DIR__ . '/lib.php';

const TNBU_VAL_PREFIX   = 'tnbutestval_';
const TNBU_VAL_SQL      = '/tmp/tnbutest-values.sql'; // verify.shと同じパスにすること
const TNBU_VAL_SNAPSHOT = '/tmp/tnbutest-values.json';

/**
 * 文字列の列に入れる値
 *
 * @return array ラベル => 値（バイト列。nullはNULL）
 */
function tnbu_val_strings() {
	return array(
		'指数に見える1e5'                        => '1e5',
		'0になる0e123456'                        => '0e123456',
		'末尾が0の小数1.10'                      => '1.10',
		'符号付きの+5'                           => '+5',
		'国番号付きの電話番号+819012345678'      => '+819012345678',
		'負の0（-0）'                            => '-0',
		'整数部のない.5'                         => '.5',
		'小数部のない5.'                         => '5.',
		'先頭が0の007'                           => '007',
		'先頭が0の小数00.5'                      => '00.5',
		'70桁の数字'                             => str_repeat( '1234567', 10 ),
		'前に空白のある数字'                     => ' 5',
		'後ろに空白のある数字'                   => '5 ',
		'タブと改行に挟まれた数字'               => "\t5\n",
		'整数42'                                 => '42',
		'負の整数-7'                             => '-7',
		'空文字'                                 => '',
		'NULL'                                   => null,
		'引用符'                                 => 'O\'Reilly "quoted" `back`',
		'末尾がバックスラッシュ'                 => 'C:\\temp\\',
		'バックスラッシュと引用符の並び'         => "\\' \\\\' \\n \\0",
		'引用符とコメントとセミコロンを含む改行' => "a'; -- b\n# c;\n/* d */;\n",
		'日本語と絵文字'                         => '日本語のテキスト🍱',
		'プレースホルダーに見える文字'           => '100% %s %d',
	);
}

/**
 * 作るテーブル。行の値はSQLのリテラルで書く
 *
 * @return array テーブル名（接頭辞なし） => 'columns'（列の定義）、'rows'（ラベル => 列の値）、'constraint'（制約。省略可）
 */
function tnbu_val_tables() {
	$string_columns = array(
		'v_varchar'   => 'VARCHAR(191)',
		'v_longtext'  => 'LONGTEXT',
		'v_varbinary' => 'VARBINARY(255)',
		'v_longblob'  => 'LONGBLOB',
	);

	$tables = array(
		'1numbers'  => array(
			'columns' => array(
				'v_tinyint'  => 'TINYINT(1)',
				'v_bigint'   => 'BIGINT',
				'v_unsigned' => 'BIGINT UNSIGNED',
				'v_zerofill' => 'INT(5) ZEROFILL',
				'v_decimal'  => 'DECIMAL(65,30)',
				'v_double'   => 'DOUBLE',
				'v_float'    => 'FLOAT',
			),
			'rows'    => array(
				'0'                => array( '0', '0', '0', '0', '0', '0', '0' ),
				'正の数'           => array( '1', '42', '42', '7', '1.10', '0.1', '3.14159' ),
				'負の数'           => array( '-1', '-5', '0', '7', '-1.10', '-0.1', '-3.5' ),
				'大きい数'         => array( '127', '9223372036854775807', '18446744073709551615', '99999', '12345678901234567890123456789012345.123456789012345678901234567891', '1.7976931348623157e308', '3.4e38' ),
				'小さい数'         => array( '-128', '-9223372036854775808', '0', '0', '-12345678901234567890123456789012345.123456789012345678901234567891', '-2.2250738585072014e-308', '-1.2e-38' ),
				'NULL（数値の列）' => array( 'NULL', 'NULL', 'NULL', 'NULL', 'NULL', 'NULL', 'NULL' ),
			),
		),
		// 49は'1'の文字コード。引用符で囲むと、数値ではなく文字のバイトとして入る
		'2bits'     => array(
			'columns' => array(
				'v_bit1'  => 'BIT(1)',
				'v_bit8'  => 'BIT(8)',
				'v_bit64' => 'BIT(64)',
			),
			'rows'    => array(
				'BITの0'           => array( "b'0'", "b'0'", "b'0'" ),
				'BITの1'           => array( "b'1'", "b'1'", "b'1'" ),
				'BITの49'          => array( "b'1'", "b'110001'", "b'110001'" ),
				'BITの最大値'      => array( "b'1'", "b'11111111'", "b'" . str_repeat( '1', 64 ) . "'" ),
				'NULL（BITの列）'  => array( 'NULL', 'NULL', 'NULL' ),
			),
		),
		// 選択肢が数字のENUMとSETは、引用符がないと選択肢の番号として扱われる
		'3types'    => array(
			'columns' => array(
				'v_enum'     => "ENUM('2','1','3')",
				'v_set'      => "SET('4','2','1')",
				'v_year'     => 'YEAR',
				'v_datetime' => 'DATETIME',
				'v_binary'   => 'BINARY(4)',
			),
			'rows'    => array(
				'数字の選択肢2'            => array( "'2'", "'4'", '2026', "'2026-12-19 01:02:03'", "'1e50'" ),
				'数字の選択肢1'            => array( "'1'", "'2,1'", '1970', "'1970-01-01 00:00:00'", "'0007'" ),
				'数字の選択肢3'            => array( "'3'", "'1'", '0', 'NULL', "'0e12'" ),
				'NULL（そのほかの型の列）' => array( 'NULL', 'NULL', 'NULL', 'NULL', 'NULL' ),
			),
		),
		'4strings'  => array(
			'columns' => $string_columns,
			'rows'    => array(),
		),
		'5json'     => array(
			'columns' => array( 'v_json' => 'JSON' ),
			'rows'    => array(
				'JSONの数値'               => array( "'123'" ),
				'JSONの文字列'             => array( "'\"1e5\"'" ),
				'JSONのオブジェクト'       => array( "'{\"a\": \"1.10\"}'" ),
			),
		),
		'6overflow' => array(
			'columns' => $string_columns,
			'rows'    => array( '桁あふれする指数に見える619e698223575' => array_fill( 0, 4, "'619e698223575'" ) ),
		),
		// mysqlクライアントは、生のNULバイトがあると止まり、生のCRLFをLFに変える
		'7crlf'     => array(
			'columns' => array(
				'v_longtext' => 'LONGTEXT',
				'v_longblob' => 'LONGBLOB',
			),
			'rows'    => array(
				'CRLFの改行'       => array_fill( 0, 2, '0x' . bin2hex( "a:1:{i:0;s:4:\"a\r\nb\";}" ) ),
				'CRだけの改行'     => array_fill( 0, 2, '0x' . bin2hex( "a\rb\r" ) ),
				'Ctrl-Z（0x1A）'   => array_fill( 0, 2, '0x' . bin2hex( "a\x1ab" ) ),
			),
		),
		'8bytes'    => array(
			'columns' => array(
				'v_longtext'  => 'LONGTEXT',
				'v_varbinary' => 'VARBINARY(255)',
				'v_longblob'  => 'LONGBLOB',
				'v_binary'    => 'BINARY(16)',
			),
			'rows'    => array(
				'NULバイトと引用符とバックスラッシュ' => array_merge( array_fill( 0, 3, '0x' . bin2hex( "\0'\0\\\0" . '0"' ) ), array( '0x00' ) ),
				'protectedのプロパティの直列化'       => array_merge( array_fill( 0, 3, '0x' . bin2hex( "O:1:\"A\":1:{s:4:\"\0*\0b\";i:1;}" ) ), array( '0x3030' ) ),
				'UTF-8として読めないバイト列'         => array( 'NULL', '0xFFFE80C3275C', '0xFFFE80C3275C', '0xFF00275C0D0A1A80FFFE80C3275C0A00' ),
				'0x00から0xFFまでの全バイト'          => array( 'NULL', 'NULL', '0x' . bin2hex( implode( '', array_map( 'chr', range( 0, 255 ) ) ) ), 'NULL' ),
			),
		),
		// 親より先に作られる、外部キーを持つテーブル
		'9child'    => array(
			'columns'    => array( 'v_parent' => 'INT' ),
			'rows'       => array( '外部キーで親を指す行' => array( '1' ) ),
			'constraint' => 'FOREIGN KEY ( v_parent ) REFERENCES `' . TNBU_VAL_PREFIX . '9parent` ( id )',
		),
		'9parent'   => array(
			'columns' => array( 'v_name' => 'VARCHAR(10)' ),
			'rows'    => array( '外部キーの親の行' => array( "'parent'" ) ),
		),
		// WordPressのcommentsやpostsと同じ既定値。strictモードではテーブルを作れない
		'9zerodate' => array(
			'columns' => array( 'v_datetime' => "DATETIME DEFAULT '0000-00-00 00:00:00'" ),
			'rows'    => array( '日時の0' => array( "'0000-00-00 00:00:00'" ) ),
		),
		// 1行目のidは、db-values-dump.phpが0にする。取り込むときに連番へ変わらないことを見る
		'9zeroid'   => array(
			'columns' => array( 'v_name' => 'VARCHAR(10)' ),
			'rows'    => array(
				'AUTO_INCREMENTの列の0' => array( "'zero'" ),
				'その次の行'            => array( "'next'" ),
			),
		),
	);

	foreach ( tnbu_val_strings() as $label => $value ) {
		$literal = null === $value ? 'NULL' : ( '' === $value ? "''" : '0x' . bin2hex( $value ) );
		$tables['4strings']['rows'][ $label ] = array_fill( 0, 4, $literal );
	}
	return $tables;
}

/**
 * 検証用のテーブルを消す
 */
function tnbu_val_drop() {
	global $wpdb;
	foreach ( array_keys( tnbu_val_tables() ) as $name ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . TNBU_VAL_PREFIX . $name . '`' );
	}
}

/**
 * テーブルの値を読む（バイト単位で比べられるよう、16進にして返す）
 *
 * @param string $name テーブル名（接頭辞なし）
 * @return array 行（idの順） => 列名 => 16進の値（NULLはnull）。テーブルがなければ空
 */
function tnbu_val_read( $name ) {
	global $wpdb;
	$table = TNBU_VAL_PREFIX . $name;
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		return array();
	}
	$rows = array();
	foreach ( $wpdb->get_results( "SELECT * FROM `{$table}` ORDER BY id", ARRAY_A ) as $row ) {
		$rows[] = array_map(
			static function ( $value ) {
				return null === $value ? null : bin2hex( (string) $value );
			},
			$row
		);
	}
	return $rows;
}

/**
 * 比べた結果の違いを、読める形で並べる
 *
 * @param array $expected 列名 => 16進の値
 * @param array $actual   列名 => 16進の値
 * @return string 違いがなければ空文字
 */
function tnbu_val_diff( $expected, $actual ) {
	$show = static function ( $hex ) {
		return null === $hex ? 'NULL' : json_encode( hex2bin( $hex ), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
	};
	if ( array() === $actual ) {
		return '行がない';
	}
	$diff = array();
	foreach ( $expected as $column => $hex ) {
		if ( $hex !== ( $actual[ $column ] ?? null ) ) {
			$diff[] = "{$column}: " . $show( $hex ) . ' → ' . $show( $actual[ $column ] ?? null );
		}
	}
	return implode( ', ', $diff );
}

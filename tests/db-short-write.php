<?php
/**
 * SQL の書き出し途中で空き容量が尽きた場合。実際のディスクは埋めない。
 */
require_once __DIR__ . '/lib.php';

class TNBU_Test_Short_Write {
	public $context;
	public static $written = 0;

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		return true;
	}

	public function stream_write( $data ) {
		$bytes          = min( strlen( $data ), 1024 - self::$written );
		self::$written += $bytes;
		return $bytes;
	}

	public function url_stat( $path, $flags ) {
		return array( 'size' => self::$written, 7 => self::$written );
	}
}

class TNBU_Test_Dump extends TNBU_Database_Backup {
	public static function run() {
		return parent::dump_database_with_php( 'tnbushort://dump.sql' );
	}
}

stream_wrapper_register( 'tnbushort', TNBU_Test_Short_Write::class );
$result = TNBU_Test_Dump::run();
stream_wrapper_unregister( 'tnbushort' );
tnbu_check( 'SQL は途中まで書き込まれた', 1024 === TNBU_Test_Short_Write::$written );
tnbu_check( '不完全な SQL を成功扱いしない', is_wp_error( $result ) && 'tnbu_phpdump_write' === $result->get_error_code() );
tnbu_finish();

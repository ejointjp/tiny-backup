<?php
/**
 * データベースバックアップクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * データベースのバックアップを実行するクラス
 *
 * mysqldump に頼らず PHP でダンプを生成し、設定された圧縮形式で
 * バックアップディレクトリへ保存する。
 */
class TNBU_Database_Backup {

	/**
	 * データベースのバックアップを実行する
	 * PHPによるダンプを実行し、指定された圧縮形式で保存する
	 *
	 * @return string|WP_Error 成功時はファイルパス、失敗時はWP_Error
	 */
	/**
	 * データベースのバックアップを実行する
	 *
	 * @param string|null $filename_template ファイル名テンプレート（null の場合はデフォルト）
	 * @return string|WP_Error 成功時はファイルパス、失敗時はWP_Error
	 */
	public static function perform_backup( $filename_template = null ) {
		global $wpdb;
		$abs_dir   = TNBU_Core::get_backup_dir();
		$dir_check = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $dir_check ) ) {
			return $dir_check;
		}

		if ( null === $filename_template ) {
			$filename_template = TNBU_Core::DEFAULT_DB_FILENAME_TEMPLATE;
		}
		$base_filename = TNBU_Utilities::replace_template_vars( $filename_template );
		// remove known extensions if user accidentally included them
		$base_filename = preg_replace( '/\.(sql\.gz|zip)$/i', '', $base_filename );
		$base_path     = trailingslashit( $abs_dir );
		$sql_path      = $base_path . $base_filename . '.sql';

		// export SQL via PHP dumper
		TNBU_Progress_Manager::set_progress( __( 'Starting database dump', 'tiny-backup' ), false, null );
		$php_dump = self::dump_database_with_php( $sql_path );
		if ( is_wp_error( $php_dump ) ) {
			// 途中まで書いた平文のSQLを保存先に残さない
			wp_delete_file( $sql_path );
			return $php_dump;
		}
		TNBU_Progress_Manager::set_progress( __( 'Database dump completed', 'tiny-backup' ), false, null );

		$final_path  = $sql_path;
		$compression = 'zip';
		if ( 'zip' === $compression ) {
			TNBU_Progress_Manager::set_progress( __( 'Starting ZIP compression', 'tiny-backup' ), false, null );
			if ( function_exists( 'ignore_user_abort' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
				@ignore_user_abort( true );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
				@set_time_limit( 0 );
			}
			if ( ! class_exists( 'ZipArchive' ) ) {
				wp_delete_file( $sql_path );
				return new WP_Error( 'tnbu_zip', __( 'The PHP Zip extension is not available on this server. Ask your hosting provider to enable it.', 'tiny-backup' ) );
			}
			$zip_path = $base_path . $base_filename . '.sql.zip';
			$tmp_path = $zip_path . '.part';
			$zip      = new ZipArchive();
			if ( true !== $zip->open( $tmp_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				wp_delete_file( $sql_path );
				return new WP_Error( 'tnbu_zip_open', __( 'Could not create the ZIP file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
			}
			$zip->addFile( $sql_path, basename( $sql_path ) );
			$zip->setCompressionIndex( 0, ZipArchive::CM_DEFLATE, TNBU_Core::get_zip_level() );
			$zip->close();
			wp_delete_file( $sql_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- wp_move_file() は存在しない。失敗しても警告は出さず戻り値で判定する
			if ( ! @rename( $tmp_path, $zip_path ) ) {
				wp_delete_file( $tmp_path );
				return new WP_Error( 'tnbu_zip_rename', __( 'Could not finish writing the ZIP file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
			}
			TNBU_Progress_Manager::set_progress( __( 'ZIP compression completed', 'tiny-backup' ), false, null );
			$final_path = $zip_path;
		}

		return $final_path;
	}

	/**
	 * PHPのみでデータベースをダンプする（mysqldumpが使えない環境向けフォールバック）
	 *
	 * @param string $sql_path 出力先SQLファイルパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	protected static function dump_database_with_php( $sql_path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- SQL ダンプを逐次書き出すため直接扱う。開けない場合は警告を出さず戻り値で判定する
		$handle = @fopen( $sql_path, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'tnbu_phpdump_open', __( 'Could not write the SQL file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		$result = self::write_dump( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- SQL ダンプを閉じる
		$closed = fclose( $handle );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result || ! $closed ) {
			return new WP_Error( 'tnbu_phpdump_write', __( 'Could not write the SQL file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		if ( ! file_exists( $sql_path ) || filesize( $sql_path ) === 0 ) {
			return new WP_Error( 'tnbu_phpdump_empty', __( 'The database export produced an empty file. Make sure the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		return true;
	}

	/**
	 * 空き容量が尽きると、途中まで書いたバイト数が返ることがある。
	 *
	 * @param resource $handle SQLファイル
	 * @param string   $sql    書き込む内容
	 * @return bool 全バイトを書き込めたか
	 */
	private static function write_sql( $handle, $sql ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- 書き込み失敗は戻り値で判定する
		return strlen( $sql ) === @fwrite( $handle, $sql );
	}

	/**
	 * SQLを順に書き出し、書き込めなければそこで止める。
	 *
	 * @param resource $handle SQLファイル
	 * @return bool|WP_Error 書き込みに失敗したらfalse、テーブルを取得できなければWP_Error
	 */
	private static function write_dump( $handle ) {
		global $wpdb;
		$site    = site_url();
		$header  = "-- Tiny Backup PHP dump\n";
		$header .= "-- Site: {$site}\n";
		$header .= '-- Generation Time: ' . current_time( 'Y-m-d H:i:s' ) . "\n";
		$header .= '-- Timezone: ' . get_option( 'timezone_string', 'UTC' ) . "\n\n";
		// 取り込む側の設定に左右されずに戻せるよう、接続の設定を先頭で決める。値は、この接続の文字コードのまま書き出している。
		// sql_modeはmysqldumpと同じ。strictモードではWordPressの日時の既定値（0000-00-00 00:00:00）でテーブルを作れず、
		// NO_AUTO_VALUE_ON_ZEROがないとidの0が連番に変わる。外部キーは、親のテーブルより先に子を作れるよう、確認を止める。
		// 末尾で元に戻すことはしない（分割して取り込む道具では、途中で接続が変わり、控えた値がなくなってエラーになるため）
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires the character set of the current connection
		$charset = $wpdb->get_var( 'SELECT @@character_set_client' );
		$header .= "SET NAMES {$charset};\n";
		$header .= "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n";
		$header .= "SET SESSION foreign_key_checks = 0;\n\n";
		if ( ! self::write_sql( $handle, $header ) ) {
			return false;
		}

		// テーブル接頭辞で始まるテーブルだけを対象にする。同じDBにある別のサイトやアプリのデータは渡さず、
		// 復元したときに上書きもしない。マルチサイトでは全サイトのテーブルと共有テーブルが入る。
		// strpos()ではなくLIKEで絞り、大文字と小文字の扱いをMySQL自身の比較（lower_case_table_names）に合わせる
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires direct queries
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) );
		if ( empty( $tables ) ) {
			return new WP_Error( 'tnbu_phpdump_tables', __( 'Could not get the list of database tables. Check the permissions of the database user, or ask your hosting provider.', 'tiny-backup' ) );
		}

		$total_tables  = count( $tables );
		$current_table = 0;

		foreach ( $tables as $table ) {
			++$current_table;
			/* translators: 1: table name, 2: current index, 3: total tables */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Processing table: %1$s (%2$d/%3$d)', 'tiny-backup' ), $table, $current_table, $total_tables ), false, null );

			// テーブル名を安全にクオート
			$table_quoted = '`' . str_replace( '`', '``', (string) $table ) . '`';

			// DROP + CREATE
			if ( ! self::write_sql( $handle, "\n--\n-- Table structure for table `{$table}`\n--\n\n" ) ) {
				return false;
			}
			if ( ! self::write_sql( $handle, "DROP TABLE IF EXISTS `{$table}`;\n" ) ) {
				return false;
			}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Database dump requires direct queries with table identifier
			$create = $wpdb->get_row( "SHOW CREATE TABLE {$table_quoted}", ARRAY_N );
			if ( ! empty( $create[1] ) ) {
				if ( ! self::write_sql( $handle, $create[1] . ";\n\n" ) ) {
					return false;
				}
			}

			// Data
			if ( ! self::write_sql( $handle, "--\n-- Dumping data for table `{$table}`\n--\n" ) ) {
				return false;
			}
			$batch_size = 500;
			$offset     = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Database dump requires direct queries with table identifier
			$column_types = wp_list_pluck( $wpdb->get_results( "SHOW COLUMNS FROM {$table_quoted}", ARRAY_A ), 'Type', 'Field' );
			if ( empty( $column_types ) ) {
				// カラムが取得できないテーブルはスキップ
				continue;
			}
			$columns     = array_keys( $column_types );
			$column_list = '`' . implode( '`, `', array_map( 'esc_sql', $columns ) ) . '`';

			// テーブルの行数を取得（プログレス計算用）
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Database dump requires direct queries with table identifier
			$total_rows     = $wpdb->get_var( "SELECT COUNT(*) FROM {$table_quoted}" );
			$processed_rows = 0;

			while ( true ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier is safely quoted, LIMIT/OFFSET are integers
				$sql_rows = $wpdb->prepare( "SELECT * FROM {$table_quoted} LIMIT %d OFFSET %d", $batch_size, $offset );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
				$rows = $wpdb->get_results( $sql_rows, ARRAY_A );
				if ( empty( $rows ) ) {
					break;
				}

				$values_sql_parts = array();
				foreach ( $rows as $row ) {
					$vals = array();
					foreach ( $columns as $col ) {
						$val    = array_key_exists( $col, $row ) ? $row[ $col ] : null;
						$vals[] = self::to_sql_literal( $val, $column_types[ $col ] );
					}
					$values_sql_parts[] = '(' . implode( ', ', $vals ) . ')';
				}
				$insert_sql = "INSERT INTO `{$table}` ({$column_list}) VALUES\n" . implode( ",\n", $values_sql_parts ) . ";\n";
				if ( ! self::write_sql( $handle, $insert_sql ) ) {
					return false;
				}
				$offset         += $batch_size;
				$processed_rows += count( $rows );

				// 行数ベースのプログレス更新（テーブル内の進捗）
				if ( $total_rows > 0 && 0 === $processed_rows % 1000 ) {
					/* translators: 1: table name, 2: processed rows, 3: total rows */
					TNBU_Progress_Manager::set_progress( sprintf( __( 'Processing table: %1$s (%2$d/%3$d rows)', 'tiny-backup' ), $table, $processed_rows, $total_rows ), false, null );
				}
			}
		}
		return true;
	}

	/**
	 * 値をSQLのリテラルにする
	 *
	 * 値の見た目ではなく列の型で決める。数字に見える文字列（1e5、+5など）を引用符なしで書くと、
	 * 取り込むときに別の値へ変わるか、桁あふれでエラーになる。数値の列は、引用符で囲んでも同じ値が入る。
	 * BITの列だけは、引用符で囲むと数値ではなく文字のバイトとして入るため、囲まない
	 *
	 * @param string|null $value       値
	 * @param string      $column_type SHOW COLUMNSで得た列の型（例: bigint(20) unsigned）
	 * @return string SQLのリテラル
	 */
	protected static function to_sql_literal( $value, $column_type ) {
		if ( is_null( $value ) ) {
			return 'NULL';
		}
		if ( 0 === stripos( $column_type, 'bit(' ) && ctype_digit( (string) $value ) ) {
			return (string) $value;
		}
		// バックスラッシュを最初に置き換える。mysqlクライアントは、生のNULバイトがあると取り込みを止め、
		// 生のCRLFをLFに変えるため、mysqldumpと同じ文字をエスケープする
		$search  = array( '\\', "\0", "\n", "\r", "\x1a", "'" );
		$replace = array( '\\\\', '\\0', '\\n', '\\r', '\\Z', "\\'" );
		return "'" . str_replace( $search, $replace, (string) $value ) . "'";
	}
}

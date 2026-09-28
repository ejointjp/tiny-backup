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
		global $wpdb;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- SQL ダンプを逐次書き出すため直接扱う。開けない場合は警告を出さず戻り値で判定する
		$handle = @fopen( $sql_path, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'tnbu_phpdump_open', __( 'Could not write the SQL file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		$site    = site_url();
		$header  = "-- Tiny Backup PHP dump\n";
		$header .= "-- Site: {$site}\n";
		$header .= '-- Generation Time: ' . current_time( 'Y-m-d H:i:s' ) . "\n";
		$header .= '-- Timezone: ' . get_option( 'timezone_string', 'UTC' ) . "\n\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
		fwrite( $handle, $header );

		// テーブル接頭辞で始まるテーブルだけを対象にする。同じDBにある別のサイトやアプリのデータは渡さず、
		// 復元したときに上書きもしない。マルチサイトでは全サイトのテーブルと共有テーブルが入る。
		// strpos()ではなくLIKEで絞り、大文字と小文字の扱いをMySQL自身の比較（lower_case_table_names）に合わせる
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires direct queries
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) );
		if ( empty( $tables ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Direct file writing for SQL dump
			fclose( $handle );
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
			fwrite( $handle, "\n--\n-- Table structure for table `{$table}`\n--\n\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
			fwrite( $handle, "DROP TABLE IF EXISTS `{$table}`;\n" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Database dump requires direct queries with table identifier
			$create = $wpdb->get_row( "SHOW CREATE TABLE {$table_quoted}", ARRAY_N );
			if ( ! empty( $create[1] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
				fwrite( $handle, $create[1] . ";\n\n" );
			}

			// Data
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
			fwrite( $handle, "--\n-- Dumping data for table `{$table}`\n--\n" );
			$batch_size = 500;
			$offset     = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Database dump requires direct queries with table identifier
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_quoted}", 0 );
			if ( empty( $columns ) ) {
				// カラムが取得できないテーブルはスキップ
				continue;
			}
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
						$val = array_key_exists( $col, $row ) ? $row[ $col ] : null;
						if ( is_null( $val ) ) {
							$vals[] = 'NULL';
						} elseif ( is_numeric( $val ) && ! preg_match( '/^0[0-9]+$/', (string) $val ) ) {
							$vals[] = (string) $val;
						} else {
							$vals[] = "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $val ) . "'";
						}
					}
					$values_sql_parts[] = '(' . implode( ', ', $vals ) . ')';
				}
				$insert_sql = "INSERT INTO `{$table}` ({$column_list}) VALUES\n" . implode( ",\n", $values_sql_parts ) . ";\n";
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
				fwrite( $handle, $insert_sql );
				$offset         += $batch_size;
				$processed_rows += count( $rows );

				// 行数ベースのプログレス更新（テーブル内の進捗）
				if ( $total_rows > 0 && 0 === $processed_rows % 1000 ) {
					/* translators: 1: table name, 2: processed rows, 3: total rows */
					TNBU_Progress_Manager::set_progress( sprintf( __( 'Processing table: %1$s (%2$d/%3$d rows)', 'tiny-backup' ), $table, $processed_rows, $total_rows ), false, null );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Direct file writing for SQL dump
		fclose( $handle );
		if ( ! file_exists( $sql_path ) || filesize( $sql_path ) === 0 ) {
			return new WP_Error( 'tnbu_phpdump_empty', __( 'The database export produced an empty file. Make sure the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		return true;
	}
}

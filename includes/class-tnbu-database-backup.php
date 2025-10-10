<?php
/**
 * データベースバックアップクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TNBU_Database_Backup {

	/**
	 * データベースのバックアップを実行する
	 * mysqldumpまたはPHPによるダンプを実行し、指定された圧縮形式で保存する
	 *
	 * @return string|WP_Error 成功時はファイルパス、失敗時はWP_Error
	 */
	public static function perform_backup() {
		global $wpdb;
		$opts      = wp_parse_args( get_option( TNBU_Core::OPTION_KEY, array() ), TNBU_Core::defaults() );
		$abs_dir   = trailingslashit( WP_CONTENT_DIR ) . ltrim( $opts['target_dir'], '/' );
		$dir_check = TNBU_Utilities::ensure_directory( $abs_dir );
		if ( is_wp_error( $dir_check ) ) {
			return $dir_check;
		}

		$base_filename = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_DB_FILENAME_TEMPLATE );
		// remove known extensions if user accidentally included them
		$base_filename = preg_replace( '/\.(sql\.gz|zip)$/i', '', $base_filename );
		$base_path     = trailingslashit( $abs_dir );
		$sql_path      = $base_path . $base_filename . '.sql';

		// 使用したダンプ方法を記録
		$dump_method = '';

		// 1) export SQL via mysqldump if available, fallback to PHP dumper
		TNBU_Progress_Manager::set_progress( __( 'Starting database dump', 'tiny-backup' ), false, null );
		$dump_result = self::dump_database_with_mysqldump( $sql_path );
		if ( is_wp_error( $dump_result ) ) {
			TNBU_Progress_Manager::set_progress( __( 'mysqldump failed, switching to PHP dump', 'tiny-backup' ), false, null );
			$php_dump = self::dump_database_with_php( $sql_path );
			if ( is_wp_error( $php_dump ) ) {
				return $dump_result; // mysqldumpのエラーを返す（詳細がわかりやすい）
			}
			$dump_method = 'PHPdump';
		} else {
			TNBU_Progress_Manager::set_progress( __( 'mysqldump completed', 'tiny-backup' ), false, null );
			$dump_method = 'mysqldump';
		}

		// ダンプ方法を一時的に保存（リダイレクト後に表示するため）
		set_transient( 'tnbu_last_dump_method', $dump_method, 300 ); // 5分間保存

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
				return new WP_Error( 'sbwp_zip', __( 'ZIP extension is not available', 'tiny-backup' ) );
			}
			$zip_path = $base_path . $base_filename . '.sql.zip';
			$tmp_path = $zip_path . '.part';
			$zip      = new ZipArchive();
			if ( true !== $zip->open( $tmp_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				wp_delete_file( $sql_path );
				return new WP_Error( 'sbwp_zip_open', __( 'Failed to create ZIP file', 'tiny-backup' ) );
			}
			$zip->addFile( $sql_path, basename( $sql_path ) );
			$zip->setCompressionIndex( 0, ZipArchive::CM_DEFLATE, TNBU_Core::get_zip_level() );
			$zip->close();
			wp_delete_file( $sql_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- wp_move_file() doesn't exist
			if ( ! @rename( $tmp_path, $zip_path ) ) {
				wp_delete_file( $tmp_path );
				return new WP_Error( 'sbwp_zip_rename', __( 'Failed to finalize ZIP file', 'tiny-backup' ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Direct file writing for SQL dump
		$handle = @fopen( $sql_path, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'sbwp_phpdump_open', __( 'Unable to write SQL file', 'tiny-backup' ) );
		}
		$site    = site_url();
		$header  = "-- Tiny Backup PHP dump\n";
		$header .= "-- Site: {$site}\n";
		$header .= '-- Generation Time: ' . current_time( 'Y-m-d H:i:s' ) . "\n";
		$header .= '-- Timezone: ' . get_option( 'timezone_string', 'UTC' ) . "\n\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Direct file writing for SQL dump
		fwrite( $handle, $header );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires direct queries
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		if ( empty( $tables ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Direct file writing for SQL dump
			fclose( $handle );
			return new WP_Error( 'sbwp_phpdump_tables', __( 'No tables found', 'tiny-backup' ) );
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
			return new WP_Error( 'sbwp_phpdump_empty', __( 'PHP dump failed (empty file)', 'tiny-backup' ) );
		}
		return true;
	}

	/**
	 * mysqldumpコマンドを使用してデータベースをダンプする
	 *
	 * @param string $sql_path 出力先SQLファイルパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	protected static function dump_database_with_mysqldump( $sql_path ) {
		// Validate exec availability
		if ( ! function_exists( 'escapeshellarg' ) || ! function_exists( 'exec' ) ) {
			return new WP_Error( 'sbwp_exec', __( 'Command execution is not allowed on this server', 'tiny-backup' ) );
		}
		// Build mysqldump command
		$db_host = defined( 'DB_HOST' ) ? DB_HOST : 'localhost';
		$db_name = defined( 'DB_NAME' ) ? DB_NAME : '';
		$db_user = defined( 'DB_USER' ) ? DB_USER : '';
		$db_pass = defined( 'DB_PASSWORD' ) ? DB_PASSWORD : '';

		$host = $db_host;
		$port = '';
		if ( strpos( $db_host, ':' ) !== false ) {
			list($host_part, $port_part) = explode( ':', $db_host, 2 );
			$host                        = $host_part;
			$port                        = $port_part;
		}

		$cmd     = 'mysqldump';
		$parts   = array();
		$parts[] = $cmd;
		$parts[] = '-h' . escapeshellarg( $host );
		if ( '' !== $port ) {
			$parts[] = '-P' . escapeshellarg( $port );
		}
		$parts[] = '-u' . escapeshellarg( $db_user );
		if ( '' !== $db_pass ) {
			$parts[] = '-p' . escapeshellarg( $db_pass );
		}
		$parts[] = '--single-transaction';
		$parts[] = '--quick';
		$parts[] = '--hex-blob';
		$maxpkt  = apply_filters( 'tnbu_dump_max_allowed_packet', TNBU_Core::DUMP_MAX_ALLOWED_PACKET );
		if ( is_string( $maxpkt ) && '' !== $maxpkt ) {
			$parts[] = '--max-allowed-packet=' . escapeshellarg( $maxpkt );
		}
		$parts[] = escapeshellarg( $db_name );

		// 標準エラー出力を一時ファイルにリダイレクト（SQLファイルに混入させないため）
		$stderr_file = tempnam( sys_get_temp_dir(), 'tnbu_mysqldump_err_' );
		$command     = implode( ' ', $parts ) . ' > ' . escapeshellarg( $sql_path ) . ' 2>' . escapeshellarg( $stderr_file );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- mysqldump command execution requires error suppression
		@exec( $command, $output, $code );

		// エラー出力を読み取り
		$stderr = '';
		if ( file_exists( $stderr_file ) ) {

			$stderr = file_get_contents( $stderr_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup temporary file
			@unlink( $stderr_file );
		}

		if ( 0 !== (int) $code || ! file_exists( $sql_path ) || 0 === filesize( $sql_path ) ) {
			$error_msg = '';
			if ( ! empty( $stderr ) ) {
				$error_msg = $stderr;
			} elseif ( ! empty( $output ) ) {
				$error_msg = implode( "\n", (array) $output );
			} else {
				$error_msg = __( 'Unknown error', 'tiny-backup' );
			}
			/* translators: %s: error output from mysqldump */
			return new WP_Error( 'sbwp_dump', sprintf( __( 'mysqldump failed: %s', 'tiny-backup' ), $error_msg ) );
		}
		return true;
	}
}

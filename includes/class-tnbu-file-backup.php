<?php
/**
 * ファイルバックアップクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TNBU_File_Backup {

	/**
	 * 指定されたファイル・フォルダをZIP圧縮してバックアップ
	 */
	public static function perform_files_backup_selected( array $items ) {
		$opts       = TNBU_Core::get_options();
		$backup_dir = trailingslashit( WP_CONTENT_DIR ) . ltrim( $opts['target_dir'], '/' );
		$ensure     = TNBU_Utilities::ensure_directory( $backup_dir );
		if ( is_wp_error( $ensure ) ) {
			return $ensure;
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
			@ignore_user_abort( true ); }

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
			@set_time_limit( 0 ); }
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'sbwp_zip', __( 'ZIP extension is not available', 'tiny-backup' ) );
		}
		$base     = trailingslashit( WP_CONTENT_DIR );
		$zip_tmpl = TNBU_Core::DEFAULT_FILES_FILENAME_TEMPLATE;
		$zip_base = TNBU_Utilities::replace_template_vars( strtr( $zip_tmpl, array( '{db}' => ( defined( 'DB_NAME' ) ? DB_NAME : 'wp' ) ) ) );
		$zip_path = trailingslashit( $backup_dir ) . $zip_base . '.zip';
		$tmp      = $zip_path . '.part';
		$zip      = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'sbwp_zip_open', __( 'Failed to create ZIP file', 'tiny-backup' ) );
		}
		$added_any  = false;
		$items      = array_values( array_unique( $items ) );
		$compressed = TNBU_Utilities::optimize_targets_by_parent( $items, $base );
		// CLI zip が使える場合は高速ルートを先に試す（成功時はここで完了）
		TNBU_Progress_Manager::set_progress( __( 'Trying CLI compression', 'tiny-backup' ), false, null );
		$cli_ok = self::try_zip_with_cli( $compressed, $zip_path );
		if ( true === $cli_ok ) {
			TNBU_Progress_Manager::set_progress( __( 'Files compression completed (CLI)', 'tiny-backup' ), true, null );
			return $zip_path;
		}
		TNBU_Progress_Manager::set_progress( __( 'CLI compression failed, falling back to PHP', 'tiny-backup' ), false, null );
		// ファイルをZIPに追加
		TNBU_Progress_Manager::set_progress( __( 'Starting file scan', 'tiny-backup' ), false, null );
		$file_count  = 0;
		$total_files = self::count_files_in_targets( $compressed, $base );
		/* translators: %d: number of files */
		TNBU_Progress_Manager::set_progress( sprintf( __( 'File scan completed: %d files', 'tiny-backup' ), $total_files ), false, null );

		self::iterate_files_in_targets(
			$compressed,
			$base,
			$backup_dir,
			function ( $abs_file ) use ( $zip, $base, &$added_any, &$file_count, $total_files ) {
				self::zip_add_single_file( $zip, $abs_file, $base, $added_any );
				$file_count++;
				if ( 0 === $file_count % 100 || $total_files === $file_count ) {
					/* translators: 1: processed file count, 2: total files */
					TNBU_Progress_Manager::set_progress( sprintf( __( 'Compressing files: %1$d/%2$d', 'tiny-backup' ), $file_count, $total_files ), false, null );
				}
			}
		);

		$zip->close();
		if ( ! $added_any ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'sbwp_files_empty', __( 'No files to add', 'tiny-backup' ) ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- wp_move_file() doesn't exist
		if ( ! @rename( $tmp, $zip_path ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'sbwp_zip_finalize', __( 'Failed to finalize ZIP file', 'tiny-backup' ) ); }

		TNBU_Progress_Manager::set_progress( __( 'Files compression completed', 'tiny-backup' ), true, null );
		return $zip_path;
	}

	/**
	 * ターゲット内のファイル数をカウントする
	 */
	private static function count_files_in_targets( array $targets, $base_root ) {
		$count           = 0;
		$real_base       = realpath( $base_root );
		$real_backup_dir = realpath( trailingslashit( WP_CONTENT_DIR ) . ltrim( TNBU_Core::get_options()['target_dir'], '/' ) );

		foreach ( $targets as $rel ) {
			$abs      = $base_root . $rel;
			$real_abs = realpath( $abs );
			if ( false === $real_abs ) {
				continue; }
			if ( $real_backup_dir && 0 === strpos( wp_normalize_path( $real_abs ), wp_normalize_path( $real_backup_dir ) ) ) {
				continue; }

			if ( is_file( $real_abs ) ) {
				if ( TNBU_Utilities::should_exclude_file( $real_abs, $real_base ) ) {
					continue; }
				if ( ! TNBU_Utilities::can_access_file( $real_abs ) ) {
					continue; }
				++$count;
			} elseif ( is_dir( $real_abs ) ) {
				if ( ! is_readable( $real_abs ) ) {
					continue; }
				$count += self::count_files_in_directory( $real_abs, $real_base );
			}
		}
		return $count;
	}

	/**
	 * ディレクトリ内のファイル数をカウントする
	 */
	private static function count_files_in_directory( $dir, $base_root ) {
		$count    = 0;
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);

		$visited_paths = array();
		foreach ( $iterator as $path => $info ) {
			$real_path = realpath( $path );
			if ( false === $real_path || is_dir( $real_path ) ) {
				continue; }
			if ( TNBU_Utilities::should_exclude_file( $real_path, $base_root ) ) {
				continue; }

			// シンボリックリンクの循環参照チェック
			if ( is_link( $path ) ) {
				if ( in_array( $real_path, $visited_paths, true ) ) {
					continue; }
				$visited_paths[] = $real_path;
			}

			if ( ! TNBU_Utilities::can_access_file( $real_path ) ) {
				continue; }
			++$count;
		}
		return $count;
	}

	/**
	 * 可能ならzipコマンドで高速にZIPを作成（fallbackはZipArchive）
	 * 選択された targets（wp-content 相対）をまとめてZIPする。
	 */
	private static function try_zip_with_cli( array $targets, $dest_zip_path ) {
		if ( ! function_exists( 'exec' ) ) {
			return false; }
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- CLI zip command availability check requires error suppression
		@exec( 'command -v zip 2>/dev/null', $out, $code );
		if ( 0 !== $code || empty( $out ) ) {
			return false; }
		$zip_bin     = trim( (string) $out[0] );
		$dir         = WP_CONTENT_DIR;
		$rel_targets = array();
		// 親優先最適化を適用
		$optimized_targets = TNBU_Utilities::optimize_targets_by_parent( $targets, $dir );

		foreach ( $optimized_targets as $rel ) {
			$rel = ltrim( (string) $rel, '/' );
			if ( '' === $rel ) {
				continue;
			}
			$full_path = $dir . '/' . $rel;
			if ( TNBU_Utilities::should_exclude_file( $full_path, $dir ) ) {
				continue;
			}
			$rel_targets[] = escapeshellarg( $rel );
		}
		if ( empty( $rel_targets ) ) {
			return false; }
		$dest_tmp = $dest_zip_path . '.part';
		$parent   = dirname( $dest_tmp );
		if ( ! is_dir( $parent ) ) {
			wp_mkdir_p( $parent ); }
		// zip -r -9 -q <destTmp> <targets...> (-x で除外)
		$exclude      = TNBU_Utilities::get_exclude_patterns();
		$exclude[]    = trim( str_replace( WP_CONTENT_DIR . '/', '', trailingslashit( $parent ) ), '/' ) . '/*';
		$exclude_args = '';
		foreach ( $exclude as $ex ) {
			$exclude_args .= ' -x ' . escapeshellarg( $ex );
		}
		$cmd = 'cd ' . escapeshellarg( $dir ) . ' && ' . escapeshellarg( $zip_bin ) . ' -r -9 -q ' . escapeshellarg( $dest_tmp ) . ' ' . implode( ' ', $rel_targets ) . $exclude_args;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- CLI zip command execution requires error suppression
		@exec( $cmd . ' 2>&1', $o2, $c2 );
		if ( 0 === (int) $c2 && file_exists( $dest_tmp ) && filesize( $dest_tmp ) > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- wp_move_file() doesn't exist
			if ( @rename( $dest_tmp, $dest_zip_path ) ) {
				return true; }
			wp_delete_file( $dest_tmp );
		}
		return false;
	}

	/**
	 * 選択されたターゲット（ファイル/フォルダ）配下のファイルを走査し、コールバックに渡す
	 * 大規模ディレクトリ対応：安定ソート・逐次処理・メモリ節約・親優先最適化
	 */
	private static function iterate_files_in_targets( array $targets, $base_root, $backup_dir, callable $on_file ) {
		$real_backup_dir = realpath( $backup_dir );
		$real_base       = realpath( $base_root );
		$batch_size      = (int) apply_filters( 'tnbu_file_batch_size', TNBU_Core::FILE_BATCH_SIZE ); // バッチサイズ（フィルタ対応）

		// 親優先ロジックに基づく最適化：重複する子パスを除去
		$optimized_targets = TNBU_Utilities::optimize_targets_by_parent( $targets, $base_root );

		foreach ( $optimized_targets as $rel ) {
			$abs      = $base_root . $rel;
			$real_abs = realpath( $abs );
			if ( false === $real_abs ) {
				continue; }
			if ( $real_backup_dir && 0 === strpos( wp_normalize_path( $real_abs ), wp_normalize_path( $real_backup_dir ) ) ) {
				continue; }

			if ( is_file( $real_abs ) ) {
				if ( TNBU_Utilities::should_exclude_file( $real_abs, $real_base ) ) {
					continue; }
				if ( ! TNBU_Utilities::can_access_file( $real_abs ) ) {
					continue; }
				$on_file( $real_abs );
			} elseif ( is_dir( $real_abs ) ) {
				// ディレクトリアクセス権限チェック
				if ( ! is_readable( $real_abs ) ) {
					if ( apply_filters( 'tnbu_log_skipped_files', false ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging only when WP_DEBUG is enabled
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Debug logging requires error suppression
						@error_log( sprintf( 'SBWP: Skipped unreadable directory: %s', $real_abs ) );
					}
					continue;
				}
				self::iterate_directory_optimized( $real_abs, $real_base, $on_file, $batch_size );
			}
		}
	}

	/**
	 * ディレクトリを最適化して走査（大規模対応）
	 */
	private static function iterate_directory_optimized( $dir, $base_root, callable $on_file, $batch_size = 1000 ) {
		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS ),
			RecursiveIteratorIterator::LEAVES_ONLY // ファイルのみ（ディレクトリエントリは不要）
		);

		// シンボリックリンクの循環参照チェック用
		$visited_paths = array();

		// バッチ処理でメモリ節約
		$count         = 0;
		$skipped_count = 0;
		foreach ( $iterator as $path => $info ) {
			$real_path = realpath( $path );
			if ( false === $real_path || is_dir( $real_path ) ) {
				continue; }
			if ( TNBU_Utilities::should_exclude_file( $real_path, $base_root ) ) {
				continue; }

			// シンボリックリンクの循環参照チェック
			if ( is_link( $path ) ) {
				if ( in_array( $real_path, $visited_paths, true ) ) {
					++$skipped_count;
					if ( apply_filters( 'tnbu_log_skipped_files', false ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {

						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Debug logging requires error suppression
						@error_log( sprintf( 'SBWP: Skipped circular symlink: %s', $path ) );
					}
					continue;
				}
				$visited_paths[] = $real_path;
			}

			// ファイルアクセス権限チェック
			if ( ! TNBU_Utilities::can_access_file( $real_path ) ) {
				++$skipped_count;
				if ( apply_filters( 'tnbu_log_skipped_files', false ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Debug logging requires error suppression
					@error_log( sprintf( 'SBWP: Skipped inaccessible file: %s', $real_path ) );
				}
				continue;
			}

			$files[] = $real_path;
			++$count;

			// バッチサイズに達したら処理
			if ( $count >= $batch_size ) {
				TNBU_Utilities::process_file_batch( $files, $on_file );
				$files = array();
				$count = 0;
			}
		}

		// 残りのファイルを処理
		if ( ! empty( $files ) ) {
			TNBU_Utilities::process_file_batch( $files, $on_file );
		}
	}

	/** 1ファイルをZipに追加 */
	private static function zip_add_single_file( ZipArchive $zip, $abs_file, $base_root, &$added_any ) {
		$real_base = realpath( $base_root );
		$real_file = realpath( $abs_file );
		if ( ! $real_base || ! $real_file ) {
			return;
		}

		// 除外チェック
		if ( TNBU_Utilities::should_exclude_file( $real_file, $real_base ) ) {
			return;
		}

		// ファイルアクセス権限チェック
		if ( ! TNBU_Utilities::can_access_file( $real_file ) ) {
			return;
		}

		$rel = ltrim( str_replace( '\\', '/', substr( $real_file, strlen( $real_base ) ) ), '/' );

		// ZIPに追加
		if ( $zip->addFile( $real_file, $rel ) ) {
			$zip->setCompressionName( $rel, ZipArchive::CM_DEFLATE, TNBU_Core::get_zip_level() );
			$added_any = true;
		}
	}
}

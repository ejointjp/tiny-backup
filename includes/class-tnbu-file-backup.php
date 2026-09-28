<?php
/**
 * ファイルバックアップクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ファイル・フォルダのバックアップを実行するクラス
 *
 * 選択されたパスを走査して ZIP に追加する。大量のファイルでも
 * メモリを使い切らないよう、バッチ単位で処理を進める。
 */
class TNBU_File_Backup {

	/**
	 * 指定されたファイル・フォルダをZIP圧縮してバックアップ
	 */
	/**
	 * 指定されたファイル・フォルダをZIP圧縮してバックアップ
	 *
	 * @param array       $items             バックアップ対象のアイテム
	 * @param string|null $filename_template ファイル名テンプレート（null の場合はデフォルト）
	 * @return string|WP_Error 成功時はファイルパス、失敗時はWP_Error
	 */
	public static function perform_files_backup_selected( array $items, $filename_template = null ) {
		$backup_dir = TNBU_Core::get_backup_dir();
		$ensure     = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $ensure ) ) {
			return $ensure;
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
			@ignore_user_abort( true ); }

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged,WordPress.PHP.NoSilencedErrors.Discouraged -- Required for long-running backup operations
			@set_time_limit( 0 ); }
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'tnbu_zip', __( 'The PHP Zip extension is not available on this server. Ask your hosting provider to enable it.', 'tiny-backup' ) );
		}
		$base     = trailingslashit( WP_CONTENT_DIR );
		$zip_tmpl = null !== $filename_template ? $filename_template : TNBU_Core::DEFAULT_FILES_FILENAME_TEMPLATE;
		$zip_base = TNBU_Utilities::replace_template_vars( strtr( $zip_tmpl, array( '{db}' => ( defined( 'DB_NAME' ) ? DB_NAME : 'wp' ) ) ) );
		$zip_path = trailingslashit( $backup_dir ) . $zip_base . '.zip';
		$tmp      = $zip_path . '.part';
		$zip      = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'tnbu_zip_open', __( 'Could not create the ZIP file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
		}
		$added_any  = false;
		$items      = array_values( array_unique( $items ) );
		$compressed = TNBU_Utilities::optimize_targets_by_parent( $items );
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
			function ( $abs_file, $zip_name ) use ( $zip, $base, &$added_any, &$file_count, $total_files ) {
				self::zip_add_single_file( $zip, $abs_file, $zip_name, $base, $added_any );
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
			return new WP_Error( 'tnbu_files_empty', __( 'No files were found in the selected items. Select other items from the uploads folder and try again.', 'tiny-backup' ) ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- wp_move_file() は存在しない。失敗しても警告は出さず戻り値で判定する
		if ( ! @rename( $tmp, $zip_path ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'tnbu_zip_finalize', __( 'Could not finish writing the ZIP file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) ); }

		TNBU_Progress_Manager::set_progress( __( 'Files compression completed', 'tiny-backup' ), true, null );
		return $zip_path;
	}

	/**
	 * ターゲット内のファイル数をカウントする
	 */
	private static function count_files_in_targets( array $targets, $base_root ) {
		$count           = 0;
		$real_base       = realpath( $base_root );
		$real_backup_dir = realpath( TNBU_Core::get_backup_dir() );

		foreach ( $targets as $rel ) {
			$abs      = self::resolve_target( $rel, $base_root );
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
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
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
	 * 選択されたターゲット（ファイル/フォルダ）配下のファイルを走査し、コールバックに渡す
	 * 大規模ディレクトリ対応：安定ソート・逐次処理・メモリ節約・親優先最適化
	 */
	private static function iterate_files_in_targets( array $targets, $base_root, $backup_dir, callable $on_file ) {
		$real_backup_dir = realpath( $backup_dir );
		$real_base       = realpath( $base_root );
		$batch_size      = (int) apply_filters( 'tnbu_file_batch_size', TNBU_Core::FILE_BATCH_SIZE ); // バッチサイズ（フィルタ対応）

		// 親優先ロジックに基づく最適化：重複する子パスを除去
		$optimized_targets = TNBU_Utilities::optimize_targets_by_parent( $targets );

		foreach ( $optimized_targets as $rel ) {
			$abs      = self::resolve_target( $rel, $base_root );
			$real_abs = realpath( $abs );
			if ( false === $real_abs ) {
				continue; }
			if ( $real_backup_dir && 0 === strpos( wp_normalize_path( $real_abs ), wp_normalize_path( $real_backup_dir ) ) ) {
				continue; }

			// ZIP内の名前は選択された項目（rel）から付ける。uploads/…はアップロード先がどこにあってもuploads/から始まる。
			// 解決後のパスから作ると、wp-contentの外を指すシンボリックリンクで名前が壊れる
			$zip_name = trim( $rel, '/' );
			if ( is_file( $real_abs ) ) {
				if ( TNBU_Utilities::should_exclude_file( $real_abs, $real_base ) ) {
					continue; }
				if ( ! TNBU_Utilities::can_access_file( $real_abs ) ) {
					continue; }
				$on_file( $real_abs, $zip_name );
			} elseif ( is_dir( $real_abs ) ) {
				// ディレクトリアクセス権限チェック
				if ( ! is_readable( $real_abs ) ) {
					continue;
				}
				self::iterate_directory_optimized( $real_abs, $zip_name, $real_base, $on_file, $batch_size );
			}
		}
	}

	/**
	 * 選択された項目（rel）を、読むパスに変える
	 * uploadsとuploads/…はアップロード先（wp_upload_dir()のbasedir）で解決する。
	 * それ以外は1.2.0以前に保存された項目（pluginsなど）で、今までどおり$base_root（wp-content）からの位置で解決する
	 */
	private static function resolve_target( $rel, $base_root ) {
		if ( 'uploads' === $rel || 0 === strpos( $rel, 'uploads/' ) ) {
			return TNBU_Core::get_uploads_dir() . substr( $rel, strlen( 'uploads' ) );
		}
		return $base_root . $rel;
	}

	/**
	 * ディレクトリを最適化して走査（大規模対応）
	 * $zip_dirはZIP内でこのディレクトリに当たる名前。中のファイルには、リンクを解決する前の位置で名前を付ける
	 */
	private static function iterate_directory_optimized( $dir, $zip_dir, $base_root, callable $on_file, $batch_size = 1000 ) {
		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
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
					continue;
				}
				$visited_paths[] = $real_path;
			}

			// ファイルアクセス権限チェック
			if ( ! TNBU_Utilities::can_access_file( $real_path ) ) {
				++$skipped_count;
				continue;
			}

			// $pathはリンクを解決する前のパスで、必ず$dirから始まる
			$sub     = ltrim( str_replace( '\\', '/', substr( $path, strlen( $dir ) ) ), '/' );
			$files[] = array( $real_path, ltrim( $zip_dir . '/' . $sub, '/' ) );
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

	/** 1ファイルをZipに追加（$abs_fileを読み、$zip_nameの名前で入れる） */
	private static function zip_add_single_file( ZipArchive $zip, $abs_file, $zip_name, $base_root, &$added_any ) {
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

		// ZIPに追加
		if ( $zip->addFile( $real_file, $zip_name ) ) {
			$zip->setCompressionName( $zip_name, ZipArchive::CM_DEFLATE, TNBU_Core::get_zip_level() );
			$added_any = true;
		}
	}
}

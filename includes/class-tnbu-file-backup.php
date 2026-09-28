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
		$added      = array(); // ZIP内の名前 => 読むファイルの実パス。書き出す前に消えたファイルを外すのに使う
		$gone       = array(); // 見つけた後、ZIPに追加する前に消えた・読めなくなったファイル（ZIP内の名前 => パス）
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
			function ( $abs_file, $zip_name ) use ( $zip, $base, &$added, &$gone, &$file_count, $total_files ) {
				self::zip_add_single_file( $zip, $abs_file, $zip_name, $base, $added, $gone );
				$file_count++;
				if ( 0 === $file_count % 100 || $total_files === $file_count ) {
					/* translators: 1: processed file count, 2: total files */
					TNBU_Progress_Manager::set_progress( sprintf( __( 'Compressing files: %1$d/%2$d', 'tiny-backup' ), $file_count, $total_files ), false, null );
				}
			}
		);

		$closed = self::close_zip( $zip, $tmp, $added, $gone );
		if ( is_wp_error( $closed ) ) {
			wp_delete_file( $tmp );
			return $closed;
		}
		if ( empty( $added ) ) {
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
		$walk            = self::walk_state( $targets, $base_root );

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
				$count += self::count_files_in_directory( $real_abs, $real_base, $walk );
			}
		}
		return $count;
	}

	/**
	 * ディレクトリ内のファイル数をカウントする
	 */
	private static function count_files_in_directory( $dir, $base_root, array &$walk ) {
		$count    = 0;
		$iterator = self::directory_files( $dir, $walk );

		$visited_paths = array();
		foreach ( $iterator as $path => $info ) {
			$real_path = realpath( $path );
			// 通常のファイルでないもの（名前付きパイプなど）は数えない。ZIPに入れる走査と同じく飛ばす
			if ( false === $real_path || ! is_file( $real_path ) ) {
				continue; }
			if ( TNBU_Utilities::should_exclude_file( $real_path, $base_root ) ) {
				continue; }

			// 同じファイルを指すリンクは1回だけ数える（ディレクトリの循環はenter_directory()が止める）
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
		$walk              = self::walk_state( $optimized_targets, $base_root );

		foreach ( $optimized_targets as $rel ) {
			$abs      = self::resolve_target( $rel, $base_root );
			$real_abs = realpath( $abs );
			if ( false === $real_abs ) {
				// 選択された項目がない（保存した後で消された）、または壊れたリンク
				$walk['skipped'][] = $abs;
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
					$walk['skipped'][] = $real_abs;
					continue; }
				$on_file( $real_abs, $zip_name );
			} elseif ( is_dir( $real_abs ) ) {
				// ディレクトリアクセス権限チェック
				if ( ! is_readable( $real_abs ) ) {
					$walk['unreadable'][] = $real_abs;
					continue;
				}
				self::iterate_directory_optimized( $real_abs, $zip_name, $real_base, $on_file, $walk, $batch_size );
			} else {
				// 通常のファイルでもディレクトリでもない（名前付きパイプなど）。読むと止まるので飛ばす
				$walk['skipped'][] = $real_abs;
			}
		}
		self::log_skipped( 'folders that could not be read', $walk['unreadable'] );
		self::log_skipped( 'files and links that were not found or could not be read', $walk['skipped'] );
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
	 * ディレクトリの走査で、選択された項目をまたいで共有する状態を作る
	 *
	 * @param array  $targets   選択された項目（rel）
	 * @param string $base_root wp-contentの絶対パス（末尾にスラッシュ付き）
	 * @return array 走査の状態
	 */
	private static function walk_state( array $targets, $base_root ) {
		$roots = array();
		foreach ( $targets as $rel ) {
			$real = realpath( self::resolve_target( $rel, $base_root ) );
			if ( false !== $real && is_dir( $real ) ) {
				$roots[] = $real;
			}
		}
		return array(
			'roots'      => $roots, // 選択された項目のうち、ディレクトリの実パス
			'visited'    => array(), // リンクを通って走査したディレクトリの実パス（キー）
			'via_link'   => array(), // リンクを通って入ったディレクトリの、リンクを解決する前のパス（キー）
			'unreadable' => array(), // 読めずに飛ばしたディレクトリ
			'skipped'    => array(), // 見つからない・読めずに飛ばしたファイル、リンク、選択された項目
		);
	}

	/**
	 * ディレクトリの中のファイルを、リンクを解決する前のパスで返すイテレーターを作る
	 * ディレクトリへのシンボリックリンクも辿る。どのディレクトリへ入るかはenter_directory()が決める。
	 * 読めると確かめた後で開けなくなったディレクトリ（バックアップ中に消された、権限が変わったなど）は、
	 * RecursiveDirectoryIteratorの例外でバックアップ全体を止めず、飛ばして$walk['unreadable']へ記録する
	 *
	 * @param string $dir  走査するディレクトリ（実パス）
	 * @param array  $walk 走査の状態（walk_state()）
	 * @return Iterator
	 */
	private static function directory_files( $dir, array &$walk ) {
		try {
			$directory = new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS );
		} catch ( UnexpectedValueException $e ) {
			$walk['unreadable'][] = $dir;
			return new ArrayIterator( array() );
		}
		$filter = new RecursiveCallbackFilterIterator(
			$directory,
			function ( $current, $path, $iterator ) use ( &$walk ) {
				// ファイル（ファイルへのリンク・壊れたリンクを含む）は今までどおり通し、呼び出し側で判定する
				return ! $iterator->hasChildren() || self::enter_directory( $path, $walk );
			}
		);
		// ファイルのみ返す（ディレクトリエントリは不要）。中のディレクトリを開けなかったときも飛ばして記録する
		return new class( $filter, $walk ) extends RecursiveIteratorIterator {
			/**
			 * 走査の状態（walk_state()）
			 *
			 * @var array
			 */
			private $walk;

			/**
			 * 走査の状態を受け取る
			 *
			 * @param RecursiveIterator $iterator 走査するイテレーター
			 * @param array             $walk     走査の状態（walk_state()）
			 */
			public function __construct( RecursiveIterator $iterator, array &$walk ) {
				parent::__construct( $iterator, RecursiveIteratorIterator::LEAVES_ONLY );
				$this->walk = &$walk;
			}

			/**
			 * 中のディレクトリを開く。開けなければ中身のないディレクトリとして扱い、記録する
			 *
			 * @return RecursiveIterator
			 */
			public function callGetChildren(): RecursiveIterator {
				try {
					return parent::callGetChildren();
				} catch ( UnexpectedValueException $e ) {
					$this->walk['unreadable'][] = $this->key();
					return new RecursiveArrayIterator( array() );
				}
			}
		};
	}

	/**
	 * 走査中に見つけたディレクトリの中へ入るかを決める
	 * リンクを通っていない普通のディレクトリには今までどおり入る。リンクを通って着いたディレクトリ
	 * （リンクそのものか、リンクの先の中）は、is_covered_or_cycle()に当たれば入らない
	 *
	 * @param string $path ディレクトリのパス（リンクを解決する前）
	 * @param array  $walk 走査の状態（walk_state()）
	 * @return bool 中へ入るならtrue
	 */
	private static function enter_directory( $path, array &$walk ) {
		$via_link = is_link( $path ) || isset( $walk['via_link'][ dirname( $path ) ] );
		// 走査は実パスから始めるので、リンクを通っていないディレクトリはパスがそのまま実パス
		$real = $via_link ? realpath( $path ) : $path;
		if ( $via_link && false !== $real && self::is_covered_or_cycle( $path, $real, $walk ) ) {
			return false;
		}
		// 読めないディレクトリへ入るとRecursiveDirectoryIteratorが例外を投げ、バックアップ全体が止まる。飛ばして記録する
		if ( false === $real || ! is_readable( $path ) ) {
			$walk['unreadable'][] = $path;
			return false;
		}
		if ( $via_link ) {
			$walk['visited'][ $real ]  = true;
			$walk['via_link'][ $path ] = true;
		}
		return true;
	}

	/**
	 * リンクを通って着いたディレクトリが、辿らなくてよいものか
	 * - 選択された項目の中を指す: 中身は実体の位置で入る
	 * - 自分の祖先（..や/など）を指す: 辿ると循環する
	 * - 同じ実体をすでに走査した: 同じ先を指すリンクが複数ある、またはリンクの先で輪になっている
	 *
	 * @param string $path ディレクトリのパス（リンクを解決する前）
	 * @param string $real ディレクトリの実パス
	 * @param array  $walk 走査の状態（walk_state()）
	 * @return bool 辿らなくてよいならtrue
	 */
	private static function is_covered_or_cycle( $path, $real, array $walk ) {
		foreach ( $walk['roots'] as $root ) {
			if ( self::is_within( $real, $root ) ) {
				return true;
			}
		}
		return self::is_within( (string) realpath( dirname( $path ) ), $real ) || isset( $walk['visited'][ $real ] );
	}

	/**
	 * $pathが$dirそのものか、その中にあるか
	 * 末尾にスラッシュを付けて比べ、uploads-fooのような隣のフォルダーを取り違えないようにする
	 *
	 * @param string $path 調べるパス
	 * @param string $dir  ディレクトリ
	 * @return bool
	 */
	private static function is_within( $path, $dir ) {
		return 0 === strpos( trailingslashit( wp_normalize_path( $path ) ), trailingslashit( wp_normalize_path( $dir ) ) );
	}

	/**
	 * バックアップに入らなかったものをエラーログに1行で残す。多いときは20件まで書き、残りは件数だけ書く
	 *
	 * @param string $what  何を飛ばしたか（ログの文言）
	 * @param array  $paths 飛ばしたパス
	 */
	private static function log_skipped( $what, array $paths ) {
		$paths = array_values( array_unique( $paths ) );
		if ( empty( $paths ) ) {
			return;
		}
		$more = count( $paths ) > 20 ? sprintf( ' (and %d more)', count( $paths ) - 20 ) : '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- ZIPに入らなかったものを黙って落とさず、サーバーのログに残す
		error_log( 'Tiny Backup files backup skipped ' . $what . ': ' . implode( ', ', array_slice( $paths, 0, 20 ) ) . $more );
	}

	/**
	 * ディレクトリを最適化して走査（大規模対応）
	 * $zip_dirはZIP内でこのディレクトリに当たる名前。中のファイルには、リンクを解決する前の位置で名前を付ける
	 */
	private static function iterate_directory_optimized( $dir, $zip_dir, $base_root, callable $on_file, array &$walk, $batch_size = 1000 ) {
		$files    = array();
		$iterator = self::directory_files( $dir, $walk );

		// 同じファイルを指すリンクを1回だけ入れるため、リンク先の実パスを記録する
		$visited_paths = array();

		// バッチ処理でメモリ節約
		$count = 0;
		foreach ( $iterator as $path => $info ) {
			$real_path = realpath( $path );
			if ( false === $real_path || ! is_file( $real_path ) ) {
				// 壊れたリンク、途中を辿れないリンク先（通れないフォルダーの中を指す）、走査中に消えたもの、
				// 通常のファイルでないもの（名前付きパイプなど。ZIPを書き出すときに読みに行くと止まる）
				$walk['skipped'][] = $path;
				continue; }
			if ( TNBU_Utilities::should_exclude_file( $real_path, $base_root ) ) {
				continue; }

			// 同じファイルを指すリンクは1回だけ入れる（ディレクトリの循環はenter_directory()が止める）
			if ( is_link( $path ) ) {
				if ( in_array( $real_path, $visited_paths, true ) ) {
					continue;
				}
				$visited_paths[] = $real_path;
			}

			// ファイルアクセス権限チェック
			if ( ! TNBU_Utilities::can_access_file( $real_path ) ) {
				$walk['skipped'][] = $path;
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

	/**
	 * 1ファイルをZipに追加（$abs_fileを読み、$zip_nameの名前で入れる。入れたら$addedに記録する）
	 * 走査で見つけてから追加するまでの間に消えた・読めなくなったファイルは、$goneに記録する
	 */
	private static function zip_add_single_file( ZipArchive $zip, $abs_file, $zip_name, $base_root, array &$added, array &$gone ) {
		$real_base = realpath( $base_root );
		$real_file = realpath( $abs_file );
		// 見つけた後で通常のファイルでなくなったもの（名前付きパイプに置き換わったなど）も、読むと止まるので入れない
		if ( ! $real_base || ! $real_file || ! is_file( $real_file ) ) {
			$gone[ $zip_name ] = $abs_file;
			return;
		}

		// 除外チェック
		if ( TNBU_Utilities::should_exclude_file( $real_file, $real_base ) ) {
			return;
		}

		// ファイルアクセス権限チェック
		if ( ! TNBU_Utilities::can_access_file( $real_file ) ) {
			$gone[ $zip_name ] = $real_file;
			return;
		}

		// ZIPに追加
		if ( self::add_to_zip( $zip, $real_file, $zip_name ) ) {
			$added[ $zip_name ] = $real_file;
		} else {
			$gone[ $zip_name ] = $real_file;
		}
	}

	/**
	 * ファイルを圧縮の設定を付けてZIPに追加する。ファイルを読むのはZIPを閉じるとき
	 *
	 * @param ZipArchive $zip  追加先のZIP
	 * @param string     $file 読むファイルの実パス
	 * @param string     $name ZIP内の名前
	 * @return bool 追加できたらtrue
	 */
	private static function add_to_zip( ZipArchive $zip, $file, $name ) {
		if ( ! $zip->addFile( $file, $name ) ) {
			return false;
		}
		$zip->setCompressionName( $name, ZipArchive::CM_DEFLATE, TNBU_Core::get_zip_level() );
		return true;
	}

	/**
	 * ZIPを閉じて書き出す。バックアップ中に消えたファイルがあっても、残りのファイルでZIPを仕上げる
	 *
	 * ZipArchiveは閉じるときに初めてファイルを読むので、追加した後で消えたファイルが1つでもあると、
	 * 閉じるのに失敗してZIPは何も書き出されない。閉じる前に消えたファイルを外し、それでも閉じている最中に
	 * 消えて失敗したら、開けないファイルを除いて1回だけ作り直す。外したファイルは、追加する前に抜けたファイルと
	 * 一緒にログに残す
	 *
	 * @param ZipArchive $zip   ファイルを追加し終えたZIP
	 * @param string     $path  書き出し先（.part）
	 * @param array      $added ZIP内の名前 => 読むファイルの実パス。外したファイルはここからも除く
	 * @param array      $gone  見つけた後、ZIPに追加する前に消えた・読めなくなったファイル（ZIP内の名前 => パス）
	 * @return true|WP_Error
	 */
	private static function close_zip( ZipArchive $zip, $path, array &$added, array $gone ) {
		// 追加した後で消えた・読めなくなったファイルを外してから閉じる
		$dropped = self::take_gone_files( $added, 'is_readable' );
		foreach ( array_keys( $dropped ) as $name ) {
			$zip->deleteName( $name );
		}
		$gone   += $dropped;
		$written = self::write_zip( $zip );

		// 閉じるのに失敗したら、開けないファイルを除いて1回だけ作り直す。ZipArchiveはどのファイルで失敗したかを
		// 返さないので、実際に開けるかで1つずつ確かめる（is_readable()は実ユーザーIDで判定するため、開けるかと
		// 食い違うことがある）。消えてすぐ作り直されたファイルは開けるので、そのまま入れ直す
		if ( ! $written ) {
			$gone += self::take_gone_files( $added, array( __CLASS__, 'can_open' ) );
			$zip   = new ZipArchive();
			if ( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				foreach ( $added as $name => $file ) {
					self::add_to_zip( $zip, $file, $name );
				}
				$written = self::write_zip( $zip );
			}
			if ( ! $written ) {
				$gone += self::take_gone_files( $added, array( __CLASS__, 'can_open' ) );
			}
		}

		self::log_skipped( 'files that were deleted or could not be read during the backup', $gone );
		if ( $written ) {
			return true;
		}
		// 作り直しても、ファイルを開く・読むところで失敗した（バックアップ中にファイルが消え続けている）。
		// 閉じた後のstatusはPHP 8.0から残る。7.4では0になり、下の書き出し先の案内になる
		if ( in_array( $zip->status, array( ZipArchive::ER_OPEN, ZipArchive::ER_READ ), true ) ) {
			return new WP_Error( 'tnbu_zip_changed', __( 'Some files were deleted or became unreadable while the backup was running, so the ZIP file could not be written. Run the backup again.', 'tiny-backup' ) );
		}
		return new WP_Error( 'tnbu_zip_finalize', __( 'Could not finish writing the ZIP file. Make sure the backup folder is writable and the server has enough free disk space, then try again.', 'tiny-backup' ) );
	}

	/**
	 * 読めなくなったファイルを$addedから取り除いて返す
	 *
	 * @param array    $added    ZIP内の名前 => 読むファイルの実パス
	 * @param callable $readable ファイルの実パスを受け取り、読めるならtrueを返す
	 * @return array 取り除いたファイル（ZIP内の名前 => 実パス）
	 */
	private static function take_gone_files( array &$added, callable $readable ) {
		$gone = array();
		foreach ( $added as $name => $file ) {
			if ( ! $readable( $file ) ) {
				$gone[ $name ] = $file;
				unset( $added[ $name ] );
			}
		}
		return $gone;
	}

	/**
	 * ZipArchiveと同じく、ファイルを実際に開けるか
	 *
	 * @param string $file ファイルの実パス
	 * @return bool
	 */
	private static function can_open( $file ) {
		// 通常のファイルでないもの（名前付きパイプなど）は、開くと書き手が現れるまで止まるので開かない
		if ( ! is_file( $file ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 開けるかだけを確かめる。開けないときの警告は出さない
		$handle = @fopen( $file, 'rb' );
		if ( false === $handle ) {
			return false;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return true;
	}

	/**
	 * ZIPを閉じて書き出す。失敗したらPHPの警告の代わりに理由をログに残す
	 * （警告のまま出すと、表示する設定のサイトではAJAXの応答に混ざってJSONが壊れる）
	 *
	 * @param ZipArchive $zip 閉じるZIP
	 * @return bool 書き出せたらtrue
	 */
	private static function write_zip( ZipArchive $zip ) {
		error_clear_last();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 失敗は戻り値で判定し、理由は下でログに残す
		if ( @$zip->close() ) {
			return true;
		}
		$last = error_get_last();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- ZIPを書き出せなかった理由をサーバーのログに残す
		error_log( 'Tiny Backup could not write the ZIP file: ' . ( $last ? $last['message'] : 'unknown error' ) );
		return false;
	}
}

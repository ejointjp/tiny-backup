<?php
/**
 * ユーティリティ関数クラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * バックアップ処理から共通で使うユーティリティクラス
 *
 * 除外判定、シンボリックリンクの循環検出、ファイル名テンプレートの展開、
 * サイズ表記の整形など、特定の機能に属さない補助処理を提供する。
 */
class TNBU_Utilities {

	/**
	 * ファイルが除外対象かチェック
	 */
	public static function should_exclude_file( $file_path, $base_root = null ) {
		$patterns = self::get_exclude_patterns();
		$filename = basename( $file_path );

		// ファイル名パターンチェック
		foreach ( $patterns as $pattern ) {
			if ( $filename === $pattern ) {
				return true;
			}
		}

		// wp-content/index.php の特別チェック
		if ( $base_root && 'index.php' === $filename ) {
			$rel_path = ltrim( str_replace( '\\', '/', substr( $file_path, strlen( $base_root ) ) ), '/' );
			if ( 'index.php' === $rel_path ) {
				return true;
			}
		}

		// バックアップディレクトリ除外（自己再帰防止強化）
		// TNBU_BACKUP_DIRを使っていても、既定の保存先に残った古いバックアップをZIPに入れないよう両方を除外する
		$real_file_path = realpath( $file_path );
		if ( $real_file_path ) {
			$normalized_file = wp_normalize_path( $real_file_path );
			$backup_dirs     = array_unique( array( TNBU_Core::get_backup_dir(), TNBU_Core::get_default_backup_dir() ) );
			foreach ( $backup_dirs as $backup_dir ) {
				$real_backup_dir = realpath( $backup_dir );
				if ( ! $real_backup_dir ) {
					continue;
				}
				// 正規化されたパスで比較（より安全）
				if ( strpos( $normalized_file, wp_normalize_path( $real_backup_dir ) ) === 0 ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * ファイル除外ルールを取得（フィルタ対応）
	 */
	public static function get_exclude_patterns() {
		$patterns = array(
			'.DS_Store',
			'index.php', // wp-content/index.php
		);
		return apply_filters( 'tnbu_exclude_patterns', $patterns );
	}

	/**
	 * シンボリックリンクの循環参照をチェック
	 */
	public static function is_symlink_cycle( $path, $visited = array() ) {
		if ( ! is_link( $path ) ) {
			return false;
		}

		$real_path = realpath( $path );
		if ( false === $real_path ) {
			return false; // 破損リンク
		}

		// 既に訪問済みのパスかチェック
		if ( in_array( $real_path, $visited, true ) ) {
			return true; // 循環参照発見
		}

		$visited[] = $real_path;

		// ディレクトリの場合、さらに深くチェック
		if ( is_dir( $real_path ) ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $real_path, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $item ) {
				if ( is_link( $item ) ) {
					if ( self::is_symlink_cycle( $item, $visited ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * ファイルアクセス権限をチェック
	 */
	public static function can_access_file( $file_path ) {
		// ファイル存在チェック
		if ( ! file_exists( $file_path ) ) {
			return false;
		}

		// 読み取り権限チェック
		if ( ! is_readable( $file_path ) ) {
			return false;
		}

		// シンボリックリンクの循環参照チェック
		if ( self::is_symlink_cycle( $file_path ) ) {
			return false;
		}

		return true;
	}

	/**
	 * ファイル名に付けるランダムなトークンを生成する
	 *
	 * 16桁の16進数（64ビット）。wp_rand()はrandom_int()を使うため推測できない。
	 * 英数字ではなく16進数にするのは、トークンの中にautoという並びが現れないようにするため。
	 * 現れると、手動バックアップが世代管理の「-db-auto-」やDropbox側の「db-auto」の部分一致に誤って掛かる。
	 *
	 * @return string 16桁の16進数（小文字）
	 */
	public static function generate_filename_token() {
		$token = '';
		for ( $i = 0; $i < 16; $i++ ) {
			$token .= dechex( wp_rand( 0, 15 ) );
		}
		return $token;
	}

	/**
	 * ファイル名テンプレート内の変数を実際の値に置換する
	 *
	 * @param string $template テンプレート文字列
	 * @return string 置換された文字列
	 */
	public static function replace_template_vars( $template ) {
		$date     = current_time( 'Ymd-His' );
		$db       = defined( 'DB_NAME' ) ? DB_NAME : 'wp';
		$replaced = strtr(
			$template,
			array(
				'{date}'  => $date,
				'{db}'    => $db,
				'{token}' => self::generate_filename_token(),
			)
		);
		return $replaced;
	}

	/**
	 * 指定されたディレクトリが存在し、書き込み可能かチェックする
	 * 存在しない場合は作成を試行する
	 *
	 * @param string $dir チェックするディレクトリパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	public static function ensure_directory( $dir ) {
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			/* translators: %s: directory path */
			return new WP_Error( 'tnbu_dir', sprintf( __( 'Cannot write to the backup folder. Make sure %s exists and the web server can write to it.', 'tiny-backup' ), $dir ) );
		}
		return true;
	}

	/**
	 * ファイルサイズを人間が読みやすい形式にフォーマットする
	 *
	 * @param int $size ファイルサイズ（バイト）
	 * @return string フォーマットされたサイズ
	 */
	public static function format_file_size( $size ) {
		$units      = array( 'B', 'KB', 'MB', 'GB' );
		$unit_index = 0;
		$last_index = count( $units ) - 1;

		while ( $size >= 1024 && $unit_index < $last_index ) {
			$size /= 1024;
			++$unit_index;
		}

		return round( $size, 2 ) . ' ' . $units[ $unit_index ];
	}

	/**
	 * ファイル名からMIMEタイプを取得する
	 *
	 * @param string $filename ファイル名
	 * @return string MIMEタイプ
	 */
	public static function get_mime_type( $filename ) {
		$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

		switch ( $extension ) {
			case 'sql':
				return 'application/sql';
			case 'zip':
				return 'application/zip';
			default:
				return 'application/octet-stream';
		}
	}

	/**
	 * バックアップファイル名を検証する
	 *
	 * @param string $filename ファイル名
	 * @return string|false 検証されたファイル名、無効な場合はfalse
	 */
	public static function validate_backup_filename( $filename ) {
		if ( empty( $filename ) ) {
			return false;
		}

		// 危険な文字をチェック
		if ( strpos( $filename, '..' ) !== false ||
			strpos( $filename, '/' ) !== false ||
			strpos( $filename, '\\' ) !== false ||
			strpos( $filename, chr( 0 ) ) !== false ) {
			return false;
		}

		// 許可された拡張子のみ
		$allowed_extensions  = array( '.zip' );
		$has_valid_extension = false;
		foreach ( $allowed_extensions as $ext ) {
			if ( substr( $filename, -strlen( $ext ) ) === $ext ) {
				$has_valid_extension = true;
				break;
			}
		}

		if ( ! $has_valid_extension ) {
			return false;
		}

		return $filename;
	}

	/**
	 * 親優先ロジックに基づいてターゲットを最適化
	 * 親ディレクトリが選択されている場合、その子は不要
	 */
	public static function optimize_targets_by_parent( array $targets ) {
		$optimized = array();
		$processed = array();

		// パスを正規化してソート
		$normalized_targets = array_map(
			function ( $rel ) {
				return ltrim( str_replace( '\\', '/', $rel ), '/' );
			},
			$targets
		);

		// 長いパスから短いパスへソート（親が先に処理されるように）
		usort(
			$normalized_targets,
			function ( $a, $b ) {
				$len_a = strlen( $a );
				$len_b = strlen( $b );
				if ( $len_a === $len_b ) {
					return strcmp( $a, $b );
				}
				return $len_b - $len_a; // 長いパス（子）を先に
			}
		);

		foreach ( $normalized_targets as $rel ) {
			$is_covered = false;

			// 既に処理済みのパス（親）に含まれているかチェック
			foreach ( $processed as $parent ) {
				if ( $rel !== $parent && strpos( $rel, $parent . '/' ) === 0 ) {
					$is_covered = true;
					break;
				}
			}

			if ( ! $is_covered ) {
				$optimized[] = $rel;
				$processed[] = $rel;
			}
		}

		return $optimized;
	}

	/**
	 * ファイルバッチを安定ソートして処理
	 * 各要素はarray( 読むファイルの実パス, ZIP内の名前 )。ZIP内の名前の順に$on_file( 実パス, 名前 )を呼ぶ
	 */
	public static function process_file_batch( array $files, callable $on_file ) {
		// 自然順序ソート（安定ソート）
		usort(
			$files,
			function ( $a, $b ) {
				return strnatcasecmp( $a[1], $b[1] );
			}
		);

		// バッチ内のファイルを処理
		foreach ( $files as $file ) {
			$on_file( $file[0], $file[1] );
		}
	}

	/**
	 * プラグインのバージョンを取得する
	 *
	 * @return string プラグインのバージョン
	 */
	public static function get_version() {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( plugin_dir_path( __DIR__ ) . 'tiny-backup.php' );
		return $plugin_data['Version'] ?? '0.1.0';
	}
}

<?php
/**
 * ファイルバックアップクラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class Simple_Backup_for_WP_File_Backup {
	
	/**
	 * 選択項目に基づくファイルバックアップ
	 */
	public static function perform_files_backup_selected(array $items) {
		$opts = Simple_Backup_for_WP_Core::get_options();
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		$ensure = Simple_Backup_for_WP_Utilities::ensure_directory($backup_dir);
		if (is_wp_error($ensure)) {
			return $ensure;
		}
		// 長時間処理に備えたランタイム保護
		if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
		if (function_exists('set_time_limit')) { @set_time_limit(0); }
		if (!class_exists('ZipArchive')) {
			return new WP_Error('sbwp_zip', 'ZIP拡張が使用できません');
		}
		$base = trailingslashit(WP_CONTENT_DIR);
		$zipTmpl = Simple_Backup_for_WP_Core::DEFAULT_FILES_FILENAME_TEMPLATE;
		$zipBase = Simple_Backup_for_WP_Utilities::replace_template_vars(strtr($zipTmpl, ['{db}' => (defined('DB_NAME')?DB_NAME:'wp')]));
		$zipPath = trailingslashit($backup_dir) . $zipBase . '.zip';
		$tmp = $zipPath . '.part';
		$zip = new ZipArchive();
		if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			return new WP_Error('sbwp_zip_open', 'ZIPファイルを作成できませんでした');
		}
		$addedAny = false;
		$items = array_values(array_unique($items));
		$compressed = Simple_Backup_for_WP_Utilities::optimize_targets_by_parent($items, $base);
		// CLI zip が使える場合は高速ルートを先に試す（成功時はここで完了）
		$cliOk = self::try_zip_with_cli($compressed, $zipPath);
		if ($cliOk === true) {
			Simple_Backup_for_WP_Progress_Manager::set_progress(100, 'ファイル圧縮完了（CLI）', true, null);
			return $zipPath;
		}
		// ファイルをZIPに追加
		self::iterate_files_in_targets($compressed, $base, $backup_dir, function($absFile) use ($zip, $base, &$addedAny){
			self::zip_add_single_file($zip, $absFile, $base, $addedAny);
		});
		
		$zip->close();
		if (!$addedAny) { @unlink($tmp); return new WP_Error('sbwp_files_empty', '追加対象がありません'); }
		if (!@rename($tmp, $zipPath)) { @unlink($tmp); return new WP_Error('sbwp_zip_finalize', 'ZIPファイルのリネームに失敗しました'); }
		
		return $zipPath;
	}

	/**
	 * 可能ならzipコマンドで高速にZIPを作成（fallbackはZipArchive）
	 * 選択された targets（wp-content 相対）をまとめてZIPする。
	 */
	private static function try_zip_with_cli(array $targets, $destZipPath) {
		if (!function_exists('exec')) { return false; }
		@exec('command -v zip 2>/dev/null', $out, $code);
		if ($code !== 0 || empty($out)) { return false; }
		$zipBin = trim((string)$out[0]);
		$dir = WP_CONTENT_DIR;
		$relTargets = [];
		// 親優先最適化を適用
		$optimized_targets = Simple_Backup_for_WP_Utilities::optimize_targets_by_parent($targets, $dir);
		
		foreach ($optimized_targets as $rel) {
			$rel = ltrim((string)$rel, '/');
			if ($rel === '') continue;
			$full_path = $dir . '/' . $rel;
			if (Simple_Backup_for_WP_Utilities::should_exclude_file($full_path, $dir)) continue;
			$relTargets[] = escapeshellarg($rel);
		}
		if (empty($relTargets)) { return false; }
		$destTmp = $destZipPath . '.part';
		$parent = dirname($destTmp);
		if (!is_dir($parent)) { wp_mkdir_p($parent); }
		// zip -r -9 -q <destTmp> <targets...> (-x で除外)
		$exclude = Simple_Backup_for_WP_Utilities::get_exclude_patterns();
		$exclude[] = trim(str_replace(WP_CONTENT_DIR . '/', '', trailingslashit($parent)), '/').'/*';
		$excludeArgs = '';
		foreach ($exclude as $ex) {
			$excludeArgs .= ' -x ' . escapeshellarg($ex);
		}
		$cmd = 'cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg($zipBin) . ' -r -9 -q ' . escapeshellarg($destTmp) . ' ' . implode(' ', $relTargets) . $excludeArgs;
		@exec($cmd . ' 2>&1', $o2, $c2);
		if ((int)$c2 === 0 && file_exists($destTmp) && filesize($destTmp) > 0) {
			if (@rename($destTmp, $destZipPath)) { return true; }
			@unlink($destTmp);
		}
		return false;
	}

	/**
	 * 選択されたターゲット（ファイル/フォルダ）配下のファイルを走査し、コールバックに渡す
	 * 大規模ディレクトリ対応：安定ソート・逐次処理・メモリ節約・親優先最適化
	 */
	private static function iterate_files_in_targets(array $targets, $baseRoot, $backup_dir, callable $onFile) {
		$realBackupDir = realpath($backup_dir);
		$realBase = realpath($baseRoot);
		$batch_size = (int) apply_filters('sbwp_file_batch_size', Simple_Backup_for_WP_Core::FILE_BATCH_SIZE); // バッチサイズ（フィルタ対応）
		
		// 親優先ロジックに基づく最適化：重複する子パスを除去
		$optimized_targets = Simple_Backup_for_WP_Utilities::optimize_targets_by_parent($targets, $baseRoot);
		
		foreach ($optimized_targets as $rel) {
			$abs = $baseRoot . $rel;
			$realAbs = realpath($abs);
			if ($realAbs === false) { continue; }
			if ($realBackupDir && strpos(wp_normalize_path($realAbs), wp_normalize_path($realBackupDir)) === 0) { continue; }
			
			if (is_file($realAbs)) {
				if (Simple_Backup_for_WP_Utilities::should_exclude_file($realAbs, $realBase)) { continue; }
				if (!Simple_Backup_for_WP_Utilities::can_access_file($realAbs)) { continue; }
				$onFile($realAbs);
			} elseif (is_dir($realAbs)) {
				// ディレクトリアクセス権限チェック
				if (!is_readable($realAbs)) {
					if (apply_filters('sbwp_log_skipped_files', true)) {
						@error_log(sprintf('SBWP: Skipped unreadable directory: %s', $realAbs));
					}
					continue;
				}
				self::iterate_directory_optimized($realAbs, $realBase, $onFile, $batch_size);
			}
		}
	}

	/**
	 * ディレクトリを最適化して走査（大規模対応）
	 */
	private static function iterate_directory_optimized($dir, $baseRoot, callable $onFile, $batch_size = 1000) {
		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
			RecursiveIteratorIterator::LEAVES_ONLY // ファイルのみ（ディレクトリエントリは不要）
		);
		
		// シンボリックリンクの循環参照チェック用
		$visited_paths = [];
		
		// バッチ処理でメモリ節約（堅牢化版）
		$count = 0;
		$skipped_count = 0;
		foreach ($iterator as $path => $info) {
			$realPath = realpath($path);
			if ($realPath === false || is_dir($realPath)) { continue; }
			if (Simple_Backup_for_WP_Utilities::should_exclude_file($realPath, $baseRoot)) { continue; }
			
			// シンボリックリンクの循環参照チェック
			if (is_link($path)) {
				if (in_array($realPath, $visited_paths, true)) {
					$skipped_count++;
					if (apply_filters('sbwp_log_skipped_files', true)) {
						@error_log(sprintf('SBWP: Skipped circular symlink: %s', $path));
					}
					continue;
				}
				$visited_paths[] = $realPath;
			}
			
			// ファイルアクセス権限チェック
			if (!Simple_Backup_for_WP_Utilities::can_access_file($realPath)) {
				$skipped_count++;
				if (apply_filters('sbwp_log_skipped_files', true)) {
					@error_log(sprintf('SBWP: Skipped inaccessible file: %s', $realPath));
				}
				continue;
			}
			
			$files[] = $realPath;
			$count++;
			
			// バッチサイズに達したら処理
			if ($count >= $batch_size) {
				Simple_Backup_for_WP_Utilities::process_file_batch($files, $onFile);
				$files = [];
				$count = 0;
			}
		}
		
		
		// 残りのファイルを処理
		if (!empty($files)) {
			Simple_Backup_for_WP_Utilities::process_file_batch($files, $onFile);
		}
	}

	/**
	 * ディレクトリ配下を再帰でZipに追加
	 * $addedAny は参照更新用のフラグ
	 */
	private static function zip_add_directory_recursive(ZipArchive $zip, $absDir, $baseRoot, &$addedAny) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ($iterator as $path => $info) {
			$realPath = realpath($path);
			if ($realPath === false) continue;
			if (is_dir($realPath)) {
				// ディレクトリエントリは省略（ZipArchiveはファイル追加時に生成される）
				continue;
			}
			self::zip_add_single_file($zip, $realPath, $baseRoot, $addedAny);
		}
	}

	/** 1ファイルをZipに追加（堅牢化版） */
	private static function zip_add_single_file(ZipArchive $zip, $absFile, $baseRoot, &$addedAny) {
		$realBase = realpath($baseRoot);
		$realFile = realpath($absFile);
		if (!$realBase || !$realFile) return;
		
		// 除外チェック
		if (Simple_Backup_for_WP_Utilities::should_exclude_file($realFile, $realBase)) return;
		
		// ファイルアクセス権限チェック
		if (!Simple_Backup_for_WP_Utilities::can_access_file($realFile)) {
			return;
		}
		
		$rel = ltrim(str_replace('\\', '/', substr($realFile, strlen($realBase))), '/');
		
		// ZIPに追加
		if ($zip->addFile($realFile, $rel)) {
			$zip->setCompressionName($rel, ZipArchive::CM_DEFLATE, Simple_Backup_for_WP_Core::get_zip_level());
			$addedAny = true;
		}
	}
}

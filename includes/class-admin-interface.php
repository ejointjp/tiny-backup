<?php
/**
 * 管理画面インターフェースクラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class SBWP_Admin_Interface {
	
	/**
	 * 管理画面にメニューページを追加する
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_management_page(
			'Simple Backup for WP',
			'Simple Backup for WP',
			'manage_options',
			'sbwp',
			[__CLASS__, 'render_page']
		);
	}


	/**
	 * 設定フィールドを登録する
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting('sbwp_settings_group', SBWP_Core::OPTION_KEY, [__CLASS__, 'sanitize_settings']);
		// 単一セクション（見出しなし）
		add_settings_section('sbwp_section_settings', '設定', '__return_false', 'sbwp');

		// 最上部: 横並びチェックボックス（DB/ファイル）
		add_settings_field('backup_toggles', 'バックアップ対象', [__CLASS__, 'field_backup_toggles'], 'sbwp', 'sbwp_section_settings');

		// ファイル設定: ファイル名テンプレート（固定のため表示なし）
		add_settings_field('files_selection', 'バックアップファイルの選択<br>（wp-content配下のみ対象）', [__CLASS__, 'field_files_selection'], 'sbwp', 'sbwp_section_settings');

		// 共通設定: 保存先ディレクトリ
		add_settings_field('target_dir', '保存先ディレクトリ', [__CLASS__, 'field_target_dir'], 'sbwp', 'sbwp_section_settings');
	}

	/**
	 * 設定の先頭に表示する横並びトグル（DB/ファイル）
	 */
	public static function field_backup_toggles() {
		$opts = SBWP_Core::get_options();
		$ckDb = !empty($opts['backup_db']);
		$ckFs = !empty($opts['backup_files']);
		?>
		<div class="sbwp-backup-toggles">
			<label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($ckDb, true); ?> /> データベースをバックアップ
			</label>
			<label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($ckFs, true); ?> /> ファイルをバックアップ
			</label>
		</div>
		<?php
	}

	/**
	 * 設定値をサニタイズして検証する
	 *
	 * @param array $input 入力された設定値
	 * @return array サニタイズされた設定値
	 */
	public static function sanitize_settings($input) {
		$defaults = SBWP_Core::defaults();
		$output = [];
		// filename templates are fixed by code; do not store in options
		$rel = isset($input['target_dir']) ? trim(wp_unslash($input['target_dir'])) : '';
		$rel = ltrim($rel, '/');
		$output['target_dir'] = ($rel !== '') ? $rel : SBWP_Core::DEFAULT_DIR_SUFFIX;
		// do not store files filename template
		// backup switches (checkboxes)
		$output['backup_db'] = !empty($input['backup_db']) ? 1 : 0;
		$output['backup_files'] = !empty($input['backup_files']) ? 1 : 0;
		// save selected items from settings form (if present)
		$sel = isset($input['selected_items']) && is_array($input['selected_items']) ? array_map('sanitize_text_field', $input['selected_items']) : [];
		$sel = array_values(array_filter(array_map(function($p){
			$p = ltrim((string)$p, '/');
			if ($p === '' || strpos($p, '..') !== false || strpos($p, "\0") !== false) return '';
			return $p;
		}, $sel)));
		$output['selected_items'] = $sel;
		return $output;
	}

	/**
	 * ファイルバックアップ対象選択（ツリーUI）
	 */
	public static function field_files_selection() {
		$sbwp_files_nonce = wp_create_nonce('sbwp_files_ops');
		?>
		<div id="sbwp-files-ui" class="sbwp-file-related">
			<div class="sbwp-files-ui">
				<ul id="sbwp-files-tree" class="sbwp-files-tree"></ul>
			</div>
		</div>
		
		<!-- デバッグ情報（固定位置） -->
		<div id="sbwp-debug-info" style="position: fixed; top: 32px; right: 20px; width: 400px; max-height: 60vh; overflow-y: auto; padding: 15px; background: #f0f0f1; border: 1px solid #c3c4c7; border-radius: 4px; font-family: monospace; font-size: 12px; z-index: 9999; box-shadow: 0 2px 10px rgba(0,0,0,0.1);">
			<h4 style="margin-top: 0; color: #d63638;">🐛 デバッグ情報</h4>
			<div style="margin-bottom: 10px;">
				<strong>選択されたフォルダ:</strong> <span id="sbwp-selected-folders">なし</span>
			</div>
			<div>
				<strong>wp-options値:</strong><br>
				<pre id="sbwp-options-value" style="background: white; padding: 8px; border: 1px solid #ddd; border-radius: 3px; margin-top: 5px; white-space: pre-wrap; word-break: break-all; font-size: 11px;">なし</pre>
			</div>
		</div>
		<script>
		(function(){
			var treeEl = document.getElementById('sbwp-files-tree');
			var settingsForm = document.getElementById('sbwp-settings-form');
			if (!treeEl) return;
			
			// ファイルバックアップチェックボックスの制御
			function toggleFileRelatedSettings() {
				var backupFilesCheckbox = document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_files]"]');
				if (backupFilesCheckbox) {
					var fileRelatedElements = document.querySelectorAll('.sbwp-file-related');
					fileRelatedElements.forEach(function(element) {
						// 親のtr要素を取得
						var row = element.closest('tr');
						if (row) {
						if (backupFilesCheckbox.checked) {
							row.classList.remove('sbwp-hidden');
						} else {
							row.classList.add('sbwp-hidden');
						}
						}
					});
					
					// バックアップボタンの状態を更新
					updateBackupButton();
				}
			}
			
			// 初期状態の設定
			document.addEventListener('DOMContentLoaded', function() {
				toggleFileRelatedSettings();
				
				// チェックボックスの変更を監視
				var backupFilesCheckbox = document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_files]"]');
				if (backupFilesCheckbox) {
					backupFilesCheckbox.addEventListener('change', toggleFileRelatedSettings);
				}
				
				// データベースバックアップチェックボックスの変更を監視
				var backupDatabaseCheckbox = document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_db]"]');
				if (backupDatabaseCheckbox) {
					backupDatabaseCheckbox.addEventListener('change', updateBackupButton);
				}
			});
			var selected = new Set();
			var formBackup = document.getElementById('sbwp-form');
			
			// デバッグ情報を更新する関数
			function updateDebugInfo() {
				var selectedArray = Array.from(selected);
				var selectedFoldersEl = document.getElementById('sbwp-selected-folders');
				var optionsValueEl = document.getElementById('sbwp-options-value');
				
				if (selectedFoldersEl) {
					selectedFoldersEl.textContent = selectedArray.length > 0 ? selectedArray.join(', ') : 'なし';
				}
				
				if (optionsValueEl) {
					// wp-optionsの値をシミュレート（実際の保存値）
					var optionsValue = {
						backup_files: document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_files]"]')?.checked || false,
						target_dir: document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[target_dir]"]')?.value || '',
						selected_folders: selectedArray
					};
					optionsValueEl.textContent = JSON.stringify(optionsValue, null, 2);
				}
			}
			
			// バックアップボタンの有効/無効を制御する関数
			function updateBackupButton() {
				var backupButton = document.getElementById('sbwp-backup-button');
				var backupFilesCheckbox = document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_files]"]');
				var backupDatabaseCheckbox = document.querySelector('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[backup_db]"]');
				
				if (!backupButton) return;
				
				var hasSelection = false;
				
				// データベースバックアップが選択されている場合
				if (backupDatabaseCheckbox && backupDatabaseCheckbox.checked) {
					hasSelection = true;
				}
				
				// ファイルバックアップが選択されている場合（フォルダの選択は問わない）
				if (backupFilesCheckbox && backupFilesCheckbox.checked) {
					hasSelection = true;
				}
				
				// ボタンの有効/無効を設定
				backupButton.disabled = !hasSelection;
				
				if (hasSelection) {
					backupButton.style.opacity = '1';
					backupButton.style.cursor = 'pointer';
				} else {
					backupButton.style.opacity = '0.5';
					backupButton.style.cursor = 'not-allowed';
				}
			}
			function compressSelected(list){
				// 親が含まれていれば子は保存しない（親配下すべて対象）
				var arr = Array.from(list);
				arr.sort();
				var out = [];
				arr.forEach(function(p){
					var isCovered = out.some(function(base){ return p !== base && p.indexOf(base + '/') === 0; });
					if (!isCovered) out.push(p);
				});
				return out;
			}
			// 初期選択（保存済み）
			try {
				var preset = <?php 
					$opts = SBWP_Core::get_options();
					$preset = isset($opts['selected_items']) && is_array($opts['selected_items']) ? array_values(array_map('strval', $opts['selected_items'])) : [];
					echo wp_json_encode($preset);
				?>;
				preset.forEach(function(p){ selected.add(p); });
			} catch(e) {}

			function apiList(path){
				var fd = new FormData();
				fd.append('action','sbwp_list_wpcontent');
				fd.append('nonce','<?php echo esc_js($sbwp_files_nonce); ?>');
				fd.append('path', path || '');
				return fetch(ajaxurl, { method:'POST', body: fd, credentials:'same-origin' })
					.then(function(r){ return r.json(); });
			}

			function makeItemLi(item){
				var li = document.createElement('li');
				var cb = document.createElement('input'); cb.type='checkbox'; cb.dataset.rel = item.rel;
				cb.checked = selected.has(item.rel);
				cb.disabled = false; // 親フォルダは常に有効
				cb.addEventListener('change', function(){
					// 親フォルダは常に有効にしておく
					cb.disabled = false;
					
					if (cb.checked) {
						selected.add(item.rel);
					} else {
						selected.delete(item.rel);
					}
					
					// デバッグ情報を更新
					updateDebugInfo();
					// バックアップボタンの状態を更新
					updateBackupButton();
				});
				var label = document.createElement('label');
				label.textContent = item.name + (item.type==='dir'?'/' :'');
				li.appendChild(cb);
				li.appendChild(label);
				return li;
			}

			function renderTwoLevel(rootItems){
				treeEl.innerHTML = '';
				var ulRoot = document.createElement('ul');
				ulRoot.className = 'sbwp-files-tree';
				rootItems.forEach(function(it){
					var li = makeItemLi(it);
					if (it.type === 'dir') {
						apiList(it.rel).then(function(j){
							if (!j || !j.success) return;
							var children = (j.data.items || []).filter(function(c){ return c.type === 'dir'; });
							if (children.length) {
								var ulChild = document.createElement('ul');
								ulChild.className = 'sbwp-files-tree sbwp-files-tree-child';
								children.forEach(function(ch){ ulChild.appendChild(makeItemLi(ch)); });
								li.appendChild(ulChild);
								// 親フォルダ（themes/, plugins/など）のチェック状態を監視して、子フォルダの無効化を制御
								var parentCb = li.querySelector(':scope > input[type="checkbox"]');
								if (parentCb) {
									// 子フォルダの無効化/有効化を制御する関数
									function toggleChildren(disabled) {
										ulChild.querySelectorAll('input[type="checkbox"]').forEach(function(ch){
											ch.disabled = disabled;
											if (disabled) {
												ch.checked = true;
												ch.style.opacity = '0.5';
												// 子フォルダは選択データから除外（親のみが選択されている状態）
												var rel = ch.dataset.rel || '';
												if (rel) selected.delete(rel);
											} else {
												ch.style.opacity = '1';
												// 子フォルダの元の選択状態を復元
												var rel = ch.dataset.rel || '';
												ch.checked = selected.has(rel);
											}
										});
									}
									
									// 親が既に選択されている場合は子を無効化
									if (parentCb.checked) {
										toggleChildren(true);
									}
									
									// 親フォルダのチェック状態変更を監視
									parentCb.addEventListener('change', function(){
										if (parentCb.checked) {
											// 親が選択された場合、子を無効化
											toggleChildren(true);
										} else {
											// 親が解除された場合、子を有効化
											toggleChildren(false);
										}
										
										// デバッグ情報を更新
										updateDebugInfo();
										// バックアップボタンの状態を更新
										updateBackupButton();
									});
								}
							}
						});
					}
					ulRoot.appendChild(li);
				});
				treeEl.appendChild(ulRoot);
				
				// 初期デバッグ情報を更新
				updateDebugInfo();
				// 初期バックアップボタンの状態を更新
				updateBackupButton();
			}

			// 「今すぐバックアップ」送信時に選択内容をhiddenで付与
			if (formBackup) {
				formBackup.addEventListener('submit', function(){
					Array.from(formBackup.querySelectorAll('input[name="sbwp_selected_items[]"]')).forEach(function(n){ n.remove(); });
					compressSelected(selected).forEach(function(rel){
						var h = document.createElement('input');
						h.type = 'hidden';
						h.name = 'sbwp_selected_items[]';
						h.value = rel;
						formBackup.appendChild(h);
					});
				});
			}

			// 設定保存時にも選択内容をhiddenで送信
			if (settingsForm) {
				settingsForm.addEventListener('submit', function(){
					Array.from(settingsForm.querySelectorAll('input[name="<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[selected_items][]"]')).forEach(function(n){ n.remove(); });
					compressSelected(selected).forEach(function(rel){
						var h = document.createElement('input');
						h.type = 'hidden';
						h.name = '<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>[selected_items][]';
						h.value = rel;
						settingsForm.appendChild(h);
					});
				});
			}

			apiList('').then(function(j){ if (j && j.success) { renderTwoLevel(j.data.items||[]); } });
		})();
		</script>
		<?php
	}

	/**
	 * ファイルバックアップ用のファイル名テンプレート
	 */
	public static function field_files_filename_template() {
		?>
		<code>{db}-{date}-files.zip</code>
		<p class="description">固定: {db}-{date}-files.zip</p>
		<?php
	}

	/**
	 * データベースバックアップの有効/無効チェックボックス
	 */
	public static function field_backup_db_enabled() {
		$opts = SBWP_Core::get_options();
		$checked = !empty($opts['backup_db']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($checked, true); ?> /> データベースをバックアップ
		</label>
		<?php
	}

	/**
	 * ファイルバックアップの有効/無効チェックボックス
	 */
	public static function field_backup_files_enabled() {
		$opts = SBWP_Core::get_options();
		$checked = !empty($opts['backup_files']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($checked, true); ?> /> ファイルをバックアップ
		</label>
		<?php
	}

	/**
	 * ファイル名テンプレート設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_filename_template() {
		?>
		<code>{db}-{date}-db.zip</code>
		<p class="description">固定: {db}-{date}-db.zip</p>
		<?php
	}

	/**
	 * 保存先ディレクトリ設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = SBWP_Core::get_options();
		?>
		<div class="sbwp-target-dir">
			<code><?php echo esc_html(trailingslashit(WP_CONTENT_DIR)); ?></code>
			<?php
				// 保存されている値は既に相対パスなので、そのまま使用
				$rel = !empty($opts['target_dir']) ? ltrim($opts['target_dir'], '/') : SBWP_Core::DEFAULT_DIR_SUFFIX;
			?>
			<input type="text" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[target_dir]" value="<?php echo esc_attr($rel); ?>" class="regular-text code" placeholder="<?php echo esc_attr(SBWP_Core::DEFAULT_DIR_SUFFIX); ?>" />
		</div>
		<p class="description">wp-content 配下の相対パスのみ入力してください（例: <?php echo esc_html(SBWP_Core::DEFAULT_DIR_SUFFIX); ?>）。</p>
		<?php
	}

	/**
	 * 管理画面のメインページをレンダリングする
	 *
	 * @return void
	 */
	public static function render_page() {
		if (!current_user_can('manage_options')) {
			return;
		}

		?>
		<div class="wrap sbwp-wrap">
			<h1>Simple Backup for WP</h1>

			<form id="sbwp-settings-form" class="sbwp-settings-form" method="post" action="options.php">
				<?php settings_fields('sbwp_settings_group'); ?>
				<?php do_settings_sections('sbwp'); ?>
				<?php /* ファイル選択はセクションフィールド側で描画 */ ?>
		<?php submit_button('設定を保存'); ?>
			</form>
			<form id="sbwp-reset-form" class="sbwp-reset-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="sbwp_reset_settings" />
				<?php wp_nonce_field('sbwp_reset_settings', 'sbwp_reset_nonce'); ?>
				<button type="submit" class="button button-secondary" onclick="return confirm('設定を初期状態に戻しますか？\nバックアップファイルは削除されません。');">設定をリセット</button>
			</form>

			<script>
			(function(){
				function updateSuffix(){
					var span = document.getElementById('sbwp_filename_suffix');
					if(!span) return;
					span.textContent = '.zip';
				}
				document.addEventListener('DOMContentLoaded', updateSuffix);
			})();
			</script>

			<hr class="sbwp-divider" />
			
			<h2>バックアップ</h2>
			<form id="sbwp-form" class="sbwp-backup-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="sbwp_backup_now" />
				<?php wp_nonce_field(SBWP_Core::NONCE_ACTION, SBWP_Core::NONCE_NAME); ?>
				<?php submit_button('今すぐバックアップ', 'primary', 'submit', false, ['id' => 'sbwp-backup-button']); ?>
			</form>
			<?php $sbwp_ajax_nonce = wp_create_nonce('sbwp_start_backup'); ?>
			<div id="sbwp-progress-wrap" class="sbwp-progress-wrap">
				<div id="sbwp-progress-message" class="sbwp-progress-message">
					準備中...
				</div>
				<div class="sbwp-progress-container">
					<div class="sbwp-progress-bar-container">
						<div id="sbwp-progress-bar" class="sbwp-progress-bar">
							<div id="sbwp-progress-fill" class="sbwp-progress-fill"></div>
						</div>
						<div id="sbwp-progress-percent" class="sbwp-progress-percent">0%</div>
					</div>
					<div id="sbwp-progress-speed" class="sbwp-progress-speed">&nbsp;</div>
				</div>
			</div>
			<script>
			(function(){
				var form = document.getElementById('sbwp-form');
				if (!form) return;
				var btn = form.querySelector('input[type="submit"],button[type="submit"],.button-primary');
				var wrap = document.getElementById('sbwp-progress-wrap');
				var fill = document.getElementById('sbwp-progress-fill');
				var percent = document.getElementById('sbwp-progress-percent');
				var speed = document.getElementById('sbwp-progress-speed');
				var message = document.getElementById('sbwp-progress-message');
				var timer = null; var lastShown = 0;
				function poll(){
					var url = ajaxurl + '?action=sbwp_progress&_=' + Date.now();
					fetch(url, {credentials:'same-origin'})
					.then(function(r){return r.json();})
					.then(function(j){
						if (!j) return;
						var p = (j.percent||0); var done = !!j.done; var msg = j.message||''; var mbps = j.speed;
						if (p < lastShown) p = lastShown; // 後退防止
						lastShown = p;
						fill.style.width = p + '%';
						percent.textContent = p + '%';
						speed.textContent = (mbps!=null) ? (mbps.toFixed(1)+' MB/s') : '\u00a0';
						if (message && msg) {
							message.textContent = msg;
						}
						if (done) {
							clearInterval(timer); timer = null;
							btn.disabled = false;
							setTimeout(function(){ window.location.reload(); }, 1200);
						}
					})
					.catch(function(){ /* ignore */ });
				}
				form.addEventListener('submit', function(ev){
					ev.preventDefault();
					if (btn) btn.disabled = true;
					if (wrap) wrap.classList.add('sbwp-visible');
					lastShown = 0; fill.style.width = '0%'; percent.textContent = '0%'; speed.textContent = '\u00a0';
					if (message) message.textContent = 'バックアップを開始しています...';
					if (timer) { clearInterval(timer); timer = null; }
					timer = setInterval(poll, 500);
					var fd = new FormData();
					fd.append('action','sbwp_start_backup');
					fd.append('nonce','<?php echo esc_js($sbwp_ajax_nonce); ?>');
					fetch(ajaxurl, {method:'POST', body: fd, credentials:'same-origin'})
					.then(function(r){ return r.json(); })
					.then(function(j){
						if (!j || (j.success!==true)) {
							// エラー時は即ポーリング終了
							if (timer) { clearInterval(timer); timer = null; }
							btn.disabled = false;
						}
					})
					.catch(function(){ if (timer) { clearInterval(timer); timer = null; } btn.disabled=false; });
				});
			})();
			</script>



			<!-- バックアップファイル一覧 -->
			<div class="sbwp-backup-list">
				<h3>バックアップファイル一覧</h3>
				<?php self::render_backup_list(); ?>
			</div>

		</div>
		<?php
	}

	/**
	 * バックアップファイル一覧を表示する
	 *
	 * @return void
	 */
	public static function render_backup_list() {
		$opts = wp_parse_args(get_option(SBWP_Core::OPTION_KEY, []), SBWP_Core::defaults());
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		
		if (!is_dir($backup_dir)) {
			echo '<p>バックアップファイルはありません。</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob($backup_dir . '/*.zip');
		
		if (empty($files)) {
			echo '<p>バックアップファイルはありません。</p>';
			return;
		}


		// ファイルを更新日時でソート（新しい順）- 大規模対応で安定ソート
		usort($files, function($a, $b) {
			$time_a = filemtime($a);
			$time_b = filemtime($b);
			if ($time_a === $time_b) {
				// 同じ時刻の場合はファイル名で自然順序ソート
				return strnatcasecmp($a, $b);
			}
			return $time_b - $time_a;
		});

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'選択したファイルを削除します。よろしいですか？\');" class="sbwp-backup-actions">';
		echo '<input type="hidden" name="action" value="sbwp_delete_selected_backups" />';
		echo wp_nonce_field('sbwp_delete_selected_backups', 'sbwp_delete_selected_nonce', true, false);
		echo '<table class="wp-list-table widefat striped sbwp-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.sbwp-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>ファイル名</th>';
		echo '<th>更新日時</th>';
		echo '<th>サイズ</th>';
		echo '<th>ダウンロード</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ($files as $file) {
			$filename = basename($file);
			$filesize = SBWP_Utilities::format_file_size(filesize($file));
			$filetime = wp_date('Y-m-d H:i:s', filemtime($file));
			$download_url = wp_nonce_url(
				admin_url('admin-post.php?action=sbwp_download_backup&file=' . rawurlencode($filename)),
				'sbwp_download_backup',
				'sbwp_download_nonce'
			);
			echo '<tr>';
			echo '<td><input type="checkbox" class="sbwp-select-file" name="files[]" value="' . esc_attr($filename) . '" /></td>';
			echo '<td><code>' . esc_html($filename) . '</code></td>';
			echo '<td>' . esc_html($filetime) . '</td>';
			echo '<td>' . esc_html($filesize) . '</td>';
			echo '<td><a href="' . esc_url($download_url) . '" class="button button-small">ダウンロード</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="sbwp-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">選択したファイルを削除</button>';
		echo '</div>';
		echo '</form>';
	}

	/**
	 * 管理画面に通知メッセージを表示する
	 *
	 * @return void
	 */
	public static function show_admin_notices() {
		$screen = get_current_screen();
		if ($screen->id !== 'tools_page_sbwp') {
			return;
		}

		// Settings API のメッセージ出力
		settings_errors('sbwp_settings_messages');

		// フラッシュメッセージ（ユーザー別）
		$flash = get_transient('sbwp_flash_'.get_current_user_id());
		if (is_array($flash) && !empty($flash['text'])) {
			$cls = ($flash['type'] ?? 'success') === 'success' ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr($cls) . ' is-dismissible"><p>' . esc_html($flash['text']) . '</p></div>';
			delete_transient('sbwp_flash_'.get_current_user_id());
		}

		if (!empty($_GET['sbwp_error'])): ?>
			<div class="notice notice-error is-dismissible" id="sbwp-error">
				<p><?php echo esc_html(wp_unslash($_GET['sbwp_error'])); ?></p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-error').style.display='none';">
					<span class="screen-reader-text">この通知を非表示にする</span>
				</button>
			</div>
		<?php endif; ?>

		<?php if (!empty($_GET['settings-updated']) && $_GET['settings-updated'] === 'true'): ?>
			<div class="notice notice-success is-dismissible" id="sbwp-settings-saved">
				<p>設定を保存しました。</p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-settings-saved').style.display='none';">
					<span class="screen-reader-text">この通知を非表示にする</span>
				</button>
			</div>
		<?php endif;
	}
}

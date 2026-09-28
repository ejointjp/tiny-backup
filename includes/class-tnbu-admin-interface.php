<?php
/**
 * 管理画面インターフェースクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理画面の表示と設定項目を組み立てるクラス
 *
 * メニューの登録、Settings API による設定フィールドの描画、
 * バックアップ一覧（ローカル / Dropbox）の表示を受け持つ。
 */
class TNBU_Admin_Interface {

	/**
	 * 管理画面のスタイルとスクリプトを読み込む
	 */
	public static function enqueue_admin_assets() {
		$screen = get_current_screen();
		if ( 'tools_page_tnbu' === $screen->id ) {
			$asset_file = plugin_dir_path( __DIR__ ) . 'build/admin.asset.php';
			$asset      = file_exists( $asset_file ) ? require $asset_file : array(
				'dependencies' => array(),
				'version'      => TNBU_Utilities::get_version(),
			);
			$deps       = array_unique( array_merge( $asset['dependencies'], array( 'wp-i18n', 'wp-a11y' ) ) );

			wp_enqueue_style(
				'tnbu-style',
				plugin_dir_url( __DIR__ ) . 'build/admin.css',
				array(),
				$asset['version']
			);
			wp_enqueue_script(
				'tnbu-admin',
				plugin_dir_url( __DIR__ ) . 'build/admin.js',
				$deps,
				$asset['version'],
				true
			);
			// JS翻訳の設定（wp.i18n用）
			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations(
					'tnbu-admin',
					'tiny-backup',
					plugin_dir_path( __DIR__ ) . 'languages'
				);
			}
			// インラインスクリプトでJavaScript変数を設定
			$tnbu_files_nonce = wp_create_nonce( 'tnbu_files_ops' );
			$tnbu_ajax_nonce  = wp_create_nonce( 'tnbu_start_backup' );
			$opts             = TNBU_Core::get_options();
			$preset           = isset( $opts['selected_items'] ) && is_array( $opts['selected_items'] ) ? array_values( array_map( 'strval', $opts['selected_items'] ) ) : array();
			$inline_script    = sprintf(
				'window.tnbuFilesNonce = %s;' . "\n" .
				'window.tnbuAjaxNonce = %s;' . "\n" .
				'window.ajaxurl = %s;' . "\n" .
				'window.tnbuOptionKey = %s;' . "\n" .
				'window.tnbuPresetItems = %s;',
				wp_json_encode( $tnbu_files_nonce ),
				wp_json_encode( $tnbu_ajax_nonce ),
				wp_json_encode( admin_url( 'admin-ajax.php' ) ),
				wp_json_encode( TNBU_Core::OPTION_KEY ),
				wp_json_encode( $preset )
			);
			wp_add_inline_script( 'tnbu-admin', $inline_script, 'before' );

			// 自動バックアップUI：スケジュール選択に応じて曜日/日付/時刻の表示切替
			$auto_backup_script = <<<'JS'
document.addEventListener('DOMContentLoaded', function() {
	document.querySelectorAll('.tnbu-auto-schedule').forEach(function(sel) {
		sel.addEventListener('change', function() {
			var row = this.closest('.tnbu-auto-backup-row');
			var val = this.value;
			var dow = row.querySelector('.tnbu-auto-dow');
			var day = row.querySelector('.tnbu-auto-day');
			var time = row.querySelector('.tnbu-auto-time');
			var maxGen = row.querySelector('.tnbu-auto-max-gen');
			dow.style.display = (val === 'weekly') ? '' : 'none';
			day.style.display = (val === 'monthly') ? '' : 'none';
			time.style.display = (val === '' || val === 'every_minute') ? 'none' : '';
			if (maxGen) {
				// schedule が「無効」以外のときは「保存数」を必ず表示
				maxGen.style.display = (val === '') ? 'none' : '';
			}
		});
	});

	// Dropbox マスタースイッチに連動して詳細フィールド・接続ボックス・手順ガイドを表示/非表示
	var dbxUse = document.getElementById('tnbu-dropbox-use');
	if (dbxUse) {
		var details = document.querySelectorAll('.tnbu-dropbox-detail');
		var sync = function() {
			var on = dbxUse.checked;
			details.forEach(function(el) {
				el.style.display = on ? '' : 'none';
			});
		};
		dbxUse.addEventListener('change', sync);
		sync();
	}
});
JS;
			wp_add_inline_script( 'tnbu-admin', $auto_backup_script, 'after' );
		}
	}

	/**
	 * 管理画面にメニューページを追加する
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_management_page(
			'Tiny Backup',
			'Tiny Backup',
			TNBU_Core::get_capability(),
			'tnbu',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * プラグイン一覧画面にアクションリンクを追加する
	 *
	 * @param array $links 既存のアクションリンク
	 * @return array 更新されたアクションリンク
	 */
	public static function add_plugin_action_links( $links ) {
		// 開けないページへのリンクは出さない（マルチサイトのサイトの管理者など）
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			return $links;
		}
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=tnbu' ) ),
			esc_html__( 'Settings', 'tiny-backup' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}


	/**
	 * 設定フィールドを登録する
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting( 'tnbu_settings_group', TNBU_Core::OPTION_KEY, array( __CLASS__, 'sanitize_settings' ) );
		// 単一セクション（見出しなし）
		add_settings_section( 'tnbu_section_settings', '', '__return_false', 'tnbu' );

		// ファイルバックアップ対象選択セクション
		add_settings_field( 'files_selection', '', array( __CLASS__, 'field_files_selection' ), 'tnbu', 'tnbu_section_files' );

		// 自動バックアップセクション
		add_settings_section( 'tnbu_section_auto', __( 'Auto Backup', 'tiny-backup' ), array( __CLASS__, 'section_auto_description' ), 'tnbu' );
		// マルチサイトのサブサイトではDBバックアップを実行しないので、自動バックアップの行も出さない
		if ( TNBU_Core::is_db_backup_available() ) {
			add_settings_field( 'auto_backup_db', __( 'Database', 'tiny-backup' ), array( __CLASS__, 'field_auto_backup_db' ), 'tnbu', 'tnbu_section_auto' );
		}
		add_settings_field( 'auto_backup_files', _x( 'Files', 'auto backup setting', 'tiny-backup' ), array( __CLASS__, 'field_auto_backup_files' ), 'tnbu', 'tnbu_section_auto' );
		add_settings_field( 'auto_backup_email', __( 'Email notification', 'tiny-backup' ), array( __CLASS__, 'field_auto_backup_email' ), 'tnbu', 'tnbu_section_auto' );

		// Dropbox 連携セクション
		add_settings_section( 'tnbu_section_dropbox', __( 'Dropbox', 'tiny-backup' ), array( __CLASS__, 'section_dropbox_description' ), 'tnbu' );
		// マスタースイッチ（常に表示）
		add_settings_field( 'dropbox_use', __( 'Use Dropbox', 'tiny-backup' ), array( __CLASS__, 'field_dropbox_use' ), 'tnbu', 'tnbu_section_dropbox' );
		// 詳細設定（マスタースイッチ ON 時のみ表示。class で JS から一括トグル）
		$detail_args = array( 'class' => 'tnbu-dropbox-detail' );
		add_settings_field( 'dropbox_app_key', __( 'App key', 'tiny-backup' ), array( __CLASS__, 'field_dropbox_app_key' ), 'tnbu', 'tnbu_section_dropbox', $detail_args );
		add_settings_field( 'dropbox_remote_folder', __( 'Folder', 'tiny-backup' ), array( __CLASS__, 'field_dropbox_remote_folder' ), 'tnbu', 'tnbu_section_dropbox', $detail_args );
		add_settings_field( 'dropbox_options', __( 'Options', 'tiny-backup' ), array( __CLASS__, 'field_dropbox_options' ), 'tnbu', 'tnbu_section_dropbox', $detail_args );

		// 共通設定: 保存先ディレクトリ（固定化のためUI非表示）
	}

	/**
	 * 設定値をサニタイズして検証する
	 *
	 * @param array $input 入力された設定値
	 * @return array サニタイズされた設定値
	 */
	public static function sanitize_settings( $input ) {
		$output = array();
		// filename templates are fixed by code; do not store in options
		$rel                  = isset( $input['target_dir'] ) ? trim( wp_unslash( $input['target_dir'] ) ) : '';
		$rel                  = ltrim( $rel, '/' );
		$output['target_dir'] = ( '' !== $rel ) ? $rel : TNBU_Core::DEFAULT_DIR_SUFFIX;
		// save selected items from settings form (if present)
		$sel                      = isset( $input['selected_items'] ) && is_array( $input['selected_items'] ) ? array_map( 'sanitize_text_field', $input['selected_items'] ) : array();
		$sel                      = array_values(
			array_filter(
				array_map(
					function ( $p ) {
						$p = ltrim( (string) $p, '/' );
						if ( '' === $p || false !== strpos( $p, '..' ) || false !== strpos( $p, "\0" ) ) {
							return '';
						}
						return $p;
					},
					$sel
				)
			)
		);
		$output['selected_items'] = $sel;

		// 自動バックアップ設定のサニタイズ
		$valid_schedules = array( '', 'daily', 'weekly', 'monthly' );
		if ( defined( 'TNBU_CRON_DEBUG' ) && TNBU_CRON_DEBUG ) {
			$valid_schedules[] = 'every_minute';
		}
		foreach ( array( 'auto_backup_db', 'auto_backup_files' ) as $prefix ) {
			$sched                           = isset( $input[ $prefix . '_schedule' ] ) ? sanitize_text_field( $input[ $prefix . '_schedule' ] ) : '';
			$output[ $prefix . '_schedule' ] = in_array( $sched, $valid_schedules, true ) ? $sched : '';

			$time = isset( $input[ $prefix . '_time' ] ) ? sanitize_text_field( $input[ $prefix . '_time' ] ) : '03:00';
			if ( preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $m ) ) {
				$output[ $prefix . '_time' ] = sprintf( '%02d:%s', max( 0, min( 23, (int) $m[1] ) ), ( (int) $m[2] >= 30 ? '30' : '00' ) );
			} else {
				$output[ $prefix . '_time' ] = '03:00';
			}

			$dow                                = isset( $input[ $prefix . '_day_of_week' ] ) ? (int) $input[ $prefix . '_day_of_week' ] : 0;
			$output[ $prefix . '_day_of_week' ] = (string) max( 0, min( 6, $dow ) );

			$day                        = isset( $input[ $prefix . '_day' ] ) ? (int) $input[ $prefix . '_day' ] : 1;
			$output[ $prefix . '_day' ] = (string) max( 1, min( 28, $day ) );
		}

		$max_gen                                  = isset( $input['auto_backup_db_max_generations'] ) ? (int) $input['auto_backup_db_max_generations'] : TNBU_Core::DEFAULT_AUTO_DB_MAX_FILES;
		$output['auto_backup_db_max_generations'] = max( 1, min( 100, $max_gen ) );

		$max_gen                                     = isset( $input['auto_backup_files_max_generations'] ) ? (int) $input['auto_backup_files_max_generations'] : TNBU_Core::DEFAULT_AUTO_FILES_MAX_FILES;
		$output['auto_backup_files_max_generations'] = max( 1, min( 100, $max_gen ) );

		$max_dbx                              = isset( $input['auto_backup_db_max_dropbox'] ) ? (int) $input['auto_backup_db_max_dropbox'] : TNBU_Core::DEFAULT_AUTO_DB_MAX_FILES;
		$output['auto_backup_db_max_dropbox'] = max( 1, min( 100, $max_dbx ) );

		$max_dbx                                 = isset( $input['auto_backup_files_max_dropbox'] ) ? (int) $input['auto_backup_files_max_dropbox'] : TNBU_Core::DEFAULT_AUTO_FILES_MAX_FILES;
		$output['auto_backup_files_max_dropbox'] = max( 1, min( 100, $max_dbx ) );

		$output['auto_backup_email_failure'] = ! empty( $input['auto_backup_email_failure'] );

		// Dropbox 連携
		$app_key = isset( $input['dropbox_app_key'] ) ? sanitize_text_field( $input['dropbox_app_key'] ) : '';
		// App key は英数記号のみ。万一の混入文字を弾く
		$output['dropbox_app_key'] = preg_replace( '/[^A-Za-z0-9_-]/', '', $app_key );

		// 保存先フォルダ名（複数サイトで同一 App を使い回す際の衝突回避用）
		$folder = isset( $input['dropbox_remote_folder'] ) ? sanitize_text_field( $input['dropbox_remote_folder'] ) : '';
		$folder = trim( $folder, "/ \t\n\r\0\x0B" );
		// Dropbox の禁止文字（< > : " / \ | ? * 制御文字）を除去
		$folder = preg_replace( '#[<>:"/\\\\|?*\x00-\x1F]#', '', (string) $folder );
		// 空ならホスト名から派生した既定値にフォールバック
		$output['dropbox_remote_folder'] = '' !== $folder ? $folder : TNBU_Dropbox::default_remote_folder();

		$output['dropbox_keep_local'] = ! empty( $input['dropbox_keep_local'] );
		$output['dropbox_use']        = ! empty( $input['dropbox_use'] );

		return $output;
	}

	/**
	 * ファイルバックアップ対象選択UIを表示
	 */
	public static function field_files_selection() {
		?>
		<div id="tnbu-files-ui" class="tnbu-file-related">
			<div class="tnbu-files-ui">
				<ul id="tnbu-files-tree" class="tnbu-files-tree"></ul>
			</div>
		</div>

		<hr class="tnbu-divider" />
		
		<?php
	}

	/**
	 * 自動バックアップセクションの説明文
	 */
	public static function section_auto_description() {
		echo '<p class="description">' . esc_html__( 'Automatic backups use the same targets as manual backups. Actual execution timing may vary depending on site traffic.', 'tiny-backup' ) . '</p>';
		if ( ! TNBU_Core::is_db_backup_available() ) {
			echo '<p class="description">' . esc_html( TNBU_Core::get_db_backup_unavailable_message() ) . '</p>';
		}
	}

	/**
	 * スケジュール選択肢を返す
	 *
	 * @return array
	 */
	private static function get_schedule_options() {
		$options = array(
			''        => __( 'Disabled', 'tiny-backup' ),
			'daily'   => __( 'Daily', 'tiny-backup' ),
			'weekly'  => __( 'Weekly', 'tiny-backup' ),
			'monthly' => __( 'Monthly', 'tiny-backup' ),
		);
		if ( defined( 'TNBU_CRON_DEBUG' ) && TNBU_CRON_DEBUG ) {
			$options['every_minute'] = __( 'Every Minute (debug)', 'tiny-backup' );
		}
		return $options;
	}

	/**
	 * 時刻選択肢を返す（0〜23時）
	 *
	 * @return array
	 */
	private static function get_time_options() {
		$times = array();
		for ( $h = 0; $h < 24; $h++ ) {
			foreach ( array( '00', '30' ) as $m ) {
				$key           = sprintf( '%02d:%s', $h, $m );
				$times[ $key ] = $key;
			}
		}
		return $times;
	}

	/**
	 * 曜日選択肢を返す
	 *
	 * @return array
	 */
	private static function get_dow_options() {
		return array(
			'0' => __( 'Sunday', 'tiny-backup' ),
			'1' => __( 'Monday', 'tiny-backup' ),
			'2' => __( 'Tuesday', 'tiny-backup' ),
			'3' => __( 'Wednesday', 'tiny-backup' ),
			'4' => __( 'Thursday', 'tiny-backup' ),
			'5' => __( 'Friday', 'tiny-backup' ),
			'6' => __( 'Saturday', 'tiny-backup' ),
		);
	}

	/**
	 * 自動バックアップ行（スケジュール＋時刻＋曜日/日付）をレンダリング
	 *
	 * @param string $prefix 設定キーのプレフィックス（'auto_backup_db' or 'auto_backup_files'）
	 */
	private static function render_auto_backup_row( $prefix ) {
		$opts     = TNBU_Core::get_options();
		$opt_key  = TNBU_Core::OPTION_KEY;
		$schedule = $opts[ $prefix . '_schedule' ] ?? '';
		$time     = $opts[ $prefix . '_time' ] ?? '03';
		$dow      = $opts[ $prefix . '_day_of_week' ] ?? '0';
		$day      = $opts[ $prefix . '_day' ] ?? '1';
		?>
		<div class="tnbu-auto-backup-row" data-prefix="<?php echo esc_attr( $prefix ); ?>">
			<select name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $prefix . '_schedule' ); ?>]" class="tnbu-auto-schedule">
				<?php foreach ( self::get_schedule_options() as $val => $label ) : ?>
					<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $schedule, $val ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<span class="tnbu-auto-dow" <?php echo 'weekly' !== $schedule ? 'style="display:none;"' : ''; ?>>
				<select name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $prefix . '_day_of_week' ); ?>]">
					<?php foreach ( self::get_dow_options() as $val => $label ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $dow, $val ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</span>

			<span class="tnbu-auto-day" <?php echo 'monthly' !== $schedule ? 'style="display:none;"' : ''; ?>>
				<select name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $prefix . '_day' ); ?>]">
					<?php for ( $d = 1; $d <= 28; $d++ ) : ?>
						<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $day, (string) $d ); ?>><?php echo esc_html( $d ); ?></option>
					<?php endfor; ?>
				</select>
				<?php echo esc_html__( 'day', 'tiny-backup' ); ?>
			</span>

			<span class="tnbu-auto-time" <?php echo ( '' === $schedule || 'every_minute' === $schedule ) ? 'style="display:none;"' : ''; ?>>
				<select name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $prefix . '_time' ); ?>]">
					<?php foreach ( self::get_time_options() as $val => $label ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $time, $val ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</span>

			<?php
			$max_key     = $prefix . '_max_generations';
			$max_dbx_key = $prefix . '_max_dropbox';
			$default_max = ( 'auto_backup_db' === $prefix )
				? TNBU_Core::DEFAULT_AUTO_DB_MAX_FILES
				: TNBU_Core::DEFAULT_AUTO_FILES_MAX_FILES;
			$max_val     = isset( $opts[ $max_key ] ) ? (int) $opts[ $max_key ] : $default_max;
			$max_dbx_val = isset( $opts[ $max_dbx_key ] ) ? (int) $opts[ $max_dbx_key ] : $default_max;
			$dropbox_on  = TNBU_Dropbox::is_connected();
			?>
			<span class="tnbu-auto-max-gen" <?php echo '' === $schedule ? 'style="display:none;"' : ''; ?>>
				<?php echo esc_html__( 'Max files to keep', 'tiny-backup' ); ?>:
				<?php if ( $dropbox_on ) : ?>
					<label class="tnbu-auto-max-gen-item">
						<?php echo esc_html__( 'Server', 'tiny-backup' ); ?>
						<input
							type="number"
							name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $max_key ); ?>]"
							value="<?php echo esc_attr( (string) $max_val ); ?>"
							min="1"
							max="100"
							step="1"
							class="small-text" />
					</label>
					<label class="tnbu-auto-max-gen-item">
						<?php echo esc_html__( 'Dropbox', 'tiny-backup' ); ?>
						<input
							type="number"
							name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $max_dbx_key ); ?>]"
							value="<?php echo esc_attr( (string) $max_dbx_val ); ?>"
							min="1"
							max="100"
							step="1"
							class="small-text" />
					</label>
				<?php else : ?>
					<input
						type="number"
						name="<?php echo esc_attr( $opt_key ); ?>[<?php echo esc_attr( $max_key ); ?>]"
						value="<?php echo esc_attr( (string) $max_val ); ?>"
						min="1"
						max="100"
						step="1"
						class="small-text" />
				<?php endif; ?>
			</span>
		</div>
		<?php
	}

	/**
	 * DB自動バックアップ設定フィールド
	 */
	public static function field_auto_backup_db() {
		self::render_auto_backup_row( 'auto_backup_db' );
	}

	/**
	 * ファイル自動バックアップ設定フィールド
	 */
	public static function field_auto_backup_files() {
		self::render_auto_backup_row( 'auto_backup_files' );
	}

	/**
	 * メール通知設定フィールド（失敗時のみ）
	 */
	public static function field_auto_backup_email() {
		$opts    = TNBU_Core::get_options();
		$key     = TNBU_Core::OPTION_KEY;
		$email   = get_option( 'admin_email' );
		$failure = ! empty( $opts['auto_backup_email_failure'] );
		?>
		<label>
			<input type="hidden" name="<?php echo esc_attr( $key ); ?>[auto_backup_email_failure]" value="0" />
			<input type="checkbox" name="<?php echo esc_attr( $key ); ?>[auto_backup_email_failure]" value="1" <?php checked( $failure ); ?> />
			<?php echo esc_html__( 'Email me when a backup fails', 'tiny-backup' ); ?>
		</label>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
				/* translators: %s: admin email address */
					__( 'Notifications go to %s', 'tiny-backup' ),
					$email
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Dropbox セクションの説明文（セットアップ手順ガイド）
	 */
	public static function section_dropbox_description() {
		$redirect_uri = TNBU_Dropbox::get_redirect_uri();
		$console_url  = 'https://www.dropbox.com/developers/apps';
		$allowed_html = array(
			'a'      => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
			'strong' => array(),
			'code'   => array(),
		);
		?>
		<details class="tnbu-dropbox-guide tnbu-dropbox-detail">
			<summary><?php echo esc_html__( 'How to set up Dropbox (click to expand)', 'tiny-backup' ); ?></summary>
			<p class="description">
				<?php echo esc_html__( 'Send backups to your own Dropbox account. Setup is free and requires no review by Dropbox.', 'tiny-backup' ); ?>
			</p>

			<ol class="tnbu-dropbox-steps">
				<li>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: Dropbox App Console URL */
							__( 'Open the <a href="%s" target="_blank" rel="noopener noreferrer">Dropbox App Console</a> and click <strong>Create app</strong>.', 'tiny-backup' ),
							esc_url( $console_url )
						),
						$allowed_html
					);
					?>
				</li>
				<li>
					<?php echo esc_html__( 'Choose the following options:', 'tiny-backup' ); ?>
					<ul>
						<li><?php echo wp_kses( __( 'Choose an API: <strong>Scoped access</strong>', 'tiny-backup' ), $allowed_html ); ?></li>
						<li><?php echo wp_kses( __( 'Type of access: <strong>App folder</strong>', 'tiny-backup' ), $allowed_html ); ?></li>
						<li><?php echo esc_html__( 'Name: anything you like (e.g. "MySite Backup")', 'tiny-backup' ); ?></li>
					</ul>
				</li>
				<li>
					<?php echo wp_kses( __( 'On the app\'s <strong>Settings</strong> tab, paste the URL below into <strong>OAuth 2 Redirect URIs</strong> and click <strong>Add</strong>:', 'tiny-backup' ), $allowed_html ); ?>
					<p><code class="tnbu-dropbox-redirect-uri"><?php echo esc_html( $redirect_uri ); ?></code></p>
					<p class="description">
						<?php echo esc_html__( 'Tip: To reuse one Dropbox app across multiple WordPress sites, repeat this step for each site\'s redirect URI. Each site uploads to its own subfolder inside the app folder, so backups never collide.', 'tiny-backup' ); ?>
					</p>
				</li>
				<li>
					<?php echo wp_kses( __( 'Open the <strong>Permissions</strong> tab and tick the following scopes, then click <strong>Submit</strong>:', 'tiny-backup' ), $allowed_html ); ?>
					<ul>
						<li><code>files.content.write</code></li>
						<li><code>files.content.read</code></li>
						<li><code>files.metadata.read</code></li>
						<li><code>account_info.read</code></li>
					</ul>
				</li>
				<li>
					<?php echo wp_kses( __( 'Back on the <strong>Settings</strong> tab, copy the <strong>App key</strong>, paste it below, and click <strong>Save Settings</strong>.', 'tiny-backup' ), $allowed_html ); ?>
				</li>
				<li>
					<?php echo wp_kses( __( 'Finally, click <strong>Connect to Dropbox</strong> below and authorize the app on Dropbox.', 'tiny-backup' ), $allowed_html ); ?>
				</li>
			</ol>
		</details>
		<?php
	}

	/**
	 * Dropbox を使うかのマスタースイッチ
	 */
	public static function field_dropbox_use() {
		$opts = TNBU_Core::get_options();
		$key  = TNBU_Core::OPTION_KEY;
		$on   = ! empty( $opts['dropbox_use'] );
		?>
		<label>
			<input type="hidden" name="<?php echo esc_attr( $key ); ?>[dropbox_use]" value="0" />
			<input type="checkbox" id="tnbu-dropbox-use" name="<?php echo esc_attr( $key ); ?>[dropbox_use]" value="1" <?php checked( $on ); ?> />
			<?php echo esc_html__( 'Send backups to Dropbox', 'tiny-backup' ); ?>
		</label>
		<p class="description">
			<?php echo esc_html__( 'Disabling this keeps your Dropbox app key and connection, but stops uploading new backups.', 'tiny-backup' ); ?>
		</p>
		<?php
	}

	/**
	 * Dropbox App key 入力フィールド
	 */
	public static function field_dropbox_app_key() {
		$opts = TNBU_Core::get_options();
		$key  = isset( $opts['dropbox_app_key'] ) ? (string) $opts['dropbox_app_key'] : '';
		?>
		<input type="text"
			name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[dropbox_app_key]"
			value="<?php echo esc_attr( $key ); ?>"
			class="regular-text code"
			placeholder="abcd1234efgh5678" />
		<p class="description"><?php echo esc_html__( 'Paste the App key shown in your Dropbox app settings.', 'tiny-backup' ); ?></p>
		<?php
	}

	/**
	 * Dropbox 内の保存先フォルダ名フィールド
	 */
	public static function field_dropbox_remote_folder() {
		$opts    = TNBU_Core::get_options();
		$default = TNBU_Dropbox::default_remote_folder();
		$folder  = isset( $opts['dropbox_remote_folder'] ) ? (string) $opts['dropbox_remote_folder'] : $default;
		?>
		<input type="text"
			name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[dropbox_remote_folder]"
			value="<?php echo esc_attr( $folder ); ?>"
			class="regular-text code"
			placeholder="<?php echo esc_attr( $default ); ?>" />
		<p class="description">
			<?php echo esc_html__( 'Subfolder name inside your Dropbox app folder. Defaults to your site host so that the same Dropbox app can be safely shared across multiple sites.', 'tiny-backup' ); ?>
		</p>
		<?php
	}

	/**
	 * Dropbox 動作オプション（同時保存）
	 */
	public static function field_dropbox_options() {
		$opts       = TNBU_Core::get_options();
		$key        = TNBU_Core::OPTION_KEY;
		$keep_local = ! empty( $opts['dropbox_keep_local'] );
		?>
		<label>
			<input type="hidden" name="<?php echo esc_attr( $key ); ?>[dropbox_keep_local]" value="0" />
			<input type="checkbox" name="<?php echo esc_attr( $key ); ?>[dropbox_keep_local]" value="1" <?php checked( $keep_local ); ?> />
			<?php echo esc_html__( 'Also keep a local copy on the server', 'tiny-backup' ); ?>
		</label>
		<p class="description"><?php echo esc_html__( 'When unchecked, local backup files are deleted right after they are uploaded to Dropbox.', 'tiny-backup' ); ?></p>
		<?php
	}

	/**
	 * Dropbox 接続/切断ボタンを描画する（フォーム外で表示するため設定ページ本体から呼ぶ）
	 */
	public static function render_dropbox_connection_box() {
		$connected = TNBU_Dropbox::is_connected();
		$opts      = TNBU_Core::get_options();
		$has_key   = ! empty( $opts['dropbox_app_key'] );
		?>
		<div class="tnbu-dropbox-connection tnbu-dropbox-detail" style="margin-top:1rem;">
			<?php if ( $connected ) : ?>
				<p>
					<strong><?php echo esc_html__( 'Status:', 'tiny-backup' ); ?></strong>
					<?php
					$email = TNBU_Dropbox::get_connected_account_email();
					echo esc_html(
						sprintf(
						/* translators: %s: Dropbox account email */
							__( 'Connected as %s', 'tiny-backup' ),
							'' !== $email ? $email : __( '(unknown)', 'tiny-backup' )
						)
					);
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
					<input type="hidden" name="action" value="tnbu_dropbox_disconnect" />
					<?php wp_nonce_field( 'tnbu_dropbox_disconnect', 'tnbu_dropbox_disconnect_nonce' ); ?>
					<button type="submit" class="button-link button-link-delete"
						onclick="return confirm('<?php echo esc_js( __( 'Disconnect from Dropbox?', 'tiny-backup' ) ); ?>');">
						<?php echo esc_html__( 'Disconnect from Dropbox', 'tiny-backup' ); ?>
					</button>
				</form>
			<?php else : ?>
				<p>
					<strong><?php echo esc_html__( 'Status:', 'tiny-backup' ); ?></strong>
					<?php echo esc_html__( 'Not connected', 'tiny-backup' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="tnbu_dropbox_connect" />
					<?php wp_nonce_field( 'tnbu_dropbox_connect', 'tnbu_dropbox_connect_nonce' ); ?>
					<button type="submit" class="button button-primary" <?php disabled( ! $has_key ); ?>>
						<?php echo esc_html__( 'Connect to Dropbox', 'tiny-backup' ); ?>
					</button>
					<?php if ( ! $has_key ) : ?>
						<span class="description"><?php echo esc_html__( 'Save the App key first.', 'tiny-backup' ); ?></span>
					<?php endif; ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * バックアップファイルの保存先を設定するフィールドを出力
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = TNBU_Core::get_options();
		?>
		<div class="tnbu-target-dir">
			<code><?php echo esc_html( trailingslashit( WP_CONTENT_DIR ) ); ?></code>
			<?php
				// 保存されている値は既に相対パスなので、そのまま使用
				$rel = ! empty( $opts['target_dir'] ) ? ltrim( $opts['target_dir'], '/' ) : TNBU_Core::DEFAULT_DIR_SUFFIX;
			?>
			<input type="text" name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[target_dir]" value="<?php echo esc_attr( $rel ); ?>" class="regular-text code" placeholder="<?php echo esc_attr( TNBU_Core::DEFAULT_DIR_SUFFIX ); ?>" />
		</div>
		<p class="description"><?php echo esc_html( __( 'Enter a relative path under wp-content (e.g. ', 'tiny-backup' ) . TNBU_Core::DEFAULT_DIR_SUFFIX . ')' ); ?></p>
		<?php
	}

	/**
	 * 管理画面のメインページをレンダリングする
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			return;
		}

		?>
		<div class="wrap tnbu-wrap">
			<h1><?php echo 'Tiny Backup'; ?></h1>

			<form id="tnbu-settings-form" class="tnbu-settings-form" method="post" action="options.php">
				<h3><?php echo esc_html( __( 'Choose what to backup from your uploads folder.', 'tiny-backup' ) ); ?></h3>
				<?php self::field_files_selection(); ?>

				<?php settings_fields( 'tnbu_settings_group' ); ?>
				<?php do_settings_sections( 'tnbu' ); ?>
				<?php submit_button( __( 'Save Settings', 'tiny-backup' ) ); ?>
			</form>

			<?php
			// Dropbox の接続/切断ボタンは別 form として表示（設定保存とは独立した admin-post 経由）
			self::render_dropbox_connection_box();
			?>


			<hr class="tnbu-divider" />
			
			<h2><?php echo esc_html( __( 'Run backup now', 'tiny-backup' ) ); ?></h2>
			<p class="tnbu-backup-buttons">
				<?php if ( TNBU_Core::is_db_backup_available() ) : ?>
					<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="db"><?php echo esc_html( __( 'Database backup', 'tiny-backup' ) ); ?></button>
				<?php endif; ?>
				<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="files"><?php echo esc_html( __( 'Files backup', 'tiny-backup' ) ); ?></button>
			</p>
			<?php if ( ! TNBU_Core::is_db_backup_available() ) : ?>
				<p class="description"><?php echo esc_html( TNBU_Core::get_db_backup_unavailable_message() ); ?></p>
			<?php endif; ?>
			<div id="tnbu-progress-wrap" class="tnbu-progress-wrap">
				<div id="tnbu-progress-message" class="tnbu-progress-message">
					<div id="tnbu-progress-spinner" class="tnbu-progress-spinner"></div>
					<span><?php echo esc_html( __( 'Preparing', 'tiny-backup' ) . '...' ); ?></span>
				</div>
			</div>

			<hr class="tnbu-divider" />

			<!-- バックアップファイル一覧 -->
			<div class="tnbu-backup-list">
				<h2><?php echo esc_html( _x( 'Backup files', 'section title', 'tiny-backup' ) ); ?></h2>
				<?php
				$save_dir = TNBU_Core::get_backup_dir();
				?>
				<p class="description"><?php echo esc_html( __( 'Backup destination: ', 'tiny-backup' ) ); ?><code><?php echo esc_html( $save_dir ); ?></code></p>
				<?php self::render_backup_list(); ?>
			</div>

			<?php if ( TNBU_Dropbox::is_connected() ) : ?>
				<hr class="tnbu-divider" />
				<div class="tnbu-backup-list tnbu-dropbox-list">
					<h2><?php echo esc_html__( 'Backup files on Dropbox', 'tiny-backup' ); ?></h2>
					<?php
					$dbx_opts   = TNBU_Core::get_options();
					$dbx_folder = isset( $dbx_opts['dropbox_remote_folder'] ) ? trim( (string) $dbx_opts['dropbox_remote_folder'], "/ \t\n\r\0\x0B" ) : '';
					?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: configured folder name */
							esc_html__( 'Saved in the Apps folder in your Dropbox, under the subfolder: %s', 'tiny-backup' ),
							'<code>' . esc_html( $dbx_folder ) . '</code>'
						);
						?>
					</p>
					<?php self::render_dropbox_backup_list(); ?>
				</div>
			<?php endif; ?>

		</div>
		<?php
	}

	/**
	 * バックアップファイル一覧を表示する
	 *
	 * @return void
	 */
	public static function render_backup_list() {
		$backup_dir = TNBU_Core::get_backup_dir();

		if ( ! is_dir( $backup_dir ) ) {
			echo '<p>' . esc_html( __( 'No backup files found', 'tiny-backup' ) ) . '</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob( $backup_dir . '/*.zip' );

		if ( empty( $files ) ) {
			echo '<p>' . esc_html( __( 'No backup files found', 'tiny-backup' ) ) . '</p>';
			return;
		}

		// ファイルを更新日時でソート（新しい順）- 大規模対応で安定ソート
		usort(
			$files,
			function ( $a, $b ) {
				$time_a = filemtime( $a );
				$time_b = filemtime( $b );
				if ( $time_b === $time_a ) {
					// 同じ時刻の場合はファイル名で自然順序ソート
					return strnatcasecmp( $a, $b );
				}
				return $time_b - $time_a;
			}
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete the selected files. Are you sure?', 'tiny-backup' ) ) . '\');" class="tnbu-backup-actions">';
		echo '<input type="hidden" name="action" value="tnbu_delete_selected_backups" />';
		wp_nonce_field( 'tnbu_delete_selected_backups', 'tnbu_delete_selected_nonce' );
		echo '<table class="wp-list-table widefat striped tnbu-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.tnbu-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>' . esc_html( __( 'File name', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Modified', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Size', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Download', 'tiny-backup' ) ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ( $files as $file ) {
			$filename     = basename( $file );
			$filesize     = TNBU_Utilities::format_file_size( filesize( $file ) );
			$filetime     = wp_date( 'Y-m-d H:i:s', filemtime( $file ) );
			$download_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=tnbu_download_backup&file=' . rawurlencode( $filename ) ),
				'tnbu_download_backup',
				'tnbu_download_nonce'
			);
			echo '<tr>';
			echo '<td><input type="checkbox" class="tnbu-select-file" name="files[]" value="' . esc_attr( $filename ) . '" /></td>';
			echo '<td><code>' . esc_html( $filename ) . '</code></td>';
			echo '<td>' . esc_html( $filetime ) . '</td>';
			echo '<td>' . esc_html( $filesize ) . '</td>';
			echo '<td><a href="' . esc_url( $download_url ) . '" class="button button-small">' . esc_html( __( 'Download', 'tiny-backup' ) ) . '</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="tnbu-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">' . esc_html( __( 'Delete selected files', 'tiny-backup' ) ) . '</button>';
		echo '</div>';
		echo '</form>';
	}

	/**
	 * Dropbox 上のバックアップファイル一覧を表示する
	 *
	 * @return void
	 */
	public static function render_dropbox_backup_list() {
		$files = TNBU_Dropbox::list_files();
		if ( is_wp_error( $files ) ) {
			echo '<p class="notice notice-error" style="padding:0.5rem 1rem;">' . esc_html(
				sprintf(
					/* translators: %s: error message */
					__( 'Could not load Dropbox files: %s', 'tiny-backup' ),
					$files->get_error_message()
				)
			) . '</p>';
			return;
		}
		if ( empty( $files ) ) {
			echo '<p>' . esc_html__( 'No backup files found on Dropbox', 'tiny-backup' ) . '</p>';
			return;
		}

		// server_modified の新しい順にソート
		usort(
			$files,
			function ( $a, $b ) {
				return strcmp( $b['server_modified'], $a['server_modified'] );
			}
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete the selected files from Dropbox. Are you sure?', 'tiny-backup' ) ) . '\');" class="tnbu-backup-actions">';
		echo '<input type="hidden" name="action" value="tnbu_dropbox_delete_selected" />';
		wp_nonce_field( 'tnbu_dropbox_delete_selected', 'tnbu_dropbox_delete_nonce' );
		echo '<table class="wp-list-table widefat striped tnbu-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.tnbu-select-dropbox-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>' . esc_html__( 'File name', 'tiny-backup' ) . '</th>';
		echo '<th>' . esc_html__( 'Modified', 'tiny-backup' ) . '</th>';
		echo '<th>' . esc_html__( 'Size', 'tiny-backup' ) . '</th>';
		echo '<th>' . esc_html__( 'Download', 'tiny-backup' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $files as $f ) {
			$filename = (string) $f['name'];
			if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
				// .zip 以外のゴミは表示しない
				continue;
			}
			$size = TNBU_Utilities::format_file_size( (int) $f['size'] );
			// server_modified は ISO 8601（UTC）。WP のタイムゾーンで表示
			$ts       = strtotime( (string) $f['server_modified'] );
			$modified = $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : (string) $f['server_modified'];
			$dl_url   = wp_nonce_url(
				admin_url( 'admin-post.php?action=tnbu_dropbox_download&file=' . rawurlencode( $filename ) ),
				'tnbu_dropbox_download',
				'tnbu_dropbox_download_nonce'
			);
			echo '<tr>';
			echo '<td><input type="checkbox" class="tnbu-select-dropbox-file" name="files[]" value="' . esc_attr( $filename ) . '" /></td>';
			echo '<td><code>' . esc_html( $filename ) . '</code></td>';
			echo '<td>' . esc_html( $modified ) . '</td>';
			echo '<td>' . esc_html( $size ) . '</td>';
			echo '<td><a href="' . esc_url( $dl_url ) . '" class="button button-small">' . esc_html__( 'Download', 'tiny-backup' ) . '</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="tnbu-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">' . esc_html__( 'Delete selected files', 'tiny-backup' ) . '</button>';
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
		if ( 'tools_page_tnbu' !== $screen->id ) {
			return;
		}

		// 保存先の状態（書き込めない / 定数の誤り / Webから読める）
		$allowed_html = array(
			'p'      => array(),
			'strong' => array(),
			'code'   => array(),
			'pre'    => array(),
		);
		foreach ( TNBU_Storage::get_admin_notices() as $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . '">' . wp_kses( $notice['html'], $allowed_html ) . '</div>';
		}

		// Settings API のメッセージ出力。「ツール」配下のページはコアが settings_errors() を呼ばないので、ここで呼ぶ。
		// 引数を付けると、options.php が general で登録する「設定を保存しました。」が絞り込みで落ちる。
		settings_errors();

		// フラッシュメッセージ（ユーザー別）
		$flash = get_transient( 'tnbu_flash_' . get_current_user_id() );
		if ( is_array( $flash ) && ! empty( $flash['text'] ) ) {
			$cls = ( $flash['type'] ?? 'success' ) === 'success' ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( $flash['text'] ) . '</p></div>';
			delete_transient( 'tnbu_flash_' . get_current_user_id() );
		}
	}
}

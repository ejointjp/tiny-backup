<?php
/**
 * プログレス管理クラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * バックアップ処理の進捗を管理するクラス
 *
 * 進捗メッセージ・完了状態・転送速度を transient に保存し、
 * 管理画面のポーリングから参照できるようにする。
 */
class TNBU_Progress_Manager {

	/**
	 * バックアップ処理の進捗メッセージと完了状態を保存
	 */
	public static function set_progress( $message, $done = false, $mbps = null ) {
		$payload = array(
			'message' => (string) $message,
			'done'    => (bool) $done,
			'speed'   => null === $mbps ? null : (float) $mbps,
		);
		set_transient( 'tnbu_progress_' . get_current_user_id(), $payload, 300 );
	}

	/**
	 * 現在のバックアップ処理の進捗状況を取得
	 */
	public static function get_progress() {
		$payload = get_transient( 'tnbu_progress_' . get_current_user_id() );
		if ( ! is_array( $payload ) ) {
			$payload = array(
				'message' => __( 'Idle', 'tiny-backup' ),
				'done'    => false,
				'speed'   => null,
			);
		}
		return $payload;
	}

	/**
	 * プログレス状態をクリアする
	 */
	public static function clear_progress() {
		delete_transient( 'tnbu_progress_' . get_current_user_id() );
	}

	/**
	 * 段階的なプログレス更新（テキストベース）
	 */
	public static function update_progress_range( $current, $total, $base_message, $message, $mbps = null ) {
		if ( $total <= 0 ) {
			$final_message = $base_message . ' - ' . $message;
		} else {
			$final_message = $base_message . ' - ' . $message . " ({$current}/{$total})";
		}
		self::set_progress( $final_message, false, $mbps );
	}
}

/**
 * Tiny Backup - Admin JavaScript
 */

import './admin.css';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

( function () {
	'use strict';

	// グローバル変数
	const selected = new Set();
	const fileTree = document.getElementById( 'tnbu-files-tree' );
	const settingsForm = document.getElementById( 'tnbu-settings-form' );

	function removeNotice( id ) {
		const previous = document.getElementById( id );
		if ( previous ) {
			previous.remove();
		}
	}

	/**
	 * 管理画面標準の通知を、指定した要素のすぐ下に出す
	 *
	 * @param {string}  id     通知の要素ID。同じIDの通知は置き換える。
	 * @param {Element} anchor この要素の直後に出す。
	 * @param {string}  text   文言。textContentで入れる（HTMLとして解釈させない）。
	 * @param {string}  type   'error' | 'warning'
	 */
	function showNotice( id, anchor, text, type ) {
		removeNotice( id );

		const notice = document.createElement( 'div' );
		notice.id = id;
		notice.className = 'notice notice-' + type + ' inline is-dismissible';
		const paragraph = document.createElement( 'p' );
		paragraph.textContent = text;
		notice.append( paragraph );
		anchor.after( notice );

		// common.jsが閉じるボタンを付ける
		if ( window.jQuery ) {
			window.jQuery( document ).trigger( 'wp-notice-added' );
		}
		// 目で追っていなくても気づけるよう、スクリーンリーダーにも読み上げさせる
		speak( text, 'error' === type ? 'assertive' : 'polite' );
	}

	function compressSelected( list ) {
		// 親が含まれていれば子は保存しない（親配下すべて対象）
		const selectedItems = Array.from( list );
		selectedItems.sort();
		const compressedItems = [];
		for ( let i = 0; i < selectedItems.length; i++ ) {
			const currentItem = selectedItems[ i ];
			let isChild = false;
			for ( let j = 0; j < compressedItems.length; j++ ) {
				if ( currentItem.startsWith( compressedItems[ j ] + '/' ) ) {
					isChild = true;
					break;
				}
			}
			if ( ! isChild ) {
				compressedItems.push( currentItem );
			}
		}
		return compressedItems;
	}

	function makeItemLi( item ) {
		const listItem = document.createElement( 'li' );
		const checkbox = document.createElement( 'input' );
		checkbox.type = 'checkbox';
		checkbox.dataset.rel = item.rel;
		checkbox.checked = selected.has( item.rel );
		checkbox.disabled = false;
		checkbox.addEventListener( 'change', function () {
			checkbox.disabled = false;

			if ( checkbox.checked ) {
				selected.add( item.rel );
			} else {
				selected.delete( item.rel );
			}
		} );
		const label = document.createElement( 'label' );
		label.textContent = item.name + ( item.type === 'dir' ? '/' : '' );
		listItem.appendChild( checkbox );
		listItem.appendChild( label );
		return listItem;
	}

	// 応答をステータスと中身の組にして返す。失敗してもrejectしない
	function apiList( path ) {
		const requestData = new FormData();
		requestData.append( 'action', 'tnbu_list_wpcontent' );
		requestData.append( 'nonce', window.tnbuFilesNonce || '' );
		requestData.append( 'path', path || '' );
		return fetch( window.ajaxurl || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			body: requestData,
			credentials: 'same-origin',
		} )
			.then( function ( r ) {
				// JSONでない応答（PHPの致命的エラーやゲートウェイのエラー画面）でもステータスは残す
				return r.json().then(
					function ( responseData ) {
						return { status: r.status, responseData };
					},
					function () {
						return { status: r.status, responseData: null };
					}
				);
			} )
			.catch( function () {
				// 応答そのものが届かなかった（通信断など）
				return { status: 0, responseData: null };
			} );
	}

	// 一覧の取得で、サーバーが文言を返さなかったとき（通信断、PHPの致命的エラー、ゲートウェイのエラー画面など）の文言
	function getListFallbackMessage( status ) {
		if ( ! status ) {
			return __(
				'Could not connect to the server. Check your network connection, then reload the page and try again.',
				'tiny-backup'
			);
		}
		return sprintf(
			/* translators: %d: HTTP status code */
			__(
				'Could not load the contents of the uploads folder (HTTP %d). Reload the page and try again.',
				'tiny-backup'
			),
			status
		);
	}

	function renderTwoLevel( rootItems ) {
		fileTree.innerHTML = '';
		const rootList = document.createElement( 'ul' );
		rootList.className = 'tnbu-files-tree';

		// uploadsフォルダそのものを親として追加
		const uploadsItem = {
			name: 'uploads',
			rel: 'uploads',
			type: 'dir',
		};
		const uploadsLi = makeItemLi( uploadsItem );

		// 子リスト（uploads直下）
		const childList = document.createElement( 'ul' );
		childList.className = 'tnbu-files-tree tnbu-files-tree-child';
		rootItems.forEach( function ( it ) {
			childList.appendChild( makeItemLi( it ) );
		} );
		uploadsLi.appendChild( childList );

		// uploads チェック時に子を全選択＆操作不可にする
		const uploadsCheckbox = uploadsLi.querySelector(
			':scope > input[type="checkbox"]'
		);
		const toggleChildren = function ( disabled ) {
			childList
				.querySelectorAll( 'input[type="checkbox"]' )
				.forEach( function ( ch ) {
					ch.disabled = disabled;
					if ( disabled ) {
						ch.checked = true;
						ch.style.opacity = '0.5';
						const rel = ch.dataset.rel || '';
						if ( rel ) {
							selected.delete( rel );
						}
					} else {
						ch.style.opacity = '1';
						const rel = ch.dataset.rel || '';
						ch.checked = selected.has( rel );
					}
				} );
		};

		// 初期状態：保存済みの選択がなければデフォルトでuploadsを選択
		if ( selected.size === 0 ) {
			selected.add( 'uploads' );
			uploadsCheckbox.checked = true;
		}

		if ( uploadsCheckbox.checked ) {
			toggleChildren( true );
		}

		uploadsCheckbox.addEventListener( 'change', function () {
			if ( uploadsCheckbox.checked ) {
				selected.add( 'uploads' );
			} else {
				selected.delete( 'uploads' );
			}
			toggleChildren( uploadsCheckbox.checked );
		} );

		rootList.appendChild( uploadsLi );
		fileTree.appendChild( rootList );
	}

	// 設定保存時にも選択内容をhiddenで送信
	if ( settingsForm ) {
		settingsForm.addEventListener( 'submit', function () {
			Array.from(
				settingsForm.querySelectorAll(
					'input[name="' +
						window.tnbuOptionKey +
						'[selected_items][]"]'
				)
			).forEach( function ( n ) {
				n.remove();
			} );
			compressSelected( selected ).forEach( function ( rel ) {
				const h = document.createElement( 'input' );
				h.type = 'hidden';
				h.name = window.tnbuOptionKey + '[selected_items][]';
				h.value = rel;
				settingsForm.appendChild( h );
			} );
		} );
	}

	// 初期選択（保存済み）
	if ( window.tnbuPresetItems && window.tnbuPresetItems.length > 0 ) {
		window.tnbuPresetItems.forEach( function ( p ) {
			selected.add( p );
		} );
	}

	// ファイルツリーの初期化
	if ( fileTree ) {
		apiList( '' ).then( function ( result ) {
			const responseData = result.responseData;
			if (
				responseData &&
				responseData.success &&
				responseData.data &&
				responseData.data.items
			) {
				renderTwoLevel( responseData.data.items );
				return;
			}
			// 何も出さないと、ツリーが空のまま押しても何も起きない画面になる。サーバーが返した文言を優先する
			const data =
				responseData && responseData.data ? responseData.data : {};
			// ツリーの枠（.tnbu-files-ui）の直後に出す
			showNotice(
				'tnbu-files-notice',
				fileTree.parentElement,
				data.message || getListFallbackMessage( result.status ),
				'error'
			);
		} );
	}

	// プログレス表示・バックアップ実行機能
	function initBackupButtons() {
		const buttons = document.querySelectorAll( '.tnbu-backup-trigger' );
		if ( ! buttons.length ) {
			return;
		}

		const buttonRow = buttons[ 0 ].parentElement;
		const wrap = document.getElementById( 'tnbu-progress-wrap' );
		const message = document.getElementById( 'tnbu-progress-message' );
		const messageText = message ? message.querySelector( 'span' ) : null;
		const spinner = document.getElementById( 'tnbu-progress-spinner' );
		const noticeId = 'tnbu-backup-notice';
		let timer = null;

		function setAllButtonsDisabled( disabled ) {
			buttons.forEach( function ( b ) {
				b.disabled = disabled;
				b.style.opacity = disabled ? '0.5' : '1';
				b.style.cursor = disabled ? 'not-allowed' : 'pointer';
			} );
		}

		function setProgressText( text ) {
			if ( messageText ) {
				messageText.textContent = text;
			}
		}

		function stopPolling() {
			if ( timer ) {
				clearInterval( timer );
				timer = null;
			}
		}

		// 進捗の文言だけを更新する。成否は開始リクエストの応答で判定する
		// （サーバーは失敗時や、ファイルの圧縮を終えた時点でもdone=trueを書くため、ここでは判定できない）
		function poll() {
			const url =
				window.ajaxurl + '?action=tnbu_progress&_=' + Date.now();
			fetch( url, { credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( responseData ) {
					// 開始リクエストの応答が先に届いていたら、結果の表示を古い進捗で上書きしない
					if ( ! timer || ! responseData || ! responseData.message ) {
						return;
					}
					setProgressText( responseData.message );
				} )
				.catch( function () {
					// 取れなかった回は次のポーリングで取り直す。成否の通知は開始リクエストの応答で出す
				} );
		}

		// サーバーが文言を返さなかったとき（通信断、PHPの致命的エラー、ゲートウェイのタイムアウトなど）の文言
		function getFallbackMessage( status ) {
			if ( ! status ) {
				return __(
					'Could not connect to the server. Check your network connection, then reload the page and try again.',
					'tiny-backup'
				);
			}
			// 504と524（Cloudflare）はゲートウェイが待ちきれなかっただけで、バックアップは続いていることがある
			if ( 504 === status || 524 === status ) {
				return sprintf(
					/* translators: %d: HTTP status code */
					__(
						'The server did not respond in time (HTTP %d). The backup may still be running. Wait a few minutes, then reload the page and check the backup files.',
						'tiny-backup'
					),
					status
				);
			}
			return sprintf(
				/* translators: %d: HTTP status code */
				__(
					'The server returned an unexpected response (HTTP %d). Reload the page, check the backup files, and try again if needed.',
					'tiny-backup'
				),
				status
			);
		}

		function startBackup( backupType, clickedBtn ) {
			const originalText = clickedBtn.textContent;
			setAllButtonsDisabled( true );
			const backing = __( 'Backing up', 'tiny-backup' ) + '...';
			clickedBtn.textContent = backing;
			removeNotice( noticeId );

			if ( wrap ) {
				wrap.classList.add( 'tnbu-visible' );
			}
			if ( spinner ) {
				spinner.classList.add( 'tnbu-visible' );
			}
			setProgressText( __( 'Starting backup', 'tiny-backup' ) + '...' );

			stopPolling();
			timer = setInterval( poll, 500 );

			const requestData = new FormData();
			requestData.append( 'action', 'tnbu_start_backup' );
			requestData.append( 'nonce', window.tnbuAjaxNonce || '' );
			requestData.append( 'backup_type', backupType );

			// ファイルバックアップの場合、選択された項目を送信
			if ( backupType === 'files' ) {
				const compressedSelectedItems = compressSelected( selected );
				compressedSelectedItems.forEach( function ( rel ) {
					requestData.append( 'tnbu_selected_items[]', rel );
				} );
			}

			fetch( window.ajaxurl, {
				method: 'POST',
				body: requestData,
				credentials: 'same-origin',
			} )
				.then( function ( r ) {
					// JSONでない応答（PHPの致命的エラーやゲートウェイのエラー画面）でもステータスは残す
					return r.json().then(
						function ( responseData ) {
							return { status: r.status, responseData };
						},
						function () {
							return { status: r.status, responseData: null };
						}
					);
				} )
				.catch( function () {
					// 応答そのものが届かなかった（通信断など）
					return { status: 0, responseData: null };
				} )
				.then( function ( result ) {
					stopPolling();
					if ( spinner ) {
						spinner.classList.remove( 'tnbu-visible' );
					}
					const responseData = result.responseData;
					const data =
						responseData && responseData.data
							? responseData.data
							: {};

					if ( responseData && responseData.success === true ) {
						// 一覧と完了の通知（フラッシュメッセージ）を出すために再読み込みする
						setProgressText( '✓ ' + ( data.message || '' ) );
						setTimeout( function () {
							window.location.reload();
						}, 1200 );
						return;
					}

					setAllButtonsDisabled( false );
					clickedBtn.textContent = originalText;
					if ( wrap ) {
						wrap.classList.remove( 'tnbu-visible' );
					}
					// サーバーが返した文言を優先する
					showNotice(
						noticeId,
						buttonRow,
						data.message || getFallbackMessage( result.status ),
						data.type === 'warning' ? 'warning' : 'error'
					);
				} );
		}

		buttons.forEach( function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				const backupType = btn.dataset.backupType;
				if ( backupType ) {
					startBackup( backupType, btn );
				}
			} );
		} );
	}

	// 初期化（フッター読み込み時はDOMContentLoaded済みの場合があるため即時実行）
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initBackupButtons();
		} );
	} else {
		initBackupButtons();
	}

	// グローバルに公開する関数（必要に応じて）
	window.TNBU_Admin = {
		selected,
	};
} )();

/**
 * Tiny Backup - Admin JavaScript
 */

import './admin.css';
import { __ } from '@wordpress/i18n';

( function () {
	'use strict';

	// グローバル変数
	const selected = new Set();
	const fileTree = document.getElementById( 'tnbu-files-tree' );
	const settingsForm = document.getElementById( 'tnbu-settings-form' );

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

	function apiList( path ) {
		const requestData = new FormData();
		requestData.append( 'action', 'tnbu_list_wpcontent' );
		requestData.append( 'nonce', window.tnbuFilesNonce || '' );
		requestData.append( 'path', path || '' );
		return fetch( window.ajaxurl || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			body: requestData,
			credentials: 'same-origin',
		} ).then( function ( r ) {
			return r.json();
		} );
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
		apiList( '' ).then( function ( responseData ) {
			if (
				responseData &&
				responseData.success &&
				responseData.data &&
				responseData.data.items
			) {
				renderTwoLevel( responseData.data.items );
			}
		} );
	}

	// プログレス表示・バックアップ実行機能
	function initBackupButtons() {
		const buttons = document.querySelectorAll( '.tnbu-backup-trigger' );
		if ( ! buttons.length ) {
			return;
		}

		const wrap = document.getElementById( 'tnbu-progress-wrap' );
		const message = document.getElementById( 'tnbu-progress-message' );
		const spinner = document.getElementById( 'tnbu-progress-spinner' );
		let timer = null;

		function setAllButtonsDisabled( disabled ) {
			buttons.forEach( function ( b ) {
				b.disabled = disabled;
				b.style.opacity = disabled ? '0.5' : '1';
				b.style.cursor = disabled ? 'not-allowed' : 'pointer';
			} );
		}

		function poll() {
			const url =
				window.ajaxurl + '?action=tnbu_progress&_=' + Date.now();
			fetch( url, { credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( responseData ) {
					if ( ! responseData ) {
						return;
					}
					const done = !! responseData.done;
					const statusMessage = responseData.message || '';

					if ( message && statusMessage ) {
						if ( spinner ) {
							spinner.classList.add( 'tnbu-visible' );
						}
						const textSpan = message.querySelector( 'span' );
						if ( textSpan ) {
							textSpan.textContent = statusMessage;
						} else {
							message.innerHTML =
								'<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' +
								statusMessage +
								'</span>';
						}
					}

					if ( done ) {
						clearInterval( timer );
						timer = null;
						setAllButtonsDisabled( false );
						if ( spinner ) {
							spinner.classList.remove( 'tnbu-visible' );
						}
						if ( message ) {
							message.innerHTML =
								'<span>✓ ' + statusMessage + '</span>';
						}
						setTimeout( function () {
							window.location.reload();
						}, 1200 );
					}
				} )
				.catch( function () {
					/* ignore */
				} );
		}

		function startBackup( backupType, clickedBtn ) {
			const originalText = clickedBtn.textContent;
			setAllButtonsDisabled( true );
			const backing = __( 'Backing up', 'tiny-backup' ) + '...';
			clickedBtn.textContent = backing;

			if ( wrap ) {
				wrap.classList.add( 'tnbu-visible' );
			}
			if ( spinner ) {
				spinner.classList.add( 'tnbu-visible' );
			}
			if ( message ) {
				const textSpan = message.querySelector( 'span' );
				const starting = __( 'Starting backup', 'tiny-backup' ) + '...';
				if ( textSpan ) {
					textSpan.textContent = starting;
				} else {
					message.innerHTML =
						'<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' +
						starting +
						'</span>';
				}
			}

			if ( timer ) {
				clearInterval( timer );
				timer = null;
			}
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
					return r.json();
				} )
				.then( function ( responseData ) {
					if ( ! responseData || responseData.success !== true ) {
						if ( timer ) {
							clearInterval( timer );
							timer = null;
						}
						setAllButtonsDisabled( false );
						clickedBtn.textContent = originalText;
						if ( spinner ) {
							spinner.classList.remove( 'tnbu-visible' );
						}
						if ( message ) {
							const failed = __( 'Backup failed', 'tiny-backup' );
							// サーバから返却されたエラーメッセージを優先表示
							const detail =
								responseData &&
								responseData.data &&
								responseData.data.message
									? responseData.data.message
									: '';
							const text = detail
								? failed + ': ' + detail
								: failed;
							message.innerHTML =
								'<span style="color: #d63638; font-weight: bold;">✗ ' +
								text.replace( /</g, '&lt;' ) +
								'</span>';
						}
					}
				} )
				.catch( function () {
					if ( timer ) {
						clearInterval( timer );
						timer = null;
					}
					setAllButtonsDisabled( false );
					clickedBtn.textContent = originalText;
					if ( spinner ) {
						spinner.classList.remove( 'tnbu-visible' );
					}
					if ( message ) {
						const neterr = __(
							'Network error occurred',
							'tiny-backup'
						);
						message.innerHTML =
							'<span style="color: #d63638; font-weight: bold;">✗ ' +
							neterr +
							'</span>';
					}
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

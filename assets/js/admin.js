/**
 * Tiny Backup - Admin JavaScript
 */

(function() {
    'use strict';

    // グローバル変数
    var selected = new Set();
    var fileTree = document.getElementById('tnbu-files-tree');
    var settingsForm = document.getElementById('tnbu-settings-form');
    var backupForm = document.getElementById('tnbu-form');

    // ファイルバックアップチェックボックスの制御
    function toggleFileRelatedSettings() {
        var backupFilesCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_files]"]');
        if (backupFilesCheckbox) {
            var fileRelatedElements = document.querySelectorAll('.tnbu-file-related');
            fileRelatedElements.forEach(function(element) {
                // 親のtr要素を取得
                var row = element.closest('tr');
                if (row) {
                    if (backupFilesCheckbox.checked) {
                        row.classList.remove('tnbu-hidden');
                    } else {
                        row.classList.add('tnbu-hidden');
                    }
                }
            });
            
            // バックアップボタンの状態を更新
            updateBackupButton();
        }
    }
    
    
    // バックアップボタンの有効/無効を制御する関数
    function updateBackupButton() {
        var backupButton = document.getElementById('tnbu-backup-button');
        var backupFilesCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_files]"]');
        var backupDatabaseCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_db]"]');
        
        if (!backupButton) return;
        
        var hasValidSelection = false;
        
        // データベースバックアップが選択されている場合
        if (backupDatabaseCheckbox && backupDatabaseCheckbox.checked) {
            hasValidSelection = true;
        }
        
        // ファイルバックアップが選択されている場合（フォルダの選択は問わない）
        if (backupFilesCheckbox && backupFilesCheckbox.checked) {
            hasValidSelection = true;
        }
        
        // ボタンの有効/無効を設定
        backupButton.disabled = !hasValidSelection;
        
        if (hasValidSelection) {
            backupButton.style.opacity = '1';
            backupButton.style.cursor = 'pointer';
        } else {
            backupButton.style.opacity = '0.5';
            backupButton.style.cursor = 'not-allowed';
        }
    }

    function compressSelected(list){
        // 親が含まれていれば子は保存しない（親配下すべて対象）
        var selectedItems = Array.from(list);
        selectedItems.sort();
        var compressedItems = [];
        for (var i = 0; i < selectedItems.length; i++) {
            var currentItem = selectedItems[i];
            var isChild = false;
            for (var j = 0; j < compressedItems.length; j++) {
                if (currentItem.startsWith(compressedItems[j] + '/')) {
                    isChild = true;
                    break;
                }
            }
            if (!isChild) {
                compressedItems.push(currentItem);
            }
        }
        return compressedItems;
    }

    function makeItemLi(item){
        var listItem = document.createElement('li');
        var checkbox = document.createElement('input'); checkbox.type='checkbox'; checkbox.dataset.rel = item.rel;
        checkbox.checked = selected.has(item.rel);
        checkbox.disabled = false; // 親フォルダは常に有効
        checkbox.addEventListener('change', function(){
            // 親フォルダは常に有効にしておく
            checkbox.disabled = false;
            
            if (checkbox.checked) {
                selected.add(item.rel);
            } else {
                selected.delete(item.rel);
            }
            
            // バックアップボタンの状態を更新
            updateBackupButton();
        });
        var label = document.createElement('label');
        label.textContent = item.name + (item.type==='dir'?'/' :'');
        listItem.appendChild(checkbox);
        listItem.appendChild(label);
        return listItem;
    }

    function apiList(path) {
        var requestData = new FormData();
        requestData.append('action', 'tnbu_list_wpcontent');
        requestData.append('nonce', window.tnbuFilesNonce || '');
        requestData.append('path', path || '');
        return fetch(window.ajaxurl || '/wp-admin/admin-ajax.php', { method:'POST', body: requestData, credentials:'same-origin' })
            .then(function(r){ return r.json(); });
    }

    function renderTwoLevel(rootItems){
        fileTree.innerHTML = '';
        var rootList = document.createElement('ul');
        rootList.className = 'tnbu-files-tree';
        rootItems.forEach(function(it){
            var listItem = makeItemLi(it);
            if (it.type === 'dir') {
                apiList(it.rel).then(function(responseData){
                    if (!responseData || !responseData.success) return;
                    var children = (responseData.data.items || []).filter(function(c){ return c.type === 'dir'; });
                    if (children.length) {
                        var childList = document.createElement('ul');
                        childList.className = 'tnbu-files-tree tnbu-files-tree-child';
                        children.forEach(function(ch){ childList.appendChild(makeItemLi(ch)); });
                        listItem.appendChild(childList);
                        // 親フォルダ（themes/, plugins/など）のチェック状態を監視して、子フォルダの無効化を制御
                        var parentCheckbox = listItem.querySelector(':scope > input[type="checkbox"]');
                        if (parentCheckbox) {
                            // 子フォルダの無効化/有効化を制御する関数
                            function toggleChildren(disabled) {
                                childList.querySelectorAll('input[type="checkbox"]').forEach(function(ch){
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
                            if (parentCheckbox.checked) {
                                toggleChildren(true);
                            }
                            
                            // 親フォルダのチェック状態変更を監視
                            parentCheckbox.addEventListener('change', function(){
                                if (parentCheckbox.checked) {
                                    // 親が選択された場合、子を無効化
                                    toggleChildren(true);
                                } else {
                                    // 親が解除された場合、子を有効化
                                    toggleChildren(false);
                                }
                                
                                // バックアップボタンの状態を更新
                                updateBackupButton();
                            });
                        }
                    }
                });
            }
            rootList.appendChild(listItem);
        });
        fileTree.appendChild(rootList);
        
        // 初期バックアップボタンの状態を更新
        updateBackupButton();
    }


    // 旧フォーム送信は廃止。選択内容はAJAXリクエストに付与する。

    // 設定保存時にも選択内容をhiddenで送信
    if (settingsForm) {
        settingsForm.addEventListener('submit', function(){
            Array.from(settingsForm.querySelectorAll('input[name="' + window.tnbuOptionKey + '[selected_items][]"]')).forEach(function(n){ n.remove(); });
            compressSelected(selected).forEach(function(rel){
                var h = document.createElement('input');
                h.type = 'hidden';
                h.name = window.tnbuOptionKey + '[selected_items][]';
                h.value = rel;
                settingsForm.appendChild(h);
            });
        });
    }

    // 初期選択（保存済み）
    if (window.tnbuPresetItems && window.tnbuPresetItems.length > 0) {
        window.tnbuPresetItems.forEach(function(p){ selected.add(p); });
    }

    // ファイルツリーの初期化
    if (fileTree) {
        apiList('').then(function(responseData){
            if (responseData && responseData.success && responseData.data && responseData.data.items) {
                renderTwoLevel(responseData.data.items);
            }
        });
    }


    // プログレス表示機能
    function initProgressDisplay() {
        var __ = (window.wp && window.wp.i18n && window.wp.i18n.__) ? window.wp.i18n.__ : function(s){ return s; };
        var btn = document.getElementById('tnbu-backup-button');
        if (!btn) return;
        var wrap = document.getElementById('tnbu-progress-wrap');
        var message = document.getElementById('tnbu-progress-message');
        var spinner = document.getElementById('tnbu-progress-spinner');
        var timer = null;
        var originalButtonText = btn ? (btn.value || btn.textContent) : '';
        
        function poll() {
            var url = window.ajaxurl + '?action=tnbu_progress&_=' + Date.now();
            fetch(url, {credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(responseData) {
                    if (!responseData) return;
                    var done = !!responseData.done;
                    var statusMessage = responseData.message || '';
                    
                    if (message && statusMessage) {
                        // スピナーを表示してメッセージを更新
                        if (spinner) {
                            spinner.classList.add('tnbu-visible');
                        }
                        var textSpan = message.querySelector('span');
                        if (textSpan) {
                            textSpan.textContent = statusMessage;
                        } else {
                            message.innerHTML = '<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' + statusMessage + '</span>';
                        }
                    }
                    
                    if (done) {
                        clearInterval(timer);
                        timer = null;
                        if (btn) {
                            btn.disabled = false;
                            btn.value = originalButtonText;
                            btn.textContent = originalButtonText;
                        }
                        if (spinner) spinner.classList.remove('tnbu-visible');
                        // 完了時はスピナーを非表示にしてチェックマークを表示
                        if (message) {
                            message.innerHTML = '<span>✓ ' + statusMessage + '</span>';
                        }
                        setTimeout(function() { window.location.reload(); }, 1200);
                    }
                })
                .catch(function() { /* ignore */ });
        }
        
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            if (btn) {
                btn.disabled = true;
                var backing = __('Backing up', 'tiny-backup') + '...';
                btn.value = backing;
                btn.textContent = backing;
            }
            if (wrap) wrap.classList.add('tnbu-visible');
            if (spinner) spinner.classList.add('tnbu-visible');
            if (message) {
                var textSpan = message.querySelector('span');
                var starting = __('Starting backup', 'tiny-backup') + '...';
                if (textSpan) {
                    textSpan.textContent = starting;
                } else {
                    message.innerHTML = '<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' + starting + '</span>';
                }
            }
            
            if (timer) {
                clearInterval(timer);
                timer = null;
            }
            timer = setInterval(poll, 500);
            
            var requestData = new FormData();
            requestData.append('action', 'tnbu_start_backup');
            requestData.append('nonce', window.tnbuAjaxNonce || '');
            // 選択された項目を送信（親優先で圧縮）
            var compressedSelectedItems = compressSelected(selected);
            compressedSelectedItems.forEach(function(rel){
                requestData.append('tnbu_selected_items[]', rel);
            });
            
            // 現在のフォームの設定値を送信（バックアップ実行前に保存するため）
            var backupDbCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_db]"]');
            var backupFilesCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_files]"]');
            if (backupDbCheckbox) {
                requestData.append('tnbu_backup_db', backupDbCheckbox.checked ? '1' : '0');
            }
            if (backupFilesCheckbox) {
                requestData.append('tnbu_backup_files', backupFilesCheckbox.checked ? '1' : '0');
            }
            fetch(window.ajaxurl, {method: 'POST', body: requestData, credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(responseData) {
                    if (!responseData || (responseData.success !== true)) {
                        // エラー時は即ポーリング終了
                        if (timer) {
                            clearInterval(timer);
                            timer = null;
                        }
                        if (btn) {
                            btn.disabled = false;
                            btn.value = originalButtonText;
                            btn.textContent = originalButtonText;
                        }
                        if (spinner) spinner.classList.remove('tnbu-visible');
                        if (message) {
                            var failed = __('Backup failed', 'tiny-backup');
                            message.innerHTML = '<span style="color: #d63638; font-weight: bold;">✗ ' + failed + '</span>';
                        }
                    }
                })
                .catch(function() {
                    if (timer) {
                        clearInterval(timer);
                        timer = null;
                    }
                    if (btn) {
                        btn.disabled = false;
                        btn.value = originalButtonText;
                        btn.textContent = originalButtonText;
                    }
                    if (spinner) spinner.classList.remove('tnbu-visible');
                    if (message) {
                        var neterr = __('Network error occurred', 'tiny-backup');
                        message.innerHTML = '<span style="color: #d63638; font-weight: bold;">✗ ' + neterr + '</span>';
                    }
                });
        });
    }

    // 初期化
    document.addEventListener('DOMContentLoaded', function() {
        // ファイル関連設定の初期化
        toggleFileRelatedSettings();
        
        // チェックボックスの変更を監視
        var backupFilesCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_files]"]');
        if (backupFilesCheckbox) {
            backupFilesCheckbox.addEventListener('change', toggleFileRelatedSettings);
        }
        
        // データベースバックアップチェックボックスの変更を監視
        var backupDatabaseCheckbox = document.querySelector('input[name="' + window.tnbuOptionKey + '[backup_db]"]');
        if (backupDatabaseCheckbox) {
            backupDatabaseCheckbox.addEventListener('change', updateBackupButton);
        }
        
        // プログレス表示の初期化
        initProgressDisplay();
    });

    // グローバルに公開する関数（必要に応じて）
    window.TNBU_Admin = {
        updateBackupButton: updateBackupButton,
        selected: selected
    };

})();

/**
 * Simple Backup for WP - Admin JavaScript
 */

(function() {
    'use strict';

    // グローバル変数
    var selected = new Set();
    var fileTree = document.getElementById('sbwp-files-tree');
    var settingsForm = document.getElementById('sbwp-settings-form');
    var backupForm = document.getElementById('sbwp-form');
    
    if (!fileTree) return;

    // ファイルバックアップチェックボックスの制御
    function toggleFileRelatedSettings() {
        var backupFilesCheckbox = document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_files]"]');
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
    
    // デバッグ情報を更新する関数
    function updateDebugInfo() {
        var selectedFolders = Array.from(selected);
        var selectedFoldersEl = document.getElementById('sbwp-selected-folders');
        var optionsValueEl = document.getElementById('sbwp-options-value');
        
        if (selectedFoldersEl) {
            selectedFoldersEl.textContent = selectedFolders.length > 0 ? selectedFolders.join(', ') : 'なし';
        }
        
        if (optionsValueEl) {
            // wp-optionsの値をシミュレート（実際の保存値）
            var optionsValue = {
                backup_files: document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_files]"]')?.checked || false,
                target_dir: document.querySelector('input[name="' + window.sbwpOptionKey + '[target_dir]"]')?.value || '',
                selected_folders: selectedFolders
            };
            optionsValueEl.textContent = JSON.stringify(optionsValue, null, 2);
        }
    }
    
    // バックアップボタンの有効/無効を制御する関数
    function updateBackupButton() {
        var backupButton = document.getElementById('sbwp-backup-button');
        var backupFilesCheckbox = document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_files]"]');
        var backupDatabaseCheckbox = document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_db]"]');
        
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
            
            // デバッグ情報を更新
            updateDebugInfo();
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
        requestData.append('action', 'sbwp_list_wpcontent');
        requestData.append('nonce', window.sbwpFilesNonce || '');
        requestData.append('path', path || '');
        return fetch(window.ajaxurl || '/wp-admin/admin-ajax.php', { method:'POST', body: requestData, credentials:'same-origin' })
            .then(function(r){ return r.json(); });
    }

    function renderTwoLevel(rootItems){
        fileTree.innerHTML = '';
        var rootList = document.createElement('ul');
        rootList.className = 'sbwp-files-tree';
        rootItems.forEach(function(it){
            var listItem = makeItemLi(it);
            if (it.type === 'dir') {
                apiList(it.rel).then(function(responseData){
                    if (!responseData || !responseData.success) return;
                    var children = (responseData.data.items || []).filter(function(c){ return c.type === 'dir'; });
                    if (children.length) {
                        var childList = document.createElement('ul');
                        childList.className = 'sbwp-files-tree sbwp-files-tree-child';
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
                                
                                // デバッグ情報を更新
                                updateDebugInfo();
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
        
        // 初期デバッグ情報を更新
        updateDebugInfo();
        // 初期バックアップボタンの状態を更新
        updateBackupButton();
    }

    // 初期状態の設定
    document.addEventListener('DOMContentLoaded', function() {
        toggleFileRelatedSettings();
        
        // チェックボックスの変更を監視
        var backupFilesCheckbox = document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_files]"]');
        if (backupFilesCheckbox) {
            backupFilesCheckbox.addEventListener('change', toggleFileRelatedSettings);
        }
        
        // データベースバックアップチェックボックスの変更を監視
        var backupDatabaseCheckbox = document.querySelector('input[name="' + window.sbwpOptionKey + '[backup_db]"]');
        if (backupDatabaseCheckbox) {
            backupDatabaseCheckbox.addEventListener('change', updateBackupButton);
        }
    });

    // 「今すぐバックアップ」送信時に選択内容をhiddenで付与
    if (backupForm) {
        backupForm.addEventListener('submit', function(){
            Array.from(backupForm.querySelectorAll('input[name="sbwp_selected_items[]"]')).forEach(function(n){ n.remove(); });
            var compressed = compressSelected(selected);
            compressed.forEach(function(rel){
                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'sbwp_selected_items[]';
                hidden.value = rel;
                backupForm.appendChild(hidden);
            });
        });
    }

    // 設定保存時にも選択内容をhiddenで送信
    if (settingsForm) {
        settingsForm.addEventListener('submit', function(){
            Array.from(settingsForm.querySelectorAll('input[name="' + window.sbwpOptionKey + '[selected_items][]"]')).forEach(function(n){ n.remove(); });
            compressSelected(selected).forEach(function(rel){
                var h = document.createElement('input');
                h.type = 'hidden';
                h.name = window.sbwpOptionKey + '[selected_items][]';
                h.value = rel;
                settingsForm.appendChild(h);
            });
        });
    }

    // 初期選択（保存済み）
    if (window.sbwpPresetItems && window.sbwpPresetItems.length > 0) {
        window.sbwpPresetItems.forEach(function(p){ selected.add(p); });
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
        var form = document.getElementById('sbwp-form');
        if (!form) return;
        
        var btn = form.querySelector('input[type="submit"],button[type="submit"],.button-primary');
        var wrap = document.getElementById('sbwp-progress-wrap');
        var fill = document.getElementById('sbwp-progress-fill');
        var percent = document.getElementById('sbwp-progress-percent');
        var speed = document.getElementById('sbwp-progress-speed');
        var message = document.getElementById('sbwp-progress-message');
        var timer = null;
        var lastShown = 0;
        
        function poll() {
            var url = window.ajaxurl + '?action=sbwp_progress&_=' + Date.now();
            fetch(url, {credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(responseData) {
                    if (!responseData) return;
                    var progress = (responseData.percent || 0);
                    var done = !!responseData.done;
                    var statusMessage = responseData.message || '';
                    var transferSpeed = responseData.speed;
                    if (progress < lastShown) progress = lastShown; // 後退防止
                    lastShown = progress;
                    fill.style.width = progress + '%';
                    percent.textContent = progress + '%';
                    speed.textContent = (transferSpeed != null) ? (transferSpeed.toFixed(1) + ' MB/s') : '\u00a0';
                    if (message && statusMessage) {
                        message.textContent = statusMessage;
                    }
                    if (done) {
                        clearInterval(timer);
                        timer = null;
                        btn.disabled = false;
                        setTimeout(function() { window.location.reload(); }, 1200);
                    }
                })
                .catch(function() { /* ignore */ });
        }
        
        form.addEventListener('submit', function(ev) {
            ev.preventDefault();
            if (btn) btn.disabled = true;
            if (wrap) wrap.classList.add('sbwp-visible');
            lastShown = 0;
            fill.style.width = '0%';
            percent.textContent = '0%';
            speed.textContent = '\u00a0';
            if (message) message.textContent = 'バックアップを開始しています...';
            if (timer) {
                clearInterval(timer);
                timer = null;
            }
            timer = setInterval(poll, 500);
            
            var requestData = new FormData();
            requestData.append('action', 'sbwp_start_backup');
            requestData.append('nonce', window.sbwpAjaxNonce || '');
            fetch(window.ajaxurl, {method: 'POST', body: requestData, credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(responseData) {
                    if (!responseData || (responseData.success !== true)) {
                        // エラー時は即ポーリング終了
                        if (timer) {
                            clearInterval(timer);
                            timer = null;
                        }
                        btn.disabled = false;
                    }
                })
                .catch(function() {
                    if (timer) {
                        clearInterval(timer);
                        timer = null;
                    }
                    btn.disabled = false;
                });
        });
    }

    // 初期化
    document.addEventListener('DOMContentLoaded', function() {
        initProgressDisplay();
    });

    // グローバルに公開する関数（必要に応じて）
    window.SBWP_Admin = {
        updateDebugInfo: updateDebugInfo,
        updateBackupButton: updateBackupButton,
        selected: selected
    };

})();

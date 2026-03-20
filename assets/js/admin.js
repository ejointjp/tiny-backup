/**
 * Tiny Backup - Admin JavaScript
 */

(function () {
  "use strict";

  // グローバル変数
  var selected = new Set();
  var fileTree = document.getElementById("tnbu-files-tree");
  var settingsForm = document.getElementById("tnbu-settings-form");

  function compressSelected(list) {
    // 親が含まれていれば子は保存しない（親配下すべて対象）
    var selectedItems = Array.from(list);
    selectedItems.sort();
    var compressedItems = [];
    for (var i = 0; i < selectedItems.length; i++) {
      var currentItem = selectedItems[i];
      var isChild = false;
      for (var j = 0; j < compressedItems.length; j++) {
        if (currentItem.startsWith(compressedItems[j] + "/")) {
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

  function makeItemLi(item) {
    var listItem = document.createElement("li");
    var checkbox = document.createElement("input");
    checkbox.type = "checkbox";
    checkbox.dataset.rel = item.rel;
    checkbox.checked = selected.has(item.rel);
    checkbox.disabled = false;
    checkbox.addEventListener("change", function () {
      checkbox.disabled = false;

      if (checkbox.checked) {
        selected.add(item.rel);
      } else {
        selected.delete(item.rel);
      }
    });
    var label = document.createElement("label");
    label.textContent = item.name + (item.type === "dir" ? "/" : "");
    listItem.appendChild(checkbox);
    listItem.appendChild(label);
    return listItem;
  }

  function apiList(path) {
    var requestData = new FormData();
    requestData.append("action", "tnbu_list_wpcontent");
    requestData.append("nonce", window.tnbuFilesNonce || "");
    requestData.append("path", path || "");
    return fetch(window.ajaxurl || "/wp-admin/admin-ajax.php", {
      method: "POST",
      body: requestData,
      credentials: "same-origin",
    }).then(function (r) {
      return r.json();
    });
  }

  function renderTwoLevel(rootItems) {
    fileTree.innerHTML = "";
    var rootList = document.createElement("ul");
    rootList.className = "tnbu-files-tree";
    rootItems.forEach(function (it) {
      var listItem = makeItemLi(it);
      if (it.type === "dir") {
        apiList(it.rel).then(function (responseData) {
          if (!responseData || !responseData.success) return;
          var children = (responseData.data.items || []).filter(function (c) {
            return c.type === "dir";
          });
          if (children.length) {
            var childList = document.createElement("ul");
            childList.className = "tnbu-files-tree tnbu-files-tree-child";
            children.forEach(function (ch) {
              childList.appendChild(makeItemLi(ch));
            });
            listItem.appendChild(childList);
            var parentCheckbox = listItem.querySelector(
              ':scope > input[type="checkbox"]',
            );
            if (parentCheckbox) {
              var toggleChildren = function(disabled) {
                childList
                  .querySelectorAll('input[type="checkbox"]')
                  .forEach(function (ch) {
                    ch.disabled = disabled;
                    if (disabled) {
                      ch.checked = true;
                      ch.style.opacity = "0.5";
                      var rel = ch.dataset.rel || "";
                      if (rel) selected.delete(rel);
                    } else {
                      ch.style.opacity = "1";
                      var rel = ch.dataset.rel || "";
                      ch.checked = selected.has(rel);
                    }
                  });
              };

              if (parentCheckbox.checked) {
                toggleChildren(true);
              }

              parentCheckbox.addEventListener("change", function () {
                toggleChildren(parentCheckbox.checked);
              });
            }
          }
        });
      }
      rootList.appendChild(listItem);
    });
    fileTree.appendChild(rootList);
  }

  // 設定保存時にも選択内容をhiddenで送信
  if (settingsForm) {
    settingsForm.addEventListener("submit", function () {
      Array.from(
        settingsForm.querySelectorAll(
          'input[name="' + window.tnbuOptionKey + '[selected_items][]"]',
        ),
      ).forEach(function (n) {
        n.remove();
      });
      compressSelected(selected).forEach(function (rel) {
        var h = document.createElement("input");
        h.type = "hidden";
        h.name = window.tnbuOptionKey + "[selected_items][]";
        h.value = rel;
        settingsForm.appendChild(h);
      });
    });
  }

  // 初期選択（保存済み）
  if (window.tnbuPresetItems && window.tnbuPresetItems.length > 0) {
    window.tnbuPresetItems.forEach(function (p) {
      selected.add(p);
    });
  }

  // ファイルツリーの初期化
  if (fileTree) {
    apiList("").then(function (responseData) {
      if (
        responseData &&
        responseData.success &&
        responseData.data &&
        responseData.data.items
      ) {
        renderTwoLevel(responseData.data.items);
      }
    });
  }

  // プログレス表示・バックアップ実行機能
  function initBackupButtons() {
    var __ =
      window.wp && window.wp.i18n && window.wp.i18n.__
        ? window.wp.i18n.__
        : function (s) {
            return s;
          };
    var buttons = document.querySelectorAll(".tnbu-backup-trigger");
    if (!buttons.length) return;

    var wrap = document.getElementById("tnbu-progress-wrap");
    var message = document.getElementById("tnbu-progress-message");
    var spinner = document.getElementById("tnbu-progress-spinner");
    var timer = null;

    function setAllButtonsDisabled(disabled) {
      buttons.forEach(function (b) {
        b.disabled = disabled;
        b.style.opacity = disabled ? "0.5" : "1";
        b.style.cursor = disabled ? "not-allowed" : "pointer";
      });
    }

    function poll() {
      var url = window.ajaxurl + "?action=tnbu_progress&_=" + Date.now();
      fetch(url, { credentials: "same-origin" })
        .then(function (r) {
          return r.json();
        })
        .then(function (responseData) {
          if (!responseData) return;
          var done = !!responseData.done;
          var statusMessage = responseData.message || "";

          if (message && statusMessage) {
            if (spinner) {
              spinner.classList.add("tnbu-visible");
            }
            var textSpan = message.querySelector("span");
            if (textSpan) {
              textSpan.textContent = statusMessage;
            } else {
              message.innerHTML =
                '<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' +
                statusMessage +
                "</span>";
            }
          }

          if (done) {
            clearInterval(timer);
            timer = null;
            setAllButtonsDisabled(false);
            if (spinner) spinner.classList.remove("tnbu-visible");
            if (message) {
              message.innerHTML = "<span>✓ " + statusMessage + "</span>";
            }
            setTimeout(function () {
              window.location.reload();
            }, 1200);
          }
        })
        .catch(function () {
          /* ignore */
        });
    }

    function startBackup(backupType, clickedBtn) {
      var originalText = clickedBtn.textContent;
      setAllButtonsDisabled(true);
      var backing = __("Backing up", "tiny-backup") + "...";
      clickedBtn.textContent = backing;

      if (wrap) wrap.classList.add("tnbu-visible");
      if (spinner) spinner.classList.add("tnbu-visible");
      if (message) {
        var textSpan = message.querySelector("span");
        var starting = __("Starting backup", "tiny-backup") + "...";
        if (textSpan) {
          textSpan.textContent = starting;
        } else {
          message.innerHTML =
            '<div id="tnbu-progress-spinner" class="tnbu-progress-spinner tnbu-visible"></div><span>' +
            starting +
            "</span>";
        }
      }

      if (timer) {
        clearInterval(timer);
        timer = null;
      }
      timer = setInterval(poll, 500);

      var requestData = new FormData();
      requestData.append("action", "tnbu_start_backup");
      requestData.append("nonce", window.tnbuAjaxNonce || "");
      requestData.append("backup_type", backupType);

      // ファイルバックアップの場合、選択された項目を送信
      if (backupType === "files") {
        var compressedSelectedItems = compressSelected(selected);
        compressedSelectedItems.forEach(function (rel) {
          requestData.append("tnbu_selected_items[]", rel);
        });
      }

      fetch(window.ajaxurl, {
        method: "POST",
        body: requestData,
        credentials: "same-origin",
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (responseData) {
          if (!responseData || responseData.success !== true) {
            if (timer) {
              clearInterval(timer);
              timer = null;
            }
            setAllButtonsDisabled(false);
            clickedBtn.textContent = originalText;
            if (spinner) spinner.classList.remove("tnbu-visible");
            if (message) {
              var failed = __("Backup failed", "tiny-backup");
              message.innerHTML =
                '<span style="color: #d63638; font-weight: bold;">✗ ' +
                failed +
                "</span>";
            }
          }
        })
        .catch(function () {
          if (timer) {
            clearInterval(timer);
            timer = null;
          }
          setAllButtonsDisabled(false);
          clickedBtn.textContent = originalText;
          if (spinner) spinner.classList.remove("tnbu-visible");
          if (message) {
            var neterr = __("Network error occurred", "tiny-backup");
            message.innerHTML =
              '<span style="color: #d63638; font-weight: bold;">✗ ' +
              neterr +
              "</span>";
          }
        });
    }

    buttons.forEach(function (btn) {
      btn.addEventListener("click", function (e) {
        e.preventDefault();
        var backupType = btn.dataset.backupType;
        if (backupType) {
          startBackup(backupType, btn);
        }
      });
    });
  }

  // 初期化（フッター読み込み時はDOMContentLoaded済みの場合があるため即時実行）
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", function () {
      initBackupButtons();
    });
  } else {
    initBackupButtons();
  }

  // グローバルに公開する関数（必要に応じて）
  window.TNBU_Admin = {
    selected: selected,
  };
})();

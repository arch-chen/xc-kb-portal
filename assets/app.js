(function () {
  'use strict';

  var MODES = ['system', 'light', 'dark'];
  var LABEL = { system: '跟随系统', light: '亮色', dark: '暗色' };
  var ICON = { system: '◐', light: '☀', dark: '☾' };

  function current() {
    var t = document.documentElement.getAttribute('data-theme') || 'system';
    return MODES.indexOf(t) >= 0 ? t : 'system';
  }

  function apply(mode) {
    document.documentElement.setAttribute('data-theme', mode);
    try { localStorage.setItem('kb-theme', mode); } catch (e) {}
    var l = document.getElementById('themeLabel');
    var i = document.getElementById('themeIco');
    if (l) l.textContent = LABEL[mode];
    if (i) i.textContent = ICON[mode];
  }

  var btn = document.getElementById('themeBtn');
  if (btn) {
    var lbl = document.getElementById('themeLabel');
    var ico = document.getElementById('themeIco');
    if (lbl) lbl.textContent = LABEL[current()];
    if (ico) ico.textContent = ICON[current()];
    btn.addEventListener('click', function () {
      var next = MODES[(MODES.indexOf(current()) + 1) % MODES.length];
      apply(next);
    });
  }

  /* 条目批量选择 / 移动 */
  (function entryBulk() {
    var bars = document.querySelectorAll('[data-entry-bulk]');
    for (var i = 0; i < bars.length; i++) {
      (function (bar) {
        var formId = bar.id;
        var allBox = bar.querySelector('[data-entry-select-all]');
        var count = bar.querySelector('[data-entry-count]');
        var boxes = document.querySelectorAll('[data-entry-select][form="' + formId + '"]');
        function update() {
          var n = 0;
          for (var j = 0; j < boxes.length; j++) if (boxes[j].checked) n++;
          if (count) count.textContent = '已选择 ' + n + ' 条';
          if (allBox) allBox.checked = boxes.length > 0 && n === boxes.length;
        }
        if (allBox) allBox.addEventListener('change', function () {
          for (var j = 0; j < boxes.length; j++) boxes[j].checked = allBox.checked;
          update();
        });
        for (var j = 0; j < boxes.length; j++) boxes[j].addEventListener('change', update);
        bar.addEventListener('submit', function (ev) {
          var n = 0; for (var j = 0; j < boxes.length; j++) if (boxes[j].checked) n++;
          if (!n) { ev.preventDefault(); window.alert('请先选择要移动的内容'); return; }
          if (!window.confirm('确定移动选中的 ' + n + ' 条内容吗？')) ev.preventDefault();
        });
        update();
      })(bars[i]);
    }
  })();

  // 移动端菜单
  var menuBtn = document.getElementById('menuBtn');
  var sidebar = document.getElementById('sidebar');
  if (menuBtn && sidebar) {
    menuBtn.addEventListener('click', function () {
      sidebar.classList.toggle('open');
    });
    document.addEventListener('click', function (ev) {
      if (window.innerWidth > 900) return;
      if (!sidebar.classList.contains('open')) return;
      if (sidebar.contains(ev.target) || menuBtn.contains(ev.target)) return;
      sidebar.classList.remove('open');
    });
  }

  /* ============ 侧栏树折叠（3.0.0） ============
   * 折叠状态只存在浏览器本地：它是「我现在关注哪个库」的临时导航偏好，
   * 不是数据。存服务端会引出「换设备要不要同步」「并发写谁赢」一堆问题，
   * 而收益只是「换个浏览器记得我上次收起了哪个节点」—— 不值得。
   *
   * 无 JS 时必须全展开：CSS 里 .side-tree-kids 默认 display:none，
   * 靠 <html class="js-tree"> 才启用折叠。这里第一件事就是打这个类，
   * 早了会闪一下，所以在 DOM 就绪后立刻做，不动画。
   */
  (function sideTree() {
    var root = document.documentElement;
    var nodes = document.querySelectorAll('.side-tree-toggle[data-tree-toggle]');
    if (!nodes.length) return;
    root.classList.add('js-tree');

    var KEY = 'kb-tree-collapsed';
    var collapsed = {};
    try {
      var raw = localStorage.getItem(KEY);
      if (raw) collapsed = JSON.parse(raw) || {};
    } catch (e) { collapsed = {}; }

    function save() {
      try { localStorage.setItem(KEY, JSON.stringify(collapsed)); } catch (e) {}
    }

    function setOpen(id, open) {
      var kids = document.querySelector('.side-tree-kids[data-tree-kids="' + id + '"]');
      var btn = document.querySelector('.side-tree-toggle[data-tree-toggle="' + id + '"]');
      if (kids) kids.classList.toggle('open', open);
      if (btn) {
        btn.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      }
    }

    // 初始态：服务端已按「当前节点祖先链」把要展开的加了 .open；
    // 本地记录只用来收起那些用户主动收起的，且**不能盖掉当前路径**
    for (var i = 0; i < nodes.length; i++) {
      var id = nodes[i].getAttribute('data-tree-toggle');
      var serverOpen = nodes[i].classList.contains('open');
      if (Object.prototype.hasOwnProperty.call(collapsed, id)) {
        // 当前页所在的那条链必须强制展开，否则用户看不到自己在哪
        if (serverOpen && collapsed[id]) {
          // serverOpen 只表示「是当前路径」，这种情况下不尊重本地的收起
          setOpen(id, true);
          delete collapsed[id];
        } else {
          setOpen(id, !collapsed[id]);
        }
      } else {
        setOpen(id, serverOpen);
      }
    }

    root.addEventListener('click', function (ev) {
      var btn = ev.target.closest ? ev.target.closest('.side-tree-toggle[data-tree-toggle]') : null;
      if (!btn) return;
      ev.preventDefault();
      ev.stopPropagation();
      var id = btn.getAttribute('data-tree-toggle');
      var willOpen = !btn.classList.contains('open');
      setOpen(id, willOpen);
      // 展开时把记录删掉（默认就是展开），收起时才写 —— 记录表不会越长越大
      if (willOpen) {
        delete collapsed[id];
      } else {
        collapsed[id] = true;
      }
      save();
    });

    // 键盘：折叠箭头本来就是 <button>，Enter/Space 天然可用；
    // 这里补 ↑↓ 在上一个/下一个节点之间移动焦点，避免一路 Tab 过几十个节点
    root.addEventListener('keydown', function (ev) {
      if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
      var cur = ev.target;
      if (!cur || !cur.classList || !cur.classList.contains('side-tree-toggle')) return;
      var all = document.querySelectorAll('.side-tree-toggle[data-tree-toggle]');
      var idx = Array.prototype.indexOf.call(all, cur);
      if (idx < 0) return;
      var next = all[idx + (ev.key === 'ArrowDown' ? 1 : -1)];
      if (next) {
        ev.preventDefault();
        next.focus();
      }
    });
  })();

  // 复制新 Key
  var copyBtn = document.getElementById('copyKey');
  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      var el = document.getElementById('newKeyText');
      if (!el) return;
      var text = el.textContent || '';
      var done = function () {
        var old = copyBtn.textContent;
        copyBtn.textContent = '已复制';
        setTimeout(function () { copyBtn.textContent = old; }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, done);
      } else {
        var ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
        done();
      }
    });
  }

  // 已创建的 Key：默认脱敏，点「显示」才取明文，点「复制」直接写剪贴板
  var keyCache = {};

  function fetchKey(url) {
    if (keyCache[url]) return Promise.resolve(keyCache[url]);
    return fetch(url, {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      return r.json().catch(function () { return null; });
    }).then(function (d) {
      if (!d || !d.ok) {
        throw new Error((d && d.error && d.error.message) || '读取失败，请刷新后重试');
      }
      keyCache[url] = d.data.key;
      return d.data.key;
    });
  }

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.top = '-999px';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); } catch (e) {}
      document.body.removeChild(ta);
      resolve();
    });
  }

  function flashLabel(btn, text) {
    if (!btn.getAttribute('data-label')) {
      btn.setAttribute('data-label', btn.textContent);
    }
    btn.textContent = text;
    setTimeout(function () { btn.textContent = btn.getAttribute('data-label'); }, 1500);
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var btn = t.closest('[data-key-act]');
    if (!btn) return;
    var cell = btn.closest('[data-key-id]');
    if (!cell) return;

    var code = cell.querySelector('.key-text');
    var url = btn.getAttribute('data-url');
    var act = btn.getAttribute('data-key-act');
    var revealed = cell.getAttribute('data-revealed') === '1';

    if (act === 'reveal') {
      if (revealed) {
        code.textContent = cell.getAttribute('data-mask');
        cell.setAttribute('data-revealed', '0');
        btn.textContent = '显示';
        return;
      }
      fetchKey(url).then(function (k) {
        code.textContent = k;
        cell.setAttribute('data-revealed', '1');
        btn.textContent = '隐藏';
      }).catch(function (e) { alert(e.message); });
      return;
    }

    if (act === 'copy') {
      fetchKey(url).then(function (k) {
        return copyText(k);
      }).then(function () {
        flashLabel(btn, '已复制');
      }).catch(function (e) { alert(e.message); });
      return;
    }

    // 复制「带 Key 的 MCP 地址」：ChatGPT 连接器只认这种形式
    if (act === 'copymcp') {
      var mcp = cell.getAttribute('data-mcp') || '';
      fetchKey(url).then(function (k) {
        return copyText(mcp + '?key=' + k);
      }).then(function () {
        flashLabel(btn, '已复制');
      }).catch(function (e) { alert(e.message); });
      return;
    }

    // 复制「接入配置」：两行环境变量，直接贴进 Agent
    if (act === 'copyenv') {
      var base = cell.getAttribute('data-base') || '';
      fetchKey(url).then(function (k) {
        return copyText('KB_URL=' + base + '\nKB_KEY=' + k);
      }).then(function () {
        flashLabel(btn, '已复制两行');
      }).catch(function (e) { alert(e.message); });
    }
  });

  // 通用复制按钮：[data-copy]
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var btn = t.closest('[data-copy]');
    if (!btn) return;
    copyText(btn.getAttribute('data-copy')).then(function () {
      flashLabel(btn, '已复制');
    });
  });

  // 接口连通自检：请求一次 /v1/health
  var checkBtn = document.getElementById('apiCheck');
  if (checkBtn) {
    checkBtn.addEventListener('click', function () {
      var out = document.getElementById('apiCheckOut');
      var base = checkBtn.getAttribute('data-base') || '';
      checkBtn.disabled = true;
      if (out) {
        out.className = 'ep-check muted';
        out.textContent = '正在请求…';
      }
      fetch(base + '/api.php?path=/v1/health', { credentials: 'same-origin' })
        .then(function (r) {
          return r.text().then(function (txt) { return { status: r.status, txt: txt }; });
        })
        .then(function (res) {
          var ok = false;
          var ver = '';
          try {
            var d = JSON.parse(res.txt);
            ok = d.ok === true;
            ver = (d.data && d.data.version) || '';
          } catch (e) {}
          if (!out) return;
          if (ok) {
            out.className = 'ep-check ok';
            out.textContent = '接口正常（HTTP ' + res.status + (ver ? '，版本 ' + ver : '') + '）';
          } else {
            out.className = 'ep-check err';
            out.textContent = '返回的不是正常 JSON（HTTP ' + res.status + '）：'
              + (res.txt || '').replace(/<[^>]*>/g, ' ').trim().slice(0, 60);
          }
        })
        .catch(function (err) {
          if (!out) return;
          out.className = 'ep-check err';
          out.textContent = '请求失败：' + err.message + '（PHP 未运行或地址不对）';
        })
        .then(function () { checkBtn.disabled = false; });
    });
  }

  /* ============ 建 Key / 改 Key 的树形分级勾选（3.0.0，3.1.3 改为多实例） ============
   * 3.0.0 之前这里是一对全局「读 / 写」开关，勾组多选后只有「全部都能写」
   * 才允许勾写。那个模型现在不成立了：写权限是**逐节点**的，
   * 勾 A 库写 + B 库只读是合法且常见的配置。
   *
   * 这里只做三件纯前端的事，权限判定一律以服务端为准：
   *   ① 未勾「读」的行，它的「写」自动取消并禁用（写必然含读）
   *   ② 勾了上级时给下级标一个视觉提示（不影响提交，服务端按继承算）
   *   ③ 汇总已勾节点数，让人提交前知道自己授了多大范围
   *
   * 3.1.3 起同一页上可能同时有「新建表单」和「编辑弹窗」两棵勾选树（外加弹窗是
   * 点开才 fetch 进来的），所以不再按 id 找节点，而是按 [data-tree-pick-wrap]
   * 作用域初始化；弹窗内容插入后再对片段调一次 initTreePicks() 即可。
   */
  function initTreePick(wrap) {
    if (!wrap || wrap.getAttribute('data-pick-ready') === '1') return;
    var box = wrap.querySelector('.tree-pick');
    if (!box) return;
    wrap.setAttribute('data-pick-ready', '1');

    var rows = box.querySelectorAll('.pick-row');
    var summary = wrap.querySelector('[data-pick-summary]');

    function rowOf(el) {
      return el.closest ? el.closest('.pick-row') : null;
    }

    function syncRow(row) {
      if (!row) return;
      var read = row.querySelector('input[name$="_ids[]"]');
      var write = row.querySelector('input[name$="_write[]"]');
      if (!read || !write) return;
      // locked = 用户在这个节点本来就没有写权限（HTML 上 disabled）
      if (write.dataset.locked === '1') {
        write.disabled = true;
        write.checked = false;
        return;
      }
      if (!read.checked) {
        write.checked = false;
        write.disabled = true;
      } else {
        write.disabled = false;
      }
    }

    function summarize() {
      // 节点和条目分开数：一个是「范围」，一个是「这一条」，混在一起说
      // 「已勾 12 个节点」会让人以为勾了 12 个库
      var nodes = box.querySelectorAll('input[name="node_ids[]"]:checked').length;
      var entries = box.querySelectorAll('input[name="entry_ids[]"]:checked').length;
      var writable = box.querySelectorAll('input[name$="_write[]"]:checked').length;
      if (!summary) return;
      if (nodes === 0 && entries === 0) {
        summary.textContent = '尚未勾选';
        summary.classList.remove('err');
        return;
      }
      var parts = [];
      if (nodes > 0) parts.push(nodes + ' 个节点');
      if (entries > 0) parts.push(entries + ' 条内容');
      summary.textContent = '已勾 ' + parts.join(' + ')
        + (writable > 0 ? '，其中 ' + writable + ' 个可写' : '，全部只读');
      summary.classList.remove('err');
    }

    // 初始化：把「没勾读」的写开关先关掉（含刷新后浏览器恢复勾选的情况）
    Array.prototype.forEach.call(rows, function (row) {
      var write = row.querySelector('input[name$="_write[]"]');
      var read = row.querySelector('input[name$="_ids[]"]');
      if (!write || !read) return;
      // 记住「这个节点本来就不允许写」——否则下面的 syncRow 会把禁用态搞混
      if (write.disabled) write.dataset.locked = '1';
      if (!read.checked) {
        write.checked = false;
      }
      syncRow(row);
    });
    summarize();

    box.addEventListener('change', function (ev) {
      var t = ev.target;
      if (!t || t.type !== 'checkbox') return;
      var row = rowOf(t);
      if (!row) return;
      var isRead = /_ids\[\]$/.test(t.name);
      if (isRead) {
        var write = row.querySelector('input[name$="_write[]"]');
        if (write && write.dataset.locked === '1') {
          // 永久锁：这个节点用户本来就没写权限
          write.disabled = true;
          write.checked = false;
        } else if (write) {
          if (!t.checked) {
            write.checked = false;
            write.disabled = true;
          } else {
            write.disabled = false;
          }
        }
      }
      summarize();
    });

    // 快捷：把能写的节点全勾成读写 / 清空
    var allBtn = wrap.querySelector('[data-pick-all-write]');
    if (allBtn) {
      allBtn.addEventListener('click', function () {
        Array.prototype.forEach.call(rows, function (row) {
          var read = row.querySelector('input[name$="_ids[]"]');
          var write = row.querySelector('input[name$="_write[]"]');
          if (!read || read.disabled) return;
          if (!write || write.dataset.locked === '1') return; // 只处理可写的节点
          read.checked = true;
          write.disabled = false;
          write.checked = true;
        });
        summarize();
      });
    }
    var clearBtn = wrap.querySelector('[data-pick-clear]');
    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        Array.prototype.forEach.call(box.querySelectorAll('input[type=checkbox]'), function (b) {
          if (!b.disabled) b.checked = false;
        });
        Array.prototype.forEach.call(rows, function (row) {
          var write = row.querySelector('input[name$="_write[]"]');
          if (write && write.dataset.locked !== '1') { write.checked = false; write.disabled = true; }
        });
        summarize();
      });
    }
  }

  function initTreePicks(root) {
    var list = (root || document).querySelectorAll('[data-tree-pick-wrap]');
    Array.prototype.forEach.call(list, initTreePick);
  }
  initTreePicks(document);

  /* ============ API Key 编辑弹窗（3.1.3） ============
   * 点列表里的「编辑」（[data-key-edit]）→ fetch ?r=key_edit_form&id=ID 拿表单片段
   * → 填进 #keyEditBody → 打开 #keyEditMask。
   * 不打 JS 时 href 仍指向 ?r=keys&edit=ID（服务端已把同一片段预渲染进弹窗并带 on 类）。
   */
  (function keyEditModal() {
    var mask = document.getElementById('keyEditMask');
    if (!mask) return;
    var body = document.getElementById('keyEditBody');
    var titleEl = mask.querySelector('[data-edit-title]');
    var boxEl = mask.querySelector('.key-edit-box');
    if (!body) return;
    var lastFocus = null;
    var busy = false;

    function open() {
      lastFocus = document.activeElement;
      mask.classList.add('on');
      mask.setAttribute('aria-hidden', 'false');
      document.body.classList.add('modal-open');
    }
    function close() {
      mask.classList.remove('on');
      mask.setAttribute('aria-hidden', 'true');
      document.body.classList.remove('modal-open');
      if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
    }
    function focusFirst() {
      var el = body.querySelector('input[name="name"]') || body.querySelector('input, button');
      if (el && el.focus) { try { el.focus(); } catch (e) {} }
    }

    document.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest) return;

      var link = t.closest('[data-key-edit]');
      if (link) {
        // 中键 / Ctrl+点击等照旧走整页兜底
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
        ev.preventDefault();
        if (busy) return;
        busy = true;
        var url = link.getAttribute('data-url') || link.getAttribute('href');
        body.innerHTML = '<div class="hint muted">正在读取…</div>';
        if (titleEl) titleEl.textContent = '编辑 Key';
        open();
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
          .then(function (r) {
            return r.text().then(function (txt) { return { ok: r.ok, status: r.status, txt: txt }; });
          })
          .then(function (res) {
            if (!res.ok) {
              var msg = '';
              try {
                var d = JSON.parse(res.txt);
                msg = (d && d.error && d.error.message) || '';
              } catch (e) {}
              body.innerHTML = '';
              var err = document.createElement('div');
              err.className = 'hint err';
              err.textContent = msg || ('读取失败（HTTP ' + res.status + '）');
              body.appendChild(err);
              busy = false;
              return;
            }
            body.innerHTML = res.txt;
            var f = body.querySelector('[data-key-edit-form]');
            if (f && titleEl) {
              var tt = f.getAttribute('data-edit-title') || '';
              if (tt) titleEl.textContent = tt;
            }
            initTreePicks(body);
            focusFirst();
            busy = false;
          })
          .catch(function () {
            body.innerHTML = '<div class="hint err">读取失败，请检查网络后重试。</div>';
            busy = false;
          });
        return;
      }

      if (t.closest('[data-modal-close]') && mask.contains(t.closest('[data-modal-close]'))) {
        ev.preventDefault();
        close();
        return;
      }
      // 点遮罩空白处关闭（但框内点击不关）
      if (t === mask) {
        close();
      }
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && mask.classList.contains('on')) {
        ev.preventDefault();
        close();
      }
    });

    if (boxEl) {
      // 初始整页打开（?r=keys&edit=ID）时把焦点放到名称框
      if (mask.classList.contains('on')) focusFirst();
    }
  })();

  // 文档编辑器工具条：所有操作都写回 Markdown textarea，保持零依赖、可迁移、可被 Agent 直接读取
  (function markdownEditor() {
    var ta = document.getElementById('bodyEditor');
    var bar = document.querySelector('[data-editor="bodyEditor"]');
    if (!ta || !bar) return;
    function wrap(before, after, fallback) {
      var a = ta.selectionStart, b = ta.selectionEnd;
      var selected = ta.value.slice(a, b) || fallback || '文本';
      ta.setRangeText(before + selected + after, a, b, 'select');
      ta.focus();
    }
    function insert(text) {
      var a = ta.selectionStart, b = ta.selectionEnd;
      ta.setRangeText(text, a, b, 'end'); ta.focus();
    }
    bar.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-md-action]');
      if (!btn) return;
      ev.preventDefault();
      var action = btn.getAttribute('data-md-action');
      if (action === 'heading') wrap('# ', '', '标题');
      if (action === 'bold') wrap('**', '**', '粗体');
      if (action === 'italic') wrap('*', '*', '斜体');
      if (action === 'list') insert('- 列表项\n- 列表项');
      if (action === 'table') insert('| 表头1 | 表头2 |\n| --- | --- |\n| 内容1 | 内容2 |');
      if (action === 'image') wrap('![图片描述](', ')', 'https://');
      if (action === 'link') wrap('[链接文字](', ')', 'https://');
      if (action === 'quote') wrap('> ', '', '引用内容');
      if (action === 'code') wrap('```\n', '\n```', '代码');
      if (action === 'rule') insert('\n---\n');
    });
    ta.addEventListener('keydown', function (ev) {
      if (!(ev.ctrlKey || ev.metaKey)) return;
      if (ev.key.toLowerCase() === 'b') { ev.preventDefault(); wrap('**', '**', '粗体'); }
      if (ev.key.toLowerCase() === 'i') { ev.preventDefault(); wrap('*', '*', '斜体'); }
    });
  })();

  // 条目编辑：切换问答/文档
  var kindSelect = document.getElementById('kindSelect');
  var questionRow = document.getElementById('questionRow');
  var linksPanel = document.getElementById('linksPanel');
  if (kindSelect) {
    var syncKind = function () {
      var isDoc = kindSelect.value === 'doc';
      if (linksPanel) linksPanel.style.display = isDoc ? '' : 'none';
      if (questionRow) questionRow.style.display = isDoc ? 'none' : '';
    };
    kindSelect.addEventListener('change', syncKind);
    syncKind();
  }

  /* ===== 邮箱验证码：发送 + 倒计时 =====
     按钮约定：data-send-code="发码接口" data-purpose="register|reset|verify|change"
     邮箱来源：data-email（写死）> data-email-from（CSS 选择器）> 同表单 input[name=email] */
  var codeTimers = [];

  function codeMsg(box, text, kind) {
    var el = box.querySelector('.code-msg');
    if (!el) {
      el = document.createElement('div');
      el.className = 'code-msg';
      box.parentNode.insertBefore(el, box.nextSibling);
    }
    el.textContent = text || '';
    el.className = 'code-msg' + (kind ? ' ' + kind : '');
  }

  function startCooldown(btn, secs) {
    var label = btn.getAttribute('data-label') || btn.textContent;
    btn.setAttribute('data-label', label);
    var n = secs;
    btn.disabled = true;
    btn.textContent = n + ' 秒后可重发';
    var timer = setInterval(function () {
      n--;
      if (n <= 0) {
        clearInterval(timer);
        btn.disabled = false;
        btn.textContent = label;
        return;
      }
      btn.textContent = n + ' 秒后可重发';
    }, 1000);
    codeTimers.push(timer);
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var btn = t.closest('[data-send-code]');
    if (!btn || btn.disabled) return;
    var form = btn.closest('form');
    if (!form) return;
    var box = btn.closest('.code-row') || btn.parentNode;

    var email = btn.getAttribute('data-email') || '';
    if (!email) {
      var sel = btn.getAttribute('data-email-from');
      var el = sel ? document.querySelector(sel) : form.querySelector('input[name="email"]');
      email = el ? el.value.trim() : '';
    }
    if (!email) {
      codeMsg(box, '请先填写邮箱', 'err');
      var e2 = form.querySelector('input[name="email"]');
      if (e2) e2.focus();
      return;
    }
    var csrfEl = form.querySelector('input[name="_csrf"]');
    var body = new URLSearchParams();
    body.set('_csrf', csrfEl ? csrfEl.value : '');
    body.set('purpose', btn.getAttribute('data-purpose') || 'register');
    body.set('email', email);

    var old = btn.textContent;
    btn.disabled = true;
    btn.textContent = '发送中…';
    codeMsg(box, '', '');

    fetch(btn.getAttribute('data-send-code'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'Accept': 'application/json'
      },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return null; });
    }).then(function (d) {
      if (!d) throw new Error('服务器返回的不是 JSON，可能被跳转了，刷新页面试试');
      if (!d.ok) throw new Error((d.error && d.error.message) || '发送失败');
      codeMsg(box, (d.data && d.data.message) || '验证码已发送', 'ok');
      btn.setAttribute('data-label', old);
      startCooldown(btn, (d.data && d.data.cooldown) || 60);
    }).catch(function (err) {
      btn.disabled = false;
      btn.textContent = old;
      codeMsg(box, err.message, 'err');
    });
  });
})();

/* ============ 感叹号提示（全站通用） ============
   气泡本身是纯 CSS（hover / :focus 显示），这里只补两个 CSS 做不了的细节：
   1. 提示图标放在 <label> 里时，点它会让复选框或输入框聚焦，必须拦掉默认行为；
   2. 触屏没有 hover，点一下图标聚焦、点页面其它地方收起。 */
(function () {
  function closer(el) {
    return el && el.closest ? el.closest('.tip') : null;
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;
    var tip = closer(t);
    if (!tip) return;
    // 图标在 label 内：阻止冒泡到 label，避免顺带勾选/聚焦
    ev.preventDefault();
    if (document.activeElement === tip) {
      tip.blur();          // 再点一次收起（触屏）
    } else {
      try { tip.focus({ preventScroll: true }); } catch (e) { tip.focus(); }
    }
  }, true);

  // 点空白处收起所有聚焦中的气泡
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t && t.closest && t.closest('.tip')) return;
    var act = document.activeElement;
    if (act && act.classList && act.classList.contains('tip')) act.blur();
  });

  // Esc 收起
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape' && ev.keyCode !== 27) return;
    var act = document.activeElement;
    if (act && act.classList && act.classList.contains('tip')) {
      ev.stopPropagation();
      act.blur();
    }
  }, true);
})();

/* ============ 抽屉（2.0.4 后台收敛） ============ */
(function () {
  var lastFocus = null;

  function closeAll() {
    var opened = document.querySelectorAll('.sheet-wrap:not([hidden])');
    for (var i = 0; i < opened.length; i++) {
      opened[i].hidden = true;
    }
    document.documentElement.classList.remove('sheet-open');
    if (lastFocus && typeof lastFocus.focus === 'function') {
      try { lastFocus.focus({ preventScroll: true }); } catch (e) { lastFocus.focus(); }
    }
    lastFocus = null;
  }

  function open(id, trigger) {
    var el = id ? document.getElementById(id) : null;
    if (!el) return;
    closeAll();
    el.hidden = false;
    document.documentElement.classList.add('sheet-open');
    lastFocus = trigger || null;
    var btn = el.querySelector('.sheet-close');
    if (btn) { try { btn.focus({ preventScroll: true }); } catch (e) {} }
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;

    var trigger = t.closest('[data-sheet]');
    if (trigger) {
      ev.preventDefault();
      open(trigger.getAttribute('data-sheet'), trigger);
      return;
    }
    if (t.closest('[data-sheet-close]') || t.classList.contains('sheet-mask')) {
      ev.preventDefault();
      closeAll();
    }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' || ev.keyCode === 27) closeAll();
  });
})();

/* 邮件设置：切换发送通道时只显示对应的一组配置。
   Resend 只要三个字段，SMTP 的参数收进折叠区，避免一进来就被十几个输入框劝退。 */
(function () {
  var form = document.querySelector('form [data-mail-pane], form .mail-block, form .mail-adv');
  if (!form) return;

  function sync() {
    var picked = document.querySelector('input[name="mail_method"]:checked');
    var v = picked ? picked.value : 'resend';
    var resendBox = document.querySelector('[data-mail-pane="resend"]');
    var smtpBox = document.querySelector('[data-mail-pane="smtp"]');
    if (resendBox) resendBox.hidden = v !== 'resend';
    if (smtpBox) {
      // SMTP 参数始终可展开（有人先填后切），但只在选中 smtp 时自动展开
      if (v === 'smtp') { smtpBox.setAttribute('open', ''); }
    }
  }

  document.addEventListener('change', function (ev) {
    if (ev.target && ev.target.name === 'mail_method') sync();
  });
  sync();
})();

/* ============ 分组文件上传（2.8.0） ============
   目标很小：把「选了哪个文件」显示出来、按大小做个前端预检、支持拖拽。
   不在这里做分片上传或进度条 —— 这些文件最大也就几十 MB，
   一个普通 form post 足够，少一层 JS 就少一处失败点。
   JS 全挂掉也能正常上传（input 是 required，浏览器自带校验）。 */
(function () {
  var form = document.getElementById('uploadForm');
  if (!form) return;
  var input = document.getElementById('fileInput');
  var zone = document.getElementById('dropZone');
  var picked = document.getElementById('uploadPicked');
  var submit = document.getElementById('uploadSubmit');
  if (!input || !zone) return;

  var maxMb = parseInt(form.getAttribute('data-max-mb') || '0', 10) ||
    (function () {
      // 从提示文案里读上限，避免再埋一个 data 属性
      var el = zone.querySelector('.drop-hint');
      var m = el && el.textContent.match(/(\d+)\s*MB/);
      return m ? parseInt(m[1], 10) : 0;
    })();

  function human(n) {
    if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
    if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
    return n + ' B';
  }

  function refresh() {
    var f = input.files && input.files[0];
    if (!f) {
      if (picked) picked.hidden = true;
      if (submit) submit.disabled = true;
      return;
    }
    var nameEl = picked && picked.querySelector('.upload-picked-name');
    var sizeEl = picked && picked.querySelector('.upload-picked-size');
    if (nameEl) nameEl.textContent = f.name;
    if (sizeEl) {
      if (maxMb > 0 && f.size > maxMb * 1048576) {
        sizeEl.textContent = human(f.size) + '（超过 ' + maxMb + ' MB 上限，请换一个）';
        sizeEl.classList.add('err');
        if (submit) submit.disabled = true;
      } else {
        sizeEl.textContent = human(f.size);
        sizeEl.classList.remove('err');
        if (submit) submit.disabled = false;
      }
    }
    if (picked) picked.hidden = false;
  }

  input.addEventListener('change', refresh);

  var clear = document.getElementById('uploadClear');
  if (clear) {
    clear.addEventListener('click', function () {
      input.value = '';
      refresh();
      input.click();
    });
  }

  /* 拖拽：dragover 必须 preventDefault，否则浏览器会直接把文件打开，
     把当前页面替换掉 —— 这是拖拽上传最常见的翻车点。 */
  ['dragenter', 'dragover'].forEach(function (t) {
    zone.addEventListener(t, function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      zone.classList.add('is-drag');
    });
  });
  ['dragleave', 'drop'].forEach(function (t) {
    zone.addEventListener(t, function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      zone.classList.remove('is-drag');
    });
  });
  zone.addEventListener('drop', function (ev) {
    var dt = ev.dataTransfer;
    if (!dt || !dt.files || !dt.files.length) return;
    // 只取第一个：一个 input 一次传一个文件，多选会让用户以为都传上去了
    try {
      input.files = dt.files;
    } catch (e) {
      // 个别浏览器禁止给 input.files 赋值，退回提示用户点选
      return;
    }
    refresh();
  });

  refresh();
})();

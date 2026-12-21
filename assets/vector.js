/*
 * 后台「向量检索」页的 AJAX 交互（3.1.0）：
 *   - 测试向量接口（POST action=ping）
 *   - 重建索引：按游标分批 POST action=rebuild，串行直到 has_more=false，显示进度条
 *   - 清空索引（POST action=clear）
 *
 * 服务端同样用 require_admin() + csrf_check() 把关，前端只是让交互别整页刷新。
 */
(function () {
  'use strict';
  var msgEl = document.getElementById('vecMsg');
  var progWrap = document.getElementById('vecProgWrap');
  var progBar = document.getElementById('vecProg');
  var progText = document.getElementById('vecProgText');
  var pingBtn = document.getElementById('vecPingBtn');
  var rebuildBtn = document.getElementById('vecRebuildBtn');
  var resetBtn = document.getElementById('vecRebuildResetBtn');
  var clearBtn = document.getElementById('vecClearBtn');
  if (!msgEl) return;

  // ajax 端点是 ?r=admin_vector_ajax；把当前页地址里的 r 换掉即可（保留同源与 base 路径）
  var urlEl = document.getElementById('vecAjaxUrl');
  var ajaxUrl = urlEl ? urlEl.getAttribute('data-url') : '';
  if (!ajaxUrl) {
    var u = new URL(window.location.href);
    u.searchParams.set('r', 'admin_vector_ajax');
    ajaxUrl = u.toString();
  }
  var csrfEl = document.querySelector('input[name="_csrf"]');
  var csrf = csrfEl ? csrfEl.value : '';
  if (!csrf) {
    // 页面没有表单（比如刚打开就操作）时拿不到 token：从 cookie 兜底不了，直接提示刷新
  }

  function say(text, isErr) {
    msgEl.textContent = text || '';
    msgEl.style.color = isErr ? 'var(--err, #c0392b)' : 'var(--muted, #888)';
  }

  function post(act, extra) {
    var body = new URLSearchParams();
    body.set('action', act);
    body.set('_csrf', csrf);
    Object.keys(extra || {}).forEach(function (k) {
      body.set(k, extra[k]);
    });
    return fetch(ajaxUrl, {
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
      if (!d.ok) throw new Error((d.error && d.error.message) || '操作失败');
      return d.data || {};
    });
  }

  function busy(on) {
    [pingBtn, rebuildBtn, resetBtn, clearBtn].forEach(function (b) {
      if (b) b.disabled = !!on;
    });
  }

  function showProg(done, total) {
    if (!progWrap) return;
    progWrap.hidden = false;
    var pct = total > 0 ? Math.min(100, Math.round(done * 100 / total)) : 0;
    if (progBar) progBar.style.width = pct + '%';
    if (progText) progText.textContent = '正在重建向量索引：' + done + ' / ' + total + ' 条（' + pct + '%）';
  }

  if (pingBtn) {
    pingBtn.addEventListener('click', function () {
      say('正在测试向量接口…');
      busy(true);
      post('ping', {}).then(function (d) {
        say('接口可用：' + (d.message || ('维度 ' + d.dim)));
        var dimEl = document.querySelector('input[name="vec_dims"]');
        if (dimEl && d.dim) dimEl.value = String(d.dim);
      }).catch(function (e) {
        say('测试失败：' + e.message, true);
      }).then(function () { busy(false); });
    });
  }

  function runRebuild(reset) {
    if (!reset && window.confirm('确认重建向量索引？已有向量会被逐条更新，未变的内容也会重新调用接口。') === false) return;
    if (reset && window.confirm('确定清空现有向量并全量重建？重建期间检索只走关键词。') === false) return;
    busy(true);
    say('开始重建…');
    var after = 0;
    var totalDone = 0;
    var totalAll = 0;
    var guard = 0;
    function step() {
      guard++;
      return post('rebuild', { after: String(after), limit: '20', reset: reset ? '1' : '0' }).then(function (d) {
        totalDone = Number(d.done || 0) + (guard > 1 ? totalDone : 0);
        totalAll = Number(d.total || 0);
        after = Number(d.after || 0);
        showProg(Number(d.indexed || 0), totalAll);
        if (d.errors > 0) {
          say('重建中断：' + (d.first_error || '向量接口失败') + '。已写入的向量保留，问题解决后再点重建继续。', true);
          return;
        }
        if (d.has_more && guard < 5000) {
          return step();
        }
        say('重建完成：已索引 ' + Number(d.indexed || 0) + ' / ' + totalAll + ' 条' + (Number(d.indexed || 0) < totalAll ? '（可再点一次补齐）' : ''), false);
        if (progBar) progBar.style.width = '100%';
      });
    }
    step().catch(function (e) {
      say('重建失败：' + e.message, true);
    }).then(function () { busy(false); });
  }

  if (rebuildBtn) {
    rebuildBtn.addEventListener('click', function () { runRebuild(false); });
  }
  if (resetBtn) {
    resetBtn.addEventListener('click', function () { runRebuild(true); });
  }
  if (clearBtn) {
    clearBtn.addEventListener('click', function () {
      busy(true);
      post('clear', {}).then(function (d) {
        say('已清空 ' + (d.cleared || 0) + ' 条向量索引');
        setTimeout(function () { window.location.reload(); }, 600);
      }).catch(function (e) {
        say('清空失败：' + e.message, true);
        busy(false);
      });
    });
  }
})();

/*
 * 系统 Key 页（2.7.0）：勾选「允许读取敏感明文」时才展开二次确认区。
 *
 * 为什么单独成文件而不是塞进 app.js：app.js 已经 300+ 行、管着五六件不相干的事，
 * 再加一块只会让下次改样式的人不敢动。这个文件只服务后台一个页面。
 *
 * 服务端也会再验一次（ctrl_admin_syskeys 里 post('plain_confirm') !== '1' 就拒），
 * 所以绕过这里的显隐直接提交表单也拿不到明文权限——前端只是少让人误勾。
 */
(function () {
  'use strict';
  var cb = document.getElementById('allowPlain');
  var box = document.getElementById('plainConfirm');
  if (!cb || !box) return;

  function sync() {
    // 用 hidden 属性而非 display:none：与 .form 的 flex 布局不打架，
    // 也和后台其它互斥区块（.mail-block[hidden]）保持一致。
    box.hidden = !cb.checked;
    if (!cb.checked) {
      var c = box.querySelector('input[type="checkbox"]');
      if (c) c.checked = false;
    }
  }
  cb.addEventListener('change', sync);
  sync();
})();
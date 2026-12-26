<?php
/**
 * 编辑已有 API Key 的表单片段（3.1.3）。
 *
 * 两种用法：
 *   1. 点击列表「编辑」→ app.js 的 keyEditModal 段 fetch ?r=key_edit_form&id=ID → 塞进弹窗；
 *   2. 整页访问 ?r=keys&edit=ID → keys.php 直接把本片段预渲染在弹窗里（无 JS 兜底）。
 *
 * 变量只有 $ctx（由 key_edit_page_data() 返回），不依赖外层作用域。
 */
$ctx = $ctx ?? [];
$editing = $ctx['editing'] ?? [];
$pickNodes = $ctx['pickNodes'] ?? [];
$pickGranted = $ctx['pickGranted'] ?? [];
$pickChecked = $ctx['pickChecked'] ?? [];
$pickEntries = $ctx['pickEntries'] ?? [];
$pickEntryChecked = $ctx['pickEntryChecked'] ?? [];
$pickEntryGranted = $ctx['pickEntryGranted'] ?? [];
$pickEntryTotal = $ctx['pickEntryTotal'] ?? count($pickEntries);
$editNote = (string)($ctx['editNote'] ?? '');
$editLostNodes = (int)($ctx['editLostNodes'] ?? 0);
$editLostEntries = (int)($ctx['editLostEntries'] ?? 0);
$editCanCreate = !empty($ctx['editCanCreate']);
$expVal = !empty($editing['expires_at']) ? substr((string)$editing['expires_at'], 0, 10) : '';
?>
<form method="post" action="<?= e(u('keys')) ?>" class="form" data-key-edit-form
      data-edit-title="编辑 Key：<?= e((string)($editing['name'] ?? '')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="update">
  <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">

  <?php if ($editNote !== '' || $editLostNodes > 0 || $editLostEntries > 0): ?>
    <div class="hint">
      <?php if ($editNote !== ''): ?><?= e($editNote) ?><?php endif; ?>
      <?php if ($editLostNodes > 0 || $editLostEntries > 0): ?>
        <?= $editNote !== '' ? '<br>' : '' ?>原授权里有
        <?= $editLostNodes > 0 ? $editLostNodes . ' 个节点' : '' ?><?= $editLostNodes > 0 && $editLostEntries > 0 ? '、' : '' ?><?= $editLostEntries > 0 ? $editLostEntries . ' 条内容' : '' ?>
        已不在你的权限范围内，保存后会被移除。
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <label>名称
    <input type="text" name="name" placeholder="例如：客服 Agent" maxlength="60"
           value="<?= e((string)($editing['name'] ?? '')) ?>">
  </label>

  <div class="field-group">
    <div class="field-label">
      授权范围
      <span class="tiny muted">（勾库 = 含库里全部组和列；组下的「文档 / 问答」也能单独勾；右侧「写」独立勾）</span>
    </div>
    <div data-tree-pick-wrap>
      <div class="tree-pick" id="keyEditTreePick">
        <?php
        $pickName = 'node';
        $pickCompact = false;
        $pickEntryName = 'entry';
        require BASE_PATH . '/app/views/_tree_pick.php';
        ?>
      </div>
      <div class="pick-actions">
        <button type="button" class="btn sm" data-pick-all-write
                title="把你能写的节点和条目全部勾上读写">全部可写</button>
        <button type="button" class="btn sm" data-pick-clear>清空</button>
        <span class="tiny muted" data-pick-summary>尚未勾选</span>
      </div>
    </div>
  </div>

  <div class="hint">
    写权限需要你本身在对应内容上有写权限；只勾了只读内容时，写入不会生效。
    一个都不勾时，至少要勾选下面的「允许创建知识库」。<br>
    勾「组」等于勾这个组下的全部内容；如果只想放开组里的某一篇，就勾「组」里的那条条目——
    两者可以混着来，比如「组1」+「组2 里的某篇文档」。
  </div>

  <label class="check">
    <input type="checkbox" name="can_create" value="1" <?= $editCanCreate ? 'checked' : '' ?>>
    <span>允许这把 Key 创建新的知识库（顶级「库」）</span>
  </label>
  <div class="hint tiny muted">
    勾选后 Agent 可通过 <code>POST /v1/groups</code>（或 MCP 工具 <code>kb_group_create</code>）新建知识库；
    新建的库归你所有，并会自动授予这把 Key 该库的读写权限。不勾则完全不能建库。
  </div>

  <label>有效期（留空为永久）
    <input type="date" name="expires_at" value="<?= e($expVal) ?>">
  </label>

  <div class="pick-actions">
    <button class="btn primary" type="submit">保存修改</button>
    <button class="btn" type="button" data-modal-close>取消</button>
  </div>
</form>

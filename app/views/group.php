<?php /** @var array $group @var array $rows @var array $pg @var string $kind @var bool $canWrite @var bool $canManage @var string $ownerNick @var string $baseName @var bool $isAdmin
 *  @var array $files @var int $fileTotal @var int $maxMb @var string $exts
 */
$isFileTab = ($kind === 'file');
?>
<section class="page-head">
  <div>
    <h1 class="page-title"><?= e($group['name']) ?></h1>
    <p class="page-desc">
      <?php if ($group['description']): ?><?= e($group['description']) ?><?php endif; ?>
      <?php if ($ownerNick !== ''): ?>
        <span class="muted">· 创建者 <?= e($ownerNick) ?></span>
      <?php endif; ?>
    </p>
  </div>
  <?php if ($canWrite && !$isFileTab): ?>
    <div class="page-actions">
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'qa'])) ?>">＋ 新建问答</a>
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'doc'])) ?>">＋ 新建文档</a>
    </div>
  <?php endif; ?>
</section>

<div class="chips">
  <a class="chip <?= $kind === '' ? 'on' : '' ?>" href="<?= e(u('g', ['slug' => $group['slug']])) ?>">全部 <?= (int)$pg['total'] ?></a>
  <a class="chip <?= $kind === 'qa' ? 'on' : '' ?>" href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'qa'])) ?>">问答</a>
  <a class="chip <?= $kind === 'doc' ? 'on' : '' ?>" href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'doc'])) ?>">文档</a>
  <a class="chip <?= $isFileTab ? 'on' : '' ?>" href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'file'])) ?>">
    文件<?= $isFileTab && $fileTotal > 0 ? ' ' . (int)$fileTotal : '' ?>
  </a>
</div>

<?php if ($isFileTab): ?>
  <?php /* ==================== 文件标签：上传 + 列表 ==================== */ ?>

  <?php if ($canWrite): ?>
  <section class="panel upload-panel">
    <h2 class="panel-title">上传文件</h2>
    <form method="post" action="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'file'])) ?>"
          enctype="multipart/form-data" class="upload-form" id="uploadForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="file_upload">

      <?php /*
        用 label 包住 input 做「点击即选」，input 本身用 sr-only 藏起来——
        display:none 会让部分浏览器的「点击选择」失效（Safari 尤其）。
        拖拽支持由 app.js 里的 file-drop 逻辑接管（没有 JS 也能正常点选上传）。
      */ ?>
      <label class="drop-zone" id="dropZone" for="fileInput">
        <div class="drop-ico">⬆</div>
        <div class="drop-main">点击选择文件，或把文件拖到这里</div>
        <div class="drop-hint">
          单个文件最大 <?= (int)$maxMb ?> MB
          <?php if ($exts !== ''): ?>
            <br><span class="drop-exts">支持：<?= e($exts) ?></span>
          <?php endif; ?>
        </div>
        <input type="file" id="fileInput" name="file" class="sr-only" required>
      </label>

      <div class="upload-picked" id="uploadPicked" hidden>
        <span class="upload-picked-name"></span>
        <span class="upload-picked-size muted"></span>
        <button type="button" class="btn sm" id="uploadClear">重选</button>
      </div>

      <div class="form-actions">
        <button class="btn primary" type="submit" id="uploadSubmit" disabled>上传</button>
      </div>
    </form>
    <p class="hint">
      文件存在这个分组下，组内成员都能看到并预览。
      <?php if (function_exists('storage_providers') && !storage_providers(true)): ?>
        <span class="err">注意：还没有启用任何存储平台，上传会失败，请先让管理员到「文件存储」里启用一个。</span>
      <?php endif; ?>
    </p>
  </section>
  <?php elseif (!$files): ?>
    <div class="empty">
      这个分组还没有文件。
      <div class="empty-hint">你在本组没有写权限，联系分组创建者上传。</div>
    </div>
  <?php endif; ?>

  <?php if ($files): ?>
    <div class="file-grid">
      <?php foreach ($files as $f):
        $fe = strtolower((string)$f['ext']);
        $fk = preview_kind($fe);
        $fname = (string)($f['name'] ?: ('file.' . $fe));
        $icon = match ($fk) {
            'image' => '🖼',
            'pdf' => '📕',
            'video' => '🎬',
            'audio' => '🎵',
            'docx' => '📝',
            'xlsx' => '📊',
            'pptx' => '📽',
            'text' => '📃',
            default => '📎',
        };
        $uploader = (string)($f['uploader'] ?: ($f['uploader_name'] ?: ''));
      ?>
        <a class="file-card" href="<?= e(u('view', ['id' => (int)$f['id']])) ?>">
          <div class="file-card-ico"><?= $icon ?></div>
          <div class="file-card-body">
            <div class="file-card-name" title="<?= e($fname) ?>"><?= e($fname) ?></div>
            <div class="file-card-meta">
              <span class="file-ext"><?= e($fe !== '' ? '.' . $fe : '—') ?></span>
              <span><?= e(file_human_size((int)$f['size'])) ?></span>
              <span><?= e(human_date($f['created_at'])) ?></span>
            </div>
            <?php if ($uploader !== ''): ?>
              <div class="file-card-sub">由 <?= e($uploader) ?> 上传</div>
            <?php endif; ?>
          </div>
          <span class="file-card-go">预览 →</span>
        </a>
      <?php endforeach; ?>
    </div>

    <?php if ($pg['pages'] > 1): ?>
      <nav class="pager">
        <?php for ($i = 1; $i <= $pg['pages']; $i++): ?>
          <?php if ($i === 1 || $i === $pg['pages'] || abs($i - $pg['page']) <= 2): ?>
            <a class="page <?= $i === $pg['page'] ? 'on' : '' ?>"
               href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'file', 'p' => $i])) ?>"><?= $i ?></a>
          <?php endif; ?>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
  <?php elseif ($canWrite): ?>
    <div class="empty">这个分组还没有文件，用上面的框上传第一个。</div>
  <?php endif; ?>

<?php else: ?>
  <?php /* ==================== 问答 / 文档标签（原样） ==================== */ ?>

  <?php if (!$rows): ?>
    <div class="empty">
      这个分组还没有内容。
      <?php if ($canWrite): ?>
        <div class="empty-hint"><a href="<?= e(u('entry_edit', ['gid' => $group['id']])) ?>">新建第一条</a></div>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="list">
      <?php foreach ($rows as $r): ?>
        <a class="list-row" href="<?= e(u($r['kind'] === 'doc' ? 'doc' : 'entry', ['id' => $r['id']])) ?>">
          <span class="tag <?= e($r['kind']) ?>"><?= $r['kind'] === 'doc' ? '文档' : '问答' ?></span>
          <span class="list-title">
            <?= e($r['title'] ?: mb_substr((string)$r['question'], 0, 60, 'UTF-8')) ?>
            <?php if ($r['kind'] === 'qa' && $r['question'] !== '' && $r['title'] !== $r['question']): ?>
              <em class="list-sub"><?= e(mb_substr((string)$r['question'], 0, 70, 'UTF-8')) ?></em>
            <?php endif; ?>
          </span>
          <span class="list-time"><?= e(human_date($r['updated_at'])) ?></span>
        </a>
      <?php endforeach; ?>
    </div>

    <?php if ($pg['pages'] > 1): ?>
      <nav class="pager">
        <?php for ($i = 1; $i <= $pg['pages']; $i++): ?>
          <?php if ($i === 1 || $i === $pg['pages'] || abs($i - $pg['page']) <= 2): ?>
            <a class="page <?= $i === $pg['page'] ? 'on' : '' ?>"
               href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => $kind, 'p' => $i])) ?>"><?= $i ?></a>
          <?php endif; ?>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>

<?php if ($canManage): $isDefault = $ownerNick !== '' && $baseName === ''; ?>
<section class="panel">
  <h2 class="panel-title">分组设置</h2>
  <form method="post" action="<?= e(u('g', ['slug' => $group['slug']])) ?>" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="desc">
    <label>一句话说明（可选）
      <input type="text" name="description" maxlength="120" value="<?= e($group['description']) ?>">
    </label>
    <div class="hint">
      改名请到左侧栏：把鼠标移到这个分组的名字上，点右边的「⋯」就能直接改。
      <?php if ($ownerNick !== ''): ?>
        完整名称是「<?= e($ownerNick) ?> · 你填的名字」，前面的昵称会跟着账户昵称自动更新。
        <?php if ($isDefault): ?>留空则保持默认空间「<?= e($ownerNick) ?> 的空间」。<?php endif; ?>
      <?php else: ?>
        这是共享分组（全站共用），改名只影响显示名称，不影响里面的内容与已发出的 API Key。
      <?php endif; ?>
    </div>
    <div class="form-actions">
      <button class="btn primary" type="submit">保存说明</button>
      <a class="btn" href="<?= e(u('account')) ?>">改我的昵称</a>
    </div>
  </form>
</section>
<?php endif; ?>

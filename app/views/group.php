<?php /** @var array $group @var array $rows @var array $pg @var string $kind @var string $q @var bool $canWrite @var bool $canManage @var string $ownerNick @var string $baseName @var bool $isAdmin
 *  @var array $files @var int $fileTotal @var int $fileHit @var int $entryTotal @var int $groupTotal @var int $maxMb @var string $exts
 */
$isFileTab = ($kind === 'file');
$gSlug = (string)$group['slug'];

/**
 * 页内所有链接都从这里拼，保证「关键词 + 标签 + 页码」三样不丢。
 * u() 会把 '' 丢掉，所以 kind='' 自然退化成不带 kind 的地址（= 全部）。
 */
$link = fn(array $extra = []) => u('g', array_merge(['slug' => $gSlug, 'kind' => $kind, 'q' => $q], $extra));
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

<?php /*
  分组内搜索（2.8.1）。

  之前这一页只有下面那排 chips，进到一个几百条的分组后只能靠翻页找；
  想搜必须先回全站搜索页、再手动选范围。这里就地放一个框，关键词天然
  限定在当前分组。

  action 必须是**不带查询串**的 index.php：GET 表单提交会整体替换查询串，
  写 `u('g')`（= index.php?r=g）那个 r 会被浏览器丢掉，全靠下面这排
  hidden 撑住。r / slug / kind 三样都得带，少一个就落到「分组不存在」
  或者莫名其妙跳回「全部」标签。
*/ ?>
<section class="group-search">
  <form class="big-search compact" action="<?= e(u('')) ?>" method="get" autocomplete="off">
    <input type="hidden" name="r" value="g">
    <input type="hidden" name="slug" value="<?= e($gSlug) ?>">
    <?php if ($kind !== ''): ?><input type="hidden" name="kind" value="<?= e($kind) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($q) ?>"
           placeholder="<?= $isFileTab ? '搜索本组文件名…' : '搜索本组的问答和文档…' ?>">
    <button class="btn primary" type="submit">搜索</button>
    <?php if ($q !== ''): ?>
      <a class="btn sm" href="<?= e(u('g', ['slug' => $gSlug, 'kind' => $kind])) ?>">清除</a>
    <?php endif; ?>
  </form>
</section>

<?php /*
  有搜索词时 chips 不带数字。
  踩过：带着词时「全部 0」和下面空状态的「还有 4 条其他内容」紧挨着出现，
  两个数字（0 和 4）摆在一起，看着就像计数坏了。这两个数都各自正确
  （0 = 命中数，4 = 本组总量），但同屏并列必然被读成矛盾。
  搜索态下标签就是纯跳转，数字只在不搜索时才有意义。
*/ ?>
<div class="chips">
  <a class="chip <?= $kind === '' ? 'on' : '' ?>" href="<?= e($link(['kind' => '', 'p' => ''])) ?>">全部<?= $q === '' ? ' ' . (int)$entryTotal : '' ?></a>
  <a class="chip <?= $kind === 'qa' ? 'on' : '' ?>" href="<?= e($link(['kind' => 'qa', 'p' => ''])) ?>">问答</a>
  <a class="chip <?= $kind === 'doc' ? 'on' : '' ?>" href="<?= e($link(['kind' => 'doc', 'p' => ''])) ?>">文档</a>
  <a class="chip <?= $isFileTab ? 'on' : '' ?>" href="<?= e($link(['kind' => 'file', 'p' => ''])) ?>">
    文件<?= ($q === '' && $fileTotal > 0) ? ' ' . (int)$fileTotal : '' ?>
  </a>
  <?php if ($q !== ''): ?>
    <span class="chip scope">关键词：<?= e($q) ?></span>
  <?php endif; ?>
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
  <?php endif; ?>

  <?php /*
    三种空状态要分清，否则用户以为文件丢了：
    ① 本组一个文件都没有（$fileTotal=0）—— 和搜索无关；
    ② 有关键词但没命中 —— 要说清「一共几个、词可能太窄」；
    ③ 有命中 —— 正常出网格。
    以前只有 ① 和 ③，搜不到时直接显示「这个分组还没有文件」，
    在一个明明有 20 个文件的组里显示这句，人会以为数据被删了。
  */ ?>
  <?php if ($fileTotal === 0): ?>
    <div class="empty">
      这个分组还没有文件。
      <?php if (!$canWrite): ?>
        <div class="empty-hint">你在本组没有写权限，联系分组创建者上传。</div>
      <?php endif; ?>
    </div>
  <?php elseif ($q !== '' && !$files): ?>
    <div class="empty">
      没有文件名包含「<?= e($q) ?>」的文件。
      <div class="empty-hint">
        本组一共有 <?= (int)$fileTotal ?> 个文件，试试更短的词（比如只输「报表」），
        或者 <a href="<?= e(u('g', ['slug' => $gSlug, 'kind' => 'file'])) ?>">看全部文件</a>。
      </div>
    </div>
  <?php else: ?>
    <?php if ($q !== ''): ?>
      <div class="result-meta">文件名含「<?= e($q) ?>」的有 <?= (int)$fileHit ?> 个</div>
    <?php endif; ?>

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
               href="<?= e($link(['p' => $i])) ?>"><?= $i ?></a>
          <?php elseif (abs($i - $pg['page']) === 3): ?>
            <span class="page-gap">…</span>
          <?php endif; ?>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>

<?php else: ?>
  <?php /* ==================== 问答 / 文档标签 ==================== */ ?>

  <?php if ($q !== '' && !$rows): ?>
    <?php /* 词没命中，但分组里是有内容的 —— 必须与「分组是空的」区分开 */ ?>
    <div class="empty">
      没有找到和「<?= e($q) ?>」相关的内容。
      <div class="empty-hint">
        <?php if ($entryTotal > 0): ?>
          <?php /* 整个分组有命中，但当前这个标签里没有（例如词只出现在文档里，而看的是问答） */ ?>
          「<?= e($q) ?>」在本组的<?= $kind === 'doc' ? '文档' : '问答' ?>里没有命中，
          换个标签看看能找到 <?= (int)$entryTotal ?> 条，或者
          <a href="<?= e($link(['kind' => '', 'p' => ''])) ?>">看全部</a>。
        <?php elseif ($groupTotal > 0): ?>
          这个分组里还有 <?= (int)$groupTotal ?> 条其他内容，试试更短的词（中文输片段就行，
          比如「库存」「类目」），或者
          <a href="<?= e(u('g', ['slug' => $gSlug, 'kind' => $kind])) ?>">看全部 <?= (int)$groupTotal ?> 条</a>。
        <?php else: ?>
          这个分组还没有内容。
          <?php if ($canWrite): ?>
            <a href="<?= e(u('entry_edit', ['gid' => $group['id']])) ?>">新建第一条</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  <?php elseif (!$rows): ?>
    <div class="empty">
      这个分组还没有内容。
      <?php if ($canWrite): ?>
        <div class="empty-hint"><a href="<?= e(u('entry_edit', ['gid' => $group['id']])) ?>">新建第一条</a></div>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <?php if ($q !== ''): ?>
      <div class="result-meta">找到 <?= (int)$pg['total'] ?> 条和「<?= e($q) ?>」相关的内容</div>
    <?php endif; ?>

    <div class="list">
      <?php foreach ($rows as $r): ?>
        <a class="list-row" href="<?= e(u($r['kind'] === 'doc' ? 'doc' : 'entry', ['id' => $r['id']])) ?>">
          <span class="tag <?= e($r['kind']) ?>"><?= $r['kind'] === 'doc' ? '文档' : '问答' ?></span>
          <span class="list-title">
            <?= highlight(e($r['title'] ?: mb_substr((string)$r['question'], 0, 60, 'UTF-8')), $q) ?>
            <?php if ($r['kind'] === 'qa' && $r['question'] !== '' && $r['title'] !== $r['question']): ?>
              <em class="list-sub"><?= highlight(e(mb_substr((string)$r['question'], 0, 70, 'UTF-8')), $q) ?></em>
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
               href="<?= e($link(['p' => $i])) ?>"><?= $i ?></a>
          <?php elseif (abs($i - $pg['page']) === 3): ?>
            <span class="page-gap">…</span>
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

  <hr class="panel-sep">

  <h2 class="panel-title">复制 / 迁移</h2>
  <p class="hint">把这个分组的整套内容复制一份给自己拆着用，或者迁移给另一个用户交接。
    条目、历史版本、文档关联、附件、外链视频都会一起过去。</p>
  <div class="form-actions">
    <a class="btn" href="<?= e(u('group_copy', ['id' => $group['id']])) ?>">复制或迁移这个分组</a>
  </div>
</section>
<?php endif; ?>
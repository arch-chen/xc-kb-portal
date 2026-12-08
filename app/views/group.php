<?php /** @var array $group @var array $rows @var array $pg @var string $kind @var string $q @var bool $canWrite @var bool $canManage @var string $ownerNick @var string $baseName @var bool $isAdmin
 *  @var array $files @var int $fileTotal @var int $fileHit @var int $entryTotal @var int $groupTotal @var int $maxMb @var string $exts
 *  @var array $crumbs @var int $nodeDepth @var array $kids @var string $charter @var array $charterInherited @var int $subtreeTotal @var array $moveTargets
 */
$isFileTab = ($kind === 'file');
$gSlug = (string)$group['slug'];
$nodeLevel = tree_level_name((int)$nodeDepth);
// 还能不能再往下建一层（库→组→列）
$canAddChild = (int)$nodeDepth < TREE_MAX_DEPTH;
$childLevel = tree_level_name((int)$nodeDepth + 1);

/**
 * 页内所有链接都从这里拼，保证「关键词 + 标签 + 页码」三样不丢。
 * u() 会把 '' 丢掉，所以 kind='' 自然退化成不带 kind 的地址（= 全部）。
 */
$link = fn(array $extra = []) => u('g', array_merge(['slug' => $gSlug, 'kind' => $kind, 'q' => $q], $extra));
?>

<?php /*
  面包屑（3.0.0）。

  为什么必须有：树是三级的，用户在「列」这一层看到的标题只有列名，
  完全不知道自己站在哪个库下面。侧栏虽然也能看出层级，但侧栏是收起的，
  而且深层的行缩进后很容易和同级看混。

  分隔符用「›」不用「/」：路径名本身允许带斜杠（Agent 就是按
  「库/组/列」写的），用斜杠做分隔会和名字里的斜杠混淆。
*/ ?>
<?php if ($crumbs): ?>
<nav class="crumbs" aria-label="层级导航">
  <?php foreach ($crumbs as $i => $c): ?>
    <a href="<?= e(u('g', ['slug' => (string)$c['slug']])) ?>"><?= e((string)$c['name']) ?></a>
    <span class="crumb-sep" aria-hidden="true">›</span>
  <?php endforeach; ?>
  <span class="crumb-cur"><?= e((string)$group['name']) ?></span>
  <span class="crumb-lv"><?= e($nodeLevel) ?></span>
</nav>
<?php endif; ?>

<section class="page-head">
  <div>
    <h1 class="page-title"><?= e($group['name']) ?></h1>
    <p class="page-desc">
      <?php if ($group['description']): ?><?= e($group['description']) ?><?php endif; ?>
      <?php if ($ownerNick !== ''): ?>
        <span class="muted">· 创建者 <?= e($ownerNick) ?></span>
      <?php endif; ?>
      <?php if ($kids): ?>
        <span class="muted">· 含下级共 <?= (int)$subtreeTotal ?> 条内容</span>
      <?php endif; ?>
    </p>
  </div>
  <div class="page-actions">
    <?php if ($canAddChild && $canWrite): ?>
      <a class="btn" href="<?= e(u('group_new', ['parent' => (int)$group['id']])) ?>">＋ 新建<?= e($childLevel) ?></a>
    <?php endif; ?>
    <?php if ($canWrite && !$isFileTab): ?>
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'qa'])) ?>">＋ 新建问答</a>
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'doc'])) ?>">＋ 新建文档</a>
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'sheet'])) ?>">＋ 新建表格</a>
      <a class="btn" href="<?= e(u('entry_edit', ['gid' => $group['id'], 'kind' => 'datatable'])) ?>">＋ 新建数据表</a>
    <?php endif; ?>
  </div>
</section>

<?php /*
  子节点卡片（3.0.0）。

  和下面的条目列表是两种东西，视觉上必须分开：
    上半屏 = 「这个节点里还有哪些子节点」（往下钻）
    下半屏 = 「这个节点（含下列）里有哪些内容」（找东西）
  混在一起会让用户以为组是条目的一条。
*/ ?>
<?php if ($kids && !$isFileTab): ?>
<section class="kid-grid">
  <?php foreach ($kids as $k):
    $kDepth = (int)($k['depth'] ?? 0);
    $kLevel = tree_level_name($kDepth);
    $kHasKids = (bool)tree_children((int)$k['id']);
  ?>
    <a class="kid-card" href="<?= e(u('g', ['slug' => (string)$k['slug']])) ?>">
      <div class="kid-card-top">
        <span class="kid-lv lv<?= $kDepth ?>"><?= e($kLevel) ?></span>
        <span class="kid-card-name" title="<?= e((string)$k['name']) ?>"><?= e((string)$k['name']) ?></span>
      </div>
      <?php if ($k['description']): ?>
        <div class="kid-card-desc"><?= e(mb_substr((string)$k['description'], 0, 60, 'UTF-8')) ?></div>
      <?php endif; ?>
      <div class="kid-card-meta">
        <?= (int)$k['kid_total'] ?> 条<?= $kHasKids ? '内容（含下级）' : '' ?>
        <?php if (trim((string)($k['charter'] ?? '')) !== ''): ?>
          <span class="kid-charter" title="这个节点有宪章">📜</span>
        <?php endif; ?>
      </div>
    </a>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php /*
  宪章（3.0.0）——「项目规章 / 工作规范」。

  放在页面最上方是因为它是**读这个库之前要先看的东西**，不是设置项。
  但要和普通内容区分开：默认折叠（除非本节点还没写过宪章，那时展开给
  空白编辑框当引导），否则每次进组都要滚过一大段规范才能看到内容。

  权限：只有本节点可写的人能编辑；只读成员看到的是纯文本。
  祖先的宪章只读展示——在子节点改字不应该改到整个项目的总纲。
*/ ?>
<section class="charter panel<?= trim((string)$charter) === '' ? ' charter-empty' : '' ?>" id="charter">
  <div class="charter-head">
    <h2 class="panel-title">📜 <?= e($nodeLevel) ?>宪章</h2>
    <?php if (trim((string)$charter) !== ''): ?>
      <span class="charter-meta muted tiny">
        最后更新 <?= e(human_date((string)($group['charter_updated_at'] ?? ''))) ?>
      </span>
    <?php endif; ?>
  </div>

  <?php if (trim((string)$charter) === ''): ?>
    <p class="hint">
      <?php if ($nodeDepth === 0): ?>
        这个库还没有宪章。宪章是给<strong>所有参与这个项目的 Agent 和人</strong>看的长期规则：
        目标方向、写作口径、什么该收什么不该收、遇到分歧怎么判。Agent 每次读这个库之前会先读一遍宪章，
        用来避免把任务跑偏。规范变了就直接改它——旧规则留在正文里只会让后面的判断越来越乱。
      <?php else: ?>
        这个<?= e($nodeLevel) ?>还没有自己的宪章。宪章是可选的：内容不多时不写也行，
        上级的宪章已经对它生效。要补一条只适用于本<?= e($nodeLevel) ?>的约定时写在这里，
        Agent 读到这里会把上级宪章和这一条一起读。
      <?php endif; ?>
      <?php if (!$canWrite): ?>你在这里没有写权限，可以请有权限的人来写。<?php endif; ?>
    </p>
  <?php else: ?>
    <div class="charter-body prose"><?= nl2br(e((string)$charter)) ?></div>
  <?php endif; ?>

  <?php if ($canWrite): ?>
    <details class="charter-edit"<?= trim((string)$charter) === '' ? ' open' : '' ?>>
      <summary><?= trim((string)$charter) === '' ? '开始写宪章' : '修改宪章' ?></summary>
      <form method="post" action="<?= e(u('g', ['slug' => $gSlug])) ?>" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="charter">
        <label class="sr-only" for="charterText">宪章正文</label>
        <textarea id="charterText" name="charter" rows="14" class="charter-textarea"
                  placeholder="例：&#10;一、这个库服务于 XX 项目，目标是……&#10;二、业务数据一律归到「业务数据」组，工作记录归到「工作记录」组。&#10;三、写入前先检索，同义问题合并到已有条目，不要重复新建。&#10;四、旧规则失效时直接删掉，不要留在正文里当历史包袱。"><?= e((string)$charter) ?></textarea>
        <div class="hint">
          支持多行纯文本。留空保存 = 删除这个宪章。
          修改会立刻对之后所有读取生效，已经写进条目的内容不会被追溯修改。
        </div>
        <div class="form-actions">
          <button class="btn primary" type="submit">保存宪章</button>
        </div>
      </form>
    </details>
  <?php endif; ?>

  <?php if ($charterInherited): ?>
    <details class="charter-inherit">
      <summary>继承自上级的宪章（<?= count($charterInherited) ?> 份，只读）</summary>
      <?php foreach ($charterInherited as $ci): ?>
        <div class="charter-inherit-item">
          <div class="charter-inherit-head">
            <strong><?= e((string)$ci['name']) ?></strong>
            <span class="muted tiny"><?= e((string)$ci['level']) ?></span>
          </div>
          <div class="prose"><?= nl2br(e((string)$ci['charter'])) ?></div>
        </div>
      <?php endforeach; ?>
    </details>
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

    <?php if ($moveTargets): ?>
      <form method="post" action="<?= e(u('g', ['slug' => $gSlug])) ?>" class="entry-bulk-bar" id="entryBulkForm" data-entry-bulk novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="move_entries">
        <input type="hidden" name="return_kind" value="<?= e($kind) ?>">
        <input type="hidden" name="return_q" value="<?= e($q) ?>">
        <input type="hidden" name="return_p" value="<?= (int)$pg['page'] ?>">
        <label class="bulk-check"><input type="checkbox" data-entry-select-all> 全选</label>
        <span class="bulk-count" data-entry-count>已选择 0 条</span>
        <select name="target_group_id" required aria-label="移动目标">
          <option value="">移动到…</option>
          <?php foreach ($moveTargets as $mt): ?>
            <option value="<?= (int)$mt['id'] ?>"><?= e(str_repeat('　', (int)($mt['depth'] ?? 0)) . (string)$mt['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn sm primary" type="submit" data-entry-move>移动选中</button>
      </form>
    <?php endif; ?>
    <div class="list">
      <?php foreach ($rows as $r): ?>
        <div class="list-row entry-list-row">
          <?php if ($moveTargets): ?><input class="entry-select" type="checkbox" name="entry_ids[]" value="<?= (int)$r['id'] ?>" form="entryBulkForm" data-entry-select><?php endif; ?>
          <a class="entry-list-link" href="<?= e(u($r['kind'] === 'doc' ? 'doc' : 'entry', ['id' => $r['id']])) ?>">
            <span class="tag <?= e($r['kind']) ?>"><?= $r['kind'] === 'doc' ? '文档' : (($r['kind'] === 'sheet') ? '表格' : (($r['kind'] === 'datatable') ? '数据表' : '问答')) ?></span>
            <span class="list-title">
              <?= highlight(e($r['title'] ?: mb_substr((string)$r['question'], 0, 60, 'UTF-8')), $q) ?>
              <?php if ($r['kind'] === 'qa' && $r['question'] !== '' && $r['title'] !== $r['question']): ?>
                <em class="list-sub"><?= highlight(e(mb_substr((string)$r['question'], 0, 70, 'UTF-8')), $q) ?></em>
              <?php endif; ?>
            </span>
            <span class="list-time"><?= e(human_date($r['updated_at'])) ?></span>
          </a>
        </div>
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
<?php
/**
 * 文件预览页（2.8.0）
 *
 * @var array       $att     附件行
 * @var array|null  $group   所属分组
 * @var string      $kind    image|pdf|video|audio|docx|xlsx|pptx|text|none
 * @var string      $ext
 * @var array|null  $render  preview_render() 的结果（docx/xlsx/pptx）
 * @var array|null  $text    preview_text() 的结果（text）
 * @var array|null  $prev    上一个文件（更新的一条）
 * @var array|null  $next    下一个文件（更旧的一条）
 * @var int         $total
 * @var bool        $canWrite
 */
$title = (string)($att['name'] ?: ('文件.' . $ext));
$size = (int)$att['size'];
$fileUrl = u('f', ['id' => (int)$att['id']]);
$viewUrl = u('view', ['id' => (int)$att['id']]);

/** 类型标签文案 */
$kindLabel = match ($kind) {
    'image' => '图片',
    'pdf' => 'PDF',
    'video' => '视频',
    'audio' => '音频',
    'docx' => 'Word 文档',
    'xlsx' => 'Excel 表格',
    'pptx' => 'PowerPoint',
    'text' => '文本',
    default => strtoupper($ext) . ' 文件',
};
?>
<div class="crumbs">
  <a href="<?= e(u()) ?>">首页</a>
  <span>/</span>
  <?php if ($group): ?>
    <a href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'file'])) ?>"><?= e($group['name']) ?></a>
    <span>/</span>
  <?php endif; ?>
  <span class="crumb-cur"><?= e($title) ?></span>
</div>

<div class="viewer">
  <header class="viewer-head">
    <div class="viewer-title-wrap">
      <span class="tag file-tag"><?= e($kindLabel) ?></span>
      <h1 class="viewer-title"><?= e($title) ?></h1>
    </div>
    <div class="viewer-actions">
      <?php if ($prev): ?>
        <a class="btn sm" href="<?= e(u('view', ['id' => (int)$prev['id']])) ?>" title="上一个（较新）：<?= e((string)$prev['name']) ?>">← 上一个</a>
      <?php endif; ?>
      <?php if ($next): ?>
        <a class="btn sm" href="<?= e(u('view', ['id' => (int)$next['id']])) ?>" title="下一个（较旧）：<?= e((string)$next['name']) ?>">下一个 →</a>
      <?php endif; ?>
      <a class="btn sm primary" href="<?= e($fileUrl) ?>">下载原文件</a>
      <?php if ($group): ?>
        <a class="btn sm" href="<?= e(u('g', ['slug' => $group['slug'], 'kind' => 'file'])) ?>">返回列表</a>
      <?php endif; ?>
    </div>
  </header>

  <div class="viewer-meta">
    <span><?= e(file_human_size($size)) ?></span>
    <span><?= e((string)$att['mime']) ?></span>
    <span>上传于 <?= e(human_date($att['created_at'])) ?></span>
    <?php if ($total > 0): ?><span>本组共 <?= (int)$total ?> 个文件</span><?php endif; ?>
  </div>

  <div class="viewer-body viewer-<?= e($kind) ?>">
    <?php if ($kind === 'image'): ?>
      <div class="viewer-image-wrap">
        <img class="viewer-image" src="<?= e($fileUrl) ?>" alt="<?= e($title) ?>" loading="eager">
      </div>

    <?php elseif ($kind === 'pdf'): ?>
      <?php /*
         PDF 交给浏览器原生阅读器：不解析二进制、不引第三方库，
        用户还能用熟悉的翻页/缩放/搜索。src 指回鉴权代理，不暴露对象存储地址。
      */ ?>
      <iframe class="viewer-pdf" src="<?= e($fileUrl) ?>" title="<?= e($title) ?>"></iframe>
      <p class="viewer-tip muted">
        如果上面没有显示，说明你的浏览器禁用了内置 PDF 阅读器，
        <a href="<?= e($fileUrl) ?>">点这里下载</a>后本地打开。
      </p>

    <?php elseif ($kind === 'video'): ?>
      <video class="viewer-media" controls preload="metadata" src="<?= e($fileUrl) ?>"></video>

    <?php elseif ($kind === 'audio'): ?>
      <div class="viewer-audio-wrap">
        <div class="viewer-audio-ico">♪</div>
        <audio class="viewer-media" controls preload="metadata" src="<?= e($fileUrl) ?>"></audio>
      </div>

    <?php elseif ($kind === 'text' && $text): ?>
      <div class="viewer-textbar">
        <span><?= (int)$text['lines'] ?> 行 · <?= e(file_human_size((int)$text['size'])) ?></span>
        <?php if (!empty($text['truncated'])): ?>
          <span class="err">文件较大，只显示前 512 KB。<a href="<?= e($fileUrl) ?>">下载完整文件</a></span>
        <?php endif; ?>
      </div>
      <?php /* 正文用 e() 转义：文件内容是不可信输入，原样输出就是存储型 XSS */ ?>
      <pre class="viewer-pre"><code><?= e((string)$text['text']) ?></code></pre>

    <?php elseif (in_array($kind, ['docx', 'xlsx', 'pptx'], true)): ?>
      <?php if ($render && !empty($render['ok'])): ?>
        <?php if (!empty($render['truncated'])): ?>
          <div class="viewer-warn">
            内容较多，已截断显示。
            <?php if ($kind === 'xlsx'): ?>最多显示 2000 行 × 60 列。<?php endif; ?>
            <?php if ($kind === 'pptx'): ?>最多显示 100 页。<?php endif; ?>
            <a href="<?= e($fileUrl) ?>">下载完整文件</a>
          </div>
        <?php endif; ?>
        <?php
        /*
         * $render['html'] 是 preview.php 拼出来的 HTML，里面所有用户文本都已经过 e() 转义，
         * 这里不再二次转义（否则会显示成 &lt;p&gt;）。这条信任边界写在 preview.php 顶部。
         */
        ?>
        <article class="viewer-doc"><?= $render['html'] ?></article>
      <?php else: ?>
        <div class="viewer-fallback">
          <div class="viewer-fallback-ico">⚠</div>
          <h2>这个文件没法预览</h2>
          <p><?= e((string)($render['error'] ?? '未知原因')) ?></p>
          <a class="btn primary" href="<?= e($fileUrl) ?>">下载原文件</a>
        </div>
      <?php endif; ?>

    <?php else: ?>
      <div class="viewer-fallback">
        <div class="viewer-fallback-ico">📄</div>
        <h2>这个格式暂不支持在线预览</h2>
        <p>
          <code>.<?= e($ext) ?></code> 这类文件需要专门的软件打开。
          点下面的按钮下载，用本地程序查看。
        </p>
        <a class="btn primary" href="<?= e($fileUrl) ?>">下载原文件（<?= e(file_human_size($size)) ?>）</a>
      </div>
    <?php endif; ?>
  </div>
</div>

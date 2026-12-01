<?php
/** @var array $g @var array $stats @var string $myCode @var string $nick */
$isMove = get_q('mode') === 'move';
?>
<div class="crumbs">
  <a href="<?= e(u()) ?>">首页</a><span>/</span>
  <a href="<?= e(u('g', ['slug' => $g['slug']])) ?>"><?= e($g['name']) ?></a><span>/</span>
  <span class="crumb-cur">复制 / 迁移</span>
</div>

<section class="page-head">
  <div>
    <h1 class="page-title">复制 / 迁移分组</h1>
    <p class="page-desc">把「<?= e($g['name']) ?>」的整套内容交给另一个用户，或者复制一份给自己拆着用。</p>
  </div>
</section>

<section class="panel">
  <h2 class="panel-title">这个分组里有什么</h2>
  <div class="stat-grid">
    <div class="stat"><div class="stat-n"><?= (int)$stats['entries'] ?></div><div class="stat-l">条内容</div></div>
    <div class="stat"><div class="stat-n"><?= (int)$stats['attachments'] ?></div><div class="stat-l">个附件</div></div>
    <div class="stat"><div class="stat-n"><?= (int)$stats['videos'] ?></div><div class="stat-l">个视频</div></div>
    <div class="stat"><div class="stat-n"><?= (int)$stats['members'] ?></div><div class="stat-l">个成员</div></div>
  </div>
  <p class="hint">条目、历史版本、文档关联、附件、外链视频、检索索引都会一起搬过去；
    附件不会重新上传，新分组里的文件指向存储平台上的同一份，不额外占空间。</p>
</section>

<form method="post" action="<?= e(u('group_copy', ['id' => $g['id']])) ?>" class="form">
  <?= csrf_field() ?>

  <section class="panel">
    <h2 class="panel-title">怎么做</h2>
    <div class="checks">
      <label class="check">
        <input type="radio" name="mode" value="copy" <?= $isMove ? '' : 'checked' ?>> 复制
      </label>
      <label class="check">
        <input type="radio" name="mode" value="move" <?= $isMove ? 'checked' : '' ?>> 迁移
      </label>
    </div>
    <div class="hint">
      <b>复制</b>：原来的分组原样保留，另起一个新分组装同样的一份，之后两边互不影响。<br>
      <b>迁移</b>：内容搬到新分组，原分组被清空（分组本身保留，说明里记一笔去向）——
      这样引用它的 API Key 和成员关系不会失效。
    </div>
  </section>

  <section class="panel">
    <h2 class="panel-title">交给谁</h2>
    <label>对方的用户 ID
      <input type="text" name="target_uid" maxlength="30"
             placeholder="u_xxxxxxxxxx，留空表示给自己">
    </label>
    <div class="hint">
      让对方打开「账号」页，把「我的用户 ID」复制给你。你自己的是
      <code><?= e($myCode) ?></code>
      <?php if ($myCode !== ''): ?>
        <button type="button" class="link tiny" data-copy="<?= e($myCode) ?>">复制</button>
      <?php endif; ?>
      。<br>
      留空 = 目标是你自己，用来把一个组拆成两个。
    </div>
    <label>新分组的名称
      <input type="text" name="name" maxlength="60" required
             placeholder="例如：售后处理规范">
    </label>
    <div class="hint">私有分组的完整名称会自动带上前缀，比如「<?= e($nick) ?> · 售后处理规范」；
      交给别人时前缀是对方的昵称。</div>
    <label>说明（可留空）
      <input type="text" name="description" maxlength="200" placeholder="给接手的人留一句背景">
    </label>
  </section>

  <div class="form-actions">
    <button class="btn primary" type="submit"
            onclick="return confirm('确认执行？迁移会清空原分组的内容。')">执行</button>
    <a class="btn" href="<?= e(u('g', ['slug' => $g['slug']])) ?>">取消</a>
  </div>
</form>
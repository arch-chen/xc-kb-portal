<?php /** @var ?array $e @var array $group @var array $links @var array $qaList @var bool $inAdmin */ ?>
<?php
// 后台（管理后台 → 内容）与前台（分组页 / 条目页）共用这套表单，
// 但提交地址与「返回」必须各回各家：后台操作不能把用户甩到前台页面里。
$inAdmin = $inAdmin ?? false;
$route   = $inAdmin ? 'admin_entry_edit' : 'entry_edit';
$backUrl = $inAdmin ? u('admin_content', ['gid' => $group['id']]) : u('g', ['slug' => $group['slug']]);
?>
<div class="crumbs">
  <?php if ($inAdmin): ?>
    <a href="<?= e(u('admin')) ?>">后台</a><span>/</span>
    <a href="<?= e(u('admin_content', ['gid' => $group['id']])) ?>"><?= e($group['name']) ?></a><span>/</span>
  <?php else: ?>
    <a href="<?= e(u()) ?>">首页</a><span>/</span>
    <a href="<?= e(u('g', ['slug' => $group['slug']])) ?>"><?= e($group['name']) ?></a><span>/</span>
  <?php endif; ?>
  <span class="crumb-cur"><?= $e ? '编辑' : '新建' ?></span>
</div>

<?php $isDoc = $e ? $e['kind'] === 'doc' : (get_q('kind') === 'doc'); ?>

<form method="post" action="<?= e(u($route, $e ? ['id' => $e['id']] : ['gid' => $group['id']])) ?>" class="entry-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">

  <section class="panel">
    <div class="form row-form">
      <label class="narrow">类型
        <select name="kind" id="kindSelect">
          <option value="qa" <?= !$isDoc ? 'selected' : '' ?>>问答</option>
          <option value="doc" <?= $isDoc ? 'selected' : '' ?>>文档</option>
          <option value="sheet" <?= ($e['kind'] ?? get_q('kind')) === 'sheet' ? 'selected' : '' ?>>表格</option>
          <option value="datatable" <?= ($e['kind'] ?? get_q('kind')) === 'datatable' ? 'selected' : '' ?>>数据表</option>
        </select>
      </label>
      <label class="grow">标题
        <input type="text" name="title" value="<?= e($e['title'] ?? '') ?>" placeholder="留空自动取问题的前 60 字">
      </label>
    </div>

    <label id="questionRow">问题（可留空）
      <input type="text" name="question" value="<?= e($e['question'] ?? '') ?>" placeholder="用户会怎么问">
    </label>

    <label>正文
      <div class="editor-toolbar" data-editor="bodyEditor">
        <button type="button" data-md-action="heading" title="插入标题">H</button>
        <button type="button" data-md-action="bold" title="粗体"><b>B</b></button>
        <button type="button" data-md-action="italic" title="斜体"><i>I</i></button>
        <button type="button" data-md-action="list" title="项目列表">☷</button>
        <button type="button" data-md-action="table" title="插入表格">▦</button>
        <button type="button" data-md-action="image" title="插入图片">▧</button>
        <button type="button" data-md-action="link" title="插入链接">↗</button>
        <button type="button" data-md-action="quote" title="引用">❝</button>
        <button type="button" data-md-action="code" title="代码块">&lt;/&gt;</button>
        <button type="button" data-md-action="rule" title="分割线">―</button>
        <span class="editor-toolbar-tip">支持 Markdown；表格可直接粘贴 CSV/制表符内容</span>
      </div>
      <textarea id="bodyEditor" name="body" rows="16" class="mono-input"
        placeholder="支持标题、列表、表格、图片、附件链接、代码块……"><?= e($e['body'] ?? '') ?></textarea>
    </label>

    <div class="form row-form">
      <label>来源<input type="text" name="source" value="<?= e($e['source'] ?? '') ?>" placeholder="例如：微信群 / 官网文档"></label>
      <label>来源日期<input type="date" name="source_date" value="<?= e($e['source_date'] ?? '') ?>"></label>
    </div>
  </section>

  <?php if (($e['kind'] ?? get_q('kind')) === 'sheet' || get_q('kind') === 'sheet'): $ss=$e ? sheet_by_entry((int)$e['id']) : null; $sc=$ss ? sheet_cells($ss) : []; ?>
  <section class="panel"><h2 class="panel-title">表格内容</h2><p class="hint">可从 Excel/CSV 复制后粘贴到下方；当前版本不计算公式。</p><textarea name="sheet_cells" rows="10" placeholder="[[\"商品\",\"价格\"],[\"A\",10]]"><?= e(json_encode($sc, JSON_UNESCAPED_UNICODE)) ?></textarea><input type="hidden" name="sheet_rows" value="20"><input type="hidden" name="sheet_cols" value="10"></section>
  <?php endif; ?>

  <?php if (($e['kind'] ?? get_q('kind')) === 'datatable' || get_q('kind') === 'datatable'): $fs=$e ? data_table_fields((int)$e['id']) : []; $rs=$e ? data_table_records((int)$e['id']) : []; ?>
  <section class="panel"><h2 class="panel-title">数据表内容</h2><p class="hint">字段格式：JSON；类型支持 text、number、date、select、checkbox。</p><label>字段定义<textarea name="table_fields" rows="5"><?= e(json_encode(array_map(fn($f)=>['name'=>$f['field_name'],'type'=>$f['field_type']],$fs),JSON_UNESCAPED_UNICODE)) ?></textarea></label><label>记录数据<textarea name="table_records" rows="8"><?= e(json_encode(array_map('data_table_record_data',$rs),JSON_UNESCAPED_UNICODE)) ?></textarea></label></section>
  <?php endif; ?>

  <section class="panel" id="linksPanel" style="<?= $isDoc ? '' : 'display:none' ?>">
    <h2 class="panel-title">收录的问答（勾选后按列表顺序展示）</h2>
    <?php if (!$qaList): ?>
      <div class="empty">这个分组还没有问答条目。</div>
    <?php else: ?>
      <div class="pick-list">
        <?php foreach ($qaList as $qa): ?>
          <label class="pick">
            <input type="checkbox" name="links[]" value="<?= (int)$qa['id'] ?>"
                   <?= in_array((int)$qa['id'], $links, true) ? 'checked' : '' ?>>
            <span class="pick-q"><?= e(mb_substr((string)($qa['question'] ?: $qa['title']), 0, 80, 'UTF-8')) ?></span>
            <span class="mono tiny muted">#<?= (int)$qa['id'] ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <div class="hint">最多显示最近 500 条；要收录更早的问答，可以先在列表里找到它并记住编号。</div>
    <?php endif; ?>
  </section>

  <?php
  /*
   * 外链视频（2.8.2）。
   *
   * 新建条目时还没有 id，视频没法立刻挂上去，所以这里只做「提示 + 先把链接
   * 一起提交」，由 entry_edit_run() 在拿到新 id 之后补写（见那边的注释）。
   * 编辑已有条目时把已挂的视频列出来，可以在查看页逐条移除。
   */
  $entryVideos = $e ? videos_of_entry((int)$e['id']) : [];
  ?>
  <section class="panel">
    <h2 class="panel-title">外链视频 <span class="muted">可选</span></h2>
    <p class="hint">支持哔哩哔哩、YouTube、腾讯视频、优酷、抖音的链接，会直接内嵌播放；
      其他网站的链接只能存成一个跳转链接。b23.tv 这类短链请先点开复制真实地址。</p>

    <?php if ($entryVideos): ?>
      <div class="video-mini">
        <?php foreach ($entryVideos as $v): ?>
          <div class="video-mini-row">
            <span class="tag"><?= e($v['provider_name'] ?: '外链') ?></span>
            <span class="video-mini-title"><?= e($v['title'] !== '' ? $v['title'] : $v['url']) ?></span>
            <label class="check tiny">
              <input type="checkbox" name="video_del[]" value="<?= (int)$v['id'] ?>"> 移除
            </label>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="hint">勾「移除」再点保存，就会把这条视频从内容上摘掉（不会删原平台的视频）。</div>
    <?php endif; ?>

    <div class="video-add">
      <label>新增视频链接
        <input type="url" name="video_url" placeholder="https://www.bilibili.com/video/BV…">
      </label>
      <label>标题（可留空）
        <input type="text" name="video_title" placeholder="例如：开店流程实操演示" maxlength="120">
      </label>
    </div>
    <div class="hint">一次加一个；要加多个，保存后再回来加下一个。</div>
  </section>

  <div class="form-actions sticky">
    <button class="btn primary" type="submit">保存</button>
    <a class="btn" href="<?= e($backUrl) ?>">返回列表</a>
    <?php if ($e): ?>
      <a class="btn" href="<?= e(u('admin_entry_view', ['id' => $e['id']])) ?>" target="_blank">查看</a>
    <?php endif; ?>
  </div>
</form>

<?php if ($e): ?>
  <form method="post" action="<?= e(u($route, ['id' => $e['id']])) ?>"
        onsubmit="return confirm('删除后前台不再显示，确定？')" class="danger-zone">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <button class="link danger" type="submit">删除这条内容</button>
  </form>
<?php endif; ?>

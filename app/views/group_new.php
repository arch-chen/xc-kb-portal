<?php /** @var string $title @var array|null $parent @var array $parentCrumbs @var int $newDepth @var string $newLevelName */
$p = $parent ?? null;
?>

<?php if ($p): ?>
<nav class="crumbs" aria-label="层级导航">
  <?php foreach ($parentCrumbs as $c): ?>
    <a href="<?= e(u('g', ['slug' => (string)$c['slug']])) ?>"><?= e((string)$c['name']) ?></a>
    <span class="crumb-sep" aria-hidden="true">›</span>
  <?php endforeach; ?>
  <span class="crumb-cur">新建<?= e($newLevelName) ?></span>
</nav>
<?php endif; ?>

<section class="page-head">
  <div>
    <h1 class="page-title">新建<?= e($newLevelName) ?></h1>
    <p class="page-desc">
      <?php if ($p): ?>
        它会挂在「<strong><?= e((string)$p['name']) ?></strong>」下面，作为这个<?= e(tree_level_name(max(0, $newDepth - 1))) ?>的<?= e($newLevelName) ?>。
      <?php else: ?>
        新建的是一个<strong>库</strong>。库是最高一级，通常对应一个项目或一个业务域；
        库里面可以再建组来分类，组里面可以再建列来细分。
      <?php endif; ?>
      <?php if ($newDepth === 0): ?>
        你建的库自动拥有读写权限，可以直接往里加内容，也可以为它创建 API Key 交给 Agent 用。
      <?php endif; ?>
    </p>
  </div>
</section>

<?php if ($newDepth === 0): ?>
  <?php /*
    只在建「库」时解释三级结构。
    建组/列时不用再讲一遍——用户已经在树里了，那段话只是噪声。
  */ ?>
  <section class="panel tree-help">
    <h2 class="panel-title">三级结构怎么用</h2>
    <div class="tree-help-grid">
      <div class="tree-help-item">
        <div class="tree-help-lv lv0">库</div>
        <div>
          <strong>一个项目 / 一个业务域</strong>
          <p>整个项目长期遵守的规范（宪章）写在这一层，库下面所有组和列都会继承。</p>
        </div>
      </div>
      <div class="tree-help-item">
        <div class="tree-help-lv lv1">组</div>
        <div>
          <strong>一类内容</strong>
          <p>例如「业务数据」「工作记录」「参考资料」各建一个组，把不同性质的内容分开。</p>
        </div>
      </div>
      <div class="tree-help-item">
        <div class="tree-help-lv lv2">列</div>
        <div>
          <strong>组内的细分</strong>
          <p>比如「业务数据」下面再分「价格」「库存」「物流」。内容少时可以跳过这一层。</p>
        </div>
      </div>
    </div>
  </section>
<?php endif; ?>

<section class="panel">
  <form method="post" action="<?= e(u('group_new', $p ? ['parent' => (int)$p['id']] : [])) ?>" class="form">
    <?= csrf_field() ?>
    <?php if ($p): ?>
      <input type="hidden" name="parent" value="<?= (int)$p['id'] ?>">
    <?php endif; ?>
    <label><?= field_label(
        $newLevelName . '名称',
        $p
            ? '名字只在同一个上级下唯一。不同项目下都可以有「业务数据」，不会冲突。'
            : '完整名称会自动带上「' . nick_of(current_user() ?: []) . ' · 」前缀，管理员一看就知道归谁。名字可以改，改名后 API 返回的标识不变。'
    ) ?>
      <input type="text" name="name" required maxlength="60"
             placeholder="<?= e($newDepth === 0 ? '例如：跨境电商项目 / 售后知识' : ($newDepth === 1 ? '例如：业务数据 / 工作记录 / 参考资料' : '例如：价格 / 库存 / 物流')) ?>" autofocus>
    </label>
    <label><?= field_label('一句话说明（可选）', '写清这里收什么内容。之后在列表、搜索、API 返回和子节点卡片上都会显示。') ?>
      <input type="text" name="description" maxlength="120" placeholder="这里收什么内容">
    </label>
    <div class="form-actions">
      <button class="btn primary" type="submit">创建</button>
      <a class="btn" href="<?= e($p ? u('g', ['slug' => (string)$p['slug']]) : u()) ?>">取消</a>
    </div>
  </form>
</section>

<div class="hint muted tiny">
  <?php if ($p): ?>
    建好后可以在这里写「<?= e(tree_level_name($newDepth)) ?>宪章」，作为对上级宪章的补充约定。
  <?php else: ?>
    想让同事看你的库，让管理员在「分组授权」里给他开读权限即可。
    给 Agent 用的 Key 可以按库 / 组 / 列逐级勾选授权范围，不必整个库都放出去。
  <?php endif; ?>
</div>

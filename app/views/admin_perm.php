<?php /** @var array $user @var array $groups @var array $perms @var array $privateSpaces */ ?>
<div class="crumbs">
  <a href="<?= e(u('admin')) ?>">后台</a><span>/</span>
  <a href="<?= e(u('admin_users')) ?>">用户</a><span>/</span>
  <span class="crumb-cur">分组授权</span>
</div>

<section class="page-head">
  <div>
    <h1 class="page-title">分组授权 · <?= e($user['username']) ?></h1>
    <p class="page-desc">
      勾选他能读的分组。写权限通常不用给人，除非需要人工编辑内容；API Key 的写权限也不会超过这里。
    </p>
  </div>
</section>

<?php if ($privateSpaces): ?>
  <section class="panel">
    <h2 class="panel-title">私有空间</h2>
    <p class="page-desc">
      私有空间只属于创建者本人，不在这里授权，管理员也无法把人加进去——这是数据隔离的底线。
      下面列出全部私有空间，供你了解归属；需要看内容请到「内容管理」。
    </p>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>空间</th><th>归属</th><th>条目</th></tr></thead>
        <tbody>
        <?php foreach ($privateSpaces as $g): ?>
          <tr>
            <td><strong><?= e($g['name']) ?></strong>
              <div class="tiny muted mono"><?= e($g['slug']) ?></div></td>
            <td>
              <?php if ((int)$g['owner_id'] === (int)$user['id']): ?>
                <span class="pill ok">当前用户</span>
              <?php else: ?>
                <?= e($g['owner_name'] ?: '（已删除用户）') ?>
              <?php endif; ?>
            </td>
            <td class="tiny"><?= group_entry_count((int)$g['id']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<form method="post" action="<?= e(u('admin_perm', ['uid' => $user['id']])) ?>">
  <?= csrf_field() ?>
  <section class="panel">
    <h2 class="panel-title">共享分组</h2>
    <p class="page-desc">
      按库 / 组 / 列逐级勾选。勾「库」= 他能看库里全部组和列；只想给某个组（比如外包只看「参考资料」）
      就只勾那个组。右侧「写」是独立开关：勾了库的写、组的只读，他在库里能改、在该组只能看。
    </p>
    <div class="tree-pick">
      <?php
      $pickNodes = $groups;
      $pickChecked = [];
      foreach ($groups as $g) {
          $p = $perms[(int)$g['id']] ?? ['read' => false, 'write' => false];
          if ($p['read'] || $p['write']) {
              $pickChecked[(int)$g['id']] = ['read' => (bool)$p['read'], 'write' => (bool)$p['write']];
          }
      }
      $pickName = 'node';
      $pickCompact = true;
      // 后台是管理员在配权限，每个节点对他自己都可写 → 全放开勾选
      $pickGranted = $pickGranted ?? [];
      require BASE_PATH . '/app/views/_tree_pick.php';
      ?>
    </div>

    <?php if (!$groups): ?>
      <div class="empty">还没有共享分组，可以到 <a href="<?= e(u('admin_groups')) ?>">分组管理</a> 建一个。</div>
    <?php endif; ?>

    <?php /*
      旧版逐个列 slug 与条目数的表格保留成折叠区。
      管理员排查「这个组到底叫什么、有多少内容」时需要它，但日常授权看树就够了。
    */ ?>
    <?php if ($groups): ?>
    <details class="fold" style="margin-top:12px">
      <summary>查看节点明细（标识 / 条目数）</summary>
      <div class="fold-body">
        <div class="table-wrap">
          <table class="table perm-table">
            <thead><tr><th>节点</th><th>层级</th><th>标识</th><th>条目</th></tr></thead>
            <tbody>
            <?php foreach ($groups as $g): ?>
              <tr>
                <td><strong><?= e($g['name']) ?></strong></td>
                <td class="tiny"><?= e(tree_level_name((int)($g['depth'] ?? 0))) ?></td>
                <td class="tiny muted mono"><?= e($g['slug']) ?></td>
                <td class="tiny"><?= group_entry_count((int)$g['id']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </details>
    <?php endif; ?>

    <div class="form-actions">
      <button class="btn primary" type="submit">保存权限</button>
      <span class="hint">勾了「写」会自动包含读，不用再把「读」也点一遍。</span>
    </div>
  </section>
</form>

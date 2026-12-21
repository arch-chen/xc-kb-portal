<?php
/** @var string $content */
$u = current_user();
$navGroups = $u ? my_groups((int)$u['id']) : [];
$route = get_q('r');
$f = flash();
$section = $u ? nav_section($route) : '';
$isAdmin = $u ? is_admin($u) : false;
// 当前分组：分组页地址是 ?r=g&slug=xxx。侧栏「⋯」改名成功后要把主区标题一起改掉，
// 所以这里把当前分组的 id 交给前端（body 的 data-cur-group-id）。
$curSlug = $route === 'g' ? (string)get_q('slug', '') : '';
$curGroupId = 0;
if ($curSlug !== '') {
    foreach ($navGroups as $ng) {
        if ((string)$ng['slug'] === $curSlug) {
            $curGroupId = (int)$ng['id'];
            break;
        }
    }
}
// 左栏常驻两块：「我的分组」+「AI 工作台（对话列表 / 新对话）」，所有页面都在。
// 会话侧栏由 nav_agent_side() 统一渲染，视图不再各自塞 side_panel。
// 主区内容仍按路由各自渲染，首页 / 分组页 / AI 工作台依旧是独立页面。
?>
<!DOCTYPE html>
<html lang="zh-CN" data-theme="system">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(page_title((string)($title ?? ''))) ?></title>
<?= site_favicon_tag() ?>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>?v=<?= e(asset_ver('app.css')) ?>">
<script>
(function () {
  try {
    var t = localStorage.getItem('kb-theme') || 'system';
    document.documentElement.setAttribute('data-theme', t);
  } catch (e) {}
})();
</script>
</head>
<body<?= $curGroupId > 0 ? ' data-cur-group-id="' . $curGroupId . '"' : '' ?>>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="<?= e(u()) ?>">
      <?= site_brand_mark() ?>
      <span class="brand-text"><?= e(app_name()) ?></span>
    </a>

    <?php /*
      侧栏这个框是**全站**搜索（action → ?r=search）。
      2.8.1 起分组页也有了自己的搜索框，两个框如果都从 ?q= 回填，
      就会出现「左边写着『头程』、右边也写着『头程』」——一字不差却
      一个是全站搜、一个是本组搜，用户根本分不清哪个词会作用到哪。
      所以这里只在自己这条路由（search）上回填，分组页留空。
    */ ?>
    <form class="side-search" action="<?= e(u('search')) ?>" method="get">
      <input type="hidden" name="r" value="search">
      <input type="search" name="q" placeholder="搜索…" value="<?= e($route === 'search' ? get_q('q') : '') ?>">
    </form>

    <div class="side-section">
      <?php
      /*
       * 3.0.0：侧栏从「平铺分组」变成「库 / 组 / 列」树。
       *
       * 渲染策略：
       *   - my_groups() 已按 path 深度优先排好，且带 __access 标记（自己/后代被授权）；
       *   - 只渲染 __access=true 的节点，以及**它们在可见子树里确实有后代的祖先**；
       *     一条都不通的路径不显示，否则侧栏会被一堆空库塞满；
       *   - 当前节点（$curGroupId）的祖先自动展开，否则打开一个深层页面时
       *     侧栏上它自己是收起的，看不出自己在哪。
       *
       * 折叠状态不落库，用浏览器 localStorage 记（见 app.js 的 side-tree 段），
       * 换设备不跟着走——这是导航偏好，不是数据。
       */
      $sideMine = $navGroups;

      $byParent = [];
      foreach ($sideMine as $row) {
          $byParent[(int)($row['parent_id'] ?? 0)][] = $row;
      }
      // 当前节点的祖先链（用来强制展开）
      $curChain = [];
      if ($curGroupId > 0) {
          foreach ($sideMine as $row) {
              if ((int)$row['id'] === $curGroupId) {
                  foreach (array_filter(explode('/', (string)($row['path'] ?? '')), static fn($s) => $s !== '') as $pid) {
                      $curChain[(int)$pid] = true;
                  }
                  break;
              }
          }
      }

      // 判断某节点下是否还有可见后代（决定要不要画折叠箭头）
      // 注意 use (&$hasVisibleChild)：闭包不继承外部变量，漏了自己就调不起来
      $hasVisibleChild = static function (int $id) use (&$byParent, &$hasVisibleChild): bool {
          $kids = $byParent[$id] ?? [];
          foreach ($kids as $k) {
              if (!empty($k['__access'])) {
                  return true;
              }
              if ($hasVisibleChild((int)$k['id'])) {
                  return true;
              }
          }
          return false;
      };

      $renderNode = static function (array $g, int $depth) use (&$renderNode, &$byParent, &$hasVisibleChild, $curSlug, $curGroupId, $curChain, $u): void {
          $gid = (int)$g['id'];
          $slug = (string)$g['slug'];
          $access = !empty($g['__access']);
          $isCur = $curGroupId === $gid;
          $canRename = $u ? can_rename_group((int)$u['id'], $gid) : false;
          $gPrefix = (int)$g['owner_id'] > 0 ? (group_owner_nick($g) . GROUP_SEP) : '';
          $expandable = $hasVisibleChild($gid);
          $forceOpen = isset($curChain[$gid]);
          $lvl = tree_level_name((int)($g['depth'] ?? 0));
          ?>
          <?php
          // class 拼串要 trim：模板里条件类很容易拼出 "side-item active " 这种尾空格，
          // 历史上的高亮断言是按 `class="side-item active"` 精确匹配的，多一个空格就红。
          $itemCls = trim('side-item ' . ($isCur ? 'active' : '') . ' ' . ($access ? '' : 'ghost'));
          ?>
          <div class="side-tree-node depth-<?= $depth ?>" data-id="<?= $gid ?>">
            <div class="side-group-row" data-id="<?= $gid ?>"
                 data-slug="<?= e($slug) ?>"
                 data-name="<?= e((string)$g['name']) ?>"
                 data-prefix="<?= e($gPrefix) ?>"
                 style="padding-left: <?= 4 + $depth * 14 ?>px">
              <?php if ($expandable): ?>
                <button type="button" class="side-tree-toggle<?= $forceOpen ? ' open' : '' ?>"
                        data-tree-toggle="<?= $gid ?>" aria-label="展开/收起">▸</button>
              <?php else: ?>
                <span class="side-tree-toggle placeholder"></span>
              <?php endif; ?>
              <a class="<?= e($itemCls) ?>"
                 href="<?= e(u('g', ['slug' => $slug])) ?>"
                 title="<?= e($lvl . '：' . $g['name']) ?>">
                <span class="dot lv<?= (int)($g['depth'] ?? 0) ?>"></span>
                <span class="side-item-text"><?= e($g['name']) ?></span>
                <?php if (!$access): ?><span class="side-lock" title="仅作路径显示，你在这个节点上没有权限">🔒</span><?php endif; ?>
              </a>
              <?php if ($canRename): ?>
                <button type="button" class="side-group-more" aria-label="节点操作"
                        title="重命名" data-id="<?= $gid ?>">⋯</button>
              <?php endif; ?>
            </div>
            <?php
            $visibleKids = array_values(array_filter($byParent[$gid] ?? [], static function ($k) use ($hasVisibleChild) {
                return !empty($k['__access']) || $hasVisibleChild((int)$k['id']);
            }));
            if ($visibleKids):
            ?>
              <div class="side-tree-kids<?= $forceOpen ? ' open' : '' ?>" data-tree-kids="<?= $gid ?>">
                <?php foreach ($visibleKids as $k) { $renderNode($k, $depth + 1); } ?>
              </div>
            <?php endif; ?>
          </div>
          <?php
      };
      ?>

      <div class="side-title">我的知识库</div>
      <nav class="side-nav side-tree">
        <?php
        $roots = array_values(array_filter($byParent[0] ?? [], static function ($r) use ($hasVisibleChild) {
            return !empty($r['__access']) || $hasVisibleChild((int)$r['id']);
        }));
        ?>
        <?php if (!$roots): ?>
          <div class="side-empty"><?= $isAdmin ? '你还没有自己的知识库；可到「管理后台 → 分组」里建，或让别人授权给你' : '还没有被授权的知识库' ?></div>
        <?php endif; ?>
        <?php foreach ($roots as $g) { $renderNode($g, 0); } ?>
      </nav>
    </div>

    <?= $u ? nav_agent_side((int)$u['id'], (int)($GLOBALS['agent_run_id'] ?? 0)) : '' ?>

    <div class="side-foot">
      <?= nav_subscribe_item($u) ?>
      <a class="side-item <?= $route === 'group_new' ? 'active' : '' ?>" href="<?= e(u('group_new')) ?>"><span class="ico">＋</span>新建知识库</a>
      <?php if (ai_on()): ?>
        <a class="side-item <?= $route === 'agent' ? 'active' : '' ?>" href="<?= e(u('agent')) ?>"><span class="ico">⌘</span>AI 工作台</a>
      <?php endif; ?>
      <a class="side-item <?= $section === 'account' ? 'active' : '' ?>" href="<?= e(u('account')) ?>"><span class="ico">👤</span>账户设置</a>
      <?php if ($isAdmin): ?>
        <a class="side-item <?= $section === 'admin' ? 'active' : '' ?>" href="<?= e(u('admin')) ?>"><span class="ico">⚙</span>管理后台</a>
      <?php endif; ?>
      <button type="button" class="side-item theme-btn" id="themeBtn">
        <span class="ico" id="themeIco">◐</span><span id="themeLabel">跟随系统</span>
      </button>
      <form method="post" action="<?= e(u('logout')) ?>" class="logout-form">
        <?= csrf_field() ?>
        <button type="submit" class="side-item"><span class="ico">↪</span>退出登录</button>
      </form>
    </div>
  </aside>

  <?php
  /*
   * 阅读类页面给 main 加内容栏类，把「宽窄打架」收成一条。
   *
   * 踩过的坑：用户报「页面中的信息严重偏左，右边空了很多」。量下来不是
   * 「没居中」—— 正文 .prose 有 78ch 护栏且已经 margin-inline:auto，在
   * .entry 里确实是居中的。真正刺眼的是**同一页上宽度打架**：
   *   · 正文 78ch ≈ 643px（1920 屏上只占 33%）
   *   · 下面「历史版本」面板却是满宽 1584px
   *   · 面包屑又贴在最左
   * 三块左边缘各在一边，看着就像排版坏了。修法是整页收进统一内容栏，
   * 栏内所有块同宽同左边缘，剩下的空白左右均分。
   *
   * 文档页单独一档：它是「目录 200px + 正文」双列，压到 812 会太挤。
   */
  $readingRoutes = ['entry', 'view'];
  $isReading = in_array($route, $readingRoutes, true);
  $isDoc = $route === 'doc';
  $mainClass = 'main'
      . ($route === 'agent' ? ' main-agent' : '')
      . ($isReading ? ' main-reading' : '')
      . ($isDoc ? ' main-doc' : '');
  ?>
  <main class="<?= e($mainClass) ?>">
    <div class="topbar">
      <button class="menu-btn" type="button" id="menuBtn" aria-label="菜单">☰</button>
      <a class="who" href="<?= e(u('account')) ?>" title="账户设置"><?= e($u ? ($u['display_name'] ?: $u['username']) : '未登录') ?><?= $isAdmin ? ' · 管理员' : '' ?></a>
      <span class="topbar-spacer"></span>
      <?= github_corner_link('inline') ?>
    </div>

    <?php if ($f): ?>
      <div class="flash <?= e($f['t']) ?>"><?= e($f['m']) ?></div>
    <?php endif; ?>

    <?= nav_subnav($route) ?>

    <?= $content ?>

    <?= site_footer_html() ?>
  </main>
</div>
<script src="<?= e(asset('app.js')) ?>?v=<?= e(asset_ver('app.js')) ?>"></script>
<script src="<?= e(asset('group-rename.js')) ?>?v=<?= e(asset_ver('group-rename.js')) ?>"></script>
<script src="<?= e(asset('ai-guide.js')) ?>?v=<?= e(asset_ver('ai-guide.js')) ?>"></script>
<script src="<?= e(asset('agent-side.js')) ?>?v=<?= e(asset_ver('agent-side.js')) ?>"></script>
<?php /* 只在系统 Key 页加载：这脚本一两行逻辑，没必要全站都带一趟请求 */ ?>
<?php if (($route ?? '') === 'admin_syskeys'): ?>
<script src="<?= e(asset('syskey.js')) ?>?v=<?= e(asset_ver('syskey.js')) ?>"></script>
<?php endif; ?>
<?php if (($route ?? '') === 'admin_vector'): ?>
<script src="<?= e(asset('vector.js')) ?>?v=<?= e(asset_ver('vector.js')) ?>"></script>
<?php endif; ?>
</body>
</html>

<?php
/**
 * 树形分级勾选片段（3.0.0）。
 *
 * 用在两个地方：用户端「新建 Key」、后台「分组授权」。两处的勾选语义完全一样
 * （勾库=库下全部、勾组=组下全部列，可混搭，读写分别勾），所以渲染只有这一份。
 * 各写一遍的结果一定是「后台能勾读写、前台只能勾读」这种不对称。
 *
 * 需要的变量（由 view() 的 extract 传进来）：
 *   $pickNodes    array  节点列表，必须已按 path 排好序（深度优先）
 *   $pickChecked  array  [gid => ['read'=>bool,'write'=>bool]] 当前已勾的
 *   $pickName     string 节点复选框 name 前缀（默认 node）
 *   $pickGranted  array  [gid => ['read'=>bool,'write'=>bool]] 当前用户在这些节点上
 *                        自己拥有的权限；没权限的节点整行禁用（勾了也不生效）
 *   $pickCompact  bool   紧凑模式（后台表格里用，隐藏说明文字）
 *
 * 条目级（3.0.0 新增，可选）：
 *   $pickEntries       array  条目列表，每项需有 id / group_id / kind / title / question
 *   $pickEntryChecked  array  [eid => ['read'=>bool,'write'=>bool]]
 *   $pickEntryName     string 条目复选框 name 前缀（默认 entry）
 *   $pickEntryGranted  array  [eid => ['read'=>bool,'write'=>bool]] 用户自身的权限
 *   $pickEntryTotal    int    该范围内条目总数（超过 $pickEntries 条数时提示截断）
 *
 * 提交形状（不是 checkbox 的 checked 值，而是两份 id 列表）：
 *   <name>_ids[]=5       勾了这个节点（读）
 *   <name>_write[]=5     这个节点还要写
 *   entry_ids[]=9        单独勾了这一条（读）
 *   entry_write[]=9      这一条还要写
 *
 * 为什么不用 `node[5][read]` 这种嵌套名字：PHP 收到嵌套数组后要区分
 * 「没提交」「提交了空」，而 checkbox 未勾选是**完全不提交**，两者在
 * $_POST 里长得一样（都是 key 不存在）。用两份平铺列表，存在即勾选，
 * 语义没有歧义。也顺手避开了 max_input_vars 被嵌套结构吃掉的问题。
 *
 * 为什么条目挂在节点下面而不是单独一段列表：用户的说法是
 * 「库的下级有组和文档，那也可以分别勾选文档和组」——条目在树里的位置
 * 本身就是权限线索（这条属于哪个组）。单独排一段列表会丢掉这个上下文，
 * 而且看不出「这个组的条目已经被组级勾选覆盖了」。
 */

$pickNodes        = $pickNodes ?? [];
$pickChecked      = $pickChecked ?? [];
$pickName         = $pickName ?? 'node';
$pickGranted      = $pickGranted ?? [];
$pickCompact      = $pickCompact ?? false;
$pickEntries      = $pickEntries ?? [];
$pickEntryChecked = $pickEntryChecked ?? [];
$pickEntryName    = $pickEntryName ?? 'entry';
$pickEntryGranted = $pickEntryGranted ?? [];
$pickEntryTotal   = (int)($pickEntryTotal ?? count($pickEntries));

if (!$pickNodes) {
    echo '<div class="empty tiny">没有可授权的节点。</div>';
    return;
}

// 按父级分组，递归渲染
$pickByParent = [];
foreach ($pickNodes as $n) {
    $pickByParent[(int)($n['parent_id'] ?? 0)][] = $n;
}
// 条目按所属节点分组
$pickEntriesByNode = [];
foreach ($pickEntries as $en) {
    $pickEntriesByNode[(int)($en['group_id'] ?? 0)][] = $en;
}

/**
 * 「这个节点及其祖先里有没有被勾选的」。
 * 用于显示「继承自上级」的灰态：父节点勾了，子节点就不必再勾，
 * 但要让人看得见「它其实已经覆盖到了」，否则会以为漏勾。
 */
$pickInherit = static function (array $n, array $checked): ?array {
    $path = (string)($n['path'] ?? '');
    $ids = array_filter(explode('/', $path), static fn($s) => $s !== '');
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id === (int)$n['id']) {
            continue; // 自己不算继承
        }
        if (isset($checked[$id])) {
            return ['id' => $id, 'perm' => $checked[$id]];
        }
    }
    return null;
};

/**
 * 渲染一条条目。
 *
 * 与节点行的区别：
 *   - 没有「含下级」也没有「继承自上级」——条目是叶子，只能整个算
 *   - 缩进比所属节点深一层，视觉上挂在节点下
 *   - 名字截断到 40 字：一条问答的问题可能很长，全铺开会把整棵树撑爆
 */
$renderPickEntry = static function (array $en, int $depth) use (
    $pickEntryChecked, $pickEntryName, $pickEntryGranted
): void {
    $eid = (int)$en['id'];
    $own = $pickEntryChecked[$eid] ?? null;
    $grant = $pickEntryGranted[$eid] ?? null;
    $disabled = $grant === null;
    $canW = $grant !== null && !empty($grant['write']);
    $isDoc = (string)($en['kind'] ?? 'qa') === 'doc';
    $label = trim((string)($en['title'] ?? ''));
    if ($label === '') {
        $label = trim((string)($en['question'] ?? ''));
    }
    if ($label === '') {
        $label = '（无标题）#' . $eid;
    }
    $short = mb_strlen($label, 'UTF-8') > 40 ? mb_substr($label, 0, 40, 'UTF-8') . '…' : $label;
    ?>
    <div class="pick-row pick-entry<?= $disabled ? ' pick-disabled' : '' ?>"
         data-pick-kind="entry"
         style="--pick-indent: <?= 4 + $depth * 16 ?>px">
      <label class="pick-main">
        <input type="checkbox" name="<?= e($pickEntryName) ?>_ids[]" value="<?= $eid ?>"
               <?= $own ? 'checked' : '' ?> <?= $disabled ? 'disabled' : '' ?>
               data-pick-entry="<?= $eid ?>"
               data-pick-write="<?= $canW ? 1 : 0 ?>">
        <span class="pick-kind"><?= $isDoc ? '文档' : '问答' ?></span>
        <span class="pick-name" title="<?= e($label) ?>"><?= e($short) ?></span>
      </label>

      <label class="pick-w" title="<?= $canW ? '允许这把 Key 修改这一条' : '你没有这一条的写权限' ?>">
        <input type="checkbox" name="<?= e($pickEntryName) ?>_write[]" value="<?= $eid ?>"
               <?= ($own && !empty($own['write'])) ? 'checked' : '' ?>
               <?= ($disabled || !$canW) ? 'disabled' : '' ?>
               data-pick-write-for="<?= $eid ?>">
        <span>写</span>
      </label>

      <?php if ($disabled): ?>
        <span class="pick-inh">无权限</span>
      <?php endif; ?>
    </div>
    <?php
};

$renderPick = static function (array $n, int $depth) use (
    &$renderPick, $renderPickEntry, $pickByParent, $pickEntriesByNode,
    $pickChecked, $pickName, $pickGranted, $pickInherit
): void {
    $gid = (int)$n['id'];
    $own = $pickChecked[$gid] ?? null;
    $inh = $own ? null : $pickInherit($n, $pickChecked);
    $grant = $pickGranted[$gid] ?? null;
    // 用户自己在这个节点没有权限 → 不允许勾（勾了 Key 也不会生效，纯误导）
    $disabled = $grant === null;
    $canW = $grant !== null && !empty($grant['write']);
    $level = tree_level_name((int)($n['depth'] ?? 0));
    $hasKids = !empty($pickByParent[$gid]);
    $entries = $pickEntriesByNode[$gid] ?? [];
    ?>
    <div class="pick-row<?= $depth > 0 ? ' pick-child' : '' ?><?= $disabled ? ' pick-disabled' : '' ?>"
         data-pick-kind="node"
         style="--pick-indent: <?= 4 + $depth * 16 ?>px">
      <label class="pick-main">
        <input type="checkbox" name="<?= e($pickName) ?>_ids[]" value="<?= $gid ?>"
               <?= $own ? 'checked' : '' ?> <?= $disabled ? 'disabled' : '' ?>
               data-pick-node="<?= $gid ?>"
               data-pick-write="<?= $canW ? 1 : 0 ?>">
        <span class="dot lv<?= (int)($n['depth'] ?? 0) ?>"></span>
        <span class="pick-name"><?= e((string)$n['name']) ?></span>
        <span class="pick-lv"><?= e($level) ?></span>
        <?php if ($hasKids || $entries): ?>
          <span class="pick-kids-note">含下级<?= $entries ? '·' . count($entries) . ' 条' : '' ?></span>
        <?php endif; ?>
      </label>

      <label class="pick-w" title="<?= $canW ? '允许这把 Key 在这个节点写入' : '你没有这个节点的写权限' ?>">
        <input type="checkbox" name="<?= e($pickName) ?>_write[]" value="<?= $gid ?>"
               <?= ($own && !empty($own['write'])) ? 'checked' : '' ?>
               <?= ($disabled || !$canW) ? 'disabled' : '' ?>
               data-pick-write-for="<?= $gid ?>">
        <span>写</span>
      </label>

      <?php if ($inh): ?>
        <span class="pick-inh" title="上级已被勾选：权限按最宽松继承，这个节点已经覆盖到了">
          继承自 #<?= (int)$inh['id'] ?>
        </span>
      <?php endif; ?>
      <?php if ($disabled): ?>
        <span class="pick-inh">无权限</span>
      <?php endif; ?>
    </div>
    <?php
    foreach ($pickByParent[$gid] ?? [] as $k) {
        $renderPick($k, $depth + 1);
    }
    // 条目排在所有子节点之后：子节点是「结构」，条目是「内容」，
    // 混排会让人以为条目是某个子节点的下级。
    foreach ($entries as $en) {
        $renderPickEntry($en, $depth + 1);
    }
};

foreach ($pickByParent[0] ?? [] as $root) {
    $renderPick($root, 0);
}

if ($pickEntryTotal > count($pickEntries)) {
    echo '<div class="pick-more tiny muted">条目太多，这里只列出最近 '
        . count($pickEntries) . ' 条（共 ' . $pickEntryTotal . ' 条）。'
        . '要授权更早的条目，直接勾它所在的组/列更快——组级授权本来就覆盖组下全部内容。</div>';
}

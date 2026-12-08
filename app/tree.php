<?php
declare(strict_types=1);

/**
 * 三级（未来 N 级）树：库 / 组 / 列。
 *
 * 设计取舍：**物化路径**（materialized path），不是 parent_id 递归查询。
 *
 * 为什么不用递归 CTE：
 *   - MySQL 5.7 没有 WITH RECURSIVE，宝塔老站点大量还是 5.7；
 *   - SQLite 有但语法与 MySQL 不一致，每次改动都要写两套；
 *   - 递归查询在「一次搜索要展开全部后代」这种热路径上是 N 次往返。
 * 物化路径的代价是「移动节点要重写整棵子树的 path」，但移动是低频操作（几个月一次），
 * 读是高频操作（每次搜索、每次列表）。把成本放在写侧，方向是对的。
 *
 * path 的形状：`/1/5/12/`
 *   - 前后都带斜杠，这样 `LIKE '/1/5/%'` 不会误命中 `/1/50/`；
 *   - 自己的 id 也在 path 里，所以「查自己的子树」= `path LIKE '<自己的path>%'`；
 *   - depth：库=0，组=1，列=2（用 path 的斜杠数推，不单独存也能算，
 *     但单独存一列可以让「按层级筛选」直接走索引，不必运行时算）。
 *
 * 关键约定：**entries.group_id 指向任意层级节点**。
 * 条目可以挂在库上、组上、或列上。列名故意不改（仍叫 group_id）——
 * 改列名要动 34 处 API 调用点 + 全部历史脚本，收益只是名字好听。
 * 语义上它就是「这个条目属于树的哪个节点」。
 */

/** 节点类型：由 depth 推，不额外存列，避免两处数据打架 */
const TREE_DEPTH_LIB   = 0;   // 库
const TREE_DEPTH_GROUP = 1;   // 组
const TREE_DEPTH_COL   = 2;   // 列

/** 允许的最大深度（0 起算，2 = 三级）。以后放开只改这个数字。 */
const TREE_MAX_DEPTH = 2;

/** 层级中文名，给界面与 Agent 用 */
function tree_level_name(int $depth): string
{
    return [0 => '库', 1 => '组', 2 => '列'][$depth] ?? ('第 ' . ($depth + 1) . ' 级');
}

/**
 * 由 path 取父节点 id（根节点返回 0）。
 * path = '/1/5/12/' → 父节点是 5。
 */
function tree_parent_from_path(string $path): int
{
    $parts = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
    if (count($parts) < 2) {
        return 0;
    }
    return (int)$parts[count($parts) - 2];
}

/** 由 path 取深度。'/1/' → 0；'/1/5/' → 1；'/1/5/12/' → 2 */
function tree_depth_from_path(string $path): int
{
    $n = count(array_filter(explode('/', $path), static fn($s) => $s !== ''));
    return max(0, $n - 1);
}

/**
 * 节点的 path。新建时 path 需要自身 id，所以是「先插入拿到 id，再回写 path」。
 * 这不是原子操作，但插入后立刻回写、同一个函数里做完，失败概率极低；
 * 万一中途断掉，tree_path_repair() 能把全表修好。
 */
function tree_build_path(int $id, int $parentId): string
{
    if ($parentId <= 0) {
        return '/' . $id . '/';
    }
    $p = one('SELECT path FROM ' . tbl('groups') . ' WHERE id = ?', [$parentId]);
    $base = $p ? (string)$p['path'] : '/';
    if ($base === '' || $base[0] !== '/') {
        $base = '/' . $base;
    }
    if (substr($base, -1) !== '/') {
        $base .= '/';
    }
    return $base . $id . '/';
}

/**
 * 同一父级下是否已有同名节点。
 *
 * 为什么要禁止：3.0.0 起 Agent 可以用「库A / 业务数据」这种路径名写入。
 * 同级重名会让路径解析变成抽奖——内容可能被写进另一个项目，而且不报错。
 * 跨级重名是允许的（不同项目下都有「业务数据」很常见），路径本身能区分。
 */
function node_name_taken(string $name, int $parentId, int $ignoreId = 0): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $sql = 'SELECT id FROM ' . tbl('groups') . ' WHERE parent_id = ? AND name = ?';
    $p = [$parentId, $name];
    if ($ignoreId > 0) {
        $sql .= ' AND id <> ?';
        $p[] = $ignoreId;
    }
    return (bool)one($sql, $p);
}

/**
 * 新建节点（库 / 组 / 列都走这里）。
 *
 * $parentId = 0 时建的是「库」（根）。
 * 返回新节点 id。失败抛 RuntimeException。
 */
function tree_create(array $data, int $parentId = 0): int
{
    $parentId = max(0, $parentId);
    if ($parentId > 0) {
        $p = one('SELECT * FROM ' . tbl('groups') . ' WHERE id = ?', [$parentId]);
        if (!$p) {
            throw new RuntimeException('上级不存在');
        }
        $pd = (int)($p['depth'] ?? tree_depth_from_path((string)$p['path']));
        if ($pd >= TREE_MAX_DEPTH) {
            throw new RuntimeException('「' . (string)$p['name'] . '」已经是最后一级（' . tree_level_name($pd) . '），不能再建下级');
        }
    }

    // 同级重名检查放在这里，而不是让上层各自检查——漏一处就能造出歧义路径
    $nm = (string)($data['name'] ?? '');
    if ($nm !== '' && node_name_taken($nm, $parentId)) {
        throw new RuntimeException('同一上级下已经有叫「' . $nm . '」的节点了，换个名字');
    }

    $data['parent_id'] = $parentId;
    // 先给一个占位 path，插入后立刻回写真实值
    $data['path'] = '/';
    $data['depth'] = $parentId > 0
        ? ((int)val('SELECT depth FROM ' . tbl('groups') . ' WHERE id = ?', [$parentId], 0) + 1)
        : 0;
    if (!isset($data['created_at'])) {
        $data['created_at'] = now_str();
    }

    $id = insert_row('groups', $data);

    $path = tree_build_path($id, $parentId);
    update_row('groups', $id, ['path' => $path]);

    // slug 唯一性若因并发撞了，make_slug 已保证带后缀，这里不额外处理
    perm_flush();
    return $id;
}

/**
 * 某节点的全部后代 id（不含自己）。读路径，走 path 前缀索引。
 *
 * 这是「授权一个库 = 授权库里所有组和列」的实现基础：
 * 搜索时把授权节点的后代全展开，一次 IN 查询覆盖整棵子树。
 */
function tree_descendant_ids(int $id): array
{
    if ($id <= 0) {
        return [];
    }
    $node = one('SELECT path FROM ' . tbl('groups') . ' WHERE id = ?', [$id]);
    if (!$node) {
        return [];
    }
    $path = (string)$node['path'];
    if ($path === '' || $path === '/') {
        // path 没维护好，退回按 id 逐层查（慢但正确）
        return tree_descendant_ids_fallback($id);
    }
    $rows = all(
        'SELECT id FROM ' . tbl('groups') . ' WHERE path LIKE ? AND id <> ? ORDER BY depth, sort, id',
        [$path . '%', $id]
    );
    return array_map(static fn($r) => (int)$r['id'], $rows);
}

/** path 损坏时的兜底：按 parent_id 逐层 BFS */
function tree_descendant_ids_fallback(int $id): array
{
    $out = [];
    $queue = [$id];
    $guard = 0;
    while ($queue && $guard++ < 1000) {
        $cur = array_shift($queue);
        $kids = all('SELECT id FROM ' . tbl('groups') . ' WHERE parent_id = ?', [$cur]);
        foreach ($kids as $k) {
            $kid = (int)$k['id'];
            if (isset($out[$kid]) || $kid === $id) {
                continue;
            }
            $out[$kid] = true;
            $queue[] = $kid;
        }
    }
    return array_keys($out);
}

/**
 * 把一组节点 id 展开成「它们自己 + 全部后代」。
 * 用于：授权了库 → 搜索要覆盖库里所有组和列。
 */
function tree_expand_ids(array $ids): array
{
    $out = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id <= 0) {
            continue;
        }
        $out[$id] = true;
        foreach (tree_descendant_ids($id) as $d) {
            $out[$d] = true;
        }
    }
    $r = array_keys($out);
    sort($r);
    return $r;
}

/**
 * 某节点的祖先链（从根到父，含自己）。
 * 返回 [根, ..., 自己]。用于面包屑与权限继承判定。
 */
function tree_ancestors(int $id, bool $includeSelf = true): array
{
    if ($id <= 0) {
        return [];
    }
    $node = one('SELECT id, path, name, slug FROM ' . tbl('groups') . ' WHERE id = ?', [$id]);
    if (!$node) {
        return [];
    }
    $parts = array_values(array_filter(explode('/', (string)$node['path']), static fn($s) => $s !== ''));
    if (!$includeSelf) {
        array_pop($parts);
    }
    if (!$parts) {
        return $includeSelf ? [$node] : [];
    }
    $in = implode(',', array_fill(0, count($parts), '?'));
    $rows = all(
        'SELECT id, path, name, slug, depth FROM ' . tbl('groups') . ' WHERE id IN (' . $in . ')',
        array_map('intval', $parts)
    );
    // 按 path 顺序还原成「根 → 自己」
    $byId = [];
    foreach ($rows as $r) {
        $byId[(int)$r['id']] = $r;
    }
    $out = [];
    foreach ($parts as $pid) {
        if (isset($byId[(int)$pid])) {
            $out[] = $byId[(int)$pid];
        }
    }
    return $out;
}

/** 祖先 id 列表（含自己），给权限继承用 */
function tree_ancestor_ids(int $id): array
{
    return array_map(static fn($r) => (int)$r['id'], tree_ancestors($id, true));
}

/** 面包屑文本：「库A / 组B / 列C」 */
function tree_breadcrumb_text(int $id, string $sep = ' / '): string
{
    $chain = tree_ancestors($id, true);
    return implode($sep, array_map(static fn($r) => (string)$r['name'], $chain));
}

/**
 * 整棵树（按 path 排序，天然是深度优先）。
 * $rootId > 0 时只取该子树。
 */
function tree_all(?array $filterIds = null): array
{
    if ($filterIds === null) {
        return all('SELECT * FROM ' . tbl('groups') . ' ORDER BY path, sort, id');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $filterIds), static fn($i) => $i > 0)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    return all('SELECT * FROM ' . tbl('groups') . ' WHERE id IN (' . $in . ') ORDER BY path, sort, id', $ids);
}

/**
 * 修 path / depth / parent_id（安装、升级、导入后跑一次）。
 *
 * 为什么需要：path 是冗余数据，任何「绕过 tree_create 直接 insert groups」的代码
 * （导入器、老迁移、手工 SQL）都会留下 path='/' 的坏行，表现为「整棵树都搜不到」。
 * 这个函数从根逐层重算，幂等，可以随时跑。
 */
function tree_path_repair(): array
{
    $rows = all('SELECT id, parent_id, path, depth FROM ' . tbl('groups') . ' ORDER BY id');
    $byId = [];
    foreach ($rows as $r) {
        $byId[(int)$r['id']] = $r;
    }
    // 父节点不存在（被删了）的节点提升为根，避免整棵子树失联
    $fixed = 0;
    foreach ($byId as $id => $r) {
        $pid = (int)($r['parent_id'] ?? 0);
        if ($pid > 0 && !isset($byId[$pid])) {
            update_row('groups', $id, ['parent_id' => 0]);
            $byId[$id]['parent_id'] = 0;
            $fixed++;
        }
        if ($pid === $id) { // 自环
            update_row('groups', $id, ['parent_id' => 0]);
            $byId[$id]['parent_id'] = 0;
            $fixed++;
        }
    }

    // 按「父链深度」排序后逐个算 path，保证父先于子
    $depthOf = [];
    $calc = static function (int $id) use (&$calc, &$depthOf, $byId): int {
        if (isset($depthOf[$id])) {
            return $depthOf[$id];
        }
        $depthOf[$id] = 0; // 防环
        $pid = (int)($byId[$id]['parent_id'] ?? 0);
        $d = $pid > 0 && isset($byId[$pid]) ? $calc($pid) + 1 : 0;
        return $depthOf[$id] = $d;
    };

    $upd = 0;
    foreach ($byId as $id => $r) {
        $d = $calc((int)$id);
        $pid = (int)($r['parent_id'] ?? 0);
        $path = tree_build_path((int)$id, $pid);
        if ((string)$r['path'] !== $path || (int)($r['depth'] ?? -1) !== $d) {
            update_row('groups', (int)$id, ['path' => $path, 'depth' => $d]);
            $upd++;
        }
    }
    perm_flush();
    return ['fixed_parent' => $fixed, 'rebuilt_path' => $upd, 'total' => count($byId)];
}

/**
 * 移动节点到新的父级（整棵子树跟着走）。
 *
 * 会重写子树上所有节点的 path/depth。拒绝：
 *   - 移到自己的后代里（会成环）
 *   - 移动后子树超出 TREE_MAX_DEPTH
 */
function tree_move(int $id, int $newParentId): array
{
    if ($id <= 0) {
        return ['ok' => false, 'error' => '节点不存在'];
    }
    $node = one('SELECT * FROM ' . tbl('groups') . ' WHERE id = ?', [$id]);
    if (!$node) {
        return ['ok' => false, 'error' => '节点不存在'];
    }
    $newParentId = max(0, $newParentId);
    if ($newParentId === $id) {
        return ['ok' => false, 'error' => '不能挂到自己下面'];
    }
    if ($newParentId > 0 && in_array($newParentId, tree_descendant_ids($id), true)) {
        return ['ok' => false, 'error' => '不能挂到自己的下级里（会成环）'];
    }

    // 子树自身高度
    $subtreeMaxDepth = (int)val(
        'SELECT MAX(depth) FROM ' . tbl('groups') . ' WHERE path LIKE ?',
        [(string)$node['path'] . '%'],
        (int)$node['depth']
    );
    $baseDepth = 0;
    if ($newParentId > 0) {
        $np = one('SELECT depth FROM ' . tbl('groups') . ' WHERE id = ?', [$newParentId]);
        if (!$np) {
            return ['ok' => false, 'error' => '目标上级不存在'];
        }
        $baseDepth = (int)$np['depth'] + 1;
    }
    $height = $subtreeMaxDepth - (int)$node['depth'];
    if ($baseDepth + $height > TREE_MAX_DEPTH) {
        return ['ok' => false, 'error' => '移动后层级会超过 ' . (TREE_MAX_DEPTH + 1) . ' 级，请先整理下级'];
    }

    $oldPath = (string)$node['path'];
    $deltaDepth = $baseDepth - (int)$node['depth'];

    // 先算出自己的新 path，再按前缀替换整棵子树
    $tmpId = $id;
    $newParentPath = '/';
    if ($newParentId > 0) {
        $pp = one('SELECT path FROM ' . tbl('groups') . ' WHERE id = ?', [$newParentId]);
        $newParentPath = (string)($pp['path'] ?? '/');
    }
    $newSelfPath = rtrim($newParentPath, '/') . '/' . $tmpId . '/';
    $newSelfPath = '/' . ltrim($newSelfPath, '/');
    $newSelfPath = preg_replace('#/+#', '/', $newSelfPath) ?? ('/' . $tmpId . '/');

    $subtree = all('SELECT id, path, depth FROM ' . tbl('groups') . ' WHERE path LIKE ?', [$oldPath . '%']);
    foreach ($subtree as $s) {
        $p = (string)$s['path'];
        $np = $newSelfPath . ltrim(substr($p, strlen($oldPath)), '/');
        update_row('groups', (int)$s['id'], [
            'path'  => $np,
            'depth' => (int)$s['depth'] + $deltaDepth,
        ]);
    }
    update_row('groups', $id, ['parent_id' => $newParentId]);
    perm_flush();
    return ['ok' => true, 'error' => ''];
}

/**
 * 节点及其下级的条目数量（含子树）。
 * 「库」要显示「共 N 条」，不能只算挂在库本身的条目——那样永远是 0。
 */
function tree_entry_count(int $id, bool $withDescendants = true, string $kind = ''): int
{
    $ids = $withDescendants ? tree_expand_ids([$id]) : [$id];
    if (!$ids) {
        return 0;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sql = 'SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1 AND group_id IN (' . $in . ')';
    $p = $ids;
    if ($kind !== '') {
        $sql .= ' AND kind = ?';
        $p[] = $kind;
    }
    return (int)val($sql, $p, 0);
}

/** 直接子节点（不含孙辈） */
function tree_children(int $parentId): array
{
    return all(
        'SELECT * FROM ' . tbl('groups') . ' WHERE parent_id = ? ORDER BY sort, id',
        [$parentId]
    );
}

/**
 * 宪章（charter）：库节点上的一份「项目规章 / 工作规范」。
 *
 * 为什么存在 groups 表的列上而不是单独建表：
 *   宪章是 1:1 挂在库上的，单独建表只会多一次 JOIN，且要自己维护「库删了宪章要删」。
 *   两种方案都能做，这里选简单的。
 *
 * 为什么不限制只有「库」能写宪章：组和列也可以有自己的补充约定，
 * 权限引擎按祖先链继承——Agent 读宪章时会从根一路读到目标节点，
 * 所以「库宪章 + 组的补充说明」能自然叠加。
 */
function tree_charter(int $id): string
{
    return (string)val('SELECT charter FROM ' . tbl('groups') . ' WHERE id = ?', [$id], '');
}

/**
 * 读取「从根到该节点」沿途所有宪章，用于 Agent 开工前加载规范。
 * 返回 [['id'=>, 'name'=>, 'level'=>, 'charter'=>, 'updated_at'=>], ...]
 */
function tree_charter_chain(int $id): array
{
    $out = [];
    foreach (tree_ancestors($id, true) as $node) {
        $full = one('SELECT charter, charter_updated_at FROM ' . tbl('groups') . ' WHERE id = ?', [(int)$node['id']]);
        $c = (string)($full['charter'] ?? '');
        if (trim($c) === '') {
            continue;
        }
        $out[] = [
            'id'         => (int)$node['id'],
            'name'       => (string)$node['name'],
            'level'      => tree_level_name((int)($node['depth'] ?? 0)),
            'path'       => (string)($node['path'] ?? ''),
            'charter'    => $c,
            'updated_at' => (string)($full['charter_updated_at'] ?? ''),
        ];
    }
    return $out;
}

/** 写宪章。只有该节点可写的人能调（调用方负责校验权限）。 */
function tree_charter_save(int $id, string $text): void
{
    update_row('groups', $id, [
        'charter'            => $text,
        'charter_updated_at' => now_str(),
    ]);
}

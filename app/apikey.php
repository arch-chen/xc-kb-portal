<?php
declare(strict_types=1);

/**
 * API Key 的分组能力判定（2.8.2：一把 Key 可绑多个分组）。
 *
 * 为什么单独一个文件，而不是留在 app/api.php：
 *   web.php 的 ctrl_keys() / ctrl_admin_keys() 只做页面渲染，也要算「这把
 *   Key 到底绑了哪几个组」来显示——它不属于 API 端点。以前这几个函数碰巧
 *   写在 api.php 里，而 api.php 是 api.php 入口自己 require 的，bootstrap
 *   不加载 → 页面请求直接 500（undefined function），CLI 测试也调不到。
 *   Key 能力判定是「网页后台」和「Agent 接口」共用的领域逻辑，放公共层。
 *
 * 依赖：db.php（one/all）、perm.php（group_perm/is_admin）。bootstrap 里的
 * require 顺序已保证（perm.php 之后）。
 */

/**
 * Key 绑定的分组集合。
 *
 * 两条路径：
 *   连接表 api_key_groups 有行 → 用它（新 Key，以及迁移回填过的老 Key）
 *   连接表没行 → 退回 api_keys.group_id（兜底）
 *
 * 为什么必须留兜底：迁移里回填是在**老代码**上跑的，万一某个站点回填失败
 * （MySQL 5.x 建唯一索引失败、或在回填中途被打断），不能因此让现有 Agent
 * 集体失联。多一层判断的成本是一次查询，代价是「升级不会把线上跑着的
 * 自动化全部弄挂」，这个交换划算。
 */
function key_group_ids(array $key): array
{
    $kid = (int)($key['id'] ?? 0);
    $ids = [];
    if ($kid > 0) {
        foreach (all('SELECT group_id FROM ' . tbl('api_key_groups') . ' WHERE key_id = ?', [$kid]) as $r) {
            $g = (int)$r['group_id'];
            if ($g > 0) {
                $ids[$g] = true;
            }
        }
    }
    if (!$ids) {
        $g = (int)($key['group_id'] ?? 0);
        if ($g > 0) {
            $ids[$g] = true;
        }
    }
    $out = array_keys($ids);
    sort($out);
    return $out;
}

/**
 * Key 的有效能力：分组集合 + 读 + 写（与用户自身权限取交集）。
 *
 * 只承认该用户**实际有权限**的分组：Key 绑了 A 组，但这个成员关系后来被撤了，
 * 就不该继续从 A 组读数据。读权限是写权限的前提——能写却看不见自己写了什么
 * 是很糟的体验，所以写权限会自动补上读。
 *
 * 返回的 group_id 是「主分组」（第一个有读权限的），保留给还需要单个分组的
 * 老调用点；新代码一律用 group_ids / caps_can_read() / caps_can_write()。
 * 这样即使有地方漏改，它拿到的也是一个**该 Key 真的有权**的组，
 * 不会变成越权，最坏只是「只看到一个组」。
 */
function key_caps(array $key, array $user): array
{
    $uid = (int)$user['id'];
    $bound = key_group_ids($key);

    // 逐组算权限：Key 勾了读写 ∩ 用户在该组的权限
    $reads = [];
    $writes = [];
    foreach ($bound as $gid) {
        $perm = group_perm($uid, $gid);
        if ($perm['read']) {
            $reads[$gid] = true;
        }
        if ($perm['write']) {
            $writes[$gid] = true;
        }
    }
    // 读权限是写权限的前提：能写的组一定能读，否则会出现「能写但看不见自己写了什么」
    foreach (array_keys($writes) as $gid) {
        $reads[$gid] = true;
    }
    $readIds = array_keys($reads);
    sort($readIds);
    $writeIds = array_keys($writes);
    sort($writeIds);

    $keyRead = (bool)(int)$key['can_read'];
    $keyWrite = (bool)(int)$key['can_write'];

    $groupIds = $keyRead ? $readIds : [];
    if ($keyWrite) {
        // 只勾了写、没勾读的 Key：仍然可以写它有权写的组（老语义如此），
        // 但不给读——列表/搜索会走 read=false 被拒。
        foreach ($writeIds as $gid) {
            if (!in_array($gid, $groupIds, true)) {
                $groupIds[] = $gid;
            }
        }
        sort($groupIds);
    }

    return [
        // 主分组：优先取「有读权限」的第一个；没有读就取写的第一个
        'group_id'  => $readIds[0] ?? ($writeIds[0] ?? (int)($key['group_id'] ?? 0)),
        'group_ids' => $groupIds,
        'read_ids'  => $keyRead ? $readIds : [],
        'write_ids' => $keyWrite ? $writeIds : [],
        'read'      => $keyRead && $readIds !== [],
        'write'     => $keyWrite && $writeIds !== [],
        'user_id'   => $uid,
        'is_admin'  => is_admin($user),
    ];
}

/** 这把 Key 能不能读这个分组 */
function caps_can_read(array $caps, int $groupId): bool
{
    return $groupId > 0 && in_array($groupId, $caps['read_ids'] ?? [], true);
}

/** 这把 Key 能不能写这个分组 */
function caps_can_write(array $caps, int $groupId): bool
{
    return $groupId > 0 && in_array($groupId, $caps['write_ids'] ?? [], true);
}

/**
 * 当前请求在这把 Key 范围内的「目标分组」。
 *
 * 请求体/查询串里的 group_id 一律不直接信任，只有落在 Key 的绑定集合里才采纳；
 * 否则退回主分组。这条规则代替了 2.8.1 之前「请求里的 group_id 整段忽略」的做法——
 * 多选之后用户确实需要指定「这次写到哪个组」，但指定不等于可以越界。
 *
 * 注意：只用于**读**路径的兜底选择。写路径若请求明确指定了组而该组不在写集合内，
 * 必须硬报错（见 api.php / mcp.php 的写端点），不能静默换组——
 * 那样 Agent 会以为自己写进了 A 组，实际落在 B 组。
 *
 * $forWrite=true 时校验的是写权限集合。
 */
function caps_target_group(array $caps, int $want, bool $forWrite = false): int
{
    $allowed = $forWrite ? ($caps['write_ids'] ?? []) : ($caps['read_ids'] ?? []);
    if ($want > 0 && in_array($want, $allowed, true)) {
        return $want;
    }
    if ($allowed) {
        return (int)$allowed[0];
    }
    return (int)($caps['group_id'] ?? 0);
}

/** 把分组 id 列表转成「id => 名称」，给页面显示用（去掉已删除的组） */
function key_group_names(array $gids): array
{
    $gids = array_values(array_filter(array_map('intval', $gids), static fn($g) => $g > 0));
    if (!$gids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($gids), '?'));
    $out = [];
    foreach (all('SELECT id, name FROM ' . tbl('groups') . ' WHERE id IN (' . $in . ')', $gids) as $r) {
        $out[(int)$r['id']] = (string)$r['name'];
    }
    return $out;
}
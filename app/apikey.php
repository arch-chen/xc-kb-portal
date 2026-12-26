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
 * Key 绑定的节点及其**节点级**读写标记。
 *
 * 返回 `[groupId => ['read'=>bool,'write'=>bool,'explicit'=>bool]]`
 *
 * 3.0.0 之前这里是「只返回 id 列表」，读写由 Key 的全局开关统一决定。
 * 现在每个节点可以单独勾读写（分级授权），所以必须把标记一起带出来。
 *
 * `explicit` 表示「这一行是用户明确勾的节点」还是「从 api_keys.group_id 兜底来的」。
 * 兜底行继承 Key 的全局开关，与 2.x 行为一致；显式行用自己那两个字段。
 *
 * 节点列可能为 NULL（迁移没跑成功的老站）：NULL 时退回 Key 全局开关，
 * 不让「迁移失败」变成「权限突然变了」。
 */
function key_bindings(array $key): array
{
    $kid = (int)($key['id'] ?? 0);
    $out = [];

    if ($kid > 0) {
        $rows = all(
            'SELECT group_id, node_read, node_write FROM ' . tbl('api_key_groups') . ' WHERE key_id = ?',
            [$kid]
        );
        foreach ($rows as $r) {
            $g = (int)$r['group_id'];
            if ($g <= 0) {
                continue;
            }
            $nr = $r['node_read'];
            $nw = $r['node_write'];
            // 节点列为 NULL → 老数据，退回全局开关
            $read = $nr === null ? (bool)(int)$key['can_read'] : (bool)(int)$nr;
            $write = $nw === null ? (bool)(int)$key['can_write'] : (bool)(int)$nw;
            // 不在这里做「能写补读」：3.0.0 界面勾选的节点在签发时已把 node_read
            // 补成 1；老数据里的只写 Key（node_read=0 / can_read=0）必须保持
            // 「能写不能读」，否则界面与判定会把只写 Key 显示/算成可读。
            $out[$g] = ['read' => $read, 'write' => $write, 'explicit' => true];
        }
    }

    // 连接表为空 → 退回 api_keys.group_id（迁移没跑成功的老站）
    if (!$out) {
        /*
         * 但「只绑一条内容的 Key」（3.0.0 api_key_entries）本来就不写
         * api_key_groups，连接表天然为空；它的 api_keys.group_id 只是占位
         * （条目所在分组，见 issue_api_key()）。如果这里也兜底，这把只该
         * 读一条的 Key 会凭占位分组拿到整个分组的读权限——越权。
         * 判据：有 api_key_entries 行 = 3.0.0 新形状，不兜底；
         * 没这张表（迁移没跑的老站）或没行 = 老 Key，照旧兜底。
         */
        $hasEntryWhitelist = false;
        if ($kid > 0) {
            try {
                $hasEntryWhitelist = one(
                    'SELECT id FROM ' . tbl('api_key_entries') . ' WHERE key_id = ? LIMIT 1',
                    [$kid]
                ) !== null;
            } catch (Throwable $e) {
                $hasEntryWhitelist = false;
            }
        }
        if (!$hasEntryWhitelist) {
            $g = (int)($key['group_id'] ?? 0);
            if ($g > 0) {
                $write = (bool)(int)$key['can_write'];
                $out[$g] = [
                    'read'     => (bool)(int)$key['can_read'] || $write,
                    'write'    => $write,
                    'explicit' => false,
                ];
            }
        }
    }
    return $out;
}

/** 兼容旧调用：只要 id 列表 */
function key_group_ids(array $key): array
{
    $out = array_keys(key_bindings($key));
    sort($out);
    return $out;
}

/**
 * Key 单独勾的**条目**白名单（3.0.0）。
 *
 * 返回 `[entryId => ['read'=>bool,'write'=>bool]]`。
 *
 * 为什么条目单独一张表、单独一个函数：条目不是树的节点，没有下级可展开，
 * 语义跟 api_key_groups 完全不同——那边是「范围」，这里是「这一条」。
 * 硬把两者塞进一个函数只会让每个调用点都得判断「这个 id 是组还是条目」。
 *
 * 表不存在时（迁移没跑成功的老站）返回空数组，绝不让「升级不完整」
 * 变成「整把 Key 全都 500」——那比少一条授权严重得多。
 */
function key_entry_bindings(array $key): array
{
    $kid = (int)($key['id'] ?? 0);
    if ($kid <= 0) {
        return [];
    }
    try {
        $rows = all(
            'SELECT entry_id, node_read, node_write FROM ' . tbl('api_key_entries') . ' WHERE key_id = ?',
            [$kid]
        );
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $eid = (int)$r['entry_id'];
        if ($eid <= 0) {
            continue;
        }
        $read  = $r['node_read'] === null ? true : (bool)(int)$r['node_read'];
        $write = (bool)(int)($r['node_write'] ?? 0);
        if ($write) {
            $read = true; // 能写必然能读
        }
        if ($read) {
            $out[$eid] = ['read' => true, 'write' => $write];
        }
    }
    return $out;
}

/**
 * Key 的有效能力：节点集合 + 读 + 写（与用户自身权限取交集）。
 *
 * 只承认该用户**实际有权限**的节点：Key 绑了 A，但这个成员关系后来被撤了，
 * 就不该继续从 A 读数据。读权限是写权限的前提——能写却看不见自己写了什么
 * 是很糟的体验，所以写权限会自动补上读。
 *
 * 3.0.0 的关键改动：**把授权节点展开成整棵子树**。
 * 勾了「库A」意味着库里所有组和列都可用，否则授一个库还要逐层勾，树就没意义。
 * 展开后的集合放在 `read_ids` / `write_ids`，search_entries() 直接吃这两个数组。
 *
 * `bound_ids` 保留「用户真正勾选的节点」，给界面显示「这把 Key 授权了哪几个节点」用。
 * 界面显示展开后的几十个 id 没有意义。
 *
 * 返回的 group_id 是「主节点」（第一个有读权限的），保留给还需要单个值的
 * 老调用点。这样即使有地方漏改，它拿到的也是一个**该 Key 真的有权**的节点。
 */
function key_caps(array $key, array $user): array
{
    $uid = (int)$user['id'];
    $bind = key_bindings($key);

    $keyRead = (bool)(int)$key['can_read'];
    $keyWrite = (bool)(int)$key['can_write'];

    $boundRead = [];   // 用户勾选且可读的节点
    $boundWrite = [];  // 用户勾选且可写的节点
    foreach ($bind as $gid => $b) {
        $perm = group_perm($uid, (int)$gid);
        // Key 的节点标记 ∩ 用户在该节点的权限
        if ($b['read'] && $perm['read'] && $keyRead) {
            $boundRead[(int)$gid] = true;
        }
        if ($b['write'] && $perm['write'] && $keyWrite) {
            $boundWrite[(int)$gid] = true;
        }
    }
    // 写必然含读
    foreach (array_keys($boundWrite) as $gid) {
        $boundRead[$gid] = true;
    }

    $boundReadIds = array_keys($boundRead);
    sort($boundReadIds);
    $boundWriteIds = array_keys($boundWrite);
    sort($boundWriteIds);

    // 展开成整棵子树（授权库 = 授权库里所有组和列）
    $readIds = function_exists('tree_expand_ids') ? tree_expand_ids($boundReadIds) : $boundReadIds;
    $writeIds = function_exists('tree_expand_ids') ? tree_expand_ids($boundWriteIds) : $boundWriteIds;
    /*
     * 写集合也必然可读（展开后同样成立，但显式合并一次更稳）。
     *
     * 但只在**这把 Key 整体可读**时合并：只写 Key（can_read=0）如果也合并，
     * read_ids 就变成非空，caps_can_read() 会对整片分组点头，
     * 那些「先判 $caps['read'] 再逐条判」的路径虽然挡住了，
     * 但任何一处漏判就是只写 Key 能拉全量数据——权限只能按最小面收。
     */
    if ($keyRead) {
        $readSet = array_fill_keys($readIds, true);
        foreach ($writeIds as $w) {
            if (!isset($readSet[$w])) {
                $readIds[] = $w;
                $readSet[$w] = true;
            }
        }
        sort($readIds);
    } else {
        $readIds = [];
    }

    /*
     * 条目级白名单（3.0.0）。
     *
     * 与节点集合的关系是**并集**，不是交集：
     *   可读 = 落在授权子树内的条目 ∪ 勾选的单条条目
     * 用户的原话是「库里有组1 和一篇文档，那我授权组1 + 文档」——
     * 组1 是范围，文档是范围外的单独一条，两者叠加。
     *
     * 这里也要过一遍用户自身权限：Key 勾了某条目，但用户后来被移出了那个组，
     * 就不能再凭这条白名单读到它。判据用条目**所在分组**的 group_perm。
     */
    $entryBind = key_entry_bindings($key);
    $readEntries = [];
    $writeEntries = [];
    if ($entryBind) {
        $eids = array_keys($entryBind);
        $iph = implode(',', array_fill(0, count($eids), '?'));
        $rows = [];
        try {
            $rows = all(
                'SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id IN (' . $iph . ')',
                $eids
            );
        } catch (Throwable $e) {
            $rows = [];
        }
        $gcache = [];
        foreach ($rows as $r) {
            $eid = (int)$r['id'];
            $gid = (int)$r['group_id'];
            if (!isset($gcache[$gid])) {
                $gcache[$gid] = group_perm($uid, $gid);
            }
            $perm = $gcache[$gid];
            $b = $entryBind[$eid];
            if ($b['read'] && $perm['read'] && $keyRead) {
                $readEntries[$eid] = true;
            }
            if ($b['write'] && $perm['write'] && $keyWrite) {
                $writeEntries[$eid] = true;
                $readEntries[$eid] = true;
            }
        }
    }
    $readEntryIds = array_keys($readEntries);
    sort($readEntryIds);
    $writeEntryIds = array_keys($writeEntries);
    sort($writeEntryIds);

    // 「这把 Key 碰得到的全部节点」= 可读 ∪ 可写。
    // 给 /v1/me、/v1/groups、MCP kb_info 这类**展示**用：只写 Key 的可读集合
    // 是空的，但它是真的能往那几个分组写，不列出来调用方会以为这把 Key 没有组。
    $accessIds = array_values(array_unique(array_merge($readIds, $writeIds)));
    sort($accessIds);

    // 3.1.3：允许创建新知识库（独立开关，不依赖是否绑定了节点/条目）
    $canCreateGroup = (int)($key['can_create_group'] ?? 0) === 1;

    return [
        // 主节点：优先取「勾选且有读权限」的第一个
        'key_id'         => (int)($key['id'] ?? 0),
        'group_id'       => $boundReadIds[0] ?? ($boundWriteIds[0] ?? (int)($key['group_id'] ?? 0)),
        'group_ids'      => $readIds,          // 展开后（搜索用）
        'access_ids'     => $accessIds,        // 可读 ∪ 可写（展示用）
        'read_ids'       => $readIds,
        'write_ids'      => $writeIds,
        'bound_ids'      => array_keys($bind), // 真正勾选的节点（界面显示用）
        'bound_read_ids' => $boundReadIds,
        'bound_write_ids' => $boundWriteIds,
        // 条目级白名单（3.0.0）：散落在授权范围之外的「单条」
        'read_entry_ids'  => $readEntryIds,
        'write_entry_ids' => $writeEntryIds,
        'bound_entry_ids' => array_keys($entryBind),
        'read'           => $keyRead && ($readIds !== [] || $readEntryIds !== []),
        'write'          => $keyWrite && ($writeIds !== [] || $writeEntryIds !== []),
        'create_group'   => $canCreateGroup,
        'user_id'        => $uid,
        'is_admin'       => is_admin($user),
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

/** 这把 Key 能不能创建新知识库（3.1.3） */
function caps_can_create_group(array $caps): bool
{
    return !empty($caps['create_group']);
}

/**
 * 用 API Key 创建一个新的顶级知识库（库）（3.1.3）。
 *
 * 语义与用户端「新建知识库」一致：归当前用户所有（owner_id），自动给用户
 * 写一条 group_user 读写成员关系；名称带上「昵称 · 」前缀，方便管理员认领。
 *
 * 额外的一步：把新库以读写方式绑定到**创建它的这把 Key**（api_key_groups），
 * 并打开 Key 的读写总闸，主分组为 0 时顺手设为新库。
 * 理由：Agent 的典型流程是「建一个库 → 往里写内容」；如果不自动绑定，
 * 它建完库自己却写不进去，用户还得回后台编辑 Key 勾上新库——那等于
 * 「创建知识库」这个动作只完成了一半。
 *
 * 只绑定当前这把 Key，不触碰该用户的其他 Key（最小权限）。
 *
 * @throws RuntimeException 名称非法、同级重名、Key 无创建权限
 */
function key_create_group(array $caps, array $user, string $name, string $description = ''): array
{
    if (!caps_can_create_group($caps)) {
        throw new RuntimeException('这把 API Key 没有创建知识库的权限');
    }
    $uid = (int)($user['id'] ?? 0);
    if ($uid <= 0) {
        throw new RuntimeException('用户不存在');
    }
    $name = nick_clean($name);
    if ($name === '') {
        throw new RuntimeException('知识库名称不能为空');
    }
    if (mb_strlen($name, 'UTF-8') > 60) {
        throw new RuntimeException('知识库名称不能超过 60 个字');
    }
    $description = nick_clean($description);
    if (mb_strlen($description, 'UTF-8') > 480) {
        $description = mb_substr($description, 0, 480, 'UTF-8');
    }

    $full = nick_group_name(nick_of($user), $name);
    $gid = tree_create([
        'name'        => $full,
        'slug'        => make_slug($name),
        'description' => $description,
        'owner_id'    => $uid,
        'sort'        => 50,
        'created_at'  => now_str(),
    ], 0);

    // 创建者自动获得读写权限
    insert_row('group_user', [
        'group_id'   => $gid,
        'user_id'    => $uid,
        'can_read'   => 1,
        'can_write'  => 1,
        'created_at' => now_str(),
    ]);
    perm_flush($uid);

    // 把新库绑定给创建它的这把 Key（读写）
    $kid = (int)($caps['key_id'] ?? 0);
    if ($kid > 0) {
        try {
            $keyRow = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ?', [$kid]);
            if ($keyRow) {
                /*
                 * 老 Key 可能靠 api_keys.group_id 兜底（api_key_groups 没有任何行）。
                 * 一旦我们插入新行，key_bindings() 就只认连接表，老绑定会凭空消失。
                 * 所以先把兜底绑定原样物化成连接表行，再追加新库。
                 */
                $hasRows = one('SELECT id FROM ' . tbl('api_key_groups') . ' WHERE key_id = ? LIMIT 1', [$kid]) !== null;
                if (!$hasRows) {
                    foreach (key_bindings($keyRow) as $bg => $bb) {
                        insert_row('api_key_groups', [
                            'key_id'     => $kid,
                            'group_id'   => (int)$bg,
                            'node_read'  => !empty($bb['read']) ? 1 : 0,
                            'node_write' => !empty($bb['write']) ? 1 : 0,
                            'created_at' => now_str(),
                        ]);
                    }
                }
                insert_row('api_key_groups', [
                    'key_id'     => $kid,
                    'group_id'   => $gid,
                    'node_read'  => 1,
                    'node_write' => 1,
                    'created_at' => now_str(),
                ]);
                // 总闸：新库可写可读；旧的只写/只读行仍由各自的 node_read/node_write 约束
                $upd = ['can_read' => 1, 'can_write' => 1];
                if ((int)($keyRow['group_id'] ?? 0) <= 0) {
                    $upd['group_id'] = $gid;
                }
                update_row('api_keys', $kid, $upd);
            }
        } catch (Throwable $e) {
            // 自动绑定失败不影响库已经建好；下次编辑 Key 时可手动勾选
        }
    }

    audit('api_create_group', 'id=' . $gid . ' key=' . $kid . ' name=' . $name);
    $g = group_by_id($gid);
    return [
        'id'          => $gid,
        'name'        => (string)($g['name'] ?? $full),
        'slug'        => (string)($g['slug'] ?? ''),
        'parent_id'   => 0,
        'depth'       => 0,
        'description' => $description,
        'created_at'  => (string)($g['created_at'] ?? now_str()),
    ];
}

/**
 * 没指定 group_id 时的默认写入节点（3.1.1）。
 *
 * 分级授权下「主节点（第一个可读）」不一定可写：比如勾了库 A 只读、
 * 列 A/C 可写，主节点是 A 库，但往 A 库直接写是不允许的。
 * 以前端点直接拿 $caps['group_id'] 当默认目标，等于绕过了节点级写权限。
 * 默认目标必须是「主节点可写就用主节点，否则取第一个可写节点」。
 */
function caps_default_write_group(array $caps): int
{
    $g = (int)($caps['group_id'] ?? 0);
    if ($g > 0 && caps_can_write($caps, $g)) {
        return $g;
    }
    foreach (($caps['write_ids'] ?? []) as $x) {
        $x = (int)$x;
        if ($x > 0 && caps_can_write($caps, $x)) {
            return $x;
        }
    }
    return 0;
}

/**
 * 这把 Key 能不能读**这一条**（3.0.0）。
 *
 * 判据是「子树命中 **或** 条目白名单命中」。所有取单条的路由都必须换成这个，
 * 否则「授权组1 + 文档A」里的文档A 永远读不到——组1 的子树里没有它。
 *
 * 传整行而不是只传 id，是为了让调用点不必自己再查一次 group_id；
 * 但调用点大多已经有了 `$row`，所以这里也接受只传 id（查一次）。
 */
function caps_can_read_entry(array $caps, $entry): bool
{
    $row = is_array($entry) ? $entry : null;
    if ($row === null) {
        $id = (int)$entry;
        if ($id <= 0) {
            return false;
        }
        $row = one('SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
        if (!$row) {
            return false;
        }
    }
    $eid = (int)($row['id'] ?? 0);
    $gid = (int)($row['group_id'] ?? 0);
    if ($eid > 0 && in_array($eid, $caps['read_entry_ids'] ?? [], true)) {
        return true;
    }
    return caps_can_read($caps, $gid);
}

/** 这把 Key 能不能写**这一条**（3.0.0）。写必然含读，两个集合都查一次。 */
function caps_can_write_entry(array $caps, $entry): bool
{
    $row = is_array($entry) ? $entry : null;
    if ($row === null) {
        $id = (int)$entry;
        if ($id <= 0) {
            return false;
        }
        $row = one('SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
        if (!$row) {
            return false;
        }
    }
    $eid = (int)($row['id'] ?? 0);
    if ($eid > 0 && in_array($eid, $caps['write_entry_ids'] ?? [], true)) {
        return true;
    }
    return caps_can_write($caps, (int)($row['group_id'] ?? 0));
}

/**
 * 列表 / 导出 / 变更流这类「按节点整片查」的路径，需要一个统一的过滤条件。
 *
 * 返回 `['groups' => [...], 'entries' => [...]]`，调用方拼成
 *   `(e.group_id IN (...) OR e.id IN (...))`
 *
 * 为什么不直接返回拼好的 SQL 片段：这个项目里所有条件都是参数化拼的，
 * 返回 SQL 串会把占位符和参数顺序的耦合散到每个调用点，一处对不上就是
 * 「要么查不到、要么越权」。返回数组，调用点自己拼，顺序由它本地决定。
 *
 * 为什么不在这里做「白名单里也在这些节点内的就合并掉」这种优化：
 * OR 里重复命中的是同一行，SQL 天然去重，没必要为省几个参数引入
 * 一段要额外查库的逻辑——那段逻辑本身出错的风险比重叠大得多。
 */
function caps_scope_filter(array $caps, bool $forWrite = false): array
{
    return [
        'groups'  => array_values($forWrite ? ($caps['write_ids'] ?? []) : ($caps['read_ids'] ?? [])),
        'entries' => array_values($forWrite ? ($caps['write_entry_ids'] ?? []) : ($caps['read_entry_ids'] ?? [])),
    ];
}

/**
 * 附件的读权限（3.0.0）。
 *
 * 附件本身不能被单独授权，但它挂在条目上：单独授权了某条文档，
 * 那这条文档的附件也应该能下载——否则 Agent 读到正文里的图片链接，
 * 一点就 404，「授权了一篇文档」这个动作在体感上是坏的。
 *
 * 判据：附件所在分组可读 **或** 它挂的条目在白名单里。
 */
function caps_can_read_attachment(array $caps, array $att): bool
{
    if (!empty($att['entry_id']) && in_array((int)$att['entry_id'], $caps['read_entry_ids'] ?? [], true)) {
        return true;
    }
    return caps_can_read($caps, (int)($att['group_id'] ?? 0));
}

/**
 * 当前请求在这把 Key 范围内的「目标节点」。
 *
 * 请求体/查询串里的 group_id 一律不直接信任，只有落在 Key 的展开集合里才采纳；
 * 否则退回主节点。这条规则代替了 2.8.1 之前「请求里的 group_id 整段忽略」的做法——
 * 多选之后用户确实需要指定「这次写到哪个节点」，但指定不等于可以越界。
 *
 * 注意：只用于**读**路径的兜底选择。写路径若请求明确指定了节点而该节点不在写集合内，
 * 必须硬报错（见 api.php / mcp.php 的写端点），不能静默换节点——
 * 那样 Agent 会以为自己写进了 A，实际落在 B。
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

/**
 * 3.0.0：按「路径名」解析目标节点。
 *
 * 为什么需要：Agent 拿到的是人类的说法——「记到 项目A / 业务数据 这个组」，
 * 而不是 id=17。让 Agent 先 kb_tree 查一遍 id 再写，多一轮对话；
 * 而且很多 Agent 会跳过这一步直接瞎猜 id。
 *
 * 支持三种写法：
 *   - 纯数字            当作 id，直接校验
 *   - "库A/组B/列C"     按相对路径逐段匹配名字
 *   - "组B"             在全树里按名字找，唯一命中才算成功
 *
 * 重名怎么办：同级重名不允许（见 node_name_taken），所以路径匹配是唯一的；
 * 但「不同库下都有『业务数据』」很常见，所以按短名匹配时必须唯一，
 * 命中多个就返回歧义，把候选列给 Agent 让它自己选——猜错会把内容写进别的项目。
 */
function caps_resolve_target(array $caps, string $spec, bool $forWrite = false): array
{
    $spec = trim($spec);
    if ($spec === '') {
        return ['id' => 0, 'error' => ''];
    }
    $allowed = $forWrite ? ($caps['write_ids'] ?? []) : ($caps['read_ids'] ?? []);

    // 纯数字：当 id
    if (ctype_digit($spec)) {
        $id = (int)$spec;
        if (in_array($id, $allowed, true)) {
            return ['id' => $id, 'error' => ''];
        }
        return ['id' => 0, 'error' => '节点 id=' . $id . ' 不在这把 Key 的授权范围内'];
    }

    // 路径：从根开始逐段匹配
    $segs = array_values(array_filter(array_map('trim', explode('/', $spec)), static fn($s) => $s !== ''));
    if (!$segs) {
        return ['id' => 0, 'error' => ''];
    }

    $cur = 0;
    $matched = null;
    foreach ($segs as $i => $seg) {
        $cands = [];
        if ($cur === 0) {
            // 从根节点里找（第一段可能是库名，也可能直接是组名）
            $rows = all('SELECT * FROM ' . tbl('groups') . ' WHERE parent_id = 0 AND name = ?', [$seg]);
            $cands = $rows;
            if (!$cands && count($segs) === 1) {
                // 单段写法且不是根：全树按名字找
                $cands = all('SELECT * FROM ' . tbl('groups') . ' WHERE name = ?', [$seg]);
            }
        } else {
            $cands = all('SELECT * FROM ' . tbl('groups') . ' WHERE parent_id = ? AND name = ?', [$cur, $seg]);
        }
        if (!$cands) {
            return ['id' => 0, 'error' => '找不到节点「' . implode(' / ', array_slice($segs, 0, $i + 1)) . '」'];
        }
        // 同一父级下重名理论上被 node_name_taken 挡住，但仍取第一个；根级可能重名
        if (count($cands) > 1) {
            $hint = [];
            foreach (array_slice($cands, 0, 6) as $c) {
                $hint[] = 'id=' . (int)$c['id'] . ' ' . tree_breadcrumb_text((int)$c['id']);
            }
            return ['id' => 0, 'error' => '「' . $seg . '」有多个同名节点，请改用 id 指定：' . implode('；', $hint)];
        }
        $cur = (int)$cands[0]['id'];
        $matched = $cands[0];
        // 只匹配了一段就到底了，剩下的段当作后续子级继续，不提前返回
    }

    if ($cur > 0 && in_array($cur, $allowed, true)) {
        return ['id' => $cur, 'error' => ''];
    }
    return [
        'id'    => 0,
        'error' => '节点「' . $spec . '」(id=' . $cur . ') 不在这把 Key 的授权范围内',
    ];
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

/**
 * 从 POST 收集并校验一把 Key 的授权范围（3.0.0 新建 / 3.1.2 编辑共用）。
 *
 * 为什么抽成一个函数：新建与编辑必须用**同一套**判定——哪些节点有权限、
 * 写权限怎么按节点降级、条目白名单怎么校验。两处各抄一份，迟早出现
 * 「新建时能勾写、编辑时被拒」这种对不上的状态。
 *
 * 收两种提交形状：
 *   新：node_ids[]（读）、node_write[]（其中要写的节点）、
 *       entry_ids[] / entry_write[]（条目白名单）。
 *   老：group_ids[] + can_write=1 全局开关（CLI / 老脚本还在用）。
 *
 * 校验规则：
 *   - 节点必须在当前用户自己的权限内（读或写有一项），没权限的剔除并计数；
 *     「写」还要求用户在该节点本身有写权限，否则降成只读；
 *   - 条目只看它所在分组的权限（条目所属节点不必被勾）；
 *   - 允许「一个节点都不勾、只勾一条内容」，由 issue_api_key()/update_api_key_grant()
 *     用该条目所在分组做占位主分组（不写连接表，不构成节点授权）。
 *
 * @return array{nodes: array<int, array{id:int, read:bool, write:bool}>,
 *               entries: array<int, array{id:int, read:bool, write:bool}>,
 *               picked: int, denied: int, entryDenied: int,
 *               askedWrite: bool, gotWrite: bool}
 */
function key_grant_from_post(int $uid): array
{
    $nodesRaw = $_POST['node_ids'] ?? null;
    $writeRaw = $_POST['node_write'] ?? null;
    $gidsRaw = $_POST['group_ids'] ?? null;
    if (!is_array($gidsRaw)) {
        $gidsRaw = post('group_id') !== '' ? [post('group_id')] : [];
    }

    $gids = [];
    /** @var array<int,bool> $wantWriteAt 用户显式勾了「写」的节点 */
    $wantWriteAt = [];
    if (is_array($nodesRaw) && $nodesRaw) {
        foreach ($nodesRaw as $g) {
            $g = (int)$g;
            if ($g > 0 && !in_array($g, $gids, true)) {
                $gids[] = $g;
            }
        }
        foreach ((array)$writeRaw as $g) {
            $g = (int)$g;
            if ($g > 0) {
                $wantWriteAt[$g] = true;
            }
        }
    } else {
        // 老形状：全局开关 = 每个节点同一套标记
        foreach ((array)$gidsRaw as $g) {
            $g = (int)$g;
            if ($g > 0 && !in_array($g, $gids, true)) {
                $gids[] = $g;
            }
        }
        if (post('can_write') === '1') {
            foreach ($gids as $g) {
                $wantWriteAt[$g] = true;
            }
        }
    }

    $nodes = [];
    $denied = 0;
    foreach ($gids as $g) {
        $perm = group_perm($uid, $g);
        if (!$perm['read'] && !$perm['write']) {
            $denied++;
            continue;
        }
        $nodes[$g] = [
            'id'    => $g,
            'read'  => true,
            'write' => !empty($wantWriteAt[$g]) && !empty($perm['write']),
        ];
    }

    /*
     * 条目级勾选（3.0.0）。
     *
     * 关键点：条目所属节点**不需要**被勾。用户原话是
     * 「库的下级有组和文档，那我授权组1 + 文档」——组1 覆盖组1，
     * 文档可能挂在没授权的组2 下，单独勾它就是把这一条单独放出去。
     * 所以这里只校验用户自己对**该条目所在分组**有没有权限。
     */
    $entries = [];
    $entryDenied = 0;
    $pickedEntries = 0;
    $entryRaw = $_POST['entry_ids'] ?? null;
    $entryWriteRaw = $_POST['entry_write'] ?? [];
    if (is_array($entryRaw)) {
        $entryWriteAt = [];
        foreach ((array)$entryWriteRaw as $e) {
            $e = (int)$e;
            if ($e > 0) {
                $entryWriteAt[$e] = true;
            }
        }
        $eids = [];
        foreach ($entryRaw as $e) {
            $e = (int)$e;
            if ($e > 0 && !in_array($e, $eids, true)) {
                $eids[] = $e;
            }
        }
        $pickedEntries = count($eids);
        if ($eids) {
            // 一次查全：逐条查会变成 N+1（用户可能勾几十条）
            $iph = implode(',', array_fill(0, count($eids), '?'));
            $erows = [];
            try {
                $erows = all(
                    'SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id IN (' . $iph . ')',
                    $eids
                );
            } catch (Throwable $e) {
                $erows = [];
            }
            $byId = [];
            foreach ($erows as $er) {
                $byId[(int)$er['id']] = (int)$er['group_id'];
            }
            foreach ($eids as $eid) {
                $gidOf = $byId[$eid] ?? 0;
                if (!$gidOf) {
                    $entryDenied++;   // 已被删除
                    continue;
                }
                $perme = group_perm($uid, $gidOf);
                if (!$perme['read'] && !$perme['write']) {
                    $entryDenied++;
                    continue;
                }
                $entries[$eid] = [
                    'id'    => $eid,
                    'read'  => true,
                    'write' => !empty($entryWriteAt[$eid]) && !empty($perme['write']),
                ];
            }
        }
    }

    // 有勾「写」但全被降成只读时，页面要能说清原因，否则用户以为勾选坏了
    $askedWrite = count($wantWriteAt) > 0 || count((array)$entryWriteRaw) > 0;
    $gotWrite = false;
    foreach ($nodes as $n) {
        if ($n['write']) {
            $gotWrite = true;
        }
    }
    foreach ($entries as $n) {
        if ($n['write']) {
            $gotWrite = true;
        }
    }

    return [
        'nodes'       => $nodes,
        'entries'     => $entries,
        'picked'      => count($gids) + $pickedEntries,
        'denied'      => $denied,
        'entryDenied' => $entryDenied,
        'askedWrite'  => $askedWrite,
        'gotWrite'    => $gotWrite,
    ];
}

/**
 * 修改一把已有 Key 的名称 / 有效期 / 授权范围（3.1.2；3.1.3 加「允许创建知识库」）。
 *
 * 不换 Key 明文（已接入的 Agent 不需要改配置），只重写两张绑定表并同步
 * api_keys 的主分组 / 全局读写开关。调用方负责校验「本人、未吊销」；
 * 这里保证原子性：整套授权要么全部换完，要么保持原样。
 *
 * 为什么主分组取「第一个勾选的节点」而不是保留旧值：
 *   key_caps() 的 group_id 只作展示与兜底，绑定的第一个节点是用户最直观的
 *   「主范围」。旧值可能已经被取消勾选，留着会让列表显示指向一个未授权节点。
 *
 * 3.1.3：$canCreate = true 时允许「一个节点/条目都不绑」——只给创建知识库
 * 权限的 Key 是合法形态（主分组留 0，只开 can_create_group）。
 *
 * @param array<int, array{id:int, read:bool, write:bool}> $nodes
 * @param array<int, array{id:int, read:bool, write:bool}> $entries
 */
function update_api_key_grant(int $keyId, string $name, array $nodes, array $entries, ?string $expiresAt, bool $canCreate = false): void
{
    if ($keyId <= 0) {
        throw new RuntimeException('Key 不存在');
    }

    $bind = [];
    $order = [];
    foreach ($nodes as $n) {
        $gid = (int)($n['id'] ?? 0);
        if ($gid <= 0) {
            continue;
        }
        $read = !empty($n['read']);
        $write = !empty($n['write']);
        if ($write) {
            $read = true; // 写必然含读
        }
        if (!$read) {
            continue;
        }
        if (!isset($bind[$gid])) {
            $order[] = $gid;
            $bind[$gid] = ['read' => false, 'write' => false];
        }
        $bind[$gid]['read'] = true;
        $bind[$gid]['write'] = $bind[$gid]['write'] || $write;
    }

    $eBind = [];
    $eOrder = [];
    foreach ($entries as $e) {
        $eid = (int)($e['id'] ?? 0);
        if ($eid <= 0) {
            continue;
        }
        $read = !empty($e['read']);
        $write = !empty($e['write']);
        if ($write) {
            $read = true;
        }
        if (!$read) {
            continue;
        }
        if (!isset($eBind[$eid])) {
            $eOrder[] = $eid;
            $eBind[$eid] = ['read' => true, 'write' => false];
        }
        $eBind[$eid]['write'] = $eBind[$eid]['write'] || $write;
    }

    $hasScope = (bool)($order || $eOrder);
    if (!$hasScope && !$canCreate) {
        throw new RuntimeException('至少要绑定一个分组或一条内容，或勾选允许创建知识库');
    }

    if (!$order && $eOrder) {
        // 只有条目白名单：主分组取第一条所在的分组，仅作占位、不写连接表
        $g0 = (int)val('SELECT group_id FROM ' . tbl('entries') . ' WHERE id = ?', [$eOrder[0]], 0);
        if ($g0 <= 0) {
            throw new RuntimeException('勾选的内容已被删除，无法保存');
        }
        $primary = $g0;
    } elseif ($order) {
        $primary = $order[0];
    } else {
        // 只给创建知识库权限：不绑任何节点/条目，主分组留 0
        $primary = 0;
    }

    $anyWrite = false;
    foreach ($bind as $b) {
        if ($b['write']) {
            $anyWrite = true;
        }
    }
    foreach ($eBind as $b) {
        if ($b['write']) {
            $anyWrite = true;
        }
    }

    $pdo = db();
    $started = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $started = true;
        }
        q('DELETE FROM ' . tbl('api_key_groups') . ' WHERE key_id = ?', [$keyId]);
        foreach ($order as $gid) {
            insert_row('api_key_groups', [
                'key_id'     => $keyId,
                'group_id'   => $gid,
                'node_read'  => 1,
                'node_write' => $bind[$gid]['write'] ? 1 : 0,
                'created_at' => now_str(),
            ]);
        }
        q('DELETE FROM ' . tbl('api_key_entries') . ' WHERE key_id = ?', [$keyId]);
        foreach ($eOrder as $eid) {
            insert_row('api_key_entries', [
                'key_id'     => $keyId,
                'entry_id'   => $eid,
                'node_read'  => 1,
                'node_write' => $eBind[$eid]['write'] ? 1 : 0,
                'created_at' => now_str(),
            ]);
        }
        update_row('api_keys', $keyId, [
            'name'             => mb_substr($name !== '' ? $name : 'default', 0, 100, 'UTF-8'),
            'group_id'         => $primary,
            'can_read'         => $hasScope ? 1 : 0,
            'can_write'        => $anyWrite ? 1 : 0,
            'can_create_group' => $canCreate ? 1 : 0,
            'expires_at'       => $expiresAt,
        ]);
        if ($started) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
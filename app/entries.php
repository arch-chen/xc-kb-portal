<?php
declare(strict_types=1);

/** 条目与文档的读写封装 */

function entry_by_id(int $id): ?array
{
    return one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
}

/** 文档关联的问答条目（按 sort 排序） */
function doc_entries(int $docId): array
{
    return all(
        'SELECT e.*, l.note AS note, l.sort AS link_sort
         FROM ' . tbl('doc_links') . ' l
         INNER JOIN ' . tbl('entries') . ' e ON e.id = l.entry_id
         WHERE l.doc_id = ? AND e.status = 1
         ORDER BY l.sort, l.id',
        [$docId]
    );
}

/** 某个问答被哪些文档引用 */
function entry_docs(int $entryId): array
{
    return all(
        'SELECT d.* FROM ' . tbl('doc_links') . ' l
         INNER JOIN ' . tbl('entries') . ' d ON d.id = l.doc_id
         WHERE l.entry_id = ? AND d.status = 1 ORDER BY d.title',
        [$entryId]
    );
}

function save_entry(array $data, ?int $id = null): int
{
    $now = now_str();
    $fields = [
        'group_id'    => (int)($data['group_id'] ?? 0),
        'kind'        => in_array(($data['kind'] ?? 'qa'), ['qa','doc','sheet','datatable'], true) ? $data['kind'] : 'qa',
        'title'       => mb_substr(trim((string)($data['title'] ?? '')), 0, 250, 'UTF-8'),
        'question'    => trim((string)($data['question'] ?? '')),
        'body'        => (string)($data['body'] ?? ''),
        'source'      => mb_substr(trim((string)($data['source'] ?? '')), 0, 100, 'UTF-8'),
        'source_date' => trim((string)($data['source_date'] ?? '')),
    ];
    if ($fields['title'] === '' && $fields['question'] !== '') {
        $fields['title'] = mb_substr(preg_replace('/\s+/u', ' ', $fields['question']) ?? '', 0, 60, 'UTF-8');
    }

    if ($id === null) {
        $fields['version'] = 1;
        $fields['status'] = 1;
        $fields['created_by'] = (int)($data['created_by'] ?? 0);
        $fields['created_at'] = $now;
        $fields['updated_at'] = $now;
        $id = insert_row('entries', $fields);
    } else {
        $cur = entry_by_id($id);
        if (!$cur) {
            throw new RuntimeException('条目不存在');
        }
        $fields['version'] = (int)$cur['version'] + 1;
        $fields['updated_at'] = $now;
        update_row('entries', $id, $fields);
    }
    reindex_entry($id, $fields['title'], $fields['question'], $fields['body']);
    return $id;
}

function soft_delete_entry(int $id): void
{
    update_row('entries', $id, ['status' => 0, 'updated_at' => now_str()]);
    q('DELETE FROM ' . tbl('entry_grams') . ' WHERE entry_id = ?', [$id]);
    q('DELETE FROM ' . tbl('doc_links') . ' WHERE entry_id = ? OR doc_id = ?', [$id, $id]);
    // 3.1.0 向量索引同步清理（逻辑删除的条目不能再被语义检索命中）
    if (function_exists('vec_delete')) {
        try {
            vec_delete($id);
        } catch (Throwable $e) {
        }
    }
}

/**
 * 将多个条目移动到另一个库/组/列。
 *
 * 移动只改变 entries.group_id，不触碰正文、版本、关联、附件及表格数据。
 * 源条目按当前用户逐条校验读取权限，目标节点必须具有写权限；这样即使
 * 用户篡改 POST 的 entry_ids，也不能把不可见内容带出原分级。
 * @return array{moved:int, skipped:int, ids:array<int>}
 */
function move_entries_to_group(array $entryIds, int $targetGroupId, int $userId): array
{
    $target = group_by_id($targetGroupId);
    if (!$target || !can_write_group($userId, $targetGroupId)) {
        throw new RuntimeException('目标分级不存在，或你没有写权限');
    }
    $ids = [];
    foreach ($entryIds as $id) {
        $id = (int)$id;
        if ($id > 0) { $ids[$id] = true; }
    }
    $ids = array_keys($ids);
    if (!$ids) {
        return ['moved' => 0, 'skipped' => 0, 'ids' => []];
    }
    $valid = [];
    foreach ($ids as $id) {
        $entry = entry_by_id($id);
        if (!$entry || (int)$entry['status'] !== 1) {
            continue;
        }
        // 管理员/节点读权限均可移动；同一目标节点移动视为成功但不改动数据。
        if (can_read_group($userId, (int)$entry['group_id'])) {
            $valid[] = $id;
        }
    }
    if (!$valid) {
        return ['moved' => 0, 'skipped' => count($ids), 'ids' => []];
    }
    $pdo = db();
    $started = false;
    try {
        if (!$pdo->inTransaction()) { $pdo->beginTransaction(); $started = true; }
        $now = now_str();
        $in = implode(',', array_fill(0, count($valid), '?'));
        q('UPDATE ' . tbl('entries') . ' SET group_id = ?, updated_at = ? WHERE id IN (' . $in . ') AND status = 1',
            array_merge([$targetGroupId, $now], $valid));
        if ($started) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['moved' => count($valid), 'skipped' => count($ids) - count($valid), 'ids' => $valid];
}

/** 保存文档的关联条目（保留 note） */
function save_doc_links(int $docId, array $entryIds): void
{
    q('DELETE FROM ' . tbl('doc_links') . ' WHERE doc_id = ?', [$docId]);
    $i = 0;
    foreach (array_unique(array_map('intval', $entryIds)) as $eid) {
        if ($eid <= 0) {
            continue;
        }
        insert_row('doc_links', ['doc_id' => $docId, 'entry_id' => $eid, 'sort' => $i++, 'note' => '']);
    }
}

function paginate(int $total, int $perPage, int $page): array
{
    $pages = max(1, (int)ceil($total / max(1, $perPage)));
    $page = min(max(1, $page), $pages);
    return [
        'total' => $total,
        'page'  => $page,
        'pages' => $pages,
        'per'   => $perPage,
        'offset' => ($page - 1) * $perPage,
    ];
}

/**
 * 生成 API Key 明文与入库数据。
 *
 * 2.8.2：$groupId 可以是单个 int，也可以是 int 数组（多选分组）。
 * 数组时第一个写进 api_keys.group_id 作「主分组」，全部写进连接表
 * api_key_groups。保留单 int 入参是为了不改调用方——测试、CLI、
 * 老的第三方脚本都在按单个 id 调。
 *
 * 为什么不直接把数组拍平成逗号串存 group_id：那样 key_caps() 每条判定
 * 都要 split，且「有没有 X 组权限」退化成字符串匹配，越权只差一个手指头。
 *
 * 3.0.0：$groupId 的元素还可以是 `['id'=>5,'read'=>1,'write'=>0]` 这种带节点
 * 级开关的形状（分级授权勾选）。两种形状混着传也支持——老调用方传纯 int 时
 * 按 $canRead/$canWrite 这两个全局开关同时写进节点列。
 *
 * **节点列必须显式写**：表定义里 node_write 默认 0，如果这里只写 key_id /
 * group_id 而让它走默认值，新建的「可写 Key」一入库就没有写权限，而且
 * key_bindings() 会**信任**这一列（非 NULL 就不退回全局开关）→ 表现为
 * 「创建成功、返回 can_write=1、实际写不进去」。这个 bug 只能靠显式赋值防。
 */
/**
 * 签发一把 API Key。
 *
 * @param mixed $groupId 节点：id 数组，或 `[['id'=>5,'read'=>1,'write'=>0], ...]`
 * @param array $entryIds 条目级白名单（3.0.0）：`[entryId, ...]` 或
 *                        `[[ 'id'=>9,'read'=>1,'write'=>0 ], ...]`
 */
function issue_api_key(int $userId, string $name, $groupId, bool $canRead, bool $canWrite, ?string $expiresAt, array $entryIds = [], bool $canCreate = false): array
{
    /** @var array<int, array{read:bool,write:bool}> $bind */
    $bind = [];
    $order = [];
    foreach ((array)$groupId as $g) {
        $nodeRead = $canRead;
        $nodeWrite = $canWrite;
        $isNodeArr = is_array($g);
        if ($isNodeArr) {
            $id = (int)($g['id'] ?? 0);
            // 数组形状没给标记时退回全局开关，不要默认成「只读」
            if (array_key_exists('read', $g)) { $nodeRead = (bool)$g['read']; }
            if (array_key_exists('write', $g)) { $nodeWrite = (bool)$g['write']; }
        } else {
            $id = (int)$g;
        }
        if ($id <= 0) {
            continue;
        }
        /*
         * 「能写必然能读」只对**节点级显式标记**生效。
         *
         * 为什么纯 int 形状要放过：那是 2.x 的老调用方式，`$canRead=false,
         * $canWrite=true` 表达的是「只写 Key」——Agent 能 push 但不能 pull，
         * 这是站上真实存在的用法（t_keyhttp282 就锁着这条语义）。
         * 在这里顺手把 read 提成 true，会把一把只写 Key 悄悄升成读写 Key，
         * 等于升级当天多给了读权限。
         *
         * 数组形状是 3.0.0 的界面提交的形状，那里勾「写」不勾「读」是点错了
         * （页面上已用 JS 联动禁用），补成读写比留一个自相矛盾的行要好。
         */
        if ($nodeWrite && $isNodeArr) {
            $nodeRead = true;
        }
        if (!isset($bind[$id])) {
            $order[] = $id;
        }
        // 同一节点重复出现时取并集（宽松），不取后者覆盖
        $prev = $bind[$id] ?? ['read' => false, 'write' => false];
        $bind[$id] = [
            'read'  => $prev['read'] || $nodeRead,
            'write' => $prev['write'] || $nodeWrite,
        ];
        // 注意：这里**不能**无条件 `if (write) read = true`。
        // 纯 int 形状的「只写 Key」靠 read=false 表达，数组形状已在上方补成读写。
    }
    /*
     * 条目级白名单（3.0.0）。
     *
     * 归一化成 `[entryId => ['read'=>bool,'write'=>bool]]`，形状与节点那套保持一致。
     *
     * 允许「一个节点都不勾、只勾一条文档」：用户确实会想给某个 Agent 只开放
     * 某一篇规范。这时 api_keys.group_id 这个 NOT NULL 列得有个值，
     * 填该条目所在的分组即可——它是**显示与兜底**用的，不构成授权
     * （权限判定读的是连接表，而连接表里没有那个节点）。
     */
    $eBind = [];
    $eOrder = [];
    foreach ($entryIds as $e) {
        $nodeRead = $canRead;
        $nodeWrite = $canWrite;
        if (is_array($e)) {
            $eid = (int)($e['id'] ?? 0);
            if (array_key_exists('read', $e))  { $nodeRead  = (bool)$e['read']; }
            if (array_key_exists('write', $e)) { $nodeWrite = (bool)$e['write']; }
        } else {
            $eid = (int)$e;
        }
        if ($eid <= 0) {
            continue;
        }
        if ($nodeWrite) {
            $nodeRead = true;
        }
        if (!$nodeRead) {
            continue;   // 只勾了「写」但连读都没给：当成没勾，别留自相矛盾的行
        }
        if (!isset($eBind[$eid])) {
            $eOrder[] = $eid;
        }
        $prev = $eBind[$eid] ?? ['read' => false, 'write' => false];
        $eBind[$eid] = [
            'read'  => true,
            'write' => $prev['write'] || $nodeWrite,
        ];
    }

    $gids = $order;
    $hasScope = (bool)($order || $eOrder);
    if (!$gids && !$eOrder && !$canCreate) {
        throw new RuntimeException('至少要绑定一个分组或一条内容，或勾选允许创建知识库');
    }
    if (!$gids && $eOrder) {
        // 只有条目白名单：主分组取第一条所在的分组，纯占位
        $g0 = val('SELECT group_id FROM ' . tbl('entries') . ' WHERE id = ?', [$eOrder[0]], 0);
        $gids = [(int)$g0 ?: 0];
        if (!$gids[0]) {
            throw new RuntimeException('勾选的内容已被删除，无法据此签发 Key');
        }
        $bind[$gids[0]] = ['read' => false, 'write' => false];
    }
    // 3.1.3：允许「只给创建知识库权限、不绑任何节点/条目」的 Key，主分组留 0 占位
    $primary = $gids ? $gids[0] : 0;

    // Key 的全局开关由节点开关汇总而来：只要有一个节点可写，这把 Key 整体就是可写的。
    // 反过来不能这么推——全局开关是 2.x 的「总闸」，老调用点还在用它做粗判。
    $anyWrite = false;
    $anyRead = false;
    foreach ($bind as $b) {
        if ($b['write']) { $anyWrite = true; }
        if ($b['read']) { $anyRead = true; }
    }
    foreach ($eBind as $b) {
        if ($b['write']) { $anyWrite = true; }
        if ($b['read']) { $anyRead = true; }
    }
    // 没有任何节点/条目授权时（仅创建权限），读写总闸都关着，避免列表误显示「读」
    $keyRead = $hasScope && ($anyRead || $canRead);
    $keyWrite = $hasScope && ($anyWrite || ($canWrite && $anyRead));

    $raw = 'kb_' . bin2hex(random_bytes(6)) . '_' . bin2hex(random_bytes(20));
    $prefix = substr($raw, 0, 15);
    $id = insert_row('api_keys', [
        'user_id'    => $userId,
        'name'       => mb_substr($name !== '' ? $name : 'default', 0, 100, 'UTF-8'),
        'key_prefix' => $prefix,
        'key_hash'   => key_hash($raw),
        'key_plain'  => secret_encrypt($raw),
        'group_id'        => $primary,
        'can_read'        => $keyRead ? 1 : 0,
        'can_write'       => $keyWrite ? 1 : 0,
        'can_create_group' => $canCreate ? 1 : 0,
        'expires_at'      => $expiresAt,
        'revoked'    => 0,
        'created_at' => now_str(),
    ]);

    // 连接表是权限判定的第一来源，必须跟主分组一起写。
    // 单分组时也写——让「连接表为空就退回 group_id」那条兜底只服务于
    // 迁移没跑成功的老站，而不是平时就靠它。
    foreach ($gids as $g) {
        if (($bind[$g]['read'] ?? false) === false && ($bind[$g]['write'] ?? false) === false) {
            continue;   // 纯占位主分组（只勾了条目时）不写连接表，免得凭空多一个节点授权
        }
        insert_row('api_key_groups', [
            'key_id'     => $id,
            'group_id'   => $g,
            'node_read'  => $bind[$g]['read'] ? 1 : 0,
            'node_write' => $bind[$g]['write'] ? 1 : 0,
            'created_at' => now_str(),
        ]);
    }

    // 条目白名单：同样显式写 node_read / node_write，不吃表默认值
    foreach ($eOrder as $eid) {
        insert_row('api_key_entries', [
            'key_id'     => $id,
            'entry_id'   => $eid,
            'node_read'  => $eBind[$eid]['read'] ? 1 : 0,
            'node_write' => $eBind[$eid]['write'] ? 1 : 0,
            'created_at' => now_str(),
        ]);
    }

    return ['id' => $id, 'key' => $raw, 'prefix' => $prefix, 'groups' => $gids, 'entries' => $eOrder];
}

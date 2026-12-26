<?php
declare(strict_types=1);

/**
 * Agent API 路由。入口 api.php。
 * 支持两种地址：
 *   1) api.php?path=/v1/search&q=xxx      （任何环境都能用）
 *   2) /api/v1/search?q=xxx               （服务器开了 rewrite 时，见 .htaccess）
 */

function api_path(): string
{
    if (!empty($_GET['path'])) {
        // 防呆：有人写成 ?path=/v1/x?limit=1，把尾巴上的 query 切掉
        $p = explode('?', (string)$_GET['path'], 2)[0];
        return '/' . trim($p, '/');
    }
    if (!empty($_SERVER['PATH_INFO'])) {
        return '/' . trim((string)$_SERVER['PATH_INFO'], '/');
    }
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $pos = strpos($uri, '/api/');
    if ($pos !== false) {
        return '/' . trim(substr($uri, $pos + 4), '/');
    }
    return '/';
}

function api_fail(string $code, string $msg, int $status = 400): void
{
    json_out(['ok' => false, 'error' => ['code' => $code, 'message' => $msg]], $status);
}

function api_body(): array
{
    static $b = null;
    if ($b !== null) {
        return $b;
    }
    $raw = file_get_contents('php://input') ?: '';
    $ct = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if ($raw !== '' && str_contains($ct, 'json')) {
        $d = json_decode($raw, true);
        return $b = is_array($d) ? $d : [];
    }
    if ($raw !== '' && str_contains($ct, 'application/x-www-form-urlencoded')) {
        parse_str($raw, $d);
        return $b = is_array($d) ? $d : [];
    }
    return $b = $_POST ?: [];
}

/** 从请求头取 Bearer token */
function api_token(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $h = $v;
                break;
            }
        }
    }
    if (preg_match('/Bearer\s+(.+)/i', $h, $m)) {
        return trim($m[1]);
    }
    $x = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($x !== '') {
        return trim((string)$x);
    }
    return trim((string)($_GET['key'] ?? ''));
}

/** 校验 Key，返回 [keyRow, userRow] 或 null */
function api_auth(): ?array
{
    $raw = api_token();
    if ($raw === '' || !str_starts_with($raw, 'kb_')) {
        return null;
    }
    $row = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE key_hash = ?', [key_hash($raw)]);
    if (!$row) {
        return null;
    }
    if ((int)$row['revoked'] === 1) {
        return null;
    }
    if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
        return null;
    }
    $user = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ? AND status = 1', [(int)$row['user_id']]);
    if (!$user) {
        return null;
    }
    // 记录使用时间（每 60 秒最多写一次，避免高频请求拖慢）
    $last = $row['last_used_at'] ? strtotime((string)$row['last_used_at']) : 0;
    if (time() - $last > 60) {
        update_row('api_keys', (int)$row['id'], ['last_used_at' => now_str()]);
    }
    return [$row, $user];
}

// Key 能力判定（key_caps / caps_can_read / caps_can_write …）在 app/apikey.php，
// 网页后台与 Agent 接口共用，bootstrap 统一加载。

function api_entry_public(array $r): array
{
    return [
        'id'          => (int)$r['id'],
        'group_id'    => (int)$r['group_id'],
        'kind'        => $r['kind'],
        'title'       => $r['title'],
        'question'    => $r['question'],
        'body'        => $r['body'],
        'source'      => $r['source'],
        'source_date' => $r['source_date'],
        'version'     => (int)$r['version'],
        'updated_at'  => $r['updated_at'],
        'created_at'  => $r['created_at'],
        'sheet'       => $r['kind'] === 'sheet' ? (sheet_by_entry((int)$r['id']) ?: null) : null,
        'data_table'  => $r['kind'] === 'datatable' ? ['fields'=>data_table_fields((int)$r['id']), 'records'=>array_map('data_table_record_data', data_table_records((int)$r['id']))] : null,
    ];
}

function api_handle(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Api-Key');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $path = api_path();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    // 健康检查不需要鉴权，方便部署自检
    if ($path === '/' || $path === '/v1/health') {
        json_out(['ok' => true, 'data' => ['service' => app_name(), 'version' => APP_VERSION]]);
    }

    /*
     * 系统 Key 分流（2.7.0）。
     *
     * 必须在 api_auth() **之前**按前缀判断：api_auth() 只查 api_keys 表，
     * 拿 kbsys_ 的 Key 去查必然是 null，会直接回一个「Key 无效」——
     * 而真正的原因是这个 Key 属于另一套体系。
     *
     * 两条链在这里彻底分开，互不交叉：
     *   kbsys_ → sysapi_handle()（四块领域 × 读/写，通道 ch_rest）
     *   kb_    → 下面的知识库逻辑（分组 ∩ 用户权限，通道不限）
     */
    if (str_starts_with(api_token(), SYSKEY_PREFIX)) {
        sysapi_handle();
        exit;
    }

    $auth = api_auth();
    if (!$auth) {
        api_fail('unauthorized', 'API Key 缺失、无效、已吊销或已过期', 401);
    }
    [$key, $user] = $auth;
    $caps = key_caps($key, $user);

    // 3.1.3：只开了「创建知识库」权限、一个节点/条目都没绑的 Key 也必须能进路由
    if ($caps['read'] === false && $caps['write'] === false && empty($caps['create_group'])) {
        api_fail('forbidden', '该 API Key 对应的用户已失去所绑定分组的权限，请重新授权', 403);
    }

    // ---- /v1/me ----
    if ($path === '/v1/me' && $method === 'GET') {
        $g = group_by_id($caps['group_id']);
        // 2.8.2 起一把 Key 可以绑多个分组：group 保留主分组（老客户端在读），
        // groups 是新字段，把 Key 实际能碰到的组全列出来。
        $gl = [];
        foreach (($caps['access_ids'] ?? $caps['group_ids']) as $gid) {
            $x = group_by_id((int)$gid);
            if ($x) {
                $gl[] = [
                    'id' => (int)$x['id'], 'name' => $x['name'], 'slug' => $x['slug'],
                    'read' => caps_can_read($caps, (int)$gid), 'write' => caps_can_write($caps, (int)$gid),
                ];
            }
        }
        json_out(['ok' => true, 'data' => [
            'user'    => ['id' => (int)$user['id'], 'username' => $user['username'],
                          'display_name' => $user['display_name'], 'uid' => user_code($user)],
            'key'     => ['name' => $key['name'], 'prefix' => $key['key_prefix'], 'expires_at' => $key['expires_at']],
            'group'   => $g ? ['id' => (int)$g['id'], 'name' => $g['name'], 'slug' => $g['slug']] : null,
            'groups'  => $gl,
            // 单条授权（3.0.0）：范围之外的「这一条」。Agent 靠它知道自己还能读
            // 哪些散落的文档/问答，否则它只会按 groups 找，永远发现不了这一条。
            'pinned'  => array_map(static fn($eid) => ['id' => (int)$eid, 'kind' => 'entry'],
                                   $caps['read_entry_ids'] ?? []),
            'scopes'  => ['read' => $caps['read'], 'write' => $caps['write'],
                          'create_group' => caps_can_create_group($caps),
                          'entry_read' => count($caps['read_entry_ids'] ?? []),
                          'entry_write' => count($caps['write_entry_ids'] ?? [])],
            'entries' => $g ? group_entry_count((int)$g['id']) : 0,
            'version' => APP_VERSION,
        ]]);
    }

    // 写操作统一校验
    $requireWrite = function () use ($caps) {
        if (!$caps['write']) {
            api_fail('readonly', '该 API Key 只读，不能写入', 403);
        }
    };

    // ---- /v1/groups ----
    if ($path === '/v1/groups' && $method === 'GET') {
        // 只返回这把 Key 绑定的分组（2.8.2 起可能不止一个），不列全站——
        // 给 Agent 的能力边界就是它绑的那几个，多列一个都会引来越界尝试。
        $data = [];
        foreach (($caps['access_ids'] ?? $caps['group_ids']) as $gid) {
            $g = group_by_id((int)$gid);
            if (!$g) {
                continue;
            }
            $data[] = [
                'id'    => (int)$g['id'],
                'name'  => $g['name'],
                'slug'  => $g['slug'],
                'read'  => caps_can_read($caps, (int)$gid),
                'write' => caps_can_write($caps, (int)$gid),
                'count' => group_entry_count((int)$g['id']),
            ];
        }
        json_out(['ok' => true, 'data' => $data]);
    }

    // ---- POST /v1/groups （3.1.3：新建顶级知识库，需要 Key 开启「允许创建知识库」）----
    if ($path === '/v1/groups' && $method === 'POST') {
        if (!caps_can_create_group($caps)) {
            api_fail('forbidden', '这把 API Key 没有创建知识库的权限，请到「我的 API Key」编辑并勾选「允许创建知识库」', 403);
        }
        $src = api_body();
        $name = trim((string)($src['name'] ?? ''));
        $desc = trim((string)($src['description'] ?? ''));
        try {
            $g = key_create_group($caps, $user, $name, $desc);
        } catch (Throwable $e) {
            api_fail('bad_request', $e->getMessage(), 400);
        }
        json_out(['ok' => true, 'data' => [
            'id'          => (int)$g['id'],
            'name'        => $g['name'],
            'slug'        => $g['slug'],
            'parent_id'   => 0,
            'depth'       => 0,
            'description' => $g['description'],
            'created_at'  => $g['created_at'],
            'read'        => true,
            'write'       => true,
        ]]);
    }

    // ---- /v1/search  （GET 用 query，POST 用 JSON，长问题建议 POST）----
    if ($path === '/v1/search' && ($method === 'GET' || $method === 'POST')) {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $src = $method === 'POST' ? api_body() : [];
        $q = $method === 'POST' ? trim((string)($src['q'] ?? $src['query'] ?? '')) : get_q('q');
        if ($q === '') {
            api_fail('bad_request', '缺少参数 q');
        }
        $limit = min(50, max(1, (int)($src['limit'] ?? get_q('limit', '10'))));
        $offset = max(0, (int)($src['offset'] ?? get_q('offset', '0')));
        $kindRaw = (string)($src['kind'] ?? get_q('kind'));
        $kind = in_array($kindRaw, ['qa', 'doc', 'sheet', 'datatable'], true) ? $kindRaw : '';
        // 没指定 group_id 就在**全部**绑定组里搜（多选 Key 的默认行为）；
        // 指定了就只有那一个，且必须在集合里，否则按越权拒掉——静默换成别的组
        // 会让调用方以为「搜的是 A 组」，实际结果来自 B 组，比报错更难查。
        $wantG = (int)($src['group_id'] ?? get_q('group_id', '0'));
        if ($wantG > 0 && !caps_can_read($caps, $wantG)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $wantG . ' 的读权限', 403);
        }
        $scope = $wantG > 0 ? [$wantG] : $caps['read_ids'];
        /*
         * 单条授权（3.0.0）。
         *
         * 只在「没指定 group_id」时才把白名单并进来：
         * 调用方明确说「只搜 #5」，就不该从别的库塞条目进来——
         * 那会让它以为「#5 里有一篇讲这个的」。
         * 白名单里如果本来就在 #5 里，$scope 已经覆盖到了，不并也不漏。
         */
        $scopeEntries = $wantG > 0 ? [] : ($caps['read_entry_ids'] ?? []);
        $res = search_entries($q, $scope, $kind, $limit, $offset, $scopeEntries);
        $items = [];
        foreach ($res['items'] as $it) {
            $row = api_entry_public($it['entry']);
            $row['score'] = $it['score'];
            $row['snippet'] = snippet((string)$it['entry']['body'], $q, 200);
            $items[] = $row;
        }
        json_out(['ok' => true, 'data' => $items, 'meta' => [
            'total' => $res['total'], 'limit' => $limit, 'offset' => $offset, 'query' => $q,
            'groups' => $scope,
        ]]);
    }

    // ---- /v1/entries ----
    if ($path === '/v1/entries' && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $limit = min(100, max(1, (int)get_q('limit', '20')));
        $offset = max(0, (int)get_q('offset', '0'));
        $kind = in_array(get_q('kind'), ['qa', 'doc'], true) ? get_q('kind') : '';
        // 同上：不指定就在全部绑定组里列，指定了必须落在集合内
        $wantG = (int)get_q('group_id', '0');
        if ($wantG > 0 && !caps_can_read($caps, $wantG)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $wantG . ' 的读权限', 403);
        }
        $scope = $wantG > 0 ? [$wantG] : $caps['read_ids'];
        $scopeEntries = $wantG > 0 ? [] : ($caps['read_entry_ids'] ?? []);
        if (!$scope && !$scopeEntries) {
            json_out(['ok' => true, 'data' => [], 'meta' => ['total' => 0, 'limit' => $limit, 'offset' => $offset]]);
        }
        [$scopeSql, $p] = scope_where($scope, $scopeEntries);
        $sql = 'SELECT e.* FROM ' . tbl('entries') . ' e WHERE e.status = 1 AND ' . $scopeSql;
        if ($kind !== '') {
            $sql .= ' AND kind = ?';
            $p[] = $kind;
        }
        $total = (int)val(str_replace('SELECT *', 'SELECT COUNT(*)', $sql), $p, 0);
        $rows = all($sql . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $p);
        json_out(['ok' => true, 'data' => array_map('api_entry_public', $rows),
            'meta' => ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'groups' => $scope,
                       'entries' => $scopeEntries]]);
    }

    // ---- /v1/entries/{id} ----
    if (preg_match('#^/v1/entries/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') {
            if (!$caps['read']) {
                api_fail('readonly', '该 API Key 没有读权限', 403);
            }
            $row = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ? AND status = 1', [$id]);
            if (!$row) {
                api_fail('not_found', '条目不存在', 404);
            }
            if (!caps_can_read_entry($caps, $row)) {
                api_fail('forbidden', '该条目不在这个 Key 的授权范围内', 403);
            }
            $data = api_entry_public($row);
            if ($row['kind'] === 'doc') {
                $data['links'] = array_map(fn($r) => api_entry_public($r), doc_entries($id));
            }
            json_out(['ok' => true, 'data' => $data]);
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            $requireWrite();
            $row = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
            if (!$row) {
                api_fail('not_found', '条目不存在', 404);
            }
            // 写路径必须按**写**权限判：多选之后 Key 可能对 A 组只读、对 B 组可写，
            // 沿用一个「能读就放行」会让它改到只读组的条目上。
            if (!caps_can_write_entry($caps, $row)) {
                api_fail('forbidden', '该条目不在这把 Key 的写权限范围内', 403);
            }
            $b = api_body();
            $upd = [];
            foreach (['title', 'question', 'body', 'source', 'source_date'] as $f) {
                if (array_key_exists($f, $b)) {
                    $upd[$f] = (string)$b[$f];
                }
            }
            if (isset($b['kind']) && in_array($b['kind'], ['qa', 'doc'], true)) {
                $upd['kind'] = $b['kind'];
            }
            if (!$upd) {
                api_fail('bad_request', '没有可更新的字段');
            }
            $upd['version'] = (int)$row['version'] + 1;
            $upd['updated_at'] = now_str();
            if (array_key_exists('body', $upd)) {
                $upd['afp'] = entry_afp($upd['body']);
            }
            if (array_key_exists('question', $upd) || array_key_exists('title', $upd)) {
                $q = $upd['question'] ?? (string)$row['question'];
                $t = $upd['title'] ?? (string)$row['title'];
                $upd['qfp'] = entry_qfp((string)$q, (string)$t, (string)($upd['body'] ?? $row['body']));
            }
            snapshot_version($row, (int)$user['id']);
            update_row('entries', $id, $upd);
            $new = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
            reindex_entry($id, (string)$new['title'], (string)$new['question'], (string)$new['body']);
            audit('api_update_entry', 'id=' . $id);
            json_out(['ok' => true, 'data' => api_entry_public($new)]);
        }
        if ($method === 'DELETE') {
            $requireWrite();
            $row = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
            if (!$row) {
                api_fail('not_found', '条目不存在', 404);
            }
            if (!caps_can_write_entry($caps, $row)) {
                api_fail('forbidden', '该条目不在这把 Key 的写权限范围内', 403);
            }
            update_row('entries', $id, ['status' => 0, 'updated_at' => now_str()]);
            q('DELETE FROM ' . tbl('entry_grams') . ' WHERE entry_id = ?', [$id]);
            // 3.1.0 向量索引同步清理：与 soft_delete_entry() 保持一致，避免死向量残留
            if (function_exists('vec_delete')) {
                try {
                    vec_delete($id);
                } catch (Throwable $e) {
                }
            }
            audit('api_delete_entry', 'id=' . $id);
            json_out(['ok' => true, 'data' => ['id' => $id, 'deleted' => true]]);
        }
    }

    // ---- /v1/entries/{id}/versions  （版本历史，含当前版本）----
    if (preg_match('#^/v1/entries/(\d+)/versions$#', $path, $m) && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $id = (int)$m[1];
        $cur = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
        if (!$cur) {
            api_fail('not_found', '条目不存在', 404);
        }
        if (!caps_can_read_entry($caps, $cur)) {
            api_fail('forbidden', '该条目不在这个 Key 的授权范围内', 403);
        }
        $hist = entry_versions($id);
        $out = [];
        foreach ($hist as $v) {
            $out[] = [
                'version'     => (int)$v['version'],
                'title'       => $v['title'],
                'question'    => $v['question'],
                'body'        => $v['body'],
                'source'      => $v['source'],
                'source_date' => $v['source_date'],
                'created_at'  => $v['created_at'],
                'is_current'  => false,
            ];
        }
        $out[] = [
            'version'     => (int)$cur['version'],
            'title'       => $cur['title'],
            'question'    => $cur['question'],
            'body'        => $cur['body'],
            'source'      => $cur['source'],
            'source_date' => $cur['source_date'],
            'created_at'  => $cur['updated_at'],
            'is_current'  => true,
        ];
        json_out(['ok' => true, 'data' => $out, 'meta' => [
            'entry_id' => $id, 'version' => (int)$cur['version'], 'total' => count($out),
        ]]);
    }

    // ---- /v1/changes  （增量拉取：since 之后被改动的条目，含删除）----
    if ($path === '/v1/changes' && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $since = get_q('since');
        $limit = min(500, max(1, (int)get_q('limit', '200')));
        // 增量拉取覆盖全部绑定组（2.8.2）。之前写死单组，多选 Key 做增量同步时
        // 会静默漏掉其他组的改动，而且客户端看不出漏了——最难查的那类 bug。
        $wantG = (int)get_q('group_id', '0');
        if ($wantG > 0 && !caps_can_read($caps, $wantG)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $wantG . ' 的读权限', 403);
        }
        $scope = $wantG > 0 ? [$wantG] : $caps['read_ids'];
        if (!$scope) {
            json_out(['ok' => true, 'data' => [], 'meta' => ['since' => $since, 'next_since' => $since, 'limit' => $limit, 'has_more' => false, 'server_time' => now_str()]]);
        }
        $in = implode(',', array_fill(0, count($scope), '?'));
        $sql = 'SELECT * FROM ' . tbl('entries') . ' WHERE group_id IN (' . $in . ')';
        $p = $scope;
        if ($since !== '') {
            $sql .= ' AND updated_at > ?';
            $p[] = $since;
        }
        $rows = all($sql . ' ORDER BY updated_at ASC, id ASC LIMIT ' . $limit, $p);
        $items = [];
        $last = $since;
        foreach ($rows as $r) {
            $items[] = [
                'id'          => (int)$r['id'],
                'group_id'    => (int)$r['group_id'],
                'kind'        => $r['kind'],
                'title'       => $r['title'],
                'question'    => $r['question'],
                'version'     => (int)$r['version'],
                'source_date' => $r['source_date'],
                'updated_at'  => $r['updated_at'],
                'deleted'     => (int)$r['status'] === 0,
            ];
            $last = (string)$r['updated_at'];
        }
        json_out(['ok' => true, 'data' => $items, 'meta' => [
            'since'      => $since,
            'next_since' => $last,
            'limit'      => $limit,
            'has_more'   => count($rows) >= $limit,
            'groups'     => $scope,
            'server_time' => now_str(),
        ]]);
    }

    // ---- /v1/export  （全量分页导出，给 Agent 建本地缓存/索引）----
    if ($path === '/v1/export' && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $after = max(0, (int)get_q('after', '0'));
        $limit = min(500, max(1, (int)get_q('limit', '200')));
        $kindRaw = get_q('kind');
        $kind = in_array($kindRaw, ['qa', 'doc', 'sheet', 'datatable'], true) ? $kindRaw : '';
        $wantG = (int)get_q('group_id', '0');
        if ($wantG > 0 && !caps_can_read($caps, $wantG)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $wantG . ' 的读权限', 403);
        }
        $scope = $wantG > 0 ? [$wantG] : $caps['read_ids'];
        $scopeEntries = $wantG > 0 ? [] : ($caps['read_entry_ids'] ?? []);
        if (!$scope && !$scopeEntries) {
            json_out(['ok' => true, 'data' => [], 'meta' => ['after' => $after, 'next_after' => $after, 'limit' => $limit, 'has_more' => false]]);
        }
        [$scopeSql, $p] = scope_where($scope, $scopeEntries);
        $sql = 'SELECT e.* FROM ' . tbl('entries') . ' e WHERE ' . $scopeSql . ' AND e.status = 1 AND e.id > ?';
        $p[] = $after;
        if ($kind !== '') {
            $sql .= ' AND kind = ?';
            $p[] = $kind;
        }
        $rows = all($sql . ' ORDER BY id ASC LIMIT ' . $limit, $p);
        $items = array_map('api_entry_public', $rows);
        $next = $rows ? (int)end($rows)['id'] : $after;
        json_out(['ok' => true, 'data' => $items, 'meta' => [
            'after' => $after, 'next_after' => $next, 'limit' => $limit,
            'has_more' => count($rows) >= $limit, 'groups' => $scope, 'entries' => $scopeEntries,
        ]]);
    }

    // ---- POST /v1/entries  （幂等写入：单条或 {items:[...]} 批量）----
    if ($path === '/v1/entries' && $method === 'POST') {
        $requireWrite();
        $b = api_body();
        $mode = (string)($b['mode'] ?? 'upsert');
        if (!in_array($mode, ['upsert', 'create'], true)) {
            api_fail('bad_request', 'mode 只能是 upsert（默认，按问题去重）或 create（强制新增）');
        }
        $items = isset($b['items']) && is_array($b['items']) ? $b['items'] : [$b];
        if (count($items) > 200) {
            api_fail('bad_request', '单次最多 200 条');
        }
        $ids = [];
        $results = [];
        $errors = [];
        $stat = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($items as $i => $it) {
                if (!is_array($it)) {
                    $errors[] = ['index' => $i, 'message' => '格式错误'];
                    continue;
                }
                $kind = isset($it['kind']) && $it['kind'] === 'doc' ? 'doc' : 'qa';
                $title = trim((string)($it['title'] ?? ''));
                $question = trim((string)($it['question'] ?? ''));
                $body = (string)($it['body'] ?? '');
                if ($title === '' && $question === '' && trim($body) === '') {
                    $errors[] = ['index' => $i, 'message' => 'title/question/body 至少填一项'];
                    continue;
                }
                /*
                 * 写到哪儿（2.8.2）。
                 *
                 * 老版本是「请求体里带 group_id 一律忽略，永远写 Key 绑定的那个组」。
                 * 多选之后这条路走不通了：一把 Key 绑了 A、B 两组，调用方必须能说
                 * 「这条写进 B」。但能指定 ≠ 能越界，所以规则是：
                 *
                 *   带了 group_id 且在这把 Key 的写权限集合里 → 用这个
                 *   带了 group_id 但不在集合里              → 整条报错，不静默改写到别的组
                 *   没带                                    → 写到主分组
                 *
                 * 「不在集合里」为什么不静默退回主分组：调用方以为写进了 B 组，
                 * 实际写进了 A 组，数据已经落库、还不报错，等于凭空多出一份脏数据。
                 * 批量写入时尤其危险——200 条全落错组，事后要一条条挑出来。
                 */
                $gid = caps_default_write_group($caps);
                if ($gid <= 0) {
                    $errors[] = ['index' => $i, 'message' => '这个 Key 没有可写的分组'];
                    continue;
                }
                $wantGid = (int)($it['group_id'] ?? 0);
                if ($wantGid > 0) {
                    if (!caps_can_write($caps, $wantGid)) {
                        $errors[] = ['index' => $i, 'message' => '这个 Key 没有分组 #' . $wantGid . ' 的写权限'];
                        continue;
                    }
                    $gid = $wantGid;
                }

                if ($kind === 'doc') {
                    $did = (int)($it['id'] ?? 0);
                    if ($did > 0) {
                        $ex = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ? AND kind = ?', [$did, 'doc']);
                        if ($ex) {
                            // 更新已有文档属于写操作，得按这条**条目**的写权限判：
                            // 单独勾了这一条（哪怕它所在的组没授权）也算有写权限。
                            if (!caps_can_write_entry($caps, $ex)) {
                                $errors[] = ['index' => $i, 'message' => '这条文档不在这把 Key 的写权限范围内'];
                                continue;
                            }
                            snapshot_version($ex, (int)$user['id']);
                            update_row('entries', $did, [
                                'title' => mb_substr($title !== '' ? $title : (string)$ex['title'], 0, 250, 'UTF-8'),
                                'body' => $body !== '' ? $body : (string)$ex['body'],
                                'version' => (int)$ex['version'] + 1,
                                'updated_at' => now_str(),
                            ]);
                            reindex_entry($did, $title, '', $body);
                            if (isset($it['entry_ids']) && is_array($it['entry_ids'])) {
                                save_doc_links($did, $it['entry_ids']);
                            }
                            $ids[] = $did;
                            $stat['updated']++;
                            $results[] = ['index' => $i, 'action' => 'updated', 'id' => $did, 'version' => (int)$ex['version'] + 1];
                            continue;
                        }
                    }
                    $did = insert_row('entries', [
                        'group_id' => $gid, 'kind' => 'doc',
                        'title' => mb_substr($title, 0, 250, 'UTF-8'),
                        'question' => '', 'body' => $body,
                        'source' => mb_substr((string)($it['source'] ?? 'api'), 0, 100, 'UTF-8'),
                        'source_date' => (string)($it['source_date'] ?? ''),
                        'qfp' => '', 'afp' => entry_afp($body),
                        'version' => 1, 'status' => 1,
                        'created_by' => (int)$user['id'],
                        'created_at' => now_str(), 'updated_at' => now_str(),
                    ]);
                    reindex_entry($did, $title, '', $body);
                    if (isset($it['entry_ids']) && is_array($it['entry_ids'])) {
                        save_doc_links($did, $it['entry_ids']);
                    }
                    $ids[] = $did;
                    $stat['created']++;
                    $results[] = ['index' => $i, 'action' => 'created', 'id' => $did, 'version' => 1];
                    continue;
                }

                $r = upsert_qa($gid, $it, (int)$user['id'], $mode);
                $ids[] = $r['id'];
                $stat[$r['action']]++;
                $results[] = ['index' => $i, 'action' => $r['action'], 'id' => $r['id'],
                    'version' => $r['version'], 'changed' => $r['changed']];
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            api_fail('server_error', '写入失败：' . $e->getMessage(), 500);
        }

        audit('api_write_entries', sprintf('created=%d updated=%d skipped=%d',
            $stat['created'], $stat['updated'], $stat['skipped']));
        json_out([
            'ok' => true,
            'data' => [
                'ids'     => $ids,
                'created' => $stat['created'],
                'updated' => $stat['updated'],
                'skipped' => $stat['skipped'],
                'results' => $results,
            ],
            'errors' => $errors,
        ], $errors && !$ids ? 400 : 200);
    }

    // ---- /v1/docs/{id} 只读视图（正文 + 关联问答）----
    if (preg_match('#^/v1/docs/(\d+)$#', $path, $m) && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $id = (int)$m[1];
        $row = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ? AND kind = ?', [$id, 'doc']);
        if (!$row) {
            api_fail('not_found', '文档不存在', 404);
        }
        if (!caps_can_read_entry($caps, $row)) {
            api_fail('forbidden', '该文档不在这个 Key 的授权范围内', 403);
        }
        $data = api_entry_public($row);
        $data['items'] = array_map(fn($r) => [
            'id'       => (int)$r['id'],
            'question' => $r['question'],
            'body'     => $r['body'],
            'note'     => $r['note'] ?? null,
        ], doc_entries($id));
        json_out(['ok' => true, 'data' => $data]);
    }

    /* ---------------- 附件（1.7.0） ---------------- */

    // 列表：只返回这把 Key 能读的分组里的文件（2.8.2 起可能不止一个分组）
    if ($path === '/v1/attachments' && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $limit = min(100, max(1, (int)get_q('limit', '50')));
        $offset = max(0, (int)get_q('offset', '0'));
        $entryId = (int)get_q('entry_id', '0');
        $wantG = (int)get_q('group_id', '0');
        if ($wantG > 0 && !caps_can_read($caps, $wantG)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $wantG . ' 的读权限', 403);
        }
        $scope = $wantG > 0 ? [$wantG] : $caps['read_ids'];
        // 单条授权条目上的附件也要列出来（否则「授权了这篇文档」连它的图都看不到）
        $scopeEntries = $wantG > 0 ? [] : ($caps['read_entry_ids'] ?? []);
        if (!$scope && !$scopeEntries) {
            json_out(['ok' => true, 'data' => [], 'meta' => ['limit' => $limit, 'offset' => $offset]]);
        }
        $par = [];
        $where = [];
        if ($scope) {
            $in = implode(',', array_fill(0, count($scope), '?'));
            $where[] = 'group_id IN (' . $in . ')';
            $par = array_merge($par, $scope);
        }
        if ($scopeEntries) {
            $ein = implode(',', array_fill(0, count($scopeEntries), '?'));
            $where[] = 'entry_id IN (' . $ein . ')';
            $par = array_merge($par, $scopeEntries);
        }
        $sql = 'SELECT * FROM ' . tbl('attachments') . ' WHERE (' . implode(' OR ', $where) . ') AND status = 1';
        if ($entryId > 0) {
            $sql .= ' AND entry_id = ?';
            $par[] = $entryId;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $rows = all($sql, $par);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'         => (int)$r['id'],
                'name'       => $r['name'],
                'ext'        => $r['ext'],
                'mime'       => $r['mime'],
                'size'       => (int)$r['size'],
                'entry_id'   => $r['entry_id'] !== null ? (int)$r['entry_id'] : null,
                'created_at' => $r['created_at'],
                'download'   => base_url() . '/api.php?path=/v1/attachments/' . (int)$r['id'] . '/download',
                'markdown'   => in_array(strtolower((string)$r['ext']), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)
                    ? '![' . $r['name'] . '](' . base_url() . '/api.php?path=/v1/attachments/' . (int)$r['id'] . '/download)'
                    : '[' . $r['name'] . '](' . base_url() . '/api.php?path=/v1/attachments/' . (int)$r['id'] . '/download)',
            ];
        }
        json_out(['ok' => true, 'data' => $out, 'meta' => ['limit' => $limit, 'offset' => $offset]]);
    }

    // 上传：multipart（字段 file 或 files[]）或 JSON base64（name + data）
    if ($path === '/v1/attachments' && $method === 'POST') {
        if (!$caps['write']) {
            api_fail('readonly', '该 API Key 只读，不能上传文件', 403);
        }
        $entryId = null;
        $items = [];

        if (!empty($_FILES['file']['name']) || !empty($_FILES['files']['name'][0] ?? null)) {
            $bag = $_FILES['file'] ?? null;
            if ($bag && is_string($bag['name'] ?? null)) {
                $items[] = $bag;
            }
            $multi = $_FILES['files'] ?? null;
            if ($multi && is_array($multi['name'] ?? null)) {
                for ($i = 0; $i < count($multi['name']); $i++) {
                    $items[] = [
                        'name' => $multi['name'][$i], 'type' => $multi['type'][$i] ?? '',
                        'tmp_name' => $multi['tmp_name'][$i], 'error' => (int)($multi['error'][$i] ?? 0),
                        'size' => (int)($multi['size'][$i] ?? 0),
                    ];
                }
            }
            $entryId = (int)($_POST['entry_id'] ?? 0) ?: null;
        } else {
            $b = api_body();
            $name = trim((string)($b['name'] ?? ''));
            $data = (string)($b['data'] ?? $b['content'] ?? '');
            if ($name === '' || $data === '') {
                api_fail('bad_request', '请用 multipart 传 file，或传 JSON: {"name":"a.png","data":"<base64>"}');
            }
            $raw = base64_decode(preg_replace('/^data:[^,]*,/', '', $data) ?? $data, true);
            if ($raw === false || $raw === '') {
                api_fail('bad_request', 'data 不是合法的 base64');
            }
            $tmpDir = BASE_PATH . '/storage/tmp';
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0775, true);
            }
            $tmp = $tmpDir . '/up-' . bin2hex(random_bytes(8));
            if (@file_put_contents($tmp, $raw) === false) {
                api_fail('server_error', '临时文件写入失败，检查 storage/tmp 权限', 500);
            }
            $items[] = ['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($raw), 'type' => ''];
            $entryId = (int)($b['entry_id'] ?? 0) ?: null;
        }

        $ids = [];
        $errors = [];
        // 上传落到哪个组（2.8.2）：可以在请求里指定，但必须在写权限集合内；
        // 不指定就落主分组。指定了却没权限的整条拒绝，不静默改写——
        // 文件写错组比条目写错组更麻烦，附件是按组授权下载的。
        $upGid = (int)($_POST['group_id'] ?? $b['group_id'] ?? 0);
        if ($upGid > 0 && !caps_can_write($caps, $upGid)) {
            api_fail('forbidden', '这个 Key 没有分组 #' . $upGid . ' 的写权限', 403);
        }
        $targetGid = $upGid > 0 ? $upGid : caps_default_write_group($caps);
        if ($targetGid <= 0) {
            api_fail('forbidden', '这个 Key 没有可写的分组', 403);
        }
        // 挂到某个条目上时，那个条目必须在同一个组（否则文件会被挂到别的组去）
        if ($entryId) {
            $pe = one('SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id = ?', [$entryId]);
            if (!$pe) {
                api_fail('not_found', '要挂接的条目不存在', 404);
            }
            // 按**条目**判写权限：单独勾了这一条文档（它所在组没授权）也应该能往上挂文件
            if (!caps_can_write_entry($caps, $pe)) {
                api_fail('forbidden', '要挂接的条目不在这把 Key 的写权限范围内', 403);
            }
            $targetGid = (int)$pe['group_id'];
        }
        foreach ($items as $it) {
            try {
                $r = file_store($targetGid, $entryId, $it, (int)$user['id']);
                $ids[] = (int)$r['attachment']['id'];
            } catch (Throwable $e) {
                $errors[] = ['name' => $it['name'] ?? '?', 'message' => $e->getMessage()];
            } finally {
                // JSON 模式下临时文件是我们自己写的，删掉
                if (!empty($it['tmp_name']) && str_contains((string)$it['tmp_name'], '/storage/tmp/')) {
                    @unlink((string)$it['tmp_name']);
                }
            }
        }
        if ($ids) {
            audit('api_upload_file', 'ids=' . implode(',', $ids));
        }
        json_out(['ok' => (bool)$ids, 'data' => ['ids' => $ids], 'errors' => $errors], $ids ? 200 : 400);
    }

    // 下载：直接吐字节（Agent 拿这个地址就能取图）
    if (preg_match('#^/v1/attachments/(\d+)/download$#', $path, $m) && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $att = attachment_by_id((int)$m[1]);
        if (!$att || !caps_can_read_attachment($caps, $att)) {
            api_fail('not_found', '文件不存在', 404);
        }
        $got = attachment_fetch($att);
        if (!$got) {
            api_fail('storage_error', '所有存储平台都取不到这个文件', 502);
        }
        $ext = strtolower((string)$att['ext']);
        header('Content-Type: ' . (string)($att['mime'] ?: file_mime_by_ext($ext)));
        header('Content-Length: ' . filesize($got['path']));
        header('Content-Disposition: inline; filename="' . preg_replace('/["\\\\\r\n]/', '', (string)$att['name']) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($got['path']);
        @unlink($got['path']);
        exit;
    }

    // 单个文件元信息
    if (preg_match('#^/v1/attachments/(\d+)$#', $path, $m) && $method === 'GET') {
        if (!$caps['read']) {
            api_fail('readonly', '该 API Key 没有读权限', 403);
        }
        $att = attachment_by_id((int)$m[1]);
        if (!$att || !caps_can_read_attachment($caps, $att)) {
            api_fail('not_found', '文件不存在', 404);
        }
        json_out(['ok' => true, 'data' => [
            'id' => (int)$att['id'], 'name' => $att['name'], 'ext' => $att['ext'],
            'mime' => $att['mime'], 'size' => (int)$att['size'],
            'entry_id' => $att['entry_id'] !== null ? (int)$att['entry_id'] : null,
            'created_at' => $att['created_at'],
            'download' => base_url() . '/api.php?path=/v1/attachments/' . (int)$att['id'] . '/download',
        ]]);
    }

    /* ---------------- AI（1.8.0）：按次扣积分，走同一套 Key 鉴权 ---------------- */

    if ($path === '/v1/ai/me' && $method === 'GET') {
        $ent = ai_entitlement((int)$user['id']);
        json_out(['ok' => true, 'data' => [
            'enabled' => ai_on(),
            'credits' => $ent['credits'],
            'plan' => $ent['plan'],
            'custom_slots' => $ent['custom_slots'],
            'custom_used' => $ent['custom_used'],
            'daily_limit' => $ent['daily_limit'],
            'daily_used' => $ent['daily_used'],
            'is_admin' => $caps['is_admin'],
        ]]);
    }

    if ($path === '/v1/ai/models' && $method === 'GET') {
        $rows = ai_models_for((int)$user['id']);
        json_out(['ok' => true, 'data' => array_map('ai_model_public', $rows)]);
    }

    if (in_array($path, ['/v1/ai/chat', '/v1/ai/polish', '/v1/ai/extract', '/v1/ai/redeem'], true)) {
        if ($method !== 'POST') {
            api_fail('method_not_allowed', '这个接口只接受 POST', 405);
        }
        $b = api_body();
        $mid = (int)($b['model_id'] ?? 0);
        if ($mid <= 0) {
            $mid = ai_default_model_id((int)$user['id']);
        }
        try {
            if ($path === '/v1/ai/chat') {
                $hist = $b['history'] ?? [];
                $r = ai_chat_flow((int)$user['id'], $mid, (string)($b['text'] ?? ''), is_array($hist) ? $hist : []);
                json_out(['ok' => true, 'data' => [
                    'text' => $r['text'], 'model' => $r['model'], 'usage' => $r['usage'],
                    'credits' => $r['credits'], 'balance' => $r['balance'], 'latency_ms' => $r['latency_ms'],
                ]]);
            }
            if ($path === '/v1/ai/polish') {
                $r = ai_polish_answer((int)$user['id'], $mid, [
                    'entry_id' => (int)($b['entry_id'] ?? 0),
                    'text' => (string)($b['text'] ?? ''),
                ]);
                json_out(['ok' => true, 'data' => [
                    'text' => $r['text'], 'model' => $r['model'], 'usage' => $r['usage'],
                    'credits' => $r['credits'], 'balance' => $r['balance'], 'entry_id' => (int)($b['entry_id'] ?? 0),
                ]]);
            }
            if ($path === '/v1/ai/extract') {
                $r = ai_extract_qa((int)$user['id'], $mid, [
                    'text' => (string)($b['text'] ?? ''),
                    'max' => (int)($b['max'] ?? 8),
                ]);
                json_out(['ok' => true, 'data' => [
                    'items' => $r['items'], 'parse_ok' => $r['parse_ok'], 'raw' => $r['text'],
                    'credits' => $r['credits'], 'balance' => $r['balance'],
                ]]);
            }
            // redeem
            $r = ai_redeem((int)$user['id'], (string)($b['code'] ?? ''));
            json_out(['ok' => true, 'data' => $r]);
        } catch (AiError $e) {
            $status = $e->kind === 'insufficient' ? 402 : ($e->kind === 'forbidden' ? 403 : 400);
            api_fail($e->kind, $e->getMessage(), $status);
        } catch (Throwable $e) {
            api_fail('ai_error', $e->getMessage(), 400);
        }
    }

    api_fail('not_found', '接口不存在：' . $path, 404);
}

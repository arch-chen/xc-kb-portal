<?php
declare(strict_types=1);

/**
 * 系统级 Key 的 REST 路由（2.7.0）。入口：api.php?path=/v1/system/*
 *
 * 分流方式：api.php 的 api_handle() 在跑 api_auth() **之前**先看一眼 Key 前缀，
 * kbsys_ 开头的交给这里，kb_ 开头的走原来的知识库逻辑。两条链完全不交叉——
 * 系统 Key 拿不到任何知识库分组的内容，知识库 Key 也进不了这里的任何路由。
 *
 * 权限口径：四块领域各自 read/write，通道必须 ch_rest=1。
 * 每一次读写都写审计（谁、哪个 Key、读了什么、改了哪个文件）。
 */

/** 统一的失败输出，与 api_fail() 同格式（Agent 那边不用区分两套错误结构） */
function sysapi_fail(string $code, string $msg, int $status = 400, array $extra = []): void
{
    $err = ['code' => $code, 'message' => $msg];
    if ($extra) {
        $err['data'] = $extra;
    }
    json_out(['ok' => false, 'error' => $err], $status);
}

/** 请求体：与 api_body() 同源，但独立读一份（api_body 有 static 缓存，这里不掺和） */
function sysapi_body(): array
{
    $raw = (string)(file_get_contents('php://input') ?: '');
    $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if ($raw !== '' && str_contains($ct, 'json')) {
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
    if ($raw !== '' && str_contains($ct, 'application/x-www-form-urlencoded')) {
        parse_str($raw, $d);
        return is_array($d) ? $d : [];
    }
    return $_POST ?: [];
}

/**
 * 取一个布尔参数。Agent 传的东西五花八门："1" / 1 / true / "true" / "yes"。
 * 用 filter_var 而不是 (bool)——(bool)"false" 是 true，那个坑太常见。
 */
function sysapi_bool($v, bool $default = false): bool
{
    if ($v === null) {
        return $default;
    }
    if (is_bool($v)) {
        return $v;
    }
    return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
}

function sysapi_int($v, int $default = 0, int $min = 0, int $max = PHP_INT_MAX): int
{
    $n = is_numeric($v) ? (int)$v : $default;
    return max($min, min($max, $n));
}

/**
 * 领域守卫。$mode='read'|'write'。
 *
 * 写权限隐含读：能改文件的人当然能看文件。反过来不成立。
 * 这条在 syskey_can() 里没合并，故意放在这里——管理页要能分别显示「只读」「读写」，
 * 而运行时的判定要宽松一档，否则勾了写却没勾读的 Key 会连读都做不了，
 * 用户完全无法理解（「我明明给了写」）。
 */
function sysapi_guard(array $caps, string $domain, string $mode = 'read'): void
{
    if (!syskey_has_any($caps)) {
        sysapi_fail('forbidden', '这个系统 Key 没有勾选任何领域权限', 403);
    }
    if (syskey_can($caps, $domain, $mode)) {
        return;
    }
    if ($mode === 'read' && syskey_can($caps, $domain, 'write')) {
        return;
    }
    $names = syskey_domains();
    $label = $names[$domain][0] ?? $domain;
    sysapi_fail(
        'forbidden',
        '这个系统 Key 没有「' . $label . '」的' . ($mode === 'write' ? '写' : '读') . '权限',
        403,
        ['domain' => $domain, 'need' => $mode, 'have' => [
            'read'  => syskey_can($caps, $domain, 'read'),
            'write' => syskey_can($caps, $domain, 'write'),
        ]]
    );
}

/**
 * 敏感明文开关的处理。
 *
 * 请求里带 plain=1 时：
 *   - Key 必须勾了 allow_plain，否则直接 403（不静默降级成打码——静默降级会让
 *     调用方以为拿到的是明文，把它当密码输进去，然后报一个和权限毫无关系的错）
 *   - 通过后写审计，记下「这个 Key 在这一刻取了明文」
 */
function sysapi_plain(array $caps, string $what): bool
{
    $want = sysapi_bool($_GET['plain'] ?? null, false);
    if (!$want) {
        return false;
    }
    if (empty($caps['allow_plain'])) {
        sysapi_fail(
            'forbidden',
            '这个系统 Key 没有开启「含敏感明文」，只能用打码值。需要明文请在后台为该 Key 勾选此项（会二次确认）。',
            403
        );
    }
    syskey_audit($caps, 'plain_read', $what . ' 明文');
    return true;
}

/**
 * 严格限制在当前系统的「代码根」下。
 *
 * 为什么不用 BASE_PATH：有些站把 kb-portal 装在子目录（如 /kb/），BASE_PATH 就是
 * 那个子目录，符合预期。但如果有人把 storage/ 之类做成软链指到外面，
 * BASE_PATH 本身也可能不是真实根。sysinfo_resolve_path() 用 realpath 兜住了这点，
 * 这里不必再算一遍——留这个函数只是为了让「沙箱在哪」这件事有一处显式说明。
 */
function sysapi_root(): string
{
    return rtrim(str_replace('\\', '/', (string)realpath(BASE_PATH)), '/');
}

/**
 * 主分发。返回即意味着已经输出并 exit。
 */
function sysapi_handle(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Api-Key');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Cache-Control: no-store');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $path = api_path();
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    $key = syskey_auth();
    if (!$key) {
        sysapi_fail('unauthorized', '系统 Key 缺失、无效、已吊销或已过期', 401);
    }
    $caps = syskey_caps($key, 'rest');
    if (empty($caps['channel_ok'])) {
        sysapi_fail('channel_disabled', '这个系统 Key 没有开通 REST 通道（只开了 MCP）', 403);
    }
    if (!syskey_has_any($caps)) {
        sysapi_fail('forbidden', '这个系统 Key 没有勾选任何领域权限', 403);
    }

    $body = sysapi_body();

    /* ---------------- 自身信息 ---------------- */

    // GET /v1/system/me —— Agent 第一步该调的：我有什么权限、能干什么
    if ($path === '/v1/system/me' && $method === 'GET') {
        $d = [];
        foreach (syskey_domains() as $dom => $meta) {
            $d[$dom] = [
                'label' => $meta[0],
                'desc'  => $meta[1],
                'read'  => syskey_can($caps, $dom, 'read') || syskey_can($caps, $dom, 'write'),
                'write' => syskey_can($caps, $dom, 'write'),
            ];
        }
        json_out(['ok' => true, 'data' => [
            'key' => [
                'id'     => $caps['id'],
                'name'   => $caps['name'],
                'prefix' => (string)$key['key_prefix'],
                'expires_at' => $caps['expires_at'],
                'channels' => ['rest' => true, 'mcp' => (int)($key['ch_mcp'] ?? 0) === 1],
                'allow_plain' => (bool)$caps['allow_plain'],
            ],
            'app' => ['name' => app_name(), 'version' => APP_VERSION, 'base_url' => base_url()],
            'domains' => $d,
            'docs' => base_url() . '/index.php?r=docs',
        ]]);
    }

    /* ---------------- 系统信息 sys ---------------- */

    if ($path === '/v1/system/overview' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        json_out(['ok' => true, 'data' => sysinfo_overview()]);
    }

    if ($path === '/v1/system/env' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        json_out(['ok' => true, 'data' => sysinfo_env()]);
    }

    if ($path === '/v1/system/schema' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        $counts = sysapi_bool($_GET['counts'] ?? null, true);
        json_out(['ok' => true, 'data' => sysinfo_schema($counts)]);
    }

    if ($path === '/v1/system/routes' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        json_out(['ok' => true, 'data' => sysinfo_routes()]);
    }

    // GET /v1/system/tree —— 架构元信息 + 文件清单（不含正文）
    if ($path === '/v1/system/tree' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        $nodes = sysinfo_tree(sysapi_bool($_GET['purpose'] ?? null, true));
        // 可选按目录前缀过滤，避免一次拉 150 条
        $prefix = trim((string)($_GET['prefix'] ?? ''));
        if ($prefix !== '') {
            $nodes = array_values(array_filter($nodes, fn($n) => str_starts_with($n['path'], $prefix)));
        }
        json_out(['ok' => true, 'data' => [
            'root'     => sysapi_root(),
            'count'    => count($nodes),
            'denylist' => sysinfo_denylist(),
            'nodes'    => $nodes,
        ]]);
    }

    /* ---------------- 源代码 src ---------------- */

    /*
     * GET /v1/system/file?path=/v1/system/file&file=app/nav.php&max_lines=200
     *
     * 参数名刻意是 file 而不是 path：路由本身已经占了 `path=`（api_path() 读的就是它），
     * 再用 path 传文件路径会变成 `?path=/v1/system/file&path=app/nav.php`——
     * PHP 只保留最后一个，api_path() 于是拿到 `/app/nav.php`，回一个莫名其妙的
     * 404「接口不存在」。这个坑第一版就踩了，测试里全是 404。
     */
    if ($path === '/v1/system/file' && $method === 'GET') {
        sysapi_guard($caps, 'src', 'read');
        $rel = trim((string)($_GET['file'] ?? ($_GET['f'] ?? '')));
        if ($rel === '') {
            sysapi_fail('bad_request', '缺少参数 file（例如 file=app/nav.php）。注意不要用 path=，那是路由参数。');
        }
        $max = sysapi_int($_GET['max_lines'] ?? null, 0, 0, 5000);
        $r = sysinfo_file_read($rel, $max);
        if (empty($r['ok'])) {
            sysapi_fail('bad_request', (string)($r['error'] ?? '读取失败'));
        }
        syskey_audit($caps, 'file_read', $r['path'] . ' lines=' . $r['lines']);
        json_out(['ok' => true, 'data' => $r]);
    }

    // POST /v1/system/file —— 受控写入 {file 或 path, content, base_sha256?}
    if ($path === '/v1/system/file' && ($method === 'POST' || $method === 'PUT')) {
        sysapi_guard($caps, 'src', 'write');
        // body 里两种名字都收：文档教的是 file（与 GET 一致），但 path 更符合直觉，
        // 两个都认能省掉一轮「参数写错了但报的是别的问题」的排查
        $rel = trim((string)($body['file'] ?? ($body['path'] ?? '')));
        if ($rel === '') {
            sysapi_fail('bad_request', '缺少参数 file（或 path）');
        }
        if (!array_key_exists('content', $body) || !is_string($body['content'])) {
            sysapi_fail('bad_request', '缺少参数 content（字符串）');
        }
        // base_sha256：传了就做乐观锁，不传就是「强制覆盖」。
        // 刻意不用「必须传」的强约定——新建文件时没有原 hash，
        // 强制要求会让新建也用空串糊过去，反而失去意义。
        $base = isset($body['base_sha256']) && is_string($body['base_sha256']) ? $body['base_sha256'] : null;
        $r = sysinfo_file_write($rel, (string)$body['content'], $base, $caps['id'], (string)$caps['name']);
        if (empty($r['ok'])) {
            sysapi_fail('write_failed', (string)($r['error'] ?? '写入失败'), 400, $r);
        }
        json_out(['ok' => true, 'data' => $r]);
    }

    // DELETE /v1/system/file?file=xxx —— 受控删除（先备份）
    if ($path === '/v1/system/file' && $method === 'DELETE') {
        sysapi_guard($caps, 'src', 'write');
        $rel = trim((string)($_GET['file'] ?? ($_GET['f'] ?? ($body['file'] ?? ''))));
        if ($rel === '') {
            sysapi_fail('bad_request', '缺少参数 file');
        }
        $r = sysinfo_file_delete($rel, $caps['id'], (string)$caps['name']);
        if (empty($r['ok'])) {
            sysapi_fail('delete_failed', (string)($r['error'] ?? '删除失败'), 400, $r);
        }
        json_out(['ok' => true, 'data' => $r]);
    }

    /* ---------------- 配置参数 cfg ---------------- */

    // GET /v1/system/config?plain=1
    if ($path === '/v1/system/config' && $method === 'GET') {
        sysapi_guard($caps, 'cfg', 'read');
        $plain = sysapi_plain($caps, '配置参数');
        json_out(['ok' => true, 'data' => sysinfo_config($plain)]);
    }

    // GET /v1/system/config/{key} —— 单取一项，避免整表拉
    if (str_starts_with($path, '/v1/system/config/') && $method === 'GET') {
        sysapi_guard($caps, 'cfg', 'read');
        $k = substr($path, strlen('/v1/system/config/'));
        $k = urldecode($k);
        if ($k === '') {
            sysapi_fail('bad_request', '缺少配置项名');
        }
        $v = setting_get($k, null);
        if ($v === null) {
            sysapi_fail('not_found', '没有这个配置项：' . $k, 404);
        }
        $isSecret = sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value((string)$v);
        $plain = $isSecret ? sysapi_plain($caps, '配置项 ' . $k) : false;
        // 明文 = 解密后的可用值；直接给库里的 g1: 密文对调用方毫无意义
        $val = ($isSecret && !$plain) ? sysinfo_mask((string)$v) : sysinfo_secret_plain((string)$v);
        json_out(['ok' => true, 'data' => [
            'key'    => $k,
            'value'  => $val,
            'masked' => $isSecret && !$plain,
            'secret' => $isSecret,
        ]]);
    }

    // POST /v1/system/config —— 改一项 {key, value}
    if ($path === '/v1/system/config' && $method === 'POST') {
        sysapi_guard($caps, 'cfg', 'write');
        $k = trim((string)($body['key'] ?? ''));
        if ($k === '') {
            sysapi_fail('bad_request', '缺少参数 key');
        }
        if (!preg_match('/^[a-z0-9_]{1,64}$/i', $k)) {
            sysapi_fail('bad_request', '配置项名只能是字母数字下划线，最长 64 字符');
        }
        if (!array_key_exists('value', $body) || !is_scalar($body['value'])) {
            sysapi_fail('bad_request', '缺少参数 value');
        }
        $old = setting_get($k, null);
        $new = (string)$body['value'];

        /*
         * 敏感项必须**加密存储**。
         *
         * 这是 2026-11-29 查出来的真实缺陷：一开始直接 setting_set($k, $new)，
         * 于是 Agent 写 `pay_key` 得到的是库里一行明文，而 pay_conf() 读它时
         * 走 secret_decrypt()——对非 `g1:` 的值直接返回空串。结果：
         * 接口回「保存成功」，支付却当场变成「未配置」，退款/下单全坏，
         * 而错误信息里完全没有线索指向这次写入。
         *
         * 规则：判定为敏感项 → 一律 secret_encrypt 后再存；已经是密文
         * （调用方把 g1: 原样回传）则不重复加密，否则会套娃解不开。
         */
        $isSecretKey = sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value($new);
        $toStore = $new;
        if ($isSecretKey && $new !== '' && !str_starts_with($new, SECRET_BLOB_PREFIX)) {
            $toStore = secret_encrypt($new);
            if ($toStore === '') {
                sysapi_fail('encrypt_failed', '这一项是敏感配置，但加密失败（openssl 不可用或 SECRET_KEY 异常），'
                    . '为免把明文写进库里，本次不写入', 500, ['key' => $k]);
            }
        } elseif ($isSecretKey && str_starts_with($new, SECRET_BLOB_PREFIX)) {
            // 回传的是已有密文：确认能解开再存，避免把别人的密文写进来变成永久空值
            if (secret_decrypt($new) === '') {
                sysapi_fail('bad_request', '这个值看起来是本系统密文，但用当前 SECRET_KEY 解不开，'
                    . '请直接传明文，由服务端加密');
            }
        }

        setting_set($k, $toStore);
        // 读回校验：settings 表可能因为触发器或权限问题静默吞掉写入，
        // 「返回成功但值没变」是最难查的失败（2.6.4 的站点信息保存就栽在这）。
        $now = setting_get($k, null);
        if ((string)$now !== $toStore) {
            sysapi_fail('write_failed', '写入后读回不一致，可能被数据库拒绝（检查 settings 表权限或触发器）', 500, [
                'key' => $k, 'expect' => $toStore, 'actual' => $now,
            ]);
        }
        syskey_audit($caps, 'config_write', $k . ($isSecretKey ? ' (敏感项，已加密)' : ''));
        json_out(['ok' => true, 'data' => [
            'key' => $k,
            'value' => $isSecretKey ? sysinfo_mask($toStore) : $toStore,
            'encrypted' => $isSecretKey,
        ]]);
    }

    /* ---------------- 用户数据 usr ---------------- */

    if ($path === '/v1/system/users' && $method === 'GET') {
        sysapi_guard($caps, 'usr', 'read');
        $limit = sysapi_int($_GET['limit'] ?? null, 50, 1, 500);
        $offset = sysapi_int($_GET['offset'] ?? null, 0, 0);
        $q = trim((string)($_GET['q'] ?? ''));
        json_out(['ok' => true, 'data' => sysinfo_users($limit, $offset, $q)]);
    }

    if ($path === '/v1/system/groups' && $method === 'GET') {
        sysapi_guard($caps, 'usr', 'read');
        json_out(['ok' => true, 'data' => sysinfo_groups()]);
    }

    if ($path === '/v1/system/grants' && $method === 'GET') {
        sysapi_guard($caps, 'usr', 'read');
        json_out(['ok' => true, 'data' => sysinfo_grants()]);
    }

    // POST /v1/system/user —— 改用户 {id, status?, role?, display_name?, email?}
    if ($path === '/v1/system/user' && $method === 'POST') {
        sysapi_guard($caps, 'usr', 'write');
        $id = sysapi_int($body['id'] ?? null, 0, 0);
        if ($id <= 0) {
            sysapi_fail('bad_request', '缺少参数 id');
        }
        $u = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [$id]);
        if (!$u) {
            sysapi_fail('not_found', '用户不存在：' . $id, 404);
        }
        $upd = [];
        if (array_key_exists('status', $body)) {
            $upd['status'] = sysapi_bool($body['status']) ? 1 : 0;
        }
        if (array_key_exists('role', $body)) {
            $role = (string)$body['role'];
            if (!in_array($role, ['admin', 'user'], true)) {
                sysapi_fail('bad_request', 'role 只能是 admin 或 user');
            }
            $upd['role'] = $role;
        }
        if (array_key_exists('display_name', $body)) {
            $upd['display_name'] = mb_substr(trim((string)$body['display_name']), 0, 64);
        }
        if (array_key_exists('email', $body)) {
            $upd['email'] = mb_substr(trim((string)$body['email']), 0, 190);
        }
        // 口令不通过这个接口改：Agent 改口令的风险远大于收益
        // （改了就没人能登录，而且没法「撤销」）。要改请人来后台改。
        if (array_key_exists('password', $body) || array_key_exists('password_hash', $body)) {
            sysapi_fail('not_allowed', '这个接口不提供改口令。请让管理员在「用户」页重置，或用户本人走「忘记密码」。', 403);
        }
        if (!$upd) {
            sysapi_fail('bad_request', '没有可改的字段（支持 status / role / display_name / email）');
        }
        // 防呆：不许把最后一个管理员降级或停用，否则全站再没人能进后台
        $isAdminNow = (string)$u['role'] === 'admin' && (int)$u['status'] === 1;
        $demote = (isset($upd['role']) && $upd['role'] !== 'admin') || (isset($upd['status']) && $upd['status'] === 0);
        if ($isAdminNow && $demote) {
            $left = (int)val("SELECT COUNT(*) FROM " . tbl('users') . " WHERE role = 'admin' AND status = 1 AND id <> ?", [$id], 0);
            if ($left === 0) {
                sysapi_fail('last_admin', '这是最后一个可用的管理员，不能降级或停用（否则没人能再进后台）', 409);
            }
        }
        update_row('users', $id, $upd);
        syskey_audit($caps, 'user_write', 'id=' . $id . ' ' . implode(',', array_keys($upd)));
        json_out(['ok' => true, 'data' => ['id' => $id, 'changed' => array_keys($upd)]]);
    }

    /* ---------------- 审计日志（sys_read 可看） ---------------- */

    if ($path === '/v1/system/audit' && $method === 'GET') {
        sysapi_guard($caps, 'sys', 'read');
        $limit = sysapi_int($_GET['limit'] ?? null, 50, 1, 500);
        $offset = sysapi_int($_GET['offset'] ?? null, 0, 0);
        $action = trim((string)($_GET['action'] ?? ''));
        // 条件里显式写 a. 前缀：这条 SQL join 了 users，不前缀的话
        // 一旦将来 users 也加同名列，就成了「列名不明确」的报错
        $where = '';
        $p = [];
        if ($action !== '') {
            $where = ' WHERE a.action LIKE ?';
            $p[] = '%' . $action . '%';
        }
        $total = (int)val('SELECT COUNT(*) FROM ' . tbl('audit_log') . ' a' . $where, $p, 0);
        $rows = all('SELECT a.*, u.username FROM ' . tbl('audit_log') . ' a
                     LEFT JOIN ' . tbl('users') . ' u ON u.id = a.user_id'
                     . $where
                     . ' ORDER BY a.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $p);
        json_out(['ok' => true, 'data' => ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'items' => $rows]]);
    }

    sysapi_fail('not_found', '接口不存在：' . $path, 404);
}
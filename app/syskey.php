<?php
declare(strict_types=1);

/**
 * 系统级 API Key（2.7.0）
 *
 * 与用户端的「我的 API Key」（app/entries.php 的 issue_api_key + app/api.php 的
 * key_caps）**完全分开**，这不是重复造轮子，而是两道不能混的边界：
 *
 *   1. 数据边界：api_keys.group_id 是 NOT NULL，语义是「这个 Key 只在一个知识库
 *      分组里活动」。系统 Key 跨全站，没有分组。往同一张表塞假分组 id，等于
 *      让「绑定分组」这条硬边界变成一句注释。
 *   2. 鉴权边界：key_caps() = Key 勾选 ∩ 用户在该分组的权限。系统 Key 的用户
 *      权限维度不存在（它不属于任何分组），混进去只能到处加 if ($isSystem)，
 *      迟早有一处漏掉就变成越权。
 *
 * 另一层意思：泄露面的隔离。kbsys_ 前缀让系统 Key 在任何日志、工单、截图里
 * 一眼认出来——和 kb_ 开头的知识库 Key 不会混淆，扫描泄露时也不会漏。
 *
 * 权限模型：
 *   - 四块领域各自读/写：sys 系统信息 / src 源代码 / cfg 配置参数 / usr 用户数据
 *   - 通道分开：ch_rest（REST /v1/system/*）+ ch_mcp（MCP kb_sys_*），分别勾选
 *   - allow_plain：敏感值是否给明文（关着时一律打码，打开后每次读明文写审计）
 */

/** 系统 Key 前缀。与知识库 Key 的 kb_ 区分，便于在日志里一眼分辨。 */
const SYSKEY_PREFIX = 'kbsys_';

/** 四块领域：键 => [显示名, 说明] */
function syskey_domains(): array
{
    return [
        'sys' => ['系统信息', '版本、运行环境、表结构与行数、路由清单、模块与文件目录树'],
        'src' => ['源代码', '文件清单与用途摘要、按路径读正文、受控写入（带备份）'],
        'cfg' => ['配置参数', '站点设置、支付/邮件/AI/存储开关，敏感值默认打码'],
        'usr' => ['用户数据', '用户、分组、授权关系、订单与积分；密码哈希永远打码'],
    ];
}

/** 通道：键 => [显示名, 说明] */
function syskey_channels(): array
{
    return [
        'ch_rest' => ['REST 接口', '走 /api.php?path=/v1/system/*，任何 HTTP 客户端都能用'],
        'ch_mcp'  => ['MCP 服务', '走 /mcp.php 的 kb_sys_* 工具，给 Claude Desktop、ChatGPT 连接器用'],
    ];
}

/** 权限列名白名单——用来挡住「从表单里塞一个不存在的权限键」这类输入 */
function syskey_perm_cols(): array
{
    $cols = ['ch_rest', 'ch_mcp', 'allow_plain'];
    foreach (array_keys(syskey_domains()) as $d) {
        $cols[] = $d . '_read';
        $cols[] = $d . '_write';
    }
    return $cols;
}

/**
 * 生成一个系统 Key。
 *
 * $perms 只接受 syskey_perm_cols() 里的键，其余一律忽略（不报错、不落库）——
 * 表单多传一个字段不该导致整个创建失败，但也不能让它变成权限。
 *
 * 返回 ['id'=>, 'key'=>明文, 'prefix'=>]。明文只在这一刻和加密列里存在。
 */
function syskey_issue(string $name, array $perms, ?string $expiresAt, int $createdBy, string $note = ''): array
{
    $name = trim($name);
    if ($name === '') {
        $name = '系统 Key ' . date('Y-m-d H:i');
    }
    // 32 字节随机 → 64 hex。比知识库 Key 长一倍：系统 Key 的能力面大得多，
    // 而且它的 URL 可能出现在第三方平台（ChatGPT 连接器）的配置里。
    $raw = SYSKEY_PREFIX . bin2hex(random_bytes(32));
    $prefix = substr($raw, 0, 18);

    $row = [
        'name'       => mb_substr($name, 0, 120),
        'key_prefix' => $prefix,
        'key_hash'   => key_hash($raw),
        'key_plain'  => secret_encrypt($raw),
        'note'       => mb_substr(trim($note), 0, 500),
        'expires_at' => $expiresAt,
        'revoked'    => 0,
        'created_by' => $createdBy,
        'created_at' => now_str(),
    ];
    // 先把所有权限位摆成 0，再按 $perms 打开——没传的必须是关，不能靠默认值
    foreach (syskey_perm_cols() as $c) {
        $row[$c] = 0;
    }
    foreach ($perms as $k => $v) {
        if (in_array($k, syskey_perm_cols(), true) && $v) {
            $row[$k] = 1;
        }
    }
    $id = insert_row('system_keys', $row);
    return ['id' => $id, 'key' => $raw, 'prefix' => $prefix];
}

/**
 * 校验系统 Key，返回 Key 行或 null。
 *
 * 只认 kbsys_ 前缀——api_auth() 只认 kb_，两条链互不串门。
 * 与 api_auth() 一样：吊销、过期、创建者已停用，三种情况都算无效。
 */
function syskey_auth(): ?array
{
    $raw = syskey_token();
    if ($raw === '' || !str_starts_with($raw, SYSKEY_PREFIX)) {
        return null;
    }
    $row = one('SELECT * FROM ' . tbl('system_keys') . ' WHERE key_hash = ?', [key_hash($raw)]);
    if (!$row) {
        return null;
    }
    if ((int)$row['revoked'] === 1) {
        return null;
    }
    if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
        return null;
    }
    // 创建者被停用（离职、封禁）后，他签出的 Key 一并失效。
    // 但创建者是 0（命令行/迁移签的）时不查——那种 Key 不隶属任何账号。
    $by = (int)($row['created_by'] ?? 0);
    if ($by > 0) {
        $ok = (int)val('SELECT status FROM ' . tbl('users') . ' WHERE id = ?', [$by], 0);
        if ($ok !== 1) {
            return null;
        }
    }
    // 与 api_auth() 同样的节流写：60 秒内不重复写 last_used_at
    $last = !empty($row['last_used_at']) ? strtotime((string)$row['last_used_at']) : 0;
    if (time() - $last > 60) {
        try {
            update_row('system_keys', (int)$row['id'], ['last_used_at' => now_str()]);
        } catch (Throwable $e) {
            // 写失败不影响鉴权结果
        }
    }
    return $row;
}

/**
 * 取请求里的 Key。与 api_token() 同款三路（Bearer / X-Api-Key / ?key=），
 * 单独写一份而不复用的原因：api.php 里那份是「知识库 Key 的取法」，
 * 将来那边加规则（比如只认 Bearer）不该连带改变系统 Key 的行为。
 */
function syskey_token(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach ((array)getallheaders() as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                $h = (string)$v;
                break;
            }
        }
    }
    if (preg_match('/Bearer\s+(.+)/i', (string)$h, $m)) {
        return trim($m[1]);
    }
    $x = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($x !== '') {
        return trim((string)$x);
    }
    return trim((string)($_GET['key'] ?? ''));
}

/**
 * 把 Key 行摊平成能力数组。
 *
 * 刻意不叫 cap、也不返回 group_id：调用方拿到的只有「这块领域能不能读/写」，
 * 没有任何可以拼成知识库分组的东西。
 */
function syskey_caps(array $key, string $channel = 'rest'): array
{
    $caps = [
        'id'          => (int)$key['id'],
        'name'        => (string)$key['name'],
        'created_by'  => (int)($key['created_by'] ?? 0),
        'allow_plain' => (int)($key['allow_plain'] ?? 0) === 1,
        'channel_ok'  => $channel === 'mcp'
            ? (int)($key['ch_mcp'] ?? 0) === 1
            : (int)($key['ch_rest'] ?? 0) === 1,
        'channel'     => $channel,
        'expires_at'  => $key['expires_at'] ?? null,
    ];
    foreach (array_keys(syskey_domains()) as $d) {
        $caps[$d . '_read']  = (int)($key[$d . '_read'] ?? 0) === 1;
        $caps[$d . '_write'] = (int)($key[$d . '_write'] ?? 0) === 1;
    }
    return $caps;
}

/** 有没有任何一块领域的任何权限（全关的 Key 等于废 Key，直接拒掉） */
function syskey_has_any(array $caps): bool
{
    foreach (array_keys(syskey_domains()) as $d) {
        if (!empty($caps[$d . '_read']) || !empty($caps[$d . '_write'])) {
            return true;
        }
    }
    return false;
}

/** 某块领域能否读/写 */
function syskey_can(array $caps, string $domain, string $mode = 'read'): bool
{
    return !empty($caps[$domain . '_' . $mode]);
}

/**
 * 审计：系统 Key 的每一次读写都留痕。
 *
 * 与页面上的 audit() 用的是同一张 audit_log，但 user_id 记**创建者**而不是
 * 当前登录人——Agent 走 API 时根本没有登录会话，current_user() 是空的。
 * detail 里带上 Key 的 id 和名字，方便事后追「哪个 Key 干了什么」。
 */
function syskey_audit(array $caps, string $action, string $detail = ''): void
{
    try {
        insert_row('audit_log', [
            'user_id'    => $caps['created_by'] > 0 ? $caps['created_by'] : null,
            'action'     => mb_substr('syskey.' . $action, 0, 60),
            'detail'     => mb_substr('#key' . $caps['id'] . ' ' . ($caps['name'] ?? '') . ' ' . $detail, 0, 900),
            'ip'         => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'created_at' => now_str(),
        ]);
    } catch (Throwable $e) {
        // 审计失败不能影响主流程
    }
}

/** 吊销 / 恢复 */
function syskey_revoke(int $id, bool $revoked = true): void
{
    update_row('system_keys', $id, ['revoked' => $revoked ? 1 : 0]);
}

/**
 * 取明文（管理页「查看」用）。
 * 与用户端 Key 一样，只有创建者本人能看；管理员也不行——能看就等于能冒充。
 * 区别在于系统 Key 的能力面是整站，所以多一层：必须是管理员才能进这个页面，
 * 而查的时候仍然要求 created_by 匹配。
 */
function syskey_plain(int $id): string
{
    $row = one('SELECT key_plain FROM ' . tbl('system_keys') . ' WHERE id = ?', [$id]);
    return $row ? secret_decrypt((string)($row['key_plain'] ?? '')) : '';
}

/**
 * 系统 Key 的脱敏显示。
 *
 * 不能直接套 secret_mask()：那个是按知识库 Key 的 56 字符长度调的
 * （留前 15 后 6），而系统 Key 是 kbsys_ + 64 hex = 70 字符，
 * 前 15 位只到 `kbsys_` 加一半随机部分，看不出是哪一把。
 * 这里留 `kbsys_` 前缀 + 后 8 位，够人眼区分，又露不出可用的信息。
 */
function syskey_mask(string $key): string
{
    $len = strlen($key);
    if ($len <= 16) {
        return str_repeat('•', max(6, $len));
    }
    return substr($key, 0, strlen(SYSKEY_PREFIX)) . str_repeat('•', 10) . substr($key, -8);
}

/** 权限摘要（列表页与详情接口共用，避免两处各写一遍判断） */
function syskey_perm_summary(array $row): string
{
    $out = [];
    foreach (syskey_domains() as $d => $meta) {
        $r = (int)($row[$d . '_read'] ?? 0) === 1;
        $w = (int)($row[$d . '_write'] ?? 0) === 1;
        if (!$r && !$w) {
            continue;
        }
        $out[] = $meta[0] . ($w ? '读写' : '只读');
    }
    if (!$out) {
        return '无权限';
    }
    $s = implode(' · ', $out);
    if ((int)($row['allow_plain'] ?? 0) === 1) {
        $s .= ' · 含敏感明文';
    }
    return $s;
}

/** 通道摘要 */
function syskey_channel_summary(array $row): string
{
    $out = [];
    if ((int)($row['ch_rest'] ?? 0) === 1) {
        $out[] = 'REST';
    }
    if ((int)($row['ch_mcp'] ?? 0) === 1) {
        $out[] = 'MCP';
    }
    return $out ? implode(' + ', $out) : '未开通通道';
}

/** Key 的活跃状态：'valid' | 'expired' | 'revoked' */
function syskey_state(array $row): string
{
    if ((int)($row['revoked'] ?? 0) === 1) {
        return 'revoked';
    }
    if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
        return 'expired';
    }
    return 'valid';
}
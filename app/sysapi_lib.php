<?php
declare(strict_types=1);

/**
 * 系统级 Key 的**共用工具**（2.7.0）：鉴权口径之外的请求解析、权限守卫、失败输出。
 *
 * 为什么单独成文件：这些函数被两个入口同时用到——
 *   api.php → app/sysapi.php（REST 路由，/v1/system/*）
 *   mcp.php → app/mcp_sys.php（MCP 工具，kb_sys_*）
 * 早先它们只写在 sysapi.php 里，而 sysapi.php 只在 api.php 加载，
 * 于是 MCP 通道一调 kb_sys_config 就 `Call to undefined function sysapi_bool()`
 * —— 一个 500，报的却是「函数不存在」，看不出是加载顺序问题。
 *
 * 这里只放**无副作用**的纯工具，不放路由分发。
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


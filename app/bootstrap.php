<?php
declare(strict_types=1);

/**
 * 引导文件：加载配置、数据库、工具函数与会话。
 */

define('BASE_PATH', dirname(__DIR__));
define('APP_START', microtime(true));

$verFile = BASE_PATH . '/version.json';
$verData = is_file($verFile) ? json_decode((string)file_get_contents($verFile), true) : [];
define('APP_VERSION', $verData['version'] ?? '0.0.0');

require BASE_PATH . '/app/db.php';
require BASE_PATH . '/app/text.php';
require BASE_PATH . '/app/entries.php';
require BASE_PATH . '/app/sheets.php';
// 向量语义检索（3.1.0）：search.php 与 entries.php 都会调用，加载顺序要在它们之前
// （函数体里的调用是运行时解析，位置本可放在 search.php 后；放在这里是为了
//  upgrade/install 路径也一定加载得到，避免「保存条目时调 reindex_entry 找不到 vec」）
require BASE_PATH . '/app/vector.php';
require BASE_PATH . '/app/secret.php';
require BASE_PATH . '/app/smtp.php';
require BASE_PATH . '/app/resend.php';
require BASE_PATH . '/app/mail.php';
require BASE_PATH . '/app/upsert.php';
require BASE_PATH . '/app/importer.php';
require BASE_PATH . '/app/auth.php';
require BASE_PATH . '/app/identity.php';
require BASE_PATH . '/app/register.php';
require BASE_PATH . '/app/perm.php';
// 库 / 组 / 列 三级树 + 宪章（3.0.0）：必须在 perm.php 之后（tree_path_repair 会 perm_flush）
require BASE_PATH . '/app/tree.php';
// API Key 的分组能力判定（2.8.2 多选分组 + 3.0.0 节点级授权）：网页后台与 Agent 接口共用
require BASE_PATH . '/app/apikey.php';
// 分组复制 / 迁移（2.8.2）：成套搬运 entries/索引/版本/关联/附件/视频
require BASE_PATH . '/app/gtransfer.php';
require BASE_PATH . '/app/search.php';
require BASE_PATH . '/app/storage.php';
require BASE_PATH . '/app/files.php';
// 外链视频（2.8.2）：白名单解析 + 只由 provider/video_id 拼 iframe 地址
require BASE_PATH . '/app/video.php';
// 文档预览（2.8.0）：从附件里解出正文给人看，依赖 ZipArchive + SimpleXML
require BASE_PATH . '/app/preview.php';
require BASE_PATH . '/app/ai/gateway.php';
require BASE_PATH . '/app/ai/billing.php';
require BASE_PATH . '/app/ai/service.php';
require BASE_PATH . '/app/ai/gate.php';
require BASE_PATH . '/app/ai/tools.php';
require BASE_PATH . '/app/ai/agent.php';
require BASE_PATH . '/app/pay/gateway.php';
require BASE_PATH . '/app/pay/epay.php';
require BASE_PATH . '/app/pay/orders.php';
require BASE_PATH . '/app/pay/ledger.php';
require BASE_PATH . '/app/site.php';
require BASE_PATH . '/app/github_link.php';
require BASE_PATH . '/app/authbg.php';
require BASE_PATH . '/app/ui.php';
require BASE_PATH . '/app/nav.php';
// 系统级 Key（2.7.0）：与用户端知识库 Key 完全分开的一套
require BASE_PATH . '/app/syskey.php';
require BASE_PATH . '/app/sysinfo.php';
// install.php 在引导之前就要用这些部署文案，所以这里用 require_once 防止重复声明
require_once BASE_PATH . '/app/deploy.php';

date_default_timezone_set(cfg()['app']['timezone'] ?? 'Asia/Shanghai');

mb_internal_encoding('UTF-8');

if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    $sn = cfg()['security']['session_name'] ?? 'kbsid';
    session_name($sn);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

/**
 * 基础安全响应头。放在会话之后、任何输出之前。
 * CSP 不在这里加：页面里有大量内联脚本与 style，硬上会把界面弄坏。
 * HSTS 交给 Web 服务器（nginx/Apache）配，避免在纯 HTTP 环境里把自己锁死。
 */
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

/* ---------------- 基础助手 ---------------- */

/**
 * 站点名称（2.4.0 起统一走 site_info()，后台「网站基础信息」可改）。
 * 保留这个函数名是因为 20+ 处调用点、以及外部接口都用它。
 */
function app_name(): string
{
    return (string)site_info('name');
}

/** 站点根路径，例如 /kb 或 '' */
function base_path(): string
{
    static $b = null;
    if ($b !== null) {
        return $b;
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    $b = ($dir === '/' || $dir === '.') ? '' : $dir;
    return $b;
}

function base_url(): string
{
    $cfgUrl = trim((string)(cfg()['app']['url'] ?? ''));
    if ($cfgUrl !== '') {
        return rtrim($cfgUrl, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https://' : 'http://') . $host . base_path();
}

/** 站内路由链接 */
function u(string $route = '', array $params = []): string
{
    $url = base_path() . '/index.php';
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    if ($route !== '') {
        $params = ['r' => $route] + $params;
    }
    return $params ? $url . '?' . http_build_query($params) : $url;
}

function asset(string $path): string
{
    return base_path() . '/assets/' . ltrim($path, '/');
}

/** 静态资源版本号：带上文件修改时间，改了样式就自动失效，不用手动清缓存 */
function asset_ver(string $path): string
{
    $file = BASE_PATH . '/assets/' . ltrim($path, '/');
    $mtime = @filemtime($file) ?: 0;
    return APP_VERSION . '-' . $mtime;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function back(string $fallback = ''): void
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    redirect($ref !== '' ? $ref : ($fallback ?: u()));
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || $t === '' || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        http_response_code(419);
        exit('会话已过期，请返回重新提交。');
    }
}

function flash(?string $msg = null, string $type = 'ok')
{
    if ($msg !== null) {
        $_SESSION['flash'] = ['m' => $msg, 't' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function post(string $k, $d = ''): string
{
    $v = $_POST[$k] ?? $d;
    return is_string($v) ? trim($v) : (string)$d;
}

function get_q(string $k, string $d = ''): string
{
    $v = $_GET[$k] ?? $d;
    return is_string($v) ? trim($v) : $d;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    /*
     * JSON_INVALID_UTF8_SUBSTITUTE（PHP 7.2+）把非法字节换成 U+FFFD，
     * 避免整个响应变成空串。
     *
     * 为什么需要：json_encode() 遇到非法 UTF-8 会**失败并返回 false**，
     * 而 `echo false` 输出的是空字符串 —— 客户端看到「HTTP 200 但 body 为空」，
     * 完全看不出是编码问题。2.7.0 做系统 Key 时踩过：某个文件头注释的汉字被
     * 截在半个字符上，整个 /v1/system/tree 响应变空，排查绕了很久。
     */
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $out = json_encode($data, $flags);
    if ($out === false) {
        // 兜底：连替换都失败时给一个能看懂的 JSON，而不是空响应
        $out = json_encode([
            'ok' => false,
            'error' => ['code' => 'encode_error', 'message' => '响应编码失败：' . json_last_error_msg()],
        ], JSON_UNESCAPED_UNICODE);
    }
    echo $out;
    exit;
}

/** 渲染视图（含布局） */
function view(string $name, array $vars = [], bool $withLayout = true): void
{
    $file = BASE_PATH . '/app/views/' . $name . '.php';
    if (!is_file($file)) {
        http_response_code(500);
        exit('视图缺失：' . e($name));
    }
    extract($vars, EXTR_SKIP);
    if (!$withLayout) {
        require $file;
        return;
    }
    $content = (function () use ($file, $vars) {
        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        return ob_get_clean();
    })();
    require BASE_PATH . '/app/views/layout.php';
}

function page_title(string $t = ''): string
{
    return $t === '' ? app_name() : $t . ' · ' . app_name();
}

/** 当前请求是否 POST */
function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

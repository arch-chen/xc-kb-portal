<?php
declare(strict_types=1);

/**
 * 系统级信息采集（2.7.0）
 *
 * 这一层只负责「把系统的事实整理成数据结构」，不做权限判断——
 * 谁能看什么由 app/sysapi.php / app/mcp.php 按 Key 的领域权限决定。
 * 分开的理由：同一份数据要给 REST 和 MCP 两个通道用，判定逻辑必须只有一份。
 *
 * 全部只读，唯一的写入口是 sysinfo_file_write() / sysinfo_file_delete()，
 * 它们的沙箱规则写在函数头上。
 */

/** 永远不进文件清单、也永远不可写的目录/文件（相对站点根） */
function sysinfo_denylist(): array
{
    return [
        'config.php',          // 含数据库口令与 security.pepper，泄露就等于全站失守
        '.git',
        '.github',
        'storage',             // 运行时数据：sqlite 库、上传件、备份、临时文件
        'data',                // 真实问答 CSV（本仓库刻意不入库）
        'dist',                // 构建产物，几个 MB，对理解架构无价值
        '_test',               // 测试站副本与测试脚本
        'node_modules',
        'vendor',
        '.idea',
        '.vscode',
    ];
}

/** 可写文件的扩展名白名单。刻意不含 .htaccess / .user.ini 之外的点文件，也不含可执行脚本。 */
function sysinfo_write_ext(): array
{
    return ['php', 'js', 'css', 'html', 'htm', 'md', 'txt', 'json', 'xml', 'ini', 'conf', 'sql', 'yml', 'yaml', 'example'];
}

/** 单文件写入上限（字节）。整站源码里最大的文件也就 100KB 量级。 */
const SYSINFO_WRITE_MAX = 524288;

/* ============================ 系统信息 ============================ */

/** 版本与运行环境 */
function sysinfo_env(): array
{
    $pdo = db();
    $driver = db_driver();
    $dbVer = '';
    try {
        $dbVer = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    } catch (Throwable $e) {
    }
    $ext = [];
    foreach (['pdo_sqlite', 'pdo_mysql', 'sqlite3', 'openssl', 'mbstring', 'curl', 'gd', 'zip', 'fileinfo'] as $e) {
        $ext[$e] = extension_loaded($e);
    }
    $dbSize = 0;
    if ($driver === 'sqlite') {
        $p = (string)(cfg()['db']['sqlite_path'] ?? '');
        if ($p !== '' && is_file($p)) {
            $dbSize = (int)filesize($p);
        }
    }
    return [
        'app' => [
            'name'      => app_name(),
            'version'   => APP_VERSION,
            'base_url'  => base_url(),
            'installed' => true,
            'php'       => PHP_VERSION,
            'sapi'      => PHP_SAPI,
            'os'        => PHP_OS_FAMILY,
            'server'    => (string)($_SERVER['SERVER_SOFTWARE'] ?? ''),
            'timezone'  => date_default_timezone_get(),
            'now'       => now_str(),
        ],
        'db' => [
            'driver'     => $driver,
            'prefix'     => db_prefix(),
            'server_ver' => $dbVer,
            'size_bytes' => $dbSize,
            'wal'        => $driver === 'sqlite' && is_file((string)(cfg()['db']['sqlite_path'] ?? '') . '-wal'),
        ],
        'php' => [
            'extensions' => $ext,
            'memory_limit' => (string)ini_get('memory_limit'),
            'max_execution_time' => (int)ini_get('max_execution_time'),
            'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
            'post_max_size' => (string)ini_get('post_max_size'),
        ],
        'features' => [
            'mcp_enabled'     => mcp_enabled(),
            'ai_enabled'      => function_exists('ai_on') ? ai_on() : null,
            'pay_enabled'     => setting_get('pay_enabled', '0') === '1',
            'resend_enabled'  => function_exists('resend_on') ? (bool)resend_on() : null,
            'upgrade_channel' => (string)setting_get('gh_repo', ''),
        ],
    ];
}

/** 表清单（含列定义与行数）。列定义直接取自驱动，不硬编码，改表后自动同步。 */
function sysinfo_schema(bool $withCounts = true): array
{
    $pdo = db();
    $my = db_driver() === 'mysql';
    $prefix = db_prefix();
    $names = [];
    if ($my) {
        $st = $pdo->query('SHOW TABLES');
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            $names[] = (string)$r[0];
        }
    } else {
        $st = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
            $names[] = (string)$r[0];
        }
    }
    sort($names);

    $out = [];
    foreach ($names as $full) {
        $short = $prefix !== '' && str_starts_with($full, $prefix) ? substr($full, strlen($prefix)) : $full;
        $cols = [];
        if ($my) {
            $st = $pdo->prepare('SHOW COLUMNS FROM `' . str_replace('`', '', $full) . '`');
            $st->execute();
            foreach ($st->fetchAll() as $c) {
                $cols[] = [
                    'name' => (string)$c['Field'],
                    'type' => (string)$c['Type'],
                    'null' => strtoupper((string)$c['Null']) === 'YES',
                    'key'  => (string)$c['Key'],
                    'default' => $c['Default'],
                ];
            }
        } else {
            $st = $pdo->query('PRAGMA table_info(' . '"' . str_replace('"', '""', $full) . '")');
            foreach ($st->fetchAll() as $c) {
                $cols[] = [
                    'name' => (string)$c['name'],
                    'type' => (string)$c['type'],
                    'null' => (int)$c['notnull'] === 0,
                    'key'  => (int)$c['pk'] === 1 ? 'PRI' : '',
                    'default' => $c['dflt_value'],
                ];
            }
        }
        $rows = null;
        if ($withCounts) {
            try {
                $rows = (int)$pdo->query('SELECT COUNT(*) FROM ' . $full)->fetchColumn();
            } catch (Throwable $e) {
                $rows = null;
            }
        }
        $out[] = [
            'table'   => $short,
            'name'    => $full,
            'purpose' => sysinfo_table_purpose($short),
            'rows'    => $rows,
            'columns' => $cols,
        ];
    }
    return $out;
}

/** 表的用途说明。写死的注释表，未知表返回空串而不是瞎猜。 */
function sysinfo_table_purpose(string $t): string
{
    static $m = [
        'users'        => '账号：用户名、bcrypt 口令哈希、角色（admin/user）、状态',
        'groups'       => '知识库分组：owner_id=0 为全站共享，>0 为个人私有',
        'group_user'   => '授权关系：谁能读/写哪个分组',
        'entries'      => '知识条目：kind=qa 问答 / doc 文档，带 qfp/afp 指纹做幂等',
        'entry_versions' => '条目历史版本',
        'entry_grams'  => '中文检索的二字组倒排索引',
        'doc_links'    => '文档与问答的关联表',
        'api_keys'     => '用户端知识库 API Key（与 system_keys 无关）',
        'system_keys'  => '系统级 API Key（2.7.0），按领域授权',
        'settings'     => '全站键值配置（k/v）',
        'throttle'     => '登录失败限速桶',
        'email_codes'  => '邮箱验证码',
        'mail_log'     => '发信记录',
        'audit_log'    => '审计日志：谁在什么时候做了什么',
        'storage_providers' => '文件存储平台（本地磁盘 / 七牛 / S3 等）',
        'attachments'  => '附件元信息',
        'attachment_replicas' => '附件在各平台的副本',
        'storage_jobs' => '存储同步任务',
        'ai_models'    => 'AI 模型配置（含 api_key，读时必须打码）',
        'ai_plans'     => '积分包 / 月付套餐',
        'user_plans'   => '用户已购套餐',
        'credit_wallets' => '积分钱包余额',
        'credit_logs'  => '积分流水',
        'ai_calls'     => 'AI 调用记录与扣费',
        'ai_tasks'     => '异步 AI 任务',
        'ai_agent_runs' => 'AI 工作台会话',
        'ai_agent_msgs' => 'AI 工作台消息',
        'redeem_codes' => '兑换码',
        'redeem_logs'  => '兑换记录',
        'ai_orders'    => '订单（含退款状态）',
        'pay_events'   => '支付回调原始事件',
    ];
    return $m[$t] ?? '';
}

/**
 * 路由清单。
 *
 * 从 index.php / app/api.php / app/mcp.php 里把路由表读出来，而不是维护一份
 * 手抄清单——手抄的那份必然有一天和代码不一致，而 Agent 拿它当事实用。
 * 解析失败时返回空数组并在 errors 里说明，不猜。
 */
function sysinfo_routes(): array
{
    $errors = [];
    $web = [];
    $p = BASE_PATH . '/index.php';
    $src = is_file($p) ? (string)file_get_contents($p) : '';
    if ($src === '') {
        $errors[] = 'index.php 读不到';
    } elseif (preg_match('/\$routes\s*=\s*\[(.*?)\];/s', $src, $m)) {
        // 'r' => 'ctrl_x'  或  'r'  => 'ctrl_x'
        if (preg_match_all("/'([^']*)'\s*=>\s*'([a-zA-Z0-9_]+)'/", $m[1], $mm, PREG_SET_ORDER)) {
            foreach ($mm as $x) {
                $route = $x[1] === '' ? '(首页)' : $x[1];
                $web[] = ['route' => $route, 'controller' => $x[2], 'url' => u($x[1])];
            }
        }
    } else {
        $errors[] = 'index.php 里没找到 $routes 数组';
    }

    $api = [];
    $p = BASE_PATH . '/app/api.php';
    $src = is_file($p) ? (string)file_get_contents($p) : '';
    if ($src === '') {
        $errors[] = 'app/api.php 读不到';
    } else {
        // $path === '/v1/me'   与   in_array($path, ['/v1/ai/chat', ...], true)
        $seen = [];
        if (preg_match_all("#\\\$path\s*===\s*'(/v1[^']*)'#", $src, $mm)) {
            foreach ($mm[1] as $x) {
                $seen[$x] = true;
            }
        }
        if (preg_match_all("#in_array\(\\\$path,\s*\[(.*?)\]\.*#s", $src, $mm)) {
            foreach ($mm as $blk) {
                if (preg_match_all("#'(/v1[^']*)'#", $blk[0], $m2)) {
                    foreach ($m2[1] as $x) {
                        $seen[$x] = true;
                    }
                }
            }
        }
        // /v1/entries/{id} 这类是 str_starts_with 或正则匹配的，单独标注
        foreach (array_keys($seen) as $x) {
            $api[] = ['path' => $x];
        }
        sort($api);
        if (!$api) {
            $errors[] = 'app/api.php 里没解析出 /v1 路由';
        }
    }

    $mcp = [];
    $p = BASE_PATH . '/app/mcp.php';
    $src = is_file($p) ? (string)file_get_contents($p) : '';
    if (preg_match_all("/'name'\s*=>\s*'([a-z_]+)'\s*,\s*\n\s*'title'\s*=>\s*'([^']*)'/", $src, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $x) {
            $mcp[] = ['name' => $x[1], 'title' => $x[2]];
        }
    }

    return ['web' => $web, 'api' => $api, 'mcp' => $mcp, 'errors' => $errors];
}

/**
 * 模块目录树（架构元信息 + 文件清单）。
 *
 * 只给元信息：路径、类型、大小、行数、从文件头注释里摘出的一句话用途。
 * **不返回正文**——正文要按路径单独取（/v1/system/file），这样 Agent 不会
 * 一口气拉走整站源码，也让每次读取都能单独审计。
 */
function sysinfo_tree(bool $withPurpose = true): array
{
    // 必须先正斜杠化：Windows 下 BASE_PATH 是 C:\...\site，而拼出来的 $abs
    // 在下面也被换成正斜杠，两边不同形就 str_replace 不到，返回的会是绝对路径。
    $root = rtrim(str_replace('\\', '/', BASE_PATH), '/');
    $deny = sysinfo_denylist();
    $nodes = [];

    $walk = function (string $dir) use (&$walk, &$nodes, $root, $deny, $withPurpose): void {
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        sort($items);
        foreach ($items as $it) {
            if ($it === '.' || $it === '..') {
                continue;
            }
            $abs = $dir . '/' . $it;
            $rel = ltrim(str_replace($root, '', str_replace('\\', '/', $abs)), '/');
            if (in_array($it, $deny, true) || in_array($rel, $deny, true)) {
                continue;
            }
            if (is_dir($abs)) {
                $nodes[] = ['path' => $rel . '/', 'type' => 'dir'];
                $walk($abs);
            } else {
                $ext = strtolower(pathinfo($it, PATHINFO_EXTENSION));
                $size = (int)@filesize($abs);
                $lineCount = null;
                $purpose = '';
                // 只对源码类文件数行数、摘注释；二进制和大文件跳过
                if (in_array($ext, ['php', 'js', 'css', 'html', 'htm', 'md', 'json', 'txt', 'sql', 'yml', 'yaml', 'ini', 'conf'], true)
                    && $size > 0 && $size < 2097152) {
                    $txt = (string)@file_get_contents($abs);
                    if ($txt !== '') {
                        $lineCount = substr_count($txt, "\n") + 1;
                        if ($withPurpose) {
                            $purpose = sysinfo_purpose_of($txt, $it);
                        }
                    }
                }
                $nodes[] = [
                    'path'    => $rel,
                    'type'    => 'file',
                    'ext'     => $ext,
                    'size'    => $size,
                    'lines'   => $lineCount,
                    'purpose' => $purpose,
                ];
            }
        }
    };
    $walk($root);

    return $nodes;
}

/**
 * 从一个文件的内容里摘出「这个文件是干什么的」。
 *
 * 优先用文件头的 docblock（本项目每个文件都写了），其次 Markdown 的一级标题、
 * HTML 的 <title>，都没有就返回文件名。刻意不调用大模型、不猜——
 * 猜错比留空更糟，Agent 会当真。
 *
 * **所有返回值都过一遍 sysinfo_utf8_cut()**：截断多字节字符会产生非法 UTF-8，
 * 而 json_encode() 遇到非法字节会返回 false（不是抛异常），
 * 整个响应变成空字符串。排查时看到的是「接口 200 但 body 空」，
 * 离真因（某个文件头注释被切在半个汉字上）非常远。
 */
function sysinfo_purpose_of(string $txt, string $filename = ''): string
{
    $head = substr($txt, 0, 4000);

    // 1) docblock（跳过 @var / @noinspection 这类注解行）
    if (preg_match('#/\*\*(.*?)\*/#s', $head, $m)) {
        $lines = preg_split('/\r\n|\r|\n/', (string)$m[1]) ?: [];
        foreach ($lines as $ln) {
            $ln = trim(ltrim(trim($ln), '*'));
            if ($ln === '' || str_starts_with($ln, '@')) {
                continue;
            }
            // 去掉行尾句号，压成一行
            return sysinfo_utf8_cut(rtrim($ln, "。.；;，,"), 120);
        }
    }
    // 2) 单行块注释 /* ... */
    if (preg_match('#/\*\s*(.+?)\s*\*/#s', $head, $m)) {
        $one = trim(preg_replace('/\s+/', ' ', (string)$m[1]) ?? '');
        if ($one !== '' && !str_starts_with($one, '@')) {
            return sysinfo_utf8_cut($one, 120);
        }
    }
    // 3) Markdown 的一级标题（README / DEPLOY 这类文档没有 docblock）
    if (preg_match('/^\s*#\s+(.+)$/m', $head, $m)) {
        $one = trim((string)$m[1]);
        if ($one !== '') {
            return sysinfo_utf8_cut($one, 120);
        }
    }
    // 4) HTML 的 title
    if (preg_match('#<title>(.*?)</title>#is', $head, $m)) {
        return sysinfo_utf8_cut(trim((string)$m[1]), 120);
    }
    return $filename;
}

/**
 * 按「字符」截断并保证结果是合法 UTF-8。
 *
 * 不能直接用 mb_substr：源文件里混着非法字节时（老文件、GBK 遗留），
 * mb_substr 会按错误的边界切，切出来的仍是非法 UTF-8。
 * 这里切完再验一次，不合法就逐字节回退到最近的合法前缀。
 */
function sysinfo_utf8_cut(string $s, int $maxChars): string
{
    if ($s === '') {
        return '';
    }
    // 先把源串本身洗干净：非法的部分按替换字符处理，避免污染下游
    if (!mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
    $out = mb_substr($s, 0, $maxChars, 'UTF-8');
    while ($out !== '' && !mb_check_encoding($out, 'UTF-8')) {
        $out = substr($out, 0, -1);
    }
    return $out;
}

/* ============================ 配置参数 ============================ */

/**
 * 敏感值判定：键名里出现这些词就打码。
 *
 * 用「键名包含」而不是逐项列举，是因为新增配置项时没人记得回来加一行，
 * 而漏掉的那一项就是明文泄露。宁可能打码的打了码（Agent 需要时可以用
 * allow_plain 的 Key 单独取），也不能出现「新加了个 secret 却没进名单」。
 */
function sysinfo_is_secret_key(string $k): bool
{
    $k = strtolower($k);

    /*
     * 短键名必须精确匹配，不能靠「包含」。
     *
     * `sk` 是 Secret Key，但它是两个字母——'sk' 不包含 'secret'，
     * 也不等于 'password'，于是「包含式」清单判它为不敏感，
     * **对象存储的 Secret Key 会明文返回给 Agent**（2026-11-29 实测出来的漏洞）。
     *
     * 只收真正等价于「密钥」的短名。刻意**不含 `ak`**：AccessKey ID 是公开标识
     * （七牛/阿里云都允许它出现在客户端），而 Agent 判断「这几个桶是不是同一个账号」
     * 需要它；打码了反而看不出归属。`bucket` / `domain` / `endpoint` / `account`
     * 同理——它们是**必须能读到的配置值**，不是秘密。
     */
    if (in_array($k, ['sk', 'pwd', 'pw', 'pass'], true)) {
        return true;
    }

    foreach ([
        'secret', 'password', 'passwd', 'pwd', 'token', 'apikey', 'api_key',
        'pepper', 'private', 'credential', 'access_key', 'accesskey',
        'secretkey', 'secret_key', 'signkey', 'sign_key', 'appkey', 'app_key',
        'merchant_key', 'pay_key', 'smtp_pass', 'auth_key',
    ] as $needle) {
        if (str_contains($k, $needle)) {
            return true;
        }
    }
    return false;
}

/**
 * 打码。长度很短的值（<=4）全打码——露出前 3 后 4 就等于给出全部。
 * 与 secret_mask() 的区别：那个专用于 kb_ 格式的 Key，这个用于任意配置值。
 *
 * 本系统密文（`g1:` 开头）走**全遮挡**分支：g1: 是固定前缀，保留前 4 位
 * 等于每次都把 `g1:` 送给调用方。这算不上泄密，但会让打码结果看上去
 * 像「一个以 g1: 开头的可用密钥」，agent 会误以为拿到的就是密钥本身
 * （实测 2026-11-29：打码值是 `g1:3••••••Fw==`，很像能用的串）。
 * 密文不应暴露任何结构，给 6 个点即可。
 */
function sysinfo_mask(string $v): string
{
    $len = mb_strlen($v, 'UTF-8');
    if ($len === 0) {
        return '';
    }
    if ($len <= 8 || str_starts_with($v, SECRET_BLOB_PREFIX)) {
        return str_repeat('•', 6);
    }
    return mb_substr($v, 0, 4, 'UTF-8') . str_repeat('•', 6) . mb_substr($v, -4, 4, 'UTF-8');
}

/**
 * 把「库里存的值」还原成「人能用的值」：是密文就解密，不是就原样返回。
 *
 * 为什么不能直接调 secret_decrypt()：它对非 `g1:` 开头的字符串**返回空串**
 * （不是原样返回）。配置表里大部分项是明文存的（site_name、pay_pid…），
 * 无条件解密会把它们全变成空串——那比不打码更糟，等于把配置抹了。
 *
 * 解密失败（换了 SECRET_KEY、库是别的站拷来的）也回退到原值，而不是空串：
 * 至少让人看见「这里有个值但解不开」，而不是以为它本来就是空的。
 */
function sysinfo_secret_plain(string $v): string
{
    if ($v === '' || !str_starts_with($v, SECRET_BLOB_PREFIX)) {
        return $v;
    }
    $out = secret_decrypt($v);
    return $out !== '' ? $out : $v;
}

/** 配置参数全集：settings + 各功能区的结构化配置。$plain=false 时敏感值打码。 */
function sysinfo_config(bool $plain = false): array
{
    $masked = [];
    $unmasked = [];

    // settings 表：先整表读出来，再逐项判定是否要打码。
    // 用一次数组遍历完成（早期写成两遍遍历、第二遍还引用了未定义的 $rows2，
    // 结果所有 settings 都回落到原值——打码形同不存在）。
    $settings = [];
    foreach (all('SELECT k, v FROM ' . tbl('settings') . ' ORDER BY k') as $r) {
        $k = (string)$r['k'];
        $v = (string)($r['v'] ?? '');
        if ($v !== '' && (sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value($v))) {
            if ($plain) {
                $unmasked[] = 'settings.' . $k;
                // 库里的密文不能直接交出去——那是不可用的乱码，不是「明文」
                $v = sysinfo_secret_plain($v);
            } else {
                $masked[] = 'settings.' . $k;
                $v = sysinfo_mask($v);
            }
        }
        $settings[$k] = $v;
    }

    // 支付
    $pay = [];
    foreach (['pay_enabled', 'pay_gateway', 'pay_api', 'pay_methods', 'pay_use_mapi', 'pay_title_prefix',
                 'pay_pid', 'pay_key', 'pay_mapi_gateway', 'pay_mapi_pid', 'pay_mapi_key'] as $k) {
        $v = setting_get($k, null);
        if ($v === null) {
            continue;
        }
        $v = (string)$v;
        if ($v !== '' && (sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value($v))) {
            if (!$plain) {
                $masked[] = $k;
                $v = sysinfo_mask($v);
            } else {
                $unmasked[] = $k;
                $v = sysinfo_secret_plain($v);
            }
        }
        $pay[$k] = $v;
    }

    /*
     * 邮件。
     *
     * 键名是 `mail_*`（见 app/mail.php 的 mail_conf()），**不是** `smtp_*`。
     * 之前这里列的是 smtp_host / smtp_pass 一整套，settings 里根本没有那些行，
     * `setting_get()` 全部返回 null 被 continue 掉 —— 于是 agent 问「邮件怎么配的」
     * 拿到的是一个空数组，看着像「没配过」，实际是读错了键。
     * 老版本若真的写过 smtp_*（install 早期遗留），一并读出来兼容。
     */
    $mail = [];
    $mailKeys = [
        'mail_enabled', 'mail_method', 'mail_host', 'mail_port', 'mail_secure', 'mail_user',
        'mail_pass', 'mail_api_key', 'mail_from', 'mail_from_name', 'mail_no_verify',
        'mail_verify_register', 'mail_welcome', 'mail_last_ok_at', 'mail_last_error', 'mail_last_error_at',
        // 兼容早期拼写
        'mail_transport', 'smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_secure',
        'smtp_from', 'smtp_from_name', 'smtp_timeout', 'resend_enabled', 'resend_api_key', 'resend_from',
    ];
    foreach ($mailKeys as $k) {
        $v = setting_get($k, null);
        if ($v === null) {
            continue;
        }
        $v = (string)$v;
        if ($v !== '' && (sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value($v))) {
            if (!$plain) {
                $masked[] = $k;
                $v = sysinfo_mask($v);
            } else {
                $unmasked[] = $k;
                $v = sysinfo_secret_plain($v);
            }
        }
        $mail[$k] = $v;
    }

    // AI 模型：api_key 一定打码（不只是键名判断——列名就叫 api_key，但走的是表）
    $models = [];
    try {
        $list = all('SELECT id, name, provider, model, base_url, api_key, owner_id, enabled, kind, price_in, price_out
                     FROM ' . tbl('ai_models') . ' ORDER BY id');
        foreach ($list as $m) {
            $ak = (string)($m['api_key'] ?? '');
            if ($ak !== '') {
                if (!$plain) {
                    $masked[] = 'ai_models#' . $m['id'] . '.api_key';
                    $ak = sysinfo_mask($ak);
                } else {
                    $unmasked[] = 'ai_models#' . $m['id'] . '.api_key';
                    $ak = sysinfo_secret_plain($ak);
                }
            }
            $models[] = [
                'id' => (int)$m['id'], 'name' => (string)$m['name'], 'provider' => (string)$m['provider'],
                'model' => (string)$m['model'], 'base_url' => (string)$m['base_url'],
                'api_key' => $ak, 'owner_id' => (int)$m['owner_id'], 'enabled' => (int)$m['enabled'],
                'kind' => (string)$m['kind'], 'price_in' => $m['price_in'], 'price_out' => $m['price_out'],
            ];
        }
    } catch (Throwable $e) {
    }

    /*
     * 存储平台：config 在库里是 **secret_encrypt(json)** —— 整个 JSON 被加密成
     * 一个 `g1:` 字符串（见 app/web.php 保存时的 secret_encrypt(json_encode(...))）。
     *
     * 这里踩过一个很隐蔽的坑：一开始直接 `json_decode($s['config'])`，
     * 而密文不是 JSON，json_decode 返回 null → `$conf = []` →
     * **AK / SK / Bucket / 绑定域名 / Endpoint 全部读不到**，而返回值里
     * 这些字段干脆不存在（不是空串，是"键都没有"），看着像"这个平台没配"。
     *
     * 更麻烦的是测试站当时的数据是脚本直接写的明文 JSON，所以测试一直是绿的。
     * 任何自测用例只要不按真实写入路径（secret_encrypt）造数据，
     * 这个 bug 就永远照不出来。
     *
     * 所以：必须走 provider_config()（它内部判断 g1: 前缀再解密），
     * 解不开时把原因写进 last_error 让 Agent 看得见，而不是安静给个空对象。
     */
    $storage = [];
    try {
        $list = all('SELECT id, name, driver, config, enabled, is_primary, sort, status, last_check_at, last_error
                     FROM ' . tbl('storage_providers') . ' ORDER BY sort, id');
        foreach ($list as $s) {
            $raw = (string)($s['config'] ?? '');
            $conf = provider_config($s);
            $decryptFailed = ($raw !== '' && !$conf);

            /*
             * 哪些字段是密钥，**问驱动自己**，不要在这里另立一套判定。
             *
             * `storage_driver_fields($driver)` 的第 4 个元素就是「是否加密保存」，
             * 后台编辑表单正是靠它决定要不要用 password 输入框、要不要回显。
             * 它就是这件事的唯一事实来源。
             *
             * 之前这里用的是 sysinfo_is_secret_key()（按键名包含关键词猜），
             * 结果 `sk` 因为是两个字母、不含任何关键词而被判为公开 →
             * **对象存储的 Secret Key 明文返回给 Agent**。
             * 同一件事写两套判定，漏一个就是安全事故；所以改成共用驱动声明，
             * 判定仍然保留 sysinfo_is_secret_key() 作为兜底（防自定义驱动没声明）。
             */
            $driverSecret = [];
            if (function_exists('storage_driver_fields')) {
                foreach (storage_driver_fields((string)$s['driver']) as $fk => $meta) {
                    if (!empty($meta[3])) {
                        $driverSecret[(string)$fk] = true;
                    }
                }
            }

            foreach ($conf as $ck => $cv) {
                $isSecret = isset($driverSecret[(string)$ck])
                    || sysinfo_is_secret_key((string)$ck)
                    || (is_string($cv) && sysinfo_is_secret_key_value($cv));
                if ($isSecret && is_string($cv) && $cv !== '') {
                    if (!$plain) {
                        $masked[] = 'storage#' . $s['id'] . '.' . $ck;
                        $conf[$ck] = sysinfo_mask($cv);
                    } else {
                        $unmasked[] = 'storage#' . $s['id'] . '.' . $ck;
                        $conf[$ck] = sysinfo_secret_plain($cv);
                    }
                }
            }

            $row = [
                'id' => (int)$s['id'], 'name' => (string)$s['name'], 'driver' => (string)$s['driver'],
                'config' => $conf, 'enabled' => (int)$s['enabled'], 'is_primary' => (int)$s['is_primary'],
                'sort' => (int)$s['sort'], 'status' => (string)$s['status'],
                'last_check_at' => (string)($s['last_check_at'] ?? ''), 'last_error' => (string)($s['last_error'] ?? ''),
            ];
            if ($decryptFailed) {
                // 明确区分「没配」和「配了但解不开」——后者是 SECRET_KEY 变了或库是别的站拷来的
                $row['config_error'] = str_starts_with($raw, SECRET_BLOB_PREFIX)
                    ? '配置已加密但用当前 SECRET_KEY 解不开（config.php 的 security.pepper 可能换过，或这个库来自另一个站点）'
                    : '配置不是合法的 JSON，也没有加密';
            }
            $storage[] = $row;
        }
    } catch (Throwable $e) {
    }

    // 站点身份
    $site = [];
    foreach (['name', 'subtitle', 'desc', 'footer', 'icp', 'icp_url', 'police', 'police_url', 'contact', 'announce', 'logo', 'favicon'] as $k) {
        $site[$k] = (string)site_info($k);
    }

    // AI 全局开关
    $ai = [
        'ai_enabled'      => (string)setting_get('ai_enabled', '1'),
        'ai_max_input'    => (string)setting_get('ai_max_input', '8000'),
        'agent_fetch_max_kb' => (string)setting_get('agent_fetch_max_kb', '3000'),
        'agent_fetch_ssl_verify' => (string)setting_get('agent_fetch_ssl_verify', '1'),
        'mcp_enabled'     => (string)setting_get('mcp_enabled', '1'),
    ];

    return [
        'settings' => $settings,
        'pay'      => $pay,
        'mail'     => $mail,
        'ai'       => $ai,
        'site'     => $site,
        'models'   => $models,
        'storage'  => $storage,
        // 审计用：哪些项是明文、哪些项被打码。Agent 拿到这两个清单才知道自己缺什么。
        'plain'    => $plain,
        'unmasked' => array_values(array_unique($unmasked)),
        'masked'   => array_values(array_unique($masked)),
    ];
}

/**
 * 值本身像不像密钥。
 *
 * settings 里有历史遗留项，键名不含 secret 但值是 `sk-...`、`whsec_...` 这类
 * 第三方密钥（用户把 Key 直接填进了某个不叫 key 的字段）。键名判断抓不到它们，
 * 所以再按值的前缀兜一层。
 */
function sysinfo_is_secret_key_value(string $v): bool
{
    if ($v === '' || strlen($v) < 16) {
        return false;
    }
    /*
     * 本系统自己的密文（secret_encrypt 产出 `g1:` + base64）。
     *
     * 这是判定敏感值**最可靠的一条规则**：凡是被加密存下来的，按定义就是秘密。
     * 靠键名关键词漏得厉害 —— 2026-11-29 实测出来的真实漏洞：
     * 邮件 SMTP 密码存在 `mail_pass`（不是清单里写的 `smtp_pass`），
     * 值本身又是 `g1:` 密文、不匹配下面任何已知前缀，于是判定为「不敏感」，
     * `mail_pass` 被**原样返回给系统 Key** —— 等于把 SMTP 密码明文交出去，
     * 而整个功能的核心承诺就是「敏感值默认打码」。
     *
     * 加这一条之后，「凡是加密存的」全部兜住，不必再指望关键词清单完备。
     */
    if (str_starts_with($v, SECRET_BLOB_PREFIX)) {
        return true;
    }
    foreach (['sk-', 'sk_', 'pk_', 'rk_', 'whsec_', 'ghp_', 'gho_', 'xoxb-', 'AKIA', 'AIza', 'kbsys_', 'kb_'] as $p) {
        if (str_starts_with($v, $p)) {
            return true;
        }
    }
    return false;
}

/* ============================ 用户数据 ============================ */

/**
 * 用户清单。**password_hash 永远打码**，不提供开关。
 *
 * 理由：bcrypt 哈希对「管理系统」这件事毫无用处——没有 Agent 需要靠它工作，
 * 但拿到它就能离线爆破。allow_plain 的语义是「给我能用的密钥明文」，
 * 密码哈希不属于这个范畴，所以即使开了 allow_plain 也只返回 `$2y$…` 掩码。
 */
function sysinfo_users(int $limit = 200, int $offset = 0, string $q = ''): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $where = '';
    $p = [];
    if ($q !== '') {
        // ESCAPE 见 text.php like_term()：不转义 % 时搜「50%」会列出全部用户
        $where = " WHERE username LIKE ? ESCAPE '\\' OR display_name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\'";
        $like = like_term($q);
        $p = [$like, $like, $like];
    }
    $total = (int)val('SELECT COUNT(*) FROM ' . tbl('users') . $where, $p, 0);
    $rows = all('SELECT id, username, display_name, email, email_verified_at, notify_mail, role, status,
                        created_at, last_login_at
                 FROM ' . tbl('users') . $where . ' ORDER BY id LIMIT ' . $limit . ' OFFSET ' . $offset, $p);
    // 只查 hash 是否为空（旧数据可能有空值），不返回内容
    $hint = [];
    foreach (all('SELECT id, password_hash FROM ' . tbl('users')) as $r) {
        $hint[(int)$r['id']] = [
            'algo' => str_starts_with((string)$r['password_hash'], '$2y$') ? 'bcrypt' : 'other',
            'set'  => (string)$r['password_hash'] !== '',
        ];
    }
    foreach ($rows as &$r) {
        // 打码串里刻意不带 `$2y$` 这个前缀：它等于告诉对方「这是 bcrypt」，
        // 而 bcrypt 的 cost 段（$2y$10$）能进一步缩小爆破空间。
        // 需要的只是「有没有设过口令」这个事实，算法信息在未打码的查询里另给。
        $r['password_hash'] = '（不可读）';
        $r['password_algo'] = $hint[(int)$r['id']]['algo'] ?? '';
        $r['password_set'] = $hint[(int)$r['id']]['set'] ?? false;
        $r['groups'] = (int)val('SELECT COUNT(*) FROM ' . tbl('group_user') . ' WHERE user_id = ?', [(int)$r['id']], 0);
    }
    unset($r);
    return ['total' => $total, 'limit' => $limit, 'offset' => $offset, 'items' => $rows];
}

/** 分组清单（含成员数与条目数） */
function sysinfo_groups(): array
{
    $rows = all('SELECT g.*, u.username AS owner_name FROM ' . tbl('groups') . ' g
                 LEFT JOIN ' . tbl('users') . ' u ON u.id = g.owner_id
                 ORDER BY g.sort, g.id');
    foreach ($rows as &$r) {
        $gid = (int)$r['id'];
        $r['kind'] = (int)$r['owner_id'] === 0 ? 'shared' : 'private';
        $r['members'] = (int)val('SELECT COUNT(*) FROM ' . tbl('group_user') . ' WHERE group_id = ?', [$gid], 0);
        $r['entries'] = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE group_id = ? AND status = 1', [$gid], 0);
    }
    unset($r);
    return $rows;
}

/** 用户 × 分组 授权矩阵 */
function sysinfo_grants(): array
{
    return all('SELECT gu.id, gu.group_id, gu.user_id, gu.can_read, gu.can_write,
                       u.username, g.name AS group_name
                FROM ' . tbl('group_user') . ' gu
                LEFT JOIN ' . tbl('users') . ' u ON u.id = gu.user_id
                LEFT JOIN ' . tbl('groups') . ' g ON g.id = gu.group_id
                ORDER BY gu.group_id, gu.user_id');
}

/* ============================ 源代码：受控读写 ============================ */

/**
 * 把请求里的相对路径解析成绝对路径，并校验它在沙箱内。
 *
 * 返回 ['ok'=>bool, 'abs'=>string, 'rel'=>string, 'error'=>string]。
 * 校验顺序刻意从「形状」到「真实路径」：
 *   1. 拒绝空、绝对路径、含 .. 的路径（先挡掉明显越界）
 *   2. 拒绝 denylist 里的目录/文件
 *   3. 用 realpath 拿真实路径（挡软链逃逸），再确认仍在站点根下
 *   4. 写操作额外校验扩展名
 */
function sysinfo_resolve_path(string $rel, bool $forWrite = false): array
{
    $orig = trim(str_replace('\\', '/', $rel));
    $rel = trim($orig);
    // 允许写成 /app/nav.php（前端习惯），但不能是真正的绝对路径
    $hadLeadSlash = str_starts_with($rel, '/');
    $rel = ltrim($rel, '/');
    if ($rel === '') {
        return ['ok' => false, 'abs' => '', 'rel' => '', 'error' => '缺少路径参数'];
    }
    if (str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
        return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '路径不合法（不允许 .. 或空字节）'];
    }
    if (preg_match('#^[A-Za-z]:#', $rel) || str_starts_with($rel, '//')) {
        return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '只接受站点内的相对路径'];
    }
    foreach (sysinfo_denylist() as $d) {
        if ($rel === $d || str_starts_with($rel, $d . '/')) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '该路径属于禁止访问范围：' . $d];
        }
    }
    /*
     * 写操作的扩展名白名单必须在这里判，不能等到 realpath 之后再判。
     *
     * 原先只写在「覆盖已有文件」那条分支末尾，于是新建文件完全不过白名单——
     * 覆盖 app/x.phpd 会被拒，新建 app/x.phpd 却放行。白名单只挡一半等于没挡。
     * 顺带补一条点文件禁令：pathinfo('.user.ini') 的扩展名是 ini，正好在白名单里，
     * 但 .user.ini 能被设成 auto_prepend_file / open_basedir，等于任意代码执行；
     * .htaccess、.env、.user.ini 这类「会改变服务器行为」的文件一律不写。
     */
    if ($forWrite) {
        $base = basename($rel);
        if (str_starts_with($base, '.')) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel,
                'error' => '不允许写点文件（.htaccess / .user.ini / .env 这类会改变服务器行为）'];
        }
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if (!in_array($ext, sysinfo_write_ext(), true)) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel,
                'error' => '不允许写这个扩展名：' . ($ext !== '' ? $ext : '(无)')];
        }
    }
    $root = rtrim(str_replace('\\', '/', (string)realpath(BASE_PATH)), '/');
    $abs = $root . '/' . $rel;
    $real = @realpath($abs);
    if ($real === false) {
        // 文件不存在：写操作允许新建，但父目录必须真实存在且在沙箱内
        if (!$forWrite) {
            // 带前导斜杠又找不到，多半是用户把系统绝对路径当成了站内路径
            $hint = $hadLeadSlash ? '（只接受站点内的相对路径，例如 app/nav.php）' : '';
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '文件不存在：' . $rel . $hint];
        }
        $parentReal = @realpath(dirname($abs));
        if ($parentReal === false || !is_dir($parentReal)) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '父目录不存在，不能新建文件'];
        }
        $parentReal = rtrim(str_replace('\\', '/', $parentReal), '/');
        if ($parentReal !== $root && !str_starts_with($parentReal, $root . '/')) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '父目录在站点根之外'];
        }
        return ['ok' => true, 'abs' => $abs, 'rel' => $rel, 'error' => '', 'new' => true];
    }
    $real = rtrim(str_replace('\\', '/', $real), '/');
    if ($real !== $root && !str_starts_with($real, $root . '/')) {
        return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '真实路径在站点根之外（疑似软链逃逸）'];
    }
    foreach (sysinfo_denylist() as $d) {
        $denyAbs = $root . '/' . $d;
        if ($real === $denyAbs || str_starts_with($real, $denyAbs . '/')) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '该路径属于禁止访问范围：' . $d];
        }
    }
    // 目录一律不受理：读正文、写文件、删文件都只针对普通文件。
    // 早先没这条时，path=app 会返回 ok，调用方以为能读，实际拿到的是目录。
    if (is_dir($real)) {
        return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '这是目录，不是文件：' . $rel];
    }
    if ($forWrite) {
        if (!is_file($real)) {
            return ['ok' => false, 'abs' => '', 'rel' => $rel, 'error' => '目标不是普通文件'];
        }
        // 扩展名与点文件已在函数开头判过一次（那里是新建与覆盖共用的唯一入口），
        // 这里不再重复判——同一判定写两遍，改一边忘另一边就是下一个洞。
    }
    return ['ok' => true, 'abs' => $real, 'rel' => $rel, 'error' => ''];
}

/** 读一个文件的正文。超过 $maxLines 时截断并标注，避免一次拉走整站。 */
function sysinfo_file_read(string $rel, int $maxLines = 0): array
{
    $r = sysinfo_resolve_path($rel, false);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error']];
    }
    $abs = $r['abs'];
    if (!is_file($abs)) {
        return ['ok' => false, 'error' => '不是文件'];
    }
    $size = (int)@filesize($abs);
    if ($size > 2097152) {
        return ['ok' => false, 'error' => '文件超过 2MB（' . $size . ' 字节），不支持整读'];
    }
    $bin = (string)@file_get_contents($abs);
    if ($bin === '' && $size > 0) {
        return ['ok' => false, 'error' => '读不到内容（权限或编码问题）'];
    }
    // 二进制粗略判定：前 8KB 里出现 NUL 就当二进制
    if (str_contains(substr($bin, 0, 8192), "\0")) {
        return ['ok' => false, 'error' => '这是二进制文件，不支持读取正文'];
    }
    $total = substr_count($bin, "\n") + ($bin === '' ? 0 : 1);
    $truncated = false;
    $text = $bin;
    if ($maxLines > 0 && $total > $maxLines) {
        $lines = preg_split('/\r\n|\r|\n/', $bin) ?: [];
        $text = implode("\n", array_slice($lines, 0, $maxLines));
        $truncated = true;
    }
    return [
        'ok'        => true,
        'path'      => $r['rel'],
        'size'      => $size,
        'lines'     => $total,
        'sha256'    => hash('sha256', $bin),
        'truncated' => $truncated,
        'content'   => $text,
        'purpose'   => sysinfo_purpose_of($bin, basename($abs)),
    ];
}

/**
 * 受控写入。
 *
 * 规则（每一条都对应一次真实的误操作场景）：
 *   - 只能写站点内、denylist 之外、白名单扩展名的文件（sysinfo_resolve_path 判定）
 *   - 单文件 ≤ 512KB
 *   - 写前把原文件复制到 storage/sysbak/<时间戳>/<原路径>，保留最近 $keep 份
 *   - 支持 base_sha256 乐观锁：传了且与当前文件不符就拒绝，防止基于旧版本覆盖
 *   - 每次都写 audit（改了什么文件、多少字节、旧 hash → 新 hash）
 *
 * 备份是最后一层保险：Agent 改错了，管理员能在 storage/sysbak 里找到原文。
 * 这也意味着 storage/ 里会有站点源码副本 —— 所以 nginx 必须 deny storage
 * （nginx.example.conf 里已有），否则等于把源码公开下载。
 */
function sysinfo_file_write(string $rel, string $content, ?string $baseSha256, int $keyId, string $keyName, int $keep = 20): array
{
    $r = sysinfo_resolve_path($rel, true);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error']];
    }
    $abs = $r['abs'];
    $relOut = $r['rel'];
    $bytes = strlen($content);
    if ($bytes > SYSINFO_WRITE_MAX) {
        return ['ok' => false, 'error' => '内容超过 ' . (SYSINFO_WRITE_MAX / 1024) . 'KB 上限（当前 ' . $bytes . ' 字节）'];
    }
    // 新建文件也要过扩展名白名单
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    if (!in_array($ext, sysinfo_write_ext(), true)) {
        return ['ok' => false, 'error' => '不允许写这个扩展名：' . ($ext !== '' ? $ext : '(无)')];
    }

    $exists = is_file($abs);
    $oldSha = '';
    if ($exists) {
        $old = (string)@file_get_contents($abs);
        $oldSha = hash('sha256', $old);
        if ($baseSha256 !== null && $baseSha256 !== '' && !hash_equals($oldSha, $baseSha256)) {
            return [
                'ok'    => false,
                'error' => '文件已被别人改过（base_sha256 不匹配），请先重新读取再写',
                'current_sha256' => $oldSha,
            ];
        }
    } elseif ($baseSha256 !== null && $baseSha256 !== '') {
        return ['ok' => false, 'error' => '文件不存在，但传了 base_sha256；新建时请留空'];
    }

    // 备份
    $bak = '';
    if ($exists) {
        $dir = BASE_PATH . '/storage/sysbak/' . date('Ymd-His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $dest = $dir . '/' . str_replace('/', '__', $relOut);
        if (@copy($abs, $dest)) {
            $bak = 'storage/sysbak/' . basename($dir) . '/' . basename($dest);
            sysinfo_sysbak_gc($keep);
        }
    }

    $ok = @file_put_contents($abs, $content, LOCK_EX);
    if ($ok === false) {
        return ['ok' => false, 'error' => '写入失败（文件权限或磁盘问题）'];
    }
    clearstatcache(true, $abs);
    $newSha = hash('sha256', (string)@file_get_contents($abs));

    try {
        insert_row('audit_log', [
            'user_id'    => null, // API 调用没有登录会话，操作者由 detail 里的 #key<id> 标识
            'action'     => 'syskey.file_write',
            'detail'     => mb_substr('#key' . $keyId . ' ' . $keyName . ' ' . ($exists ? '改' : '建') . ' ' . $relOut
                . ' ' . $bytes . 'B ' . substr($oldSha, 0, 12) . '→' . substr($newSha, 0, 12)
                . ($bak !== '' ? ' 备份=' . $bak : ''), 0, 900),
            'ip'         => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'created_at' => now_str(),
        ]);
    } catch (Throwable $e) {
    }

    return [
        'ok'         => true,
        'path'       => $relOut,
        'created'    => !$exists,
        'bytes'      => $bytes,
        'sha256'     => $newSha,
        'old_sha256' => $oldSha,
        'backup'     => $bak,
    ];
}

/** 受控删除。先备份再删，只删文件不删目录。 */
function sysinfo_file_delete(string $rel, int $keyId, string $keyName): array
{
    $r = sysinfo_resolve_path($rel, true);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error']];
    }
    $abs = $r['abs'];
    if (!is_file($abs)) {
        return ['ok' => false, 'error' => '目标不是普通文件'];
    }
    $dir = BASE_PATH . '/storage/sysdel/' . date('Ymd-His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $dest = $dir . '/' . str_replace('/', '__', $r['rel']);
    if (!@copy($abs, $dest)) {
        return ['ok' => false, 'error' => '备份失败，已中止删除（避免不可恢复）'];
    }
    if (!@unlink($abs)) {
        return ['ok' => false, 'error' => '删除失败（文件权限）'];
    }
    clearstatcache(true, $abs);
    try {
        insert_row('audit_log', [
            'user_id'    => null,
            'action'     => 'syskey.file_delete',
            'detail'     => mb_substr('#key' . $keyId . ' ' . $keyName . ' 删 ' . $r['rel']
                . ' 备份=storage/sysdel/' . basename($dir) . '/' . basename($dest), 0, 900),
            'ip'         => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'created_at' => now_str(),
        ]);
    } catch (Throwable $e) {
    }
    return ['ok' => true, 'path' => $r['rel'], 'backup' => 'storage/sysdel/' . basename($dir) . '/' . basename($dest)];
}

/** 备份目录只保留最近 $keep 份，防止占满磁盘 */
function sysinfo_sysbak_gc(int $keep = 20): void
{
    foreach (['sysbak', 'sysdel'] as $sub) {
        $base = BASE_PATH . '/storage/' . $sub;
        if (!is_dir($base)) {
            continue;
        }
        $dirs = @scandir($base) ?: [];
        $dirs = array_values(array_filter($dirs, fn($d) => $d !== '.' && $d !== '..' && is_dir($base . '/' . $d)));
        rsort($dirs); // 目录名以时间开头，倒序即最新在前
        foreach (array_slice($dirs, max(0, $keep)) as $old) {
            $files = @scandir($base . '/' . $old) ?: [];
            foreach ($files as $f) {
                if ($f !== '.' && $f !== '..') {
                    @unlink($base . '/' . $old . '/' . $f);
                }
            }
            @rmdir($base . '/' . $old);
        }
    }
}

/* ============================ 汇总 ============================ */

/** GET /v1/system/overview 用的紧凑摘要 */
function sysinfo_overview(): array
{
    $env = sysinfo_env();
    $counts = [];
    foreach (['users', 'groups', 'group_user', 'entries', 'attachments', 'api_keys', 'system_keys', 'ai_orders'] as $t) {
        try {
            $counts[$t] = (int)val('SELECT COUNT(*) FROM ' . tbl($t), [], 0);
        } catch (Throwable $e) {
            $counts[$t] = null;
        }
    }
    $tree = sysinfo_tree(false);
    $files = 0;
    $lines = 0;
    foreach ($tree as $n) {
        if ($n['type'] === 'file') {
            $files++;
            $lines += (int)($n['lines'] ?? 0);
        }
    }
    return [
        'env'    => $env,
        'counts' => $counts,
        'code'   => ['files' => $files, 'lines' => $lines],
        'routes' => (function () {
            $r = sysinfo_routes();
            return ['web' => count($r['web']), 'api' => count($r['api']), 'mcp' => count($r['mcp'])];
        })(),
    ];
}
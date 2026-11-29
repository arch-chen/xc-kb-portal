<?php
declare(strict_types=1);

/**
 * 系统级 Key 的 MCP 通道（2.7.0）
 *
 * 与 app/mcp.php 的关系：那个文件是「知识库工具」（kb_*），走分组范围；
 * 这个文件是「系统工具」（kb_sys_*），走领域权限。两者共用同一批传输层函数
 * （mcp_result / mcp_respond / mcp_tool_ok / mcp_tool_fail），不重复实现协议。
 *
 * 为什么不把 kb_sys_* 直接塞进 mcp.php 的工具表：那样 tools/list 会同时列出
 * 两类工具，而一个 Key 只能属于一套体系——列出来的另一半永远是「你没权限」。
 * 模型看到用不了的工具会反复尝试，浪费轮次。分流后每个 Key 只看到自己能用的。
 */

/** kb_sys_* 工具定义（按当前 Key 的权限过滤，没权限的工具不列出来） */
function mcp_sys_tools(array $caps): array
{
    $ro = ['readOnlyHint' => true, 'openWorldHint' => false, 'destructiveHint' => false];
    $rw = ['readOnlyHint' => false, 'openWorldHint' => false, 'destructiveHint' => false];
    $del = ['readOnlyHint' => false, 'openWorldHint' => false, 'destructiveHint' => true];

    // 「有写权限也能读」——与 sysapi_guard() 同一口径
    $can = fn(string $d, string $m): bool => syskey_can($caps, $d, $m)
        || ($m === 'read' && syskey_can($caps, $d, 'write'));

    $t = [];

    if ($can('sys', 'read')) {
        $t[] = [
            'name' => 'kb_sys_overview',
            'title' => '系统概览',
            'description' => '一次拿到站点身份：版本、PHP 与数据库环境、各表行数、代码规模、路由数量。'
                . '需要判断「这是什么系统」「跑在什么环境」时先调这个，不要靠猜。',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => $ro,
        ];
        $t[] = [
            'name' => 'kb_sys_schema',
            'title' => '数据库表结构',
            'description' => '列出全部数据表、每张表的用途说明、字段定义与当前行数。'
                . '需要写 SQL 思路、判断某个功能的数据存在哪、或核对字段名时用。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'counts' => ['type' => 'boolean', 'description' => '是否统计每张表行数，默认 true；表很大时可传 false 提速'],
            ]],
            'annotations' => $ro,
        ];
        $t[] = [
            'name' => 'kb_sys_routes',
            'title' => '路由清单',
            'description' => '列出全部页面路由（index.php?r=xxx）、REST 接口（/v1/*）与 MCP 工具名。'
                . '想知道「系统有哪些能力」「某个页面是哪个控制器渲染的」时用。',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => $ro,
        ];
        $t[] = [
            'name' => 'kb_sys_audit',
            'title' => '查审计日志',
            'description' => '倒序查审计日志：谁在什么时候做了什么（登录、建 Key、改文件、读明文等）。'
                . '排查「谁改的」「最近有没有异常操作」时用。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'action' => ['type' => 'string', 'description' => '按动作名模糊过滤，例如 syskey 或 login'],
                'limit' => ['type' => 'integer', 'description' => '1~200，默认 30', 'default' => 30],
            ]],
            'annotations' => $ro,
        ];
    }

    if ($can('src', 'read')) {
        $t[] = [
            'name' => 'kb_sys_tree',
            'title' => '代码目录树',
            'description' => '列出站点内的目录与文件清单：路径、大小、行数、从文件头注释摘出的一句话用途。'
                . '**不含文件正文**——要看正文用 kb_sys_read。想了解架构分层、找某个功能在哪个文件，先调这个。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'prefix' => ['type' => 'string', 'description' => '只看某个目录下的节点，例如 app/ 或 app/views/'],
            ]],
            'annotations' => $ro,
        ];
        $t[] = [
            'name' => 'kb_sys_read',
            'title' => '读文件正文',
            'description' => '按相对路径读一个文件的完整正文（例如 app/nav.php）。config.php、storage/、data/、'
                . '.git/ 等敏感路径永远读不到。文件很大时可用 max_lines 只看开头。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => ['type' => 'string', 'description' => '站点内的相对路径，例如 app/nav.php'],
                'max_lines' => ['type' => 'integer', 'description' => '只取前 N 行，默认 0 = 全文'],
            ], 'required' => ['path']],
            'annotations' => $ro,
        ];
    }

    if ($can('src', 'write')) {
        $t[] = [
            'name' => 'kb_sys_write',
            'title' => '写文件',
            'description' => '改或新建一个源码/配置文件。原文件会自动备份到 storage/sysbak/。'
                . '强烈建议先 kb_sys_read 拿到 sha256，再把它作为 base_sha256 传回来——'
                . '这样万一文件在这期间被别人改过，写入会被拒绝，不会覆盖掉别人的改动。'
                . '禁止写 config.php、storage/、data/ 与二进制文件。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => ['type' => 'string', 'description' => '站点内相对路径'],
                'content' => ['type' => 'string', 'description' => '完整的新内容（不是 diff，是整份替换）'],
                'base_sha256' => ['type' => 'string', 'description' => '可选的乐观锁：刚读到的文件 sha256。不一致就拒绝写入'],
            ], 'required' => ['path', 'content']],
            'annotations' => $rw,
        ];
        $t[] = [
            'name' => 'kb_sys_delete',
            'title' => '删除文件',
            'description' => '删除一个文件（会先备份到 storage/sysdel/，可以从那里恢复）。删代码文件前务必确认没有别处引用它。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => ['type' => 'string', 'description' => '站点内相对路径'],
            ], 'required' => ['path']],
            'annotations' => $del,
        ];
    }

    if ($can('cfg', 'read')) {
        $t[] = [
            'name' => 'kb_sys_config',
            'title' => '读配置参数',
            'description' => '读全站配置：站点信息、支付、邮件、AI、存储平台、模型列表。'
                . '敏感项（支付密钥、SMTP 密码、AI Key）默认打码成 sk_l••••••abcd 形式；'
                . '需要明文必须先在这个 Key 上开「含敏感明文」，否则调用会失败。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'key' => ['type' => 'string', 'description' => '只取某一项，例如 pay_gateway；不填返回全部'],
                'plain' => ['type' => 'boolean', 'description' => '是否请求敏感项明文，默认 false'],
            ]],
            'annotations' => $ro,
        ];
    }

    if ($can('cfg', 'write')) {
        $t[] = [
            'name' => 'kb_sys_config_set',
            'title' => '改配置参数',
            'description' => '改一项全站配置（settings 表）。写入后会立刻读回校验，不一致会报错而不是假装成功。'
                . '改支付、邮件这类开关前先告诉用户影响面。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'key' => ['type' => 'string', 'description' => '配置项名，字母数字下划线'],
                'value' => ['type' => 'string', 'description' => '新值（一律按字符串存）'],
            ], 'required' => ['key', 'value']],
            'annotations' => $rw,
        ];
    }

    if ($can('usr', 'read')) {
        $t[] = [
            'name' => 'kb_sys_users',
            'title' => '查用户',
            'description' => '列出用户：账号、昵称、邮箱、角色、状态、最后登录、所属分组数。'
                . '**口令哈希永远不返回**（连明文开关也管不到），只告诉你是 bcrypt 且已设置。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'q' => ['type' => 'string', 'description' => '按用户名/昵称/邮箱模糊搜索'],
                'limit' => ['type' => 'integer', 'description' => '1~200，默认 50', 'default' => 50],
            ]],
            'annotations' => $ro,
        ];
        $t[] = [
            'name' => 'kb_sys_groups',
            'title' => '查分组与授权',
            'description' => '列出知识库分组（含共享/私有属性、成员数、条目数）以及用户×分组的读写授权关系。',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => $ro,
        ];
    }

    if ($can('usr', 'write')) {
        $t[] = [
            'name' => 'kb_sys_user_set',
            'title' => '改用户',
            'description' => '改用户的 status（启用/停用）、role（admin/user）、display_name、email。'
                . '不能改口令——需要用户自己走「忘记密码」或管理员在后台重置。'
                . '不允许把最后一个可用管理员降级或停用。',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer', 'description' => '用户 id'],
                'status' => ['type' => 'boolean', 'description' => 'true=启用，false=停用'],
                'role' => ['type' => 'string', 'enum' => ['admin', 'user'], 'description' => '角色'],
                'display_name' => ['type' => 'string', 'description' => '新昵称'],
                'email' => ['type' => 'string', 'description' => '新邮箱'],
            ], 'required' => ['id']],
            'annotations' => $rw,
        ];
    }

    return $t;
}

/**
 * 执行一个 kb_sys_* 工具。
 *
 * 每个工具开头都重新判一次权限（而不是信任 tools/list 时的那份）：
 * 客户端可能缓存了上一次的工具列表，而管理员在这期间收回了权限。
 * 与 REST 侧 sysapi_guard() 同一口径，两边结果必须一致。
 */
function mcp_sys_call(string $name, array $args, array $caps): void
{
    $can = fn(string $d, string $m): bool => syskey_can($caps, $d, $m)
        || ($m === 'read' && syskey_can($caps, $d, 'write'));

    $deny = function (string $domain, string $mode) use ($caps, $name): void {
        $names = syskey_domains();
        mcp_tool_fail('这个系统 Key 没有「' . ($names[$domain][0] ?? $domain) . '」的'
            . ($mode === 'write' ? '写' : '读') . '权限，无法使用 ' . $name . '。'
            . '需要的话请让管理员在后台「系统 Key」页为它勾选。');
    };

    if ($name === 'kb_sys_overview') {
        if (!$can('sys', 'read')) {
            $deny('sys', 'read');
        }
        $o = sysinfo_overview();
        $e = $o['env'];
        $txt = "# " . $e['app']['name'] . "\n\n"
            . "- 版本：{$e['app']['version']}\n"
            . "- PHP：{$e['app']['php']}（{$e['app']['sapi']}，{$e['app']['os']}）\n"
            . "- 数据库：{$e['db']['driver']}（前缀 " . ($e['db']['prefix'] !== '' ? $e['db']['prefix'] : '无') . "，服务端 {$e['db']['server_ver']}）\n"
            . "- 时区：{$e['app']['timezone']}；当前 {$e['app']['now']}\n"
            . "- 代码规模：{$o['code']['files']} 个文件 / 约 {$o['code']['lines']} 行\n"
            . "- 路由：页面 {$o['routes']['web']} 个、REST {$o['routes']['api']} 个、MCP {$o['routes']['mcp']} 个\n\n"
            . "## 数据量\n\n";
        foreach ($o['counts'] as $k => $v) {
            $txt .= "- {$k}：" . ($v === null ? '（读不到）' : $v) . "\n";
        }
        $txt .= "\n## 功能开关\n\n";
        foreach ($e['features'] as $k => $v) {
            $txt .= "- {$k}：" . (is_bool($v) ? ($v ? '开' : '关') : (string)$v) . "\n";
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_schema') {
        if (!$can('sys', 'read')) {
            $deny('sys', 'read');
        }
        $withCounts = !isset($args['counts']) || sysapi_bool($args['counts'], true);
        $rows = sysinfo_schema($withCounts);
        $txt = '共 ' . count($rows) . " 张表：\n\n";
        foreach ($rows as $t) {
            $txt .= '## ' . $t['table'] . ($t['purpose'] !== '' ? '　—— ' . $t['purpose'] : '') . "\n";
            $txt .= '行数：' . ($t['rows'] === null ? '—' : $t['rows']) . "\n";
            $cols = [];
            foreach ($t['columns'] as $c) {
                $cols[] = $c['name'] . ' ' . $c['type'] . ($c['key'] === 'PRI' ? ' [PK]' : '');
            }
            $txt .= implode(' · ', $cols) . "\n\n";
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_routes') {
        if (!$can('sys', 'read')) {
            $deny('sys', 'read');
        }
        $r = sysinfo_routes();
        $txt = "## 页面路由（" . count($r['web']) . "）\n\n";
        foreach ($r['web'] as $x) {
            $txt .= '- `' . $x['route'] . '` → ' . $x['controller'] . "\n";
        }
        $txt .= "\n## REST 接口（" . count($r['api']) . "）\n\n";
        foreach ($r['api'] as $x) {
            $txt .= '- `' . $x['path'] . "`\n";
        }
        $txt .= "\n## MCP 工具（" . count($r['mcp']) . "）\n\n";
        foreach ($r['mcp'] as $x) {
            $txt .= '- `' . $x['name'] . '`　' . $x['title'] . "\n";
        }
        if ($r['errors']) {
            $txt .= "\n解析告警：\n" . implode("\n", array_map(fn($e) => '- ' . $e, $r['errors']));
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_audit') {
        if (!$can('sys', 'read')) {
            $deny('sys', 'read');
        }
        $limit = max(1, min(200, (int)($args['limit'] ?? 30)));
        $action = trim((string)($args['action'] ?? ''));
        $where = '';
        $p = [];
        if ($action !== '') {
            $where = ' WHERE a.action LIKE ?';
            $p[] = '%' . $action . '%';
        }
        $rows = all('SELECT a.*, u.username FROM ' . tbl('audit_log') . ' a
                     LEFT JOIN ' . tbl('users') . ' u ON u.id = a.user_id'
                     . $where . ' ORDER BY a.id DESC LIMIT ' . $limit, $p);
        if (!$rows) {
            mcp_tool_ok('没有匹配的审计记录。');
        }
        $txt = '最近 ' . count($rows) . " 条：\n\n";
        foreach ($rows as $x) {
            $txt .= '- ' . $x['created_at'] . '　' . $x['action']
                . '　' . ($x['username'] ?: ('#' . ($x['user_id'] ?? '?')))
                . ($x['detail'] !== '' ? '　' . mb_substr((string)$x['detail'], 0, 120) : '') . "\n";
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_tree') {
        if (!$can('src', 'read')) {
            $deny('src', 'read');
        }
        $nodes = sysinfo_tree(true);
        $prefix = trim((string)($args['prefix'] ?? ''));
        if ($prefix !== '') {
            $nodes = array_values(array_filter($nodes, fn($n) => str_starts_with($n['path'], $prefix)));
        }
        $files = 0;
        $dirs = 0;
        foreach ($nodes as $n) {
            $n['type'] === 'dir' ? $dirs++ : $files++;
        }
        $txt = "目录 {$dirs} 个，文件 {$files} 个"
            . ($prefix !== '' ? '（过滤：' . $prefix . '）' : '') . "：\n\n";
        foreach ($nodes as $n) {
            if ($n['type'] === 'dir') {
                $txt .= $n['path'] . "\n";
            } else {
                $txt .= '  ' . $n['path']
                    . ($n['lines'] !== null ? '　' . $n['lines'] . '行' : '')
                    . ($n['purpose'] !== '' ? '　' . mb_substr((string)$n['purpose'], 0, 70) : '') . "\n";
            }
        }
        $txt .= "\n（不含正文，要看内容用 kb_sys_read）";
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_read') {
        if (!$can('src', 'read')) {
            $deny('src', 'read');
        }
        $p = trim((string)($args['path'] ?? ''));
        if ($p === '') {
            mcp_tool_fail('path 不能为空，例如 app/nav.php。');
        }
        $max = max(0, min(5000, (int)($args['max_lines'] ?? 0)));
        $r = sysinfo_file_read($p, $max);
        if (empty($r['ok'])) {
            mcp_tool_fail((string)($r['error'] ?? '读取失败'));
        }
        syskey_audit($caps, 'file_read', $r['path'] . ' lines=' . $r['lines']);
        $head = '`' . $r['path'] . '`　' . $r['lines'] . ' 行 / ' . $r['size'] . ' 字节'
            . '　sha256=' . $r['sha256'] . "\n"
            . '（写回这个文件时把这个 sha256 作为 base_sha256 传，能防止覆盖别人的改动）'
            . ($r['truncated'] ? "\n（已截断，只给了前 {$max} 行）" : '') . "\n\n";
        mcp_tool_ok($head . "```\n" . $r['content'] . "\n```");
    }

    if ($name === 'kb_sys_write') {
        if (!$can('src', 'write')) {
            $deny('src', 'write');
        }
        $p = trim((string)($args['path'] ?? ''));
        if ($p === '') {
            mcp_tool_fail('path 不能为空。');
        }
        if (!isset($args['content']) || !is_string($args['content'])) {
            mcp_tool_fail('content 不能为空（要传完整的新内容，不是 diff）。');
        }
        $base = isset($args['base_sha256']) && is_string($args['base_sha256']) ? $args['base_sha256'] : null;
        $r = sysinfo_file_write($p, (string)$args['content'], $base, $caps['id'], (string)$caps['name']);
        if (empty($r['ok'])) {
            mcp_tool_fail((string)($r['error'] ?? '写入失败'));
        }
        mcp_tool_ok(($r['created'] ? '已新建 ' : '已更新 ') . $r['path']
            . '（' . $r['bytes'] . ' 字节）'
            . ($r['backup'] !== '' ? "\n原文件已备份到 " . $r['backup'] : '')
            . "\n新 sha256=" . $r['sha256']);
    }

    if ($name === 'kb_sys_delete') {
        if (!$can('src', 'write')) {
            $deny('src', 'write');
        }
        $p = trim((string)($args['path'] ?? ''));
        if ($p === '') {
            mcp_tool_fail('path 不能为空。');
        }
        $r = sysinfo_file_delete($p, $caps['id'], (string)$caps['name']);
        if (empty($r['ok'])) {
            mcp_tool_fail((string)($r['error'] ?? '删除失败'));
        }
        mcp_tool_ok('已删除 ' . $r['path'] . '，备份在 ' . $r['backup'] . '，需要恢复就从那里拷回去。');
    }

    if ($name === 'kb_sys_config') {
        if (!$can('cfg', 'read')) {
            $deny('cfg', 'read');
        }
        $wantPlain = sysapi_bool($args['plain'] ?? null, false);
        $plain = false;
        if ($wantPlain) {
            if (empty($caps['allow_plain'])) {
                mcp_tool_fail('这个系统 Key 没有开启「含敏感明文」，只能读打码值。'
                    . '需要明文请让管理员在后台为该 Key 勾选此项。');
            }
            $plain = true;
            syskey_audit($caps, 'plain_read', 'MCP kb_sys_config 明文');
        }
        $one = trim((string)($args['key'] ?? ''));
        if ($one !== '') {
            $v = setting_get($one, null);
            if ($v === null) {
                mcp_tool_fail('没有这个配置项：' . $one);
            }
            $isSecret = sysinfo_is_secret_key($one) || sysinfo_is_secret_key_value((string)$v);
            if ($isSecret && !$plain) {
                mcp_tool_fail('`' . $one . '` 是敏感项，当前只能给打码值：' . sysinfo_mask((string)$v)
                    . "\n需要明文请在参数里加 plain=true（且 Key 必须开了「含敏感明文」）。");
            }
            // 明文是「解密后的可用值」，不是库里那串 g1: 密文
            $val = $isSecret ? sysinfo_secret_plain((string)$v) : (string)$v;
            mcp_tool_ok('`' . $one . '` = ' . $val);
        }
        $c = sysinfo_config($plain);
        $txt = '## 站点身份' . "\n\n";
        foreach ($c['site'] as $k => $v) {
            $txt .= '- ' . $k . '：' . ($v !== '' ? $v : '（空）') . "\n";
        }
        $txt .= "\n## 支付\n\n";
        foreach ($c['pay'] as $k => $v) {
            $txt .= '- ' . $k . '：' . ($v !== '' ? $v : '（空）') . "\n";
        }
        $txt .= "\n## 邮件\n\n";
        foreach ($c['mail'] as $k => $v) {
            $txt .= '- ' . $k . '：' . ($v !== '' ? $v : '（空）') . "\n";
        }
        $txt .= "\n## AI 与 MCP\n\n";
        foreach ($c['ai'] as $k => $v) {
            $txt .= '- ' . $k . '：' . $v . "\n";
        }
        if ($c['models']) {
            $txt .= "\n## AI 模型（" . count($c['models']) . "）\n\n";
            foreach ($c['models'] as $m) {
                $txt .= '- #' . $m['id'] . ' ' . $m['name'] . '（' . $m['provider'] . '/' . $m['model'] . '）'
                    . ($m['enabled'] ? '' : ' [已停用]')
                    . ($m['api_key'] !== '' ? '　key=' . $m['api_key'] : '') . "\n";
            }
        }
        if ($c['storage']) {
            $txt .= "\n## 存储平台（" . count($c['storage']) . "）\n\n";
            foreach ($c['storage'] as $s) {
                $txt .= '- #' . $s['id'] . ' ' . $s['name'] . '（' . $s['driver'] . '）'
                    . ($s['enabled'] ? '' : ' [已停用]') . ($s['is_primary'] ? ' [主]' : '')
                    . '　状态=' . $s['status'] . "\n";
                /*
                 * 没有 config 有两种完全不同的原因，必须让 Agent 分得清：
                 *   ① 这个平台确实什么都没填（本地磁盘驱动就只有个 root）
                 *   ② 填了但用当前 SECRET_KEY 解不开（换过 pepper / 库是别的站拷来的）
                 * 只说"没有配置"会让 Agent 以为要去补 AK/SK，实际该做的是核对密钥。
                 */
                if (!empty($s['config_error'])) {
                    $txt .= '  - ⚠ 配置读不出来：' . $s['config_error'] . "\n";
                }
                foreach ($s['config'] as $ck => $cv) {
                    $txt .= '  - ' . $ck . '：' . (is_scalar($cv) ? (string)$cv : json_encode($cv, JSON_UNESCAPED_UNICODE)) . "\n";
                }
                // AK/SK/Bucket/域名 是问得最多的一组，缺失时明说，别让人以为是打码了
                if (empty($s['config_error']) && $s['config'] !== []) {
                    $miss = [];
                    foreach (['ak', 'bucket', 'domain'] as $mk) {
                        if (!array_key_exists($mk, $s['config']) || (string)$s['config'][$mk] === '') {
                            $miss[] = $mk;
                        }
                    }
                    if ($miss) {
                        $txt .= '  - （未填：' . implode(' / ', $miss) . "）\n";
                    }
                }
            }
        }
        if ($c['masked']) {
            $txt .= "\n## 已打码的项\n\n" . implode('、', $c['masked']) . "\n";
            $txt .= "\n（需要明文：在参数里加 plain=true，且该 Key 必须已开「含敏感明文」）";
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_config_set') {
        if (!$can('cfg', 'write')) {
            $deny('cfg', 'write');
        }
        $k = trim((string)($args['key'] ?? ''));
        if ($k === '') {
            mcp_tool_fail('key 不能为空。');
        }
        if (!preg_match('/^[a-z0-9_]{1,64}$/i', $k)) {
            mcp_tool_fail('配置项名只能是字母数字下划线，最长 64 字符。');
        }
        if (!array_key_exists('value', $args) || !is_scalar($args['value'])) {
            mcp_tool_fail('value 不能为空。');
        }
        $old = setting_get($k, null);
        $new = (string)$args['value'];

        // 与 REST 那条路完全一致的加密规则（同一判定写两遍就会分叉，
        // 这里是刻意的重复而非分支：加密是数据正确性要求，不是可选行为）
        $isSecretKey = sysinfo_is_secret_key($k) || sysinfo_is_secret_key_value($new);
        $toStore = $new;
        if ($isSecretKey && $new !== '' && !str_starts_with($new, SECRET_BLOB_PREFIX)) {
            $toStore = secret_encrypt($new);
            if ($toStore === '') {
                mcp_tool_fail('这一项是敏感配置，但加密失败（openssl 不可用或 SECRET_KEY 异常），'
                    . '为免把明文写进库里，本次不写入。');
            }
        } elseif ($isSecretKey && str_starts_with($new, SECRET_BLOB_PREFIX)) {
            if (secret_decrypt($new) === '') {
                mcp_tool_fail('这个值看起来是本系统密文，但用当前 SECRET_KEY 解不开，请直接传明文。');
            }
        }

        setting_set($k, $toStore);
        $now = setting_get($k, null);
        if ((string)$now !== $toStore) {
            mcp_tool_fail('写入后读回不一致，可能被数据库拒绝（检查 settings 表权限或触发器）。');
        }
        syskey_audit($caps, 'config_write', $k . ($isSecretKey ? ' (已加密)' : ''));
        $showOld = $old === null ? '（原来没有这一项）' : ($isSecretKey ? sysinfo_mask((string)$old) : (string)$old);
        $showNew = $isSecretKey ? sysinfo_mask($toStore) : $toStore;
        mcp_tool_ok('已更新 `' . $k . '`：' . $showOld . ' → ' . $showNew
            . ($isSecretKey ? "\n（敏感项，已用 SECRET_KEY 加密后入库）" : ''));
    }

    if ($name === 'kb_sys_users') {
        if (!$can('usr', 'read')) {
            $deny('usr', 'read');
        }
        $limit = max(1, min(200, (int)($args['limit'] ?? 50)));
        $q = trim((string)($args['q'] ?? ''));
        $r = sysinfo_users($limit, 0, $q);
        $txt = '共 ' . $r['total'] . ' 个用户' . ($q !== '' ? '（搜索：' . $q . '）' : '') . "，显示前 " . count($r['items']) . " 个：\n\n";
        foreach ($r['items'] as $u) {
            $txt .= '- #' . $u['id'] . ' `' . $u['username'] . '`'
                . ($u['display_name'] ? '（' . $u['display_name'] . '）' : '')
                . '　' . $u['role']
                . '　' . ((int)$u['status'] === 1 ? '启用' : '已停用')
                . '　分组 ' . $u['groups'] . ' 个'
                . '　口令=' . $u['password_algo']
                . ($u['last_login_at'] ? '　最后登录 ' . $u['last_login_at'] : '　从未登录')
                . "\n";
        }
        $txt .= "\n（口令哈希不返回；需要改口令请走「忘记密码」或后台重置）";
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_groups') {
        if (!$can('usr', 'read')) {
            $deny('usr', 'read');
        }
        $gs = sysinfo_groups();
        $txt = '## 分组（' . count($gs) . "）\n\n";
        foreach ($gs as $g) {
            $txt .= '- #' . $g['id'] . ' ' . $g['name'] . ' `' . $g['slug'] . '`'
                . '　' . ($g['kind'] === 'shared' ? '共享' : '私有（' . ($g['owner_name'] ?: '#' . $g['owner_id']) . '）')
                . '　成员 ' . $g['members'] . '　条目 ' . $g['entries'] . "\n";
        }
        $gr = sysinfo_grants();
        $txt .= "\n## 授权关系（" . count($gr) . "）\n\n";
        foreach ($gr as $x) {
            $txt .= '- ' . ($x['username'] ?: '#' . $x['user_id']) . ' → ' . ($x['group_name'] ?: '#' . $x['group_id'])
                . '　' . ((int)$x['can_read'] ? '读' : '') . ((int)$x['can_write'] ? '写' : '') . "\n";
        }
        mcp_tool_ok($txt);
    }

    if ($name === 'kb_sys_user_set') {
        if (!$can('usr', 'write')) {
            $deny('usr', 'write');
        }
        $id = (int)($args['id'] ?? 0);
        if ($id <= 0) {
            mcp_tool_fail('id 必须是正整数。');
        }
        $u = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [$id]);
        if (!$u) {
            mcp_tool_fail('用户不存在：' . $id);
        }
        $upd = [];
        if (array_key_exists('status', $args)) {
            $upd['status'] = sysapi_bool($args['status'], true) ? 1 : 0;
        }
        if (array_key_exists('role', $args)) {
            $role = (string)$args['role'];
            if (!in_array($role, ['admin', 'user'], true)) {
                mcp_tool_fail('role 只能是 admin 或 user。');
            }
            $upd['role'] = $role;
        }
        if (array_key_exists('display_name', $args)) {
            $upd['display_name'] = mb_substr(trim((string)$args['display_name']), 0, 64);
        }
        if (array_key_exists('email', $args)) {
            $upd['email'] = mb_substr(trim((string)$args['email']), 0, 190);
        }
        if (!$upd) {
            mcp_tool_fail('没有可改的字段（支持 status / role / display_name / email）。');
        }
        $isAdminNow = (string)$u['role'] === 'admin' && (int)$u['status'] === 1;
        $demote = (isset($upd['role']) && $upd['role'] !== 'admin') || (isset($upd['status']) && $upd['status'] === 0);
        if ($isAdminNow && $demote) {
            $left = (int)val("SELECT COUNT(*) FROM " . tbl('users') . " WHERE role = 'admin' AND status = 1 AND id <> ?", [$id], 0);
            if ($left === 0) {
                mcp_tool_fail('这是最后一个可用的管理员，不能降级或停用（否则没人能再进后台）。');
            }
        }
        update_row('users', $id, $upd);
        syskey_audit($caps, 'user_write', 'id=' . $id . ' ' . implode(',', array_keys($upd)));
        mcp_tool_ok('已更新用户 #' . $id . ' `' . $u['username'] . '`：' . implode('、', array_keys($upd)));
    }

    mcp_tool_fail('未知工具：' . $name);
}

/**
 * MCP 主流程（系统 Key 版）。
 *
 * 与 mcp_handle() 的差别只有三处：鉴权用 syskey_auth()、通道判 ch_mcp、
 * 工具集按领域权限过滤。协议层（initialize / ping / 批量 / 通知）完全一致，
 * 所以那边改协议时这边也要同步——头注释记着，防止漏改。
 */
function mcp_sys_handle(?array $payload = null): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id, Accept');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Expose-Headers: Mcp-Session-Id');

    // 被 mcp_handle() 分流过来时，请求体已经读并解析过一次。
    // 这里接受传入的 $payload 而不是再读一遍 php://input：虽然 JSON 请求体
    // 在 PHP 5.6+ 可以重复读，但那是 SAPI 相关的实现细节，不该依赖。
    if ($payload === null) {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
        if ($method !== 'POST') {
            header('Allow: POST, OPTIONS');
            mcp_respond([
                'jsonrpc' => '2.0', 'id' => null,
                'error'   => ['code' => -32000, 'message' => 'MCP 端点只接受 POST（JSON-RPC 2.0）'],
            ], 405);
        }
        $raw = (string)(file_get_contents('php://input') ?: '');
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            mcp_error(null, -32700, '请求体不是合法 JSON');
        }
    }

    if (!mcp_enabled()) {
        mcp_error($payload['id'] ?? null, -32004, '本站未开放 MCP 接入，需要管理员在「系统与升级」里打开');
    }

    $key = syskey_auth();
    if (!$key) {
        header('WWW-Authenticate: Bearer realm="kb-portal", error="invalid_token"');
        mcp_respond([
            'jsonrpc' => '2.0', 'id' => $payload['id'] ?? null,
            'error'   => ['code' => -32001, 'message' => '未授权：请在请求头带上 Authorization: Bearer <系统 Key>'],
        ], 401);
    }
    $caps = syskey_caps($key, 'mcp');
    if (empty($caps['channel_ok'])) {
        mcp_error($payload['id'] ?? null, -32003, '这个系统 Key 没有开通 MCP 通道，只有 REST');
    }
    if (!syskey_has_any($caps)) {
        mcp_error($payload['id'] ?? null, -32003, '这个系统 Key 没有勾选任何领域权限');
    }

    $tools = mcp_sys_tools($caps);

    $batch = array_is_list($payload) ? $payload : [$payload];
    $out = [];
    foreach ($batch as $msg) {
        if (!is_array($msg) || !isset($msg['method'])) {
            $out[] = ['jsonrpc' => '2.0', 'id' => $msg['id'] ?? null,
                'error' => ['code' => -32600, 'message' => '无效请求']];
            continue;
        }
        $id = $msg['id'] ?? null;
        $rpcMethod = (string)$msg['method'];
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if ($id === null && str_starts_with($rpcMethod, 'notifications/')) {
            continue;
        }
        $GLOBALS['__mcp_id'] = $id;

        switch ($rpcMethod) {
            case 'initialize':
                $pv = (string)($params['protocolVersion'] ?? '');
                $cnt = count($tools);
                $out[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                    'protocolVersion' => $pv !== '' ? $pv : MCP_PROTOCOL_FALLBACK,
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => ['name' => 'kb-portal-sys', 'title' => app_name() . ' 系统管理', 'version' => APP_VERSION],
                    'instructions'    => '这是「' . app_name() . '」的系统管理通道，当前 Key 共有 ' . $cnt . ' 个可用工具。'
                        . '先调 kb_sys_overview 了解系统，再按需用 kb_sys_schema / kb_sys_routes / kb_sys_tree 定位信息。'
                        . '读敏感配置默认是打码值，需要明文必须该 Key 开了「含敏感明文」，否则会失败——不要反复试。'
                        . '改文件、改配置、改用户之前，先说清你要改什么、为什么，等用户确认。'
                        . '写文件务必先 kb_sys_read 拿 sha256 再作为 base_sha256 传回。',
                ]];
                break;

            case 'ping':
                $out[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => (object)[]];
                break;

            case 'tools/list':
                $out[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]];
                break;

            case 'tools/call':
                $name = (string)($params['name'] ?? '');
                $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
                mcp_sys_call($name, $args, $caps);
                break;

            case 'resources/list':
                $out[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resources' => []]];
                break;

            case 'prompts/list':
                $out[] = ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => []]];
                break;

            default:
                $out[] = ['jsonrpc' => '2.0', 'id' => $id,
                    'error' => ['code' => -32601, 'message' => '不支持的方法：' . $rpcMethod]];
        }
    }

    if (!$out) {
        http_response_code(202);
        exit;
    }
    mcp_respond(count($out) === 1 && !array_is_list($payload) ? $out[0] : $out);
}
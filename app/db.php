<?php
declare(strict_types=1);

/**
 * 数据库层：PDO 单例 + 跨 SQLite / MySQL 的建表与查询封装。
 * 不依赖任何 Composer 包。
 */

function cfg(): array
{
    static $c = null;
    if ($c === null) {
        $file = BASE_PATH . '/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit('未安装：请先访问 install.php 完成安装。');
        }
        /** @noinspection PhpIncludeInspection */
        $c = require $file;
    }
    return $c;
}

function db_driver(): string
{
    return (string)(cfg()['db']['driver'] ?? 'sqlite');
}

function db_prefix(): string
{
    return (string)(cfg()['db']['prefix'] ?? '');
}

/** 表名（带前缀） */
function tbl(string $name): string
{
    return db_prefix() . $name;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $d = cfg()['db'];
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    try {
        if ($d['driver'] === 'sqlite') {
            $path = $d['sqlite_path'];
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $pdo = new PDO('sqlite:' . $path, null, null, $opts);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        } else {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $d['host'], (int)$d['port'], $d['database'], $d['charset'] ?: 'utf8mb4');
            $pdo = new PDO($dsn, $d['username'], $d['password'], $opts);
        }
    } catch (PDOException $e) {
        http_response_code(500);
        exit('数据库连接失败：' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $params = [], $default = null)
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? $default : $r;
}

/** 插入一行，返回自增 ID */
function insert_row(string $table, array $data): int
{
    $cols = array_keys($data);
    $ph = array_map(fn($c) => ':' . $c, $cols);
    $sql = 'INSERT INTO ' . tbl($table) . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')';
    q($sql, $data);
    $id = (int)db()->lastInsertId();

    /**
     * groups 的 path / depth 必须自愈（3.0.0）。
     *
     * 为什么放在通用插入函数里，而不是要求每个调用点都改用 tree_create()：
     *   建分组分散在 6 个地方（注册自动建空间、CSV 导入、分组复制/迁移、
     *   AI 工具建组、后台建组、用户前台建组）。3.0.0 已经把它们都改成走
     *   tree_create()，但**第三方脚本和测试**仍然会直接 insert_row('groups')，
     *   以及老站点里可能存在 3.0.0 之前遗留的 path='' 行。
     *   path 为空的表现是「这个分组在树里彻底消失」——不在侧栏、搜索也覆盖
     *   不到，但条目还在库里，用户会以为数据丢了，而且完全无法自查。
     *
     * 代价：每次建分组多一次 UPDATE。建分组是低频操作（一天几次），
     * 而漏了它就得靠人手工跑修复脚本。划算。
     *
     * 只处理「没给 path」的情形；显式传了 path 的（tree_create 的回写、
     * 迁移脚本）不覆盖，避免把正在构造的中间态改坏。
     */
    if ($table === 'groups' && $id > 0) {
        $hasPath = array_key_exists('path', $data) && (string)$data['path'] !== '' && (string)$data['path'] !== '/';
        if (!$hasPath && function_exists('tree_build_path')) {
            try {
                $pid = (int)($data['parent_id'] ?? 0);
                $path = tree_build_path($id, $pid);
                $depth = tree_depth_from_path($path);
                update_row('groups', $id, ['path' => $path, 'depth' => $depth]);
                // 权限缓存里可能已经有以「空 path」算出来的祖先链，必须失效
                if (function_exists('perm_flush')) {
                    perm_flush();
                }
            } catch (Throwable $e) {
                // tree.php 未加载（极早期的安装流程）时忽略，装完会跑 tree_path_repair()
            }
        }
    }

    return $id;
}

function update_row(string $table, int $id, array $data): void
{
    if (!$data) {
        return;
    }
    $set = [];
    foreach (array_keys($data) as $c) {
        $set[] = "$c = :$c";
    }
    $data['__id'] = $id;
    q('UPDATE ' . tbl($table) . ' SET ' . implode(', ', $set) . ' WHERE id = :__id', $data);
}

function now_str(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * 建表。$fresh=true 时先删旧表（仅安装使用）。
 * 结构变更请走 migrations/ 下的迁移文件，不要改这里，否则老站升级会漏。
 */
function schema_install(bool $fresh = false): void
{
    $pdo = db();
    $my = db_driver() === 'mysql';
    $PK  = $my ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $INT = $my ? 'INT' : 'INTEGER';
    $TINY = $my ? 'TINYINT' : 'INTEGER';
    $TEXT = $my ? 'LONGTEXT' : 'TEXT';
    $VC   = fn(int $n) => $my ? "VARCHAR($n)" : 'TEXT';
    $DT   = $my ? 'DATETIME' : 'TEXT';
    $ENG  = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $tables = [];

    $tables['users'] = "CREATE TABLE IF NOT EXISTS {T}users (
        id $PK,
        username {$VC(64)} NOT NULL,
        password_hash {$VC(255)} NOT NULL,
        display_name {$VC(64)} NULL,
        email {$VC(190)} NULL,
        email_verified_at $DT NULL,
        notify_mail $TINY NOT NULL DEFAULT 1,
        uid_code {$VC(24)} NULL,
        role {$VC(16)} NOT NULL DEFAULT 'user',
        status $TINY NOT NULL DEFAULT 1,
        created_at $DT NULL,
        last_login_at $DT NULL
    )$ENG";

    /*
     * groups 在 3.0.0 从「单层分组」升级成「库 / 组 / 列」三级树。
     *
     * 新增四列，全部有默认值，**老数据一行不动就能跑**：
     *   parent_id  上级节点，0 = 根（库）
     *   path       物化路径 `/1/5/12/`，读子树走 LIKE 前缀索引，不靠递归 CTE
     *   depth      层级，0=库 1=组 2=列（冗余但能让「按层筛选」走索引）
     *   charter    宪章正文（项目规章 / 工作规范），按祖先链继承叠加
     *
     * 为什么用物化路径而不是纯 parent_id：宝塔老站点大量还是 MySQL 5.7，
     * 没有 WITH RECURSIVE；而「展开一个库的全部后代」是搜索热路径，
     * 递归查询等于每次 N 次往返。移动节点是低频操作，把成本放在写侧的取舍是对的。
     *
     * entries.group_id 的列名保持不变，但语义扩展成「条目挂在树的哪个节点」——
     * 可以挂库、挂组、挂列。改列名要动 34 处调用点和全部外部脚本，收益只是名字好听。
     */
    $tables['groups'] = "CREATE TABLE IF NOT EXISTS {T}groups (
        id $PK,
        name {$VC(120)} NOT NULL,
        slug {$VC(120)} NOT NULL,
        description {$VC(500)} NULL,
        owner_id $INT NOT NULL DEFAULT 0,
        sort $INT NOT NULL DEFAULT 0,
        parent_id $INT NOT NULL DEFAULT 0,
        path {$VC(500)} NOT NULL DEFAULT '',
        depth $INT NOT NULL DEFAULT 0,
        charter $TEXT NULL,
        charter_updated_at $DT NULL,
        created_at $DT NULL
    )$ENG";

    $tables['group_user'] = "CREATE TABLE IF NOT EXISTS {T}group_user (
        id $PK,
        group_id $INT NOT NULL,
        user_id $INT NOT NULL,
        can_read $TINY NOT NULL DEFAULT 1,
        can_write $TINY NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    $tables['entries'] = "CREATE TABLE IF NOT EXISTS {T}entries (
        id $PK,
        group_id $INT NOT NULL,
        kind {$VC(8)} NOT NULL DEFAULT 'qa',
        title {$VC(255)} NULL,
        question {$TEXT} NULL,
        body $TEXT NULL,
        source {$VC(120)} NULL,
        source_date {$VC(20)} NULL,
        qfp {$VC(64)} NULL,
        afp {$VC(64)} NULL,
        version $INT NOT NULL DEFAULT 1,
        status $TINY NOT NULL DEFAULT 1,
        created_by $INT NULL,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    $tables['entry_sheets'] = "CREATE TABLE IF NOT EXISTS {T}entry_sheets (
        id $PK,
        entry_id $INT NOT NULL,
        sheet_name {$VC(120)} NOT NULL DEFAULT 'Sheet1',
        row_count $INT NOT NULL DEFAULT 20,
        col_count $INT NOT NULL DEFAULT 10,
        cells $TEXT NULL,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    $tables['data_table_fields'] = "CREATE TABLE IF NOT EXISTS {T}data_table_fields (
        id $PK,
        entry_id $INT NOT NULL,
        field_name {$VC(120)} NOT NULL,
        field_type {$VC(20)} NOT NULL DEFAULT 'text',
        field_options $TEXT NULL,
        sort $INT NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    $tables['data_table_records'] = "CREATE TABLE IF NOT EXISTS {T}data_table_records (
        id $PK,
        entry_id $INT NOT NULL,
        record_data $TEXT NULL,
        sort $INT NOT NULL DEFAULT 0,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    $tables['entry_versions'] = "CREATE TABLE IF NOT EXISTS {T}entry_versions (
        id $PK,
        entry_id $INT NOT NULL,
        version $INT NOT NULL DEFAULT 1,
        title {$VC(255)} NULL,
        question $TEXT NULL,
        body $TEXT NULL,
        source {$VC(120)} NULL,
        source_date {$VC(20)} NULL,
        changed_by $INT NULL,
        created_at $DT NULL
    )$ENG";

    $tables['doc_links'] = "CREATE TABLE IF NOT EXISTS {T}doc_links (
        id $PK,
        doc_id $INT NOT NULL,
        entry_id $INT NOT NULL,
        sort $INT NOT NULL DEFAULT 0,
        note {$VC(500)} NULL
    )$ENG";

    $tables['api_keys'] = "CREATE TABLE IF NOT EXISTS {T}api_keys (
        id $PK,
        user_id $INT NOT NULL,
        name {$VC(120)} NOT NULL,
        key_prefix {$VC(24)} NOT NULL,
        key_hash {$VC(64)} NOT NULL,
        key_plain $TEXT NULL,
        group_id $INT NOT NULL,
        can_read $TINY NOT NULL DEFAULT 1,
        can_write $TINY NOT NULL DEFAULT 0,
        can_create_group $TINY NOT NULL DEFAULT 0,
        expires_at $DT NULL,
        last_used_at $DT NULL,
        revoked $TINY NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    /*
     * 2.8.2：一把 Key 可以绑多个分组。
     *
     * api_keys.group_id 保留不动，存「主分组」——老 Key 全在这一列里，删了就得回填，
     * 回填中途出错会让现有 Agent 集体失联。key_caps() 的取法是
     * 「连接表有行 → 用连接表；连接表没行 → 退回 group_id」，两条路径都成立。
     *
     * 为什么不把 group_id 改成逗号分隔的串：那样每条判定都要自己 split，
     * 「这把 Key 有没有 X 组权限」会退化成字符串匹配，越权只差一个手指头。
     *
     * 3.0.0：加 node_read / node_write，实现**节点级分级授权**。
     *   - 老行这两个字段默认是 1/0（跟 api_keys 的全局开关一致），
     *     语义退化成「这把 Key 在这个组里按 Key 全局开关算」，老 Key 行为不变；
     *   - 新行可以逐节点勾：同一把 Key 在 A 库可写、在 B 库只读、在 C 列不可见。
     *   - 授权一个上级节点 = 授权它整棵子树（在 key_caps 里展开），
     *     所以「勾了组1 + 单独勾了文档」是两层叠加，不需要在连接表里存继承关系。
     *
     * 为什么不复用 api_keys.can_read/can_write：那是**整把 Key 的总开关**，
     * 意思是「这把 Key 是不是只读的」。节点级是「在哪些节点上能读/能写」，
     * 两者是「与」的关系，不能合成一列——合成之后就没法表达「A 库可写 B 库只读」。
     */
    $tables['api_key_groups'] = "CREATE TABLE IF NOT EXISTS {T}api_key_groups (
        id $PK,
        key_id $INT NOT NULL,
        group_id $INT NOT NULL,
        node_read $TINY NOT NULL DEFAULT 1,
        node_write $TINY NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    /*
     * 3.0.0：**条目级**授权（单独勾某一篇文档 / 某一条问答）。
     *
     * 为什么必须单独一张表，而不是把条目塞进 groups 树：
     *   groups 靠 path 物化路径做子树裁剪，条目是叶子、数量上千，塞进去会让
     *   每次树渲染都带上一堆条目；而且条目会增删，path 得跟着重算。
     *   条目本来就有一张自己的表，连接表是最干净的形态。
     *
     * 语义：`api_key_entries` 是**白名单**，`api_key_groups` 是**范围**。
     *   最终可读 = 落在授权子树里的条目 ∪ 条目白名单里的条目。
     *   所以「授权 组1 + 单独勾文档A（在组2里）」是成立的：
     *   组1 下全部可读，外加组2 里的文档A 这一条。这就是用户要的混搭。
     *
     * 为什么条目只有 read/write 两态而没有继承：条目没有下级，不存在展开。
     *
     * UNIQUE(key_id, entry_id)：同一把 Key 勾两次同一条目必须幂等，
     * 否则「保存两次」会写出两行，权限判定虽然取并集不出错，
     * 但列表里会出现两条一模一样的行，改一把 Key 的授权会越改越乱。
     */
    $tables['api_key_entries'] = "CREATE TABLE IF NOT EXISTS {T}api_key_entries (
        id $PK,
        key_id $INT NOT NULL,
        entry_id $INT NOT NULL,
        node_read $TINY NOT NULL DEFAULT 1,
        node_write $TINY NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    /*
     * 2.8.2：条目的外链视频。
     *
     * 只存 URL 与解析出来的 provider / video_id，**不存 iframe HTML**：
     * 渲染时按白名单重新拼 embed 地址，库里就算被人塞了 <script> 也拼不出来。
     * 单独建表而不是在 entries 上放 JSON 列：一个条目可能有多个视频，
     * JSON 列得「读出来→改数组→整体写回」，两个管理员同时编辑会互相覆盖。
     */
    $tables['entry_videos'] = "CREATE TABLE IF NOT EXISTS {T}entry_videos (
        id $PK,
        entry_id $INT NOT NULL,
        group_id $INT NOT NULL DEFAULT 0,
        url {$VC(500)} NOT NULL,
        provider {$VC(16)} NOT NULL DEFAULT '',
        video_id {$VC(120)} NOT NULL DEFAULT '',
        title {$VC(255)} NULL,
        sort $INT NOT NULL DEFAULT 0,
        created_by $INT NULL,
        created_at $DT NULL
    )$ENG";

    /*
     * 系统级 Key（2.7.0）：给 Agent 读取/维护整个站点用，与 api_keys 完全分开。
     *
     * 为什么不复用 api_keys：那张表的 group_id 是 NOT NULL，语义是「这个 Key
     * 绑定某个知识库分组，能力 = Key 勾选 ∩ 用户在该组的权限」。系统 Key 没有
     * 分组概念，套进去只能塞个假分组 id，然后在 key_caps() 里到处加 if，
     * 迟早有一处漏掉就变成越权。
     *
     * 权限按领域分四块，每块各自读/写：sys=系统信息、src=源代码、cfg=配置参数、
     * usr=用户数据。通道也是分开的：ch_rest / ch_mcp 分别勾选——只想让 Agent
     * 通过 MCP 连、不给 REST 是常见需求（反之亦然）。
     *
     * allow_plain 控制敏感值（支付密钥、SMTP 密码、AI Key、密码哈希）是否给明文；
     * 关着的时候一律打码。打开后每次读明文都写 audit_log。
     */
    $tables['system_keys'] = "CREATE TABLE IF NOT EXISTS {T}system_keys (
        id $PK,
        name {$VC(120)} NOT NULL,
        key_prefix {$VC(24)} NOT NULL,
        key_hash {$VC(64)} NOT NULL,
        key_plain $TEXT NULL,
        note {$VC(500)} NULL,
        ch_rest $TINY NOT NULL DEFAULT 1,
        ch_mcp $TINY NOT NULL DEFAULT 0,
        sys_read $TINY NOT NULL DEFAULT 1,
        sys_write $TINY NOT NULL DEFAULT 0,
        src_read $TINY NOT NULL DEFAULT 0,
        src_write $TINY NOT NULL DEFAULT 0,
        cfg_read $TINY NOT NULL DEFAULT 0,
        cfg_write $TINY NOT NULL DEFAULT 0,
        usr_read $TINY NOT NULL DEFAULT 0,
        usr_write $TINY NOT NULL DEFAULT 0,
        allow_plain $TINY NOT NULL DEFAULT 0,
        expires_at $DT NULL,
        last_used_at $DT NULL,
        revoked $TINY NOT NULL DEFAULT 0,
        created_by $INT NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    $tables['entry_grams'] = "CREATE TABLE IF NOT EXISTS {T}entry_grams (
        id $PK,
        entry_id $INT NOT NULL,
        gram {$VC(8)} NOT NULL
    )$ENG";

    // 3.1.0 向量语义检索：条目向量（float32 小端二进制），见 app/vector.php
    $tables['entry_vectors'] = "CREATE TABLE IF NOT EXISTS {T}entry_vectors (
        id $PK,
        entry_id $INT NOT NULL,
        dim $INT NOT NULL DEFAULT 0,
        vec " . ($my ? 'LONGBLOB' : 'BLOB') . " NOT NULL,
        model {$VC(120)} NOT NULL DEFAULT '',
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    $tables['settings'] = "CREATE TABLE IF NOT EXISTS {T}settings (
        k {$VC(64)} NOT NULL PRIMARY KEY,
        v $TEXT NULL
    )$ENG";

    $tables['throttle'] = "CREATE TABLE IF NOT EXISTS {T}throttle (
        id $PK,
        bucket {$VC(80)} NOT NULL,
        ts $DT NULL
    )$ENG";

    $tables['email_codes'] = "CREATE TABLE IF NOT EXISTS {T}email_codes (
        id $PK,
        email {$VC(190)} NOT NULL,
        purpose {$VC(16)} NOT NULL,
        code_hash {$VC(64)} NOT NULL,
        uid $INT NULL,
        tries $INT NOT NULL DEFAULT 0,
        expires_at $DT NULL,
        used_at $DT NULL,
        ip {$VC(64)} NULL,
        created_at $DT NULL
    )$ENG";

    $tables['mail_log'] = "CREATE TABLE IF NOT EXISTS {T}mail_log (
        id $PK,
        to_email {$VC(190)} NULL,
        user_id $INT NULL,
        subject {$VC(200)} NULL,
        kind {$VC(32)} NULL,
        ok $TINY NOT NULL DEFAULT 0,
        error {$VC(500)} NULL,
        created_at $DT NULL
    )$ENG";

    $tables['audit_log'] = "CREATE TABLE IF NOT EXISTS {T}audit_log (
        id $PK,
        user_id $INT NULL,
        action {$VC(64)} NOT NULL,
        detail {$VC(1000)} NULL,
        ip {$VC(64)} NULL,
        created_at $DT NULL
    )$ENG";

    /* ---------- 1.7.0 文件存储 ---------- */

    // 存储平台。config 是加密后的 JSON（AK/SK 明文绝不落库）
    $tables['storage_providers'] = "CREATE TABLE IF NOT EXISTS {T}storage_providers (
        id $PK,
        name {$VC(60)} NOT NULL,
        driver {$VC(16)} NOT NULL,
        config $TEXT NULL,
        enabled $TINY NOT NULL DEFAULT 0,
        is_primary $TINY NOT NULL DEFAULT 0,
        sort $INT NOT NULL DEFAULT 0,
        status {$VC(16)} NULL DEFAULT 'new',
        last_check_at $DT NULL,
        last_error {$VC(500)} NULL,
        last_sync_at $DT NULL,
        created_at $DT NULL
    )$ENG";

    $tables['attachments'] = "CREATE TABLE IF NOT EXISTS {T}attachments (
        id $PK,
        group_id $INT NOT NULL,
        entry_id $INT NULL,
        name {$VC(255)} NULL,
        ext {$VC(16)} NULL,
        mime {$VC(80)} NULL,
        size $INT NOT NULL DEFAULT 0,
        sha256 {$VC(64)} NULL,
        object_key {$VC(255)} NOT NULL,
        created_by $INT NULL,
        created_at $DT NULL,
        status $TINY NOT NULL DEFAULT 1
    )$ENG";

    // 每个文件在每个平台上的副本状态，是「灾备同步」的事实来源
    $tables['attachment_replicas'] = "CREATE TABLE IF NOT EXISTS {T}attachment_replicas (
        id $PK,
        attachment_id $INT NOT NULL,
        provider_id $INT NOT NULL,
        object_key {$VC(255)} NOT NULL,
        state {$VC(12)} NOT NULL DEFAULT 'ok',
        size $INT NOT NULL DEFAULT 0,
        synced_at $DT NULL,
        last_error {$VC(500)} NULL
    )$ENG";

    /* ---------------- AI：模型 / 套餐 / 积分 / 调用日志 ---------------- */

    // 模型库：owner_id=0 是系统模型（管理员维护、按积分计费），>0 是用户自带的模型（订阅功能）
    $tables['ai_models'] = "CREATE TABLE IF NOT EXISTS {T}ai_models (
        id $PK,
        owner_id $INT NOT NULL DEFAULT 0,
        name {$VC(80)} NOT NULL,
        protocol {$VC(16)} NOT NULL DEFAULT 'openai',
        base_url {$VC(255)} NOT NULL,
        model_key {$VC(120)} NOT NULL,
        api_key $TEXT NULL,
        credits $INT NOT NULL DEFAULT 10,
        max_tokens $INT NOT NULL DEFAULT 2048,
        temperature {$VC(8)} NOT NULL DEFAULT '0.3',
        timeout $INT NOT NULL DEFAULT 120,
        note {$VC(255)} NULL,
        enabled $TINY NOT NULL DEFAULT 1,
        sort $INT NOT NULL DEFAULT 0,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    // 套餐：kind=credits 是积分包（一次性），monthly 是月付（解锁自带模型 + 每日额度）
    $tables['ai_plans'] = "CREATE TABLE IF NOT EXISTS {T}ai_plans (
        id $PK,
        name {$VC(80)} NOT NULL,
        kind {$VC(12)} NOT NULL DEFAULT 'credits',
        price_cents $INT NOT NULL DEFAULT 0,
        credits $INT NOT NULL DEFAULT 0,
        days $INT NOT NULL DEFAULT 30,
        custom_slots $INT NOT NULL DEFAULT 0,
        daily_calls $INT NOT NULL DEFAULT 0,
        all_models $TINY NOT NULL DEFAULT 1,
        enabled $TINY NOT NULL DEFAULT 1,
        sort $INT NOT NULL DEFAULT 0,
        note {$VC(255)} NULL,
        created_at $DT NULL
    )$ENG";

    // 用户已开通的套餐（月付看 expires_at，积分包是一次性入账后留档）
    $tables['user_plans'] = "CREATE TABLE IF NOT EXISTS {T}user_plans (
        id $PK,
        user_id $INT NOT NULL,
        plan_id $INT NOT NULL,
        kind {$VC(12)} NOT NULL DEFAULT 'monthly',
        credits_granted $INT NOT NULL DEFAULT 0,
        starts_at $DT NULL,
        expires_at $DT NULL,
        status $TINY NOT NULL DEFAULT 1,
        note {$VC(255)} NULL,
        created_at $DT NULL
    )$ENG";

    // 积分钱包：一个用户一行；余额变动一律走 credit_logs 留痕
    $tables['credit_wallets'] = "CREATE TABLE IF NOT EXISTS {T}credit_wallets (
        user_id $INT NOT NULL PRIMARY KEY,
        credits $INT NOT NULL DEFAULT 0,
        total_in $INT NOT NULL DEFAULT 0,
        total_out $INT NOT NULL DEFAULT 0,
        updated_at $DT NULL
    )$ENG";

    // 积分流水（正数入账、负数消耗），balance 记当时余额便于对账
    $tables['credit_logs'] = "CREATE TABLE IF NOT EXISTS {T}credit_logs (
        id $PK,
        user_id $INT NOT NULL,
        delta $INT NOT NULL,
        balance $INT NOT NULL DEFAULT 0,
        reason {$VC(24)} NOT NULL,
        model_id $INT NOT NULL DEFAULT 0,
        ref_type {$VC(24)} NULL,
        ref_id $INT NOT NULL DEFAULT 0,
        tokens_in $INT NOT NULL DEFAULT 0,
        tokens_out $INT NOT NULL DEFAULT 0,
        note {$VC(255)} NULL,
        created_at $DT NULL
    )$ENG";

    // 每次 AI 调用的审计记录（也用来统计每日次数）
    $tables['ai_calls'] = "CREATE TABLE IF NOT EXISTS {T}ai_calls (
        id $PK,
        user_id $INT NOT NULL,
        model_id $INT NOT NULL DEFAULT 0,
        model_name {$VC(80)} NULL,
        action {$VC(24)} NOT NULL DEFAULT 'chat',
        group_id $INT NOT NULL DEFAULT 0,
        entry_id $INT NOT NULL DEFAULT 0,
        tokens_in $INT NOT NULL DEFAULT 0,
        tokens_out $INT NOT NULL DEFAULT 0,
        credits $INT NOT NULL DEFAULT 0,
        latency_ms $INT NOT NULL DEFAULT 0,
        status {$VC(12)} NOT NULL DEFAULT 'ok',
        error {$VC(255)} NULL,
        created_at $DT NULL
    )$ENG";

    // 兑换码：kind=credits 加积分，kind=plan 开套餐
    $tables['redeem_codes'] = "CREATE TABLE IF NOT EXISTS {T}redeem_codes (
        id $PK,
        code {$VC(40)} NOT NULL,
        kind {$VC(12)} NOT NULL DEFAULT 'credits',
        credits $INT NOT NULL DEFAULT 0,
        plan_id $INT NOT NULL DEFAULT 0,
        max_uses $INT NOT NULL DEFAULT 1,
        used_count $INT NOT NULL DEFAULT 0,
        expires_at $DT NULL,
        enabled $TINY NOT NULL DEFAULT 1,
        batch {$VC(40)} NULL,
        created_by $INT NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    $tables['redeem_logs'] = "CREATE TABLE IF NOT EXISTS {T}redeem_logs (
        id $PK,
        code_id $INT NOT NULL,
        code {$VC(40)} NULL,
        user_id $INT NOT NULL,
        kind {$VC(12)} NOT NULL,
        credits $INT NOT NULL DEFAULT 0,
        plan_id $INT NOT NULL DEFAULT 0,
        created_at $DT NULL
    )$ENG";

    // 订单：manual=后台手动标记，redeem=兑换码，epay=在线支付（彩虹易支付）
    $tables['ai_orders'] = "CREATE TABLE IF NOT EXISTS {T}ai_orders (
        id $PK,
        user_id $INT NOT NULL,
        plan_id $INT NOT NULL DEFAULT 0,
        kind {$VC(12)} NOT NULL DEFAULT 'credits',
        amount_cents $INT NOT NULL DEFAULT 0,
        credits $INT NOT NULL DEFAULT 0,
        channel {$VC(16)} NOT NULL DEFAULT 'manual',
        pay_method {$VC(16)} NULL,
        out_trade_no {$VC(64)} NULL,
        transaction_id {$VC(64)} NULL,
        status {$VC(12)} NOT NULL DEFAULT 'pending',
        paid_at $DT NULL,
        refund_state {$VC(12)} NOT NULL DEFAULT 'none',
        refund_reason $TEXT NULL,
        refund_note {$VC(255)} NULL,
        refund_at $DT NULL,
        note {$VC(255)} NULL,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    // 支付事件流水：每次发起/回调/查单/退款都留一条，排查「钱付了没到账」全靠它
    $tables['pay_events'] = "CREATE TABLE IF NOT EXISTS {T}pay_events (
        id $PK,
        order_id $INT NOT NULL DEFAULT 0,
        out_trade_no {$VC(64)} NULL,
        kind {$VC(16)} NOT NULL DEFAULT 'notify',
        gateway {$VC(16)} NULL,
        sign_ok $TINY NOT NULL DEFAULT 0,
        amount_cents $INT NOT NULL DEFAULT 0,
        result {$VC(255)} NULL,
        payload $TEXT NULL,
        ip {$VC(45)} NULL,
        created_at $DT NULL
    )$ENG";

    // 定时任务（1.8.0 只建表与开关，调度器留给下一版）
    $tables['ai_tasks'] = "CREATE TABLE IF NOT EXISTS {T}ai_tasks (
        id $PK,
        user_id $INT NOT NULL,
        name {$VC(80)} NOT NULL,
        kind {$VC(24)} NOT NULL DEFAULT 'cron_polish',
        cron_expr {$VC(40)} NULL,
        model_id $INT NOT NULL DEFAULT 0,
        prompt $TEXT NULL,
        target $TEXT NULL,
        enabled $TINY NOT NULL DEFAULT 1,
        last_run_at $DT NULL,
        next_run_at $DT NULL,
        last_status {$VC(12)} NULL,
        last_result $TEXT NULL,
        created_at $DT NULL
    )$ENG";

    // AI 工作台：一次对话 = 一个 run；每条用户消息/模型输出/工具结果 = 一条 msg
    $tables['ai_agent_runs'] = "CREATE TABLE IF NOT EXISTS {T}ai_agent_runs (
        id $PK,
        user_id $INT NOT NULL,
        model_id $INT NOT NULL DEFAULT 0,
        title {$VC(80)} NOT NULL DEFAULT '新对话',
        status {$VC(12)} NOT NULL DEFAULT 'active',
        steps $INT NOT NULL DEFAULT 0,
        credits $INT NOT NULL DEFAULT 0,
        created_at $DT NULL,
        updated_at $DT NULL
    )$ENG";

    $tables['ai_agent_msgs'] = "CREATE TABLE IF NOT EXISTS {T}ai_agent_msgs (
        id $PK,
        run_id $INT NOT NULL,
        seq $INT NOT NULL DEFAULT 0,
        role {$VC(12)} NOT NULL DEFAULT 'user',
        content $TEXT NULL,
        tool_name {$VC(40)} NULL,
        tool_args $TEXT NULL,
        tool_result $TEXT NULL,
        ok $TINY NOT NULL DEFAULT 1,
        status {$VC(12)} NOT NULL DEFAULT 'ok',
        created_at $DT NULL
    )$ENG";

    // 同步任务：分批推进，可中断续跑
    $tables['storage_jobs'] = "CREATE TABLE IF NOT EXISTS {T}storage_jobs (
        id $PK,
        provider_id $INT NOT NULL,
        kind {$VC(12)} NOT NULL DEFAULT 'sync',
        state {$VC(12)} NOT NULL DEFAULT 'running',
        total $INT NOT NULL DEFAULT 0,
        done $INT NOT NULL DEFAULT 0,
        failed $INT NOT NULL DEFAULT 0,
        cursor $INT NOT NULL DEFAULT 0,
        cloud_copies $INT NOT NULL DEFAULT 0,
        relayed $INT NOT NULL DEFAULT 0,
        message {$VC(500)} NULL,
        started_at $DT NULL,
        finished_at $DT NULL
    )$ENG";

    if ($fresh) {
        $order = ['ai_agent_msgs', 'ai_agent_runs', 'pay_events', 'ai_tasks', 'ai_orders', 'redeem_logs', 'redeem_codes', 'ai_calls', 'credit_logs', 'credit_wallets', 'user_plans', 'ai_plans', 'ai_models', 'storage_jobs', 'attachment_replicas', 'attachments', 'storage_providers', 'mail_log', 'email_codes', 'audit_log', 'throttle', 'entry_versions', 'data_table_records', 'data_table_fields', 'entry_sheets', 'entry_grams', 'entry_vectors', 'doc_links', 'entry_videos', 'system_keys', 'api_key_entries', 'api_key_groups', 'api_keys', 'entries', 'group_user', 'groups', 'settings', 'users'];
        foreach ($order as $t) {
            $pdo->exec('DROP TABLE IF EXISTS ' . tbl($t));
        }
    }

    foreach ($tables as $name => $sql) {
        $pdo->exec(str_replace('{T}', db_prefix(), $sql));
    }

    $idx = [
        'CREATE INDEX IF NOT EXISTS {T}idx_gu_user ON {T}group_user (user_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_gu_group ON {T}group_user (group_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_entries_group ON {T}entries (group_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_sheet_entry ON {T}entry_sheets (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_dtf_entry ON {T}data_table_fields (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_dtr_entry ON {T}data_table_records (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_entries_kind ON {T}entries (kind)',
        'CREATE INDEX IF NOT EXISTS {T}idx_grams ON {T}entry_grams (gram)',
        'CREATE INDEX IF NOT EXISTS {T}idx_grams_entry ON {T}entry_grams (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_keys_hash ON {T}api_keys (key_hash)',
        'CREATE INDEX IF NOT EXISTS {T}idx_kg_key ON {T}api_key_groups (key_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_kg_group ON {T}api_key_groups (group_id)',
        // 条目级授权：唯一索引兼作「重复勾选幂等」的保障
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}idx_ke_uniq ON {T}api_key_entries (key_id, entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ke_entry ON {T}api_key_entries (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ev_entry ON {T}entry_videos (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ev_group ON {T}entry_videos (group_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_syskeys_hash ON {T}system_keys (key_hash)',
        'CREATE INDEX IF NOT EXISTS {T}idx_doclinks_doc ON {T}doc_links (doc_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_entries_qfp ON {T}entries (group_id, qfp)',
        'CREATE INDEX IF NOT EXISTS {T}idx_versions_entry ON {T}entry_versions (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_groups_owner ON {T}groups (owner_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_throttle ON {T}throttle (bucket, ts)',
        'CREATE INDEX IF NOT EXISTS {T}idx_users_email ON {T}users (email)',
        'CREATE INDEX IF NOT EXISTS {T}idx_codes_lookup ON {T}email_codes (email, purpose)',
        'CREATE INDEX IF NOT EXISTS {T}idx_maillog ON {T}mail_log (created_at)',
        'CREATE INDEX IF NOT EXISTS {T}idx_att_group ON {T}attachments (group_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_att_entry ON {T}attachments (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_rep_att ON {T}attachment_replicas (attachment_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_rep_prov ON {T}attachment_replicas (provider_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_jobs_prov ON {T}storage_jobs (provider_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ai_models_owner ON {T}ai_models (owner_id, enabled)',
        'CREATE INDEX IF NOT EXISTS {T}idx_credit_logs_user ON {T}credit_logs (user_id, id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ai_calls_user ON {T}ai_calls (user_id, created_at)',
        'CREATE INDEX IF NOT EXISTS {T}idx_user_plans_user ON {T}user_plans (user_id, status)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ai_orders_user ON {T}ai_orders (user_id, status)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ai_orders_no ON {T}ai_orders (out_trade_no)',
        'CREATE INDEX IF NOT EXISTS {T}idx_ai_orders_refund ON {T}ai_orders (refund_state)',
        'CREATE INDEX IF NOT EXISTS {T}idx_pay_events_order ON {T}pay_events (order_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_pay_events_time ON {T}pay_events (created_at)',
        'CREATE INDEX IF NOT EXISTS {T}idx_redeem_logs_user ON {T}redeem_logs (user_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_agent_runs_user ON {T}ai_agent_runs (user_id, updated_at)',
        'CREATE INDEX IF NOT EXISTS {T}idx_agent_msgs_run ON {T}ai_agent_msgs (run_id, seq)',
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}idx_vec_entry ON {T}entry_vectors (entry_id)',
        'CREATE INDEX IF NOT EXISTS {T}idx_vec_model ON {T}entry_vectors (model)',
    ];
    foreach ($idx as $sql) {
        try {
            $pdo->exec(str_replace('{T}', db_prefix(), $sql));
        } catch (Throwable $e) {
            // MySQL 5.x 不支持 CREATE INDEX IF NOT EXISTS，忽略重复索引错误
        }
    }

    // MySQL 下 username / slug 需要唯一约束（SQLite 用唯一索引也能实现）
    // 昵称也要唯一：MySQL 的 utf8mb4_unicode_ci 本身不区分大小写，SQLite 得显式 COLLATE NOCASE
    $uniq = [
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_users_username ON {T}users (username)',
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_users_uid ON {T}users (uid_code)',
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_groups_slug ON {T}groups (slug)',
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_gu ON {T}group_user (group_id, user_id)',
        'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_kg ON {T}api_key_groups (key_id, group_id)',
    ];
    $uniq[] = db_driver() === 'mysql'
        ? 'CREATE UNIQUE INDEX {T}uq_users_nick ON {T}users (display_name)'
        : 'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_users_nick ON {T}users (display_name COLLATE NOCASE)';
    $uniq[] = 'CREATE UNIQUE INDEX IF NOT EXISTS {T}uq_redeem_code ON {T}redeem_codes (code)';
    foreach ($uniq as $sql) {
        try {
            $pdo->exec(str_replace('{T}', db_prefix(), $sql));
        } catch (Throwable $e) {
        }
    }

    // 全新安装也要有默认的本地磁盘平台（老站升级由 migrations/1.7.0.php 补）
    try {
        $n = (int)$pdo->query('SELECT COUNT(*) FROM ' . tbl('storage_providers'))->fetchColumn();
        if ($n === 0) {
            insert_row('storage_providers', [
                'name' => '本地磁盘',
                'driver' => 'local',
                'config' => json_encode(['root' => 'storage/uploads'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'enabled' => 1,
                'is_primary' => 1,
                'sort' => 0,
                'status' => 'ok',
                'created_at' => now_str(),
            ]);
        }
        if (val('SELECT COUNT(*) FROM ' . tbl('settings') . ' WHERE k = ?', ['file_max_mb'], 0) == 0) {
            q('INSERT INTO ' . tbl('settings') . ' (k, v) VALUES (?, ?)', ['file_max_mb', '20']);
        }

        // 在线支付默认关闭：没填商户号与密钥之前，前台只显示兑换码
        foreach ([
            'pay_enabled'      => '0',
            'pay_gateway'      => 'epay',
            'pay_api'          => 'https://pay.cfxcc.cn',
            'pay_methods'      => 'alipay,wxpay',
            'pay_use_mapi'     => '1',
            'pay_title_prefix' => '知识库 · ',
        ] as $pk => $pv) {
            if (val('SELECT COUNT(*) FROM ' . tbl('settings') . ' WHERE k = ?', [$pk], 0) == 0) {
                q('INSERT INTO ' . tbl('settings') . ' (k, v) VALUES (?, ?)', [$pk, $pv]);
            }
        }

        // AI 套餐默认给两个样例（模型需要管理员自己填密钥，不预置假配置）
        if ((int)val('SELECT COUNT(*) FROM ' . tbl('ai_plans'), [], 0) === 0) {
            insert_row('ai_plans', [
                'name' => '积分包 · 1000', 'kind' => 'credits', 'price_cents' => 1000, 'credits' => 1000,
                'days' => 0, 'custom_slots' => 0, 'daily_calls' => 0, 'all_models' => 1,
                'enabled' => 1, 'sort' => 0, 'note' => '一次性到账，按模型单价扣积分', 'created_at' => now_str(),
            ]);
            insert_row('ai_plans', [
                'name' => '月付 · 专业版', 'kind' => 'monthly', 'price_cents' => 4900, 'credits' => 2000,
                'days' => 30, 'custom_slots' => 3, 'daily_calls' => 300, 'all_models' => 1,
                'enabled' => 1, 'sort' => 1, 'note' => '每月送 2000 积分，可加 3 个自有模型，每日 300 次', 'created_at' => now_str(),
            ]);
        }
        foreach ([['ai_enabled', '1'], ['ai_max_input', '8000'], ['agent_fetch_max_kb', '3000'], ['agent_fetch_ssl_verify', '1']] as $kv) {
            if (val('SELECT COUNT(*) FROM ' . tbl('settings') . ' WHERE k = ?', [$kv[0]], 0) == 0) {
                q('INSERT INTO ' . tbl('settings') . ' (k, v) VALUES (?, ?)', [$kv[0], $kv[1]]);
            }
        }
    } catch (Throwable $e) {
        // 老库结构还没迁移时忽略
    }

    /*
     * 3.0.0：全新安装时把「装好就有的那几个分组」的 path 补齐。
     *
     * 升级路径由 migrations/3.0.0.php 负责；这里是给 install.php 走的。
     * 少了它，新装的站点打开侧栏是空的——不是没建分组，是 path 为空导致
     * tree_descendant_ids() / 排序全部失效，看起来像数据丢了。
     * tree_path_repair() 幂等，重复调用无副作用。
     */
    try {
        if (function_exists('tree_path_repair')) {
            tree_path_repair();
        }
    } catch (Throwable $e) {
        // 表还没建全时忽略；安装流程后面会再调一次
    }
}

function setting_get(string $k, $default = null)
{
    $v = val('SELECT v FROM ' . tbl('settings') . ' WHERE k = ?', [$k], null);
    return $v === null ? $default : $v;
}

function setting_set(string $k, $v): void
{
    $exists = val('SELECT COUNT(*) FROM ' . tbl('settings') . ' WHERE k = ?', [$k], 0);
    if ($exists) {
        q('UPDATE ' . tbl('settings') . ' SET v = ? WHERE k = ?', [$v, $k]);
    } else {
        q('INSERT INTO ' . tbl('settings') . ' (k, v) VALUES (?, ?)', [$k, $v]);
    }
}

/** MCP 接入是否开放。默认开；1.5.0 之前没有这个设置项，读不到时也按开处理。 */
function mcp_enabled(): bool
{
    return setting_get('mcp_enabled', '1') !== '0';
}

function audit(string $action, string $detail = ''): void
{
    try {
        insert_row('audit_log', [
            'user_id'    => current_user()['id'] ?? null,
            'action'     => $action,
            'detail'     => mb_substr($detail, 0, 900),
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
            'created_at' => now_str(),
        ]);
    } catch (Throwable $e) {
    }
}

<?php
declare(strict_types=1);

/**
 * 3.0.0：分组 → 「库 / 组 / 列」三级树 + 宪章 + 节点级 Key 授权。
 *
 * 一、groups 加四列（parent_id / path / depth / charter / charter_updated_at）
 *
 *   最保守的升级路径：**所有现有分组都变成 depth=0 的「库」**。
 *   为什么不做「自动把前几个分组塞进一个库」这种猜测：现有站点的每个分组
 *   本来就是平级的知识库（一个群一个组），硬塞进一个新建的父库会让 URL、
 *   API Key 绑定、成员授权全部改变含义。让它们原样成为「库」，
 *   用户自己决定要不要建下级——升级当天线上行为零变化。
 *
 *   path 必须回填成 `/id/`，否则 tree_descendant_ids() 走 LIKE 前缀会一个都查不到
 *   （症状是「整棵树都搜不到东西」，但条目还在库里，很难自查）。回填后跑一次
 *   tree_path_repair() 兜底。
 *
 * 二、api_key_groups 加 node_read / node_write
 *
 *   老行的这两列必须回填成**与所属 Key 的全局开关一致**，不能默认 1/0。
 *   反例：某把 Key 是「只读 Key」（can_read=1, can_write=0），如果节点列默认
 *   node_write=1，升级后它突然能写了——这是权限放大，比功能损坏严重得多。
 *   所以用 UPDATE ... SELECT 按 key 的开关灌进去。
 *
 * 三、宪章（charter）
 *
 *   不需要额外建表，只是 groups 上的一列。空值表示这个节点没有宪章。
 *
 * 迁移自包含：只用 db_prefix() / db_driver() 这类早就存在的函数，
 * 不 require 3.0.0 新增的任何东西——升级时跑的是**站点上那份旧代码**。
 */
return function (PDO $pdo): void {
    $my = function_exists('db_driver') && db_driver() === 'mysql';
    $T  = function_exists('db_prefix') ? db_prefix() : '';

    $INT  = $my ? 'INT' : 'INTEGER';
    $TINY = $my ? 'TINYINT' : 'INTEGER';
    $TEXT = $my ? 'LONGTEXT' : 'TEXT';
    $VC   = fn(int $n) => $my ? "VARCHAR($n)" : 'TEXT';
    $DT   = $my ? 'DATETIME' : 'TEXT';

    /** 列是否存在。ALTER TABLE ADD COLUMN 在 MySQL 上不支持 IF NOT EXISTS。 */
    $colExists = static function (string $table, string $col) use ($pdo, $my, $T): bool {
        try {
            if ($my) {
                $st = $pdo->query("SHOW COLUMNS FROM {$T}{$table} LIKE " . $pdo->quote($col));
                return $st !== false && $st->fetch(PDO::FETCH_ASSOC) !== false;
            }
            foreach ($pdo->query("PRAGMA table_info({$T}{$table})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ((string)($r['name'] ?? '') === $col) {
                    return true;
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    };

    $addCol = static function (string $table, string $col, string $ddl) use ($pdo, $colExists, $T): void {
        if (!$colExists($table, $col)) {
            $pdo->exec("ALTER TABLE {$T}{$table} ADD COLUMN {$col} {$ddl}");
        }
    };

    /* ---------------- 一、groups 升级成树 ---------------- */

    $addCol('groups', 'parent_id', "$INT NOT NULL DEFAULT 0");
    $addCol('groups', 'path',      "{$VC(500)} NOT NULL DEFAULT ''");
    $addCol('groups', 'depth',     "$INT NOT NULL DEFAULT 0");
    $addCol('groups', 'charter',   "$TEXT NULL");
    $addCol('groups', 'charter_updated_at', "$DT NULL");

    // path / depth 建索引：读子树完全靠它，不建索引就是全表扫
    try {
        $pdo->exec("CREATE INDEX {$T}idx_g_path ON {$T}groups (path)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("CREATE INDEX {$T}idx_g_parent ON {$T}groups (parent_id)");
    } catch (Throwable $e) {
    }

    /*
     * 回填 path。老分组全是平级（parent_id=0, depth=0），所以 path 就是 `/id/`。
     * 这里不用 UPDATE ... SET path = '/' || id || '/'：SQLite 与 MySQL 的
     * 字符串拼接语法不同（|| vs CONCAT），逐行 UPDATE 两份驱动都能跑。
     */
    try {
        $rows = $pdo->query("SELECT id, path FROM {$T}groups")->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare("UPDATE {$T}groups SET path = ?, depth = 0, parent_id = 0 WHERE id = ?");
        foreach ($rows as $r) {
            $p = (string)($r['path'] ?? '');
            // 只补空的和明显错的；已经有合法 path 的不动（可能已经是建好的树）
            if ($p === '' || $p === '/' || strpos($p, '/') === false) {
                $st->execute(['/' . (int)$r['id'] . '/', (int)$r['id']]);
            }
        }
    } catch (Throwable $e) {
        // 回填失败不能让升级挂掉：安装后 tree_path_repair() 能修好
    }

    /* ---------------- 二、api_key_groups 节点级授权 ---------------- */

    $addCol('api_key_groups', 'node_read',  "$TINY NOT NULL DEFAULT 1");
    $addCol('api_key_groups', 'node_write', "$TINY NOT NULL DEFAULT 0");

    /*
     * 回填：让节点级开关等于所属 Key 的全局开关。
     *
     * 这一句是整个迁移里最要紧的：漏了它，只读 Key 会在升级后获得写权限。
     * 用相关子查询而不是 JOIN：SQLite 的 UPDATE ... FROM 支持有限（3.33+ 才有），
     * 宝塔上跑的可能还是老版本。
     */
    try {
        $pdo->exec("UPDATE {$T}api_key_groups SET
                        node_read  = (SELECT COALESCE(k.can_read, 1)  FROM {$T}api_keys k WHERE k.id = {$T}api_key_groups.key_id),
                        node_write = (SELECT COALESCE(k.can_write, 0) FROM {$T}api_keys k WHERE k.id = {$T}api_key_groups.key_id)
                    WHERE EXISTS (SELECT 1 FROM {$T}api_keys k2 WHERE k2.id = {$T}api_key_groups.key_id)");
    } catch (Throwable $e) {
        // 同上：key_caps() 对「节点列为空」有兜底（退回 Key 全局开关）
    }

    /* ---------------- 三、表格与数据表 ---------------- */
    $PKM = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}entry_sheets (id {$PKM}, entry_id {$INT} NOT NULL, sheet_name {$VC(120)} NOT NULL DEFAULT 'Sheet1', row_count {$INT} NOT NULL DEFAULT 20, col_count {$INT} NOT NULL DEFAULT 10, cells {$TEXT} NULL, created_at {$DT} NULL, updated_at {$DT} NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}data_table_fields (id {$PKM}, entry_id {$INT} NOT NULL, field_name {$VC(120)} NOT NULL, field_type {$VC(20)} NOT NULL DEFAULT 'text', field_options {$TEXT} NULL, sort {$INT} NOT NULL DEFAULT 0, created_at {$DT} NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}data_table_records (id {$PKM}, entry_id {$INT} NOT NULL, record_data {$TEXT} NULL, sort {$INT} NOT NULL DEFAULT 0, created_at {$DT} NULL, updated_at {$DT} NULL)");

    /* ---------------- 四、api_key_entries 条目级授权 ---------------- */

    /*
     * 3.0.0 新增表：单独勾某一篇文档 / 某一条问答。
     *
     * 迁移里必须自己 CREATE TABLE，不能指望 schema_install()：
     * 升级站点跑的是**旧版**的 db.php（schema_install 里还没有这张表），
     * 只靠 install.php 建表的话，升级完页面一访问这张表就报「表不存在」，
     * 而报错发生在 key_caps() 里，症状是「整把 Key 全都 401」。
     *
     * 索引也在这里建：唯一索引是「同一把 Key 重复勾同一条目」的幂等保障，
     * 漏了它，用户连点两次保存就会写出两行重复授权。
     */
    try {
        if ($my) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}api_key_entries (
                id INT AUTO_INCREMENT PRIMARY KEY,
                key_id INT NOT NULL,
                entry_id INT NOT NULL,
                node_read TINYINT NOT NULL DEFAULT 1,
                node_write TINYINT NOT NULL DEFAULT 0,
                created_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}api_key_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key_id INTEGER NOT NULL,
                entry_id INTEGER NOT NULL,
                node_read INTEGER NOT NULL DEFAULT 1,
                node_write INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NULL
            )");
        }
    } catch (Throwable $e) {
        // 建表失败也不能让升级挂掉；key_caps() 里对该表缺失有 try/catch 兜底
    }
    try {
        $pdo->exec("CREATE UNIQUE INDEX {$T}idx_ke_uniq ON {$T}api_key_entries (key_id, entry_id)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("CREATE INDEX {$T}idx_ke_entry ON {$T}api_key_entries (entry_id)");
    } catch (Throwable $e) {
    }
};

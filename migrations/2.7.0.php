<?php
declare(strict_types=1);

/**
 * 2.7.0：系统级 API Key。
 *
 * 给 Agent 读取/维护整个站点用（系统信息、源代码、配置参数、用户数据），
 * 与用户端「我的 API Key」（api_keys）**完全分开**：
 *   - 独立表 system_keys，独立前缀 kbsys_，独立管理页，独立鉴权链
 *   - 不复用 key_caps()：那套逻辑是「Key 勾选 ∩ 用户在该分组的权限」，
 *     api_keys.group_id 还是 NOT NULL。系统 Key 没有分组概念，硬塞会留越权口子。
 *
 * 为什么必须放迁移而不是只改 schema_install()：
 *   全新安装走 schema_install(true)，老站升级不会重跑建表。install.php 只标迁移
 *   已执行、不建表，所以**两边都要写**（migrations/1.8.0.php 的头注释就记着这条）。
 *
 * 升级时跑的是站点上那份旧代码，这里只用 db_prefix()/db_driver() 这种早就有的
 * 函数，不碰 2.7.0 新增的任何东西。
 */
return function (PDO $pdo): void {
    $my = function_exists('db_driver') && db_driver() === 'mysql';
    $T = function_exists('db_prefix') ? db_prefix() : '';

    $PK   = $my ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $INT  = $my ? 'INT' : 'INTEGER';
    $TINY = $my ? 'TINYINT' : 'INTEGER';
    $TEXT = $my ? 'LONGTEXT' : 'TEXT';
    $VC   = fn(int $n) => $my ? "VARCHAR($n)" : 'TEXT';
    $DT   = $my ? 'DATETIME' : 'TEXT';
    $ENG  = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // 字段清单必须与 app/db.php 的 $tables['system_keys'] 逐字一致，
    // 否则新装站和升级站会长成两副样子，后面按列取值的地方就会静默失败。
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}system_keys (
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
    )$ENG");

    try {
        $pdo->exec("CREATE INDEX {$T}idx_syskeys_hash ON {$T}system_keys (key_hash)");
    } catch (Throwable $e) {
        // 重复索引（或 MySQL 5.x 不支持 IF NOT EXISTS），忽略
    }
};
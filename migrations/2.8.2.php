<?php
declare(strict_types=1);

/**
 * 2.8.2：三处结构性变更一起做。
 *
 * 一、API Key 绑定多个分组（api_key_groups）
 *   api_keys.group_id 是 NOT NULL，语义是「一把 Key 只在一个分组里」。要支持多选，
 *   最省事的做法是把 group_id 改成存逗号分隔的串——但那样 key_caps() 里每条判定
 *   都得自己 split，而且「这把 Key 有没有 X 组权限」会退化成全表扫字符串。
 *   这里加连接表，一对多交给数据库，**group_id 保留不动**存主分组（见下）。
 *
 *   为什么保留 group_id 而不是直接删：
 *     - 老 Key 全是单分组，删列就得回填一遍，回填中途出错会让现有 Agent 集体失联；
 *     - 2.7.0 的 system_keys 头注释里写死过「api_keys.group_id 是 NOT NULL」这套语义，
 *       外面还有别的地方按它取值；
 *     - 保留它，key_caps() 就能「连接表为空 → 退回 group_id」，老 Key 一行不动也照常可用，
 *       回填只是让新老两条路径的数据一致，不是正确性的前提。
 *
 *   本次迁移把已有 Key 的 group_id 灌进连接表，两条路径从此一致。
 *
 * 二、条目外链视频（entry_videos）
 *   entries 表加一列放 JSON 数组也能存，但一个条目放几个视频、每个带标题和排序时，
 *   用 JSON 列就得「读出来 → 改数组 → 整体写回」，两个管理员同时编辑会互相覆盖。
 *   单独建表，增删都是单行操作。只存 URL 与解析结果，**不存 iframe HTML**——
 *   前端按白名单重新拼 embed 地址，库里就算被人塞了 script 也渲染不出来。
 *
 * 三、用户对外唯一 ID（users.uid_code）
 *   现有 users 只有自增 id。自增 id 可枚举（/u?id=1、2、3 顺着试），
 *   而「把分组迁移给另一个用户」需要用户之间互相报 ID，所以对外用的必须是随机码：
 *   u_ + 10 位 base32（去掉易混的 0/O/1/I），碰撞概率约 1/1.1e15，够用且短到能口头念。
 *   自增 id 仍然作为内部主键，不改任何外键。
 *
 * 迁移自包含：只用 db_prefix()/db_driver() 这种早就存在的函数，
 * 不 require 2.8.2 新增的任何东西——升级时跑的是**站点上那份旧代码**。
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

    /* ---------------- 一、Key 多分组连接表 ---------------- */

    // 字段清单必须与 app/db.php 的 $tables['api_key_groups'] 逐字一致
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}api_key_groups (
        id $PK,
        key_id $INT NOT NULL,
        group_id $INT NOT NULL,
        created_at $DT NULL
    )$ENG");

    try {
        $pdo->exec("CREATE INDEX {$T}idx_kg_key ON {$T}api_key_groups (key_id)");
    } catch (Throwable $e) {
        // 重复索引（或 MySQL 5.x 不支持 IF NOT EXISTS），忽略
    }
    try {
        $pdo->exec("CREATE INDEX {$T}idx_kg_group ON {$T}api_key_groups (group_id)");
    } catch (Throwable $e) {
    }
    // 同一把 Key 同一个分组只记一行。用唯一索引而不是靠代码去重：
    // 重复插一行不会让权限变大，但会让「这把 Key 绑了几个组」的计数虚高。
    try {
        $pdo->exec("CREATE UNIQUE INDEX {$T}uq_kg ON {$T}api_key_groups (key_id, group_id)");
    } catch (Throwable $e) {
    }

    // 老 Key 的单分组灌进连接表。INSERT ... SELECT 一次做完，
    // 重复执行靠唯一索引挡（SQLite 的 INSERT OR IGNORE / MySQL 的 IGNORE）。
    try {
        $verb = $my ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $pdo->exec("$verb INTO {$T}api_key_groups (key_id, group_id, created_at)
                    SELECT id, group_id, created_at FROM {$T}api_keys WHERE group_id > 0");
    } catch (Throwable $e) {
        // 唯一索引在 MySQL 5.x 上可能没建成功，退化成逐行判断
        try {
            $rows = $pdo->query("SELECT id, group_id, created_at FROM {$T}api_keys WHERE group_id > 0")->fetchAll(PDO::FETCH_ASSOC);
            $has = $pdo->prepare("SELECT COUNT(*) FROM {$T}api_key_groups WHERE key_id = ? AND group_id = ?");
            $ins = $pdo->prepare("INSERT INTO {$T}api_key_groups (key_id, group_id, created_at) VALUES (?,?,?)");
            foreach ($rows as $r) {
                $has->execute([(int)$r['id'], (int)$r['group_id']]);
                if ((int)$has->fetchColumn() === 0) {
                    $ins->execute([(int)$r['id'], (int)$r['group_id'], $r['created_at']]);
                }
            }
        } catch (Throwable $e2) {
            // 这里失败不该让整个升级挂掉：key_caps() 有「连接表为空退回 group_id」的兜底
        }
    }

    /* ---------------- 二、条目外链视频 ---------------- */

    $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}entry_videos (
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
    )$ENG");

    try {
        $pdo->exec("CREATE INDEX {$T}idx_ev_entry ON {$T}entry_videos (entry_id)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("CREATE INDEX {$T}idx_ev_group ON {$T}entry_videos (group_id)");
    } catch (Throwable $e) {
    }

    /* ---------------- 三、用户对外唯一 ID ---------------- */

    /**
     * ALTER TABLE ADD COLUMN 在 MySQL 上不支持 IF NOT EXISTS，重复执行会抛异常。
     * 这里靠「先查列在不在」判断，两种驱动都能用。
     */
    $colExists = static function (PDO $pdo, string $table, string $col, bool $my) use ($T): bool {
        try {
            if ($my) {
                $st = $pdo->query("SHOW COLUMNS FROM {$T}{$table} LIKE " . $pdo->quote($col));
                return $st !== false && $st->fetch(PDO::FETCH_ASSOC) !== false;
            }
            $rows = $pdo->query("PRAGMA table_info({$T}{$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                if ((string)($r['name'] ?? '') === $col) {
                    return true;
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    };

    if (!$colExists($pdo, 'users', 'uid_code', $my)) {
        $pdo->exec("ALTER TABLE {$T}users ADD COLUMN uid_code {$VC(24)} NULL");
    }

    try {
        $pdo->exec("CREATE UNIQUE INDEX {$T}uq_users_uid ON {$T}users (uid_code)");
    } catch (Throwable $e) {
        // 已有重复值或 MySQL 5.x 语法差异，忽略；代码层仍会保证唯一
    }

    /**
     * 回填。字母表刻意去掉 0/O/1/I/l，避免用户口头报 ID 时听错。
     * 回填失败的人不会被锁死：ensure_uid_code() 会在下次登录 / 展示时补一个。
     */
    try {
        $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
        $rows = $pdo->query("SELECT id FROM {$T}users WHERE uid_code IS NULL OR uid_code = ''")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $st = $pdo->prepare("UPDATE {$T}users SET uid_code = ? WHERE id = ?");
            $taken = [];
            foreach ($pdo->query("SELECT uid_code FROM {$T}users WHERE uid_code IS NOT NULL AND uid_code <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $taken[(string)$r['uid_code']] = true;
            }
            foreach ($rows as $r) {
                do {
                    $code = 'u_';
                    for ($i = 0; $i < 10; $i++) {
                        $code .= $alpha[random_int(0, strlen($alpha) - 1)];
                    }
                } while (isset($taken[$code]));
                $taken[$code] = true;
                $st->execute([$code, (int)$r['id']]);
            }
        }
    } catch (Throwable $e) {
        // 同上，交给 ensure_uid_code() 兜底
    }
};
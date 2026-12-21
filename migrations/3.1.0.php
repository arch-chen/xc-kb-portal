<?php
declare(strict_types=1);

/**
 * 3.1.0：向量语义检索（SQLite + 本地向量索引）。
 *
 * 新增 entry_vectors 表（带前缀时即 kb_entry_vectors）：
 *   entry_id  条目 id（唯一，随条目 upsert 更新）
 *   dim       向量维度
 *   vec       float32 小端二进制（pack('g*')）
 *   model     生成该向量时使用的模型名（换模型后旧向量不可比，检索自动跳过）
 *   created_at / updated_at
 *
 * 为什么放同库同表而不是外部向量库：
 *   - 升级零依赖：不需要额外服务、不需要扩展、SQLite/MySQL 都能跑；
 *   - 权限天然一致：向量查询与 entries 同库，权限范围直接沿用 scope_where；
 *   - 单库备份/迁移不丢索引。
 * 打分在 PHP 里做余弦；数据量再大可以换 sqlite-vss，接口不变。
 *
 * 迁移自包含：只用 db_prefix()/db_driver() 这类早就存在的函数，
 * 不 require 3.1.0 新增的任何东西——升级时跑的是**站点上那份旧代码**。
 */
return function (PDO $pdo): void {
    $my = function_exists('db_driver') && db_driver() === 'mysql';
    $T  = function_exists('db_prefix') ? db_prefix() : '';

    $INT  = $my ? 'INT' : 'INTEGER';
    $TEXT = $my ? 'LONGTEXT' : 'TEXT';
    $VC   = fn(int $n) => $my ? "VARCHAR($n)" : 'TEXT';
    $DT   = $my ? 'DATETIME' : 'TEXT';
    $ENG  = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    if ($my) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}entry_vectors (
            id INT AUTO_INCREMENT PRIMARY KEY,
            entry_id INT NOT NULL,
            dim INT NOT NULL DEFAULT 0,
            vec LONGBLOB NOT NULL,
            model VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NULL,
            updated_at DATETIME NULL
        ){$ENG}");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$T}entry_vectors (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entry_id INTEGER NOT NULL,
            dim INTEGER NOT NULL DEFAULT 0,
            vec BLOB NOT NULL,
            model TEXT NOT NULL DEFAULT '',
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");
    }
    // 唯一索引：同一 entry 只留一条向量（upsert 语义的数据库兜底）
    try {
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS {$T}idx_vec_entry ON {$T}entry_vectors (entry_id)");
    } catch (Throwable $e) {
        try {
            $pdo->exec("CREATE UNIQUE INDEX {$T}idx_vec_entry ON {$T}entry_vectors (entry_id)");
        } catch (Throwable $e2) {
        }
    }
    try {
        $pdo->exec("CREATE INDEX IF NOT EXISTS {$T}idx_vec_model ON {$T}entry_vectors (model)");
    } catch (Throwable $e) {
        try {
            $pdo->exec("CREATE INDEX {$T}idx_vec_model ON {$T}entry_vectors (model)");
        } catch (Throwable $e2) {
        }
    }

    /*
     * 向量配置的默认值写进 settings（幂等：已存在就不动）——
     * 存的是「显式默认」，不是逻辑必需：vec_cfg() 读不到时也有同样默认。
     * 写进来是为了后台状态面板能一眼看出配置项都存在。
     */
    $defaults = [
        'vec_enabled'   => '0',
        'vec_mode'      => 'auto',
        'vec_timeout'   => '30',
        'vec_weight'    => '0.5',
        'vec_min_score' => '0.35',
        'vec_chars'     => '2000',
    ];
    foreach ($defaults as $k => $v) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM {$T}settings WHERE k = ?");
            $st->execute([$k]);
            if ((int)$st->fetchColumn() === 0) {
                $pdo->prepare("INSERT INTO {$T}settings (k, v) VALUES (?, ?)")->execute([$k, $v]);
            }
        } catch (Throwable $e) {
            // settings 读失败也不能让升级挂掉
        }
    }
};

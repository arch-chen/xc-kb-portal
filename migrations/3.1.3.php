<?php
declare(strict_types=1);

/**
 * 3.1.3：API Key 可创建新知识库。
 *
 * api_keys 加一列 can_create_group（0/1，默认 0）。
 *   - 0：与旧版完全一致，这把 Key 只能读写已绑定的库/组/列/条目；
 *   - 1：允许这把 Key 通过 POST /v1/groups（或 MCP 的 kb_group_create）
 *     新建顶级知识库（库）。新建的库归该 Key 所属用户所有，并自动把这把 Key
 *     绑定为读写——否则 Agent 建完库自己却写不进去，需要再回后台编辑一次。
 *
 * 为什么不复用 can_write：can_write 是「能写已有内容」的开关，和「能新建
 * 一个容器」是两件事。把新建塞进 can_write 会让所有可写 Key 默认就能无限
 * 建库；反过来只给创建权限的 Key 又应该可以一个库都不绑。独立列语义最清楚。
 *
 * 迁移自包含：只用 db_prefix() / db_driver() 这类早就存在的函数。
 */
return function (PDO $pdo): void {
    $my = function_exists('db_driver') && db_driver() === 'mysql';
    $T  = function_exists('db_prefix') ? db_prefix() : '';
    $TINY = $my ? 'TINYINT' : 'INTEGER';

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

    if (!$colExists('api_keys', 'can_create_group')) {
        $pdo->exec("ALTER TABLE {$T}api_keys ADD COLUMN can_create_group {$TINY} NOT NULL DEFAULT 0");
    }
};

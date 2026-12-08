<?php
declare(strict_types=1);

/**
 * 检索：二字组倒排召回 + 命中数排序 + 字段加权。
 * 只依赖 entry_grams 索引表，SQLite / MySQL 表现一致。
 */

/**
 * 拼「这个范围能看哪些条目」的 WHERE 片段。
 *
 * 3.0.0 起，可见范围是两种东西的**并集**：
 *   1. 落在授权节点子树里的条目         e.group_id IN (...)
 *   2. 单独授权的条目（可能在范围外）    e.id IN (...)
 *
 * 为什么必须写成 OR 而不是先把白名单里的条目搬到节点集合里：
 * 白名单里的条目可能挂在完全没授权的节点下（「授权 组1 + 组2 里的文档A」）。
 * 把组2 加进节点集合就等于把组2 全部放开了，是权限放大。
 *
 * @param array $groupIds 已展开的节点 id 集合
 * @param array $entryIds 条目白名单（可空）
 * @return array{0:string,1:array} [where 片段（不含 AND 前缀）, 参数]
 */
function scope_where(array $groupIds, array $entryIds = []): array
{
    $groupIds = array_values(array_unique(array_filter(array_map('intval', $groupIds), static fn($g) => $g > 0)));
    $entryIds = array_values(array_unique(array_filter(array_map('intval', $entryIds), static fn($g) => $g > 0)));

    // 白名单先截断：一是防 SQL 过长，二是 2000 个 id 的 IN 在任何驱动上都不快，
    // 而「单独勾 2000 条」这个场景本身就不存在（用户勾不了那么多）。
    if (count($entryIds) > 500) {
        $entryIds = array_slice($entryIds, 0, 500);
    }

    if (!$groupIds && !$entryIds) {
        return ['1 = 0', []];   // 什么都不授权 = 什么都看不到，而不是「全放开」
    }
    if (!$entryIds) {
        $ph = implode(',', array_fill(0, count($groupIds), '?'));
        return ["e.group_id IN ($ph)", $groupIds];
    }
    if (!$groupIds) {
        $ph = implode(',', array_fill(0, count($entryIds), '?'));
        return ["e.id IN ($ph)", $entryIds];
    }
    $gph = implode(',', array_fill(0, count($groupIds), '?'));
    $eph = implode(',', array_fill(0, count($entryIds), '?'));
    return [
        "(e.group_id IN ($gph) OR e.id IN ($eph))",
        array_merge($groupIds, $entryIds),
    ];
}

/**
 * @param array $groupIds     授权节点（已展开子树）
 * @param array $entryWhitelist 单独授权的条目 id；与 $groupIds 取并集
 */
function search_entries(string $query, array $groupIds, string $kind = '', int $limit = 20, int $offset = 0, array $entryWhitelist = []): array
{
    $query = trim($query);
    if ($query === '' || (!$groupIds && !$entryWhitelist)) {
        return ['total' => 0, 'items' => []];
    }

    [$scopeSql, $scopeParams] = scope_where($groupIds, $entryWhitelist);

    $baseWhere = "e.status = 1 AND $scopeSql";
    $params = $scopeParams;
    if ($kind !== '') {
        $baseWhere .= ' AND e.kind = ?';
        $params[] = $kind;
    }

    $grams = text_grams($query);
    $hits = [];

    if ($grams) {
        // 单次最多 120 个检索单元，够用且避免 SQL 过长
        $grams = array_slice($grams, 0, 120);
        $gph = implode(',', array_fill(0, count($grams), '?'));
        $sql = "SELECT g.entry_id AS eid, COUNT(*) AS h
                FROM " . tbl('entry_grams') . " g
                INNER JOIN " . tbl('entries') . " e ON e.id = g.entry_id
                WHERE g.gram IN ($gph) AND $baseWhere
                GROUP BY g.entry_id";
        try {
            foreach (all($sql, array_merge($grams, $params)) as $r) {
                $hits[(int)$r['eid']] = (int)$r['h'];
            }
        } catch (Throwable $e) {
            $hits = [];
        }

        // 只命中一两个单元的结果太杂，按覆盖率筛一遍；筛完为空则保留原结果
        $need = max(1, (int)ceil(count($grams) * 0.34));
        if ($need > 1 && $hits) {
            $filtered = array_filter($hits, fn($h) => $h >= $need);
            if ($filtered) {
                $hits = $filtered;
            }
        }
    }

    // 召回为空时退回 LIKE（极短查询或拼音式输入）
    if (!$hits) {
        // like_term() 转义 % 与 _，否则搜「50%」在这里会变成全表命中
        $like = like_term($query);
        $sql = "SELECT e.id AS eid FROM " . tbl('entries') . " e
                WHERE $baseWhere AND (e.title LIKE ? ESCAPE '\\' OR e.question LIKE ? ESCAPE '\\' OR e.body LIKE ? ESCAPE '\\')";
        try {
            foreach (all($sql, array_merge($params, [$like, $like, $like])) as $r) {
                $hits[(int)$r['eid']] = 1;
            }
        } catch (Throwable $e) {
            $hits = [];
        }
    }

    if (!$hits) {
        return ['total' => 0, 'items' => []];
    }

    arsort($hits);
    $total = count($hits);
    $slice = array_slice($hits, $offset, $limit, true);

    $ids = array_keys($slice);
    if (!$ids) {
        return ['total' => $total, 'items' => []];
    }

    $iph = implode(',', array_fill(0, count($ids), '?'));
    $rows = all("SELECT * FROM " . tbl('entries') . " WHERE id IN ($iph)", $ids);
    $byId = [];
    foreach ($rows as $r) {
        $byId[(int)$r['id']] = $r;
    }

    $qLower = mb_strtolower($query, 'UTF-8');
    $items = [];
    foreach ($ids as $id) {
        $r = $byId[$id] ?? null;
        if (!$r) {
            continue;
        }
        $score = ($slice[$id] ?? 1) * 10;
        $q = mb_strtolower((string)$r['question'], 'UTF-8');
        $t = mb_strtolower((string)$r['title'], 'UTF-8');
        $b = mb_strtolower((string)$r['body'], 'UTF-8');
        if ($q !== '' && mb_strpos($q, $qLower, 0, 'UTF-8') !== false) {
            $score += 30;
        }
        if ($t !== '' && mb_strpos($t, $qLower, 0, 'UTF-8') !== false) {
            $score += 20;
        }
        if ($b !== '' && mb_strpos($b, $qLower, 0, 'UTF-8') !== false) {
            $score += 8;
        }
        $items[] = ['entry' => $r, 'score' => $score];
    }
    usort($items, fn($a, $b) => $b['score'] <=> $a['score']);

    return ['total' => $total, 'items' => $items];
}

/** 最近更新（主页用） */
function recent_entries(array $groupIds, int $limit = 8, array $entryWhitelist = []): array
{
    if (!$groupIds && !$entryWhitelist) {
        return [];
    }
    [$scopeSql, $scopeParams] = scope_where($groupIds, $entryWhitelist);
    return all(
        "SELECT e.* FROM " . tbl('entries') . " e WHERE e.status = 1 AND $scopeSql
         ORDER BY updated_at DESC, id DESC LIMIT $limit",
        $scopeParams
    );
}

function group_stats(array $groupIds): array
{
    if (!$groupIds) {
        return [];
    }
    $groupIds = array_map('intval', $groupIds);
    $ph = implode(',', array_fill(0, count($groupIds), '?'));
    $rows = all(
        "SELECT group_id, kind, COUNT(*) c FROM " . tbl('entries') . "
         WHERE status = 1 AND group_id IN ($ph) GROUP BY group_id, kind",
        $groupIds
    );
    $out = [];
    foreach ($rows as $r) {
        $gid = (int)$r['group_id'];
        $out[$gid][$r['kind']] = (int)$r['c'];
    }
    return $out;
}

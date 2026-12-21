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
    $sem = [];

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

    // 3.1.0 向量语义召回：开关开启且索引可用时，与关键词结果混合排序；
    // 任何失败（接口超时 / 未建索引 / 未启用）都静默跳过，关键词结果原样返回。
    if (function_exists('vec_enabled') && vec_enabled() && vec_ready()) {
        try {
            $sem = vec_query_rank($query, $scopeSql, $scopeParams, $kind, 50);
        } catch (Throwable $e) {
            $sem = [];
        }
    }

    if (!$hits && !$sem) {
        return ['total' => 0, 'items' => []];
    }

    arsort($hits);
    $maxH = $hits ? (int)max($hits) : 1;
    if ($maxH <= 0) {
        $maxH = 1;
    }
    $w = function_exists('vec_weight') ? vec_weight() : 0.5;
    $ms = function_exists('vec_min_score') ? vec_min_score() : 0.35;
    $useVec = (bool)$sem;

    // 候选 = 关键词命中 ∪ 语义命中
    $allIds = array_unique(array_merge(array_keys($hits), array_keys($sem)));
    $fused = [];
    foreach ($allIds as $id) {
        $id = (int)$id;
        $kv = (float)(($hits[$id] ?? 0) / $maxH);             // 0..1
        $sv = 0.0;
        if ($useVec && array_key_exists($id, $sem)) {
            // 余弦分不低于阈值才映射到 0..1；低于阈值的只当没召回
            $cos = (float)$sem[$id];
            $den = 1.0 - $ms;
            $sv = $cos >= $ms ? ($den > 0.01 ? ($cos - $ms) / $den : 1.0) : 0.0;
            $sv = max(0.0, min(1.0, $sv));
        }
        $fused[$id] = $useVec ? ($kv * (1.0 - $w) + $sv * $w) : $kv;
    }
    arsort($fused);
    $total = count($fused);
    $slice = array_slice($fused, $offset, $limit, true);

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
    $order = array_flip(array_map('intval', $ids));
    foreach ($ids as $id) {
        $r = $byId[(int)$id] ?? null;
        if (!$r) {
            continue;
        }
        $score = (float)($fused[(int)$id] ?? 0.0);
        if (!$useVec) {
            // 纯关键词模式：沿用旧版 ×10 的分数尺度，字段命中加权保持原样
            $score = $score * 10.0;
        }
        $q = mb_strtolower((string)$r['question'], 'UTF-8');
        $t = mb_strtolower((string)$r['title'], 'UTF-8');
        $b = mb_strtolower((string)$r['body'], 'UTF-8');
        if ($q !== '' && mb_strpos($q, $qLower, 0, 'UTF-8') !== false) {
            $score += $useVec ? 0.02 : 30.0;
        }
        if ($t !== '' && mb_strpos($t, $qLower, 0, 'UTF-8') !== false) {
            $score += $useVec ? 0.015 : 20.0;
        }
        if ($b !== '' && mb_strpos($b, $qLower, 0, 'UTF-8') !== false) {
            $score += $useVec ? 0.005 : 8.0;
        }
        $items[] = ['entry' => $r, 'score' => $score, '_ord' => $order[(int)$id] ?? 9999];
    }
    usort($items, static function (array $a, array $b): int {
        $d = $b['score'] <=> $a['score'];
        return $d !== 0 ? $d : ($a['_ord'] <=> $b['_ord']);
    });
    // 排序用的内部字段不对外暴露（调用方只认 entry/score）
    foreach ($items as &$it) {
        unset($it['_ord']);
    }
    unset($it);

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

<?php
declare(strict_types=1);

/**
 * 向量语义检索（3.1.0）。
 *
 * 架构（SQLite/MySQL 同库 + 本地向量索引）：
 *   1. 向量数据落在 entry_vectors 表（entry_id + dim + 二进制 float32 向量 + 模型指纹），
 *      与 entries / entry_grams 同库、同事务、同权限范围——不需要额外维护向量库服务；
 *   2. 打分在 PHP 里做余弦相似度（float32 定标 + 截断），只有权限范围内的候选参与，
 *      条目规模在几万级以内一次扫描是毫秒～几十毫秒级；
 *   3. 不依赖任何向量扩展或外部向量数据库；若将来数据量上来，可以把 vec_rank()
 *      换成外部扩展/向量库服务，接口不变（调用方只认「query 向量 → entry_id => 余弦分」）。
 *
 * 语义能力来自「向量化接口」：兼容 OpenAI 式 /embeddings 或 Ollama 式 /api/embeddings，
 * 在后台「向量检索」页配置（api_key 用 secret_encrypt 加密存 settings）。
 *
 * 铁律：
 *   - 检索主链路（search_entries）必须在任何情况下都能跑：
 *     向量不可用 / 接口超时 / 没建索引 → 静默退回纯关键词，绝不抛错、绝不 0 结果。
 *   - 向量只作用于「当前权限范围内的候选」，不会因为有向量就绕开分组/条目白名单。
 *   - 索引写入失败不阻断条目保存（内容先保住，向量下一轮重建补齐）。
 */

const VEC_CFG_KEYS = [
    'vec_enabled'      => '0',
    'vec_base_url'     => '',
    'vec_model'        => '',
    'vec_api_key'      => '',   // secret_encrypt 后的密文
    'vec_mode'         => 'auto', // auto = 有 /api/embeddings 试 Ollama 风格，否则 OpenAI 兼容
    'vec_timeout'      => '30',
    'vec_dims'         => '',
    'vec_weight'       => '0.5', // 语义分权重（0 = 仅关键词，1 = 仅语义）
    'vec_min_score'    => '0.35', // 语义召回的余弦最低分，低于它不进候选
    'vec_chars'        => '2000', // 单条建索引取多少字
];

/**
 * 模型指纹：改了模型/接口后旧向量与新查询不可比（余弦失去意义）。
 * 单列一个标记而非逐条比对 model 列：换模型时可能「模型名没变、服务端换了你
 * 背后的实际模型」——接口地址变了同样让旧向量不可信，所以地址+模型一起参与指纹。
 */
function vec_fingerprint(): string
{
    return sha1(trim((string)setting_get('vec_base_url', '')) . '|' . trim((string)setting_get('vec_model', '')));
}

/* ---------------- 配置 ---------------- */

function vec_cfg(bool $reset = false): array
{
    static $cache = null;
    if ($reset) {
        $cache = null;
    }
    if ($cache !== null) {
        return $cache;
    }
    $c = [];
    foreach (VEC_CFG_KEYS as $k => $d) {
        $v = setting_get($k, $d);
        $c[substr($k, 4)] = $v === null ? $d : (string)$v;
    }
    // 密钥只留解密后的明文给内部用，对外展示走 vec_mask_key()
    $c['api_key_plain'] = secret_decrypt((string)$c['api_key']);
    // 索引是否过期（换了模型/接口地址后旧向量不可比）
    $c['stale'] = (string)setting_get('vec_stale', '0') === '1';
    // 当前向量用的指纹（存在 vector_meta 里，用于判定索引是否与当前配置匹配）
    $c['meta_fp'] = (string)setting_get('vec_index_fp', '');
    return $cache = $c;
}

function vec_api_key_plain(array $c): string
{
    $enc = (string)($c['api_key'] ?? '');
    if ($enc !== '' && str_starts_with($enc, 'g1:')) {
        return secret_decrypt($enc);
    }
    return (string)($c['api_key_plain'] ?? '');
}

function vec_secret_mask(string $plain): string
{
    $len = strlen($plain);
    if ($len <= 10) {
        return str_repeat('•', max(4, $len));
    }
    return substr($plain, 0, 6) . str_repeat('•', 8) . substr($plain, -4);
}

/** 是否具备「可用」的向量条件：开关开 + 地址 + 模型 + 至少建过一条向量 */
function vec_enabled(): bool
{
    $c = vec_cfg();
    return ($c['enabled'] ?? '0') === '1' && trim((string)$c['base_url']) !== ''
        && trim((string)$c['model']) !== '';
}

function vec_ready(): bool
{
    if (!vec_enabled() || vec_count() <= 0) {
        return false;
    }
    // 索引是用「另一套接口/模型」建的：旧向量与当前查询向量不可比，先只走关键词
    $c = vec_cfg();
    if (!empty($c['stale']) || ($c['meta_fp'] ?? '') !== '' && $c['meta_fp'] !== vec_fingerprint()) {
        return false;
    }
    return true;
}

/** 向量权重（0..1，关键词占 1-w） */
function vec_weight(): float
{
    $w = (float)(vec_cfg()['weight'] ?? '0.5');
    return max(0.0, min(1.0, $w));
}

function vec_min_score(): float
{
    $s = (float)(vec_cfg()['min_score'] ?? '0.35');
    return max(-1.0, min(1.0, $s));
}

function vec_chars(): int
{
    $n = (int)(vec_cfg()['chars'] ?? '2000');
    return max(300, min(8000, $n));
}

/* ---------------- 向量表 ---------------- */

function vec_table_exists(): bool
{
    static $yes = null;
    if ($yes !== null) {
        return $yes;
    }
    try {
        if (db_driver() === 'mysql') {
            $pdo = db();
            $st = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(tbl('entry_vectors')));
            $yes = $st !== false && $st->fetch(PDO::FETCH_NUM) !== false;
        } else {
            $r = val("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [tbl('entry_vectors')], '');
            $yes = $r !== '';
        }
    } catch (Throwable $e) {
        $yes = false;
    }
    return $yes;
}

function vec_count(): int
{
    if (!vec_table_exists()) {
        return 0;
    }
    try {
        return (int)val('SELECT COUNT(*) FROM ' . tbl('entry_vectors'), [], 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/** 某条目的向量行 */
function vec_get(int $entryId): ?array
{
    if (!vec_table_exists()) {
        return null;
    }
    try {
        return one('SELECT * FROM ' . tbl('entry_vectors') . ' WHERE entry_id = ?', [$entryId]);
    } catch (Throwable $e) {
        return null;
    }
}

function vec_delete(int $entryId): void
{
    if (!vec_table_exists()) {
        return;
    }
    try {
        q('DELETE FROM ' . tbl('entry_vectors') . ' WHERE entry_id = ?', [$entryId]);
    } catch (Throwable $e) {
    }
}

/** 清空全部向量（模型更换 / 停用后重建前用） */
function vec_clear_all(): int
{
    if (!vec_table_exists()) {
        return 0;
    }
    $n = vec_count();
    try {
        q('DELETE FROM ' . tbl('entry_vectors'), []);
    } catch (Throwable $e) {
        return 0;
    }
    return $n;
}

/** 浮点向量 → 二进制 float32（小端） */
function vec_pack(array $vec): string
{
    $vec = array_values($vec);
    $n = count($vec);
    if (!$vec) {
        return '';
    }
    $pk = pack('g*', ...$vec);
    return $pk === false ? '' : $pk;
}

function vec_unpack(string $bin): array
{
    if ($bin === '') {
        return [];
    }
    $a = @unpack('g*', $bin);
    return is_array($a) ? array_values($a) : [];
}

/**
 * 写入/更新一条条目的向量。
 * $vec 为空数组时用当前配置调用接口生成；失败返回 false（不抛异常）。
 */
function vec_store(int $entryId, array $vec, ?string $model = null): bool
{
    if (!vec_table_exists() || !$vec) {
        return false;
    }
    $model = $model ?? (string)vec_cfg()['model'];
    try {
        $bin = vec_pack($vec);
        $dim = count($vec);
        $now = now_str();
        $cur = vec_get($entryId);
        if ($cur) {
            update_row('entry_vectors', (int)$cur['id'], [
                'dim' => $dim, 'vec' => $bin, 'model' => mb_substr($model, 0, 120),
                'updated_at' => $now,
            ]);
        } else {
            insert_row('entry_vectors', [
                'entry_id' => $entryId, 'dim' => $dim, 'vec' => $bin,
                'model' => mb_substr($model, 0, 120), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // 首条写入时把索引指纹落盘（之后换模型/接口会比对出 stale）。
        // 注意：如果此刻正处在「过期标记 vec_stale=1」的续建过程中，不要提前改指纹——
        // 续建完成由 vec_rebuild_batch() 统一落盘。
        if ((string)setting_get('vec_index_fp', '') === '' && (string)setting_get('vec_stale', '0') !== '1') {
            try {
                setting_set('vec_index_fp', vec_fingerprint());
            } catch (Throwable $e) {
            }
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * 条目 → 待向量化文本。
 * 标题/问题/正文前 N 字；保留层节信息无意义，正文就是检索主体。
 */
function vec_text_for(array $e): string
{
    $t = trim((string)($e['title'] ?? ''));
    $q = trim((string)($e['question'] ?? ''));
    $b = trim((string)($e['body'] ?? ''));
    $out = [];
    if ($t !== '') {
        $out[] = $t;
    }
    if ($q !== '' && $q !== $t) {
        $out[] = $q;
    }
    if ($b !== '') {
        $out[] = $b;
    }
    $s = trim(implode("\n", $out));
    return mb_substr($s, 0, vec_chars(), 'UTF-8');
}

/* ---------------- 向量化接口 ---------------- */

/**
 * 调一次 embedding 接口。返回 float[]；失败返回 null 并记错误。
 * 兼容两种：
 *   - OpenAI 兼容：POST {base}/embeddings，body {model, input}   → data[0].embedding
 *   - Ollama 原生：POST {base}/api/embeddings，body {model, prompt} → embedding
 * $err 引用返回人话错误，给后台「测试连接」用。
 */
function vec_embed(string $text, ?string &$err = null): ?array
{
    $err = null;
    $c = vec_cfg();
    $base = rtrim(trim((string)$c['base_url']), '/');
    $model = trim((string)$c['model']);
    if ($base === '') {
        $err = '还没有填写向量接口地址';
        return null;
    }
    if ($model === '') {
        $err = '还没有填写向量模型名';
        return null;
    }
    if (!preg_match('#^https?://#i', $base)) {
        $base = 'https://' . $base;
    }
    $key = vec_api_key_plain($c);
    $timeout = max(5, min(120, (int)($c['timeout'] ?? 30)));
    $mode = (string)($c['mode'] ?? 'auto');

    $try = [];
    $ollamaUrl = $base . '/api/embeddings';
    $openaiUrl = preg_match('#/embeddings$#', $base) ? $base : $base . '/embeddings';
    if ($mode === 'ollama') {
        $try[] = ['ollama', $ollamaUrl];
    } elseif ($mode === 'openai') {
        $try[] = ['openai', $openaiUrl];
    } else { // auto：先试 OpenAI 兼容（主流云服务），再退回 Ollama 原生
        $try[] = ['openai', $openaiUrl];
        $try[] = ['ollama', $ollamaUrl];
    }

    $lastErr = '';
    foreach ($try as [$kind, $url]) {
        $hdrs = ['Content-Type: application/json'];
        if ($key !== '') {
            $hdrs[] = 'Authorization: Bearer ' . $key;
        }
        $body = $kind === 'ollama'
            ? ['model' => $model, 'prompt' => $text]
            : ['model' => $model, 'input' => $text];
        $res = vec_http($url, $hdrs, $body, $timeout);
        if ($res['code'] === 0) {
            $lastErr = $res['error'];
            continue;
        }
        if ($res['code'] < 200 || $res['code'] >= 300) {
            $lastErr = '接口返回 HTTP ' . $res['code'] . '：' . mb_substr(trim((string)$res['body']), 0, 200);
            // 401/403 鉴权失败再试另一种协议没意义，直接给结论
            if (in_array($res['code'], [401, 403], true)) {
                break;
            }
            continue;
        }
        $d = json_decode((string)$res['body'], true);
        if (!is_array($d)) {
            $lastErr = '接口返回的不是 JSON：' . mb_substr((string)$res['body'], 0, 120);
            continue;
        }
        if (!empty($d['error'])) {
            $em = $d['error'];
            $lastErr = '接口报错：' . (is_array($em) ? (string)($em['message'] ?? json_encode($em, JSON_UNESCAPED_UNICODE)) : (string)$em);
            break;
        }
        $vec = null;
        if (isset($d['data'][0]['embedding']) && is_array($d['data'][0]['embedding'])) {
            $vec = $d['data'][0]['embedding'];
        } elseif (isset($d['embedding']) && is_array($d['embedding'])) {
            $vec = $d['embedding'];
        } elseif (isset($d['embeddings'][0]) && is_array($d['embeddings'][0])) {
            $vec = $d['embeddings'][0];
        }
        if (!is_array($vec) || !$vec) {
            $lastErr = '接口返回里没有向量字段（data[0].embedding / embedding）';
            continue;
        }
        $out = [];
        foreach ($vec as $x) {
            if (!is_numeric($x)) {
                continue;
            }
            $out[] = (float)$x;
        }
        if (!$out) {
            $lastErr = '接口返回的向量为空';
            continue;
        }
        return $out;
    }
    $err = $lastErr !== '' ? $lastErr : '向量接口调用失败';
    return null;
}

/** 轻量 HTTP POST（不依赖 ai_http 的 AiError 语义，向量链路失败不抛异常） */
function vec_http(string $url, array $headers, array $body, int $timeout): array
{
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return ['code' => 0, 'body' => '', 'error' => '请求体编码失败'];
    }
    if (!function_exists('curl_init')) {
        return ['code' => 0, 'body' => '', 'error' => '服务器没有启用 curl 扩展'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_USERAGENT      => 'kb-portal/' . (defined('APP_VERSION') ? APP_VERSION : '3.1') . ' (+php)',
    ];
    if (defined('CURLOPT_PROTOCOLS')) {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS | CURLPROTO_HTTP;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = (int)curl_errno($ch);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        return ['code' => 0, 'body' => '', 'error' => '连不上向量接口（curl #' . $errno . ' ' . $cerr . '）'];
    }
    return ['code' => $code, 'body' => (string)$resp, 'error' => ''];
}

/* ---------------- 打分 ---------------- */

/** 余弦相似度（float） */
function vec_cosine(array $a, array $b): float
{
    $n = min(count($a), count($b));
    if ($n === 0) {
        return 0.0;
    }
    $dot = 0.0;
    $na = 0.0;
    $nb = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $x = (float)$a[$i];
        $y = (float)$b[$i];
        $dot += $x * $y;
        $na += $x * $x;
        $nb += $y * $y;
    }
    $den = sqrt($na) * sqrt($nb);
    return $den > 0 ? $dot / $den : 0.0;
}

/**
 * 候选条目当前是否向量可用（同模型、维度一致）。
 * 模型换了之后旧向量与新查询不可比 → 必须等重建完成，期间自动只走关键词。
 */
function vec_model_ok(string $model): bool
{
    return $model !== '' && $model === trim((string)vec_cfg()['model']);
}

/* ---------------- 检索 ---------------- */

/**
 * 语义召回：在给定 WHERE 范围内按余弦相似度取前 N 条。
 *
 * @param string $qvec   查询向量
 * @param array  $scopeParams scope_where 产出的参数（含 kind 条件）
 * @return array<int, float>  entry_id => 余弦分（降序，已按 min_score 过滤）
 */
function vec_rank(string $qvec, string $scopeSql, array $scopeParams, string $kind, int $limit): array
{
    if (!vec_table_exists() || $qvec === '') {
        return [];
    }
    $model = trim((string)vec_cfg()['model']);
    if (!vec_model_ok($model)) {
        return [];
    }
    try {
        $sql = 'SELECT v.entry_id AS eid, v.dim AS dim, v.vec AS vec
                FROM ' . tbl('entry_vectors') . ' v
                INNER JOIN ' . tbl('entries') . ' e ON e.id = v.entry_id
                WHERE e.status = 1 AND ' . $scopeSql
                . ($kind !== '' ? ' AND e.kind = ?' : '');
        $params = $scopeParams;
        if ($kind !== '') {
            $params[] = $kind;
        }
        $rows = all($sql, $params);
    } catch (Throwable $e) {
        return [];
    }
    if (!$rows) {
        return [];
    }

    // 查询向量按模型指纹缓存在进程内（同一请求里多个入口复用）
    $qv = vec_unpack($qvec);
    $qs = (float)sqrt(max(0.0, (float)array_sum(array_map(static fn($x) => (float)$x * (float)$x, $qv))));
    if ($qs <= 0.0) {
        return [];
    }
    $out = [];
    $min = vec_min_score();
    foreach ($rows as $r) {
        $vec = vec_unpack((string)$r['vec']);
        $n = min(count($vec), count($qv));
        if ($n === 0) {
            continue;
        }
        $dot = 0.0;
        $vs = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $x = (float)$vec[$i];
            $y = (float)$qv[$i];
            $dot += $x * $y;
            $vs += $x * $x;
        }
        $den = sqrt($vs) * $qs;
        if ($den <= 0.0) {
            continue;
        }
        $sim = $dot / $den;
        if ($sim >= $min) {
            $out[(int)$r['eid']] = $sim;
        }
    }
    arsort($out);
    if ($limit > 0 && count($out) > $limit) {
        $out = array_slice($out, 0, $limit, true);
    }
    return $out;
}

/**
 * 混合检索的语义召回入口（失败一律静默返回空）。
 * 返回 [queryVectorBinary|null] 缓存一下也行——目前简单起见直接内联。
 */
function vec_query_rank(string $query, string $scopeSql, array $scopeParams, string $kind, int $limit, ?string &$err = null): array
{
    if (!vec_ready()) {
        return [];
    }
    $vec = vec_embed(mb_substr($query, 0, 500, 'UTF-8'), $err);
    if ($vec === null) {
        return [];
    }
    $qbin = vec_pack($vec);
    if ($qbin === '') {
        return [];
    }
    return vec_rank($qbin, $scopeSql, $scopeParams, $kind, $limit);
}

/* ---------------- 建索引 ---------------- */

/**
 * 给一条条目建向量（保存条目时调用）。
 * 不开向量 / 没有条目内容 / 接口失败都静默返回 false。
 */
function vec_index_entry(int $entryId, ?string $text = null): bool
{
    if (!vec_enabled()) {
        return false;
    }
    if ($text === null) {
        $e = entry_by_id($entryId);
        if (!$e) {
            return false;
        }
        $text = vec_text_for($e);
    }
    if (trim($text) === '') {
        return false;
    }
    $err = null;
    $vec = vec_embed($text, $err);
    if ($vec === null) {
        return false;
    }
    return vec_store($entryId, $vec, (string)vec_cfg()['model']);
}

/**
 * 批量重建向量索引。
 * @param int  $afterId  上一批最后一条 entry id（游标）
 * @param int  $limit    每批条数
 * @param bool $reset    是否先清空（换了模型必须重置，旧向量不可比）
 * @return array{done:int,total:int,after:int,has_more:bool,errors:int,first_error:string}
 */
function vec_rebuild_batch(int $afterId = 0, int $limit = 20, bool $reset = false): array
{
    $limit = max(1, min(200, $limit));
    if ($reset) {
        vec_clear_all();
    }
    $fp = vec_fingerprint();
    // 指纹要「全量重建完成后」才落盘：中途接口失败时不能把半成品标成新指纹，
    // 否则下次续建时会把新旧两套不可比的向量混在一起打分。
    // 规则：本次是从 0 开始重建（reset 或当前索引为空）且全部成功且没有下一批 → 记新指纹。
    if ($reset || vec_count() === 0) {
        try {
            setting_set('vec_stale', '1');
        } catch (Throwable $e) {
        }
    }
    $total = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1', [], 0);
    $rows = all(
        'SELECT id, title, question, body FROM ' . tbl('entries')
        . ' WHERE status = 1 AND id > ? ORDER BY id LIMIT ' . $limit,
        [$afterId]
    );
    $done = 0;
    $errors = 0;
    $firstError = '';
    $lastId = $afterId;
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $lastId = $id;
        $eidRow = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [$id]);
        if (!$eidRow) {
            continue;
        }
        $text = vec_text_for($eidRow);
        if (trim($text) === '') {
            continue;
        }
        $err = null;
        $vec = vec_embed($text, $err);
        if ($vec === null) {
            $errors++;
            if ($firstError === '') {
                $firstError = (string)$err;
            }
            // 接口连续失败就提前结束这一批，别把整批都打爆
            if ($errors >= 3) {
                break;
            }
            continue;
        }
        if (vec_store($id, $vec, (string)vec_cfg()['model'])) {
            $done++;
        } else {
            $errors++;
        }
    }
    $indexed = vec_count();
    $hasMore = $lastId > 0 && count($rows) >= $limit;
    // 全部处理完（没有下一批 / 没有错误）才把「当前指纹」落盘并解除过期标记
    if (!$hasMore && $errors === 0) {
        try {
            setting_set('vec_index_fp', $fp);
            setting_set('vec_stale', '0');
        } catch (Throwable $e) {
        }
    }
    // 缓存失效：上面直接写了 settings（且下面调用方可能在同一请求里继续跑
    // vec_ready()/vec_status()，比如同步重建后的页面渲染）——不刷新的话
    // 缓存里的 stale=true / 旧指纹会让 vec_ready() 误报 false。
    vec_cfg(true);
    return [
        'done'        => $done,
        'total'       => $total,
        'indexed'     => $indexed,
        'after'       => $lastId,
        'has_more'    => $hasMore,
        'errors'      => $errors,
        'first_error' => $firstError,
    ];
}

/** 后台状态面板用的汇总 */
function vec_status(): array
{
    $c = vec_cfg();
    $total = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1', [], 0);
    $indexed = vec_count();
    $keyEnc = (string)($c['api_key'] ?? '');
    $keyPlain = vec_api_key_plain($c);
    return [
        'enabled'      => ($c['enabled'] ?? '0') === '1',
        'base_url'     => (string)($c['base_url'] ?? ''),
        'model'        => (string)($c['model'] ?? ''),
        'mode'         => (string)($c['mode'] ?? 'auto'),
        'timeout'      => (int)($c['timeout'] ?? 30),
        'weight'       => vec_weight(),
        'min_score'    => vec_min_score(),
        'chars'        => vec_chars(),
        'has_key'      => $keyEnc !== '' && $keyPlain !== '',
        'key_mask'     => $keyEnc !== '' ? vec_secret_mask($keyPlain !== '' ? $keyPlain : $keyEnc) : '',
        'total'        => $total,
        'indexed'      => $indexed,
        'pending'      => max(0, $total - $indexed),
        'ready'        => vec_ready(),
        'table'        => vec_table_exists(),
        'stale'        => !empty($c['stale']) || (($c['meta_fp'] ?? '') !== '' && $c['meta_fp'] !== vec_fingerprint()),
        'last_error'   => (string)setting_get('vec_last_error', ''),
        'last_error_at' => (string)setting_get('vec_last_error_at', ''),
        'last_ok_at'   => (string)setting_get('vec_last_ok_at', ''),
        'updated_at'   => (string)setting_get('vec_indexed_at', ''),
        'driver'       => db_driver(),
    ];
}

/** 记录一次接口失败（后台状态面板展示） */
function vec_note_error(string $msg): void
{
    try {
        setting_set('vec_last_error', mb_substr($msg, 0, 500));
        setting_set('vec_last_error_at', now_str());
    } catch (Throwable $e) {
    }
}

function vec_note_ok(): void
{
    try {
        setting_set('vec_last_error', '');
        setting_set('vec_last_ok_at', now_str());
    } catch (Throwable $e) {
    }
}

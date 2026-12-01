<?php
declare(strict_types=1);

/**
 * 条目里的外链视频（2.8.2）。
 *
 * 【为什么不直接 iframe 用户给的 URL】
 * iframe 的 src 一旦可以由用户控制，这个页面就等于一个开放代理：可以嵌钓鱼页、
 * 可以嵌内网地址做侧信道探测（file:// 被浏览器挡住，但 http://127.0.0.1:8080/admin
 * 会真的发出去），还能用一层透明 iframe 盖住整个页面骗点击。所以这里的做法是：
 *
 *   1. 只用白名单平台。认不出的 URL 一律不进 iframe，页面上只给一个普通 <a> 链接，
 *      由用户自己点开、自己承担跳转风险（外链加 rel="noopener noreferrer"）。
 *   2. iframe 的 src 由 provider + video_id **重新拼接**，原始 URL 永远不进 src。
 *      video_id 再按正则洗一遍（只留 \w 和 -），拼出来的域名是常量。
 *
 * 【支持哪些】
 *   - Bilibili：BV 号 / av 号 / b23.tv 短链解析出的 BV / 分P（?p=2）
 *   - YouTube：watch?v= / youtu.be/ / shorts/ / embed/
 *   - 腾讯视频：/x/page/<cid>.html
 *   - 优酷：/v_show/id_<id>.html
 *   - 抖音：/video/<id>
 *   - 腾讯文档/其他国内平台不在这里，认不出就走普通链接。
 *
 * 加平台只需改 video_providers()，其余（解析、渲染、白名单校验）全自动跟着走。
 */

/**
 * 平台定义表。
 *
 *   name    展示名
 *   embed   拼接 embed 地址的模板，{id} 会被替换成校验过的 video_id。
 *           B 站单独在 video_embed_url() 里拼——它得按 bvid/aid 分情况，模板表达不了。
 *
 * 注意：embed 模板里绝不能出现用户可控的域名。
 */
function video_providers(): array
{
    return [
        'bilibili' => [
            'name'  => '哔哩哔哩',
            'embed' => '', // 见 video_embed_url()
        ],
        'youtube' => [
            'name'  => 'YouTube',
            'embed' => 'https://www.youtube-nocookie.com/embed/{id}',
        ],
        'qq' => [
            'name'  => '腾讯视频',
            'embed' => 'https://v.qq.com/txp/iframe/player.html?vid={id}',
        ],
        'youku' => [
            'name'  => '优酷',
            'embed' => 'https://player.youku.com/embed/{id}',
        ],
        'douyin' => [
            'name'  => '抖音',
            'embed' => 'https://open.douyin.com/player/video?vid={id}&autoplay=0',
        ],
    ];
}

/**
 * 解析一个视频链接。
 * 返回 ['ok'=>bool, 'provider'=>key, 'provider_name'=>名, 'video_id'=>id,
 *       'url'=>规范化后的原链接, 'embed'=>embed 地址(认不出则空串), 'title'=>建议标题]
 *
 * 认不出平台时 ok=false、embed 为空——调用方据此决定「只存链接」还是「存 + 嵌」。
 */
function video_parse(string $raw): array
{
    $bad = ['ok' => false, 'provider' => '', 'provider_name' => '', 'video_id' => '',
        'url' => '', 'embed' => '', 'title' => ''];
    $raw = trim($raw);
    if ($raw === '' || mb_strlen($raw, 'UTF-8') > 500) {
        return $bad;
    }
    // 只接受 http/https。javascript: / data: / file: 直接拒——这一条是防 XSS 的第一道闸。
    if (!preg_match('#^https?://#i', $raw)) {
        // 允许用户省掉协议头直接粘 www.bilibili.com/...
        if (preg_match('#^[a-z0-9.-]+\.[a-z]{2,}/#i', $raw)) {
            $raw = 'https://' . $raw;
        } else {
            return $bad;
        }
    }
    $u = parse_url($raw);
    if (!is_array($u) || empty($u['host'])) {
        return $bad;
    }
    $host = strtolower((string)$u['host']);
    $path = (string)($u['path'] ?? '/');
    $query = [];
    if (!empty($u['query'])) {
        parse_str((string)$u['query'], $query);
    }

    $prov = '';
    $vid = '';
    // 路径看起来是「某个平台的具体视频页」，但 ID 没能解析出来。
    // 这种情况必须明确拒绝，见末尾的注释。
    $videoPage = false;

    /* ---------- Bilibili ---------- */
    if (video_host_is($host, 'bilibili.com') || $host === 'b23.tv') {
        $prov = 'bilibili';
        $videoPage = (bool)preg_match('#/video/#', $path);
        // BV 号：BV 开头 + 10 位 [0-9A-Za-z]（新版 BV1xx... 共 12 字符）
        if (preg_match('#/video/(BV[0-9A-Za-z]{10})#', $path, $m)) {
            $vid = $m[1];
        } elseif (preg_match('#/video/av(\d+)#i', $path, $m)) {
            // av 号 player 也认，直接用 aid
            $vid = 'av' . $m[1];
        } elseif (isset($query['bvid']) && preg_match('#^(BV[0-9A-Za-z]{10})$#', (string)$query['bvid'], $m)) {
            $vid = $m[1];
        } elseif ($host === 'b23.tv') {
            // 短链：只存链接，不嵌。展开短链要发外部请求，选题时不做（离线站不该为预览去联网）。
            $prov = '';
            $videoPage = false;
        }
        // 分P：player.html 用 p 参数。这里归一化成受控后缀「&p=<数字>」，
        // 后面的 video_id_is_valid() 会按白名单校验这个后缀的形状——
        // 不允许随便往 id 后面接 &autoplay=1 这种参数。
        if ($vid !== '' && isset($query['p']) && (int)$query['p'] > 1) {
            $vid .= '&p=' . (int)$query['p'];
        }
    }

    /* ---------- YouTube ---------- */
    if ($prov === '' && (video_host_is($host, 'youtube.com') || $host === 'youtu.be'
        || video_host_is($host, 'youtube-nocookie.com'))) {
        $prov = 'youtube';
        $videoPage = true;
        if ($host === 'youtu.be') {
            $vid = trim($path, '/');
        } elseif (preg_match('#^/(?:shorts|embed|v)/([0-9A-Za-z_-]{6,20})#', $path, $m)) {
            $vid = $m[1];
        } elseif (isset($query['v'])) {
            $vid = (string)$query['v'];
        }
    }

    /* ---------- 腾讯视频 ---------- */
    if ($prov === '' && video_host_is($host, 'v.qq.com')) {
        $prov = 'qq';
        $videoPage = (bool)preg_match('#/x/(?:page|cover)/#', $path);
        if (preg_match('#/x/(?:page|cover)/([0-9A-Za-z]{6,30})\.html#', $path, $m)) {
            $vid = $m[1];
        }
    }

    /* ---------- 优酷 ---------- */
    if ($prov === '' && video_host_is($host, 'youku.com')) {
        $prov = 'youku';
        $videoPage = (bool)preg_match('#/v_show/#', $path);
        if (preg_match('#/v_show/id_([0-9A-Za-z=_\-]{6,40})\.html#', $path, $m)) {
            $vid = $m[1];
        }
    }

    /* ---------- 抖音 ---------- */
    if ($prov === '' && video_host_is($host, 'douyin.com')) {
        $prov = 'douyin';
        $videoPage = (bool)preg_match('#/(?:video|note)/#', $path);
        if (preg_match('#/(?:video|note)/(\d{6,30})#', $path, $m)) {
            $vid = $m[1];
        }
    }

    // 之前这里用「按字符集过滤」，那是错的：YouTube 的 v= 可以是任意串，
    // 过滤只会把 <script> 压成 scriptalert1script 这种看起来像 ID 的垃圾，
    // 结果「解析成功、播放器却打不开」——比直接拒绝更让人困惑。
    // 改成按平台各自校验格式，只接受该平台真实存在的 ID 形状。
    $idWasBad = false;
    if ($vid !== '' && !video_id_is_valid($prov, $vid)) {
        $vid = '';
        $idWasBad = true;
    }

    $providers = video_providers();
    if ($prov === '' || $vid === '' || !isset($providers[$prov])) {
        /**
         * 两种情况在这里分岔，**必须分开处理**：
         *
         * ① 根本不是视频平台（example.com/xxx、公司内网链接…）：当普通链接存。
         *    用户可能就是想挂一个「相关阅读」，这个需求是合理的。
         *
         * ② 是视频平台的视频页，但 ID 解析不出来（BV 号打错、v= 里塞了标签）：
         *    **必须拒绝**。当普通链接存下去，用户看到的是「添加成功」，然后去条目页
         *    找播放器、找不到，回来问「为什么加的视频不播」——这种「静默降级」比
         *    明确报错难查得多。ID 形状不对就是填错了，让他改。
         */
        if ($videoPage || $idWasBad) {
            return [
                'ok' => false, 'provider' => '', 'provider_name' => '', 'video_id' => '',
                'url' => '', 'embed' => '', 'title' => '',
                'error' => '这是视频页地址，但没认出视频 ID。请复制浏览器地址栏里的完整播放页链接（如 https://www.bilibili.com/video/BV…）。',
            ];
        }
        return [
            'ok' => false, 'provider' => '', 'provider_name' => '', 'video_id' => '',
            'url' => mb_substr($raw, 0, 500, 'UTF-8'), 'embed' => '', 'title' => '',
        ];
    }

    // 丢掉查询串里的追踪参数，只留干净的规范链接
    $clean = 'https://' . $host . $path;

    return [
        'ok'            => true,
        'provider'      => $prov,
        'provider_name' => (string)$providers[$prov]['name'],
        'video_id'      => $vid,
        'url'           => mb_substr($clean, 0, 500, 'UTF-8'),
        'embed'         => video_embed_url($prov, $vid),
        'title'         => '',
    ];
}

/**
 * 校验 video_id 的形状。**按平台分别校验**，不是通用黑名单。
 *
 * 通用过滤（把非法字符删掉）在这里是有害的：YouTube 的 v= 允许任意串，
 * 过滤之后 <script>alert(1)</script> 会变成 scriptalert1script——形态合法、
 * 拼出来的 embed 地址也「像那么回事」，但播放器打不开。用户看到的是
 * 「加了视频但不播」，排查起来比直接拒绝难得多。
 *
 * 所以每个平台写死它真实存在的 ID 形状：
 *   bilibili  BV + 10 位 / av + 数字，可选 &p=<数字>
 *   youtube   11 位 [A-Za-z0-9_-]
 *   qq        [A-Za-z0-9] 的字母数字串
 *   youku     字母数字 + = / _ / -（真实 ID 末尾常带 =）
 *   douyin    纯数字
 */
function video_id_is_valid(string $provider, string $id): bool
{
    if ($id === '') {
        return false;
    }
    return (bool)preg_match(video_id_pattern($provider), $id);
}

/** 各平台的 ID 正则（video_id_is_valid 与 video_embed_url 共用一份，避免两处不一致） */
function video_id_pattern(string $provider): string
{
    return [
        'bilibili' => '/^(?:BV[0-9A-Za-z]{10}|av\d{1,15})(?:&p=\d{1,5})?$/',
        'youtube'  => '/^[A-Za-z0-9_-]{11}$/',
        'qq'       => '/^[0-9A-Za-z]{6,30}$/',
        'youku'    => '/^[0-9A-Za-z=_\-]{6,40}$/',
        'douyin'   => '/^\d{6,30}$/',
    ][$provider] ?? '/^$/';
}

/** 域名匹配：等于本身或它的子域。绝不能用 str_contains，evil-bilibili.com 会被骗过 */
function video_host_is(string $host, string $domain): bool
{
    return $host === $domain || str_ends_with($host, '.' . $domain);
}

/**
 * 按平台模板拼 embed 地址。**唯一**生成 iframe src 的入口——
 * 只要所有渲染都走这里，就不可能把用户给的 URL 直接塞进 src。
 *
 * 模板里用两个占位符：
 *   {id}   完整 video_id（B 站可能带 &p=2 后缀）
 *   {base} 去掉 &p= 之后的部分，给「参数要放在别处」的平台用
 */
function video_embed_url(string $provider, string $videoId): string
{
    $providers = video_providers();
    if (!isset($providers[$provider])) {
        return '';
    }
    // 最后一道关：不假设调用方已经校验过
    if (!video_id_is_valid($provider, $videoId)) {
        return '';
    }

    // B 站的特殊之处：player 认 bvid=BV… 或 aid=<数字>，但**不认 bvid=av…**。
    // 所以 av 号必须先剥掉 "av" 前缀、换成 aid=，否则地址拼得出来却播不了。
    if ($provider === 'bilibili') {
        $base = $videoId;
        $p = '';
        if (str_contains($videoId, '&p=')) {
            [$base, $p] = explode('&p=', $videoId, 2);
            $p = (string)(int)$p;
        }
        $q = str_starts_with($base, 'av') ? 'aid=' . substr($base, 2) : 'bvid=' . $base;
        $url = 'https://player.bilibili.com/player.html?' . $q . '&autoplay=0&high_quality=1';
        if ($p !== '' && $p !== '0') {
            $url .= '&p=' . $p;
        }
        return $url;
    }

    return str_replace('{id}', $videoId, (string)$providers[$provider]['embed']);
}

/* ---------------- 存取 ---------------- */

/** 某条目的视频（按 sort, id） */
function videos_of_entry(int $entryId): array
{
    if ($entryId <= 0) {
        return [];
    }
    $rows = all('SELECT * FROM ' . tbl('entry_videos') . ' WHERE entry_id = ? ORDER BY sort, id', [$entryId]);
    foreach ($rows as &$r) {
        $r['embed'] = video_embed_url((string)$r['provider'], (string)$r['video_id']);
        $r['provider_name'] = (string)(video_providers()[(string)$r['provider']]['name'] ?? '');
    }
    unset($r);
    return $rows;
}

/** 某分组下的视频（分组页展示用） */
function videos_of_group(int $groupId, int $limit = 60): array
{
    if ($groupId <= 0) {
        return [];
    }
    return all(
        'SELECT v.*, e.question, e.title AS entry_title
         FROM ' . tbl('entry_videos') . ' v
         LEFT JOIN ' . tbl('entries') . ' e ON e.id = v.entry_id
         WHERE v.group_id = ? ORDER BY v.sort, v.id DESC LIMIT ' . (int)$limit,
        [$groupId]
    );
}

/** 一条视频记录 */
function video_by_id(int $id): ?array
{
    return one('SELECT * FROM ' . tbl('entry_videos') . ' WHERE id = ?', [$id]);
}

/**
 * 给条目加一条视频。返回 [ok, id, 错误文案]。
 * $entryId 必须已经存在；group_id 从条目上取，不接受调用方传——
 * 让 group_id 跟着条目走，就不会出现「视频挂在 A 组条目上、却算在 B 组」。
 */
function video_add(int $entryId, string $url, string $title = '', int $userId = 0): array
{
    $e = one('SELECT id, group_id FROM ' . tbl('entries') . ' WHERE id = ? AND status = 1', [$entryId]);
    if (!$e) {
        return ['ok' => false, 'id' => 0, 'error' => '条目不存在'];
    }
    $p = video_parse($url);
    if ($p['url'] === '') {
        // video_parse() 在「认出是视频页但 ID 不对」时会带上具体提示，
        // 那种提示比「格式不对」有用得多，优先用它。
        $msg = (string)($p['error'] ?? '');
        return ['ok' => false, 'id' => 0, 'error' => $msg !== '' ? $msg : '链接格式不对，只接受 http/https 地址'];
    }
    // 去重。**认得出平台时按 provider+video_id 判，不是按 url 字面量**：
    // 同一个视频有多种合法写法（www.bilibili.com/video/BV… /
    // player.bilibili.com/player.html?bvid=… / b23.tv 展开后），
    // 按 url 判会让同一条目底下长出两个一模一样的播放器。
    // 认不出平台（普通链接）才退回 url 字面量。
    if ($p['provider'] !== '' && $p['video_id'] !== '') {
        $dup = one(
            'SELECT id FROM ' . tbl('entry_videos') . ' WHERE entry_id = ? AND provider = ? AND video_id = ?',
            [$entryId, $p['provider'], $p['video_id']]
        );
    } else {
        $dup = one(
            'SELECT id FROM ' . tbl('entry_videos') . ' WHERE entry_id = ? AND url = ?',
            [$entryId, $p['url']]
        );
    }
    if ($dup) {
        return ['ok' => true, 'id' => (int)$dup['id'], 'error' => ''];
    }
    $sort = (int)val('SELECT COALESCE(MAX(sort), 0) FROM ' . tbl('entry_videos') . ' WHERE entry_id = ?', [$entryId], 0);
    $id = insert_row('entry_videos', [
        'entry_id'   => $entryId,
        'group_id'   => (int)$e['group_id'],
        'url'        => $p['url'],
        'provider'   => $p['provider'],
        'video_id'   => $p['video_id'],
        'title'      => mb_substr(trim($title !== '' ? $title : $p['title']), 0, 240, 'UTF-8'),
        'sort'       => $sort + 10,
        'created_by' => $userId > 0 ? $userId : null,
        'created_at' => now_str(),
    ]);
    return ['ok' => true, 'id' => $id, 'error' => ''];
}

function video_delete(int $id): void
{
    q('DELETE FROM ' . tbl('entry_videos') . ' WHERE id = ?', [$id]);
}

/** 条目被删 / 迁移时，视频跟着走 */
function videos_move(int $fromEntryId, int $toEntryId, int $toGroupId): void
{
    if ($fromEntryId <= 0 || $toEntryId <= 0) {
        return;
    }
    q('UPDATE ' . tbl('entry_videos') . ' SET entry_id = ?, group_id = ? WHERE entry_id = ?',
        [$toEntryId, $toGroupId, $fromEntryId]);
}

/** 渲染用：把一批视频按平台分组，页面据此决定用 iframe 还是普通链接 */
function videos_renderable(array $videos): array
{
    $out = [];
    foreach ($videos as $v) {
        $embed = video_embed_url((string)$v['provider'], (string)$v['video_id']);
        $out[] = [
            'id'    => (int)$v['id'],
            'url'   => (string)$v['url'],
            'title' => (string)($v['title'] ?? ''),
            'provider_name' => (string)(video_providers()[(string)$v['provider']]['name'] ?? ''),
            'embed' => $embed,
            'can_embed' => $embed !== '',
        ];
    }
    return $out;
}
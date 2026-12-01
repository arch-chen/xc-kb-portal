<?php
declare(strict_types=1);

/**
 * 昵称与分组命名规则（1.4.0 起）
 *
 *  1. 昵称全站唯一：不区分大小写，也不能和别人的登录名撞车。
 *  2. 用户自己建的分组，完整名称 = 「昵称 · 自定义名」，管理员一眼看出归谁。
 *  3. 注册时自动建的默认空间 = 「昵称 的空间」。
 *  4. 改昵称时，该用户名下所有分组名称跟着重写（见 sync_user_group_names）。
 *
 * 库里存的是带前缀的完整名称，所以后台列表、API 返回、文档引用都不用再拼一次；
 * 代价是改名时必须知道「旧昵称」才能把前缀剥下来，因此所有调用都要求传入旧昵称。
 */

const GROUP_SEP = ' · ';
const GROUP_SPACE_SUFFIX = ' 的空间';
const NICK_MIN = 2;
const NICK_MAX = 40;
const GROUP_BASE_MAX = 60;

/** 归一化昵称：全角空格、连续空白都收成一个半角空格 */
function nick_clean(string $s): string
{
    $s = str_replace(["\xc2\xa0", "\u{3000}", "\u{200b}"], ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    return trim($s);
}

/** 取用户对外显示名（没设昵称就用账号） */
function nick_of(array $user): string
{
    $n = nick_clean((string)($user['display_name'] ?? ''));
    return $n !== '' ? $n : (string)($user['username'] ?? '');
}

/**
 * 校验昵称，返回错误文案；空串代表通过。
 * $ignoreUid 是「自己」，改昵称时不能把自己算成占用。
 */
function nick_error(string $nick, int $ignoreUid = 0): string
{
    $nick = nick_clean($nick);
    if ($nick === '') {
        return '昵称不能为空';
    }
    $len = mb_strlen($nick, 'UTF-8');
    if ($len < NICK_MIN) {
        return '昵称至少 ' . NICK_MIN . ' 个字';
    }
    if ($len > NICK_MAX) {
        return '昵称最多 ' . NICK_MAX . ' 个字';
    }
    if (str_contains($nick, '·')) {
        return '昵称里不能有「·」，这个符号留给「昵称 · 分组名」做分隔';
    }
    if (preg_match('/[\x00-\x1F\x7F]/u', $nick)) {
        return '昵称里有不可见字符，换一个';
    }
    $row = one(
        'SELECT id, username FROM ' . tbl('users')
        . " WHERE id <> ? AND (LOWER(username) = LOWER(?) OR LOWER(COALESCE(display_name, '')) = LOWER(?))"
        . ' LIMIT 1',
        [$ignoreUid, $nick, $nick]
    );
    if ($row) {
        return '昵称「' . $nick . '」已经被占用，换一个';
    }
    return '';
}

/** 组完整名称：昵称 · 自定义名；自定义名为空则视为默认空间 */
function nick_group_name(string $nick, string $base): string
{
    $nick = nick_clean($nick);
    $base = nick_clean($base);
    if ($base === '') {
        return mb_substr($nick . GROUP_SPACE_SUFFIX, 0, 120, 'UTF-8');
    }
    $base = mb_substr($base, 0, GROUP_BASE_MAX, 'UTF-8');
    return mb_substr($nick . GROUP_SEP . $base, 0, 120, 'UTF-8');
}

/** 从完整名称里剥掉昵称前缀，拿回用户填的那部分；认不出前缀就原样返回 */
function group_base_of(string $name, string $nick): string
{
    $name = (string)$name;
    $nick = nick_clean($nick);
    if ($nick === '') {
        return $name;
    }
    $p = $nick . GROUP_SEP;
    if (str_starts_with($name, $p)) {
        return (string)substr($name, strlen($p));
    }
    if ($name === $nick . GROUP_SPACE_SUFFIX) {
        return '';
    }
    return $name;
}

/** 某个分组的归属人昵称（共享分组返回空串） */
function group_owner_nick(array $group): string
{
    $owner = (int)($group['owner_id'] ?? 0);
    if ($owner <= 0) {
        return '';
    }
    $u = one('SELECT id, username, display_name FROM ' . tbl('users') . ' WHERE id = ?', [$owner]);
    return $u ? nick_of($u) : '';
}

/**
 * 昵称变了以后，把这个用户名下所有分组的名称重写一遍。
 * 返回实际改动的条数。
 */
function sync_user_group_names(int $uid, string $oldNick, string $newNick): int
{
    $rows = all('SELECT * FROM ' . tbl('groups') . ' WHERE owner_id = ? ORDER BY id', [$uid]);
    $n = 0;
    foreach ($rows as $g) {
        $base = group_base_of((string)$g['name'], $oldNick);
        $new = nick_group_name($newNick, $base);
        if ($new !== $g['name']) {
            update_row('groups', (int)$g['id'], ['name' => $new]);
            $n++;
        }
    }
    return $n;
}

/* ---------------- 用户对外唯一 ID（2.8.2） ---------------- */

/**
 * 对外 ID 的字母表：去掉 0/O/1/I/l。
 * 这个 ID 是要给人念、给人抄、互相报的（「把这组迁移给 u_k3m9p2qr7t」），
 * 所以先排除视觉与听觉上会混的字符，而不是图省事直接上完整 base32。
 */
const UID_ALPHA = 'abcdefghjkmnpqrstuvwxyz23456789';
const UID_LEN = 10;

/** 生成一个对外 ID（不保证唯一，唯一性由 uid_code_issue 校验） */
function uid_code_random(): string
{
    $a = UID_ALPHA;
    $max = strlen($a) - 1;
    $s = 'u_';
    for ($i = 0; $i < UID_LEN; $i++) {
        $s .= $a[random_int(0, $max)];
    }
    return $s;
}

/**
 * 给一个用户补上对外 ID（已有就原样返回）。
 *
 * 为什么不是「注册时生成一次就完了」：
 *   2.8.2 之前建的账号没有这个值，迁移里回填过一遍，但迁移中途某一行失败、
 *   或者站点是从更老的库手工导过来的，都会留下 NULL。这里做成幂等入口：
 *   任何要展示 ID 的地方先调它，保证页面上永远不会出现空的 ID。
 *
 * 碰撞处理：库里已有就重摇，最多 8 次。唯一索引是第二道防线——
 * 并发下两个请求同时摇到同一个码，后写的那条会抛唯一约束，这里捕获后重试。
 */
function uid_code_issue(int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    $cur = (string)val('SELECT uid_code FROM ' . tbl('users') . ' WHERE id = ?', [$userId], '');
    if ($cur !== '') {
        return $cur;
    }
    for ($try = 0; $try < 8; $try++) {
        $code = uid_code_random();
        $dup = (int)val('SELECT COUNT(*) FROM ' . tbl('users') . ' WHERE uid_code = ?', [$code], 0);
        if ($dup > 0) {
            continue;
        }
        try {
            q('UPDATE ' . tbl('users') . ' SET uid_code = ? WHERE id = ? AND (uid_code IS NULL OR uid_code = ?)', [$code, $userId, '']);
            $now = (string)val('SELECT uid_code FROM ' . tbl('users') . ' WHERE id = ?', [$userId], '');
            if ($now !== '') {
                return $now;
            }
        } catch (Throwable $e) {
            // 唯一索引撞车，换一个再试
        }
    }
    return '';
}

/**
 * 按对外 ID 找用户；也接受纯数字（内部 id）方便后台排查。
 *
 * **大小写不敏感**：用户会把 ID 念给别人、抄在纸上、从微信里复制，
 * 全大写（U_6XH6SAGAUM）很常见。ID 只在库里存小写一份，
 * 查之前先 strtolower——不能指望用户记得「要小写」。
 * 注意不能靠 SQL 的 LOWER(uid_code) = ?：那样用不上唯一索引。
 */
function user_by_uid_code(string $code): ?array
{
    $code = strtolower(trim($code));
    if ($code === '') {
        return null;
    }
    // 只保留字母数字和那一个下划线，去掉用户顺手粘进来的空格、零宽字符
    $code = (string)preg_replace('/[^a-z0-9_]/', '', $code);
    if ($code === '') {
        return null;
    }
    if (preg_match('/^u_[a-z0-9]{6,20}$/', $code)) {
        return one('SELECT * FROM ' . tbl('users') . ' WHERE uid_code = ?', [$code]);
    }
    // 用户可能把「u_」抄丢了
    if (preg_match('/^[a-z0-9]{8,20}$/', $code)) {
        return one('SELECT * FROM ' . tbl('users') . ' WHERE uid_code = ?', ['u_' . $code]);
    }
    if (ctype_digit($code)) {
        return one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [(int)$code]);
    }
    return null;
}

/** 用户的对外标识：优先 uid_code，没有就补一个（老账号兜底） */
function user_code(array $user): string
{
    $c = (string)($user['uid_code'] ?? '');
    if ($c !== '') {
        return $c;
    }
    $id = (int)($user['id'] ?? 0);
    return $id > 0 ? uid_code_issue($id) : '';
}

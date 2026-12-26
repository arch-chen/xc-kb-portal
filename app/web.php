<?php
declare(strict_types=1);

/** 前台与后台的页面控制器（路由处理函数） */

/* ---------------- 登录 ---------------- */

function ctrl_login(): void
{
    if (current_user()) {
        redirect(u());
    }
    $err = '';
    if (is_post()) {
        csrf_check();
        $wait = login_locked_for();
        if ($wait > 0) {
            $err = '尝试次数过多，请 ' . $wait . ' 秒后再试';
        } elseif (login_attempt(post('username'), post('password'))) {
            $to = $_SESSION['after_login'] ?? '';
            unset($_SESSION['after_login']);
            redirect($to !== '' ? $to : u());
        } else {
            $err = '账号或密码不正确';
        }
    }
    auth_view('login', ['loginErr' => $err]);
}

/**
 * 登录 / 注册共用的渲染入口（2.6.0）。
 *
 * 两个页面合成一张 16:9 卡片、卡内切 tab，所以这里统一出参：
 * 哪个 tab 出错就默认停在哪个 tab，用户改完直接再提交，不用重新点一次。
 */
function auth_view(string $mode, array $extra = []): void
{
    $mailVerify = mail_register_verify();
    view('auth', array_merge([
        'title'     => $mode === 'register' ? '注册' : '登录',
        'mode'      => $mode,
        'loginErr'  => '',
        'regErr'    => '',
        'regOpen'   => register_allowed(),
        'mailReady' => mail_ready(),
        'reg'       => [
            'question'     => $mailVerify ? '' : captcha_new(),
            'limit'        => register_limit(),
            'mailVerify'   => $mailVerify,
            'mailOptional' => !$mailVerify && mail_ready(),
        ],
    ], $extra), false);
}

/**
 * 可直接打开某个 tab 的入口（2.6.0）。
 *
 * 老链接 `?r=register` 仍然有效（goto 到新地址并保留 mode），
 * 这样已有书签、已发出的注册邀请链接不会 404。
 */
function ctrl_auth(): void
{
    if (current_user()) {
        redirect(u());
    }
    $m = get_q('m') === 'register' ? 'register' : 'login';
    if ($m === 'register' && !register_allowed()) {
        http_response_code(403);
        view('register_closed', ['title' => '注册已关闭'], false);
        return;
    }
    auth_view($m);
}

function ctrl_logout(): void
{
    if (is_post()) {
        csrf_check();
        logout();
    }
    redirect(u('login'));
}

/* ---------------- 注册 ---------------- */

function ctrl_register(): void
{
    if (current_user()) {
        redirect(u());
    }
    if (!register_allowed()) {
        http_response_code(403);
        view('register_closed', ['title' => '注册已关闭'], false);
        return;
    }

    $mailVerify = mail_register_verify();

    $err = '';    if (is_post()) {
        csrf_check();
        $username = post('username');
        $pwd = post('password');
        $pwd2 = post('password2');
        $display = nick_clean(post('display_name'));
        $nick = $display !== '' ? $display : $username;
        $email = mail_email_norm(post('email'));

        // 先按 IP 计一次尝试：失败也计数，防止拿注册接口当用户名探测器
        $attemptLimit = max(10, register_limit() * 3);
        if (!throttle_hit('register', $attemptLimit, 3600)) {
            $err = '这一小时内注册尝试过多，请稍后再来';
        } elseif (!$mailVerify && !captcha_check(post('captcha'))) {
            $err = '验证码不对，请重新计算';
        } elseif (throttle_count('register_ok', 3600, true) >= register_hourly_cap()) {
            $err = '本站本小时注册人数已达上限，请稍后再试';
        } elseif (!preg_match('/^[A-Za-z0-9_.@-]{3,32}$/', $username)) {
            $err = '账号只能用字母、数字和 _ . @ -，长度 3~32';
        } elseif (one('SELECT id FROM ' . tbl('users') . ' WHERE username = ?', [$username])) {
            $err = '这个账号已经被占用，换一个';
        } elseif (($nickErr = nick_error($nick)) !== '') {
            $err = $nickErr;
        } elseif (mb_strlen($pwd) < 8) {
            $err = '密码至少 8 位';
        } elseif (preg_match('/^\d+$/', $pwd)) {
            $err = '密码不能全是数字';
        } elseif (strcasecmp($pwd, $username) === 0) {
            $err = '密码不能和账号相同';
        } elseif ($pwd !== $pwd2) {
            $err = '两次输入的密码不一致';
        } elseif ($mailVerify && $email === '') {
            $err = '本站要求邮箱验证，请填写邮箱并获取验证码';
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = '邮箱格式不对';
        } elseif ($email !== '' && mail_user_by_email($email)) {
            $err = '这个邮箱已经被其他账号使用';
        } elseif ($mailVerify && ($v = mail_code_verify($email, 'register', post('code'))) && !$v['ok']) {
            $err = $v['error'];
        } else {
            $uid = create_user($username, $pwd, $nick, 'user');
            // 走邮箱验证注册的，直接记为已验证；选填邮箱的留待用户自己在账户页验证
            if ($email !== '') {
                update_row('users', $uid, [
                    'email'             => $email,
                    'email_verified_at' => $mailVerify ? now_str() : null,
                ]);
            }
            $space = create_user_space($uid, $username, $nick);
            throttle_hit('register_ok', 1000000, 3600, true);
            audit('register', 'user=' . $username . ' space=' . $space['id']
                . ($email !== '' ? ' email=1' : ''));

            if ($email !== '' && $mailVerify) {
                mail_welcome($uid);
            }

            // 注册完直接进入，不用再输一遍密码
            session_regenerate_id(true);
            $_SESSION['uid'] = $uid;
            update_row('users', $uid, ['last_login_at' => now_str()]);
            flash('已为你创建私有空间「' . $space['name'] . '」，这里的内容只有你自己能看到');
            redirect(u());
        }
    }

    auth_view('register', ['regErr' => $err]);
}

/* ---------------- 发邮件验证码（AJAX） ---------------- */

function ctrl_mail_code(): void
{
    header('Cache-Control: no-store');
    if (!is_post()) {
        json_out(['ok' => false, 'error' => ['message' => '只接受 POST']], 405);
    }
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || $t === '' || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        json_out(['ok' => false, 'error' => ['message' => '会话已过期，请刷新页面重试']], 419);
    }
    $purpose = post('purpose');
    if (!in_array($purpose, ['register', 'reset', 'verify', 'change'], true)) {
        json_out(['ok' => false, 'error' => ['message' => '未知的用途']], 400);
    }
    $email = mail_email_norm(post('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_out(['ok' => false, 'error' => ['message' => '邮箱格式不对']], 400);
    }
    if (!mail_ready()) {
        json_out(['ok' => false, 'error' => ['message' => '管理员还没有配置好邮件服务']], 400);
    }

    $uid = 0;
    if ($purpose === 'register') {
        if (!register_allowed()) {
            json_out(['ok' => false, 'error' => ['message' => '本站没有开放注册']], 403);
        }
        $exists = mail_user_by_email($email);
        if ($exists) {
            json_out(['ok' => false, 'error' => ['message' => '这个邮箱已经被其他账号使用']], 409);
        }
    } elseif ($purpose === 'reset') {
        // 不暴露邮箱是否存在：有账号才真发，回复永远一样
        $u = mail_user_by_email($email);
        if (!$u) {
            json_out(['ok' => true, 'data' => [
                'message' => '如果这个邮箱注册过，验证码会在几秒内送达',
                'cooldown' => MAIL_CODE_COOLDOWN, 'sent' => false,
            ]]);
        }
        $uid = (int)$u['id'];
    } else {
        // 这两个用途必须登录。这里不能用 require_login()——它会 302 到登录页，
        // AJAX 拿到一坨 HTML 只会报「返回的不是 JSON」。
        $u = current_user();
        if (!$u) {
            json_out(['ok' => false, 'error' => ['message' => '登录已过期，请重新登录后再试']], 401);
        }
        $uid = (int)$u['id'];
        if ($purpose === 'verify') {
            $other = mail_user_by_email($email);
            if ($other && (int)$other['id'] !== $uid) {
                json_out(['ok' => false, 'error' => ['message' => '这个邮箱已被其他账号绑定']], 409);
            }
        }
        if ($purpose === 'change' && trim((string)$u['email']) === '') {
            json_out(['ok' => false, 'error' => ['message' => '请先绑定并验证邮箱']], 400);
        }
    }

    $r = mail_code_issue($email, $purpose, $uid);
    if (!$r['ok']) {
        json_out([
            'ok' => false,
            'error' => ['message' => $r['error'], 'wait' => $r['wait']],
        ], 429);
    }
    $msg = $purpose === 'reset'
        ? '如果这个邮箱注册过，验证码会在几秒内送达'
        : '验证码已发送，请查收邮件（含垃圾箱）';
    json_out(['ok' => true, 'data' => [
        'message' => $msg, 'cooldown' => $r['wait'], 'ttl' => $r['ttl'], 'sent' => true,
    ]]);
}

/* ---------------- 找回密码 ---------------- */

function ctrl_forgot(): void
{
    if (current_user()) {
        redirect(u());
    }
    $ready = mail_ready();
    $err = '';
    $step = (int)($_SESSION['forgot_step'] ?? 1);
    $email = (string)($_SESSION['forgot_email'] ?? '');

    if (is_post()) {
        csrf_check();
        $action = post('action');
        if ($action === 'send') {
            $email = mail_email_norm(post('email'));
            if (!$ready) {
                $err = '邮件服务未启用，请联系管理员重置密码';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $err = '邮箱格式不对';
            } elseif (!throttle_hit('forgot', 8, 3600)) {
                $err = '请求太频繁，请稍后再试';
            } else {
                $u = mail_user_by_email($email);
                if ($u) {
                    $r = mail_code_issue($email, 'reset', (int)$u['id']);
                    if (!$r['ok']) {
                        $err = $r['error'];
                    }
                }
                if ($err === '') {
                    $_SESSION['forgot_email'] = $email;
                    $_SESSION['forgot_step'] = 2;
                    flash('如果这个邮箱注册过，验证码已经发出');
                    redirect(u('forgot'));
                }
            }
        } elseif ($action === 'reset') {
            $code = post('code');
            $pwd = post('password');
            $pwd2 = post('password2');
            $email = (string)($_SESSION['forgot_email'] ?? '');
            $u = $email !== '' ? mail_user_by_email($email) : null;
            if (!$u) {
                $err = '会话已过期，请重新获取验证码';
                $step = 1;
            } elseif (mb_strlen($pwd) < 8) {
                $err = '密码至少 8 位';
            } elseif (preg_match('/^\d+$/', $pwd)) {
                $err = '密码不能全是数字';
            } elseif ($pwd !== $pwd2) {
                $err = '两次输入的密码不一致';
            } else {
                $v = mail_code_verify($email, 'reset', $code);
                if (!$v['ok']) {
                    $err = $v['error'];
                } else {
                    update_row('users', (int)$u['id'], ['password_hash' => password_hash($pwd, PASSWORD_DEFAULT)]);
                    audit('reset_password_by_mail', 'user=' . (int)$u['id']);
                    unset($_SESSION['forgot_email'], $_SESSION['forgot_step'], $_SESSION['login_fail']);
                    flash('密码已重置，用新密码登录');
                    redirect(u('login'));
                }
            }
        } elseif ($action === 'back') {
            unset($_SESSION['forgot_email'], $_SESSION['forgot_step']);
            redirect(u('forgot'));
        }
    }
    if ($step === 2 && $email === '') {
        $step = 1;
    }

    view('forgot', [
        'title' => '找回密码',
        'ready' => $ready,
        'step'  => $step,
        'email' => $email,
        'err'   => $err,
    ], false);
}

/* ---------------- 账户设置 ---------------- */

function ctrl_account(): void
{
    $u = require_login();
    $uid = (int)$u['id'];
    $ready = mail_ready();

    if (is_post()) {
        csrf_check();
        $action = post('action');

        if ($action === 'profile') {
            $name = nick_clean(post('display_name'));
            $name = $name !== '' ? $name : nick_of($u);
            $nickErr = nick_error($name, $uid);
            if ($nickErr !== '') {
                flash($nickErr, 'err');
                redirect(u('account'));
            }
            $oldNick = nick_of($u);
            update_row('users', $uid, [
                'display_name' => $name,
                'notify_mail'  => post('notify_mail') === '1' ? 1 : 0,
            ]);
            $moved = $name !== $oldNick ? sync_user_group_names($uid, $oldNick, $name) : 0;
            audit('update_profile', 'user=' . $uid . ' nick=' . $name . ' groups=' . $moved);
            flash($moved > 0
                ? '昵称已改为「' . $name . '」，名下 ' . $moved . ' 个知识库名称已同步更新'
                : '资料已保存');
            redirect(u('account'));
        }

        if ($action === 'email') {
            $email = mail_email_norm(post('email'));
            $other = mail_user_by_email($email);
            if (!$ready) {
                flash('管理员还没有启用邮件服务，暂时不能验证邮箱', 'err');
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('邮箱格式不对', 'err');
            } elseif ($other && (int)$other['id'] !== $uid) {
                flash('这个邮箱已被其他账号绑定', 'err');
            } else {
                $v = mail_code_verify($email, 'verify', post('code'));
                if (!$v['ok']) {
                    flash($v['error'], 'err');
                } else {
                    update_row('users', $uid, ['email' => $email, 'email_verified_at' => now_str()]);
                    audit('bind_email', 'user=' . $uid);
                    flash('邮箱已验证并保存，之后可以用它找回密码');
                }
            }
            redirect(u('account'));
        }

        if ($action === 'password') {
            $old = (string)($_POST['old_password'] ?? '');
            $new = post('new_password');
            $new2 = post('new_password2');
            if (!password_verify($old, (string)$u['password_hash'])) {
                flash('当前密码不对', 'err');
            } elseif (mb_strlen($new) < 8) {
                flash('新密码至少 8 位', 'err');
            } elseif (preg_match('/^\d+$/', $new)) {
                flash('新密码不能全是数字', 'err');
            } elseif ($new !== $new2) {
                flash('两次输入的新密码不一致', 'err');
            } else {
                update_row('users', $uid, ['password_hash' => password_hash($new, PASSWORD_DEFAULT)]);
                session_regenerate_id(true);
                audit('change_password', 'user=' . $uid);
                flash('密码已修改');
            }
            redirect(u('account'));
        }

        if ($action === 'password_code') {
            $new = post('new_password');
            $new2 = post('new_password2');
            $email = mail_email_norm((string)$u['email']);
            if (!$ready || $email === '') {
                flash('请先绑定并验证邮箱', 'err');
            } elseif (mb_strlen($new) < 8) {
                flash('新密码至少 8 位', 'err');
            } elseif ($new !== $new2) {
                flash('两次输入的新密码不一致', 'err');
            } else {
                $v = mail_code_verify($email, 'change', post('code'));
                if (!$v['ok']) {
                    flash($v['error'], 'err');
                } else {
                    update_row('users', $uid, ['password_hash' => password_hash($new, PASSWORD_DEFAULT)]);
                    session_regenerate_id(true);
                    audit('change_password_by_mail', 'user=' . $uid);
                    flash('密码已修改');
                }
            }
            redirect(u('account'));
        }

        redirect(u('account'));
    }

    $space = user_primary_space($uid);
    view('account', [
        'title'  => '账户设置',
        'u'      => $u,
        'space'  => $space,
        'ready'  => $ready,
        'groups' => visible_groups($uid),
    ]);
}


/* ---------------- 前台 ---------------- */

function ctrl_home(): void
{
    // 未登录访问根地址 → 落地页（2.5.0）。
    // 以前直接 require_login()，陌生人点进来只看到一个登录框，不知道这是什么系统。
    // 已登录的用户体验完全不变，仍然进工作台。
    if (!current_user()) {
        redirect(u('landing'));
    }
    $u = require_login();
    $groups = visible_groups((int)$u['id']);
    $ids = array_map(fn($g) => (int)$g['id'], $groups);
    $stats = group_stats($ids);
    $recent = recent_entries($ids, 8);
    $totalQa = 0;
    $totalDoc = 0;
    foreach ($stats as $s) {
        $totalQa += $s['qa'] ?? 0;
        $totalDoc += $s['doc'] ?? 0;
    }
    view('home', [
        'title'    => '首页',
        'groups'   => $groups,
        'stats'    => $stats,
        'recent'   => $recent,
        'totalQa'  => $totalQa,
        'totalDoc' => $totalDoc,
    ]);
}

function ctrl_search(): void
{
    $u = require_login();
    if (is_post() && post('action') === 'move_entries') {
        csrf_check();
        try {
            $r = move_entries_to_group((array)($_POST['entry_ids'] ?? []), (int)post('target_group_id'), (int)$u['id']);
            flash($r['moved'] > 0 ? '已移动 ' . $r['moved'] . ' 条内容' . ($r['skipped'] ? '，跳过 ' . $r['skipped'] . ' 条' : '') : '没有可移动的内容', $r['moved'] > 0 ? 'ok' : 'err');
            if ($r['moved'] > 0) { audit('move_entries', 'to=' . (int)post('target_group_id') . ' count=' . $r['moved']); }
        } catch (Throwable $e) {
            flash('移动失败：' . $e->getMessage(), 'err');
        }
        redirect(u('search', ['q' => (string)post('return_q'), 'g' => (string)post('return_g'), 'kind' => (string)post('return_kind'), 'p' => (string)post('return_p')]));
    }
    $q = get_q('q');
    $kind = in_array(get_q('kind'), ['qa', 'doc', 'sheet', 'datatable'], true) ? get_q('kind') : '';
    $gKey = get_q('g');
    $groups = visible_groups((int)$u['id']);
    $allowed = array_map(fn($g) => (int)$g['id'], $groups);

    $scope = $allowed;
    $scopeName = '';
    if ($gKey !== '') {
        $g = find_group($gKey);
        if ($g && in_array((int)$g['id'], $allowed, true)) {
            $scope = [(int)$g['id']];
            $scopeName = $g['name'];
        }
    }

    $page = max(1, (int)get_q('p', '1'));
    $per = 20;
    $res = ['total' => 0, 'items' => []];
    $pg = paginate(0, $per, 1);
    if ($q !== '') {
        $res = search_entries($q, $scope, $kind, $per, ($page - 1) * $per);
        $pg = paginate($res['total'], $per, $page);
        if ($pg['page'] !== $page) {
            $res = search_entries($q, $scope, $kind, $per, $pg['offset']);
        }
    }
    view('search', [
        'title' => $q === '' ? '搜索' : $q,
        'q' => $q, 'kind' => $kind, 'groups' => $groups, 'scopeName' => $scopeName,
        'gKey' => $gKey, 'res' => $res, 'pg' => $pg,
        'moveTargets' => array_values(array_filter($groups, static fn($tg) => can_write_group((int)$u['id'], (int)$tg['id']))),
    ]);
}

function ctrl_group(): void
{
    $u = require_login();
    $g = find_group(get_q('slug', get_q('id')));
    if (!$g) {
        http_response_code(404);
        exit('分组不存在');
    }
    if (!can_read_group((int)$u['id'], (int)$g['id'])) {
        http_response_code(403);
        exit('无权访问该分组');
    }

    $owner = (int)$g['owner_id'];
    $ownerNick = $owner > 0 ? (group_owner_nick($g) ?: '用户' . $owner) : '';
    /**
     * 谁能改这个分组的名字：判定收在 perm.php 的 can_rename_group()。
     * 2.6.5 起侧栏的「⋯ → 重命名」也走同一份判定，两处不再各写一套
     * （2.3.0 的 group_perm()/my_groups() 就是各写一套，最后出现
     * 「点得进去但侧栏看不见」的坑）。
     */
    $canManage = can_rename_group((int)$u['id'], (int)$g['id']);

    /**
     * 文件上传（2.8.0）必须排在「改名 / 改说明」那个 if 之前。
     *
     * 踩过：那个块是 `if (is_post()) {...}` 通吃式判断，只要 POST 就进，
     * 里面先查 $canManage，再把请求当改名处理。文件上传排在它后面时，
     * 请求被它抢走 → 报「分组名称不能为空」，而真正的原因（上传根本没执行）
     * 完全看不出来。判定必须按 action 精确分流，不能让一个通吃分支挡在前面。
     */
    $canWrite = can_write_group((int)$u['id'], (int)$g['id']);
    $gNodeId = (int)$g['id'];

    // 条目批量移动：必须在通吃式分组设置 POST 之前精确分流。
    if (is_post() && post('action') === 'move_entries') {
        csrf_check();
        $targetId = (int)post('target_group_id');
        try {
            $r = move_entries_to_group((array)($_POST['entry_ids'] ?? []), $targetId, (int)$u['id']);
            if ($r['moved'] > 0) {
                audit('move_entries', 'from=' . $g['id'] . ' to=' . $targetId . ' count=' . $r['moved']);
                flash('已移动 ' . $r['moved'] . ' 条内容' . ($r['skipped'] ? '，跳过 ' . $r['skipped'] . ' 条' : ''));
            } else {
                flash('没有可移动的内容，请检查选择和权限', 'err');
            }
        } catch (Throwable $e) {
            flash('移动失败：' . $e->getMessage(), 'err');
        }
        redirect(u('g', ['slug' => $g['slug'], 'kind' => (string)post('return_kind'), 'q' => (string)post('return_q'), 'p' => (string)post('return_p')]));
    }

    /**
     * 宪章保存（3.0.0）。
     *
     * 和 file_upload 一样必须排在通吃式 `if (is_post())` 之前，否则请求会被
     * 「改名 / 改说明」那段抢走，表现为「保存宪章后提示『分组名称不能为空』」。
     *
     * 归档（清空）也走这里：传空文本就是删除宪章，不需要单独一个 action。
     * 宪章是「可以增减和修改」的，不给删除路径等于逼用户写一句「本宪章作废」。
     */
    if (is_post() && post('action') === 'charter') {
        csrf_check();
        if (!$canWrite) {
            flash('你在本节点没有写权限，不能改宪章', 'err');
            redirect(u('g', ['slug' => $g['slug']]));
        }
        $text = (string)post('charter');
        // 宪章是给 Agent 读的短规范，不设硬上限但留 200KB 兜底：
        // 真有人粘一整本制度进来，超长正文会把每次 kb_charter 调用的上下文吃光。
        if (mb_strlen($text, 'UTF-8') > 200000) {
            flash('宪章太长了（超过 20 万字符），建议拆成多个节点分别写', 'err');
            redirect(u('g', ['slug' => $g['slug']]));
        }
        tree_charter_save((int)$g['id'], $text);
        audit('charter_save', 'group=' . $g['id'] . ' len=' . mb_strlen($text, 'UTF-8'));
        flash(trim($text) === '' ? '宪章已清空（这个节点不再有宪章）' : '宪章已保存');
        redirect(u('g', ['slug' => $g['slug']]));
    }
    if (is_post() && post('action') === 'file_upload') {
        csrf_check();
        if (!$canWrite) {
            flash('你在本组没有写权限，不能上传文件', 'err');
            redirect(u('g', ['slug' => $g['slug'], 'kind' => 'file']));
        }
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            flash('没有选择文件', 'err');
            redirect(u('g', ['slug' => $g['slug'], 'kind' => 'file']));
        }
        try {
            // entry_id 传 null：这是分组级文件，不挂在任何一条问答上
            $r = file_store((int)$g['id'], null, $f, (int)$u['id']);
            $msg = '已上传：' . (string)($r['attachment']['name'] ?? '文件')
                . ($r['reused'] ? '（同组已有相同文件，直接复用）' : '');
            if (!empty($r['warnings'])) {
                flash($msg . '。但部分存储平台写入失败：' . implode('；', $r['warnings']), 'err');
            } else {
                flash($msg);
            }
            audit('file_upload', 'group=' . $g['id'] . ' att=' . (int)($r['attachment']['id'] ?? 0));
        } catch (Throwable $e) {
            flash('上传失败：' . $e->getMessage(), 'err');
        }
        redirect(u('g', ['slug' => $g['slug'], 'kind' => 'file']));
    }

    /**
     * 改名 / 改说明。
     *
     * 2.6.5 起改名主入口挪到左侧栏的「⋯」（?r=group_rename），这里只剩「说明」，
     * 所以用 action 字段区分：没有 action 的是老页面残留的提交，按改名处理（兼容），
     * action=desc 的只更新说明，不碰名称。
     */
    if (is_post()) {
        csrf_check();
        if (!$canManage) {
            flash($owner > 0
                ? '只有这个分组的创建者本人可以改名'
                : '只有管理员可以改共享分组的名称', 'err');
            redirect(u('g', ['slug' => $g['slug']]));
        }
        if (post('action') === 'desc') {
            update_row('groups', (int)$g['id'], [
                'description' => mb_substr(post('description'), 0, 480, 'UTF-8'),
            ]);
            flash('说明已保存');
            redirect(u('g', ['slug' => $g['slug']]));
        }
        $nameIn = nick_clean(post('name'));
        $isDefaultSpace = post('default_space') === '1';
        if ($nameIn === '' && !($owner > 0 && $isDefaultSpace)) {
            flash('分组名称不能为空', 'err');
        } else {
            $r = group_rename((int)$g['id'], $nameIn, post('description'));
            if ($r['ok']) {
                audit('rename_group', 'id=' . $g['id'] . ' ' . $r['name']);
                flash('分组名称已更新为「' . $r['name'] . '」');
            } else {
                flash($r['error'], 'err');
            }
        }
        redirect(u('g', ['slug' => $g['slug']]));
    }

    $kind = in_array(get_q('kind'), ['qa', 'doc', 'file'], true) ? get_q('kind') : '';
    $page = max(1, (int)get_q('p', '1'));
    $per = 30;

    /**
     * 分组内搜索（2.8.1）。
     *
     * 分组页原来只有标签页、没有搜索入口 —— 用户点进一个几百条的分组后
     * 只能靠翻页找，而全站搜索又必须先知道去哪搜。这里就地放一个搜索框，
     * 关键词**限定在当前分组**（chips 的问答/文档筛选也跟着生效）。
     *
     * 用 LIKE 而不是 search_entries()：后者是全站级检索（二字组索引 +
     * 覆盖率排序），为一个分组的多则几百条做排序加权是过度设计，且它的
     * 返回结构不带分页总数的一致性保证。这里用「问题/标题/正文 LIKE」
     * 已经够用，且能天然和 kind 过滤、分页拼在一条 SQL 里。
     * 注意三处都要 match：只查 title 会漏掉「问题在 question 字段」的问答。
     */
    $q = trim(get_q('q'));
    $q = mb_substr($q, 0, 80, 'UTF-8');
    $hasQ = $q !== '';
    // like_term() 负责转义 % 与 _：不转义时搜「50%」会命中全表（见 text.php）
    $like = like_term($q);
    $kw = $hasQ ? " AND (question LIKE ? ESCAPE '\\' OR title LIKE ? ESCAPE '\\' OR body LIKE ? ESCAPE '\\')" : '';
    $kwP = $hasQ ? [$like, $like, $like] : [];

    /**
     * 3.0.0：列表范围从「这一个节点」扩成「这棵子树」。
     *
     * 为什么必须扩：库页如果只显示直接挂在库上的条目，那必然是 0 条——
     * 内容都在组和列里。用户点进「库A」看到空页面，会以为数据没了。
     *
     * 与权限的交界：展开出来的节点**只保留当前用户能读的**。
     * 授权一个库 = 库下全部可读，所以正常情况下整棵子树都在；
     * 但「只授权了库里的某一个组」是合法配置，那时子树里有节点读不到，
     * 不排除就会靠这个页面把别人的内容列出来。
     *
     * 老数据（平铺分组）表现不变：没有子节点时 $scopeIds 只有它自己，
     * 生成的 SQL 与 2.8.2 完全一致。
     */
    /*
     * 列表只显示「当前节点直接归属」的内容。
     *
     * 三级树页面不是搜索汇总页：库页、组页、列页必须各自独立，否则库页
     * 会把下级组/列的条目再次列出，用户会误以为移动是复制。下级内容通过
     * 上面的子节点卡片进入；全站搜索仍负责跨库/跨组查找。
     */
    $scopeIds = [$gNodeId];
    $scopeIn = '?';
    $isMultiScope = false;

    $groupTotal = (int)val(
        'SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1 AND group_id IN (' . $scopeIn . ')',
        $scopeIds,
        0
    );
    $entryTotal = (int)val(
        'SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1 AND group_id IN (' . $scopeIn . ')' . $kw,
        array_merge($scopeIds, $kwP),
        0
    );

    $where = 'status = 1 AND group_id IN (' . $scopeIn . ')' . $kw;
    $p = array_merge($scopeIds, $kwP);
    if ($kind === 'qa' || $kind === 'doc') {
        $where .= ' AND kind = ?';
        $p[] = $kind;
    }
    $total = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE ' . $where, $p, 0);
    $pg = paginate($total, $per, $page);
    $rows = all('SELECT * FROM ' . tbl('entries') . ' WHERE ' . $where
        . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $per . ' OFFSET ' . $pg['offset'], $p);

    /* ---------- 分组文件（2.8.0）：列表 ---------- */
    /*
     * 上传处理在上面（必须排在通吃式 if (is_post()) 之前）。这里只查列表。
     * 历史上这里还留着一整段「再处理一次 file_upload」的代码 —— 因为上面
     * 那段已经 flash + redirect 掉了，永远走不到，纯死代码。已删除：
     * 留着最危险的地方是「以后有人以为上传逻辑在这里」而改错副本。
     */
    $files = [];
    $fileTotal = 0;
    $fileHit = 0;
    if ($kind === 'file') {
        /**
         * 文件标签也能搜（2.8.1）。这里只有一个可搜字段「文件名」——
         * 附件没有正文，硬要拿 MIME 去 match 只会出现「搜 png 出来一堆图」。
         * $fileTotal 是「本组文件总数」（不带关键词，给 chips 用），
         * $fileHit 才是「命中关键词的条数」（给空状态提示用）。
         *
         * 条件串统一带 a. 前缀，count 与取列表**共用同一份** $fwhere ——
         * 两边各写一遍必错（曾经试过 str_replace 给列表拼前缀，结果把
         * `AND (name LIKE ?` 改成了 `AND a.(name LIKE ?`，语法直接崩）。
         */
        // 3.0.0：文件范围同样扩成整棵子树（库页看不到组里的文件就等于丢了）
        $fwhere = 'a.group_id IN (' . $scopeIn . ') AND a.status = 1';
        $fp = $scopeIds;
        if ($hasQ) {
            $fwhere .= " AND (a.name LIKE ? ESCAPE '\\' OR a.ext LIKE ? ESCAPE '\\')";
            $fp[] = $like;
            $fp[] = $like;
        }
        $fileTotal = (int)val(
            'SELECT COUNT(*) FROM ' . tbl('attachments') . ' WHERE group_id IN (' . $scopeIn . ') AND status = 1',
            $scopeIds,
            0
        );
        $fileHit = (int)val(
            'SELECT COUNT(*) FROM ' . tbl('attachments') . ' a WHERE ' . $fwhere,
            $fp,
            0
        );
        $pg = paginate($fileHit, $per, $page);
        $files = all(
            'SELECT a.*, u.display_name AS uploader, u.username AS uploader_name
             FROM ' . tbl('attachments') . ' a
             LEFT JOIN ' . tbl('users') . ' u ON u.id = a.created_by
             WHERE ' . $fwhere . '
             ORDER BY a.id DESC LIMIT ' . $per . ' OFFSET ' . $pg['offset'],
            $fp
        );
    }

    /**
     * 3.0.0：树相关的视图数据。
     *
     * crumbs：从根到当前节点，给面包屑。过滤掉自己（自己是标题）。
     * kids：直接子节点，带「可见 / 条目数」，页面下方出卡片让用户往下钻。
     *        没有子节点但还能再分层时，页面给「新建组 / 新建列」的入口。
     * charter：本节点自己的宪章（不含祖先）。祖先宪章在 group.php 里单独
     *          取一遍用于「继承自上级」的只读展示——编辑只能改自己这一层，
     *          否则在子节点改字会莫名其妙改掉整个项目的宪章。
     */
    $crumbs = array_values(array_filter(
        tree_ancestors((int)$g['id'], false),
        static fn($r) => (int)$r['id'] !== (int)$g['id']
    ));
    $nodeDepth = (int)($g['depth'] ?? tree_depth_from_path((string)($g['path'] ?? '/')));
    $kids = [];
    foreach (tree_children((int)$g['id']) as $k) {
        $kid = (int)$k['id'];
        if (!can_read_group((int)$u['id'], $kid)) {
            continue;
        }
        $k['kid_total'] = tree_entry_count($kid, true);
        $k['kid_file_total'] = tree_entry_count($kid, true);
        $kids[] = $k;
    }
    $charterInherited = array_values(array_filter(
        tree_charter_chain((int)$g['id']),
        static fn($c) => (int)$c['id'] !== (int)$g['id']
    ));

    $moveTargets = [];
    foreach (visible_groups((int)$u['id']) as $tg) {
        $tid = (int)$tg['id'];
        if (can_write_group((int)$u['id'], $tid)) {
            $moveTargets[] = $tg;
        }
    }
    view('group', [
        'title' => $g['name'], 'group' => $g, 'rows' => $rows, 'pg' => $pg, 'kind' => $kind,
        'q' => $q,
        'canWrite' => $canWrite,
        'canManage' => $canManage,
        'ownerNick' => $ownerNick,
        'isAdmin' => is_admin($u),
        'baseName' => $owner > 0 ? group_base_of((string)$g['name'], $ownerNick) : (string)$g['name'],
        'files' => $files, 'fileTotal' => $fileTotal, 'fileHit' => $fileHit,
        'entryTotal' => $entryTotal, 'groupTotal' => $groupTotal,
        'maxMb' => file_max_mb(), 'exts' => implode(', ', file_allowed_ext()),
        'crumbs' => $crumbs,
        'nodeDepth' => $nodeDepth,
        'kids' => $kids,
        'charter' => tree_charter((int)$g['id']),
        'charterInherited' => $charterInherited,
        'subtreeTotal' => tree_entry_count((int)$g['id'], true),
        'moveTargets' => $moveTargets,
    ]);
}

function ctrl_entry(): void
{
    $u = require_login();
    $id = (int)get_q('id');
    $e = entry_by_id($id);
    if (!$e || (int)$e['status'] !== 1) {
        http_response_code(404);
        exit('条目不存在');
    }
    if (!can_read_group((int)$u['id'], (int)$e['group_id'])) {
        http_response_code(403);
        exit('无权访问');
    }
    if ($e['kind'] === 'doc') {
        redirect(u('doc', ['id' => $id]));
    }
    if ($e['kind'] === 'sheet' || $e['kind'] === 'datatable') {
        redirect(u('sheet', ['id' => $id]));
    }
    $g = group_by_id((int)$e['group_id']);
    view('entry', [
        'title' => $e['title'] ?: mb_substr((string)$e['question'], 0, 40, 'UTF-8'),
        'e' => $e, 'group' => $g,
        'docs' => entry_docs($id),
        'versions' => entry_versions($id),
        'videos' => videos_renderable(videos_of_entry($id)),
        'canWrite' => can_write_group((int)$u['id'], (int)$e['group_id']),
    ]);
}

function ctrl_sheet(): void
{
    $u = require_login(); $id = (int)get_q('id'); $e = entry_by_id($id);
    if (!$e || !in_array($e['kind'], ['sheet','datatable'], true) || (int)$e['status'] !== 1) { http_response_code(404); exit('表格不存在'); }
    if (!can_read_group((int)$u['id'], (int)$e['group_id'])) { http_response_code(403); exit('无权访问'); }
    $g = group_by_id((int)$e['group_id']);
    view('sheet', ['title'=>$e['title'], 'e'=>$e, 'group'=>$g, 'sheet'=>$e['kind']==='sheet'?sheet_by_entry($id):null, 'fields'=>$e['kind']==='datatable'?data_table_fields($id):[], 'records'=>$e['kind']==='datatable'?data_table_records($id):[], 'canWrite'=>can_write_group((int)$u['id'],(int)$e['group_id'])]);
}

function ctrl_doc(): void
{
    $u = require_login();
    $id = (int)get_q('id');
    $e = entry_by_id($id);
    if (!$e || (int)$e['status'] !== 1) {
        http_response_code(404);
        exit('文档不存在');
    }
    if (!can_read_group((int)$u['id'], (int)$e['group_id'])) {
        http_response_code(403);
        exit('无权访问');
    }
    $g = group_by_id((int)$e['group_id']);
    view('doc', [
        'title' => $e['title'],
        'e' => $e, 'group' => $g, 'items' => doc_entries($id),
        'videos' => videos_renderable(videos_of_entry($id)),
        'canWrite' => can_write_group((int)$u['id'], (int)$e['group_id']),
    ]);
}

/**
 * 文件预览页（2.8.0）。
 *
 * 权限：跟下载一样走 can_read_attachment()，也就是「能否读这个分组」。
 * 不允许任何人靠猜 id 预览别人的文件——这是和 ?r=f 同一份判定，不是另写一套。
 *
 * 各类格式怎么渲染，全交给 app/preview.php 的 preview_kind() 决定：
 *   image / video / audio → 原生标签，交给浏览器
 *   pdf                   → iframe 指回 ?r=f&id=xxx，让浏览器自己的 PDF 阅读器读
 *   docx/xlsx/pptx        → 服务端解包渲染成 HTML
 *   text                  → 代码块（大文件截断）
 *   none                  → 明说「这个格式不支持预览」，给下载按钮
 */
function ctrl_view(): void
{
    $u = require_login();
    $id = (int)get_q('id', '0');
    $att = $id > 0 ? attachment_by_id($id) : null;
    if (!$att) {
        http_response_code(404);
        view('notfound', ['title' => '文件不存在']);
        return;
    }
    if (!can_read_attachment($u, $att)) {
        http_response_code(403);
        view('notfound', ['title' => '无权访问该文件']);
        return;
    }

    $ext = strtolower((string)$att['ext']);
    $kind = preview_kind($ext);
    $group = group_by_id((int)$att['group_id']);
    $canWrite = $group ? can_write_group((int)$u['id'], (int)$group['id']) : false;

    // 同组内前后相邻的文件，方便连续看
    $siblings = all(
        'SELECT id, name, ext FROM ' . tbl('attachments') . '
         WHERE group_id = ? AND status = 1 ORDER BY id DESC',
        [(int)$att['group_id']]
    );
    $prev = null;
    $next = null;
    foreach ($siblings as $i => $s) {
        if ((int)$s['id'] === (int)$att['id']) {
            // 列表是倒序的：上一条是「更新」，下一条是「更旧」
            $prev = $siblings[$i - 1] ?? null;
            $next = $siblings[$i + 1] ?? null;
            break;
        }
    }

    $render = null;
    $text = null;
    $needFetch = in_array($kind, ['docx', 'xlsx', 'pptx', 'text'], true);

    if ($needFetch) {
        // 这几类要把文件抓到本地才能解析；抓不到就给明确提示，不静默空白
        $got = attachment_fetch($att);
        if (!$got) {
            $render = ['ok' => false, 'error' => '文件暂时取不到（所有存储平台都失败）。可能是平台连接断了，请稍后重试或联系管理员。'];
        } else {
            try {
                if ($kind === 'text') {
                    $tr = preview_text($got['path']);
                    if (!empty($tr['ok'])) {
                        $text = $tr;
                    } else {
                        $render = ['ok' => false, 'error' => (string)($tr['error'] ?? '无法读取')];
                    }
                } else {
                    $render = preview_render($got['path'], $ext);
                }
            } finally {
                // 抓取时会落到临时文件，读完就删（file_send 也是这么做的）
                @unlink($got['path']);
            }
        }
    }

    view('file', [
        'title' => (string)($att['name'] ?: ('文件.' . $ext)),
        'att' => $att, 'group' => $group, 'kind' => $kind, 'ext' => $ext,
        'render' => $render, 'text' => $text,
        'prev' => $prev, 'next' => $next,
        'total' => count($siblings),
        'canWrite' => $canWrite,
        'adminView' => false,
    ]);
}

/* ---------------- 公开开发文档 ---------------- */

/**
 * 对外接入文档：不需要登录，方便把链接直接发给合作方或平台方。
 * 页面里所有地址都由 base_url() 现算，换个域名不用改文档。
 */
function ctrl_docs(): void
{
    view('docs', [
        'title'      => '开发文档',
        'mcpEnabled' => mcp_enabled(),
    ], false);
}

/* ---------------- 我的 API Key ---------------- */

/**
 * 「我的 API Key」页面可勾选的范围（3.0.0；3.1.3 抽成函数供编辑弹窗复用）。
 *
 * 用 visible_groups() 而不是 my_groups()：后者会把「只有一个后代被授权」
 * 的祖先补成路径容器（__access=false），在勾选框里显示出来只会让人以为
 * 可以勾——勾了也没有权限（后端会剔掉）。visible_groups() 是「真的有权限」。
 *
 * 条目只取最近更新的 300 条：一个库几千条全铺进 DOM 会让页面变成几 MB。
 * 编辑已有 Key 时若有更早的已授权条目，由 key_edit_page_data() 补回。
 */
function key_pick_page_data(int $uid): array
{
    $groups = visible_groups($uid);
    $perms = [];
    foreach ($groups as $g) {
        $perms[(int)$g['id']] = group_perm($uid, (int)$g['id']);
    }

    $pickNodes = [];
    $pickGranted = [];
    foreach ($groups as $g) {
        $gid = (int)$g['id'];
        $p = $perms[$gid] ?? ['read' => false, 'write' => false];
        if (!$p['read'] && !$p['write']) {
            continue;
        }
        $pickNodes[] = $g;
        $pickGranted[$gid] = ['read' => (bool)$p['read'], 'write' => (bool)$p['write']];
    }
    usort($pickNodes, static fn($a, $b) => strcmp((string)($a['path'] ?? ''), (string)($b['path'] ?? '')));

    $pickEntries = [];
    $pickEntryGranted = [];
    $pickEntryTotal = 0;
    $pickableGids = array_map(static fn($n) => (int)$n['id'], $pickNodes);
    if ($pickableGids) {
        $gin = implode(',', array_fill(0, count($pickableGids), '?'));
        try {
            $pickEntryTotal = (int)val(
                'SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1 AND group_id IN (' . $gin . ')',
                $pickableGids,
                0
            );
            $pickEntries = all(
                'SELECT id, group_id, kind, title, question FROM ' . tbl('entries')
                . ' WHERE status = 1 AND group_id IN (' . $gin . ')'
                . ' ORDER BY updated_at DESC, id DESC LIMIT 300',
                $pickableGids
            );
        } catch (Throwable $e) {
            $pickEntries = [];
        }
    }
    /*
     * 条目自己的读写权限 = 它所在分组的权限。
     * 条目没有独立的 ACL，所以这里直接把 group_perm 的结果按条目铺开，
     * 供模板判断禁用态。
     */
    foreach ($pickEntries as $en) {
        $gid = (int)$en['group_id'];
        $p = $perms[$gid] ?? group_perm($uid, $gid);
        if (!$p['read'] && !$p['write']) {
            continue;
        }
        $pickEntryGranted[(int)$en['id']] = ['read' => (bool)$p['read'], 'write' => (bool)$p['write']];
    }

    return [
        'groups'           => $groups,
        'perms'            => $perms,
        'pickNodes'        => $pickNodes,
        'pickGranted'      => $pickGranted,
        'pickEntries'      => $pickEntries,
        'pickEntryGranted' => $pickEntryGranted,
        'pickEntryTotal'   => $pickEntryTotal,
        'pickableGids'     => $pickableGids,
    ];
}

/**
 * 编辑已有 Key 的回显数据（3.1.2；3.1.3 供弹窗表单与整页兜底共用）。
 *
 * 回显值来自 key_bindings() / key_entry_bindings()，与 API 判定同源——
 * 不能另外按 api_key_groups 直查，否则迁移兜底形态的老 Key 会显示成空的。
 * 同时把「已授权但不在最近 300 条里」的条目补回勾选列表，否则它在表单里
 * 看不到，保存时会被静默移除；已失去权限的节点/条目计数用于提示。
 */
function key_edit_page_data(int $uid, array $er): array
{
    $pc = key_pick_page_data($uid);
    $perms = $pc['perms'];
    $pickableGids = $pc['pickableGids'];
    $pickEntries = $pc['pickEntries'];
    $pickEntryGranted = $pc['pickEntryGranted'];

    $pickChecked = [];
    $pickEntryChecked = [];
    $editNote = '';
    $writeOnly = false;
    foreach (key_bindings($er) as $gid => $b) {
        $gid = (int)$gid;
        if (!empty($b['write']) && empty($b['read'])) {
            $writeOnly = true;
        }
        // 勾选界面里「写」自动包含「读」：只写绑定按读写回显，保存前用户能看到
        $pickChecked[$gid] = [
            'read'  => !empty($b['read']) || !empty($b['write']),
            'write' => !empty($b['write']),
        ];
    }
    foreach (key_entry_bindings($er) as $eid => $b) {
        $pickEntryChecked[(int)$eid] = [
            'read'  => true,
            'write' => !empty($b['write']),
        ];
    }
    if ($writeOnly) {
        $editNote = '原 Key 含「只写」授权：勾选界面里写权限自动包含读，保存后会按勾选结果显示（即同时可读）。';
    }

    $editLostNodes = 0;
    $editLostEntries = 0;
    $haveNodeIds = [];
    foreach ($pc['pickNodes'] as $pn) {
        $haveNodeIds[(int)$pn['id']] = true;
    }
    foreach (array_keys($pickChecked) as $gid) {
        if (!isset($haveNodeIds[(int)$gid])) {
            $editLostNodes++;
        }
    }
    if ($pickEntryChecked) {
        $listedEntries = [];
        foreach ($pickEntries as $en) {
            $listedEntries[(int)$en['id']] = true;
        }
        $missingEntries = [];
        foreach (array_keys($pickEntryChecked) as $eid) {
            if (!isset($listedEntries[(int)$eid])) {
                $missingEntries[] = (int)$eid;
            }
        }
        if ($missingEntries) {
            $ph = implode(',', array_fill(0, count($missingEntries), '?'));
            $rowsMissing = [];
            try {
                $rowsMissing = all(
                    'SELECT id, group_id, kind, title, question FROM ' . tbl('entries')
                    . ' WHERE status = 1 AND id IN (' . $ph . ')',
                    $missingEntries
                );
            } catch (Throwable $e) {
                $rowsMissing = [];
            }
            $foundMissing = [];
            foreach ($rowsMissing as $en) {
                $eid = (int)$en['id'];
                $foundMissing[$eid] = true;
                $gid = (int)$en['group_id'];
                if (!in_array($gid, $pickableGids, true)) {
                    $editLostEntries++;
                    continue;
                }
                $p = $perms[$gid] ?? group_perm($uid, $gid);
                if (!$p['read'] && !$p['write']) {
                    $editLostEntries++;
                    continue;
                }
                $pickEntries[] = $en;
                $pickEntryGranted[$eid] = ['read' => (bool)$p['read'], 'write' => (bool)$p['write']];
            }
            // 已被删除 / 已下架的条目也算「保存后会被移除」
            foreach ($missingEntries as $eid) {
                if (!isset($foundMissing[$eid])) {
                    $editLostEntries++;
                }
            }
        }
    }

    return [
        'editing'         => $er,
        'pickNodes'       => $pc['pickNodes'],
        'pickGranted'     => $pc['pickGranted'],
        'pickEntries'     => $pickEntries,
        'pickEntryGranted' => $pickEntryGranted,
        'pickEntryTotal'  => $pc['pickEntryTotal'],
        'pickChecked'     => $pickChecked,
        'pickEntryChecked' => $pickEntryChecked,
        'editNote'        => $editNote,
        'editLostNodes'   => $editLostNodes,
        'editLostEntries' => $editLostEntries,
        'editCanCreate'   => (int)($er['can_create_group'] ?? 0) === 1,
    ];
}

function ctrl_keys(): void
{
    $u = require_login();
    $uid = (int)$u['id'];

    if (is_post()) {
        csrf_check();
        $action = post('action');
        if ($action === 'create') {
            /*
             * 分级授权（3.0.0）：表单发两份平铺列表
             *   node_ids[]   勾了哪些节点（读）
             *   node_write[] 其中哪些还要写
             *
             * 用「存在即勾选」而不是 checkbox 的 value 位标记，是因为未勾选的
             * checkbox 在 $_POST 里**完全不出现**，与「没这个字段」无法区分；
             * 再叠一层 node[5][read] 的嵌套结构，在 max_input_vars 小的主机上
             * 还会被静默截断——截断后 Key 少绑几个节点，页面不报错。
             *
             * 老形状（group_ids[] + can_read/can_write 全局开关）继续收，
             * 因为 CLI 脚本与老前端还在用它；两种都传时以 node_* 为准。
             */
            $grant = key_grant_from_post($uid);
            $okNodes = $grant['nodes'];
            $okEntries = $grant['entries'];
            $canCreate = post('can_create') === '1';
            if (!$okNodes && !$okEntries && !$canCreate) {
                flash($grant['picked'] === 0
                    ? '请至少勾选一个库、组、列或一条内容，或勾选「允许创建知识库」'
                    : '你没有所选内容的权限', 'err');
                redirect(u('keys'));
            }
            $denied = $grant['denied'];
            $eDenied = $grant['entryDenied'];
            // 有勾「写」但全被降成只读时，要说清原因，否则用户以为勾选坏了
            $askedWrite = $grant['askedWrite'];
            $gotWrite = $grant['gotWrite'];
            $hasScope = (bool)($okNodes || $okEntries);

            $exp = post('expires_at');
            if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
                $exp = '';
            }
            try {
                $r = issue_api_key(
                    $uid,
                    post('name'),
                    array_values($okNodes),
                    $hasScope,
                    $gotWrite,
                    $exp !== '' ? $exp . ' 23:59:59' : null,
                    array_values($okEntries),
                    $canCreate
                );
            } catch (Throwable $e) {
                flash('生成失败：' . $e->getMessage(), 'err');
                redirect(u('keys'));
            }
            $_SESSION['new_key'] = $r['key'];
            audit('create_api_key', 'id=' . $r['id'] . ' nodes=' . implode(',', array_keys($okNodes))
                . ' entries=' . implode(',', array_keys($okEntries))
                . ' create=' . ($canCreate ? 1 : 0)
                . ' write=' . implode(',', array_map(
                    static fn($n) => (int)$n['id'],
                    array_filter($okNodes, static fn($n) => $n['write'])
                )));
            $msg = 'API Key 已创建，之后随时可以在本页查看完整 Key';
            if ($canCreate) {
                $msg .= '（已允许创建新知识库）';
            }
            if ($denied > 0) {
                $msg .= '（有 ' . $denied . ' 个节点因你没有权限已跳过）';
            }
            if ($eDenied > 0) {
                $msg .= '（有 ' . $eDenied . ' 条内容因你没有权限或已被删除已跳过）';
            }
            if ($askedWrite && !$gotWrite) {
                $msg .= '。注意：你勾了「写」，但在这些内容上你自己没有写权限，所以这把 Key 是只读的';
            }
            flash($msg);
            redirect(u('keys'));
        }
        /*
         * 3.1.2：编辑已有 Key 的名称 / 有效期 / 读写授权。
         *
         * 与新建共用 key_grant_from_post() 的校验，唯一区别是「改哪一把」：
         * 必须本人创建且未吊销。Key 明文不变，只重写授权关系，
         * 已接入的 Agent 不需要换 Key。
         */
        if ($action === 'update') {
            $kid = (int)post('id');
            $row = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ? AND user_id = ?', [$kid, $uid]);
            if (!$row) {
                flash('Key 不存在或不是你的，无法编辑', 'err');
                redirect(u('keys'));
            }
            if ((int)$row['revoked'] === 1) {
                flash('已吊销的 Key 不能编辑', 'err');
                redirect(u('keys'));
            }
            $grant = key_grant_from_post($uid);
            $okNodes = $grant['nodes'];
            $okEntries = $grant['entries'];
            $canCreate = post('can_create') === '1';
            if (!$okNodes && !$okEntries && !$canCreate) {
                flash($grant['picked'] === 0
                    ? '请至少勾选一个库、组、列或一条内容，或勾选「允许创建知识库」'
                    : '你没有所选内容的权限', 'err');
                redirect(u('keys', ['edit' => $kid]));
            }
            $name = post('name');
            if ($name === '') {
                $name = (string)$row['name'];
            }
            $exp = post('expires_at');
            if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
                $exp = '';
            }
            try {
                update_api_key_grant(
                    $kid,
                    $name,
                    array_values($okNodes),
                    array_values($okEntries),
                    $exp !== '' ? $exp . ' 23:59:59' : null,
                    $canCreate
                );
            } catch (Throwable $e) {
                flash('保存失败：' . $e->getMessage(), 'err');
                redirect(u('keys', ['edit' => $kid]));
            }
            audit('update_api_key', 'id=' . $kid
                . ' nodes=' . implode(',', array_keys($okNodes))
                . ' entries=' . implode(',', array_keys($okEntries))
                . ' create=' . ($canCreate ? 1 : 0)
                . ' write=' . implode(',', array_map(
                    static fn($n) => (int)$n['id'],
                    array_filter($okNodes, static fn($n) => !empty($n['write']))
                )));
            $msg = 'Key 授权已更新，明文不变，已接入的 Agent 无需改配置';
            if ($canCreate) {
                $msg .= '；已允许创建新知识库';
            }
            if ($grant['denied'] > 0) {
                $msg .= '（有 ' . $grant['denied'] . ' 个节点因你没有权限已跳过）';
            }
            if ($grant['entryDenied'] > 0) {
                $msg .= '（有 ' . $grant['entryDenied'] . ' 条内容因你没有权限或已被删除已跳过）';
            }
            if ($grant['askedWrite'] && !$grant['gotWrite']) {
                $msg .= '。注意：你勾了「写」，但在这些内容上你自己没有写权限，所以这把 Key 是只读的';
            }
            flash($msg);
            redirect(u('keys'));
        }
        if ($action === 'revoke') {
            $kid = (int)post('id');
            $row = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ? AND user_id = ?', [$kid, $uid]);
            if ($row) {
                update_row('api_keys', $kid, ['revoked' => 1]);
                audit('revoke_api_key', 'id=' . $kid);
                flash('已吊销');
            }
            redirect(u('keys'));
        }
    }

    $newKey = $_SESSION['new_key'] ?? null;
    unset($_SESSION['new_key']);

    /*
     * 3.1.3：编辑已有 Key（?r=keys&edit=ID）改为弹窗。
     *
     * 点击列表里的「编辑」由前端异步取 ?r=key_edit_form&id=ID 的片段填进弹窗，
     * 不刷新整页；整页访问带 edit 参数时直接把弹窗预打开（无 JS 兜底）。
     * 只能编辑本人创建、未吊销的 Key。
     */
    $editCtx = null;
    $editId = (int)get_q('edit');
    if ($editId > 0) {
        $er = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ? AND user_id = ?', [$editId, $uid]);
        if (!$er) {
            flash('Key 不存在或不是你的，无法编辑', 'err');
            redirect(u('keys'));
        }
        if ((int)$er['revoked'] === 1) {
            flash('已吊销的 Key 不能编辑', 'err');
            redirect(u('keys'));
        }
        $editCtx = key_edit_page_data($uid, $er);
    }

    $rows = all('SELECT k.*, g.name AS group_name, g.slug AS group_slug
                 FROM ' . tbl('api_keys') . ' k
                 LEFT JOIN ' . tbl('groups') . ' g ON g.id = k.group_id
                 WHERE k.user_id = ? ORDER BY k.id DESC', [$uid]);
    // 可勾选范围（新建表单 + 编辑弹窗共用同一份计算）
    $pickCtx = key_pick_page_data($uid);
    $groups = $pickCtx['groups'];
    $perms = $pickCtx['perms'];
    /*
     * 每把 Key 的分组清单（2.8.2）。
     *
     * 列表要显示「绑了哪几个组」，但一把 Key 一条查询会变成 N+1。
     * 一次把当前用户所有 Key 的绑定关系捞出来，在内存里按 key_id 分组。
     * 走 key_group_ids() 而不是直接查连接表：那个函数带「连接表为空退回主分组」
     * 的兜底，页面显示才能跟 API 实际生效的范围一致——否则会出现
     * 「页面说绑了 1 个组、Agent 实际能读 2 个」这种谁也说不清的状态。
     */
    $bindByKey = [];
    $entryByKey = [];
    foreach ($rows as $r) {
        $kid = (int)$r['id'];
        $bindByKey[$kid] = key_group_ids($r);
        /*
         * 条目白名单（3.0.0）。列表里必须显示「还单独授权了哪几条」，
         * 否则用户看到「分组：组1」会以为只授了组1，想不起来自己还勾过几篇——
         * 而这几篇恰恰是最敏感的那几条（单独授权的东西总是特别的）。
         */
        $eids = array_keys(key_entry_bindings($r));
        if ($eids) {
            $entryByKey[$kid] = $eids;
        }
    }
    $groupNames = [];
    if ($bindByKey) {
        $allGids = [];
        foreach ($bindByKey as $gs) {
            foreach ($gs as $g) {
                $allGids[$g] = true;
            }
        }
        if ($allGids) {
            $ids = array_keys($allGids);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            foreach (all('SELECT id, name, slug FROM ' . tbl('groups') . " WHERE id IN ($ph)", $ids) as $g) {
                $groupNames[(int)$g['id']] = $g;
            }
        }
    }
    $entryLabels = [];
    if ($entryByKey) {
        $allE = [];
        foreach ($entryByKey as $es) {
            foreach ($es as $e) {
                $allE[$e] = true;
            }
        }
        if ($allE) {
            $ids = array_keys($allE);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            foreach (all('SELECT id, kind, title, question FROM ' . tbl('entries') . " WHERE id IN ($ph)", $ids) as $e) {
                $lb = trim((string)($e['title'] ?: $e['question']));
                $entryLabels[(int)$e['id']] = [
                    'kind'  => (string)$e['kind'],
                    'label' => $lb !== '' ? $lb : ('#' . (int)$e['id']),
                ];
            }
        }
    }
    // 回显用的脱敏文本；旧版本创建的 Key 只有哈希，key_plain 为空，页面会提示重建
    foreach ($rows as &$r) {
        $plain = secret_decrypt((string)($r['key_plain'] ?? ''));
        $r['key_mask'] = $plain !== '' ? secret_mask($plain) : '';
    }
    unset($r);
    view('keys', [
        'title' => '我的 API Key', 'rows' => $rows, 'groups' => $groups,
        'perms' => $perms, 'newKey' => $newKey,
        'bindByKey' => $bindByKey, 'groupNames' => $groupNames,
        'entryByKey' => $entryByKey, 'entryLabels' => $entryLabels,
        'pickNodes' => $pickCtx['pickNodes'], 'pickGranted' => $pickCtx['pickGranted'],
        'pickEntries' => $pickCtx['pickEntries'], 'pickEntryGranted' => $pickCtx['pickEntryGranted'],
        'pickEntryTotal' => $pickCtx['pickEntryTotal'],
        'editCtx' => $editCtx,
    ]);
}

/**
 * 编辑 Key 弹窗的表单片段（3.1.3）。
 *
 * 点击列表里的「编辑」时前端 fetch 这个地址，把返回的 HTML 塞进弹窗；
 * 只输出表单片段（不带 layout），回显/权限校验与整页编辑完全相同。
 * 失败返回 JSON 错误（401/403/404），前端在弹窗里直接显示原因。
 */
function ctrl_key_edit_form(): void
{
    header('Cache-Control: no-store');
    $u = current_user();
    if (!$u) {
        json_out(['ok' => false, 'error' => ['code' => 'unauthorized', 'message' => '请先登录']], 401);
    }
    $uid = (int)$u['id'];
    $kid = (int)get_q('id');
    $er = $kid > 0
        ? one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ? AND user_id = ?', [$kid, $uid])
        : null;
    if (!$er) {
        json_out(['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Key 不存在或不是你的，无法编辑']], 404);
    }
    if ((int)$er['revoked'] === 1) {
        json_out(['ok' => false, 'error' => ['code' => 'revoked', 'message' => '已吊销的 Key 不能编辑']], 403);
    }
    view('_key_edit_form', ['ctx' => key_edit_page_data($uid, $er)], false);
}

/**
 * 取 Key 明文（JSON）。只有创建者本人能取，管理员也不能看别人的 Key——
 * 能看就等于能冒充对方的 Agent，这条边界不能为了省事放开。
 */
function ctrl_key_reveal(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $u = require_login();
    $id = (int)get_q('id');

    if (is_post()) {
        csrf_check();
    }

    $row = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ?', [$id]);
    if (!$row) {
        json_out(['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Key 不存在']], 404);
    }
    if ((int)$row['user_id'] !== (int)$u['id']) {
        json_out(['ok' => false, 'error' => ['code' => 'forbidden', 'message' => '只能查看自己创建的 Key']], 403);
    }
    if ((int)$row['revoked'] === 1) {
        json_out(['ok' => false, 'error' => ['code' => 'revoked', 'message' => '该 Key 已吊销，无法查看']], 403);
    }
    $plain = secret_decrypt((string)($row['key_plain'] ?? ''));
    if ($plain === '') {
        json_out([
            'ok' => false,
            'error' => [
                'code' => 'legacy',
                'message' => '这条 Key 是旧版本创建的，明文没有留存、无法还原。吊销后用新版本重建一个即可长期查看。',
            ],
        ], 404);
    }
    json_out(['ok' => true, 'data' => ['id' => $id, 'key' => $plain, 'mask' => secret_mask($plain)]]);
}

/* ---------------- 后台 ---------------- */

function ctrl_admin(): void
{
    require_admin();
    $counts = [
        'users'   => (int)val('SELECT COUNT(*) FROM ' . tbl('users'), [], 0),
        'groups'  => (int)val('SELECT COUNT(*) FROM ' . tbl('groups'), [], 0),
        'entries' => (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE status = 1', [], 0),
        'keys'    => (int)val('SELECT COUNT(*) FROM ' . tbl('api_keys') . ' WHERE revoked = 0', [], 0),
    ];
    $dbSize = 0;
    if (db_driver() === 'sqlite') {
        $p = cfg()['db']['sqlite_path'];
        $dbSize = is_file($p) ? (int)filesize($p) : 0;
    }
    view('admin_home', [
        'title' => '后台', 'counts' => $counts, 'dbSize' => $dbSize,
        'recentLogs' => all('SELECT * FROM ' . tbl('audit_log') . ' ORDER BY id DESC LIMIT 12'),
    ]);
}

function ctrl_admin_users(): void
{
    require_admin();
    if (is_post()) {
        csrf_check();
        $action = post('action');
        if ($action === 'create') {
            $username = post('username');
            $pwd = post('password');
            $nick = nick_clean(post('display_name')) ?: $username;
            if (!preg_match('/^[A-Za-z0-9_.@-]{3,64}$/', $username)) {
                flash('用户名只能用字母数字和 _ . @ -，3~64 位', 'err');
            } elseif (strlen($pwd) < 8) {
                flash('密码至少 8 位', 'err');
            } elseif (one('SELECT id FROM ' . tbl('users') . ' WHERE username = ?', [$username])) {
                flash('用户名已存在', 'err');
            } elseif (($nickErr = nick_error($nick)) !== '') {
                flash($nickErr, 'err');
            } else {
                $id = create_user($username, $pwd, $nick, 'user');
                $email = mail_email_norm(post('email'));
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !mail_user_by_email($email)) {
                    update_row('users', $id, ['email' => $email, 'email_verified_at' => now_str()]);
                }
                audit('create_user', $username);
                flash('用户已创建，请到「分组授权」给他分配权限');
                redirect(u('admin_perm', ['uid' => $id]));
            }
        }
        if ($action === 'reset') {
            $id = (int)post('id');
            $pwd = post('password');
            if (strlen($pwd) < 8) {
                flash('密码至少 8 位', 'err');
            } else {
                update_row('users', $id, ['password_hash' => password_hash($pwd, PASSWORD_DEFAULT)]);
                audit('reset_password', 'user=' . $id);
                flash('密码已重置');
            }
        }
        if ($action === 'email') {
            $id = (int)post('id');
            $email = mail_email_norm(post('email'));
            $row = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [$id]);
            $other = $email !== '' ? mail_user_by_email($email) : null;
            if (!$row) {
                flash('用户不存在', 'err');
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash('邮箱格式不对', 'err');
            } elseif ($other && (int)$other['id'] !== $id) {
                flash('这个邮箱已被其他账号使用', 'err');
            } else {
                update_row('users', $id, [
                    'email'             => $email !== '' ? $email : null,
                    'email_verified_at' => $email !== '' ? now_str() : null,
                ]);
                audit('admin_set_email', 'user=' . $id);
                flash($email !== ''
                    ? '邮箱已保存，并视为已验证（管理员代设）。之后的通知、找回密码都能用'
                    : '邮箱已清空，该账号不再收通知');
            }
        }
        if ($action === 'toggle') {
            $id = (int)post('id');
            $row = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [$id]);
            if ($row) {
                if ((int)$row['id'] === (int)current_user()['id']) {
                    flash('不能停用自己', 'err');
                } else {
                    update_row('users', $id, ['status' => (int)$row['status'] === 1 ? 0 : 1]);
                    flash('状态已切换');
                }
            }
        }
        if ($action === 'delete') {
            $id = (int)post('id');
            if ($id === (int)current_user()['id']) {
                flash('不能删除自己', 'err');
            } else {
                // 私有空间不跟着账号一起消失：转为共享分组，内容留给管理员处置
                $spaces = all('SELECT name FROM ' . tbl('groups') . ' WHERE owner_id = ?', [$id]);
                q('UPDATE ' . tbl('groups') . ' SET owner_id = 0 WHERE owner_id = ?', [$id]);
                q('DELETE FROM ' . tbl('group_user') . ' WHERE user_id = ?', [$id]);
                q('UPDATE ' . tbl('api_keys') . ' SET revoked = 1 WHERE user_id = ?', [$id]);
                q('DELETE FROM ' . tbl('users') . ' WHERE id = ?', [$id]);
                audit('delete_user', 'user=' . $id . ' spaces=' . count($spaces));
                flash(count($spaces) > 0
                    ? '用户已删除；其 ' . count($spaces) . ' 个私有空间已转为共享分组，内容保留在「分组管理」里'
                    : '用户已删除');
            }
        }
        redirect(u('admin_users'));
    }
    $rows = all('SELECT u.*,
                        (SELECT COUNT(*) FROM ' . tbl('groups') . ' g WHERE g.owner_id = u.id) AS spaces
                 FROM ' . tbl('users') . ' u ORDER BY u.role, u.id');
    view('admin_users', ['title' => '用户管理', 'rows' => $rows]);
}

function ctrl_admin_perm(): void
{
    require_admin();
    $uid = (int)get_q('uid', '0');
    $user = one('SELECT * FROM ' . tbl('users') . ' WHERE id = ?', [$uid]);
    if (!$user) {
        $list = all('SELECT * FROM ' . tbl('users') . ' ORDER BY role, id');
        view('admin_perm_pick', ['title' => '分组授权', 'rows' => $list]);
        return;
    }
    $allGroups = all('SELECT g.*, u.username AS owner_name
                      FROM ' . tbl('groups') . ' g
                      LEFT JOIN ' . tbl('users') . ' u ON u.id = g.owner_id
                      ORDER BY g.path, g.sort, g.id');
    // 私有空间不参与授权：只有归属人自己能进，管理员也不能把人塞进去
    $groups = array_values(array_filter($allGroups, fn($g) => !is_private_group($g)));
    $privateSpaces = array_values(array_filter($allGroups, fn($g) => is_private_group($g)));

    /**
     * 3.0.0：后台授权也是树。
     *
     * 为什么不能只给「根节点（库）」授权：项目里常常需要「只给某个组」——
     * 比如外包只该看「参考资料」组，不该看「业务数据」。整库放出去之后
     * 靠人自觉，一旦出事就是数据事故。
     *
     * 这里不做继承提示（不像 Key 页）：后台是在**配置成员权限**，
     * 勾了库就写库这一行；勾组就写组这一行。用户读内容时由 group_perm()
     * 按祖先链取最宽松——两处口径不同是刻意的：授权记「你被明确授了什么」，
     * 判定算「你实际能看什么」。这也让「撤掉库的授权」不会顺手把
     * 单独授过的组一起撤掉。
     */
    if (is_post()) {
        csrf_check();
        /**
         * 收两种提交形状：
         *   node_ids[] / node_write[]   ← 3.0.0 树形勾选（当前模板）
         *   read[] / write[]            ← 2.x 平铺表格（老缓存模板、外部脚本）
         * 都接受而不是只认新的：这个页面在后台，万一用户浏览器缓存了旧模板，
         * 提交上来的是旧字段，只认新字段会因为「一个都没勾」把权限全清空——
         * 那是灾难级误操作（一群人突然失去所有访问）。
         */
        if (isset($_POST['node_ids']) || isset($_POST['node_write'])) {
            $read = (array)($_POST['node_ids'] ?? []);
            $write = (array)($_POST['node_write'] ?? []);
        } else {
            $read = (array)($_POST['read'] ?? []);
            $write = (array)($_POST['write'] ?? []);
        }
        // 只重建「公共分组」的授权，私有空间原有的成员关系保持不动
        $privateIds = array_map(fn($g) => (int)$g['id'], $privateSpaces);
        if ($privateIds) {
            $in = implode(',', array_fill(0, count($privateIds), '?'));
            q('DELETE FROM ' . tbl('group_user') . ' WHERE user_id = ? AND group_id NOT IN (' . $in . ')',
                array_merge([$uid], $privateIds));
        } else {
            q('DELETE FROM ' . tbl('group_user') . ' WHERE user_id = ?', [$uid]);
        }
        $readStr = array_map('strval', $read);
        $writeStr = array_map('strval', $write);
        foreach ($groups as $g) {
            $gid = (int)$g['id'];
            // 写必然含读：只勾了「写」而没勾「读」时，按写处理并补上读，
            // 否则会造出「能改但看不见」的成员关系（页面列表里看不到，却能写进去）
            $w = in_array((string)$gid, $writeStr, true) ? 1 : 0;
            $r = (in_array((string)$gid, $readStr, true) || $w) ? 1 : 0;
            if ($r || $w) {
                insert_row('group_user', [
                    'group_id' => $gid, 'user_id' => $uid,
                    'can_read' => $r ? 1 : 0, 'can_write' => $w ? 1 : 0,
                    'created_at' => now_str(),
                ]);
            }
        }
        audit('set_group_perms', 'user=' . $uid);
        flash('权限已保存');
        redirect(u('admin_perm', ['uid' => $uid]));
    }
    $perms = user_perms($uid);
    // 树渲染需要 parent_id/path/depth，$allGroups 已经带全（SELECT g.*）
    $pickGranted = [];
    foreach ($groups as $g) {
        $pickGranted[(int)$g['id']] = ['read' => true, 'write' => true];
    }
    /*
     * 这里**不列条目**，是刻意的。
     *
     * 本页授的是「成员 ↔ 节点」关系（group_user 表），而条目级白名单只存在于
     * API Key 上（api_key_entries）。在这里也放出条目勾选，会让人以为
     * 「把这个成员加到某篇文档」是个成立的配置——实际上成员权限是范围制的，
     * 他要读那篇文档必须先能进它所在的组。
     *
     * 真要支持「成员只能看某一篇」得再建一张 group_user_entries 表，并把
     * group_perm() 的返回结构扩成带条目集合——那是另一个功能，不在这次改造里。
     * 把半成品摆出来比不做更糟：用户勾了、保存成功、实际不生效。
     */
    view('admin_perm', [
        'title' => '分组授权 · ' . $user['username'], 'user' => $user,
        'groups' => $groups, 'perms' => $perms, 'privateSpaces' => $privateSpaces,
        'pickGranted' => $pickGranted,
    ]);
}

function ctrl_admin_groups(): void
{
    $u = require_admin();
    if (is_post()) {
        csrf_check();
        $action = post('action');
        if ($action === 'create' || $action === 'update') {
            $name = nick_clean(post('name'));
            if ($name === '') {
                flash('分组名称不能为空', 'err');
            } else {
                $data = [
                    'name' => mb_substr($name, 0, 120, 'UTF-8'),
                    'description' => mb_substr(post('description'), 0, 480, 'UTF-8'),
                    'sort' => (int)post('sort', '0'),
                ];
                if ($action === 'create') {
                    $data['slug'] = make_slug($name);
                    $data['created_at'] = now_str();
                    $gid = insert_row('groups', $data);
                    // 2.3.0：后台建的共享分组（owner_id=0）没有归属人，前台又不再给管理员全通，
                    // 必须把创建者记成成员，否则他自己在用户页面里也看不到这个分组。
                    group_member_ensure($gid, (int)$u['id']);
                    perm_flush((int)$u['id']);
                    audit('create_group', $name);
                    flash('分组已创建，记得给用户授权');
                    redirect(u('admin_groups', ['scope' => post('scope') === 'users' ? 'users' : null]));
                } else {
                    $id = (int)post('id');
                    $slugIn = post('slug');
                    if ($slugIn !== '') {
                        $data['slug'] = make_slug($slugIn, $id);
                    }
                    // 私有空间的名称始终带归属人昵称，管理员改了也只改后半截
                    $g = group_by_id($id);
                    if ($g && (int)$g['owner_id'] > 0) {
                        $nick = group_owner_nick($g) ?: '用户' . (int)$g['owner_id'];
                        $data['name'] = nick_group_name($nick, group_base_of($name, $nick));
                    }
                    update_row('groups', $id, $data);
                    audit('update_group', $data['name']);
                    flash('分组已更新');
                }
            }
        }
        if ($action === 'delete') {
            $id = (int)post('id');
            $n = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE group_id = ?', [$id], 0);
            if ($n > 0) {
                flash('该分组下还有 ' . $n . ' 条内容，请先清空或转移', 'err');
            } else {
                q('DELETE FROM ' . tbl('group_user') . ' WHERE group_id = ?', [$id]);
                q('DELETE FROM ' . tbl('groups') . ' WHERE id = ?', [$id]);
                audit('delete_group', 'group=' . $id);
                flash('分组已删除');
            }
        }
        redirect(u('admin_groups', ['scope' => post('scope') === 'users' ? 'users' : null]));
    }
    $me = (int)$u['id'];
    $scope = get_q('scope') === 'users' ? 'users' : 'mine';
    $where = $scope === 'users'
        ? 'g.owner_id > 0 AND g.owner_id <> ?'
        : '(g.owner_id = 0 OR g.owner_id = ?)';
    $rows = all('SELECT g.*, u.username AS owner_name, u.display_name AS owner_nick,
                        (SELECT COUNT(*) FROM ' . tbl('entries') . ' e WHERE e.group_id = g.id AND e.status = 1) AS cnt
                 FROM ' . tbl('groups') . ' g
                 LEFT JOIN ' . tbl('users') . ' u ON u.id = g.owner_id
                 WHERE ' . $where . '
                 ORDER BY g.sort, g.id', [$me]);
    $cntMine = (int)val('SELECT COUNT(*) FROM ' . tbl('groups') . ' WHERE owner_id = 0 OR owner_id = ?', [$me], 0);
    $cntUsers = (int)val('SELECT COUNT(*) FROM ' . tbl('groups') . ' WHERE owner_id > 0 AND owner_id <> ?', [$me], 0);
    view('admin_groups', [
        'title' => '分组管理', 'rows' => $rows, 'scope' => $scope,
        'cntMine' => $cntMine, 'cntUsers' => $cntUsers,
    ]);
}

function ctrl_admin_keys(): void
{
    require_admin();
    if (is_post()) {
        csrf_check();
        $kid = (int)post('id');
        $row = one('SELECT * FROM ' . tbl('api_keys') . ' WHERE id = ?', [$kid]);
        if ($row) {
            update_row('api_keys', $kid, ['revoked' => (int)$row['revoked'] === 1 ? 0 : 1]);
            audit('admin_toggle_key', 'id=' . $kid);
            flash('状态已切换');
        }
        redirect(u('admin_keys'));
    }
    $rows = all('SELECT k.*, u.username, g.name AS group_name
                 FROM ' . tbl('api_keys') . ' k
                 LEFT JOIN ' . tbl('users') . ' u ON u.id = k.user_id
                 LEFT JOIN ' . tbl('groups') . ' g ON g.id = k.group_id
                 ORDER BY k.id DESC');
    // 2.8.2：一把 Key 可能绑多个分组，总览页也得看全，否则管理员会以为
    // 「这把 Key 只在一个组里」，出问题时按单组排查方向就错了。
    $bindByKey = [];
    $gidSet = [];
    foreach ($rows as $r) {
        $gs = key_group_ids($r);
        $bindByKey[(int)$r['id']] = $gs;
        foreach ($gs as $g) {
            $gidSet[$g] = true;
        }
    }
    $groupNames = [];
    if ($gidSet) {
        $ids = array_keys($gidSet);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        foreach (all('SELECT id, name FROM ' . tbl('groups') . " WHERE id IN ($ph)", $ids) as $g) {
            $groupNames[(int)$g['id']] = (string)$g['name'];
        }
    }
    view('admin_keys', ['title' => 'API Key 总览', 'rows' => $rows,
        'bindByKey' => $bindByKey, 'groupNames' => $groupNames]);
}

/* ---------------- 系统级 API Key（2.7.0，超管） ---------------- */

/**
 * 后台「系统 Key」页。
 *
 * 与 ctrl_admin_keys()（用户端知识库 Key 总览）是两件事，刻意不放同一页：
 *   - 那张表绑定分组，这把 Key 跨全站，权限模型完全不同
 *   - 那张页只能吊销/恢复，这页要能创建、勾权限、看明文
 * 混在一起的结果是管理员分不清「我该建哪个」，而两者的风险等级差一个数量级。
 *
 * 谁能进：require_admin()。谁能看明文：只有创建者本人（与用户端 Key 同一口径）——
 * 能看明文就等于能冒充 Agent 做任何事，包括改源码。
 */
function ctrl_admin_syskeys(): void
{
    $u = require_admin();
    $uid = (int)$u['id'];
    // 这页有明文、有权限勾选，任何缓存都可能把别人的 Key 漏给下一个人
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    if (is_post()) {
        csrf_check();
        $action = post('action');

        if ($action === 'create') {
            // 权限位：表单里没勾的就是没权限。用 syskey_perm_cols() 白名单收口，
            // 免得有人手工构造一个 status=1 之类的字段混进 insert_row。
            $perms = [];
            foreach (syskey_perm_cols() as $col) {
                $perms[$col] = post($col) === '1';
            }
            // 至少要有一样：一个什么都不能干的 Key 只会让人以为坏了
            $any = false;
            foreach (syskey_domains() as $d => $meta) {
                if ($perms[$d . '_read'] || $perms[$d . '_write']) {
                    $any = true;
                    break;
                }
            }
            if (!$any) {
                flash('请至少勾选一块领域的权限，否则这个 Key 生成出来什么也做不了', 'err');
                redirect(u('admin_syskeys'));
            }
            if (!$perms['ch_rest'] && !$perms['ch_mcp']) {
                flash('请至少开通一个通道（REST 或 MCP），否则 Key 连不上任何接口', 'err');
                redirect(u('admin_syskeys'));
            }
            // 「含敏感明文」必须二次确认：勾选框 + 确认框，服务端再验一次
            if ($perms['allow_plain'] && post('plain_confirm') !== '1') {
                flash('「含敏感明文」需要勾选下方的确认项才能生效', 'err');
                redirect(u('admin_syskeys'));
            }
            $exp = post('expires_at');
            if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) {
                $exp = '';
            }
            $r = syskey_issue(
                post('name'),
                $perms,
                $exp !== '' ? $exp . ' 23:59:59' : null,
                $uid,
                post('note')
            );
            $_SESSION['new_syskey'] = $r['key'];
            audit('create_system_key', 'id=' . $r['id'] . ' perms=' . syskey_perm_summary(array_merge(
                array_fill_keys(syskey_perm_cols(), 0),
                array_map(fn($v) => $v ? 1 : 0, $perms)
            )));
            flash('系统 Key 已创建，完整明文只在本页显示这一次');
            redirect(u('admin_syskeys'));
        }

        if ($action === 'toggle') {
            $kid = (int)post('id');
            $row = one('SELECT * FROM ' . tbl('system_keys') . ' WHERE id = ?', [$kid]);
            if ($row) {
                $to = (int)$row['revoked'] === 1 ? 0 : 1;
                syskey_revoke($kid, $to === 1);
                audit($to === 1 ? 'revoke_system_key' : 'restore_system_key', 'id=' . $kid);
                flash($to === 1 ? '已吊销，用它的 Agent 会立刻失效' : '已恢复');
            }
            redirect(u('admin_syskeys'));
        }

        if ($action === 'allow_plain') {
            // 单独一个开关，不走创建表单：已经发出去的 Key 也该能事后调整
            $kid = (int)post('id');
            $on = post('on') === '1';
            $row = one('SELECT * FROM ' . tbl('system_keys') . ' WHERE id = ?', [$kid]);
            if ($row) {
                $who = (int)($row['created_by'] ?? 0);
                if ($who !== $uid) {
                    flash('只能改自己创建的 Key 的敏感明文开关', 'err');
                    redirect(u('admin_syskeys'));
                }
                update_row('system_keys', $kid, ['allow_plain' => $on ? 1 : 0]);
                audit($on ? 'syskey_allow_plain_on' : 'syskey_allow_plain_off', 'id=' . $kid);
                flash($on ? '已允许读取敏感明文（每次读都会写审计）' : '已关闭敏感明文');
            }
            redirect(u('admin_syskeys'));
        }

        if ($action === 'delete') {
            $kid = (int)post('id');
            $row = one('SELECT * FROM ' . tbl('system_keys') . ' WHERE id = ?', [$kid]);
            if ($row) {
                q('DELETE FROM ' . tbl('system_keys') . ' WHERE id = ?', [$kid]);
                audit('delete_system_key', 'id=' . $kid . ' name=' . $row['name']);
                flash('已彻底删除（这条记录不再存在，审计日志里保留了 id 与名字）');
            }
            redirect(u('admin_syskeys'));
        }
    }

    $newKey = $_SESSION['new_syskey'] ?? null;
    unset($_SESSION['new_syskey']);

    $rows = all('SELECT k.*, u.username AS creator FROM ' . tbl('system_keys') . ' k
                 LEFT JOIN ' . tbl('users') . ' u ON u.id = k.created_by
                 ORDER BY k.id DESC');
    // 回显用的掩码：只有创建者本人有 key_plain 的解密能力（其实谁都能解，但只在本人页面显示）
    foreach ($rows as &$r) {
        $plain = secret_decrypt((string)($r['key_plain'] ?? ''));
        $r['key_mask'] = $plain !== '' ? syskey_mask($plain) : '';
        $r['state'] = syskey_state($r);
        $r['perm_text'] = syskey_perm_summary($r);
        $r['ch_text'] = syskey_channel_summary($r);
        $r['mine'] = (int)($r['created_by'] ?? 0) === $uid;
    }
    unset($r);

    view('admin_syskeys', [
        'title'    => '系统 Key',
        'rows'     => $rows,
        'newKey'   => $newKey,
        'domains'  => syskey_domains(),
        'channels' => syskey_channels(),
        'uid'      => $uid,
    ]);
}

/**
 * 取系统 Key 明文（JSON）。
 *
 * 边界与用户端 ctrl_key_reveal() 一致：只有创建者本人能取。
 * 但要求更严一格——这里是管理员上下文，所以要**双重**校验：
 * ① 当前人是管理员（能进后台）；② 这条 Key 是本人创建的。
 * 少任何一条，管理员 A 就能拿到管理员 B 签出的全能 Key，
 * 那等于后台的「谁创建的」这一列完全没有意义。
 */
function ctrl_admin_syskey_reveal(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $u = require_admin();
    $id = (int)get_q('id');

    $row = one('SELECT * FROM ' . tbl('system_keys') . ' WHERE id = ?', [$id]);
    if (!$row) {
        json_out(['ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Key 不存在']], 404);
    }
    if ((int)($row['created_by'] ?? 0) !== (int)$u['id']) {
        json_out(['ok' => false, 'error' => [
            'code' => 'forbidden',
            'message' => '只能查看自己创建的 Key。别人签出的 Key 明文对他本人有效，需要请联系他重置。',
        ]], 403);
    }
    if ((int)$row['revoked'] === 1) {
        json_out(['ok' => false, 'error' => ['code' => 'revoked', 'message' => '该 Key 已吊销，明文不再提供']], 403);
    }
    $plain = secret_decrypt((string)($row['key_plain'] ?? ''));
    if ($plain === '') {
        json_out(['ok' => false, 'error' => [
            'code' => 'legacy',
            'message' => '这条 Key 的明文解不开（可能是 security.pepper 变过）。吊销后重建一把即可。',
        ]], 404);
    }
    // 看明文本身要留痕：这是「能冒充 Agent 做任何事」的凭证
    audit('reveal_system_key', 'id=' . $id . ' name=' . $row['name']);
    json_out(['ok' => true, 'data' => ['id' => $id, 'key' => $plain, 'mask' => syskey_mask($plain)]]);
}

/* ---------------- 内容管理（超管） ---------------- */

function ctrl_admin_content(): void
{
    $u = require_admin();
    $gid = (int)get_q('gid', '0');
    $groups = all('SELECT * FROM ' . tbl('groups') . ' ORDER BY sort, id');
    if (!$groups) {
        view('admin_content', ['title' => '内容管理', 'groups' => [], 'group' => null, 'rows' => [], 'pg' => paginate(0, 20, 1), 'kind' => '']);
        return;
    }
    if ($gid <= 0) {
        $gid = (int)$groups[0]['id'];
    }
    $group = group_by_id($gid);
    $kind = in_array(get_q('kind'), ['qa', 'doc', 'sheet', 'datatable'], true) ? get_q('kind') : '';
    $q = get_q('q');
    $where = 'group_id = ? AND status = 1';
    $p = [$gid];
    if ($kind !== '') {
        $where .= ' AND kind = ?';
        $p[] = $kind;
    }
    if ($q !== '') {
        // ESCAPE 见 text.php like_term()：不转义 % 的话搜「50%」会命中全表
        $where .= " AND (title LIKE ? ESCAPE '\\' OR question LIKE ? ESCAPE '\\')";
        $p[] = like_term($q);
        $p[] = like_term($q);
    }
    $page = max(1, (int)get_q('p', '1'));
    $per = 20;
    $total = (int)val('SELECT COUNT(*) FROM ' . tbl('entries') . ' WHERE ' . $where, $p, 0);
    $pg = paginate($total, $per, $page);
    $rows = all('SELECT * FROM ' . tbl('entries') . ' WHERE ' . $where
        . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $per . ' OFFSET ' . $pg['offset'], $p);
    view('admin_content', [
        'title' => '内容管理', 'groups' => $groups, 'group' => $group,
        'rows' => $rows, 'pg' => $pg, 'kind' => $kind, 'q' => $q,
    ]);
}

/** 前台编辑条目：只按分组写权限，管理员在这里也只是普通用户 */
function ctrl_entry_edit(): void
{
    entry_edit_run(false);
}

/** 后台编辑条目（管理后台 → 内容）：管理员在这里是全通身份，返回也回后台 */
function ctrl_admin_entry_edit(): void
{
    require_admin();
    entry_edit_run(true);
}

/**
 * 删除一个外链视频（2.8.2）。
 *
 * 权限跟着**条目所在分组**的写权限走，不看视频自己的 group_id：
 * 视频只是条目的附件性质，判定依据应该是「你能不能改这条内容」。
 * 单独开一个端点而不是塞进条目编辑表单的批量提交：视频是在**查看页**上
 * 直接点「移除」的，那时用户并没有打开编辑表单。
 */
function ctrl_video_delete(): void
{
    if (!is_post()) {
        http_response_code(405);
        exit('只接受 POST');
    }
    $u = require_login();
    csrf_check();
    $id = (int)post('id');
    $v = video_by_id($id);
    if (!$v) {
        flash('这个视频已经不存在了', 'err');
        back(u());
    }
    $e = one('SELECT * FROM ' . tbl('entries') . ' WHERE id = ?', [(int)$v['entry_id']]);
    if (!$e) {
        // 条目没了，视频是孤儿，顺手清掉，不然会一直挂在分组里
        video_delete($id);
        flash('所属条目已删除，视频记录已清理', 'err');
        back(u());
    }
    if (!can_write_group((int)$u['id'], (int)$e['group_id'])) {
        http_response_code(403);
        exit('403 没有该分组的写权限');
    }
    video_delete($id);
    audit('delete_video', 'id=' . $id . ' entry=' . (int)$v['entry_id']);
    flash('已移除');
    $backUrl = post('back');
    if ($backUrl !== '' && !preg_match('#^https?://#i', $backUrl)) {
        // 只接受站内相对地址，避免被当成开放重定向
        redirect(base_path() . '/' . ltrim($backUrl, '/'));
    }
    redirect(u('entry', ['id' => (int)$v['entry_id']]));
}

/**
 * 分组复制 / 迁移给另一个用户（2.8.2）。
 *
 * 谁能用：
 *   - 私有分组：只有归属人本人（他自己的东西，想给谁给谁）
 *   - 共享分组：管理员
 * 这份判定复用 can_rename_group()——「谁能改这个组的名字」和「谁能把这个组交出去」
 * 是同一档权限（都是结构性变更），再写一套判定必然有一天不同步。
 *
 * 为什么复制给自己也允许：一个组用久了想拆成两个（比如「售后」拆成「退换」和「维修」），
 * 复制一份再删掉不要的内容，比一条条重建快得多。所以「目标用户」允许等于自己。
 */
function ctrl_group_copy(): void
{
    $u = require_login();
    $uid = (int)$u['id'];
    $srcId = (int)get_q('id', post('id', '0'));
    $src = group_by_id($srcId);
    if (!$src) {
        http_response_code(404);
        exit('分组不存在');
    }
    if (!can_rename_group($uid, $srcId)) {
        http_response_code(403);
        exit('403 只有这个分组的归属人（或管理员）可以复制 / 迁移');
    }

    if (is_post()) {
        csrf_check();
        $mode = post('mode') === 'move' ? 'move' : 'copy';

        /*
         * 目标用户。用户在界面上填的是「对方的用户 ID」（u_xxxxxxxxxx），
         * 不是内部自增 id——自增 id 可枚举，不该被当成对外标识。
         * 留空表示给自己。
         */
        $codeIn = trim(post('target_uid'));
        $target = null;
        if ($codeIn !== '') {
            $target = user_by_uid_code($codeIn);
            if (!$target) {
                flash('找不到用户 ID「' . $codeIn . '」，让对方在「账号」页复制自己的 ID 给你', 'err');
                redirect(u('group_copy', ['id' => $srcId]));
            }
            if ((int)$target['status'] !== 1) {
                flash('对方账号已被禁用，不能接收分组', 'err');
                redirect(u('group_copy', ['id' => $srcId]));
            }
        }
        $targetId = $target ? (int)$target['id'] : $uid;

        // 目标名称：必填。私有分组要拼「对方昵称 · 名称」，共享分组直接用填的
        $nameIn = nick_clean(post('name'));
        if ($nameIn === '') {
            flash('请填写新分组的名称', 'err');
            redirect(u('group_copy', ['id' => $srcId]));
        }
        if ($targetId > 0) {
            $nick = $target ? nick_of($target) : nick_of($u);
            $fullName = nick_group_name($nick, $nameIn);
        } else {
            $fullName = mb_substr($nameIn, 0, 120, 'UTF-8');
        }

        $r = group_transfer($srcId, $mode, $targetId, $fullName, mb_substr(post('description'), 0, 480, 'UTF-8'), $uid);
        if (!$r['ok']) {
            flash('操作失败：' . $r['error'], 'err');
            redirect(u('group_copy', ['id' => $srcId]));
        }

        $st = $r['stats'];
        $detail = $st['entries'] . ' 条内容（含 ' . $st['versions'] . ' 个历史版本、'
            . $st['links'] . ' 条文档关联、' . $st['attachments'] . ' 个附件、' . $st['videos'] . ' 个视频）';
        $who = $target ? ('「' . nick_of($target) . '」') : '你自己';
        if ($mode === 'move') {
            flash('已迁移 ' . $detail . ' 给 ' . $who . '。原分组现在的内容是空的，'
                . '这样引用它的 API Key 和成员关系不会失效。');
        } else {
            flash('已复制 ' . $detail . ' 给 ' . $who . '。两边的数据从此各自独立。');
        }
        $ng = group_by_id((int)$r['group_id']);
        // 目标是别人时不要跳到对方的分组页（会 403），回自己的分组
        if ($target && (int)$target['id'] !== $uid) {
            redirect(u('g', ['slug' => $src['slug']]));
        }
        redirect($ng ? u('g', ['slug' => $ng['slug']]) : u());
    }

    view('group_copy', [
        'title' => '复制 / 迁移分组',
        'g' => $src,
        'stats' => [
            'entries'     => group_entry_count($srcId),
            'attachments' => (int)val('SELECT COUNT(*) FROM ' . tbl('attachments') . ' WHERE group_id = ? AND status = 1', [$srcId], 0),
            'videos'      => (int)val('SELECT COUNT(*) FROM ' . tbl('entry_videos') . ' WHERE group_id = ?', [$srcId], 0),
            'members'     => (int)val('SELECT COUNT(*) FROM ' . tbl('group_user') . ' WHERE group_id = ?', [$srcId], 0),
        ],
        'myCode' => user_code($u),
        'nick'   => nick_of($u),
    ]);
}

/**
 * 条目编辑的共用实现。
 * $inAdmin=false 时按前台口径（can_write_group，管理员不额外放行）；
 * $inAdmin=true 时已在后台上下文里（admin_ctx 已打标），can_write_group 会自动全通。
 */
function entry_edit_run(bool $inAdmin): void
{
    $u = require_login();
    $back = $inAdmin ? 'admin_content' : '';
    $id = (int)get_q('id', '0');
    $gid = (int)get_q('gid', '0');
    $e = $id > 0 ? entry_by_id($id) : null;
    if ($e) {
        $gid = (int)$e['group_id'];
    }
    $group = group_by_id($gid);
    if (!$group) {
        flash('请先选择分组', 'err');
        redirect($inAdmin ? u('admin_content') : u());
    }
    if (!can_write_group((int)$u['id'], $gid)) {
        http_response_code(403);
        exit('403 没有该分组的写权限');
    }

    if (is_post()) {
        csrf_check();
        $action = post('action', 'save');
        if ($action === 'delete' && $e) {
            soft_delete_entry((int)$e['id']);
            audit('delete_entry', 'id=' . $e['id'] . ($inAdmin ? ' from=admin' : ''));
            flash('已删除');
            redirect($inAdmin ? u('admin_content', ['gid' => $gid]) : u('g', ['slug' => $group['slug']]));
        }
        $data = [
            'group_id' => $gid,
            'kind' => in_array(post('kind', 'qa'), ['qa','doc','sheet','datatable'], true) ? post('kind', 'qa') : 'qa',
            'title' => post('title'),
            'question' => post('question'),
            'body' => (string)($_POST['body'] ?? ''),
            'source' => post('source'),
            'source_date' => post('source_date'),
        ];
        if ($data['title'] === '' && $data['question'] === '' && trim($data['body']) === '') {
            flash('标题、问题、内容至少填一项', 'err');
        } else {
            $newId = save_entry($data, $e ? (int)$e['id'] : null);
            if ($data['kind'] === 'sheet') {
                $cells = json_decode((string)($_POST['sheet_cells'] ?? ''), true); sheet_save($newId, is_array($cells)?$cells:[], (int)post('sheet_rows','20'), (int)post('sheet_cols','10'));
            } elseif ($data['kind'] === 'datatable') {
                $fields = json_decode((string)($_POST['table_fields'] ?? ''), true); $records = json_decode((string)($_POST['table_records'] ?? ''), true); data_table_save($newId, is_array($fields)?$fields:[], is_array($records)?$records:[]);
            }
            if ($data['kind'] === 'doc') {
                $ids = array_filter(array_map('intval', (array)($_POST['links'] ?? [])));
                save_doc_links($newId, $ids);
            }
            /*
             * 外链视频（2.8.2）。
             *
             * 顺序很关键：新建条目时 $newId 是刚拿到的 id，必须**先存条目**才能挂视频
             * ——video_add() 要按 entry_id 找到分组。这也解释了为什么编辑表单里的
             * 视频区块不放在新条目创建之前。
             *
             * 移除与新增都在保存动作里一起处理，用户点一次「保存」就能把三件事
             * （正文、视频增、视频删）都落地，不用来回跳。
             */
            foreach (array_filter(array_map('intval', (array)($_POST['video_del'] ?? []))) as $vid) {
                $vv = video_by_id($vid);
                // 只允许删这条条目自己的视频——否则改 A 条目时顺手把 B 条目的删了
                if ($vv && (int)$vv['entry_id'] === (int)$newId) {
                    video_delete($vid);
                }
            }
            $vUrl = post('video_url');
            if ($vUrl !== '') {
                $vr = video_add((int)$newId, $vUrl, post('video_title'), (int)$u['id']);
                if (!$vr['ok']) {
                    flash('内容已保存，但视频没加上：' . $vr['error'], 'err');
                    redirect(u($inAdmin ? 'admin_entry_edit' : 'entry_edit', ['id' => $newId]));
                }
            }
            audit($e ? 'update_entry' : 'create_entry', 'id=' . $newId . ($inAdmin ? ' from=admin' : ''));
            flash('已保存');
            redirect(u($inAdmin ? 'admin_entry_edit' : 'entry_edit', ['id' => $newId]));
        }
    }

    $links = $e && $e['kind'] === 'doc' ? array_map(fn($r) => (int)$r['id'], doc_entries((int)$e['id'])) : [];
    $qaList = $e && $e['kind'] === 'doc'
        ? all('SELECT id, question, title FROM ' . tbl('entries') . ' WHERE group_id = ? AND kind = ? AND status = 1 ORDER BY updated_at DESC LIMIT 500', [$gid, 'qa'])
        : [];
    view('admin_entry_edit', [
        'title' => $e ? '编辑条目' : '新建条目',
        'e' => $e, 'group' => $group, 'links' => $links, 'qaList' => $qaList,
        'inAdmin' => $inAdmin,
    ]);
}

/**
 * 后台预览条目（管理后台 → 内容 → 查看）。
 * 前台 entry/doc 现在按普通用户口径判权，管理员看别人的分组会 403；
 * 后台要核对内容就得走这里——地址带 admin_ 前缀，天然是后台上下文。
 */
function ctrl_admin_entry_view(): void
{
    require_admin();
    $u = current_user();
    $id = (int)get_q('id');
    $e = $id > 0 ? entry_by_id($id) : null;
    if (!$e || (int)$e['status'] !== 1) {
        http_response_code(404);
        exit('条目不存在');
    }
    $g = group_by_id((int)$e['group_id']);
    $backUrl = u('admin_content', ['gid' => (int)$e['group_id']]);
    if ($e['kind'] === 'doc') {
        view('doc', [
            'title' => $e['title'], 'e' => $e, 'group' => $g, 'items' => doc_entries($id),
            'canWrite' => true, 'inAdmin' => true, 'backUrl' => $backUrl,
        ]);
        return;
    }
    view('entry', [
        'title' => $e['title'] ?: mb_substr((string)$e['question'], 0, 40, 'UTF-8'),
        'e' => $e, 'group' => $g,
        'docs' => entry_docs($id),
        'versions' => entry_versions($id),
        'canWrite' => true, 'inAdmin' => true, 'backUrl' => $backUrl,
    ]);
}

/* ---------------- 系统与升级 ---------------- */

function ctrl_admin_system(): void
{
    require_admin();
    /**
     * 后台系统页不许缓存（2.6.4）。
     *
     * 这个页面上有版本号、站点信息的当前值、升级记录——全是「刚改完就要看到新值」
     * 的东西。以前没发任何 Cache-Control，一旦前面挂了 CDN / 反代 / 或者浏览器
     * 开了「返回时用缓存」，保存成功后重定向回来看到的还是旧值，
     * 症状和「保存没落盘」一模一样，白排查半天。表单页一律 no-store。
     */
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $msg = '';
    $err = '';
    if (is_post()) {
        csrf_check();
        /* ---- 网站基础信息（2.4.0）：站点名、副标题、logo、页脚、备案号等 ---- */
        if (($_POST['action'] ?? '') === 'site_info') {
            $r = site_save($_POST, $_FILES);
            if ($r['ok']) {
                audit('update_site_info', 'name=' . app_name() . ' logo=' . (site_info('logo') !== '' ? 'yes' : 'no'));
                flash($r['message']);
                redirect(u('admin_system'));
            }
            $err = $r['error'];
        }
        if (($_POST['action'] ?? '') === 'settings') {
            setting_set('allow_register', post('allow_register') === '1' ? '1' : '0');
            setting_set('mcp_enabled', post('mcp_enabled') === '1' ? '1' : '0');
            $n = (int)post('register_per_hour', '5');
            setting_set('register_per_hour', (string)max(1, min(100, $n)));
            audit('update_settings', 'allow_register=' . setting_get('allow_register') . ' per_hour=' . setting_get('register_per_hour'));
            flash('设置已保存');
            redirect(u('admin_system'));
        }
        if (($_POST['action'] ?? '') === 'upgrade') {
            $f = $_FILES['package'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                $err = '没有收到上传文件，或上传失败（检查 php.ini 的 upload_max_filesize）';
            } elseif (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'zip') {
                $err = '更新包必须是 .zip';
            } else {
                $r = upgrade_apply((string)$f['tmp_name']);
                if ($r['ok']) {
                    $msg = $r['message'];
                } else {
                    $err = $r['message'];
                }
            }
        }

        /* ---- GitHub 在线更新（检查 / 一键升级 / 更新源设置） ---- */
        $act = (string)($_POST['action'] ?? '');
        if ($act === 'gh_settings') {
            $repo = trim((string)post('gh_repo', ''));
            $branch = trim((string)post('gh_branch', ''));
            $mirror = trim((string)post('gh_mirror', ''));
            $source = trim((string)post('gh_source', 'api'));
            if ($repo !== '' && !preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $repo)) {
                $err = '仓库格式应为 owner/repo';
            } elseif ($branch !== '' && !preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
                $err = '分支名只能包含字母、数字、点、下划线、短横线和斜杠';
            } elseif (!in_array($source, ['api', 'raw', 'custom'], true)) {
                $err = '更新源通道不合法';
            } elseif ($source === 'custom' && $mirror === '') {
                $err = '自定义镜像通道必须填写镜像地址';
            } elseif ($mirror !== '' && !preg_match('#^https://[^\s]+$#i', $mirror)) {
                $err = '更新源镜像必须以 https:// 开头';
            } else {
                setting_set('gh_repo', $repo);
                setting_set('gh_branch', $branch);
                setting_set('gh_mirror', $mirror);
                setting_set('gh_source', $source);
                setting_set('gh_ssl_verify', post('gh_ssl_verify', '0') === '1' ? '1' : '0');
                audit('gh_settings', 'source=' . gh_source() . ' repo=' . gh_repo() . ' branch=' . gh_branch()
                    . ' mirror=' . (gh_mirror() !== '' ? 'yes' : 'no') . ' ssl=' . (gh_verify_ssl() ? '1' : '0'));
                flash('更新源设置已保存');
                redirect(u('admin_system'));
            }
        }
        if ($act === 'gh_check') {
            try {
                $_SESSION['gh_check'] = gh_check();
            } catch (Throwable $e) {
                $_SESSION['gh_check'] = [
                    'ok' => false, 'error' => $e->getMessage(),
                    'current' => gh_current_version(), 'checked_at' => date('Y-m-d H:i:s'),
                ];
            }
            unset($_SESSION['gh_result']);
            redirect(u('admin_system'));
        }
        if ($act === 'gh_update') {
            $_SESSION['gh_result'] = gh_update_run();
            unset($_SESSION['gh_check']);
            redirect(u('admin_system'));
        }
    }

    $ghCheck = $_SESSION['gh_check'] ?? null;
    $ghResult = $_SESSION['gh_result'] ?? null;
    unset($_SESSION['gh_check'], $_SESSION['gh_result']);
    $verJson = json_decode((string)@file_get_contents(BASE_PATH . '/version.json'), true) ?: [];
    view('admin_system', [
        'title' => '系统与升级',
        'ver' => $verJson,
        'msg' => $msg, 'err' => $err,
        'site' => site_info(),
        'ghCheck' => $ghCheck,
        'ghResult' => $ghResult,
        'ghRepo' => gh_repo(),
        'ghBranch' => gh_branch(),
        'ghMirror' => gh_mirror(),
        'ghSource' => gh_source(),
        'ghSslVerify' => gh_verify_ssl(),
        'ghManifestUrl' => gh_source() === 'api'
            ? 'https://api.github.com/repos/' . gh_repo() . '/contents/updates.json?ref=' . rawurlencode(gh_branch())
            : gh_base() . '/' . gh_repo() . '/' . gh_branch() . '/updates.json',
        'history' => all('SELECT * FROM ' . tbl('audit_log') . " WHERE action LIKE 'upgrade%' OR action LIKE 'gh_%' ORDER BY id DESC LIMIT 10"),
        'php' => PHP_VERSION,
        'driver' => db_driver(),
        'allowRegister' => register_allowed(),
        'mcpEnabled' => mcp_enabled(),
        'perHour' => register_limit(),
        'userCount' => (int)val('SELECT COUNT(*) FROM ' . tbl('users'), [], 0),
        'spaceCount' => (int)val('SELECT COUNT(*) FROM ' . tbl('groups') . ' WHERE owner_id > 0', [], 0),
    ]);
}

/* ---------------- 向量语义检索（3.1.0） ---------------- */

/**
 * 后台「向量检索」页：配置区（接口地址 / 模型 / 密钥 / 权重）+ 状态面板 + 重建索引。
 *
 * 表单保存走普通 POST（和邮件设置同款），重建索引的进度条走 AJAX
 * （ctrl_admin_vector_ajax，一次一批 20 条，前端串行调用直到 has_more=false）。
 */
function ctrl_admin_vector(): void
{
    require_admin();
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $msg = '';
    $err = '';
    if (is_post()) {
        csrf_check();
        $act = post('action');
        if ($act === 'save') {
            $base = trim(post('vec_base_url'));
            $model = trim(post('vec_model'));
            $mode = in_array(post('vec_mode'), ['auto', 'openai', 'ollama'], true) ? post('vec_mode') : 'auto';
            $timeout = max(5, min(120, (int)post('vec_timeout', '30')));
            $dims = trim(post('vec_dims'));
            $weight = (float)post('vec_weight', '0.5');
            $weight = max(0.0, min(1.0, $weight));
            $minScore = (float)post('vec_min_score', '0.35');
            $minScore = max(-1.0, min(1.0, $minScore));
            $chars = max(300, min(8000, (int)post('vec_chars', '2000')));

            if ($base !== '' && !preg_match('#^https?://[^\s]+$#i', $base)) {
                $base = 'https://' . $base;
            }
            if ($base !== '' && !preg_match('#^https?://[^\s]+$#i', $base)) {
                $err = '向量接口地址格式不对，应为 https://域名/路径';
            } elseif ($model !== '' && mb_strlen($model) > 120) {
                $err = '模型名太长了（最多 120 字符）';
            } else {
                $oldModel = (string)setting_get('vec_model', '');
                $key = trim((string)($_POST['vec_api_key'] ?? ''));
                if ($key !== '') {
                    // 容忍整行 Authorization: Bearer sk-… 粘进来
                    $key = preg_replace('/^\s*Authorization\s*:\s*/i', '', $key) ?? $key;
                    $key = preg_replace('/^\s*Bearer\s+/i', '', $key) ?? $key;
                    $key = trim($key, " \t\n\r\0\x0B\"'");
                    $enc = secret_encrypt($key);
                    if ($enc === '') {
                        $err = '密钥加密失败（服务器可能没启用 openssl 扩展）';
                    } else {
                        setting_set('vec_api_key', $enc);
                    }
                } elseif (post('vec_api_key_clear') === '1') {
                    setting_set('vec_api_key', '');
                }
                if ($err === '') {
                    setting_set('vec_base_url', mb_substr($base, 0, 300));
                    setting_set('vec_model', mb_substr($model, 0, 120));
                    setting_set('vec_mode', $mode);
                    setting_set('vec_timeout', (string)$timeout);
                    setting_set('vec_dims', mb_substr($dims, 0, 10));
                    setting_set('vec_weight', (string)$weight);
                    setting_set('vec_min_score', (string)$minScore);
                    setting_set('vec_chars', (string)$chars);
                    setting_set('vec_enabled', post('vec_enabled') === '1' ? '1' : '0');
                    // 模型名变了：旧向量与新查询不可比（余弦没有意义）→ 自动作废旧索引，
                    // 提示重建。不自动删数据，等管理员点「重建」时再整体替换。
                    $stale = $oldModel !== '' && $oldModel !== $model;
                    if ($stale) {
                        setting_set('vec_stale', '1');
                    }
                    vec_cfg(true);
                    audit('update_vector_settings', 'enabled=' . setting_get('vec_enabled') . ' model=' . $model
                        . ' base=' . preg_replace('#^(https?://)[^/]+#i', '$1…', $base) . ($stale ? ' stale=1' : ''));
                    flash('向量检索设置已保存' . ($stale ? '：模型已变更，现有向量索引作废，请点「重建向量索引」' : ''));
                    redirect(u('admin_vector'));
                }
            }
        }
        if ($act === 'clear') {
            $n = vec_clear_all();
            setting_set('vec_stale', '1');
            vec_cfg(true);
            audit('vector_clear_index', 'cleared=' . $n);
            flash($n > 0 ? '已清空 ' . $n . ' 条向量索引，需要重新建索引' : '索引本来就是空的');
            redirect(u('admin_vector'));
        }
        if ($act === 'rebuild_sync') {
            // 同步重建一小批（页面无 JS 的兜底；大库请用 AJAX 按钮）
            $r = vec_rebuild_batch(0, 20, post('vec_reset') === '1');
            if ($r['errors'] > 0) {
                vec_note_error($r['first_error']);
                flash('重建中断：' . $r['first_error'], 'err');
            } else {
                vec_note_ok();
                flash('已处理 ' . $r['done'] . ' 条（总计 ' . $r['total'] . ' 条）' . ($r['has_more'] ? '，本轮只处理前 20 条，请点页面上的「重建向量索引」连续补齐' : '，索引已就绪'));
            }
            redirect(u('admin_vector'));
        }
    }

    // 记录里带没带旧 key 的掩码（页面只显示掩码，不显示明文）
    $st = vec_status();
    $reset = setting_get('vec_last_ok_at', '') === '';
    view('admin_vector', [
        'title' => '向量检索',
        'st' => $st,
        'msg' => $msg,
        'err' => $err,
    ]);
}

/**
 * 向量索引的 AJAX 端点：重建 / 测试连接 / 状态。
 * 与 admin_syskey_reveal 同款鉴权：require_admin() + csrf_check()（POST）。
 */
function ctrl_admin_vector_ajax(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    require_admin();
    if (!is_post()) {
        json_out(['ok' => false, 'error' => ['code' => 'method', 'message' => '只接受 POST']], 405);
    }
    csrf_check();
    $act = post('action');

    if ($act === 'status') {
        json_out(['ok' => true, 'data' => vec_status()]);
    }

    if ($act === 'ping') {
        $vec = vec_embed('向量检索连接测试：知识库', $err);
        if ($vec === null) {
            vec_note_error((string)$err);
            json_out(['ok' => false, 'error' => ['code' => 'embed_failed', 'message' => (string)$err]], 200);
        }
        vec_note_ok();
        setting_set('vec_dims', (string)count($vec));
        json_out(['ok' => true, 'data' => [
            'dim' => count($vec),
            'sample' => array_slice($vec, 0, 6),
            'message' => '向量接口可用，返回维度 ' . count($vec),
        ]]);
    }

    if ($act === 'rebuild') {
        $after = (int)post('after', '0');
        $limit = max(1, min(100, (int)post('limit', '20')));
        $reset = post('reset') === '1';
        $r = vec_rebuild_batch($after, $limit, $reset);
        if ($r['errors'] > 0) {
            vec_note_error($r['first_error']);
        } elseif ($r['done'] > 0) {
            vec_note_ok();
        }
        if ($r['done'] > 0 || $r['has_more']) {
            setting_set('vec_indexed_at', now_str());
        }
        // 指纹落盘与 stale 解除由 vec_rebuild_batch() 在「全部完成且无错」时统一做
        $st = vec_status();
        json_out(['ok' => true, 'data' => array_merge($r, [
            'indexed' => $st['indexed'],
            'total' => $st['total'],
            'ready' => $st['ready'],
        ]), 'error' => $r['errors'] > 0 ? ['code' => 'embed_failed', 'message' => $r['first_error']] : null]);
    }

    if ($act === 'clear') {
        $n = vec_clear_all();
        setting_set('vec_stale', '1'); // 索引被清空，标过期；重建完成后自动解除
        vec_cfg(true);
        audit('vector_clear_index', 'cleared=' . $n);
        json_out(['ok' => true, 'data' => ['cleared' => $n, 'status' => vec_status()]]);
    }

    json_out(['ok' => false, 'error' => ['code' => 'bad_action', 'message' => '未知操作']], 400);
}

/* ---------------- 登录 / 注册外观（2.6.0） ---------------- */

function ctrl_admin_auth(): void
{
    require_admin();
    $msg = '';
    $err = '';

    if (is_post()) {
        csrf_check();
        $act = (string)($_POST['action'] ?? '');

        if ($act === 'auth_bg') {
            $r = auth_bg_save($_POST, $_FILES);
            if ($r['ok']) {
                audit('update_auth_bg',
                    'login=' . auth_bg_get('login')['type'] . '/' . mb_substr(auth_bg_get('login')['value'], 0, 40, 'UTF-8')
                    . ' register=' . auth_bg_get('register')['type']);
                flash($r['message']);
                redirect(u('admin_auth'));
            }
            $err = $r['error'];
        }
    }

    view('admin_auth', [
        'title'     => '登录外观',
        'msg'       => $msg,
        'err'       => $err,
        'presets'   => auth_bg_presets(),
        'slots'     => auth_bg_slots(),
        'cfgLogin'  => auth_bg_get('login'),
        'cfgReg'    => auth_bg_get('register'),
        'regOpen'   => register_allowed(),
    ]);
}

/* ---------------- 邮件配置 ---------------- */

function ctrl_admin_mail(): void
{
    require_admin();

    if (is_post()) {
        csrf_check();
        $action = post('action');

        if ($action === 'save') {
            $port = (int)post('mail_port', '465');
            $secure = in_array(post('mail_secure'), ['ssl', 'tls', 'none'], true) ? post('mail_secure') : 'ssl';
            $from = mail_email_norm(post('mail_from'));
            if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                flash('「发件人邮箱」格式不对', 'err');
                redirect(u('admin_mail'));
            }
            $method = post('mail_method');
            if (!in_array($method, ['resend', 'smtp', 'mail'], true)) {
                $method = 'resend';
            }
            setting_set('mail_method', $method);
            setting_set('mail_host', mb_substr(post('mail_host'), 0, 190));
            setting_set('mail_port', (string)($port > 0 ? $port : 465));
            setting_set('mail_secure', $secure);
            setting_set('mail_user', mb_substr(post('mail_user'), 0, 190));

            $pass = trim((string)($_POST['mail_pass'] ?? ''));
            if ($pass !== '') {
                setting_set('mail_pass', secret_encrypt($pass));
            } elseif (post('mail_pass_clear') === '1') {
                setting_set('mail_pass', '');
            }

            // Resend API Key：与 SMTP 密码分开存，切换通道时不会互相覆盖
            $apiKey = trim((string)($_POST['mail_api_key'] ?? ''));
            if ($apiKey !== '') {
                // 常见误操作：把整行 "Authorization: Bearer re_xxx" 或带引号的内容粘进来
                $apiKey = preg_replace('/^\s*Authorization\s*:\s*/i', '', $apiKey) ?? $apiKey;
                $apiKey = preg_replace('/^\s*Bearer\s+/i', '', $apiKey) ?? $apiKey;
                $apiKey = trim($apiKey, " \t\n\r\0\x0B\"'");
                setting_set('mail_api_key', secret_encrypt($apiKey));
            } elseif (post('mail_api_key_clear') === '1') {
                setting_set('mail_api_key', '');
            }

            setting_set('mail_from', $from);
            setting_set('mail_from_name', mb_substr(post('mail_from_name'), 0, 60));
            setting_set('mail_no_verify', post('mail_no_verify') === '1' ? '1' : '0');
            setting_set('mail_enabled', post('mail_enabled') === '1' ? '1' : '0');
            setting_set('mail_verify_register', post('mail_verify_register') === '1' ? '1' : '0');
            setting_set('mail_welcome', post('mail_welcome') === '1' ? '1' : '0');
            mail_cfg(true);
            audit('update_mail_settings', 'enabled=' . setting_get('mail_enabled')
                . ' method=' . setting_get('mail_method') . ' host=' . setting_get('mail_host'));
            flash('邮件设置已保存' . (setting_get('mail_enabled') === '1' && !mail_ready()
                ? '。注意：开关已打开，但发件人或' . ($method === 'resend' ? ' API Key ' : '服务器')
                    . '还没填全，现在还不能发信' : ''));
            redirect(u('admin_mail'));
        }

        if ($action === 'test') {
            $to = mail_email_norm(post('to'));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                flash('收件邮箱格式不对', 'err');
                redirect(u('admin_mail'));
            }
            $html = mail_html(
                '测试邮件',
                '如果你看到这封邮件，说明「' . app_name() . '」的邮件通道是通的。',
                ['验证码、找回密码、通知都会走这条通道。收不到时先看垃圾箱，再看下面的发送记录。'],
                null,
                [['发送时间', now_str()], ['收件地址', $to]]
            );
            $r = mail_send($to, app_name() . ' 测试邮件', $html, '', 'test', (int)current_user()['id']);
            flash($r['ok']
                ? '测试邮件已交给服务器，请查收 ' . $to . '（也看一眼垃圾箱）'
                : '发送失败：' . $r['error'], $r['ok'] ? 'ok' : 'err');
            redirect(u('admin_mail'));
        }

        if ($action === 'notify') {
            $subject = post('subject');
            $body = (string)($_POST['body'] ?? '');
            if ($subject === '' || trim($body) === '') {
                flash('通知的主题和正文都要填', 'err');
                redirect(u('admin_mail'));
            }
            $users = mail_recipients(200);
            if (!$users) {
                flash('没有可发送的人：需要「有邮箱 + 邮箱已验证 + 没关掉通知」', 'err');
                redirect(u('admin_mail'));
            }
            @set_time_limit(240);
            $tpl = mail_notice_mail($subject, $body);
            $ok = 0;
            $fail = [];
            foreach ($users as $row) {
                $r = mail_send((string)$row['email'], $tpl['subject'], $tpl['html'], $tpl['text'],
                    'notice', (int)$row['id']);
                if ($r['ok']) {
                    $ok++;
                } else {
                    $fail[] = $row['email'] . '：' . $r['error'];
                }
            }
            audit('send_notice', 'ok=' . $ok . ' fail=' . count($fail) . ' subject=' . mb_substr($subject, 0, 60));
            if ($fail) {
                flash('已发送 ' . $ok . ' 封，失败 ' . count($fail) . ' 封。第一个失败原因：' . $fail[0], 'err');
            } else {
                flash('通知已发送给 ' . $ok . ' 位用户');
            }
            redirect(u('admin_mail'));
        }

        if ($action === 'log_clear') {
            q('DELETE FROM ' . tbl('mail_log'));
            flash('发送记录已清空');
            redirect(u('admin_mail'));
        }

        redirect(u('admin_mail'));
    }

    $c = mail_cfg();
    view('admin_mail', [
        'title'     => '邮件设置',
        'c'         => $c,
        'ready'     => mail_ready(),
        'hasPass'   => $c['pass'] !== '',
        'hasApiKey' => $c['api_key'] !== '',
        'lastError' => (string)setting_get('mail_last_error', ''),
        'lastErrAt' => (string)setting_get('mail_last_error_at', ''),
        'lastOkAt'  => (string)setting_get('mail_last_ok_at', ''),
        'recipients' => count(mail_recipients(1000)),
        'logs'      => all('SELECT * FROM ' . tbl('mail_log') . ' ORDER BY id DESC LIMIT 30'),
        'phpMail'   => function_exists('mail'),
    ]);
}

/* ---------------- 数据导入 ---------------- */

function ctrl_admin_import(): void
{
    require_admin();
    $msg = '';
    $err = '';
    $stats = null;
    $builtin = BASE_PATH . '/data/wayfair-qa.csv';

    if (is_post()) {
        csrf_check();
        $mode = post('mode', 'builtin');
        $groupName = post('group_name', '导入数据');
        $username = post('username');
        $source = post('source', '内置示例数据');
        $csv = '';

        if ($mode === 'builtin') {
            if (!is_file($builtin)) {
                $err = '内置数据文件不存在（data/wayfair-qa.csv）';
            } else {
                $csv = $builtin;
            }
        } else {
            $f = $_FILES['csv'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                $err = '没有收到文件，或上传失败（检查 upload_max_filesize）';
            } else {
                $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['csv', 'txt'], true)) {
                    $err = '只支持 .csv 文件';
                } else {
                    $tmp = BASE_PATH . '/storage/tmp/import-' . bin2hex(random_bytes(4)) . '.csv';
                    if (!move_uploaded_file((string)$f['tmp_name'], $tmp)) {
                        $err = '文件保存失败，检查 storage/tmp 权限';
                    } else {
                        $csv = $tmp;
                    }
                }
            }
        }

        if ($err === '' && $csv !== '') {
            try {
                [$group, $user] = ensure_group_and_perm($groupName !== '' ? $groupName : '跨境电商', $username);
                $stats = import_csv($csv, (int)$group['id'], (int)$user['id'], $source);
                audit('import_csv', "group={$group['id']} inserted={$stats['inserted']}");
                $msg = "导入完成：新增 {$stats['inserted']} 条，跳过 {$stats['skipped']} 条";
                if ($csv !== $builtin) {
                    @unlink($csv);
                }
            } catch (Throwable $e) {
                $err = '导入失败：' . $e->getMessage();
            }
        }
    }

    view('admin_import', [
        'title' => '导入数据',
        'msg' => $msg,
        'err' => $err,
        'stats' => $stats,
        'builtin' => is_file($builtin),
        'builtinSize' => is_file($builtin) ? round(filesize($builtin) / 1048576, 1) : 0,
        'users' => all('SELECT id, username, display_name FROM ' . tbl('users') . ' WHERE status = 1 ORDER BY role, id'),
        'groups' => all('SELECT id, name FROM ' . tbl('groups') . ' ORDER BY sort, id'),
    ]);
}

/* ---------------- 用户自建分组 / 子节点 ---------------- */

/**
 * 新建节点（3.0.0）。
 *
 * 同一个入口建库 / 组 / 列，靠 parent 参数区分：
 *   parent 缺省或 0  → 建根节点（库）
 *   parent = 某节点  → 建它的下级（组或列），层级由 tree_create() 校验
 *
 * 为什么要合并成一个入口而不是拆三个：
 *   三套代码要各自维护权限、命名、slug、成员关系、审计，很快就会只改了其中两套。
 *   层级差异全部收在 tree_create()（深度上限 + 同级重名）里，一段逻辑只写一遍。
 */
function ctrl_group_new(): void
{
    $u = require_login();

    /**
     * 父节点：GET 时决定表单长什么样，POST 时决定挂到哪。
     *
     * 权限：必须有父节点的**写权限**才能往里建东西。否则任意登录用户
     * 都能往别人的库里塞节点——库里所有成员都会看到，等于内容被注入。
     * 根节点（parent=0）不需要父权限，它就是自己的私有空间。
     */
    $parentId = (int)get_q('parent', (string)post('parent', '0'));
    $parent = $parentId > 0 ? group_by_id($parentId) : null;
    if ($parentId > 0 && !$parent) {
        http_response_code(404);
        exit('上级节点不存在');
    }
    if ($parent) {
        if (!can_write_group((int)$u['id'], $parentId)) {
            http_response_code(403);
            exit('你在上级节点没有写权限');
        }
        $pDepth = (int)($parent['depth'] ?? tree_depth_from_path((string)($parent['path'] ?? '/')));
        if ($pDepth >= TREE_MAX_DEPTH) {
            flash('「' . (string)$parent['name'] . '」已经是最后一级，不能再建下级', 'err');
            redirect(u('g', ['slug' => (string)$parent['slug']]));
        }
    }

    if (is_post()) {
        csrf_check();
        $name = nick_clean(post('name'));
        $desc = post('description');
        if ($name === '') {
            flash('名称不能为空', 'err');
        } else {
            /**
             * 名称前缀只在根节点加。
             *
             * 原因：前缀是为了让管理员在后台一眼看出「这个库归谁」。
             * 组和列继承父节点的归属，再加一遍就变成
             * 「爱丽丝 · 项目A · 爱丽丝 · 业务数据」，只是噪声。
             */
            $full = $parent ? $name : nick_group_name(nick_of($u), $name);
            try {
                $gid = tree_create([
                    'name' => $full,
                    'slug' => make_slug($name),
                    'description' => mb_substr($desc, 0, 480, 'UTF-8'),
                    'owner_id' => (int)$u['id'],
                    'sort' => 50,
                ], $parentId);
            } catch (Throwable $e) {
                // 同级重名 / 层级超限都在 tree_create() 里抛，这里只负责转成提示
                flash($e->getMessage(), 'err');
                redirect(u('group_new', $parentId > 0 ? ['parent' => $parentId] : []));
            }

            // 创建者自动获得读写权限；owner_id 已标记归属，别人不会被授权进来
            insert_row('group_user', [
                'group_id' => $gid,
                'user_id' => (int)$u['id'],
                'can_read' => 1,
                'can_write' => 1,
                'created_at' => now_str(),
            ]);
            perm_flush((int)$u['id']);
            audit('create_group_by_user', 'id=' . $gid . ' parent=' . $parentId . ' ' . $name);
            $g = group_by_id($gid);
            $lv = tree_level_name((int)($g['depth'] ?? 0));
            flash($parent
                ? $lv . '「' . $name . '」已建好，在「' . (string)$parent['name'] . '」下面'
                : '知识库已创建。它是你的私有空间，只有你能访问');
            redirect(u('g', ['slug' => $g['slug']]));
        }
    }

    $parentCrumbs = $parent ? tree_ancestors($parentId, true) : [];
    $parentDepth = $parent
        ? (int)($parent['depth'] ?? tree_depth_from_path((string)($parent['path'] ?? '/')))
        : -1;
    $newDepth = $parentDepth + 1;

    view('group_new', [
        'title' => $parent ? ('新建' . tree_level_name($newDepth)) : '新建知识库',
        'parent' => $parent,
        'parentCrumbs' => $parentCrumbs,
        'newDepth' => $newDepth,
        'newLevelName' => tree_level_name($newDepth),
    ]);
}

/**
 * 侧栏「⋯ → 重命名」的 AJAX 端点（2.6.5）。
 *
 * 为什么单独开一个端点而不是复用 ?r=g 的表单提交：
 * 侧栏在每个页面都在，用户在任意页面（首页 / 搜索 / 条目页）都能就地把分组改名。
 * 走表单提交会整页跳转到分组页并丢当前上下文，体验上像「点了个链接」而不是「改了个名字」。
 *
 * 与页面表单共用 can_rename_group() + group_rename()，判定与落库逻辑只有一份。
 */
function ctrl_group_rename(): void
{
    if (!is_post()) {
        json_out(['ok' => false, 'error' => ['message' => '只接受 POST']], 405);
    }
    // AJAX 端点不能用 require_login()（会 302 出一段 HTML 给 fetch）
    $u = current_user();
    if (!$u) {
        json_out(['ok' => false, 'error' => ['code' => 'forbidden', 'message' => '登录已过期，请重新登录']], 401);
    }
    csrf_check();

    $id = (int)post('id', '0');
    if ($id <= 0) {
        json_out(['ok' => false, 'error' => ['message' => '缺少分组 id']], 400);
    }
    $g = group_by_id($id);
    if (!$g) {
        json_out(['ok' => false, 'error' => ['code' => 'not_found', 'message' => '分组不存在']], 404);
    }
    $owner = (int)$g['owner_id'];
    if (!can_rename_group((int)$u['id'], $id)) {
        json_out([
            'ok' => false,
            'error' => [
                'code' => 'forbidden',
                'message' => $owner > 0
                    ? '只有这个分组的创建者本人可以改名'
                    : '只有管理员可以改共享分组的名称',
            ],
        ], 403);
    }

    $nameIn = nick_clean(post('name'));
    if ($nameIn === '') {
        json_out(['ok' => false, 'error' => ['message' => '分组名称不能为空']], 400);
    }
    $r = group_rename($id, $nameIn);
    if (!$r['ok']) {
        json_out(['ok' => false, 'error' => ['message' => $r['error']]], 400);
    }
    audit('rename_group', 'id=' . $id . ' ' . $r['name']);
    json_out(['ok' => true, 'data' => [
        'id'   => $id,
        'name' => $r['name'],
        // 私有分组带昵称前缀，前端把前缀单独显示，输入框里只放后半截
        'base' => $owner > 0 ? group_base_of($r['name'], group_owner_nick($g)) : $r['name'],
        'prefix' => $owner > 0 ? (group_owner_nick($g) . GROUP_SEP) : '',
    ]]);
}

/* ================= 文件存储（1.7.0） ================= */

/** 后台：存储平台管理 + 上传 + 附件列表 */
function ctrl_admin_files(): void
{
    $u = require_admin();
    $do = get_q('do', '');

    /* --- AJAX：测试连接 --- */
    if ($do === 'test') {
        $p = provider_by_id((int)get_q('id', '0'));
        if (!$p) {
            json_out(['ok' => false, 'error' => ['message' => '平台不存在']], 404);
        }
        try {
            $GLOBALS['__qiniu_host_ok'] = '';
            $msg = provider_driver($p)->probe();
            // 七牛：如果自动识别出了空间真实所在区域的上传域名，写回配置，
            // 这样后续真实上传不再撞「域名与区域不匹配」。
            $auto = trim((string)($GLOBALS['__qiniu_host_ok'] ?? ''));
            if ($auto !== '' && (string)$p['driver'] === 'qiniu') {
                $cfg = provider_config($p);
                if (trim((string)($cfg['auto_host'] ?? '')) !== $auto
                    || trim((string)($cfg['host'] ?? '')) !== $auto) {
                    $cfg['auto_host'] = $auto;
                    $cfg['host'] = $auto;   // 同步填进可见字段，用户编辑时能看到
                    update_row('storage_providers', (int)$p['id'], [
                        'config' => secret_encrypt(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    ]);
                    $msg .= '；已自动把「上传加速域名」改为 ' . $auto . '（空间所在区域）';
                }
            }
            update_row('storage_providers', (int)$p['id'], [
                'status' => 'ok', 'last_check_at' => now_str(), 'last_error' => null,
            ]);
            json_out(['ok' => true, 'data' => ['message' => $msg]]);
        } catch (Throwable $e) {
            update_row('storage_providers', (int)$p['id'], [
                'status' => 'fail', 'last_check_at' => now_str(),
                'last_error' => mb_substr($e->getMessage(), 0, 480),
            ]);
            json_out(['ok' => false, 'error' => ['message' => $e->getMessage()]], 200);
        }
    }

    /* --- AJAX：发起同步 --- */
    if ($do === 'sync_start' && is_post()) {
        csrf_check();
        try {
            $job = storage_sync_start((int)post('provider_id', '0'));
            audit('storage_sync_start', 'provider=' . (int)$job['provider_id'] . ' job=' . (int)$job['id']);
            json_out(['ok' => true, 'data' => ['job' => storage_job_public($job)]]);
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => ['message' => $e->getMessage()]]);
        }
    }

    /* --- AJAX：推进一批 / 查进度 --- */
    if ($do === 'sync_step' && is_post()) {
        csrf_check();
        try {
            $job = storage_sync_step((int)post('job_id', '0'), 10);
            json_out(['ok' => true, 'data' => ['job' => storage_job_public($job)]]);
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => ['message' => $e->getMessage()]]);
        }
    }

    /* --- AJAX：只查进度 --- */
    if ($do === 'job') {
        $job = one('SELECT * FROM ' . tbl('storage_jobs') . ' WHERE id = ?', [(int)get_q('id', '0')]);
        if (!$job) {
            json_out(['ok' => false, 'error' => ['message' => '任务不存在']], 404);
        }
        json_out(['ok' => true, 'data' => ['job' => storage_job_public($job)]]);
    }

    /* --- 表单提交 --- */
    if (is_post()) {
        csrf_check();
        $action = post('action');

        if ($action === 'quota') {
            /**
             * 容量上限（2.8.0）。存 GB，允许小数（1.5G 这种）。
             * 上限是「给这个知识库的额度」，不是磁盘容量——管理员填 20 就是
             * 「我只想让它用 20G」，哪怕机器上有 500G。
             * 0 或不填 = 不设限（页面只报已用，不画进度条）。
             */
            $raw = trim(post('storage_quota_gb'));
            if ($raw !== '' && !is_numeric($raw)) {
                flash('容量上限要填数字（单位 GB），比如 20 或 1.5', 'err');
                redirect(u('admin_files'));
            }
            $gb = $raw === '' ? 0.0 : (float)$raw;
            if ($gb < 0) {
                flash('容量上限不能是负数', 'err');
                redirect(u('admin_files'));
            }
            // 上限超过 1PB 基本是手滑（多打几个 0），拦住免得进度条永远 0%
            if ($gb > 1048576) {
                flash('容量上限太大了（最多 1048576 GB），请检查是不是多输了几个 0', 'err');
                redirect(u('admin_files'));
            }
            $gb = round($gb, 2);
            setting_set('storage_quota_gb', $gb > 0 ? (string)$gb : '0');
            // 读回校验：settings 是「空值会被默认值顶替」的高发区（2.6.4 踩过）
            $back = (string)setting_get('storage_quota_gb', '0');
            if ($back !== ($gb > 0 ? (string)$gb : '0')) {
                flash('保存失败：值没有真正写入（读回是「' . $back . '」）', 'err');
                redirect(u('admin_files'));
            }
            audit('storage_quota_set', 'gb=' . $gb . ' by=' . (int)current_user()['id']);
            flash($gb > 0 ? '容量上限已设为 ' . $gb . ' GB' : '已取消容量上限（只统计已用）');
            redirect(u('admin_files'));
        }

        if ($action === 'provider_save') {
            $id = (int)post('provider_id', '0');
            $driver = post('driver');
            if (!isset(storage_driver_labels()[$driver])) {
                flash('不支持的平台类型', 'err');
                redirect(u('admin_files'));
            }
            $name = trim(post('name')) ?: storage_driver_labels()[$driver];
            $old = $id > 0 ? provider_config(provider_by_id($id) ?: []) : [];
            // 表单按驱动分组提交 cfg[driver][field]；兼容升级瞬间浏览器缓存的旧表单
            // （旧表单是扁平 cfg[field]，只在该驱动分组完全没有时才回退读取）。
            $postCfg = $_POST['cfg'] ?? [];
            $group = (isset($postCfg[$driver]) && is_array($postCfg[$driver])) ? $postCfg[$driver] : [];
            $cfg = [];
            foreach (storage_driver_fields($driver) as $k => $meta) {
                $raw = array_key_exists($k, $group) ? $group[$k] : ($postCfg[$k] ?? '');
                $v = trim((string)(is_scalar($raw) ? $raw : ''));
                // 浏览器密码管理器会把掩码串自动填进密钥框，那不是密钥，
                // 当作「未修改」，别把真 SecretKey 覆盖成一串星号。
                if ($v !== '' && preg_match('/^[*•·●]+$/u', $v)) {
                    $v = '';
                }
                if ($v === '' && !empty($meta[3]) && isset($old[$k]) && $old[$k] !== '') {
                    $cfg[$k] = $old[$k]; // 密钥留空 = 不修改
                } else {
                    $cfg[$k] = $v;
                }
            }
            $data = [
                'name'   => mb_substr($name, 0, 60),
                'driver' => $driver,
                'config' => secret_encrypt(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            ];
            // 七牛：auto_host 是「测试连接」自动识别出来的区域域名，不是表单字段。
            // 表单保存会按白名单重建 cfg，这里把它捞回来，否则用户点一次保存就丢了。
            if (isset($old['auto_host']) && trim((string)$old['auto_host']) !== ''
                && trim((string)($cfg['auto_host'] ?? '')) === '') {
                $cfg['auto_host'] = (string)$old['auto_host'];
                $data['config'] = secret_encrypt(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            if ($id > 0) {
                update_row('storage_providers', $id, $data);
                $pid = $id;
            } else {
                $data['enabled'] = 0;
                $data['is_primary'] = 0;
                $data['sort'] = 100;
                $data['status'] = 'new';
                $data['created_at'] = now_str();
                $pid = insert_row('storage_providers', $data);
            }
            audit('storage_provider_save', 'id=' . $pid . ' driver=' . $driver);
            flash('平台已保存。记得点「测试连接」确认能通，再决定是否启用。');
            redirect(u('admin_files'));
        }

        if ($action === 'provider_toggle') {
            $pid = (int)post('provider_id', '0');
            $p = provider_by_id($pid);
            if ($p) {
                $turnOn = (int)$p['enabled'] !== 1;
                if (!$turnOn) {
                    // 停用前检查：不能把最后一个启用的平台停掉
                    $others = (int)val('SELECT COUNT(*) FROM ' . tbl('storage_providers') . ' WHERE enabled = 1 AND id <> ?', [$pid], 0);
                    if ($others === 0) {
                        flash('至少要留一个启用的平台，否则文件无处可存', 'err');
                        redirect(u('admin_files'));
                    }
                    update_row('storage_providers', $pid, ['enabled' => 0, 'is_primary' => 0]);
                    flash('已停用：之后的新文件不再写到这个平台，历史副本保留');
                } else {
                    update_row('storage_providers', $pid, ['enabled' => 1]);
                    flash('已启用。历史文件需要手动点「同步数据」补齐到这台');
                }
                audit('storage_provider_toggle', 'id=' . $pid . ' enabled=' . ($turnOn ? 1 : 0));
            }
            redirect(u('admin_files'));
        }

        if ($action === 'provider_primary') {
            $pid = (int)post('provider_id', '0');
            $p = provider_by_id($pid);
            if ($p) {
                q('UPDATE ' . tbl('storage_providers') . ' SET is_primary = 0');
                update_row('storage_providers', $pid, ['is_primary' => 1, 'enabled' => 1]);
                flash('已设为默认平台：新上传先写这里');
                audit('storage_provider_primary', 'id=' . $pid);
            }
            redirect(u('admin_files'));
        }

        if ($action === 'provider_delete') {
            $pid = (int)post('provider_id', '0');
            $p = provider_by_id($pid);
            if ($p) {
                if ((int)$p['is_primary'] === 1) {
                    flash('默认平台不能删，先把别的平台设为默认', 'err');
                    redirect(u('admin_files'));
                }
                $copies = storage_copy_count($pid);
                $others = (int)val(
                    'SELECT COUNT(*) FROM ' . tbl('storage_providers') . ' WHERE enabled = 1 AND id <> ?',
                    [$pid],
                    0
                );
                if ($copies > 0 && $others === 0) {
                    flash('这是唯一有副本的平台，删了文件就没了。先启用另一个平台并同步数据', 'err');
                    redirect(u('admin_files'));
                }
                q('DELETE FROM ' . tbl('attachment_replicas') . ' WHERE provider_id = ?', [$pid]);
                q('DELETE FROM ' . tbl('storage_jobs') . ' WHERE provider_id = ?', [$pid]);
                q('DELETE FROM ' . tbl('storage_providers') . ' WHERE id = ?', [$pid]);
                audit('storage_provider_delete', 'id=' . $pid . ' ' . $p['name']);
                flash('平台已删除。注意：那边的文件本体没有删，需要的话去云控制台清理');
            }
            redirect(u('admin_files'));
        }

        if ($action === 'upload') {
            $gid = (int)post('group_id', '0');
            $entryId = (int)post('entry_id', '0') ?: null;
            if ($gid <= 0 || !can_write_group((int)$u['id'], $gid)) {
                flash('没有这个分组的写权限', 'err');
                redirect(u('admin_files'));
            }
            $files = $_FILES['files'] ?? null;
            if (!$files || !is_array($files['name'] ?? null)) {
                flash('没有选中文件', 'err');
                redirect(u('admin_files'));
            }
            $okN = 0;
            $errs = [];
            $warns = [];
            $n = count($files['name']);
            for ($i = 0; $i < $n; $i++) {
                if ((int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $one = [
                    'name'     => (string)$files['name'][$i],
                    'type'     => (string)($files['type'][$i] ?? ''),
                    'tmp_name' => (string)$files['tmp_name'][$i],
                    'error'    => (int)($files['error'][$i] ?? 0),
                    'size'     => (int)($files['size'][$i] ?? 0),
                ];
                try {
                    $r = file_store($gid, $entryId, $one, (int)$u['id']);
                    $okN++;
                    foreach ($r['warnings'] as $w) {
                        $warns[] = $one['name'] . ' → ' . $w;
                    }
                } catch (Throwable $e) {
                    $errs[] = $one['name'] . '：' . $e->getMessage();
                }
            }
            audit('file_upload', 'group=' . $gid . ' ok=' . $okN . ' fail=' . count($errs));
            if ($okN > 0) {
                flash('已上传 ' . $okN . ' 个文件' . ($warns ? '（部分平台没写成功，见下方提示）' : ''));
            }
            if ($errs) {
                flash('失败 ' . count($errs) . ' 个：' . implode('；', array_slice($errs, 0, 3)), 'err');
            }
            if ($warns) {
                flash('副本告警：' . implode('；', array_slice($warns, 0, 3)), 'err');
            }
            redirect(u('admin_files', $gid > 0 ? ['gid' => $gid] : []));
        }

        if ($action === 'file_delete') {
            $att = attachment_by_id((int)post('id', '0'));
            if ($att && can_write_group((int)$u['id'], (int)$att['group_id'])) {
                attachment_delete((int)$att['id']);
                audit('file_delete', 'id=' . (int)$att['id'] . ' ' . $att['name']);
                flash('文件已删除');
            } else {
                flash('没有权限删除这个文件', 'err');
            }
            redirect(u('admin_files', ['gid' => (int)($att['group_id'] ?? 0)]));
        }

        redirect(u('admin_files'));
    }

    $gid = (int)get_q('gid', '0');
    $groups = all('SELECT * FROM ' . tbl('groups') . ' ORDER BY sort, id');
    $providers = storage_providers();
    $files = [];
    if ($gid > 0) {
        $files = attachments_of_group($gid, 200);
    } else {
        $files = attachments_recent(200);
    }
    $jobs = all('SELECT j.*, p.name AS provider_name FROM ' . tbl('storage_jobs') . ' j LEFT JOIN ' . tbl('storage_providers') . ' p ON p.id = j.provider_id ORDER BY j.id DESC LIMIT 8');

    $rows = [];
    foreach ($providers as $p) {
        $rows[] = [
            'p' => $p,
            'copies' => storage_copy_count((int)$p['id']),
            'missing' => storage_missing_count((int)$p['id']),
            'job' => one('SELECT * FROM ' . tbl('storage_jobs') . ' WHERE provider_id = ? ORDER BY id DESC LIMIT 1', [(int)$p['id']]),
        ];
    }

    $editP = null;
    $editCfg = [];
    $editId = (int)get_q('edit', '0');
    if ($editId > 0) {
        $editP = provider_by_id($editId);
        if ($editP) {
            $editCfg = provider_config($editP);
        }
    }

    view('admin_files', [
        'title' => '文件存储',
        'gid' => $gid,
        'groups' => $groups,
        'rows' => $rows,
        'files' => $files,
        'jobs' => $jobs,
        'stats' => storage_stats(),
        'cap' => storage_capacity(),
        'maxMb' => file_max_mb(),
        'exts' => implode(', ', file_allowed_ext()),
        'allGroups' => $groups,
        'edit' => $editP,
        'editCfg' => $editCfg,
    ]);
}

/** 同步任务对外字段 */
function storage_job_public(array $job): array
{
    $total = (int)$job['total'];
    $done = (int)$job['done'];
    $failed = (int)$job['failed'];
    $pct = $total > 0 ? min(100, (int)round(($done + $failed) * 100 / $total)) : 100;
    return [
        'id' => (int)$job['id'],
        'state' => (string)$job['state'],
        'total' => $total,
        'done' => $done,
        'failed' => $failed,
        'percent' => $pct,
        'cloud_copies' => (int)($job['cloud_copies'] ?? 0),
        'relayed' => (int)($job['relayed'] ?? 0),
        'message' => (string)($job['message'] ?? ''),
    ];
}

/** 附件下载（走鉴权，不暴露对象存储地址）。前台口径：按分组读权限 */
function ctrl_file(): void
{
    file_send();
}

/** 站点 logo / favicon 输出（2.4.0）。免登录：登录页、注册页都要显示 */
function ctrl_branding(): void
{
    site_brand_send(get_q('f'));
}

/**
 * 对外落地页（2.5.0）。免登录，不查任何用户数据。
 *
 * 刻意不统计业务数字：groups 表没有「公开」标记，匿名访客不该知道
 * 你库里有多少条问答——那本身就是信息泄露。登录后回工作台才看得到真实规模。
 * 登录用户访问这里也给看（他可能就是点页脚链接过来的），按钮换成「进入工作台」。
 */
function ctrl_landing(): void
{
    view('landing', [
        'title' => (string)site_info('subtitle') !== '' ? (string)site_info('subtitle') : '开源知识库系统',
        'repo'  => KB_REPO_URL,
        'aiOn'  => ai_on(),
        'reg'   => register_allowed(),
        'qa'    => 0,
        'doc'   => 0,
        'caps'  => landing_caps(),
    ], false);
}

/**
 * 落地页的能力清单。文案跟代码保持同步——
 * 加了大功能记得回来改这里，不然首页会写着一件其实没有的事。
 */
function landing_caps(): array
{
    $caps = [
        [
            'ico'   => '🗂',
            'title' => '分组 + 权限，边界是硬的',
            'text'  => '知识按分组隔离，谁能读谁能写逐人配置。API Key 绑定到分组，连管理员的 Key 也跨不了组。',
            'tags'  => ['读 / 写分权', 'Key 绑组'],
        ],
        [
            'ico'   => '🔍',
            'title' => '中文检索不用外挂',
            'text'  => '入库时自动切二字组建索引，查询按覆盖率打分。没有 Elasticsearch，没有分词服务，SQLite 就够。',
            'tags'  => ['二字组索引', '零依赖'],
        ],
        [
            'ico'   => '🔁',
            'title' => '写入幂等，改过留版本',
            'text'  => '按问题指纹去重：同样的问答重复推不会变两份，答案改了才留一条历史。Agent 可以放心重跑。',
            'tags'  => ['指纹去重', '版本历史'],
        ],
        [
            'ico'   => '🔌',
            'title' => 'REST / MCP / OpenAPI 三套口',
            'text'  => '同一套权限，三种用法。本地 Agent 走 REST，Claude / ChatGPT 这类客户端走 MCP，要文档就给 OpenAPI。',
            'tags'  => ['REST', 'MCP', 'OpenAPI 3.0.3'],
        ],
        [
            'ico'   => '📎',
            'title' => '附件跟随正文走',
            'text'  => '图片和文件直传对象存储，正文里引用。驱动六套可选（本地 / S3 / OSS / COS / 七牛 / 又拍云），换存储不用改内容。',
            'tags'  => ['六种驱动', '签名直传'],
        ],
        [
            'ico'   => '🤖',
            'title' => 'AI 是可选件，不是必需品',
            'text'  => '要就接上模型做问答和工作台，不要就纯当知识库用。计费先扣后调、失败全额退，退出也不锁你的数据。',
            'tags'  => ['可关', '失败退款'],
        ],
    ];
    return $caps;
}

/** 后台下载 / 预览附件（管理后台 → 文件存储）：require_admin 已打后台标记，不在前台口径里 */
function ctrl_admin_file(): void
{
    require_admin();
    file_send();
}

function file_send(): void
{
    $id = (int)get_q('id', '0');
    $att = $id > 0 ? attachment_by_id($id) : null;
    $u = current_user();
    if (!$att || !can_read_attachment($u, $att)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('404 文件不存在');
    }

    $got = attachment_fetch($att);
    if (!$got) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        exit('文件暂时取不到：所有存储平台都失败，请到后台「文件存储」检查连接');
    }

    $ext = strtolower((string)$att['ext']);
    $mime = (string)($att['mime'] ?: file_mime_by_ext($ext));
    $inline = in_array($ext, file_inline_ext(), true) && get_q('dl', '') !== '1';
    $name = (string)($att['name'] ?: ('file.' . $ext));

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($got['path']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header(
        'Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
        . '; filename="' . preg_replace('/["\\\\\r\n]/', '', $name) . '"'
        . "; filename*=UTF-8''" . rawurlencode($name)
    );
    readfile($got['path']);
    @unlink($got['path']);
    exit;
}

/* ==================== AI 助手（1.8.0） ==================== */

/** AI 错误 → HTTP 状态码 */
function ai_http_status(string $kind): int
{
    return match ($kind) {
        'insufficient' => 402,
        'forbidden' => 403,
        'auth' => 502,
        'rate' => 429,
        'timeout' => 504,
        'disabled' => 503,
        default => 400,
    };
}

/** 我能写哪些分组（AI 结果入库用）。前台口径：按分组写权限，管理员不额外放行 */
function ai_writable_groups(array $u): array
{
    $out = [];
    foreach (visible_groups((int)$u['id']) as $g) {
        if (can_write_group((int)$u['id'], (int)$g['id'])) {
            $out[] = $g;
        }
    }
    return $out;
}

function ctrl_ai(): void
{
    $u = require_login();
    $uid = (int)$u['id'];
    if (!ai_on()) {
        flash('AI 功能还没开启，请联系管理员', 'err');
        redirect(u());
    }

    $do = get_q('do', '');
    if ($do !== '' && is_post()) {
        csrf_check();
        $mid = (int)post('model_id', '0');
        if ($mid <= 0) {
            $mid = ai_default_model_id($uid);
        }
        try {
            if ($do === 'preflight') {
                // 只判断、不调用、不扣分：前端进页面 / 切换模型时据此动态显示引导卡片
                $mid = (int)post('model_id', '0');
                if ($mid <= 0) {
                    $mid = ai_default_model_id($uid);
                }
                json_out(['ok' => true, 'data' => ['guide' => ai_preflight($uid, $u, $mid)]]);
            }
            if ($do === 'chat') {
                $hist = json_decode((string)($_POST['history'] ?? '[]'), true);
                $r = ai_chat_flow($uid, $mid, post('text'), is_array($hist) ? $hist : []);
                json_out(['ok' => true, 'data' => [
                    'text' => $r['text'], 'credits' => $r['credits'], 'balance' => $r['balance'],
                    'latency_ms' => $r['latency_ms'], 'usage' => $r['usage'],
                ]]);
            }
            if ($do === 'polish') {
                $eid = (int)post('entry_id', '0');
                $r = ai_polish_answer($uid, $mid, ['entry_id' => $eid, 'text' => (string)($_POST['text'] ?? '')]);
                json_out(['ok' => true, 'data' => [
                    'text' => $r['text'], 'credits' => $r['credits'], 'balance' => $r['balance'],
                    'latency_ms' => $r['latency_ms'], 'usage' => $r['usage'], 'entry_id' => $eid,
                ]]);
            }
            if ($do === 'extract') {
                $r = ai_extract_qa($uid, $mid, [
                    'text' => (string)($_POST['text'] ?? ''),
                    'max' => (int)post('max', '8'),
                ]);
                json_out(['ok' => true, 'data' => [
                    'items' => $r['items'], 'text' => $r['text'], 'parse_ok' => $r['parse_ok'],
                    'credits' => $r['credits'], 'balance' => $r['balance'],
                    'latency_ms' => $r['latency_ms'], 'usage' => $r['usage'],
                ]]);
            }
            if ($do === 'write_entry') {
                $eid = (int)post('entry_id', '0');
                $e = entry_by_id($eid);
                if (!$e || (int)$e['status'] !== 1) {
                    throw new RuntimeException('条目不存在或已删除');
                }
                if (!can_write_group($uid, (int)$e['group_id'])) {
                    throw new AiError('forbidden', '你没有这个分组的写权限');
                }
                $body = (string)($_POST['body'] ?? '');
                if (trim($body) === '') {
                    throw new RuntimeException('内容为空，没东西可写');
                }
                snapshot_version($e, $uid);
                save_entry([
                    'group_id' => (int)$e['group_id'], 'kind' => (string)$e['kind'],
                    'title' => (string)$e['title'], 'question' => (string)$e['question'],
                    'body' => $body, 'source' => (string)$e['source'], 'source_date' => (string)$e['source_date'],
                ], $eid);
                audit('ai_write_entry', 'id=' . $eid);
                json_out(['ok' => true, 'data' => [
                    'id' => $eid,
                    'version' => (int)val('SELECT version FROM ' . tbl('entries') . ' WHERE id = ?', [$eid], 0),
                ]]);
            }
            if ($do === 'write_qa') {
                $gid = (int)post('group_id', '0');
                if (!group_by_id($gid)) {
                    throw new RuntimeException('请先选择分组');
                }
                if (!can_write_group($uid, $gid)) {
                    throw new AiError('forbidden', '你没有这个分组的写权限');
                }
                $q = trim(post('question'));
                $a = (string)($_POST['answer'] ?? '');
                if ($q === '' || trim($a) === '') {
                    throw new RuntimeException('问题和答案都不能为空');
                }
                $id = save_entry([
                    'group_id' => $gid, 'kind' => 'qa', 'question' => $q, 'body' => $a,
                    'source' => 'AI 整理', 'created_by' => $uid,
                ], null);
                audit('ai_write_qa', 'id=' . $id);
                json_out(['ok' => true, 'data' => ['id' => $id]]);
            }
            throw new RuntimeException('未知操作：' . $do);
        } catch (AiError $e) {
            $err = ['code' => $e->kind, 'message' => $e->getMessage()];
            if ($e->guide !== []) {
                $err['guide'] = $e->guide;
            }
            json_out(['ok' => false, 'error' => $err], ai_http_status($e->kind));
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => ['code' => 'error', 'message' => $e->getMessage()]], 400);
        }
    }

    $defaultId = ai_default_model_id($uid);
    view('ai', [
        'title'     => 'AI 助手',
        'models'    => ai_models_for($uid),
        'ent'       => ai_entitlement($uid),
        'groups'    => ai_writable_groups($u),
        'defaultId' => $defaultId,
        // 进页面就先判断一次：积分不足 / 自定义模型没配好，会话窗口直接摆出引导卡片
        'initialGuide' => ai_preflight($uid, $u, $defaultId),
        'calls'     => all('SELECT * FROM ' . tbl('ai_calls') . ' WHERE user_id = ? ORDER BY id DESC LIMIT 15', [$uid]),
    ]);
}

/* ================= AI 工作台（2.0.0）：能动手的对话 ================= */

/**
 * ?r=agent —— 对话窗口 + 工具执行。
 *
 * 一步一个请求：send / step 每次只让模型做一件事（调一个工具或收尾），
 * 前端拿到 running 就继续 step，所以「抓取→建组→写入」的过程是能看见的，
 * 也不会因为一次请求里串好几次大模型调用而撞 PHP 超时。
 */
function ctrl_agent(): void
{
    $do = get_q('do', '');
    $u = current_user();
    if (!$u) {
        if ($do !== '') {
            json_out(['ok' => false, 'error' => ['code' => 'forbidden', 'message' => '登录已过期，请重新登录']], 401);
        }
        redirect(u('login'));
    }
    $uid = (int)$u['id'];
    if (!ai_on()) {
        if ($do !== '') {
            json_out(['ok' => false, 'error' => ['code' => 'disabled', 'message' => 'AI 功能还没开启']], 403);
        }
        flash('AI 功能还没开启，请联系管理员', 'err');
        redirect(u());
    }

    if ($do !== '' && is_post()) {
        csrf_check();
        try {
            if ($do === 'preflight') {
                // 只判断、不调用、不扣分：前端进页面 / 切换模型时据此动态显示引导卡片
                $mid = (int)post('model_id', '0');
                if ($mid <= 0) {
                    $mid = ai_default_model_id($uid);
                }
                json_out(['ok' => true, 'data' => ['guide' => ai_preflight($uid, $u, $mid)]]);
            }
            if ($do === 'new') {
                $mid = (int)post('model_id', '0');
                if ($mid <= 0) {
                    $mid = ai_default_model_id($uid);
                }
                // 连点「新对话」会在侧栏堆一排没说过话的空会话，先清掉本人零步且无消息的旧空会话。
                // 只清自己的，且只在新建时清；已经聊过的会话一条都不动。
                $stale = all(
                    'SELECT r.id FROM ' . tbl('ai_agent_runs') . ' r '
                    . 'WHERE r.user_id = ? AND r.steps = 0 '
                    . 'AND NOT EXISTS (SELECT 1 FROM ' . tbl('ai_agent_msgs') . ' m WHERE m.run_id = r.id)',
                    [$uid]
                );
                foreach ($stale as $s) {
                    agent_run_delete((int)$s['id'], $uid);
                }
                $rid = agent_run_create($uid, $mid, post('title', ''));
                json_out(['ok' => true, 'data' => ['run_id' => $rid, 'title' => '新对话']]);
            }

            if ($do === 'rename') {
                $rid = (int)post('run_id', '0');
                $title = trim((string)post('title', ''));
                if (!agent_run_get($rid, $uid)) {
                    throw new RuntimeException('会话不存在');
                }
                if ($title === '' || mb_strlen($title, 'UTF-8') > 60) {
                    throw new RuntimeException('名称要 1～60 个字');
                }
                // patch 会同时刷新 updated_at，改名后排到列表最前，符合直觉
                agent_run_patch($rid, ['title' => $title]);
                json_out(['ok' => true, 'data' => ['run_id' => $rid, 'title' => $title]]);
            }

            if ($do === 'send' || $do === 'step') {
                $rid = (int)post('run_id', '0');
                $mid = (int)post('model_id', '0');
                $run = agent_run_get($rid, $uid);
                if (!$run) {
                    throw new RuntimeException('会话不存在，请新建一个对话');
                }
                if ($do === 'send') {
                    agent_user_message($rid, (string)($_POST['text'] ?? ''));
                    agent_run_patch($rid, ['status' => 'active']);
                }
                $r = agent_step($uid, $u, $rid, $mid);
                $run = agent_run_get($rid, $uid);
                json_out(['ok' => true, 'data' => [
                    'run_id'  => $rid,
                    'status'  => $r['status'],
                    'msgs'    => $r['msgs'],
                    // 门禁拦截 / 接口不通时把引导卡片透传给前端，由会话窗口顶部统一显示
                    'guide'   => $r['guide'] ?? null,
                    'step'    => $r['step'],
                    'credits' => $r['credits'],
                    'balance' => $r['balance'],
                    'title'   => $run ? (string)$run['title'] : '',
                ]]);
            }

            if ($do === 'del') {
                $rid = (int)post('run_id', '0');
                if (!agent_run_delete($rid, $uid)) {
                    throw new RuntimeException('会话不存在');
                }
                json_out(['ok' => true, 'data' => ['run_id' => 0]]);
            }

            if ($do === 'undo') {
                $mid = (int)post('msg_id', '0');
                $m = $mid > 0 ? one('SELECT * FROM ' . tbl('ai_agent_msgs') . ' WHERE id = ?', [$mid]) : null;
                if (!$m || !agent_run_get((int)$m['run_id'], $uid)) {
                    throw new RuntimeException('这条记录不存在');
                }
                $res = json_decode((string)$m['tool_result'], true);
                if (!is_array($res) || empty($res['undo'])) {
                    throw new RuntimeException('这条没有可撤销的动作');
                }
                if ((int)$m['ok'] !== 1) {
                    throw new RuntimeException('失败的写入不用撤销');
                }
                $out = agent_undo($u, (array)$res['undo']);
                update_row('ai_agent_msgs', $mid, ['status' => 'undone']);
                json_out(['ok' => true, 'data' => $out]);
            }

            throw new RuntimeException('未知操作：' . $do);
        } catch (AiError $e) {
            $err = ['code' => $e->kind, 'message' => $e->getMessage()];
            if ($e->guide !== []) {
                $err['guide'] = $e->guide;
            }
            json_out(['ok' => false, 'error' => $err], ai_http_status($e->kind));
        } catch (Throwable $e) {
            json_out(['ok' => false, 'error' => ['code' => 'error', 'message' => $e->getMessage()]], 400);
        }
    }

    $runs = agent_runs_list($uid, 40);
    $curId = (int)get_q('id', '0');
    $cur = null;
    if ($curId > 0) {
        $cur = agent_run_get($curId, $uid);
    }
    if (!$cur && $runs) {
        $cur = $runs[0];
    }
    $msgs = $cur ? array_map('agent_msg_public', agent_msgs((int)$cur['id'])) : [];

    // 告诉界面「它到底能看到多少东西」，免得用户以为只检索自己建的分组
    $visGroups = visible_groups($uid);
    $writable = 0;
    foreach ($visGroups as $g) {
        if (can_write_group($uid, (int)$g['id'])) {
            $writable++;
        }
    }

    $avail = ai_models_for($uid);
    $availIds = array_map(static fn($m) => (int)$m['id'], $avail);
    // 会话记住的模型可能已被删除 / 停用，这时回退到默认模型，
    // 否则下拉没有任何选中项、首屏门禁也会按一个不存在的模型判断。
    $defaultId = ($cur && in_array((int)$cur['model_id'], $availIds, true))
        ? (int)$cur['model_id']
        : ai_default_model_id($uid);
    view('agent', [
        'title'  => 'AI 工作台',
        'runs'   => $runs,
        'run'    => $cur,
        'msgs'   => $msgs,
        'models' => $avail,
        'ent'    => ai_entitlement($uid),
        'defaultId' => $defaultId,
        // 进页面就先判断一次：积分不足 / 自定义模型没配好，会话窗口直接摆出引导卡片
        'initialGuide' => ai_preflight($uid, $u, $defaultId),
        'maxSteps'  => AGENT_MAX_STEPS,
        'scope'     => ['read' => count($visGroups), 'write' => $writable],
    ]);
}

/** 我的模型（自带接口，月付套餐功能） */
function ctrl_ai_models(): void
{
    $u = require_login();
    $uid = (int)$u['id'];
    $ent = ai_entitlement($uid);

    if (is_post()) {
        csrf_check();
        $action = post('action');
        $id = (int)post('id', '0');

        try {
            if ($action === 'delete') {
                $m = ai_model_get($id);
                if (!$m || (int)$m['owner_id'] !== $uid) {
                    throw new RuntimeException('模型不存在');
                }
                q('DELETE FROM ' . tbl('ai_models') . ' WHERE id = ? AND owner_id = ?', [$id, $uid]);
                audit('ai_model_delete', 'id=' . $id);
                flash('已删除');
                redirect(u('ai_models'));
            }

            if ($action === 'test') {
                $m = ai_model_get($id);
                if (!$m || (int)$m['owner_id'] !== $uid) {
                    throw new RuntimeException('模型不存在');
                }
                flash(ai_probe($m));
                redirect(u('ai_models'));
            }

            if ($action === 'save') {
                if (!$ent['active']) {
                    throw new RuntimeException('自带模型是月付套餐功能，请先到「充值 / 兑换」开通');
                }
                $old = $id > 0 ? ai_model_get($id) : null;
                if ($id > 0 && (!$old || (int)$old['owner_id'] !== $uid)) {
                    throw new RuntimeException('模型不存在');
                }
                if ($id === 0 && (int)$ent['custom_slots'] > 0 && (int)$ent['custom_used'] >= (int)$ent['custom_slots']) {
                    throw new RuntimeException('套餐允许的模型数已用完（' . $ent['custom_slots'] . ' 个），删掉一个再加');
                }
                $name = trim(post('name'));
                $base = trim(post('base_url'));
                $modelKey = trim(post('model_key'));
                if ($base === '' || $modelKey === '') {
                    throw new RuntimeException('接口地址和模型名必填');
                }
                $keyPlain = trim((string)($_POST['api_key'] ?? ''));
                $data = [
                    'owner_id'    => $uid,
                    'name'        => mb_substr($name !== '' ? $name : $modelKey, 0, 60),
                    'protocol'    => ai_protocol(post('protocol', 'openai')),
                    'base_url'    => mb_substr($base, 0, 240),
                    'model_key'   => mb_substr($modelKey, 0, 110),
                    'credits'     => 0, // 自有模型不扣积分
                    'max_tokens'  => max(64, min(32000, (int)post('max_tokens', '2048'))),
                    'temperature' => (string)max(0, min(2, (float)post('temperature', '0.3'))),
                    'timeout'     => max(10, min(300, (int)post('timeout', '120'))),
                    'note'        => mb_substr(trim(post('note')), 0, 200),
                    'enabled'     => 1,
                    'updated_at'  => now_str(),
                ];
                if ($keyPlain !== '') {
                    $data['api_key'] = secret_encrypt($keyPlain);
                } elseif (!$old) {
                    throw new RuntimeException('API Key 必填');
                }
                if ($old) {
                    update_row('ai_models', $id, $data);
                    audit('ai_model_update', 'id=' . $id);
                    flash('已保存');
                } else {
                    $data['sort'] = 0;
                    $data['created_at'] = now_str();
                    $newId = insert_row('ai_models', $data);
                    audit('ai_model_create', 'id=' . $newId);
                    flash('已添加，建议点「测试」确认能通');
                }
                redirect(u('ai_models'));
            }
        } catch (Throwable $e) {
            flash($e->getMessage(), 'err');
            redirect(u('ai_models'));
        }
    }

    $rows = all('SELECT * FROM ' . tbl('ai_models') . ' WHERE owner_id = ? ORDER BY id DESC', [$uid]);
    foreach ($rows as &$r) {
        $plain = ai_model_secret($r);
        $r['key_mask'] = $plain !== '' ? secret_mask($plain) : '';
    }
    unset($r);

    view('ai_models', [
        'title' => '我的模型',
        'rows'  => $rows,
        'ent'   => $ent,
        'edit'  => null,
    ]);
}

/** 充值 / 兑换 */
function ctrl_recharge(): void
{
    $u = require_login();
    $uid = (int)$u['id'];

    if (is_post()) {
        csrf_check();
        $action = post('action');
        try {
            if ($action === 'redeem') {
                $r = ai_redeem($uid, post('code'));
                flash($r['kind'] === 'plan'
                    ? '兑换成功，套餐已开通'
                    : '兑换成功，到账 ' . (int)$r['credits'] . ' 积分，当前余额 ' . (int)$r['balance']);
                redirect(u('recharge'));
            }
            if ($action === 'buy') {
                $oid = ai_order_create($uid, (int)post('plan_id', '0'), 'manual');
                flash('订单 #' . $oid . ' 已创建（待支付）。用兑换码自助充值，或联系管理员付款后由后台标记到账。');
                redirect(u('recharge'));
            }
            if ($action === 'refund_request') {
                $r = pay_refund_request((int)post('order_id', '0'), $uid, (string)($_POST['reason'] ?? ''));
                flash($r['message'], 'ok');
                redirect(u('recharge'));
            }
            if ($action === 'refresh') {
                $oid = (int)post('order_id', '0');
                $o = pay_order_get($oid);
                if (!$o || (int)$o['user_id'] !== $uid) {
                    throw new RuntimeException('订单不存在或不属于你');
                }
                $r = pay_reconcile($oid);
                flash(($r['state'] === 'paid' ? '✓ ' : '') . $r['msg'], $r['state'] === 'paid' ? 'ok' : 'err');
                redirect(u('recharge'));
            }
            if ($action === 'close_order') {
                pay_order_close((int)post('order_id', '0'), $uid);
                flash('订单已关闭');
                redirect(u('recharge'));
            }
        } catch (Throwable $e) {
            flash($e->getMessage(), 'err');
            redirect(u('recharge'));
        }
    }

    view('recharge', [
        'title'  => '充值 / 兑换',
        'ent'    => ai_entitlement($uid),
        'wallet' => ai_wallet($uid),
        'plans'  => all('SELECT * FROM ' . tbl('ai_plans') . ' WHERE enabled = 1 ORDER BY sort, id'),
        'orders' => all('SELECT o.*, p.name AS plan_name FROM ' . tbl('ai_orders') . ' o
                         LEFT JOIN ' . tbl('ai_plans') . ' p ON p.id = o.plan_id
                         WHERE o.user_id = ? ORDER BY o.id DESC LIMIT 20', [$uid]),
        'logs'   => all('SELECT * FROM ' . tbl('credit_logs') . ' WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$uid]),
        'payReady'   => pay_ready(),
        'payMethods' => pay_methods(),
        'payEnabled' => (bool)pay_conf()['enabled'],
        'shopName'   => (string)setting_get('redeem_shop_name', ''),
        'shopUrl'    => redeem_shop_url(),
    ]);
}

/** 后台：AI 设置（模型 / 套餐 / 兑换码 / 订单 / 积分 / 提示词 / 日志） */
function ctrl_admin_ai(): void
{
    $u = require_admin();
    $uid = (int)$u['id'];

    if (is_post()) {
        csrf_check();
        $action = post('action');
        try {
            if ($action === 'toggle_ai') {
                $on = post('ai_enabled') === '1' ? '1' : '0';
                setting_set('ai_enabled', $on);
                audit('ai_toggle', 'enabled=' . $on);
                flash($on === '1' ? 'AI 功能已开启' : 'AI 功能已关闭（用户端入口会提示未开启）');
                redirect(u('admin_ai'));
            }
            if ($action === 'limits_save') {
                $max = (int)post('ai_max_input', '8000');
                setting_set('ai_max_input', (string)max(500, min(200000, $max)));
                $kb = (int)post('agent_fetch_max_kb', '3000');
                setting_set('agent_fetch_max_kb', (string)max(200, min(8000, $kb)));
                setting_set('agent_fetch_ssl_verify', post('agent_fetch_ssl_verify') === '1' ? '1' : '0');
                flash('已保存');
                redirect(u('admin_ai'));
            }
            if ($action === 'prompt_save') {
                foreach (['chat', 'polish', 'extract', 'agent'] as $code) {
                    $v = trim((string)($_POST['prompt_' . $code] ?? ''));
                    setting_set('ai_prompt_' . $code . '_system', $v);
                }
                flash('提示词已保存（留空则用内置默认）');
                redirect(u('admin_ai'));
            }
            if ($action === 'shop_save') {
                $name = mb_substr(trim(post('shop_name')), 0, 40);
                $url = trim(post('shop_url'));
                if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                    throw new RuntimeException('购买地址要以 http:// 或 https:// 开头');
                }
                setting_set('redeem_shop_name', $name);
                setting_set('redeem_shop_url', $url);
                audit('redeem_shop_save', 'url=' . $url);
                flash($url === '' ? '已保存。地址留空，前台就不显示购买入口' : '已保存，用户充值页的兑换区会显示购买入口');
                redirect(u('admin_ai'));
            }
            if ($action === 'model_save') {
                $id = (int)post('id', '0');
                $old = $id > 0 ? ai_model_get($id) : null;
                if ($id > 0 && (!$old || (int)$old['owner_id'] !== 0)) {
                    throw new RuntimeException('只能编辑系统模型');
                }
                $name = trim(post('name'));
                $base = trim(post('base_url'));
                $modelKey = trim(post('model_key'));
                if ($name === '' || $base === '' || $modelKey === '') {
                    throw new RuntimeException('名称、接口地址、模型名都要填');
                }
                $keyPlain = trim((string)($_POST['api_key'] ?? ''));
                $data = [
                    'owner_id'    => 0,
                    'name'        => mb_substr($name, 0, 60),
                    'protocol'    => ai_protocol(post('protocol', 'openai')),
                    'base_url'    => mb_substr($base, 0, 240),
                    'model_key'   => mb_substr($modelKey, 0, 110),
                    'credits'     => max(0, (int)post('credits', '10')),
                    'max_tokens'  => max(64, min(32000, (int)post('max_tokens', '2048'))),
                    'temperature' => (string)max(0, min(2, (float)post('temperature', '0.3'))),
                    'timeout'     => max(10, min(300, (int)post('timeout', '120'))),
                    'note'        => mb_substr(trim(post('note')), 0, 200),
                    'enabled'     => post('enabled') === '1' ? 1 : 0,
                    'sort'        => (int)post('sort', '0'),
                    'updated_at'  => now_str(),
                ];
                if ($keyPlain !== '') {
                    $data['api_key'] = secret_encrypt($keyPlain);
                } elseif (!$old) {
                    throw new RuntimeException('API Key 必填');
                }
                if ($old) {
                    update_row('ai_models', $id, $data);
                    audit('ai_model_update', 'id=' . $id);
                    flash('模型已保存');
                } else {
                    $data['created_at'] = now_str();
                    $newId = insert_row('ai_models', $data);
                    audit('ai_model_create', 'id=' . $newId);
                    flash('模型已添加，建议点「测试」确认能通');
                }
                redirect(u('admin_ai'));
            }
            if ($action === 'model_delete') {
                $m = ai_model_get((int)post('id', '0'));
                if (!$m || (int)$m['owner_id'] !== 0) {
                    throw new RuntimeException('只能删除系统模型');
                }
                q('DELETE FROM ' . tbl('ai_models') . ' WHERE id = ? AND owner_id = 0', [(int)$m['id']]);
                audit('ai_model_delete', 'id=' . $m['id']);
                flash('已删除');
                redirect(u('admin_ai'));
            }
            if ($action === 'model_test') {
                $m = ai_model_get((int)post('id', '0'));
                if (!$m) {
                    throw new RuntimeException('模型不存在');
                }
                flash(ai_probe($m));
                redirect(u('admin_ai'));
            }
            // 分段体检：DNS / TCP / TLS / HTTP / 接口，卡在哪一步一目了然
            if ($action === 'model_diag') {
                $m = ai_model_get((int)post('id', '0'));
                if (!$m) {
                    throw new RuntimeException('模型不存在');
                }
                $_SESSION['ai_diag'] = ai_diagnose($m, post('deep') === '1') + ['id' => (int)$m['id']];
                redirect(u('admin_ai'));
            }
            if ($action === 'plan_save') {
                $id = (int)post('id', '0');
                $name = trim(post('name'));
                if ($name === '') {
                    throw new RuntimeException('套餐名必填');
                }
                $kind = post('kind') === 'monthly' ? 'monthly' : 'credits';
                $data = [
                    'name'         => mb_substr($name, 0, 60),
                    'kind'         => $kind,
                    'price_cents'  => max(0, (int)round((float)post('price_yuan', '0') * 100)),
                    'credits'      => max(0, (int)post('credits', '0')),
                    'days'         => $kind === 'monthly' ? max(1, (int)post('days', '30')) : 0,
                    'custom_slots' => $kind === 'monthly' ? max(0, (int)post('custom_slots', '0')) : 0,
                    'daily_calls'  => max(0, (int)post('daily_calls', '0')),
                    'all_models'   => post('all_models') === '1' ? 1 : 0,
                    'enabled'      => post('enabled') === '1' ? 1 : 0,
                    'sort'         => (int)post('sort', '0'),
                    'note'         => mb_substr(trim(post('note')), 0, 200),
                ];
                if ($id > 0) {
                    update_row('ai_plans', $id, $data);
                    audit('ai_plan_update', 'id=' . $id);
                    flash('套餐已保存');
                } else {
                    $data['created_at'] = now_str();
                    $newId = insert_row('ai_plans', $data);
                    audit('ai_plan_create', 'id=' . $newId);
                    flash('套餐已创建');
                }
                redirect(u('admin_ai'));
            }
            if ($action === 'plan_toggle') {
                $p = one('SELECT * FROM ' . tbl('ai_plans') . ' WHERE id = ?', [(int)post('id', '0')]);
                if ($p) {
                    update_row('ai_plans', (int)$p['id'], ['enabled' => (int)$p['enabled'] === 1 ? 0 : 1]);
                    flash((int)$p['enabled'] === 1 ? '已下架' : '已上架');
                }
                redirect(u('admin_ai'));
            }
            if ($action === 'plan_delete') {
                $pid = (int)post('id', '0');
                $used = (int)val('SELECT COUNT(*) FROM ' . tbl('user_plans') . ' WHERE plan_id = ?', [$pid], 0);
                if ($used > 0) {
                    throw new RuntimeException('已经有 ' . $used . ' 条开通记录，不能删，改成「下架」更安全');
                }
                q('DELETE FROM ' . tbl('ai_plans') . ' WHERE id = ?', [$pid]);
                audit('ai_plan_delete', 'id=' . $pid);
                flash('已删除');
                redirect(u('admin_ai'));
            }
            if ($action === 'code_gen') {
                $count = max(1, min(100, (int)post('count', '10')));
                $kind = post('kind') === 'plan' ? 'plan' : 'credits';
                $credits = max(0, (int)post('credits', '0'));
                $planId = (int)post('plan_id', '0');
                if ($kind === 'plan' && !one('SELECT id FROM ' . tbl('ai_plans') . ' WHERE id = ?', [$planId])) {
                    throw new RuntimeException('请选择要兑换的套餐');
                }
                if ($kind === 'credits' && $credits <= 0) {
                    throw new RuntimeException('积分数量要大于 0');
                }
                $maxUses = max(1, min(1000, (int)post('max_uses', '1')));
                $expDays = (int)post('exp_days', '0');
                $expires = $expDays > 0 ? date('Y-m-d 23:59:59', time() + $expDays * 86400) : null;
                $batch = 'B' . date('ymdHis') . '-' . bin2hex(random_bytes(2));
                $codes = [];
                $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                for ($i = 0; $i < $count; $i++) {
                    $raw = '';
                    for ($j = 0; $j < 12; $j++) {
                        $raw .= $chars[random_int(0, strlen($chars) - 1)];
                    }
                    $code = 'KB' . substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
                    insert_row('redeem_codes', [
                        'code' => $code, 'kind' => $kind, 'credits' => $credits,
                        'plan_id' => $kind === 'plan' ? $planId : 0,
                        'max_uses' => $maxUses, 'used_count' => 0, 'expires_at' => $expires,
                        'enabled' => 1, 'batch' => $batch, 'created_by' => $uid, 'created_at' => now_str(),
                    ]);
                    $codes[] = $code;
                }
                $_SESSION['ai_new_codes'] = ['batch' => $batch, 'codes' => $codes];
                audit('ai_code_gen', 'batch=' . $batch . ' n=' . $count);
                flash('已生成 ' . $count . ' 个兑换码（批次 ' . $batch . '），在下方复制发放');
                redirect(u('admin_ai'));
            }
            if ($action === 'code_toggle') {
                $c = one('SELECT * FROM ' . tbl('redeem_codes') . ' WHERE id = ?', [(int)post('id', '0')]);
                if ($c) {
                    update_row('redeem_codes', (int)$c['id'], ['enabled' => (int)$c['enabled'] === 1 ? 0 : 1]);
                    flash((int)$c['enabled'] === 1 ? '已作废' : '已启用');
                }
                redirect(u('admin_ai'));
            }
            if ($action === 'order_pay') {
                $r = ai_order_pay((int)post('id', '0'), 'manual-by-' . $uid, 'manual');
                flash($r['already'] ? '这单已经是已支付状态' : '已标记支付并发放套餐');
                redirect(u('admin_ai'));
            }
            if ($action === 'credit_adjust') {
                $target = (int)post('user_id', '0');
                $delta = (int)post('delta', '0');
                $note = trim(post('note'));
                if ($target <= 0 || $delta === 0) {
                    throw new RuntimeException('用户 ID 与积分变动量都要填');
                }
                if (!one('SELECT id FROM ' . tbl('users') . ' WHERE id = ?', [$target])) {
                    throw new RuntimeException('用户不存在');
                }
                $r = ai_credit_move($target, $delta, 'admin', [
                    'ref_type' => 'admin', 'ref_id' => $uid, 'note' => $note !== '' ? $note : ('管理员 ' . $u['username'] . ' 调整'),
                ]);
                if (!$r['ok']) {
                    throw new RuntimeException($r['error']);
                }
                audit('ai_credit_adjust', 'user=' . $target . ' delta=' . $delta);
                flash('已调整，该用户当前余额 ' . (int)$r['balance'] . ' 积分');
                redirect(u('admin_ai'));
            }
        } catch (Throwable $e) {
            flash($e->getMessage(), 'err');
            redirect(u('admin_ai'));
        }
    }

    $newCodes = $_SESSION['ai_new_codes'] ?? null;
    unset($_SESSION['ai_new_codes']);

    $today = date('Y-m-d 00:00:00');
    $diag = null;
    if (!empty($_SESSION['ai_diag'])) {
        $diag = (array)$_SESSION['ai_diag'];
        unset($_SESSION['ai_diag']);
    }

    view('admin_ai', [
        'title'  => 'AI 设置',
        'diag'   => $diag,
        'on'     => ai_on(),
        'maxIn'  => ai_max_input(),
        'models' => all('SELECT m.*, u.username AS owner_name FROM ' . tbl('ai_models') . ' m
                         LEFT JOIN ' . tbl('users') . ' u ON u.id = m.owner_id
                         ORDER BY m.owner_id, m.sort, m.id'),
        /*
         * 套餐列表限 100 条并单独给总数。
         *
         * 每行都带一个完整编辑表单（十几个 input），一行就是 3KB 量级。
         * 超过一百条时页面会膨胀到几百 KB —— 实测 82 条时整页 302KB，
         * 撞破了体积阈值。真实站点套餐是个位数，但测试站会被脚本不停插入，
         * 所以上限要有，同时把「共 N 条、只显示前 100」写进页面，
         * 免得管理员以为少了的那些被删了。
         */
        'plans'  => all('SELECT * FROM ' . tbl('ai_plans') . ' ORDER BY sort, id LIMIT 100'),
        'planTotal' => (int)val('SELECT COUNT(*) FROM ' . tbl('ai_plans'), [], 0),
        'codes'  => all('SELECT * FROM ' . tbl('redeem_codes') . ' ORDER BY id DESC LIMIT 60'),
        'orders' => all('SELECT o.*, p.name AS plan_name, u.username FROM ' . tbl('ai_orders') . ' o
                         LEFT JOIN ' . tbl('ai_plans') . ' p ON p.id = o.plan_id
                         LEFT JOIN ' . tbl('users') . ' u ON u.id = o.user_id
                         ORDER BY o.id DESC LIMIT 60'),
        'calls'  => all('SELECT c.*, u.username FROM ' . tbl('ai_calls') . ' c
                         LEFT JOIN ' . tbl('users') . ' u ON u.id = c.user_id
                         ORDER BY c.id DESC LIMIT 60'),
        'newCodes' => $newCodes,
        'stat'   => [
            'calls_today' => (int)val('SELECT COUNT(*) FROM ' . tbl('ai_calls') . ' WHERE created_at >= ?', [$today], 0),
            'credits_today' => (int)val('SELECT COALESCE(SUM(-delta),0) FROM ' . tbl('credit_logs') . ' WHERE delta < 0 AND reason = ? AND created_at >= ?', ['ai_call', $today], 0),
            'users' => (int)val('SELECT COUNT(*) FROM ' . tbl('credit_wallets') . ' WHERE credits > 0', [], 0),
            'paid' => (int)val('SELECT COUNT(*) FROM ' . tbl('ai_orders') . ' WHERE status = ?', ['paid'], 0),
            'revenue' => (int)val('SELECT COALESCE(SUM(amount_cents),0) FROM ' . tbl('ai_orders') . ' WHERE status = ?', ['paid'], 0),
        ],
        'prompts' => [
            'chat' => (string)setting_get('ai_prompt_chat_system', ''),
            'polish' => (string)setting_get('ai_prompt_polish_system', ''),
            'extract' => (string)setting_get('ai_prompt_extract_system', ''),
            'agent' => (string)setting_get('ai_prompt_agent_system', ''),
        ],
        'fetchKb' => (int)setting_get('agent_fetch_max_kb', '3000'),
        'fetchVerify' => (string)setting_get('agent_fetch_ssl_verify', '1') !== '0',
        'shopName' => (string)setting_get('redeem_shop_name', ''),
        'shopUrl'  => (string)setting_get('redeem_shop_url', ''),
    ]);
}

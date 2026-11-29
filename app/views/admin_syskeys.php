<?php
/** @var array $rows @var ?string $newKey @var array $domains @var array $channels @var int $uid */
$base = base_url();
$apiEntry = $base . '/api.php?path=';
$mcpUrl = $base . '/mcp.php';

$tipIntro = '<p><b>这是两套完全独立的 Key，不要混用。</b></p>'
    . '<ul>'
    . '<li><b>「API Key」页</b>（用户端）：绑定某个知识库分组，只能读写那个分组里的问答与文档。'
    . '给客服 Agent、外部合作方用。</li>'
    . '<li><b>本页「系统 Key」</b>：跨全站，能看系统信息、源码、配置、用户。'
    . '给「帮我维护这个站点」的 Agent 用。</li>'
    . '</ul>'
    . '<p>两者的表、鉴权链、接口入口都是分开的。系统 Key 拿到手也读不到任何知识库分组的条目，'
    . '反之知识库 Key 也进不了 <code>/v1/system/*</code> 任何一个接口。</p>'
    . '<p class="muted">系统 Key 的前缀是 <code>kbsys_</code>，知识库 Key 是 <code>kb_</code>——'
    . '在任何日志或截图里一眼就能分辨是哪种。</p>';

$tipScope = '<p><b>四块领域，各自读/写。</b>写权限隐含读（能改文件的人当然能看文件）。</p>'
    . '<ul>'
    . '<li><b>系统信息</b>：版本、运行环境、表结构与行数、路由清单、代码目录树、审计日志。</li>'
    . '<li><b>源代码</b>：目录树（只有元信息和用途摘要，不含正文）、按路径读正文、受控写入与删除。</li>'
    . '<li><b>配置参数</b>：站点信息、支付、邮件、AI、存储平台。敏感值默认打码。</li>'
    . '<li><b>用户数据</b>：用户、分组、授权关系。口令哈希永远不返回。</li>'
    . '</ul>'
    . '<p class="muted">建议按最小必要授权：只是让它「看懂系统」就只给系统信息 + 源代码读；'
    . '要它「能改东西」再逐块加写。</p>';

$tipPlain = '<p><b>敏感明文</b>指：支付密钥、SMTP 密码、Resend API Key、AI 模型 Key、存储平台密钥。</p>'
    . '<p>关着的时候，这些值一律打码成 <code>sk_l••••••abcd</code> 形式，Agent 拿不到真值，'
    . '但仍然知道「这一项是什么、配没配」。</p>'
    . '<p>打开之后，Agent 可以在请求里带 <code>plain=1</code> 拿真值，'
    . '<b>每一次读都会写一条审计日志</b>（动作名 <code>syskey.plain_read</code>）。</p>'
    . '<p class="muted">除非确实需要 Agent 改支付/邮件配置，否则不要开。'
    . '开了之后这把 Key 一旦泄露，等于支付密钥也泄露了——考虑给它单独设个短有效期。</p>';

$tipSrcWrite = '<p><b>受控写入的边界</b>（写在代码里，改不了）：</p>'
    . '<ul>'
    . '<li>只能写站点根目录内的文件，不能 <code>..</code>、不能绝对路径、不能软链逃逸</li>'
    . '<li><code>config.php</code>、<code>storage/</code>、<code>data/</code>、<code>.git/</code>、'
    . '<code>_test/</code>、<code>dist/</code> 一律拒绝</li>'
    . '<li>只允许文本类扩展名（php/js/css/html/md/json/…），二进制一律拒绝</li>'
    . '<li>单文件 ≤ 512KB</li>'
    . '<li>写前自动备份到 <code>storage/sysbak/</code>，删前备份到 <code>storage/sysdel/</code>，各留最近 20 份</li>'
    . '<li>支持 <code>base_sha256</code> 乐观锁：传了且与当前文件不符就拒绝，防止覆盖别人的改动</li>'
    . '</ul>'
    . '<p class="muted">注意：备份目录在 <code>storage/</code> 下，所以 nginx 必须 deny '
    . '<code>storage</code>（<code>nginx.example.conf</code> 里已有），否则源码副本能被直接下载。</p>';

$tipChannel = '<p><b>两个通道分别勾选。</b></p>'
    . '<ul>'
    . '<li><b>REST</b>：<code>/api.php?path=/v1/system/*</code>，任何 HTTP 客户端都能调。'
    . '写脚本、跑 CI、自写 Agent 走这条。</li>'
    . '<li><b>MCP</b>：<code>/mcp.php</code> 的 <code>kb_sys_*</code> 工具集，'
    . '给 Claude Desktop、ChatGPT 连接器、Cursor 用。</li>'
    . '</ul>'
    . '<p class="muted">只勾 MCP 的 Key 打 REST 接口会被拒（<code>channel_disabled</code>），反之亦然。'
    . '只想让 AI 客户端用、不给脚本用，就只勾 MCP。</p>';
?>

<section class="page-head">
  <div>
    <h1 class="page-title">系统 Key</h1>
    <p class="page-desc">给 Agent 读取和维护整个站点用的凭证，按领域授权。
      <?= tip_text('与「API Key」页的用户端知识库 Key 完全分开——表、前缀、鉴权链、入口都不同。', '', '与知识库 Key 的区别') ?></p>
  </div>
</section>

<?php if ($newKey): ?>
  <div class="newkey">
    <div class="newkey-title">系统 Key 已生成</div>
    <div class="newkey-row">
      <code id="newKeyText"><?= e($newKey) ?></code>
      <button class="btn" type="button" id="copyKey">复制</button>
    </div>
    <div class="newkey-hint">
      只显示这一次，关掉就看不到了。之后可在下方列表点「显示」取回（只有你本人能取）。
    </div>
  </div>
<?php endif; ?>

<section class="panel endpoint">
  <?= panel_title('接口地址', $tipIntro, '先弄清楚用哪个') ?>

  <div class="ep-row">
    <div class="ep-label">REST 入口<span class="ep-sub">curl / 脚本 / 自写 Agent</span></div>
    <div class="ep-box">
      <code id="epEntry"><?= e($apiEntry) ?>v1/system/me</code>
      <button type="button" class="btn sm" data-copy="<?= e($apiEntry) ?>v1/system/me">复制</button>
    </div>
  </div>

  <div class="ep-row">
    <div class="ep-label">MCP 服务器地址<span class="ep-sub">Claude / Cursor / Cherry Studio</span></div>
    <div class="ep-box">
      <code id="epMcp"><?= e($mcpUrl) ?></code>
      <button type="button" class="btn sm" data-copy="<?= e($mcpUrl) ?>">复制</button>
    </div>
  </div>

  <div class="ep-row">
    <div class="ep-label">带 Key 的 MCP 地址<span class="ep-sub">ChatGPT 连接器填这一行</span></div>
    <div class="ep-box">
      <code id="epMcpKey"><?= e($mcpUrl) ?>?key=kbsys_你的Key</code>
      <span class="ep-check muted">列表里每把 Key 都有「复制 MCP 地址」按钮</span>
    </div>
  </div>

  <div class="ep-warn">
    <b>ChatGPT 里身份验证必须选「无需身份验证」。</b>Key 已经写在 URL 的 <code>?key=</code> 里，
    再选 OAuth 会因为本站没有授权服务器而报「无法发现 OAuth 设置」。
  </div>

  <details class="fold ep-fold">
    <summary>Claude / Cursor 配置片段</summary>
    <div class="fold-body">
      <p class="tiny muted">粘进 <code>mcp.json</code>，把 <code>kbsys_你的Key</code> 换成列表里复制的明文：</p>
      <pre><code>{"mcpServers":{"kb-sys":{"url":"<?= e($mcpUrl) ?>","headers":{"Authorization":"Bearer kbsys_你的Key"}}}}</code></pre>
    </div>
  </details>
</section>

<div class="two-col">
  <section class="panel">
    <?= panel_title('新建系统 Key', $tipScope, '按领域授权') ?>
    <form method="post" action="<?= e(u('admin_syskeys')) ?>" class="form" id="sysKeyForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">

      <label>名称
        <input type="text" name="name" placeholder="例如：运维 Agent（只读）" maxlength="120">
      </label>
      <label>备注（这个 Key 干什么用，方便以后判断该不该吊销）
        <input type="text" name="note" placeholder="例如：给 Cursor 里的重构助手，只读源码" maxlength="200">
      </label>

      <div class="field">
        <div class="field-label">领域权限</div>
        <div class="perm-grid">
          <?php foreach ($domains as $key => $meta): ?>
            <div class="perm-row">
              <div class="perm-name">
                <b><?= e($meta[0]) ?></b>
                <span class="tiny muted"><?= e($meta[1]) ?></span>
              </div>
              <div class="checks">
                <label class="check"><input type="checkbox" name="<?= e($key) ?>_read" value="1"> 读</label>
                <label class="check"><input type="checkbox" name="<?= e($key) ?>_write" value="1"> 写</label>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="hint">写权限隐含读。只勾「写」也能读，不会出现「有写权限却看不到内容」。</div>
      </div>

      <div class="field">
        <div class="field-label">通道 <?= tip($tipChannel, '', '通道说明') ?></div>
        <div class="checks">
          <?php foreach ($channels as $key => $meta): ?>
            <label class="check" title="<?= e($meta[1]) ?>">
              <input type="checkbox" name="<?= e($key) ?>" value="1" <?= $key === 'ch_rest' ? 'checked' : '' ?>>
              <?= e($meta[0]) ?>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="field plain-field">
        <label class="check check-warn">
          <input type="checkbox" name="allow_plain" value="1" id="allowPlain">
          允许读取敏感明文 <?= tip($tipPlain, '', '敏感明文的含义') ?>
        </label>
        <div class="plain-confirm" id="plainConfirm" hidden>
          <div class="ep-warn">
            <b>确认一下：</b>开了这一项，这把 Key 就能拿到支付密钥、SMTP 密码、AI Key 的真值。
            每次读都会写审计，但 Key 泄露 = 这些全部泄露。确定要给吗？
          </div>
          <label class="check"><input type="checkbox" name="plain_confirm" value="1"> 我确认，需要它读真实密钥</label>
        </div>
      </div>

      <label>有效期（留空为永久）
        <input type="date" name="expires_at">
      </label>

      <button class="btn primary" type="submit">生成系统 Key</button>
    </form>
  </section>

  <section class="panel">
    <?= panel_title('调用示例', '<p>第一行永远是 <code>/v1/system/me</code>——让它自己知道有什么权限，比你在提示词里写一遍可靠。</p>'
        . '<p class="muted">把 <code>你的Key</code> 换成列表里「复制」拿到的明文。</p>') ?>
    <details class="fold ep-fold" open>
      <summary>curl 常用动作</summary>
      <div class="fold-body">
        <pre><code># 我是谁、有哪些领域的权限
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/system/me"

# 系统概览（版本、环境、数据量、代码规模）
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/system/overview"

# 数据库表结构与行数
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/system/schema"

# 代码目录树（元信息 + 用途摘要，不含正文）
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/system/tree&prefix=app/"

# 读一个文件（需要 src 读权限）
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/system/file&path=app/nav.php&max_lines=60"

# 写文件（需要 src 写权限；base_sha256 强烈建议带上）
curl -X POST -H "Authorization: Bearer 你的Key" \
  -H "Content-Type: application/json" \
  -d '{"path":"app/foo.php","content":"&lt;?php // hi","base_sha256":"<刚读到的sha256>"}' \
  "<?= e($base) ?>/api.php?path=/v1/system/file"</code></pre>
      </div>
    </details>
    <details class="fold ep-fold">
      <summary>MCP 会用到的工具名</summary>
      <div class="fold-body">
        <p class="tiny muted">工具是否出现在列表里，取决于这把 Key 勾了哪些领域：</p>
        <ul class="tiny">
          <li><code>kb_sys_overview</code> / <code>kb_sys_schema</code> / <code>kb_sys_routes</code> / <code>kb_sys_audit</code> — 系统信息读</li>
          <li><code>kb_sys_tree</code> / <code>kb_sys_read</code> — 源代码读</li>
          <li><code>kb_sys_write</code> / <code>kb_sys_delete</code> — 源代码写</li>
          <li><code>kb_sys_config</code> / <code>kb_sys_config_set</code> — 配置读 / 写</li>
          <li><code>kb_sys_users</code> / <code>kb_sys_groups</code> / <code>kb_sys_user_set</code> — 用户数据读 / 写</li>
        </ul>
      </div>
    </details>
  </section>
</div>

<section class="panel">
  <?= panel_title('已生成的系统 Key', '<p><b>最后使用</b>为空说明配好了但还没有请求打过来。</p>'
      . '<p>「明文」只有创建者本人能看——别人签出的 Key 你看不到明文，'
      . '这是刻意的：能看明文就能冒充它做任何事，包括改源码。</p>' . $tipSrcWrite) ?>
  <?php if (!$rows): ?>
    <div class="empty">还没有系统 Key。上面表单勾好权限即可生成。</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>名称</th><th>Key</th><th>权限</th><th>通道</th><th>状态</th><th>最后使用</th><th>创建</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
            $stateText = ['valid' => '有效', 'expired' => '已过期', 'revoked' => '已吊销'][$r['state']] ?? $r['state'];
        ?>
          <tr>
            <td>
              <?= e($r['name']) ?>
              <div class="mono tiny muted"><?= e($r['key_prefix']) ?>…</div>
              <?php if ($r['note'] !== ''): ?>
                <div class="tiny muted"><?= e($r['note']) ?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php if (!$r['mine']): ?>
                <span class="tiny muted" title="只有创建者本人能取明文">他人创建 · <?= e($r['creator'] ?: '—') ?></span>
              <?php elseif ($r['key_mask'] === ''): ?>
                <span class="tiny muted" title="明文解不开（security.pepper 可能变过）">明文不可用，建议重建</span>
              <?php else: ?>
                <div class="key-cell" data-key-id="<?= (int)$r['id'] ?>" data-mask="<?= e($r['key_mask']) ?>"
                     data-mcp="<?= e($mcpUrl) ?>">
                  <code class="key-text"><?= e($r['key_mask']) ?></code>
                  <?php if ($r['state'] === 'valid'): ?>
                    <button type="button" class="link" data-key-act="reveal"
                            data-url="<?= e(u('admin_syskey_reveal', ['id' => (int)$r['id']])) ?>">显示</button>
                    <button type="button" class="link" data-key-act="copy"
                            data-url="<?= e(u('admin_syskey_reveal', ['id' => (int)$r['id']])) ?>">复制</button>
                    <button type="button" class="link" data-key-act="copymcp"
                            data-url="<?= e(u('admin_syskey_reveal', ['id' => (int)$r['id']])) ?>">复制 MCP 地址</button>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </td>
            <td class="tiny"><?= e($r['perm_text']) ?></td>
            <td class="tiny"><?= e($r['ch_text']) ?></td>
            <td><span class="pill <?= $r['state'] === 'valid' ? 'ok' : 'off' ?>"><?= e($stateText) ?></span></td>
            <td class="tiny"><?= e($r['last_used_at'] ? human_date($r['last_used_at']) : '未使用') ?></td>
            <td class="tiny">
              <?= e(substr((string)$r['created_at'], 0, 10)) ?>
              <div class="muted"><?= e($r['creator'] ?: '—') ?></div>
            </td>
            <td class="right">
              <div class="row-actions">
                <?php if ($r['mine']): ?>
                  <form method="post" action="<?= e(u('admin_syskeys')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="allow_plain">
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <input type="hidden" name="on" value="<?= (int)$r['allow_plain'] === 1 ? '0' : '1' ?>">
                    <button class="link" type="submit"
                            title="开关敏感明文。打开后每次读明文都会写审计。">
                      <?= (int)$r['allow_plain'] === 1 ? '关闭明文' : '允许明文' ?>
                    </button>
                  </form>
                <?php endif; ?>
                <form method="post" action="<?= e(u('admin_syskeys')) ?>" class="inline-form"
                      <?= (int)$r['revoked'] === 0 ? 'onsubmit="return confirm(\'吊销后使用这把 Key 的 Agent 会立刻失效，确定？\')"' : '' ?>>
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="toggle">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="link <?= (int)$r['revoked'] === 0 ? 'danger' : '' ?>" type="submit">
                    <?= (int)$r['revoked'] === 0 ? '吊销' : '恢复' ?>
                  </button>
                </form>
                <form method="post" action="<?= e(u('admin_syskeys')) ?>" class="inline-form"
                      onsubmit="return confirm('彻底删除后这条记录不存在，只剩审计日志里的 id 和名字。确定？')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="link danger" type="submit">删除</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
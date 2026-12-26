<?php /** @var array $rows @var array $groups @var array $perms @var ?string $newKey */
$base = base_url();
$apiEntry = $base . '/api.php?path=';
$mcpUrl = $base . '/mcp.php';
$openApiUrl = $base . '/openapi.php';

// 长篇解释统一收进感叹号气泡，页面只留标题、输入框和按钮。
$tipBase = '<p><b>两者不能混用。</b>客户端（<code>agent_client.py</code> 的 <code>KB(url, key)</code>）'
    . '只填 Base URL，它会自己在后面拼 <code>/api.php?path=/v1/…</code>；'
    . '如果把「完整入口」填进去，请求会变成 <code>/api.php/api.php</code>，多数服务器直接 404。</p>'
    . '<p>完整请求长这样：<br><code>' . e($apiEntry) . 'v1/search&amp;q=库存清零</code></p>'
    . '<p class="muted">地址按当前访问的域名自动生成。若你是通过内网 IP 打开后台，复制到的也是内网地址；'
    . '要让外部 Agent 能连，请在 <code>config.php</code> 的 <code>app.url</code> 里固定域名。</p>';

$tipMcp = '<p><b>ChatGPT 连接器 → 添加自定义 MCP 服务器</b>（不是「创建插件」那两项，那两项给无服务器的静态小工具用）：</p>'
    . '<ol>'
    . '<li>地址填下方<b>「带 Key 的地址」</b>（<code>?key=</code> 那一行），不要填光秃秃的 <code>/mcp.php</code>；</li>'
    . '<li>身份验证选<b>「无需身份验证」</b>——Key 已经在 URL 里了，再选 OAuth 会因为本站没有授权服务器而报「无法发现 OAuth 设置」。</li>'
    . '</ol>'
    . '<p class="muted">ChatGPT 的「Bearer / API Key」选项只接受它自己走 OAuth 换来的 Token，不认手工粘贴的静态 Key，'
    . '所以对 ChatGPT 只能走 URL 带 Key 这条路。代价是 Key 会出现在访问日志和浏览器历史里，'
    . '给第三方用就单独建一把只读 Key，别拿全能 Key 去连。</p>'
    . '<p><b>Claude / Cursor / Cherry Studio：</b>这些支持自定义 Header，用干净的 MCP 地址 + '
    . '<code>Authorization: Bearer</code>，见下方可折叠片段，Key 不进 URL 更安全。</p>'
    . '<p><b>Dify / n8n / 自写 Agent：</b>走 REST，不需要 MCP。</p>'
    . '<p><b>自定义 GPT（Actions）：</b>Action → Import from URL 填 OpenAPI 地址 → '
    . '认证选 API Key → Auth Type 选 Bearer → 粘 Key。官方已宣布自定义 GPT 逐步退役，这条只适合过渡用。</p>'
    . '<p><b>注意权限边界。</b>一把 Key 只能在它绑定的那些分组里读写；只勾了「读取」的 Key，'
    . '连上去也写不进去。给第三方 AI 用之前想清楚：这些分组的内容会随对话一起发给对方。</p>';

$tipKey = '<p>Key 只显示一次明文，之后库里留加密副本，可随时点「显示」还原。</p>'
    . '<p><b>授权范围是树形的。</b>勾「库」= 库里所有组和列都可用；勾「组」= 组下所有列都可用；'
    . '也可以只勾某个列。混着勾也行——勾「组1」+ 另一个库里的「列2」，就是这两处。</p>'
    . '<p><b>条目也能单独勾。</b>勾了组就等于组下全部内容；只想放开组里的某一篇，'
    . '就勾那条「文档 / 问答」。两者可以混搭：勾「组1」+「组2 里的某篇文档」，'
    . '这把 Key 就能读组1 全部 + 组2 里那一条，组2 的其他内容读不到。</p>'
    . '<p><b>读 / 写分别勾。</b>每一行右边的「写」是独立开关：'
    . '勾了 A 库的写、B 库只勾读，那这把 Key 在 A 能改、在 B 只能看。'
    . '「写」需要你自己在那个节点上本来就有写权限，否则勾了也不会生效，页面会禁用。</p>'
    . '<p><b>宪章会自动带上。</b>Agent 用这把 Key 读任何一个节点之前，'
    . '服务端会把从库到该节点沿途的宪章一起给它，不需要单独授权宪章。</p>'
    . '<p><b>有效期</b>留空即永久。到期或吊销后，用它的 Agent 会立刻失效。</p>';
?>

<section class="page-head">
  <div>
    <h1 class="page-title">我的 API Key</h1>
    <p class="page-desc">给 Agent 用的访问凭证。一把 Key 可以绑一个或多个分组，读和写可以分开授权。<?=
      tip_text('对外提供的是 /api.php（REST）与 /mcp.php（MCP）两个入口，同一把 Key 通用。', '', '页面说明') ?></p>
  </div>
</section>

<?php if ($newKey): ?>
  <div class="newkey">
    <div class="newkey-title">Key 已生成</div>
    <div class="newkey-row">
      <code id="newKeyText"><?= e($newKey) ?></code>
      <button class="btn" type="button" id="copyKey">复制</button>
    </div>
    <div class="newkey-hint">只显示这一次，关掉就看不到了。之后可在下方列表点「显示」取回。</div>
  </div>
<?php endif; ?>

<section class="panel endpoint">
  <?= panel_title('接口地址', $tipBase, 'Agent 对接用这个') ?>

  <div class="ep-row">
    <div class="ep-label">Base URL<span class="ep-sub">Python / JS 客户端、SDK 填这一行</span></div>
    <div class="ep-box">
      <code id="epBase"><?= e($base) ?></code>
      <button type="button" class="btn sm" data-copy="<?= e($base) ?>">复制</button>
    </div>
  </div>

  <div class="ep-row">
    <div class="ep-label">完整入口<span class="ep-sub">curl、Postman、HTTP 工具直接用</span></div>
    <div class="ep-box">
      <code id="epEntry"><?= e($apiEntry) ?></code>
      <button type="button" class="btn sm" data-copy="<?= e($apiEntry) ?>">复制</button>
    </div>
  </div>

  <div class="ep-check-row">
    <button type="button" class="btn sm" id="apiCheck" data-base="<?= e($base) ?>">测试连通</button>
    <span class="ep-check muted" id="apiCheckOut">会请求一次 /v1/health</span>
  </div>
</section>

<section class="panel endpoint">
  <?= panel_title('接进 ChatGPT', $tipMcp, 'MCP') ?>

  <div class="ep-row">
    <div class="ep-label">MCP 服务器地址<span class="ep-sub">Claude、Cursor、Cherry Studio 等支持自定义 Header 的客户端</span></div>
    <div class="ep-box">
      <code id="epMcp"><?= e($mcpUrl) ?></code>
      <button type="button" class="btn sm" data-copy="<?= e($mcpUrl) ?>">复制</button>
    </div>
  </div>

  <div class="ep-row">
    <div class="ep-label">带 Key 的地址<span class="ep-sub">ChatGPT 连接器填这一行，Key 直接拼在 URL 里</span></div>
    <div class="ep-box">
      <code id="epMcpKey"><?= e($mcpUrl) ?>?key=kb_你的Key</code>
      <span class="ep-check muted">下方每个 Key 都有「复制 MCP 地址」按钮</span>
    </div>
  </div>

  <div class="ep-row">
    <div class="ep-label">OpenAPI 描述<span class="ep-sub">自定义 GPT 的 Action 里 Import from URL</span></div>
    <div class="ep-box">
      <code id="epOpenapi"><?= e($openApiUrl) ?></code>
      <button type="button" class="btn sm" data-copy="<?= e($openApiUrl) ?>">复制</button>
    </div>
  </div>

  <div class="ep-warn">
    <b>ChatGPT 里身份验证必须选「无需身份验证」。</b>Key 已经写在 URL 的 <code>?key=</code> 里，
    再选 OAuth 会因为本站没有授权服务器而报「无法发现 OAuth 设置」。
  </div>

  <div class="ep-check-row">
    <a class="btn sm" href="<?= e(u('docs')) ?>" target="_blank" rel="noopener">开发文档（可直接发给对方）</a>
    <span class="ep-check muted">含各客户端的完整配置步骤</span>
  </div>

  <details class="fold ep-fold">
    <summary>Claude / Cursor 配置片段</summary>
    <div class="fold-body">
      <p class="tiny muted">粘进 <code>mcp.json</code>，把 <code>kb_你的Key</code> 换成列表里复制的明文：</p>
      <pre><code>{"mcpServers":{"kb":{"url":"<?= e($mcpUrl) ?>","headers":{"Authorization":"Bearer kb_你的Key"}}}}</code></pre>
      <button type="button" class="btn sm"
              data-copy="{&quot;mcpServers&quot;:{&quot;kb&quot;:{&quot;url&quot;:&quot;<?= e($mcpUrl) ?>&quot;,&quot;headers&quot;:{&quot;Authorization&quot;:&quot;Bearer kb_你的Key&quot;}}}}">复制片段</button>
    </div>
  </details>
</section>

<div class="two-col">
  <section class="panel" id="keyForm">
    <?php if (!empty($editing)): ?>
      <?= panel_title('编辑 Key：' . (string)$editing['name'],
          '<p>修改这把 Key 能读写的库 / 组 / 列或单条内容，也可以改名称和有效期。</p>'
          . '<p class="muted">Key 明文不变，已经配置好的 Agent 不需要改配置；保存后新权限立刻生效。</p>') ?>
    <?php else: ?>
      <?= panel_title('新建 Key', $tipKey) ?>
    <?php endif; ?>
    <?php if (!$groups): ?>
      <div class="empty">你还没有可访问的分组，请联系管理员授权。</div>
    <?php else: ?>
      <form method="post" action="<?= e(u('keys')) ?>" class="form">
        <?= csrf_field() ?>
        <?php if (!empty($editing)): ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
        <?php else: ?>
          <input type="hidden" name="action" value="create">
        <?php endif; ?>
        <?php if (!empty($editing) && ($editNote !== '' || $editLostNodes > 0 || $editLostEntries > 0)): ?>
          <div class="hint">
            <?php if ($editNote !== ''): ?><?= e($editNote) ?><?php endif; ?>
            <?php if ($editLostNodes > 0 || $editLostEntries > 0): ?>
              <?= $editNote !== '' ? '<br>' : '' ?>原授权里有
              <?= $editLostNodes > 0 ? $editLostNodes . ' 个节点' : '' ?><?= $editLostNodes > 0 && $editLostEntries > 0 ? '、' : '' ?><?= $editLostEntries > 0 ? $editLostEntries . ' 条内容' : '' ?>
              已不在你的权限范围内，保存后会被移除。
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <label>名称
          <input type="text" name="name" placeholder="例如：客服 Agent" maxlength="60"
                 value="<?= e(!empty($editing) ? (string)$editing['name'] : '') ?>">
        </label>
        <?php
        /*
         * 分级授权勾选（3.0.0；3.1.2 起编辑时回显已勾项）。
         *
         * 3.0.0 之前这里是平铺的 group_ids[] + 一对全局读/写开关。
         * 现在改成树 + 每节点独立读写，语义见 app/views/_tree_pick.php 头注。
         *
         * 为什么把「读」也做成勾选而不是默认全选：Key 是给 Agent 用的，
         * 范围越明确越好排查；而且勾选本身就是「这个 Agent 该看哪里」的说明。
         */
        ?>
        <div class="field-group">
          <div class="field-label">
            授权范围
            <span class="tiny muted">（勾库 = 含库里全部组和列；组下的「文档 / 问答」也能单独勾；右侧「写」独立勾）</span>
          </div>
          <div class="tree-pick" id="keyTreePick">
            <?php
            $pickNodes = $pickNodes ?? [];
            $pickChecked = $pickChecked ?? [];
            $pickName = 'node';
            $pickGranted = $pickGranted ?? [];
            $pickCompact = false;
            $pickEntries = $pickEntries ?? [];
            $pickEntryChecked = $pickEntryChecked ?? [];
            $pickEntryName = 'entry';
            $pickEntryGranted = $pickEntryGranted ?? [];
            $pickEntryTotal = $pickEntryTotal ?? count($pickEntries);
            require BASE_PATH . '/app/views/_tree_pick.php';
            ?>
          </div>
          <div class="pick-actions">
            <button type="button" class="btn sm" id="pickAllWrite"
                    title="把你能写的节点和条目全部勾上读写">全部可写</button>
            <button type="button" class="btn sm" id="pickClear">清空</button>
            <span class="tiny muted" id="pickSummary">尚未勾选</span>
          </div>
        </div>
        <div class="hint">
          写权限需要你本身在对应内容上有写权限；只勾了只读内容时，写入不会生效。
          一个都不勾无法<?= !empty($editing) ? '保存' : '生成 Key' ?>。<br>
          勾「组」等于勾这个组下的全部内容；如果只想放开组里的某一篇，就勾「组」里的那条条目——
          两者可以混着来，比如「组1」+「组2 里的某篇文档」。
        </div>
        <label>有效期（留空为永久）
          <input type="date" name="expires_at"
                 value="<?= e(!empty($editing) && !empty($editing['expires_at']) ? substr((string)$editing['expires_at'], 0, 10) : '') ?>">
        </label>
        <?php if (!empty($editing)): ?>
          <div class="pick-actions">
            <button class="btn primary" type="submit">保存修改</button>
            <a class="btn" href="<?= e(u('keys')) ?>">取消</a>
          </div>
        <?php else: ?>
          <button class="btn primary" type="submit">生成 Key</button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </section>

  <section class="panel">
    <?= panel_title('调用示例', '<p>三行 curl 覆盖「我是谁 / 搜索 / 新增」三个最常用动作，Python 客户端只需两行。</p>'
        . '<p class="muted">把 <code>你的Key</code> 换成下方列表里点「复制」拿到的明文。</p>') ?>
    <details class="fold ep-fold">
      <summary>curl 与 Python 代码</summary>
      <div class="fold-body">
        <pre><code># 我是谁、有哪些权限
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/me"

# 搜索本分组
curl -H "Authorization: Bearer 你的Key" \
  "<?= e($base) ?>/api.php?path=/v1/search&q=关键词&limit=5"

# 新增一条问答（需要写权限）
curl -X POST -H "Authorization: Bearer 你的Key" \
  -H "Content-Type: application/json" \
  -d '{"kind":"qa","question":"问题","body":"答案"}' \
  "<?= e($base) ?>/api.php?path=/v1/entries"</code></pre>
        <p class="tiny muted">Python 客户端：</p>
        <pre><code>from agent_client import KB
kb = KB("<?= e($base) ?>", "kb_xxxxxxxx")
print(kb.search("库存清零", limit=3))</code></pre>
      </div>
    </details>
  </section>
</div>

<section class="panel">
  <?= panel_title('已创建的 Key', '<p><b>最后使用</b>为空的 Key 说明配好之后还没有任何请求打过来。</p>'
      . '<p class="muted">旧版本创建的 Key 只存了哈希，明文无法还原，重建一把即可。</p>') ?>
  <?php if (!$rows): ?>
    <div class="empty">还没有创建过 Key。</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>名称</th><th>Key</th><th>分组</th><th>权限</th><th>状态</th><th>最后使用</th><th>创建</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
            $expired = $r['expires_at'] && strtotime((string)$r['expires_at']) < time();
            $state = (int)$r['revoked'] === 1 ? '已吊销' : ($expired ? '已过期' : '有效');
        ?>
          <tr>
            <td><?= e($r['name']) ?><div class="mono tiny muted"><?= e($r['key_prefix']) ?>…</div></td>
            <td>
              <?php if ($r['key_mask'] === ''): ?>
                <span class="tiny muted" title="旧版本只存了哈希，明文无法还原">旧 Key，重建后才能查看</span>
              <?php else: ?>
                <div class="key-cell" data-key-id="<?= (int)$r['id'] ?>" data-mask="<?= e($r['key_mask']) ?>"
                     data-base="<?= e($base) ?>" data-mcp="<?= e($mcpUrl) ?>">
                  <code class="key-text"><?= e($r['key_mask']) ?></code>
                  <?php if ((int)$r['revoked'] === 0): ?>
                    <button type="button" class="link" data-key-act="reveal"
                            data-url="<?= e(u('key_reveal', ['id' => (int)$r['id']])) ?>">显示</button>
                    <button type="button" class="link" data-key-act="copy"
                            data-url="<?= e(u('key_reveal', ['id' => (int)$r['id']])) ?>">复制</button>
                    <button type="button" class="link" data-key-act="copymcp"
                            data-url="<?= e(u('key_reveal', ['id' => (int)$r['id']])) ?>"
                            title="复制带 Key 的 MCP 地址，ChatGPT 连接器直接粘这一行">复制 MCP 地址</button>
                    <button type="button" class="link" data-key-act="copyenv"
                            data-url="<?= e(u('key_reveal', ['id' => (int)$r['id']])) ?>"
                            title="复制 KB_URL 与 KB_KEY 两行，直接贴进 Agent 配置">复制接入配置</button>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </td>
            <td>
              <?php
              $bind = $bindByKey[(int)$r['id']] ?? [];
              $elist = $entryByKey[(int)$r['id']] ?? [];
              if (!$bind && !$elist) {
                  echo '<span class="tiny muted">—</span>';
              } elseif (count($bind) === 1 && !$elist) {
                  $g0 = $groupNames[$bind[0]] ?? null;
                  echo e($g0['name'] ?? ('#' . $bind[0]));
              } else {
                  // 绑了多个节点：全列出来，但超过 3 个就折叠，避免一行撑爆表格
                  if ($bind) {
                      $names = [];
                      foreach ($bind as $gid) {
                          $gg = $groupNames[$gid] ?? null;
                          $names[] = e($gg['name'] ?? ('#' . $gid));
                      }
                      $head = array_slice($names, 0, 3);
                      echo implode('、', $head);
                      if (count($names) > 3) {
                          echo '<details class="inline-more"><summary class="tiny muted">另 '
                              . (count($names) - 3) . ' 个</summary>'
                              . implode('、', array_slice($names, 3)) . '</details>';
                      }
                  }
                  if ($elist) {
                      // 单独授权的条目也列出来（最多 2 条，其余折叠）——
                      // 这几条往往是最需要被记住的「例外」，藏起来等于没授
                      $labs = [];
                      foreach ($elist as $eid) {
                          $lb = $entryLabels[$eid] ?? null;
                          $nm = $lb ? $lb['label'] : ('#' . $eid);
                          $labs[] = '<span class="pin-kind">' . ($lb && $lb['kind'] === 'doc' ? '文档' : '问答')
                              . '</span>' . e(mb_strlen($nm, 'UTF-8') > 18 ? mb_substr($nm, 0, 18, 'UTF-8') . '…' : $nm);
                      }
                      $headE = array_slice($labs, 0, 2);
                      echo '<div class="pin-line">＋' . implode('、', $headE);
                      if (count($labs) > 2) {
                          echo '<details class="inline-more"><summary class="tiny muted">另 '
                              . (count($labs) - 2) . ' 条</summary>'
                              . implode('、', array_slice($labs, 2)) . '</details>';
                      }
                      echo '</div>';
                  }
                  $total = count($bind) + count($elist);
                  if ($total > 1) {
                      $bits = [];
                      if ($bind)   { $bits[] = count($bind) . ' 个节点'; }
                      if ($elist)  { $bits[] = count($elist) . ' 条内容'; }
                      echo '<div class="tiny muted">共 ' . implode(' + ', $bits) . '</div>';
                  }
              }
              ?>
            </td>
            <td>
              <?= (int)$r['can_read'] ? '读' : '' ?><?= (int)$r['can_read'] && (int)$r['can_write'] ? ' + ' : '' ?><?= (int)$r['can_write'] ? '写' : '' ?>
            </td>
            <td><span class="pill <?= $state === '有效' ? 'ok' : 'off' ?>"><?= $state ?></span></td>
            <td class="tiny"><?= e($r['last_used_at'] ? human_date($r['last_used_at']) : '未使用') ?></td>
            <td class="tiny"><?= e(substr((string)$r['created_at'], 0, 10)) ?></td>
            <td class="right">
              <?php if ((int)$r['revoked'] === 0): ?>
                <a class="link" href="<?= e(u('keys', ['edit' => (int)$r['id']]) . '#keyForm') ?>">编辑</a>
                <form method="post" action="<?= e(u('keys')) ?>" class="inline-form"
                      onsubmit="return confirm('吊销后使用该 Key 的 Agent 会立刻失效，确定？')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="revoke">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <button class="link danger" type="submit">吊销</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

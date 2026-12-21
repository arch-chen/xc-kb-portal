<?php
/**
 * 后台「向量检索」页（3.1.0）。
 *
 * @var array $st  vec_status() 的结果
 */
$enabled = (bool)$st['enabled'];
$tableAvailable = (bool)$st['table'];
$ready = (bool)$st['ready'];
$total = (int)$st['total'];
$indexed = (int)$st['indexed'];
$pending = (int)$st['pending'];
$pct = $total > 0 ? (int)floor($indexed * 100 / $total) : 0;
$modeName = $st['mode'] === 'ollama' ? 'Ollama 原生（/api/embeddings）'
    : ($st['mode'] === 'openai' ? 'OpenAI 兼容（/embeddings）' : '自动识别');
?>
<section class="page-head">
  <div>
    <h1 class="page-title">向量检索</h1>
    <p class="page-desc">
      把知识库内容向量化，检索时关键词召回 + 语义召回加权融合——换个说法也能搜到。
      向量存在本库的 <code>entry_vectors</code> 表里（SQLite/MySQL 通用），不依赖外部向量数据库。
    </p>
  </div>
  <div class="page-actions">
    <a class="btn" href="<?= e(u('admin_system')) ?>">系统设置</a>
  </div>
</section>

<?php if (!empty($err)): ?>
  <div class="flash err"><?= e($err) ?></div>
<?php endif; ?>

<?php if (!$tableAvailable): ?>
  <div class="flash err">
    向量表还没建：请先执行升级（3.1.0 迁移），或跑一次安装/升级流程。
  </div>
<?php endif; ?>
<span id="vecAjaxUrl" data-url="<?= e(u('admin_vector_ajax')) ?>" hidden></span>


<section class="panel">
  <h2 class="panel-title">当前状态</h2>
  <div class="kv">
    <div>
      <span>向量检索开关</span>
      <b><?= $enabled ? '<span class="pill ok">已启用</span>' : '<span class="pill off">未启用</span>' ?></b>
    </div>
    <div>
      <span>实际生效</span>
      <b><?= $ready ? '<span class="pill ok">混合检索生效中</span>' : '<span class="pill off">仅关键词</span>' ?></b>
    </div>
    <div><span>向量接口</span><b class="mono tiny"><?= e($st['base_url'] !== '' ? preg_replace('#^(https?://)[^/]+#i', '$1…', $st['base_url']) : '（未填写）') ?></b></div>
    <div><span>向量模型</span><b class="mono tiny"><?= e($st['model'] !== '' ? $st['model'] : '（未填写）') ?></b></div>
    <div><span>协议</span><b><?= e($modeName) ?></b></div>
    <div><span>API Key</span><b class="mono tiny"><?= $st['has_key'] ? e($st['key_mask']) : '（未填写，Ollama 这类本机接口可留空）' ?></b></div>
    <div><span>已索引 / 总数</span><b><?= $indexed ?> / <?= $total ?>（<?= $pct ?>%）</b></div>
    <div><span>待补索引</span><b><?= $pending ?> 条</b></div>
    <div><span>语义权重</span><b><?= e(number_format((float)$st['weight'], 2)) ?></b> <span class="muted">（关键词占 <?= e(number_format(1 - (float)$st['weight'], 2)) ?>）</span></div>
    <div><span>最低相似度</span><b><?= e(number_format((float)$st['min_score'], 2)) ?></b></div>
    <div><span>最近成功</span><b class="tiny"><?= e($st['last_ok_at'] ?: '—') ?></b></div>
    <div><span>最近失败</span><b class="tiny"><?= e($st['last_error_at'] ?: '—') ?></b></div>
  </div>
  <?php if (!empty($st['stale'])): ?>
    <div class="flash err" style="margin-top:14px">向量索引已过期（更换了模型或接口地址），旧向量与新查询不可比。<b>请点下面的「重建向量索引」</b>，重建完成前检索只走关键词。</div>
  <?php endif; ?>
  <?php if ($st['last_error'] !== ''): ?>
    <div class="flash err" style="margin-top:14px">上次失败原因：<?= e($st['last_error']) ?></div>
  <?php endif; ?>
  <?php if ($enabled && $pending > 0 && $tableAvailable): ?>
    <div class="flash" style="margin-top:14px">还有 <?= $pending ?> 条内容没有向量（新导入或重建中断）。点「重建向量索引」补齐，缺向量的条目仍可被关键词搜到。</div>
  <?php endif; ?>

  <div class="vec-actions" style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
    <button type="button" class="btn sm" id="vecPingBtn" <?= !$tableAvailable ? 'disabled' : '' ?>>测试向量接口</button>
    <button type="button" class="btn sm primary" id="vecRebuildBtn" <?= !$tableAvailable ? 'disabled' : '' ?>>重建向量索引<?= $pending > 0 ? '（' . $pending . ' 条待补）' : '' ?></button>
    <button type="button" class="btn sm" id="vecRebuildResetBtn" data-reset="1" <?= !$tableAvailable ? 'disabled' : '' ?>>清空并全量重建</button>
    <button type="button" class="btn sm" id="vecClearBtn" onclick="return confirm('确定清空全部向量索引？清空后需要重建，期间检索只走关键词。')" <?= !$tableAvailable ? 'disabled' : '' ?>>清空索引</button>
    <span class="tiny muted" id="vecMsg"></span>
  </div>
  <div id="vecProgWrap" hidden style="margin-top:10px">
    <div style="height:8px;border-radius:6px;background:var(--panel-2);border:1px solid var(--border);overflow:hidden">
      <div id="vecProg" style="height:100%;width:0;background:var(--accent);transition:width .2s"></div>
    </div>
    <div class="tiny muted" id="vecProgText" style="margin-top:6px"></div>
  </div>
  <div class="hint" style="margin-top:10px">
    接口未配置或不可用时，重建按钮会报错并停下，不影响内容保存；检索不受影响（退回关键词）。
  </div>
</section>

<section class="panel">
  <h2 class="panel-title">向量接口与检索参数</h2>
  <form method="post" action="<?= e(u('admin_vector')) ?>" class="form" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">

    <label class="check-line">
      <input type="checkbox" name="vec_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
      启用向量语义检索（与关键词混合召回）
    </label>
    <div class="hint">关掉后检索与旧版完全一致：只走二字组关键词 + LIKE 兜底。</div>

    <div class="form row-form">
      <label class="grow">向量接口地址
        <input type="text" name="vec_base_url" autocomplete="off" placeholder="https://api.example.com/v1 或 http://127.0.0.1:11434"
               value="<?= e($st['base_url']) ?>">
      </label>
      <label class="grow">向量模型名
        <input type="text" name="vec_model" autocomplete="off" placeholder="text-embedding-3-small / bge-m3 / nomic-embed-text"
               value="<?= e($st['model']) ?>">
      </label>
    </div>
    <div class="hint">
      填到「版本路径」为止即可，系统自动拼 <code>/embeddings</code>（OpenAI 兼容）或 <code>/api/embeddings</code>（Ollama）。
      DeepSeek / Kimi / 通义 / 豆包 等 OpenAI 兼容服务都走第一种；本机 Ollama 填 <code>http://127.0.0.1:11434</code>，模型名以 <code>ollama list</code> 为准。
    </div>

    <div class="form row-form">
      <label class="grow">API Key
        <input type="password" name="vec_api_key" autocomplete="new-password"
               placeholder="<?= $st['has_key'] ? '已保存，留空表示不修改' : 'sk-…（本机 Ollama 可留空）' ?>">
      </label>
      <?php if ($st['has_key']): ?>
        <label class="check check-line" style="align-self:flex-end;padding-bottom:8px">
          <input type="checkbox" name="vec_api_key_clear" value="1"> 清空已保存的 Key
        </label>
      <?php endif; ?>
    </div>
    <div class="hint">密钥用 AES-256-GCM 加密后存库里（<code>g1:</code> 密文），页面只显示掩码。</div>

    <div class="form row-form">
      <label class="grow">协议
        <select name="vec_mode">
          <option value="auto" <?= $st['mode'] === 'auto' ? 'selected' : '' ?>>自动识别（先 OpenAI 兼容，失败再试 Ollama）</option>
          <option value="openai" <?= $st['mode'] === 'openai' ? 'selected' : '' ?>>OpenAI 兼容（POST {地址}/embeddings）</option>
          <option value="ollama" <?= $st['mode'] === 'ollama' ? 'selected' : '' ?>>Ollama 原生（POST {地址}/api/embeddings）</option>
        </select>
      </label>
      <label class="narrow">超时（秒）
        <input type="number" name="vec_timeout" min="5" max="120" value="<?= (int)$st['timeout'] ?>">
      </label>
      <label class="narrow">单条字数
        <input type="number" name="vec_chars" min="300" max="8000" step="100" value="<?= (int)$st['chars'] ?>">
      </label>
    </div>

    <div class="form row-form">
      <label class="grow">语义权重（0~1，越大越看语义）
        <input type="number" name="vec_weight" min="0" max="1" step="0.05" value="<?= e((string)$st['weight']) ?>">
      </label>
      <label class="grow">最低相似度（0~1，低于它不算语义命中）
        <input type="number" name="vec_min_score" min="0" max="1" step="0.05" value="<?= e((string)$st['min_score']) ?>">
      </label>
      <label class="narrow">维度（可选）
        <input type="text" name="vec_dims" maxlength="10" placeholder="自动" value="<?= e((string)setting_get('vec_dims', '')) ?>">
      </label>
    </div>
    <div class="hint">
      混合公式：最终分 = 关键词分 ×（1 − 权重）+ 语义分 × 权重；语义分按「最低相似度→1」线性归一，低于最低相似度的不进候选。
      默认权重 0.5 / 最低相似度 0.35，是关键词与语义各占一半的平衡点；想「换个说法也能搜到」把权重调到 0.6~0.7。
    </div>

    <div style="margin-top:12px">
      <button class="btn primary" type="submit">保存设置</button>
    </div>
  </form>
</section>

<section class="panel">
  <h2 class="panel-title">怎么生效</h2>
  <ol class="hint" style="margin:0;padding-left:18px;line-height:1.9">
    <li>填接口地址、模型名（需要时填 Key），保存；</li>
    <li>点「测试向量接口」确认连通（会返回向量维度）；</li>
    <li>点「重建向量索引」补齐历史内容——之后新增/修改内容保存时自动更新向量；</li>
    <li>站内搜索、REST <code>/v1/search</code>、MCP 搜索、AI 对话上下文自动走混合检索，无需改任何调用方。</li>
  </ol>
  <div class="hint">
    权限不变：语义召回只在当前账号/Key 可读的范围内打分，不会绕过库/组/列授权或条目白名单。
  </div>
</section>

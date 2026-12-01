<?php
/**
 * 外链视频展示片段（2.8.2）。
 *
 * 入参：$videos  由 videos_of_entry() / videos_renderable() 提供的行数组
 *       $canWrite 可选，为 true 时每条视频旁边给一个「移除」
 *       $back     可选，删除后回跳的地址
 *
 * 安全要点（改这个文件前先读）：
 *   1. iframe 的 src 只来自 $v['embed']，而那个值只由 video_embed_url() 按白名单
 *      模板拼出来。**绝不要**在模板里直接写 $v['url'] 到 src——那就成了开放代理，
 *      用户可以嵌内网地址或钓鱼页。
 *   2. 认不出平台的链接（embed 为空）只渲染成一个普通 <a>，加 rel="noopener noreferrer"。
 *      这类链接本身合法（用户就是想存个链接），但不能进 iframe。
 *   3. iframe 加 sandbox + referrerpolicy：player 只需要脚本、同源和弹窗，
 *      不必给它 top-navigation 权限。
 */
$videos = $videos ?? [];
$canWrite = $canWrite ?? false;
$back = $back ?? '';
if (!$videos) {
    return;
}
?>
<section class="panel video-panel">
  <h2 class="panel-title">视频 <span class="muted"><?= count($videos) ?> 个</span></h2>
  <div class="video-list">
    <?php foreach ($videos as $v):
        $embed = (string)($v['embed'] ?? '');
        $title = (string)($v['title'] ?? '');
        $pname = (string)($v['provider_name'] ?? '');
    ?>
      <figure class="video-item">
        <?php if ($embed !== ''): ?>
          <div class="video-frame">
            <iframe src="<?= e($embed) ?>" title="<?= e($title !== '' ? $title : ($pname !== '' ? $pname . ' 视频' : '外链视频')) ?>"
                    loading="lazy" allowfullscreen
                    sandbox="allow-scripts allow-same-origin allow-presentation allow-popups"
                    referrerpolicy="strict-origin-when-cross-origin"
                    frameborder="0" scrolling="no"></iframe>
          </div>
        <?php else: ?>
          <div class="video-plain">
            <span class="tag">外链</span>
            <span class="muted tiny">这个平台不支持内嵌，点下面的链接去看</span>
          </div>
        <?php endif; ?>
        <figcaption>
          <?php if ($title !== ''): ?><span class="video-title"><?= e($title) ?></span><?php endif; ?>
          <?php if ($pname !== ''): ?><span class="tiny muted"><?= e($pname) ?></span><?php endif; ?>
          <a class="link tiny" href="<?= e((string)$v['url']) ?>" target="_blank" rel="noopener noreferrer">打开原链接</a>
          <?php if ($canWrite): ?>
            <form method="post" action="<?= e(u('video_delete')) ?>" class="inline-form"
                  onsubmit="return confirm('从这条内容上移除这个视频？不会删除原平台的视频。')">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
              <?php if ($back !== ''): ?><input type="hidden" name="back" value="<?= e($back) ?>"><?php endif; ?>
              <button class="link danger tiny" type="submit">移除</button>
            </form>
          <?php endif; ?>
        </figcaption>
      </figure>
    <?php endforeach; ?>
  </div>
</section>
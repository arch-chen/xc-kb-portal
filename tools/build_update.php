<?php
declare(strict_types=1);

/**
 * 生成更新包（在开发机/本机跑，不是给服务器用的）：
 *
 *   php tools/build_update.php --version=1.1.0 --notes="修了什么"
 *   php tools/build_update.php --version=1.1.0 --from=1.0.0 --notes="..." --out=dist/update-1.1.0.zip
 *
 * --from 是「这份包要从哪个版本升上来」，只有 > from 的迁移文件会被打进去。
 * 不传就取 version.json 里的当前版本（此时源码树应该已经是新版本，所以建议显式传）。
 *
 * 产物结构（后台可直接上传）：
 *   update-1.1.0.zip
 *   ├── version.json
 *   ├── files/        app/ assets/ index.php api.php install.php .htaccess
 *   └── migrations/   可选，1.1.0.php 里 return function(PDO $pdo){...}
 *
 * 不会把 config.php、storage/、data/ 打进包，覆盖时也会跳过这些。
 */

if (PHP_SAPI !== 'cli') {
    exit("只能在命令行运行\n");
}

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([^=]+)=(.*)$/s', $a, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
$version = trim((string)($opts['version'] ?? ''));
if ($version === '' || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fwrite(STDERR, "用法：php tools/build_update.php --version=1.1.0 [--min=1.0.0] [--notes=\"说明\"]\n");
    exit(1);
}

$root = dirname(__DIR__);
$notes = (string)($opts['notes'] ?? '');
$min = (string)($opts['min'] ?? '');
$out = (string)($opts['out'] ?? ($root . '/dist/update-' . $version . '.zip'));

$cur = json_decode((string)@file_get_contents($root . '/version.json'), true) ?: [];
$from = (string)($opts['from'] ?? ($cur['version'] ?? '0.0.0'));
if ($min === '') {
    $min = $from !== '0.0.0' ? $from : (string)($cur['version'] ?? '1.0.0');
}

/*
 * 护栏：--from 不能等于或高于要发的版本。
 *
 * 踩过：version.json 里已经是 2.7.0，只想补个包就跑了
 *   php tools/build_update.php --version=2.7.0 --min=2.6.5
 * 忘了 --from，它默认取 version.json 的当前版本 = 2.7.0，于是「只打比 from 新的迁移」
 * 这个条件全部不成立 —— 包内 migrations 为 0 个，migrations/2.7.0.php（新建
 * system_keys 表）没进去。脚本还高高兴兴打印「从 2.7.0 升上来」，装到站上
 * 就是「侧栏有系统 Key 页、表不存在，一点就 500」。
 *
 * 升级包没有迁移文件几乎必然是错的，所以这里直接拒绝，不给「静默出一个
 * 缺迁移的包」留余地。真要出跨版本空壳包，显式传 --from=0.0.0 即可。
 */
if (version_compare($from, $version, '>=')) {
    fwrite(STDERR, "错误：--from（{$from}）必须低于 --version（{$version}）。\n"
        . "  --from 是「这份包要从哪个版本升上来」，默认取 version.json 当前版本。\n"
        . "  忘了传 --from 时它会等于新版本，导致包内一个迁移文件都没有。\n"
        . "  正确用法：php tools/build_update.php --version={$version} --from=<上一个发布版本>\n");
    exit(1);
}

// 要打进 files/ 的内容
// 注意：install.php 故意不打进去。升级包里带它会把用户已经删掉的安装向导又放回来，
// 白白多一个暴露面。安装向导只属于全量包（build_release.php）。
// updates.json 也故意不打进去：它记录了各更新包的 sha256，一旦进包就会改变包内容、
// 让清单里的 hash 自相矛盾。清单只放在 GitHub 仓库里，后台在线更新时实时拉取。
$include = ['app', 'assets', 'examples', 'index.php', 'api.php', 'mcp.php', 'openapi.php', 'llms.php', '.htaccess', 'tools',
    'README.md', 'DEPLOY.md', 'nginx.example.conf', 'LICENSE'];
$skipNames = ['config.php', 'config.sample.php', 'version.json'];
$skipDirs = ['storage', 'dist', 'data', '.git', '__MACOSX', '__pycache__'];

$zip = new ZipArchive();
if (!is_dir(dirname($out))) {
    @mkdir(dirname($out), 0775, true);
}
if (is_file($out)) {
    @unlink($out);
}
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "无法创建 $out\n");
    exit(1);
}

// 没显式传 --notes 时沿用 version.json 里的说明：以前会写空，升级完站点上就看不到更新内容了
$meta = [
    'name' => $cur['name'] ?? 'XC知识库系统',
    'version' => $version,
    'released' => (string)($cur['released'] ?? '') !== '' ? (string)$cur['released'] : date('Y-m-d'),
    'min_version' => $min,
    'notes' => $notes !== '' ? $notes : (string)($cur['notes'] ?? ''),
];
$zip->addFromString('version.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");

$count = 0;
$addPath = function (string $abs, string $relInZip) use ($zip, &$count, &$addPath, $skipNames, $skipDirs) {
    $base = basename($abs);
    if (in_array($base, $skipNames, true)) {
        return;
    }
    if (is_dir($abs)) {
        if (in_array($base, $skipDirs, true)) {
            return;
        }
        foreach (scandir($abs) ?: [] as $it) {
            if ($it === '.' || $it === '..') {
                continue;
            }
            $addPath($abs . '/' . $it, rtrim($relInZip, '/') . '/' . $it);
        }
        return;
    }
    if (!is_file($abs)) {
        return;
    }
    $zip->addFile($abs, 'files/' . ltrim($relInZip, '/'));
    $count++;
};

foreach ($include as $item) {
    $abs = $root . '/' . $item;
    if (file_exists($abs)) {
        $addPath($abs, $item);
    }
}

/*
 * 迁移文件：只打 `from < v <= version` 的。
 *
 * 上界 version 不能省。踩过（2026-12-02 做 2.8.2）：
 * `_test/t_rev270.php` 会拿**当前源码树**打一个 `--version=2.7.0 --from=2.6.5`
 * 的包，用来做「旧版本升级」的反向验证。源码树里此时已经有 `migrations/2.8.2.php`，
 * 而条件只写了 `> from`，于是 2.8.2 的迁移被打进了一个自称 2.7.0 的包。
 *
 * 后果比看起来严重：那个包升到站上会建出 api_key_groups / entry_videos 两张
 * 2.8.2 才有的表，而 `settings` 里只标了「2.7.0 已迁移」——下次真升到 2.8.2 时，
 * 迁移看到的是「这两张表已经存在」，一旦哪个站点在中间被手动改过，问题会被
 * 埋到很久以后才炸。而且它让 t_upgrade270 的「只多了一张表」断言变红，
 * 报错方向完全指错（看着像 2.7.0 多加表，实际是打包脚本越界）。
 *
 * 加个上界就干净了：包里的迁移永远不可能超过它自称的版本。
 */
$migDir = $root . '/migrations';
$migAdded = 0;
if (is_dir($migDir)) {
    foreach (glob($migDir . '/*.php') ?: [] as $mig) {
        $v = basename($mig, '.php');
        if (version_compare($v, $from, '>') && version_compare($v, $version, '<=')) {
            $zip->addFile($mig, 'migrations/' . basename($mig));
            $migAdded++;
        }
    }
}
/*
 * 兜底：本版本自己的迁移文件存在，却一个迁移都没打进包。
 * 上面的 --from 护栏已能拦住最常见的那种（忘了传 --from）。
 * 这里再按「包内必须含本版本迁移」直查一次，防的是另一类：--from 传了个
 * 高于本版本的值、或 migrations 文件名与版本号对不上导致 version_compare
 * 判断异常。迁移是升级包的核心，缺了它新表就建不出来，宁可报错不出包。
 */
if (is_file($migDir . '/' . $version . '.php') && $migAdded === 0) {
    fwrite(STDERR, "错误：migrations/{$version}.php 存在，但没被打进包（--from={$from}）。\n"
        . "  发版必须带上本版本的迁移，否则新表/新数据不会建出来。\n");
    exit(1);
}

/*
 * 删除清单（delete.txt）
 *
 * 覆盖式升级只会写/覆盖，不会删。废弃的视图或脚本会一直留在服务器上——
 * 2.6.0 就碰到这个：login.php / register.php / login-bg.js 被 auth.php / auth-bg.js
 * 取代，但老站升级后这些文件还在，直链还能打开一个孤立的旧登录页。
 *
 * 用法：--delete=app/views/login.php,app/views/register.php,assets/login-bg.js
 * 服务端在 app/upgrade.php 里逐条 unlink，路径校验与受保护目录（config.php /
 * storage/ / data/）判断跟写入完全一致，清单里写 ../ 也删不到东西。
 */
$delRaw = trim((string)($opts['delete'] ?? ''));
$delList = [];
if ($delRaw !== '') {
    foreach (preg_split('/[,\r\n]+/', $delRaw) ?: [] as $d) {
        $d = trim(str_replace('\\', '/', $d));
        if ($d !== '' && !str_starts_with($d, '#') && !str_starts_with($d, '/') && !str_contains($d, '..')) {
            $delList[] = $d;
        }
    }
}
if ($delList) {
    $txt = "# 升级时删除的站点相对路径（每行一个）。由 tools/build_update.php --delete= 生成。\n"
        . "# 服务端会做路径校验并跳过 config.php / storage/ / data/。\n"
        . implode("\n", $delList) . "\n";
    $zip->addFromString('delete.txt', $txt);
}

$zip->close();

printf("已生成 %s\n  版本 %s（要求 ≥%s，从 %s 升上来）\n  打包 %d 个文件\n  大小 %.1f KB\n",
    $out, $version, $min, $from, $count, filesize($out) / 1024);
if ($delList) {
    printf("  删除清单 %d 项：%s\n", count($delList), implode(', ', $delList));
}
echo "后台 → 系统与升级 → 上传这个 zip 即可。\n";

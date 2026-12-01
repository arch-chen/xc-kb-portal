<?php
declare(strict_types=1);

/**
 * 文档预览（2.8.0）：把各种格式的附件转成能在页面里直接看的 HTML。
 *
 * 为什么自己解析，而不是调 LibreOffice / unoconv：
 *   1. 这是要发布到用户服务器的产品，不能假设对方装了 office 套件；
 *   2. exec()/shell_exec() 在多数虚拟主机上被 disable_functions 关掉；
 *   3. 让用户上传的文件进外部转换器，是很典型的一类 RCE 面。
 * 所以 docx / xlsx / pptx 这类 OOXML 一律用 PHP 的 ZipArchive + SimpleXML
 * 直接读里面的 XML，自己拼 HTML。好处是零依赖、可审计；代价是只能渲染
 * 「文字与表格」这一层，复杂排版（艺术字、SmartArt、图表）会降级成纯文本。
 *
 * 安全铁律：这些 XML 来自**用户上传的文件**，一律当不可信输入。
 *   - 所有文本走 e() 转义，绝不把原文写进 HTML；
 *   - 不用 DOMDocument::loadXML 的 LIBXML_NOENT（会展开实体 → XXE / 十亿笑脸）；
 *   - 解压前先查 zip 条目数与解压后总大小，挡住 zip bomb；
 *   - 只读白名单内的内部路径，`../` 一律拒绝。
 */

/** 预览类型：决定用哪种渲染方式 */
function preview_kind(string $ext): string
{
    $ext = strtolower($ext);
    return match (true) {
        in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'svg'], true) => 'image',
        $ext === 'pdf' => 'pdf',
        in_array($ext, ['mp4', 'webm', 'ogv', 'mov'], true) => 'video',
        in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'flac'], true) => 'audio',
        $ext === 'docx' => 'docx',
        $ext === 'xlsx' => 'xlsx',
        $ext === 'pptx' => 'pptx',
        in_array($ext, preview_text_ext(), true) => 'text',
        default => 'none',
    };
}

/**
 * 能当纯文本读的扩展名。
 *
 * = 上传白名单里本身就是文本的（txt/md/csv/json/…）
 * + 只允许预览不允许上传的源码类（php/js/py/…，见 file_preview_only_ext()）。
 *
 * 后者存在的原因：管理员可能从别的渠道（系统 Key、FTP）把源码放进 storage，
 * 或者以后放开「只读挂载」；渲染器要能处理，但上传入口不放行。
 */
function preview_text_ext(): array
{
    $plain = [
        'txt', 'md', 'markdown', 'csv', 'tsv', 'log', 'ini', 'conf', 'cfg', 'env',
        'json', 'xml', 'yml', 'yaml', 'toml', 'sql', 'rtf',
    ];
    $code = function_exists('file_preview_only_ext') ? file_preview_only_ext() : [];
    return array_values(array_unique(array_merge($plain, $code)));
}

/** 预览是否「开箱可用」：没有可用渲染器的格式给用户一句人话，而不是空白页 */
function preview_supported(string $ext): bool
{
    return preview_kind($ext) !== 'none';
}

/**
 * 文本类预览。大文件只读前面一段——预览页把 200MB 的日志整个塞进 DOM 会卡死浏览器，
 * 而用户真正想看的通常是开头（或搜索定位），给个截断提示比转圈强。
 */
function preview_text(string $path, int $maxBytes = 524288): array
{
    $size = (int)@filesize($path);
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return ['ok' => false, 'error' => '读不到文件'];
    }
    $raw = (string)fread($fh, min($size > 0 ? $size : $maxBytes, $maxBytes));
    fclose($fh);

    // 编码判定：不是 UTF-8 就按 GB18030 试一次（国内 csv/txt 大量是 GBK）。
    // mb_check_encoding 对二进制也会返回 true，所以额外看有没有 NUL——有就是二进制，
    // 别当文本渲染。
    $binary = str_contains($raw, "\0");
    if ($binary) {
        return ['ok' => false, 'error' => '这个文件是二进制内容，无法按文本预览，请下载后查看'];
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $conv = @mb_convert_encoding($raw, 'UTF-8', 'GB18030');
        if (is_string($conv) && $conv !== '') {
            $raw = $conv;
        }
    }
    // 去掉 UTF-8 BOM，否则会在代码块最前面显示一个不可见字符
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);

    return [
        'ok' => true,
        'text' => $raw,
        'truncated' => $size > $maxBytes,
        'size' => $size,
        'lines' => substr_count($raw, "\n") + 1,
    ];
}

/* ==================== OOXML 公共 ==================== */

/**
 * 安全打开一个 zip。返回 ZipArchive 或抛异常。
 *
 * zip bomb 防护：条目数与声明解压总量都设上限。这两个数字是压缩包里自带的，
 * 可以伪造，所以真正解压时还要靠「只读需要的条目 + 单条目大小上限」再兜一层。
 */
function preview_zip_open(string $path, int $maxEntries = 5000, int $maxTotal = 209715200): ZipArchive
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        throw new RuntimeException('文件已损坏或不是有效的 Office 文档（无法解压）');
    }
    if ($z->numFiles > $maxEntries) {
        $z->close();
        throw new RuntimeException('文档内部条目过多（' . $z->numFiles . ' 个），为安全起见不预览');
    }
    $total = 0;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $st = $z->statIndex($i);
        if ($st === false) {
            continue;
        }
        $total += (int)$st['size'];
        if ($total > $maxTotal) {
            $z->close();
            throw new RuntimeException('文档解压后超过 200MB，为安全起见不预览');
        }
        // 路径穿越：正常 OOXML 不会有，出现了说明是构造过的
        $name = str_replace('\\', '/', (string)$st['name']);
        if (str_contains($name, '../') || str_starts_with($name, '/')) {
            $z->close();
            throw new RuntimeException('文档内部路径异常，已拒绝预览');
        }
    }
    return $z;
}

/**
 * 从 zip 里读一个 XML，返回 SimpleXMLElement 或 null。
 *
 * 关掉实体展开（LIBXML_NOENT 绝对不加）、关掉网络加载——这是防 XXE 的关键。
 * 用 LIBXML_NONET 阻断外部实体抓取，用 LIBXML_NOERROR 静默错误（坏 XML 走 null 分支）。
 */
function preview_xml(ZipArchive $z, string $entry): ?SimpleXMLElement
{
    if ($z->locateName($entry) === false) {
        return null;
    }
    $raw = $z->getFromName($entry);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $x === false ? null : $x;
}

/**
 * 把 OOXML 里 `<w:p>` 这类段落节点渲染成 HTML。
 *
 * 只保留「粗体 / 斜体 / 下划线 / 超链接 / 换行」这几样在纯文本层能表达的样式。
 * 颜色、字号、字体一律丢掉——PDF 之外没人指望预览能 100% 还原，而保留颜色
 * 反而会撞上站点暗色主题（白底黑字在暗色下很难看）。
 */
function preview_ooxml_paragraph(?SimpleXMLElement $p, string $nsP, string $nsR = ''): string
{
    if ($p === null) {
        return '';
    }
    $html = '';
    $children = $p->children($nsP);
    if ($children === null) {
        return '';
    }
    foreach ($children as $node) {
        $name = $node->getName();
        if ($name === 'r') {
            $html .= preview_ooxml_run($node, $nsP, $nsR);
        } elseif ($name === 'hyperlink') {
            // 超链接：Word 里文字在 w:hyperlink 下，链接地址在 rels 里。
            // 预览不解析 rels（要做也能做，但打不开外链的场景更多），
            // 只渲染文字、丢掉跳转，避免点一下就离开知识库。
            foreach ($node->children($nsP) as $c) {
                if ($c->getName() === 'r') {
                    $html .= preview_ooxml_run($c, $nsP, $nsR);
                }
            }
        } elseif ($name === 'br' || $name === 'cr') {
            $html .= "<br>\n";
        } elseif ($name === 'tab') {
            $html .= '&nbsp;&nbsp;&nbsp;&nbsp;';
        }
    }
    return $html;
}

/** 渲染一个 run（一段同样式文字） */
function preview_ooxml_run(?SimpleXMLElement $r, string $nsP, string $nsR): string
{
    if ($r === null) {
        return '';
    }
    $text = '';
    $children = $r->children($nsP);
    if ($children === null) {
        return '';
    }
    foreach ($children as $c) {
        $n = $c->getName();
        if ($n === 't') {
            $text .= (string)$c;
        } elseif ($n === 'br' || $n === 'cr') {
            $text .= "\n";
        } elseif ($n === 'tab') {
            $text .= "\t";
        }
    }
    if ($text === '') {
        return '';
    }
    // 先转义再贴标签：顺序不能反，否则会把标签也转义掉
    $out = e($text);
    $out = str_replace("\n", "<br>\n", $out);
    $out = str_replace("\t", '&nbsp;&nbsp;&nbsp;&nbsp;', $out);

    $rPr = $r->children($nsP)->rPr ?? null;
    if ($rPr !== null) {
        $bold = false;
        $italic = false;
        $under = false;
        foreach ($rPr->children($nsP) as $pr) {
            $pn = $pr->getName();
            // w:b 带 w:val="0" 表示「显式关闭粗体」，不能只看标签存在
            $val = preview_attr($pr, 'val', $nsP);
            $on = !in_array(strtolower($val), ['0', 'false', 'off', 'none'], true);
            if ($pn === 'b') {
                $bold = $on;
            } elseif ($pn === 'i') {
                $italic = $on;
            } elseif ($pn === 'u') {
                $under = $on && $val !== 'none';
            }
        }
        if ($bold) {
            $out = '<strong>' . $out . '</strong>';
        }
        if ($italic) {
            $out = '<em>' . $out . '</em>';
        }
        if ($under) {
            $out = '<u>' . $out . '</u>';
        }
    }
    return $out;
}

/* ==================== Word（.docx） ==================== */

/**
 * docx → HTML。
 *
 * 结构：word/document.xml 里 <w:body> 下是 w:p（段落）与 w:tbl（表格）。
 * 样式（标题层级）在 word/styles.xml，段落通过 w:pStyle 引用样式 id。
 * 这里只认「Heading1..6 / 标题1..6」这类明显的标题样式，其余一律当正文——
 * 猜样式容易把普通段落变成大标题，看着比不还原更糟。
 */
function preview_docx(string $path): array
{
    $z = preview_zip_open($path);
    try {
        $doc = preview_xml($z, 'word/document.xml');
        if ($doc === null) {
            throw new RuntimeException('这不是有效的 Word 文档（缺少 word/document.xml）');
        }
        $nsW = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $body = $doc->children($nsW)->body ?? null;
        if ($body === null) {
            throw new RuntimeException('Word 文档结构异常（没有 body）');
        }

        // 样式 id → 标题级别。styles.xml 可能没有，那就全当正文
        $headingStyles = preview_docx_heading_styles($z, $nsW);

        $html = [];
        $word = 0;
        foreach ($body->children($nsW) as $node) {
            $name = $node->getName();
            if ($name === 'p') {
                $level = 0;
                if (isset($node->pPr)) {
                    $sid = preview_attr($node->pPr->children($nsW)->pStyle, 'val', $nsW);
                    if ($sid !== '' && isset($headingStyles[$sid])) {
                        $level = $headingStyles[$sid];
                    }
                }
                $inner = preview_ooxml_paragraph($node, $nsW);
                $plain = trim(strip_tags($inner));
                if ($plain === '') {
                    // 空段落：文档里常用来留白。连续空行压成一个，避免预览出现大片空白
                    if ($html !== [] && end($html) !== '<div class="docx-gap"></div>') {
                        $html[] = '<div class="docx-gap"></div>';
                    }
                    continue;
                }
                $word += mb_strlen($plain, 'UTF-8');
                if ($level > 0 && $level <= 6) {
                    $html[] = '<h' . $level . ' class="docx-h">' . $inner . '</h' . $level . '>';
                } else {
                    $html[] = '<p>' . $inner . '</p>';
                }
            } elseif ($name === 'tbl') {
                $html[] = preview_docx_table($node, $nsW);
            }
        }
        if ($word === 0) {
            throw new RuntimeException('这个 Word 文档里没有可提取的文字（可能整篇是图片或文本框）');
        }
        return ['ok' => true, 'html' => implode("\n", $html), 'words' => $word];
    } finally {
        $z->close();
    }
}

/** 从 styles.xml 里找出「标题样式 → 级别」。认 styleId 与 name 两种写法 */
function preview_docx_heading_styles(ZipArchive $z, string $nsW): array
{
    $styles = preview_xml($z, 'word/styles.xml');
    if ($styles === null) {
        return [];
    }
    $map = [];
    $root = $styles->children($nsW);
    foreach ($root->style ?? [] as $st) {
        $sid = preview_attr($st, 'styleId', $nsW);
        if ($sid === '') {
            continue;
        }
        $name = '';
        if (isset($st->name)) {
            $name = preview_attr($st->name, 'val', $nsW);
        }
        $probe = strtolower($sid . ' ' . $name);
        // 英文 Heading1 / heading 1，中文「标题 1」
        if (preg_match('/heading\s*([1-6])/i', $probe, $m)
            || preg_match('/标题\s*([1-6])/u', $probe, $m)
            || preg_match('/^h([1-6])$/', $probe, $m)) {
            $map[$sid] = (int)$m[1];
        }
    }
    return $map;
}

/** docx 表格：第一行当表头 */
function preview_docx_table(SimpleXMLElement $tbl, string $nsW): string
{
    $rows = [];
    foreach ($tbl->children($nsW) as $tr) {
        if ($tr->getName() !== 'tr') {
            continue;
        }
        $cells = [];
        foreach ($tr->children($nsW) as $tc) {
            if ($tc->getName() !== 'tc') {
                continue;
            }
            $parts = [];
            foreach ($tc->children($nsW) as $p) {
                if ($p->getName() === 'p') {
                    $parts[] = preview_ooxml_paragraph($p, $nsW);
                }
            }
            $cells[] = implode('<br>', array_filter($parts, fn($x) => trim(strip_tags($x)) !== ''));
        }
        if ($cells !== []) {
            $rows[] = $cells;
        }
    }
    if ($rows === []) {
        return '';
    }
    $out = ['<div class="docx-table-wrap"><table class="docx-table">'];
    foreach ($rows as $i => $cells) {
        $tag = $i === 0 ? 'th' : 'td';
        $out[] = '<tr>';
        foreach ($cells as $c) {
            $out[] = '<' . $tag . '>' . ($c === '' ? '&nbsp;' : $c) . '</' . $tag . '>';
        }
        $out[] = '</tr>';
    }
    $out[] = '</table></div>';
    return implode('', $out);
}

/* ==================== Excel（.xlsx） ==================== */

/**
 * 安全读 SimpleXML 节点的属性。
 *
 * 这个函数存在的唯一原因是 SimpleXML 一个极隐蔽的坑：属性到底"挂在"哪个
 * 命名空间上，取决于节点是怎么拿到的，而且**两种情形都可能出现**：
 *
 *   - 经 `->children($ns)` 遍历得到的节点（docx 的 styles/w:pPr）：
 *     无前缀属性被解析进 $ns → 必须 `attributes($ns)`，用 `attributes()` 拿空。
 *   - 经隐式链条得到的节点（xlsx 的 `->sheetData->row->children($ns)`）：
 *     属性留在无命名空间 → 必须 `attributes()`，用 `attributes($ns)` 拿空。
 *
 * 两种都不会报错、不会警告，只是静默返回空串。踩过的后果：
 * xlsx 的 `t="s"` 读不到 → 整个表格显示 0/1/2 索引而不是文字；
 * docx 的 `w:pStyle` 读不到 → 标题全退化成正文。
 *
 * 所以这里不做"猜"，两种都试一遍，谁有值用谁。
 */
function preview_attr(?SimpleXMLElement $node, string $name, string $ns = ''): string
{
    if ($node === null) {
        return '';
    }
    // 先按传入的命名空间取（docx 那条路径靠这个）
    if ($ns !== '') {
        $a = $node->attributes($ns);
        if ($a !== null && isset($a[$name])) {
            return (string)$a[$name];
        }
    }
    // 再退回无命名空间（xlsx 那条路径靠这个）
    $a = $node->attributes();
    if ($a !== null && isset($a[$name])) {
        return (string)$a[$name];
    }
    return '';
}

/**
 * xlsx → HTML 表格。
 *
 * 关键点：单元格的值和「显示文本」不是一回事。
 *   - sharedStrings.xml 存的是所有字符串（单元格里只放索引）；
 *   - 数字/日期是原始序列号，要按样式里的 numFmt 转（日期 45000 → 2023-03-15）。
 * 只做「共享字符串 + 日期转换 + 保留原始数字」，公式只显示缓存值（不算公式）。
 * 工作表超过上限时截断并提示，不把 10 万行塞进 DOM。
 */
function preview_xlsx(string $path, int $maxRows = 2000, int $maxCols = 60): array
{
    $z = preview_zip_open($path);
    try {
        $nsS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $nsR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

        // 1) 共享字符串
        $shared = [];
        $ss = preview_xml($z, 'xl/sharedStrings.xml');
        if ($ss !== null) {
            foreach ($ss->children($nsS)->si ?? [] as $si) {
                $shared[] = preview_xlsx_rich_text($si, $nsS);
            }
        }

        // 2) 工作簿 → 工作表列表（名字与顺序）
        $wb = preview_xml($z, 'xl/workbook.xml');
        $sheetNames = [];
        $relMap = [];
        $rels = preview_xml($z, 'xl/_rels/workbook.xml.rels');
        if ($rels !== null) {
            foreach ($rels->Relationship ?? [] as $rel) {
                $relMap[preview_attr($rel, 'Id')] = preview_attr($rel, 'Target');
            }
        }
        if ($wb !== null) {
            foreach ($wb->children($nsS)->sheets->sheet ?? [] as $sh) {
                $rid = preview_attr($sh->attributes($nsR), 'id');
                $target = $relMap[$rid] ?? '';
                if ($target === '') {
                    continue;
                }
                $target = ltrim(str_replace('\\', '/', $target), '/');
                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }
                $sheetNames[] = ['name' => preview_attr($sh, 'name', $nsS), 'path' => $target];
            }
        }
        if ($sheetNames === []) {
            // 兜底：没 rels 就按文件顺序扫
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = (string)$z->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) {
                    $sheetNames[] = ['name' => 'Sheet' . count($sheetNames) + 1, 'path' => $n];
                }
            }
        }
        if ($sheetNames === []) {
            throw new RuntimeException('这个 Excel 文件里没有工作表');
        }

        // 3) 逐个渲染（最多 5 个表，再多说明是数据仓库不是给人看的文档）
        $tabs = [];
        $totalRows = 0;
        $truncated = false;
        foreach (array_slice($sheetNames, 0, 5) as $sheet) {
            $ws = preview_xml($z, $sheet['path']);
            if ($ws === null) {
                continue;
            }
            $rows = [];
            foreach ($ws->children($nsS)->sheetData->row ?? [] as $row) {
                if (count($rows) >= $maxRows) {
                    $truncated = true;
                    break;
                }
                $cells = [];
                $colIdx = 0;
                foreach ($row->children($nsS) as $c) {
                    if ($c->getName() !== 'c') {
                        continue;
                    }
                    // 按 r="B3" 定位列，否则空单元格会错位
                    $ref = preview_attr($c, 'r', $nsS);
                    if ($ref !== '' && preg_match('/^([A-Z]+)/', $ref, $m)) {
                        $colIdx = preview_xlsx_col_index($m[1]);
                    }
                    if ($colIdx >= $maxCols) {
                        $truncated = true;
                        break;
                    }
                    $type = preview_attr($c, 't', $nsS);
                    $val = '';
                    if ($type === 's') {
                        $idx = (int)($c->v ?? -1);
                        $val = $shared[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $val = preview_xlsx_rich_text($c->is ?? null, $nsS);
                    } elseif ($type === 'b') {
                        $val = ((string)($c->v ?? '')) === '1' ? 'TRUE' : 'FALSE';
                    } elseif ($type === 'e') {
                        $val = (string)($c->v ?? '');
                    } else {
                        $raw = (string)($c->v ?? '');
                        $val = $raw === '' ? '' : preview_xlsx_number($raw, (int)preview_attr($c, 's', $nsS));
                    }
                    while (count($cells) < $colIdx) {
                        $cells[] = '';
                    }
                    $cells[$colIdx] = $val;
                    $colIdx++;
                }
                $totalRows++;
                $rows[] = $cells;
            }
            $tabs[] = ['name' => $sheet['name'], 'rows' => $rows];
        }

        // 4) 拼 HTML
        $html = [];
        foreach ($tabs as $tab) {
            if (count($tabs) > 1) {
                $html[] = '<h3 class="xlsx-sheet">' . e($tab['name']) . '</h3>';
            }
            if ($tab['rows'] === []) {
                $html[] = '<p class="muted">（空工作表）</p>';
                continue;
            }
            $html[] = '<div class="docx-table-wrap"><table class="docx-table xlsx-table">';
            foreach ($tab['rows'] as $i => $cells) {
                $tag = $i === 0 ? 'th' : 'td';
                $html[] = '<tr>';
                // 列数对齐：不同行长度不一，用第一行当基准补空
                $width = max(array_map('count', $tab['rows']));
                for ($ci = 0; $ci < $width; $ci++) {
                    $c = (string)($cells[$ci] ?? '');
                    $html[] = '<' . $tag . '>' . ($c === '' ? '&nbsp;' : e($c)) . '</' . $tag . '>';
                }
                $html[] = '</tr>';
            }
            $html[] = '</table></div>';
        }

        if ($totalRows === 0) {
            throw new RuntimeException('这个 Excel 文件里没有数据');
        }
        return [
            'ok' => true,
            'html' => implode("\n", $html),
            'rows' => $totalRows,
            'truncated' => $truncated,
        ];
    } finally {
        $z->close();
    }
}

/** 富文本节点（共享字符串 / inlineStr）：把多个 run 的文字拼起来 */
function preview_xlsx_rich_text(?SimpleXMLElement $si, string $nsS): string
{
    if ($si === null) {
        return '';
    }
    $text = '';
    foreach ($si->children($nsS) as $c) {
        $n = $c->getName();
        if ($n === 't') {
            $text .= (string)$c;
        } elseif ($n === 'r') {
            // 富文本 run：内部还有 t
            foreach ($c->children($nsS) as $t) {
                if ($t->getName() === 't') {
                    $text .= (string)$t;
                }
            }
        }
    }
    return $text;
}

/** 列字母 → 0 基索引（A=0, Z=25, AA=26） */
function preview_xlsx_col_index(string $letters): int
{
    $n = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $n = $n * 26 + (ord($letters[$i]) - 64);
    }
    return max(0, $n - 1);
}

/**
 * 数值单元格：日期序列号转成日期，其余原样（去掉浮点尾巴）。
 * 判断只看「像不像日期」：45000~60000 这个区间是 2023~2064 年，
 * 超过就按普通数字显示，避免把编号 12345 也当成 1933 年。
 */
function preview_xlsx_number(string $raw, int $styleIdx): string
{
    if (!is_numeric($raw)) {
        return $raw;
    }
    $num = (float)$raw;
    if (is_finite($num) && $num >= 45000 && $num < 60000 && floor($num) === $num) {
        // Excel 纪元是 1899-12-30（含著名的 1900 闰年 bug）
        $ts = (int)(($num - 25569) * 86400);
        $d = gmdate('Y-m-d', $ts);
        if ($d !== '1970-01-01') {
            return $d;
        }
    }
    if (floor($num) === $num && abs($num) < 1e15) {
        return (string)(int)$num;
    }
    return rtrim(rtrim(sprintf('%.10F', $num), '0'), '.');
}

/* ==================== PowerPoint（.pptx） ==================== */

/**
 * pptx → 每页一张卡片的 HTML。
 *
 * 幻灯片顺序不能按文件名排（ppt/slides/slide1.xml 不一定第一页），
 * 要按 ppt/presentation.xml 里 sldIdLst 的顺序 + rels 映射。
 * 每页里的文字在 <a:p>（段落）→ <a:r>（run）→ <a:t>（文本）。
 */
function preview_pptx(string $path, int $maxSlides = 100): array
{
    $z = preview_zip_open($path);
    try {
        $nsA = 'http://schemas.openxmlformats.org/drawingml/2006/main';
        $nsR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $nsP = 'http://schemas.openxmlformats.org/presentationml/2006/main';

        $relMap = [];
        $rels = preview_xml($z, 'ppt/_rels/presentation.xml.rels');
        if ($rels !== null) {
            foreach ($rels->Relationship ?? [] as $rel) {
                $relMap[preview_attr($rel, 'Id')] = preview_attr($rel, 'Target');
            }
        }

        $slides = [];
        $pres = preview_xml($z, 'ppt/presentation.xml');
        if ($pres !== null) {
            $list = $pres->children($nsP)->sldIdLst ?? null;
            if ($list !== null) {
                foreach ($list->children($nsP) as $sld) {
                    if ($sld->getName() !== 'sldId') {
                        continue;
                    }
                    $rid = preview_attr($sld->attributes($nsR), 'id');
                    $target = $relMap[$rid] ?? '';
                    if ($target === '') {
                        continue;
                    }
                    $target = ltrim(str_replace('\\', '/', $target), '/');
                    if (!str_starts_with($target, 'ppt/')) {
                        $target = 'ppt/' . $target;
                    }
                    $slides[] = $target;
                }
            }
        }
        if ($slides === []) {
            for ($i = 0; $i < $z->numFiles; $i++) {
                $n = (string)$z->getNameIndex($i);
                if (preg_match('#^ppt/slides/slide\d+\.xml$#', $n)) {
                    $slides[] = $n;
                }
            }
            sort($slides, SORT_NATURAL);
        }
        if ($slides === []) {
            throw new RuntimeException('这个 PPT 文件里没有幻灯片');
        }

        $truncated = count($slides) > $maxSlides;
        $html = [];
        $n = 0;
        foreach (array_slice($slides, 0, $maxSlides) as $sp) {
            $n++;
            $xml = preview_xml($z, $sp);
            if ($xml === null) {
                continue;
            }
            $paras = [];
            // 递归找所有 a:p（可能在 group / 表格里，层级不定）
            foreach ($xml->xpath('//a:p') ?: [] as $p) {
                $text = '';
                foreach ($p->children($nsA) as $c) {
                    $cn = $c->getName();
                    if ($cn === 'r') {
                        foreach ($c->children($nsA) as $t) {
                            if ($t->getName() === 't') {
                                $text .= (string)$t;
                            }
                        }
                    } elseif ($cn === 'br') {
                        $text .= "\n";
                    }
                }
                $text = trim($text);
                if ($text !== '') {
                    $paras[] = $text;
                }
            }
            // 标题：第一段当标题（PowerPoint 的占位符顺序通常就是标题在前）
            $title = $paras[0] ?? '';
            $body = array_slice($paras, 1);
            $html[] = '<section class="pptx-slide">'
                . '<div class="pptx-num">第 ' . $n . ' 页</div>'
                . ($title !== '' ? '<h3 class="pptx-title">' . e($title) . '</h3>' : '')
                . ($body === []
                    ? '<p class="muted">（本页没有文字，可能是图片或图表）</p>'
                    : '<ul class="pptx-body">' . implode('', array_map(fn($t) => '<li>' . e($t) . '</li>', $body)) . '</ul>')
                . '</section>';
        }
        if ($html === []) {
            throw new RuntimeException('这个 PPT 里没有可提取的文字（可能全是图片）');
        }
        return ['ok' => true, 'html' => implode("\n", $html), 'slides' => $n, 'truncated' => $truncated];
    } finally {
        $z->close();
    }
}

/**
 * 统一入口：按扩展名渲染，返回 ['ok'=>bool, 'html'=>string, ...]。
 * 任何异常都收敛成一句人话，绝不让调用方看到堆栈——预览失败是最常见的事
 * （文件坏了、格式不对），不该变成 500 页面。
 */
function preview_render(string $path, string $ext): array
{
    $ext = strtolower($ext);
    try {
        return match ($ext) {
            'docx' => preview_docx($path),
            'xlsx' => preview_xlsx($path),
            'pptx' => preview_pptx($path),
            default => ['ok' => false, 'error' => '这个格式没有内置渲染器'],
        };
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

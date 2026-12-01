<?php
declare(strict_types=1);

/**
 * 存储驱动层。
 *
 * 一个平台 = storage_providers 一行；驱动只负责「把这段字节放到那边 / 取回来 / 删掉」，
 * 不掺业务逻辑。多副本、灾备同步、权限都在 app/files.php 里。
 *
 * 约束：零依赖。5 个云平台的签名全部手写，不用 SDK。
 */

abstract class StorageDriver
{
    protected array $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /** 上传本地文件到 $key */
    abstract public function put(string $key, string $file, string $mime): void;

    /** 下载 $key 到本地 $dest（失败抛异常） */
    abstract public function fetch(string $key, string $dest): void;

    /** 删除 $key（不存在也算成功） */
    abstract public function drop(string $key): void;

    /** 连通性测试：成功返回一句人话，失败抛异常 */
    abstract public function probe(): string;

    /** 驱动显示名 */
    abstract public function label(): string;

    /** 驱动标识，与 storage_providers.driver 一致（StorageR2 -> r2） */
    public function driverName(): string
    {
        $c = static::class;
        return strtolower(str_starts_with($c, 'Storage') ? substr($c, 7) : $c);
    }

    /**
     * 服务端复制：让本平台自己去源桶把对象搬到自己的 bucket 里，数据不经过本站磁盘。
     *
     * $src = ['driver'=>string, 'bucket'=>string, 'key'=>string, 'config'=>array]
     *
     * 返回 true = 已复制成功；false = 本平台/本场景不支持（调用方自动退化为本地中转）。
     * 只有「同厂商 + 同账号」才可能成功，跨厂商没有任何互认的 copy 协议。
     */
    public function copyFrom(array $src, string $key): bool
    {
        return false;
    }

    protected function opt(string $k, string $d = ''): string
    {
        $v = $this->cfg[$k] ?? $d;
        return is_scalar($v) ? trim((string)$v) : $d;
    }

    protected function need(string $k, string $label): string
    {
        $v = $this->opt($k);
        if ($v === '') {
            throw new RuntimeException('缺少配置项：' . $label);
        }
        return $v;
    }

    /**
     * 通用 HTTP 请求（curl）。
     * $body 为 null 表示无请求体；返回 ['code'=>int, 'body'=>string]。
     * 大文件走内存，所以上传上限要卡在 settings 的 file_max_mb 上，默认 20MB。
     */
    protected function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'kb-portal/1.7 (+php)',
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if (defined('CURLOPT_PROTOCOLS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS | CURLPROTO_HTTP;
        }
        curl_setopt_array($ch, $opts);

        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            $hint = '';
            if (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false
                || stripos($err, 'cacert') !== false || stripos($err, 'CA') !== false) {
                // 国内不少 Windows/宝塔环境 PHP 没配 CA 根证书，云存储会全部卡在这一句。
                // 这里只给可操作提示，不自动关闭证书校验（上传涉及密钥，不能静默降级）。
                $hint = '。这通常表示服务器 PHP 缺少 CA 根证书：请在 php.ini 配置 '
                    . 'curl.cainfo / openssl.cafile 指向 cacert.pem（或让主机商修复），'
                    . '不要直接关闭 TLS 校验';
            }
            throw new RuntimeException('网络请求失败：' . ($err !== '' ? $err : '未知错误') . $hint);
        }
        return ['code' => $code, 'body' => (string)$resp];
    }

    /** 统一把非 2xx 转成异常，消息带上响应体前 200 字（云端报错通常就在里面） */
    protected function expect(array $res, string $what): string
    {
        if ($res['code'] >= 200 && $res['code'] < 300) {
            return $res['body'];
        }
        $msg = trim(preg_replace('/\s+/u', ' ', mb_substr($res['body'], 0, 200)) ?? '');
        throw new RuntimeException($what . '失败（HTTP ' . $res['code'] . '）' . ($msg !== '' ? '：' . $msg : ''));
    }
}

/** 支持的驱动清单（后台下拉框直接用这个） */
function storage_driver_labels(): array
{
    return [
        'local' => '本地磁盘',
        'oss'   => '阿里云 OSS',
        'cos'   => '腾讯云 COS',
        'qiniu' => '七牛云',
        'upyun' => '又拍云',
        'r2'    => 'Cloudflare R2（S3 兼容）',
    ];
}

/** 各驱动需要的配置字段（后台表单按这个渲染，密钥类字段加密存） */
function storage_driver_fields(string $driver): array
{
    $map = [
        'local' => [
            'root' => ['本地目录', '相对站点根目录，默认 storage/uploads', 'storage/uploads', false],
        ],
        'oss' => [
            'endpoint' => ['Endpoint', '如 oss-cn-hangzhou.aliyuncs.com（不带 bucket）', 'oss-cn-hangzhou.aliyuncs.com', false],
            'bucket'   => ['Bucket', '存储桶名', '', false],
            'ak'       => ['AccessKey ID', '', '', false],
            'sk'       => ['AccessKey Secret', '加密保存，页面不回显', '', true],
            'domain'   => ['自定义域名（可选）', '如 cdn.example.com，填了下载走它', '', false],
        ],
        'cos' => [
            'region' => ['Region', '如 ap-guangzhou', 'ap-guangzhou', false],
            'bucket' => ['Bucket', '形如 kb-1250000000（带 APPID）', '', false],
            'ak'     => ['SecretId', '', '', false],
            'sk'     => ['SecretKey', '加密保存', '', true],
            'domain' => ['自定义域名（可选）', '', '', false],
        ],
        'qiniu' => [
            'bucket' => ['Bucket', '七牛控制台里的空间名（不是这里的显示名称）', '', false],
            'ak'     => ['AccessKey', '密钥管理里的 AK', '', false],
            'sk'     => ['SecretKey', '加密保存，编辑时留空表示不修改', '', true],
            'domain' => ['绑定域名', '只填域名，如 img.example.com；不要带 https:// 和路径', '', false],
            'host'   => ['上传加速域名（可选）', '留空用默认 up.qiniup.com；华东可填 up-z0.qiniup.com，不要带 https://', 'up.qiniup.com', false],
        ],
        'upyun' => [
            'bucket'   => ['空间名', '', '', false],
            'operator' => ['操作员', '', '', false],
            'password' => ['操作员密码', '加密保存', '', true],
            'domain'   => ['绑定域名（可选）', '', '', false],
        ],
        'r2' => [
            'account' => ['Account ID', 'Cloudflare 后台的账户 ID（自建 MinIO 可随意填）', '', false],
            'bucket'  => ['Bucket', '', '', false],
            'ak'      => ['Access Key ID', '', '', false],
            'sk'      => ['Secret Access Key', '加密保存', '', true],
            'endpoint' => ['自定义 Endpoint（可选）', '如 https://minio.example.com 或 http://127.0.0.1:9000；留空走 Cloudflare', '', false],
            'domain'  => ['公开域名（可选）', '如 pub-xxx.r2.dev，仅公开桶可用', '', false],
        ],
    ];
    return $map[$driver] ?? [];
}

/** 解密平台配置（库里存的是 secret_encrypt 后的 JSON） */
function provider_config(array $p): array
{
    $raw = (string)($p['config'] ?? '');
    if ($raw === '') {
        return [];
    }
    $plain = $raw;
    if (function_exists('secret_decrypt') && str_starts_with($raw, 'g1:')) {
        $plain = secret_decrypt($raw);
    }
    $d = json_decode($plain, true);
    return is_array($d) ? $d : [];
}

/** 按平台行实例化驱动 */
function provider_driver(array $p): StorageDriver
{
    $cls = 'Storage' . ucfirst((string)$p['driver']);
    if (!class_exists($cls)) {
        throw new RuntimeException('不支持的驱动：' . (string)$p['driver']);
    }
    /** @var StorageDriver $d */
    $d = new $cls(provider_config($p));
    return $d;
}

/** 启用的平台，主平台排最前 */
function storage_providers(bool $onlyEnabled = false): array
{
    $sql = 'SELECT * FROM ' . tbl('storage_providers');
    if ($onlyEnabled) {
        $sql .= ' WHERE enabled = 1';
    }
    $sql .= ' ORDER BY is_primary DESC, sort, id';
    return all($sql);
}

/** 新文件默认写到这个平台 */
function storage_primary(): ?array
{
    $p = one('SELECT * FROM ' . tbl('storage_providers') . ' WHERE enabled = 1 ORDER BY is_primary DESC, sort, id LIMIT 1');
    return $p ?: null;
}

function provider_by_id(int $id): ?array
{
    return one('SELECT * FROM ' . tbl('storage_providers') . ' WHERE id = ?', [$id]);
}

/** 平台使用的桶名（本地磁盘驱动没有 bucket，用它的根目录代替） */
function storage_bucket_of(array $p): string
{
    $c = provider_config($p);
    $bucket = trim((string)($c['bucket'] ?? ''));
    if ($bucket !== '') {
        return $bucket;
    }
    return trim((string)($c['root'] ?? ''));
}

/**
 * 账号指纹：「同厂商 + 同凭证」才算同一个账号。
 * 服务端复制是目标云拿自己的密钥去源桶取对象，跨账号要额外授权，所以只在同账号时尝试。
 * 返回空串表示配置不全，不做判断。
 */
function storage_account_sig(array $p): string
{
    $keys = [
        'oss'   => ['ak', 'endpoint'],
        'cos'   => ['ak', 'region'],
        'r2'    => ['ak', 'account', 'endpoint'],
        'qiniu' => ['ak'],
        'upyun' => ['operator'],
        'local' => ['root'],
    ][(string)$p['driver']] ?? [];
    if (!$keys) {
        return '';
    }
    $c = provider_config($p);
    $parts = [(string)$p['driver']];
    foreach ($keys as $k) {
        $v = trim((string)($c[$k] ?? ''));
        if ($v === '') {
            return ''; // 关键字段缺一个就不敢认定同账号
        }
        $parts[] = $v;
    }
    return hash('sha256', implode('|', $parts));
}

/** 两个平台是否同一个账号（服务端复制的前提，注意「同一个桶」不算，桶必须不同才有同步的意义） */
function storage_same_account(array $a, array $b): bool
{
    $sa = storage_account_sig($a);
    return $sa !== '' && $sa === storage_account_sig($b);
}

/* ---------------- 临时区（中转/下载暂存） ---------------- */

/** 站点临时目录 storage/tmp：与「本地磁盘存储平台」无关，禁用 local 平台它照样在 */
function storage_tmp_dir(): string
{
    $d = BASE_PATH . '/storage/tmp';
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    return $d;
}

/** 分配一个中转用的临时文件名（先 touch 出来，异常残留也能被 gc 认出来） */
function storage_tmp_file(string $ext, string $prefix = 'sync'): ?string
{
    $ext = preg_match('/^[a-z0-9]{1,8}$/', strtolower($ext)) ? strtolower($ext) : 'bin';
    $path = storage_tmp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    return @touch($path) ? $path : null;
}

/**
 * 清掉陈旧的临时文件。
 * 为什么要 gc：进程被 kill / PHP 超时时 finally 不执行，sync-*、dl-* 会一直堆着慢性塞盘。
 */
function storage_tmp_gc(int $maxAgeSec = 7200, int $maxScan = 500): int
{
    $dir = storage_tmp_dir();
    $fh = @opendir($dir);
    if (!$fh) {
        return 0;
    }
    $now = time();
    $removed = 0;
    $seen = 0;
    while (($f = readdir($fh)) !== false) {
        if ($f === '.' || $f === '..' || $f === '.gitkeep') {
            continue;
        }
        if (++$seen > $maxScan) {
            break;
        }
        if (!preg_match('/^(sync|dl|import|up)-[0-9a-f]+/i', $f)) {
            continue;
        }
        $path = $dir . '/' . $f;
        $mt = @filemtime($path);
        if ($mt !== false && $now - $mt > $maxAgeSec && @unlink($path)) {
            $removed++;
        }
    }
    closedir($fh);
    return $removed;
}

/** storage/tmp 里当前有多少字节（后台展示用） */
function storage_tmp_usage(): array
{
    $dir = storage_tmp_dir();
    $files = 0;
    $bytes = 0;
    foreach (glob($dir . '/*') ?: [] as $p) {
        if (is_file($p) && basename($p) !== '.gitkeep') {
            $files++;
            $bytes += (int)@filesize($p);
        }
    }
    return ['files' => $files, 'bytes' => $bytes];
}

/**
 * 中转前检查磁盘余量，不够就直接拒绝（宁可任务失败，也不要写半个文件）。
 * 需要 2 倍文件大小 + 64MB 余量：中转峰值就是单文件大小，留一点给日志和 sqlite。
 */
function storage_require_space(int $needBytes): void
{
    $free = @disk_free_space(BASE_PATH);
    if ($free === false) {
        return; // 取不到就当作不限，别因为环境差异卡住同步
    }
    $need = max(64 * 1048576, $needBytes * 2 + 64 * 1048576);
    if ($free < $need) {
        throw new RuntimeException(
            '服务器临时磁盘余量不足：剩 ' . round($free / 1048576) . ' MB，本次至少需要 ' . round($need / 1048576) . ' MB'
        );
    }
}

/**
 * 上传限额（MB）。
 *
 * 取「后台设置」与「PHP 的 upload_max_filesize / post_max_size」三者的最小值。
 * 只报后台设置会误导用户：设了 50MB 但 PHP 只允许 2MB 时，页面写着 50MB、
 * 传上去却静默失败（PHP 直接丢掉整个 POST，$_FILES 里连 error 都没有）。
 * 页面提示必须说真话，否则用户会反复重试一个不可能成功的操作。
 */
function file_max_mb(): int
{
    $mb = (int)setting_get('file_max_mb', '20');
    $want = $mb > 0 ? min($mb, 200) : 20;

    $ini = static function (string $key): int {
        $v = trim((string)ini_get($key));
        if ($v === '' || $v === '0') {
            return 0; // 0 / 空 = 不限制
        }
        $unit = strtolower(substr($v, -1));
        $num = (float)$v;
        return (int)match ($unit) {
            'g' => $num * 1024,
            'm' => $num,
            'k' => $num / 1024,
            default => $num / 1048576,
        };
    };

    $caps = array_filter([$ini('upload_max_filesize'), $ini('post_max_size')], fn($x) => $x > 0);
    if ($caps) {
        $want = min($want, min($caps));
    }
    return max(1, $want);
}

/**
 * 允许的扩展名。
 *
 * 安全边界（重要）：
 *   **绝不收** svg（可内嵌脚本）、html/htm（存储型 XSS 经典载体）、
 *   php/phtml/phar 这类会**被服务器执行**的格式。
 *
 *   为什么不收 .php：文件虽然落在 storage/ 下并有 .htaccess 保护，但用户可能
 *   把 storage 目录放到 web 根以内、或换个没配 nginx 规则的服务器 —— 那时
 *   一个 .php 就是现成的 webshell。这条不能靠"部署时记得配规则"来兜，
 *   必须在入口就拒。
 *
 *   同理 js/css/py 这些"只是文本但能被执行/被引用"的格式也不收上传。
 *   想看代码请用「新建文档」粘贴，或者让管理员用系统 Key 读源码文件。
 *
 * 2.8.0 补的是**文档/数据/媒体**类：知识库就是攒资料的地方，
 * 白名单太窄会把功能做成摆设。新增项都验证过「浏览器拿到只会下载或当纯文本」。
 */
function file_allowed_ext(): array
{
    return [
        // 图片（不含 svg）
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'tiff', 'tif',
        // 文档
        'pdf', 'txt', 'md', 'markdown', 'rtf',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp',
        // 数据 / 配置（都是纯数据，不含可执行语义）
        'csv', 'tsv', 'json', 'xml', 'yml', 'yaml', 'toml', 'ini', 'conf', 'log', 'sql',
        // 压缩包
        'zip', 'rar', '7z', 'tar', 'gz',
        // 音视频
        'mp4', 'mov', 'webm', 'avi', 'mkv',
        'mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac',
    ];
}

/**
 * 只能「预览」不能「上传」的扩展名。
 *
 * 这些是源码/标记语言：作为资料看是合理的，但让它们进存储就是给自己埋雷
 * （.php 被当脚本执行、.js 被当模块加载、.html 直接渲染出脚本）。
 * 预览走 ?r=view 且文本一律 e() 转义，所以"看"是安全的；
 * 但"存"不安全，因此 upload 拒收。
 *
 * 实际用法：file_allowed_ext() 是上传白名单，本函数是 preview_kind() 的补充。
 */
function file_preview_only_ext(): array
{
    return [
        'php', 'phtml', 'js', 'mjs', 'ts', 'css', 'scss', 'sass', 'less',
        'html', 'htm', 'xhtml', 'svg',
        'py', 'rb', 'go', 'rs', 'java', 'c', 'h', 'cpp', 'hpp', 'cs',
        'sh', 'bash', 'bat', 'cmd', 'ps1',
        'vue', 'jsx', 'tsx', 'lua', 'pl', 'r', 'swift', 'kt',
    ];
}

/** 按扩展名给个保守的 Content-Type（下载时用，避免内容嗅探） */
function file_mime_by_ext(string $ext): string
{
    $map = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon',
        'tiff' => 'image/tiff', 'tif' => 'image/tiff',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
        'markdown' => 'text/plain; charset=utf-8', 'log' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8', 'tsv' => 'text/tab-separated-values; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'xml' => 'application/xml; charset=utf-8',
        'yml' => 'text/yaml; charset=utf-8', 'yaml' => 'text/yaml; charset=utf-8',
        'toml' => 'text/plain; charset=utf-8', 'ini' => 'text/plain; charset=utf-8',
        'conf' => 'text/plain; charset=utf-8', 'sql' => 'text/plain; charset=utf-8',
        'rtf' => 'application/rtf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed',
        'tar' => 'application/x-tar', 'gz' => 'application/gzip',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'avi' => 'video/x-msvideo', 'mkv' => 'video/x-matroska',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4', 'flac' => 'audio/flac', 'aac' => 'audio/aac',
        // 源码：显式给 text/plain，避免浏览器把 .js 当脚本执行、.xml 当文档渲染
        'php' => 'text/plain; charset=utf-8', 'js' => 'text/plain; charset=utf-8',
        'ts' => 'text/plain; charset=utf-8', 'css' => 'text/plain; charset=utf-8',
        'scss' => 'text/plain; charset=utf-8', 'py' => 'text/plain; charset=utf-8',
        'rb' => 'text/plain; charset=utf-8', 'go' => 'text/plain; charset=utf-8',
        'rs' => 'text/plain; charset=utf-8', 'java' => 'text/plain; charset=utf-8',
        'c' => 'text/plain; charset=utf-8', 'h' => 'text/plain; charset=utf-8',
        'cpp' => 'text/plain; charset=utf-8', 'hpp' => 'text/plain; charset=utf-8',
        'cs' => 'text/plain; charset=utf-8', 'sh' => 'text/plain; charset=utf-8',
        'bat' => 'text/plain; charset=utf-8', 'ps1' => 'text/plain; charset=utf-8',
        'vue' => 'text/plain; charset=utf-8', 'jsx' => 'text/plain; charset=utf-8',
        'tsx' => 'text/plain; charset=utf-8',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}

/**
 * 这些扩展名在浏览器里可以直接看（inline），其余强制下载。
 *
 * 只有「浏览器能安全渲染」的才放进来：图片、PDF、纯文本、音视频。
 * office 文档刻意不放 —— 浏览器拿到 docx 只会弹下载，写 inline 反而
 * 让 Content-Disposition 与实际行为不一致。预览走 ?r=view 单独渲染。
 * 源码类不放 inline：虽然给了 text/plain，但老浏览器（IE 时代）仍可能
 * 按扩展名执行，强制下载最稳。
 */
function file_inline_ext(): array
{
    return [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'tiff', 'tif',
        'pdf',
        'txt', 'md', 'markdown', 'log', 'csv', 'tsv',
        'mp4', 'mov', 'webm', 'mp3', 'wav', 'ogg', 'm4a',
    ];
}

// 驱动实现（一个平台一个文件，放在 app/drivers/）
foreach (glob(__DIR__ . '/drivers/*.php') ?: [] as $__drv) {
    require_once $__drv;
}
unset($__drv);

<?php
/**
 * by: danran
 * wechat: yyy5858588
 * date: 2024-09-07
 */
// 数据源：IANA 根数据库 https://www.iana.org/domains/root/db/<tld>
// 每个 TLD 详情页同时含 RDAP Server 和 WHOIS Server 字段
// 查询优先级：RDAP 优先 → WHOIS 回退（TCP 43）→ ICANN 查询页降级
error_reporting(0);

define('ICANN_LOOKUP', 'https://lookup.icann.org/zh/lookup');
define('ARIN_RDAP', 'https://rdap.arin.net/registry');
define('USER_AGENT', 'php-whois/3.0 (RDAP+WHOIS client)');

// IANA 根数据库：每个 TLD 详情页含 RDAP Base URLs（旧版页面叫 RDAP Server）和 WHOIS Server 字段
define('IANA_ROOT_DB_URL', 'https://www.iana.org/domains/root/db/');
// 统一服务器缓存：{ tld: { rdap: url|null, whois: server|null } }
define('SERVERS_CACHE_FILE', __DIR__ . '/servers-cache.json');
define('SERVERS_CACHE_TTL', 604800); // 7 天（服务器变更极少）
// 缓存格式版本：版本不匹配时旧缓存整体作废（IANA 字段改名/压缩 HTML/punycode 截断曾导致旧缓存被污染）
define('SERVERS_CACHE_VERSION', 4);
define('WHOIS_PORT', 43);
define('WHOIS_TIMEOUT', 12);

// API 限流：60 秒内同 IP 最多 30 次查询
define('API_RATE_LIMIT_FILE', __DIR__ . '/api-rate-limit.json');
define('API_RATE_LIMIT_WINDOW', 60);
define('API_RATE_LIMIT_MAX', 30);

// MAC 地址厂商数据库（IEEE OUI 分配表）
// 数据源：https://github.com/WH-2099/macdb
define('MAC_DB_FILE', __DIR__ . '/mac.csv');
define('MAC_INDEX_CACHE', __DIR__ . '/mac-index.cache');

// IP 归属地查询
// 优先调用自建服务 https://tool.xuanlove.host/ip/（反向代理到本项目 ip.php），
// 失败时回退到 ip-api.com 免费版（HTTP，每分钟 45 次）
// 两个数据源均返回中文国家/省/市/经纬度/ISP/AS 等信息
define('IP_API_PRIMARY_URL', 'https://tool.xuanlove.host/ip/');
define('IP_API_FALLBACK_URL', 'http://ip-api.com/json/');
define('IP_GEO_CACHE_FILE', __DIR__ . '/ip-geo-cache.json');
define('IP_GEO_CACHE_TTL', 604800); // 7 天（归属地变化极少）

// RDAP 服务器补充列表（IANA 根数据库未列出 RDAP Server，但实际提供 RDAP 服务的 ccTLD）
// 注意：cn/jp/kr/ru 的 RDAP 服务器经实测均不可用（连接失败），这些 ccTLD 实际未部署 RDAP，
// 已全部移除，改为直接走 WHOIS 查询。若将来某 ccTLD 部署了 RDAP，可在此补充。
$EXTRA_RDAP_SERVERS = [];

// WHOIS 服务器补充列表（IANA 根数据库 WHOIS Server 为 "-" 但实际提供 WHOIS 服务的 TLD）
// 经全量实测收录：bd/bz/cd/ga/kw/lc/ps/sl/za 等，IANA 未登记但注册局 WHOIS 可用
$EXTRA_WHOIS_SERVERS = [
    'bd'              => 'whois.btcl.net.bd',
    'bz'              => 'whois.afilias-grs.info',
    'cd'              => 'whois.nic.cd',
    'eg'              => 'whois.dotmasr.eg',
    'ga'              => 'whois.nic.ga',
    'kw'              => 'whois.nic.kw',
    'lc'              => 'whois.afilias-grs.info',
    'lk'              => 'whois.nic.lk',
    'ps'              => 'whois.registry.ps',
    'sl'              => 'whois.nic.sl',
    'xn--fzc2c9e2c'   => 'whois.nic.lk',
    'xn--wgbh1c'      => 'whois.dotmasr.eg',
    'xn--xkc2al3hye2a'=> 'whois.nic.lk',
    'za'              => 'whois.registry.net.za',
];

// 请求处理：被 index.php 统一入口或 whois.php 直接访问时调用
// 入口逻辑：
//   ?api=<domain>   → 纯原始数据（限流），任何人可访问
//   ?domain=<domain> → 仅响应前端 AJAX 请求（X-Requested-With 头），直接浏览器访问返回 HTML 页面
//   两者皆无         → 由调用方输出 HTML 页面
// 返回 true 表示已处理并 exit；返回 false 表示未处理，调用方应输出 HTML
function handleWhoisRequest() {
    // API 模式：?api=<domain> —— 纯原始数据，零包装
    //   RDAP 命中 → 直接输出原始 RDAP JSON（application/rdap+json）
    //   WHOIS 命中 → 直接输出原始 WHOIS 文本（text/plain）
    //   未注册 → HTTP 404 + 纯文本错误
    //   查询失败 → HTTP 502 + 纯文本错误
    if (isset($_GET['api']) && $_GET['api'] !== '') {
        // 限流检查
        if (!checkApiRateLimit(getClientIp())) {
            http_response_code(429);
            header('Retry-After: ' . API_RATE_LIMIT_WINDOW);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Rate limit exceeded';
            exit;
        }
        // MAC 地址：直接输出 CSV 原始行
        if (isMacAddress($_GET['api'])) {
            outputRawMacRecord($_GET['api']);
            exit;
        }
        outputRawApiRecord($_GET['api']);
        exit;
    }

    // Web 模式：?domain=<domain> —— 仅响应前端 AJAX（带 X-Requested-With 头）
    // 直接浏览器访问（地址栏输入）无此头 → 返回 false，由 index.php 输出 HTML 页面
    if (isset($_GET['domain']) && $_GET['domain'] !== '') {
        $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (!$isAjax) {
            return false;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(getRdapRecord($_GET['domain']), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 无参数 → 输出 HTML 页面
    return false;
}

// API 输出：纯原始数据，零包装
function outputRawApiRecord($input) {
    $record = getRdapRecord($input);

    // RDAP 命中：直接输出原始 RDAP JSON
    if (isset($record['rdap'])) {
        header('Content-Type: application/rdap+json; charset=utf-8');
        echo json_encode($record['rdap'], JSON_UNESCAPED_UNICODE);
        return;
    }

    // WHOIS 命中：直接输出原始 WHOIS 文本
    if (isset($record['whois'])) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $record['whois'];
        return;
    }

    // 未注册：HTTP 404
    if (isset($record['error']) && $record['error'] === 'Domain Not Registered') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Domain Not Registered';
        return;
    }

    // 其他失败：HTTP 502
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo isset($record['error']) ? $record['error'] : 'Query failed';
}

// 直接访问 whois.php 时自动处理请求；被 index.php include 时不自动执行（由 index.php 调用）
// 直接访问且无有效请求时返回 404（whois.php 是后端库，不输出 HTML 页面）
if (!defined('INDEX_PHP')) {
    if (handleWhoisRequest() === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
    }
}

// 主查询函数：RDAP 优先 → WHOIS 回退 → ICANN 降级
// 服务器信息统一从 IANA 根数据库获取（同时含 RDAP 和 WHOIS）

// 构建 WHOIS 失败的错误信息（区分无法到达 / 不可用 / 超时等）
// whoisError 取值见 whoisSocketQuery 注释
function buildWhoisErrorDetail($whoisError) {
    switch ($whoisError) {
        case 'unreachable':  return 'WHOIS server unreachable (connection timeout)';
        case 'unavailable':  return 'WHOIS server unavailable (connection refused)';
        case 'dns_failed':   return 'WHOIS server DNS resolution failed';
        case 'read_timeout': return 'WHOIS server read timeout (no response)';
        case 'empty':        return 'WHOIS server returned empty response';
        default:             return 'WHOIS query failed';
    }
}

// 构建最终降级错误信息（综合 RDAP 和 WHOIS 尝试结果）
function buildErrorMessage($rdapUrl, $whoisServer, $whoisError) {
    if ($rdapUrl !== null && $whoisServer !== null) {
        return 'RDAP query failed; ' . buildWhoisErrorDetail($whoisError);
    }
    if ($whoisServer !== null) {
        return buildWhoisErrorDetail($whoisError);
    }
    if ($rdapUrl !== null) {
        return 'RDAP query failed';
    }
    return 'No RDAP/WHOIS service available';
}

function getRdapRecord($input) {
    // MAC 地址查询：必须在 normalizeDomain 之前拦截（MAC 含冒号会被截断）
    if (isMacAddress($input)) {
        return queryMacRecord($input);
    }

    $domain = normalizeDomain($input);
    if ($domain === '') {
        http_response_code(400);
        return ['domain' => $input, 'error' => 'Invalid domain or IP'];
    }

    // IP 地址查询（IPv4/IPv6 均由 ARIN RDAP 处理，会自动重定向到对应 RIR）
    if (filter_var($domain, FILTER_VALIDATE_IP)) {
        return queryIpRdap($domain);
    }

    $fallback = ICANN_LOOKUP . '?domain=' . urlencode($domain);

    // 从 IANA 根数据库获取该域名的 RDAP + WHOIS 服务器（多级后缀优先匹配）
    $servers = findServersForDomain($domain);
    $rdapUrl = $servers['rdap'];
    $whoisServer = $servers['whois'];

    // ① RDAP 优先
    if ($rdapUrl !== null) {
        $resp = queryDomainRdap($domain, $rdapUrl);
        if (isset($resp['rdap'])) {
            return array_merge($resp, ['rdap_server' => $rdapUrl, 'source' => 'rdap']);
        }
        // 404 = 域名未注册，属正常业务结果，不再回退
        if (isset($resp['error']) && $resp['error'] === 'Domain Not Registered') return $resp;
        // 其它失败（网络/SSL/服务器异常）→ 继续走 WHOIS 回退
    }

    // ② WHOIS 回退（TCP 43）
    $whoisError = null;
    if ($whoisServer !== null) {
        $whoisResult = queryWhois($domain, $whoisServer);
        if ($whoisResult['data'] !== null) {
            return [
                'domain' => $domain,
                'whois' => $whoisResult['data'],
                'whois_server' => $whoisServer,
                'source' => 'whois'
            ];
        }
        $whoisError = $whoisResult['error'];
    }

    // ③ 最终降级：ICANN 查询页（根据已尝试的查询给出准确错误信息）
    $error = buildErrorMessage($rdapUrl, $whoisServer, $whoisError);
    return [
        'domain' => $domain,
        'error' => $error,
        'fallback' => $fallback
    ];
}

// ===== MAC 地址查询 =====

// 识别 MAC 地址：严格匹配以下四种格式，避免域名（如 abcdef123456.io）被误识别
//   aa:bb:cc:dd:ee:ff   冒号分隔
//   aa-bb-cc-dd-ee-ff   连字符分隔
//   aabb.ccdd.eeff      Cisco 点分格式
//   aabbccddeeff        无分隔符
// 返回 true/false
function isMacAddress($input) {
    $input = trim($input);
    if ($input === '') return false;
    // 冒号或连字符分隔（6 组 2 位十六进制）
    if (preg_match('/^([0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}$/', $input)) return true;
    // Cisco 点分格式（3 组 4 位十六进制）
    if (preg_match('/^([0-9a-fA-F]{4}[.]){2}[0-9a-fA-F]{4}$/', $input)) return true;
    // 无分隔符（12 位十六进制）
    if (preg_match('/^[0-9a-fA-F]{12}$/', $input)) return true;
    return false;
}

// 规范化 MAC 地址为 12 位小写十六进制（仅接受 isMacAddress 认可的格式）
// 非法格式返回空字符串
function normalizeMac($input) {
    if (!isMacAddress($input)) return '';
    $hex = preg_replace('/[^0-9a-fA-F]/', '', $input);
    return strtolower($hex);
}

// 格式化 MAC 地址为常用显示形式 AA:BB:CC:DD:EE:FF
function formatMacDisplay($mac) {
    $mac = strtolower($mac);
    return strtoupper(implode(':', str_split($mac, 2)));
}

// MAC 地址厂商查询入口
// 返回结构：
//   命中 → ['domain'=>显示MAC, 'source'=>'mac', 'mac'=>['mac','prefix','registry','organization','address']]
//   未命中 → ['domain'=>显示MAC, 'error'=>'MAC Not Found']
function queryMacRecord($input) {
    $mac = normalizeMac($input);
    if ($mac === '') {
        return ['domain' => $input, 'error' => 'Invalid MAC address'];
    }

    $prefix = substr($mac, 0, 6); // OUI 前 3 字节
    $record = lookupMacPrefix($prefix);

    if ($record === null) {
        return ['domain' => formatMacDisplay($mac), 'error' => 'MAC Not Found'];
    }

    return [
        'domain' => formatMacDisplay($mac),
        'source' => 'mac',
        'mac' => [
            'mac'           => formatMacDisplay($mac),
            'prefix'        => strtoupper($prefix),
            'registry'      => $record['registry'],
            'organization'  => $record['org_name'],
            'address'       => $record['org_address'],
        ],
    ];
}

// 加载 MAC 数据库索引（带文件缓存）
// 返回 [prefix_lower => ['registry','org_name','org_address']]
function getMacIndex() {
    static $index = null;
    if ($index !== null) return $index;

    // 缓存命中：缓存文件存在且不早于 CSV 修改时间
    if (is_file(MAC_INDEX_CACHE) && is_file(MAC_DB_FILE)
        && filemtime(MAC_INDEX_CACHE) >= filemtime(MAC_DB_FILE)) {
        $cached = @unserialize(@file_get_contents(MAC_INDEX_CACHE));
        if (is_array($cached)) {
            $index = $cached;
            return $index;
        }
    }

    // 重建索引
    $index = [];
    if (!is_file(MAC_DB_FILE)) return $index;
    $handle = @fopen(MAC_DB_FILE, 'r');
    if (!$handle) return $index;
    fgetcsv($handle); // 跳过表头
    while (($row = fgetcsv($handle)) !== false) {
        if (count($row) < 4) continue;
        $index[strtolower(trim($row[1]))] = [
            'registry'   => $row[0],
            'org_name'   => $row[2],
            'org_address'=> $row[3],
        ];
    }
    fclose($handle);

    @file_put_contents(MAC_INDEX_CACHE, serialize($index), LOCK_EX);
    return $index;
}

// 按 OUI 前缀（6 位十六进制）查询厂商信息
function lookupMacPrefix($prefix) {
    $index = getMacIndex();
    $prefix = strtolower($prefix);
    return isset($index[$prefix]) ? $index[$prefix] : null;
}

// 输出 MAC 的 API 原始数据：CSV 原始行（text/plain）
function outputRawMacRecord($input) {
    $mac = normalizeMac($input);
    if ($mac === '') {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Invalid MAC address';
        return;
    }
    $prefix = substr($mac, 0, 6);
    $record = lookupMacPrefix($prefix);
    if ($record === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'MAC Not Found';
        return;
    }
    header('Content-Type: text/plain; charset=utf-8');
    // 输出 CSV 原始行
    echo $record['registry'] . ',' . strtoupper($prefix) . ',' . $record['org_name'] . ',' . $record['org_address'];
}

// 获取客户端真实 IP（兼容反向代理 X-Forwarded-For）
function getClientIp() {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($ips[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP']) && filter_var($_SERVER['HTTP_X_REAL_IP'], FILTER_VALIDATE_IP)) {
        return $_SERVER['HTTP_X_REAL_IP'];
    }
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}

// API 限流：60 秒滑动窗口内同 IP 最多 30 次
// 返回 true=允许，false=超限
function checkApiRateLimit($ip) {
    $now = time();
    $data = [];
    if (is_file(API_RATE_LIMIT_FILE)) {
        $cached = json_decode(file_get_contents(API_RATE_LIMIT_FILE), true);
        if (is_array($cached)) $data = $cached;
    }

    $record = isset($data[$ip]) ? $data[$ip] : ['count' => 0, 'window_start' => $now];
    // 窗口已过期 → 重置
    if ($now - $record['window_start'] >= API_RATE_LIMIT_WINDOW) {
        $record = ['count' => 0, 'window_start' => $now];
    }
    $record['count']++;
    $data[$ip] = $record;

    // 顺带清理过期窗口，避免文件无限增长
    foreach ($data as $key => $val) {
        if ($now - $val['window_start'] >= API_RATE_LIMIT_WINDOW * 24) unset($data[$key]);
    }

    @file_put_contents(API_RATE_LIMIT_FILE, json_encode($data), LOCK_EX);
    return $record['count'] <= API_RATE_LIMIT_MAX;
}

// 为域名查找 RDAP + WHOIS 服务器（多级后缀优先匹配）
// RDAP 和 WHOIS 独立查找各自的最长匹配：
//   - RDAP：先查补充列表，再查 IANA 根数据库，取最长后缀命中
//   - WHOIS：查 IANA 根数据库，取最长后缀命中（IANA 通常仅一级 TLD 有 WHOIS，
//     如 com.cn 会退化到 cn 的 whois.cnnic.cn）
// 返回 ['rdap' => url|null, 'whois' => server|null]
function findServersForDomain($domain) {
    $parts = explode('.', $domain);
    if (count($parts) < 2) return ['rdap' => null, 'whois' => null];

    $rdap = null;
    $whois = null;
    // 从最长后缀逐级退化匹配（com.cn 优先于 cn）
    for ($i = 1; $i < count($parts); $i++) {
        $candidate = implode('.', array_slice($parts, $i));

        // RDAP：先查补充列表（IANA 未收录但实际提供的 RDAP）
        if ($rdap === null && isset($GLOBALS['EXTRA_RDAP_SERVERS'][$candidate])) {
            $rdap = $GLOBALS['EXTRA_RDAP_SERVERS'][$candidate];
        }
        // WHOIS：先查补充列表（IANA 未登记但实际提供的 WHOIS）
        if ($whois === null && isset($GLOBALS['EXTRA_WHOIS_SERVERS'][$candidate])) {
            $whois = $GLOBALS['EXTRA_WHOIS_SERVERS'][$candidate];
        }

        // 查 IANA 根数据库统一缓存（含 rdap + whois）
        $ianaServers = discoverServers($candidate);
        if ($rdap === null && isset($ianaServers['rdap'])) {
            $rdap = $ianaServers['rdap'];
        }
        if ($whois === null && isset($ianaServers['whois'])) {
            $whois = $ianaServers['whois'];
        }

        // 两者都已命中则无需继续退化
        if ($rdap !== null && $whois !== null) break;
    }
    return ['rdap' => $rdap, 'whois' => $whois];
}

// 通过 IANA 根数据库发现 TLD 的 RDAP + WHOIS 服务器
// 数据源：https://www.iana.org/domains/root/db/<tld>
// 返回 ['rdap' => url|null, 'whois' => server|null]
function discoverServers($tld) {
    $tld = strtolower($tld);
    if ($tld === '') return ['rdap' => null, 'whois' => null];

    $cache = getServersCache();
    // 缓存命中（带 TTL，通过文件修改时间判断）
    if (is_file(SERVERS_CACHE_FILE) && (time() - filemtime(SERVERS_CACHE_FILE)) < SERVERS_CACHE_TTL) {
        if (isset($cache[$tld])) {
            return $cache[$tld];
        }
    }

    // 抓取 IANA 详情页
    $url = IANA_ROOT_DB_URL . rawurlencode($tld);
    $html = httpGet($url);
    if ($html === null) {
        // 抓取失败：尝试用过期缓存兜底
        if (isset($cache[$tld])) return $cache[$tld];
        return ['rdap' => null, 'whois' => null];
    }

    // strip HTML 标签后正则提取（兼容各种标签格式）
    // 先在标签之间插入空格：IANA 页面 HTML 已压缩（标签间无空白），
    // 直接 strip_tags 会让相邻单元格文本粘连（如 ".../v1/WHOIS"、"whois.verisign-grs.comTechnical"）
    $text = strip_tags(preg_replace('/>\s*</', '> <', $html));
    $rdap = null;
    $whois = null;
    if (preg_match('/RDAP\s*(?:(?:Base\s*)?URLs?|Server)\s*:?\s*(https?:\/\/[^\s<]+)/i', $text, $m)) {
        $rdap = rtrim(trim($m[1]), '/');
        if (!filter_var($rdap, FILTER_VALIDATE_URL)) $rdap = null;
    }
    // WHOIS 主机名：允许标签内连字符/数字（如 punycode 主机 whois.nic.xn--mgbca7dzdo）
    if (preg_match('/WHOIS\s*Server\s*:?\s*([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)/i', $text, $m2)) {
        $whois = strtolower(trim($m2[1]));
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $whois)) $whois = null;
    }

    // 写入统一缓存（含空结果，避免重复抓取无服务的 TLD）
    $cache[$tld] = ['rdap' => $rdap, 'whois' => $whois];
    saveServersCache($cache);

    return $cache[$tld];
}

// 读取服务器缓存（格式版本不匹配则视为空缓存，旧数据整体作废）
function getServersCache() {
    if (!is_file(SERVERS_CACHE_FILE)) return [];
    $cached = json_decode(file_get_contents(SERVERS_CACHE_FILE), true);
    if (!is_array($cached) || ($cached['_v'] ?? 0) !== SERVERS_CACHE_VERSION) return [];
    return $cached;
}

// 写入服务器缓存
function saveServersCache($cache) {
    $cache['_v'] = SERVERS_CACHE_VERSION;
    @file_put_contents(SERVERS_CACHE_FILE, json_encode($cache, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

// 规范化域名
function normalizeDomain($domain) {
    $domain = trim($domain);
    $domain = preg_replace('#^https?://#i', '', $domain);
    $domain = preg_replace('#^www\.#i', '', $domain);
    // IPv6 地址含冒号，需在剥离 URL 路径前先检测，否则会被截断
    if (filter_var($domain, FILTER_VALIDATE_IP)) return $domain;
    $domain = preg_replace('#[/:].*$#', '', $domain);
    if ($domain === '') return '';
    if (filter_var($domain, FILTER_VALIDATE_IP)) return $domain;
    $converted = @idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII);
    return strtolower($converted !== false ? $converted : $domain);
}

// 查询域名 RDAP（失败时返回 error，由主流程统一决定是否回退 WHOIS）
function queryDomainRdap($domain, $baseUrl) {
    $url = $baseUrl . '/domain/' . $domain;
    $start = microtime(true);
    $resp = httpGetJson($url, RDAP_HTTP_TIMEOUT);
    // 快速失败（DNS 抖动/连接被重置，<3s）时立即重试一次；慢超时不重试，避免超出前端等待上限
    if ($resp === null && (microtime(true) - $start) < 3) {
        $resp = httpGetJson($url, RDAP_HTTP_TIMEOUT);
    }
    if ($resp === null) {
        return ['domain' => $domain, 'error' => 'RDAP query failed', 'query_url' => $url];
    }
    if ($resp['code'] === 404) {
        return ['domain' => $domain, 'error' => 'Domain Not Registered'];
    }
    if ($resp['code'] !== 200) {
        return ['domain' => $domain, 'error' => 'RDAP server returned HTTP ' . $resp['code']];
    }
    return ['domain' => $domain, 'rdap' => $resp['data']];
}

// 查询 IP RDAP（ARIN 作为入口，自动重定向到对应 RIR）
// 成功时附加 ip-api.com 归属地信息（geolocation 字段，失败不影响主流程）
function queryIpRdap($ip) {
    $url = ARIN_RDAP . '/ip/' . $ip;
    $resp = httpGetJson($url, RDAP_HTTP_TIMEOUT);
    if ($resp === null) {
        return ['domain' => $ip, 'error' => 'RDAP query failed', 'fallback' => ICANN_LOOKUP . '?domain=' . urlencode($ip)];
    }
    if ($resp['code'] === 404) {
        return ['domain' => $ip, 'error' => 'IP not found'];
    }
    if ($resp['code'] !== 200) {
        return ['domain' => $ip, 'error' => 'RDAP server returned HTTP ' . $resp['code']];
    }
    $result = ['domain' => $ip, 'rdap' => $resp['data'], 'rdap_server' => ARIN_RDAP, 'source' => 'rdap'];
    // 附加 IP 归属地查询（ip-api.com，失败不影响 RDAP 主结果）
    $geo = queryIpGeolocation($ip);
    if ($geo !== null) {
        $result['geolocation'] = $geo;
    }
    return $result;
}

// 查询 IP 归属地（双数据源：自建服务优先，ip-api.com 回退）
// 优先级：
//   ① https://tool.xuanlove.host/ip/?ip=<ip>  （自建服务，返回 {code:0,message:'success',data:{...}}）
//   ② http://ip-api.com/json/<ip>             （ip-api.com 免费版，回退）
// 返回结构：
//   成功 → ['source'=>数据源URL, 'country','country_code','region','region_name','city','zip','lat','lon','timezone','isp','org','as','asname','continent']
//   失败 → null（不影响主流程）
// 带文件缓存（按 IP 缓存 7 天）
function queryIpGeolocation($ip) {
    // 命中缓存
    $cache = [];
    if (is_file(IP_GEO_CACHE_FILE)) {
        $cached = @json_decode(@file_get_contents(IP_GEO_CACHE_FILE), true);
        if (is_array($cached)) $cache = $cached;
    }
    $cacheKey = $ip;
    if (isset($cache[$cacheKey]) && isset($cache[$cacheKey]['cached_at'])
        && (time() - $cache[$cacheKey]['cached_at']) < IP_GEO_CACHE_TTL) {
        return $cache[$cacheKey]['data'];
    }

    // ① 优先调用自建服务
    $geo = fetchGeoFromPrimary($ip);
    // ② 自建服务失败 → 回退到 ip-api.com
    if ($geo === null) {
        $geo = fetchGeoFromFallback($ip);
    }

    // 两个数据源均失败
    if ($geo === null) return null;

    // 写入缓存（按 IP 键，附加 cached_at 时间戳）
    $cache[$cacheKey] = ['cached_at' => time(), 'data' => $geo];
    // 顺带清理过期项，避免缓存文件无限增长
    foreach ($cache as $key => $val) {
        if (!isset($val['cached_at']) || (time() - $val['cached_at']) >= IP_GEO_CACHE_TTL * 4) {
            unset($cache[$key]);
        }
    }
    @file_put_contents(IP_GEO_CACHE_FILE, json_encode($cache, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $geo;
}

// 数据源 ①：自建服务 https://tool.xuanlove.host/ip/?ip=<ip>
// 响应格式：{"code":0,"message":"success","data":{ip,country,country_code,province,city,continent,latitude,longitude,timezone,asn,asn_organization,asn_domain,raw}}
// 注意：ip.php 入口禁止调用此函数（会触发递归），应直接调用 fetchGeoFromFallback()
// 返回结构中 source 字段标识真实数据源（用于前端显示，不固定）
function fetchGeoFromPrimary($ip) {
    $url = IP_API_PRIMARY_URL . '?ip=' . urlencode($ip);
    $raw = httpGet($url);
    if ($raw === null) return null;
    $data = json_decode($raw, true);
    // 自建服务成功判定：code=0 且 message=success 且含 data 对象
    if (!is_array($data) || !isset($data['code']) || $data['code'] !== 0
        || !isset($data['data']) || !is_array($data['data'])) {
        return null;
    }
    $d = $data['data'];
    // ASN 数字 → "AS15169" 字符串格式（与 ip-api.com 统一）
    $asnStr = '';
    if (isset($d['asn'])) {
        $asnStr = 'AS' . $d['asn'];
    }
    return [
        'source'        => 'tool.xuanlove.host/ip/',  // 真实数据源标识
        'country'       => isset($d['country']) ? $d['country'] : '',
        'country_code'  => isset($d['country_code']) ? $d['country_code'] : '',
        'region'        => isset($d['province']) ? $d['province'] : '',
        'region_name'   => isset($d['province']) ? $d['province'] : '',
        'city'          => isset($d['city']) ? $d['city'] : '',
        'zip'           => '',
        'lat'           => isset($d['latitude']) ? $d['latitude'] : null,
        'lon'           => isset($d['longitude']) ? $d['longitude'] : null,
        'timezone'      => isset($d['timezone']) ? $d['timezone'] : '',
        'isp'           => isset($d['asn_organization']) ? $d['asn_organization'] : '',
        'org'           => isset($d['asn_organization']) ? $d['asn_organization'] : '',
        'as'            => $asnStr,
        'asname'        => isset($d['asn_organization']) ? $d['asn_organization'] : '',
        'continent'     => isset($d['continent']) ? $d['continent'] : '',
    ];
}

// 数据源 ②：ip-api.com 免费版（回退）
// 响应格式：{"status":"success","country":...,"countryCode":...,"region":...,"regionName":...,...}
// ip.php 入口直接调用此函数，避免递归
// 返回结构中 source 字段标识真实数据源（用于前端显示，不固定）
function fetchGeoFromFallback($ip) {
    $fields = 'status,message,country,countryCode,region,regionName,city,zip,lat,lon,timezone,isp,org,as,asname,query';
    $url = IP_API_FALLBACK_URL . urlencode($ip) . '?lang=zh-CN&fields=' . $fields;
    $raw = httpGet($url);
    if ($raw === null) return null;
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['status']) || $data['status'] !== 'success') {
        return null;
    }
    return [
        'source'        => 'ip-api.com',  // 真实数据源标识
        'country'       => isset($data['country']) ? $data['country'] : '',
        'country_code'  => isset($data['countryCode']) ? $data['countryCode'] : '',
        'region'        => isset($data['region']) ? $data['region'] : '',
        'region_name'   => isset($data['regionName']) ? $data['regionName'] : '',
        'city'          => isset($data['city']) ? $data['city'] : '',
        'zip'           => isset($data['zip']) ? $data['zip'] : '',
        'lat'           => isset($data['lat']) ? $data['lat'] : null,
        'lon'           => isset($data['lon']) ? $data['lon'] : null,
        'timezone'      => isset($data['timezone']) ? $data['timezone'] : '',
        'isp'           => isset($data['isp']) ? $data['isp'] : '',
        'org'           => isset($data['org']) ? $data['org'] : '',
        'as'            => isset($data['as']) ? $data['as'] : '',
        'asname'        => isset($data['asname']) ? $data['asname'] : '',
        'continent'     => '',
    ];
}

// HTTP GET（返回原始字符串）
function httpGet($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => USER_AGENT,
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    // 非 200 一律视为失败：避免 404/403/质询页等错误 HTML 进入解析与缓存流程
    if ($raw === false || $code !== 200) return null;
    return $raw;
}

// HTTP GET JSON（返回 ['code'=>int, 'data'=>array] 或 null）
// RDAP HTTP 查询超时：部分注册局（如 Verisign）响应较慢（实测 8s+），10s 极易超时失败
define('RDAP_HTTP_TIMEOUT', 20);

function httpGetJson($url, $timeout = 10) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => USER_AGENT,
        CURLOPT_HTTPHEADER => ['Accept: application/rdap+json'],
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return ['code' => $code, 'data' => $data];
}

// ===== WHOIS 服务器发现 + TCP 43 查询 =====

// WHOIS 查询（TCP 43 端口）
// 支持注册局→注册商二次查询（如 .com 的 whois.verisign-grs.com 会指向注册商 WHOIS）
// 返回 ['data' => string|null, 'error' => string|null]
function queryWhois($domain, $server) {
    $result = whoisSocketQuery($server, $domain);
    // DNS 解析偶发失败时立即重试一次（服务器 DNS 抖动场景）
    if ($result['data'] === null && $result['error'] === 'dns_failed') {
        $result = whoisSocketQuery($server, $domain);
    }
    if ($result['data'] === null) {
        return ['data' => null, 'error' => $result['error']];
    }
    $raw = $result['data'];

    // 二次查询：注册局响应中常含 "Registrar WHOIS Server:" 指向注册商
    // 注册商 WHOIS 含更详细信息（注册人、联系方式等）
    if (preg_match('/Registrar\s*WHOIS\s*Server\s*:?\s*([a-z0-9.\-]+\.[a-z]{2,})/i', $raw, $m)) {
        $registrarServer = strtolower(trim($m[1]));
        // 避免循环：仅当注册商服务器与注册局不同时二次查询
        if ($registrarServer !== $server) {
            $regResult = whoisSocketQuery($registrarServer, $domain);
            if ($regResult['data'] !== null) {
                $raw .= "\n\n===== 注册商 WHOIS (" . $registrarServer . ") =====\n" . $regResult['data'];
            }
            // 注册商查询失败不影响注册局结果，仅忽略附加信息
        }
    }
    return ['data' => $raw, 'error' => null];
}

// 底层 WHOIS socket 查询（TCP 43）
// 返回 ['data' => string|null, 'error' => string|null]
//   error 取值：
//     'unreachable'  连接超时/无法到达（网络不通、防火墙拦截）
//     'unavailable'  连接被拒绝（服务器未监听 43 端口）
//     'dns_failed'   域名解析失败（WHOIS 服务器域名无效）
//     'empty'        连接成功但响应为空（服务器无数据）
//     'read_timeout' 读取超时（连接成功但无响应）
function whoisSocketQuery($server, $query) {
    $fp = @fsockopen($server, WHOIS_PORT, $errno, $errstr, WHOIS_TIMEOUT);
    if (!$fp) {
        // 区分错误类型
        if ($errno === 110 || $errno === 10060 || strpos($errstr, 'timed out') !== false) {
            return ['data' => null, 'error' => 'unreachable'];
        }
        if ($errno === 111 || $errno === 10061 || strpos($errstr, 'refused') !== false) {
            return ['data' => null, 'error' => 'unavailable'];
        }
        if ($errno === 0 && (strpos($errstr, 'getaddrinfo') !== false || strpos($errstr, 'php_network_getaddresses') !== false)) {
            return ['data' => null, 'error' => 'dns_failed'];
        }
        return ['data' => null, 'error' => 'unreachable'];
    }
    stream_set_timeout($fp, WHOIS_TIMEOUT);
    // 某些服务器要求以 \r\n 结尾
    fputs($fp, $query . "\r\n");
    $resp = '';
    $timedOut = false;
    while (!feof($fp)) {
        $chunk = fread($fp, 8192);
        if ($chunk === false || $chunk === '') break;
        $resp .= $chunk;
        $info = stream_get_meta_data($fp);
        if (!empty($info['timed_out'])) { $timedOut = true; break; }
    }
    fclose($fp);
    if ($resp === '') {
        return ['data' => null, 'error' => $timedOut ? 'read_timeout' : 'empty'];
    }
    // 转换为 UTF-8（WHOIS 响应可能是各种编码）
    $converted = @mb_convert_encoding($resp, 'UTF-8', 'UTF-8, ISO-8859-1, GBK, BIG5, EUC-JP');
    return ['data' => $converted !== '' ? $converted : $resp, 'error' => null];
}

<?php
/**
 * app/api.php
 * Ciro Telegram Mini App — Customer & Reseller JSON API
 * Authenticated strictly via Telegram WebApp initData HMAC-SHA256.
 * Stays disabled whenever setting.miniapp_status !== 'onminiapp'.
 */
ini_set('display_errors', '0');
ini_set('error_log', __DIR__ . '/error_log');
date_default_timezone_set('Asia/Tehran');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../Marzban.php';

function ma_json(bool $ok, array $payload = [], int $status = 200): void
{
    http_response_code($status);
    echo json_encode(['ok' => $ok] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ma_validate_init_data(string $rawData, string $botToken): ?array
{
    $rawData = trim($rawData);
    if ($rawData === '' || $botToken === '') {
        return null;
    }
    parse_str($rawData, $data);
    if (!is_array($data) || empty($data['hash']) || !is_string($data['hash'])) {
        return null;
    }
    $receivedHash = strtolower($data['hash']);
    unset($data['hash']);

    $pairs = [];
    foreach ($data as $k => $v) {
        if ($v === null) {
            continue;
        }
        $val = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
        if ($val === '') {
            continue;
        }
        $pairs[] = $k . '=' . $val;
    }
    if (!$pairs) {
        return null;
    }
    sort($pairs, SORT_STRING);
    $checkString = implode("\n", $pairs);

    $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
    $calcHash = strtolower(hash_hmac('sha256', $checkString, $secretKey));
    if (!hash_equals($calcHash, $receivedHash)) {
        return null;
    }

    // 24-hour anti-replay window
    $authDate = (int) ($data['auth_date'] ?? 0);
    if ($authDate <= 0 || abs(time() - $authDate) > 86400) {
        return null;
    }

    $tgUser = is_string($data['user'] ?? null) ? json_decode($data['user'], true) : ($data['user'] ?? null);
    if (!is_array($tgUser) || empty($tgUser['id']) || !preg_match('/^\d{1,20}$/', (string) $tgUser['id'])) {
        return null;
    }
    return $tgUser;
}

function ma_validate_contact_response(string $rawResponse, string $botToken, string $expectedUid): array
{
    $rawResponse = trim($rawResponse);
    if ($rawResponse === '' || $botToken === '' || $expectedUid === '') {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    parse_str($rawResponse, $data);
    if (!is_array($data) || empty($data['hash']) || !is_string($data['hash'])) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    $receivedHash = strtolower($data['hash']);
    unset($data['hash']);

    $pairs = [];
    foreach ($data as $k => $v) {
        if ($v === null) {
            continue;
        }
        $val = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
        if ($val === '') {
            continue;
        }
        $pairs[] = $k . '=' . $val;
    }
    if (!$pairs) {
        return ['ok' => false, 'error' => 'invalid_response'];
    }
    sort($pairs, SORT_STRING);
    $checkString = implode("\n", $pairs);

    $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
    $calcHash = strtolower(hash_hmac('sha256', $checkString, $secretKey));
    if (!hash_equals($calcHash, $receivedHash)) {
        return ['ok' => false, 'error' => 'invalid_signature'];
    }

    // 5-minute freshness window for contact share verification
    $authDate = (int) ($data['auth_date'] ?? 0);
    if ($authDate <= 0 || abs(time() - $authDate) > 300) {
        return ['ok' => false, 'error' => 'expired_response'];
    }

    $contact = is_string($data['contact'] ?? null) ? json_decode($data['contact'], true) : ($data['contact'] ?? null);
    if (!is_array($contact) || empty($contact['phone_number'])) {
        return ['ok' => false, 'error' => 'missing_contact'];
    }
    // Strictly verify that Telegram attested this phone belongs to the signed-in account
    if (!isset($contact['user_id']) || !hash_equals($expectedUid, (string) $contact['user_id'])) {
        return ['ok' => false, 'error' => 'contact_mismatch'];
    }

    $phoneDigits = preg_replace('/\D+/', '', (string) $contact['phone_number']);
    if ($phoneDigits === '' || strlen($phoneDigits) < 7 || strlen($phoneDigits) > 16) {
        return ['ok' => false, 'error' => 'invalid_phone'];
    }
    return ['ok' => true, 'phone' => $phoneDigits];
}

function ma_fmt_date($ts, string $lang): string
{
    $n = is_numeric($ts) ? (int) $ts : 0;
    if ($n <= 0) {
        return '—';
    }
    if ($lang === 'fa' && function_exists('jdate')) {
        return (string) jdate('Y/m/d', $n);
    }
    return date('Y/m/d', $n);
}

function ma_cache_read(string $key, int $ttl): ?array
{
    $file = dirname(__DIR__) . '/storage/cache/ma_' . md5($key) . '.json';
    if (!is_file($file) || (time() - (int) @filemtime($file)) >= $ttl) {
        return null;
    }
    $raw = @file_get_contents($file);
    $arr = $raw ? json_decode($raw, true) : null;
    return is_array($arr) ? $arr : null;
}

function ma_cache_write(string $key, array $data): void
{
    $dir = dirname(__DIR__) . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . '/ma_' . md5($key) . '.json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function ma_cache_delete(string $key): void
{
    $file = dirname(__DIR__) . '/storage/cache/ma_' . md5($key) . '.json';
    if (is_file($file)) {
        @unlink($file);
    }
}

function ma_format_online($rawOnline, string $lang): array
{
    if ($rawOnline === 'online') {
        return ['is_online' => true, 'online_text' => $lang === 'fa' ? 'آنلاین' : 'Online'];
    }
    if ($rawOnline === 'offline') {
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? 'آفلاین' : 'Offline'];
    }
    if ($rawOnline === null || $rawOnline === '' || $rawOnline === 0 || $rawOnline === '0') {
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? 'بدون اتصال' : 'Never connected'];
    }
    $ts = 0;
    if (is_numeric($rawOnline)) {
        $n = (int) $rawOnline;
        $ts = $n > 9999999999 ? (int) floor($n / 1000) : $n;
    } else {
        try {
            $dt = new DateTime((string) $rawOnline, new DateTimeZone('UTC'));
            $ts = $dt->getTimestamp();
        } catch (Throwable $e) {
            $ts = (int) (strtotime((string) $rawOnline) ?: 0);
        }
    }
    if ($ts <= 0) {
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? 'بدون اتصال' : 'Never connected'];
    }
    $diff = time() - $ts;
    if ($diff <= 180) {
        return ['is_online' => true, 'online_text' => $lang === 'fa' ? 'آنلاین' : 'Online'];
    }
    if ($diff < 3600) {
        $m = max(1, (int) floor($diff / 60));
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? "{$m} دقیقه پیش" : "{$m}m ago"];
    }
    if ($diff < 86400) {
        $h = max(1, (int) floor($diff / 3600));
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? "{$h} ساعت پیش" : "{$h}h ago"];
    }
    if ($diff < 604800) {
        $d = max(1, (int) floor($diff / 86400));
        return ['is_online' => false, 'online_text' => $lang === 'fa' ? "{$d} روز پیش" : "{$d}d ago"];
    }
    return ['is_online' => false, 'online_text' => ma_fmt_date($ts, $lang)];
}

function ma_fetch_service_live(array $inv, bool $forceRefresh = false): array
{
    $cacheKey = ($inv['Service_location'] ?? '') . '|' . ($inv['username'] ?? '');
    if (!$forceRefresh) {
        $cached = ma_cache_read($cacheKey, 20);
        if ($cached !== null) {
            return $cached;
        }
    } else {
        // rate-limit manual refresh to once per 8 seconds per service
        $recent = ma_cache_read($cacheKey, 8);
        if ($recent !== null) {
            return $recent;
        }
    }

    try {
        $mp = new ManagePanel();
        $out = $mp->DataUser((string) ($inv['Service_location'] ?? ''), (string) ($inv['username'] ?? ''));
        if (!is_array($out)) {
            $out = [];
        }
        ma_cache_write($cacheKey, $out);
        return $out;
    } catch (Throwable $e) {
        error_log('ma_fetch_service_live: ' . $e->getMessage());
        return [];
    }
}

function ma_build_service_item(array $inv, string $lang, bool $forceRefresh = false): array
{
    $live = ma_fetch_service_live($inv, $forceRefresh);
    $rawStatus = strtolower((string) ($live['status'] ?? $inv['Status'] ?? 'active'));
    if (in_array($rawStatus, ['on_hold', 'send_on_hold'], true)) {
        $status = 'on_hold';
    } elseif (in_array($rawStatus, ['limited', 'end_of_volume'], true)) {
        $status = 'limited';
    } elseif (in_array($rawStatus, ['expired', 'end_of_time'], true)) {
        $status = 'expired';
    } elseif (in_array($rawStatus, ['disabled', 'disablebyadmin', 'unsuccessful'], true)) {
        $status = 'disabled';
    } else {
        $status = 'active';
    }

    $totalBytes = (float) ($live['data_limit'] ?? 0);
    $usedBytes = (float) ($live['used_traffic'] ?? 0);
    $gbDiv = 1073741824.0;
    $totalGb = $totalBytes > 0 ? round($totalBytes / $gbDiv, 2) : (is_numeric($inv['Volume'] ?? null) ? (float) $inv['Volume'] : 0.0);
    $usedGb = $usedBytes > 0 ? round($usedBytes / $gbDiv, 2) : 0.0;
    $remGb = $totalGb > 0 ? max(0.0, round($totalGb - $usedGb, 2)) : 0.0;
    $pct = $totalGb > 0 ? min(100.0, round(($usedGb / $totalGb) * 100, 1)) : 0.0;

    $expireTs = is_numeric($live['expire'] ?? null) ? (int) $live['expire'] : 0;
    $daysLeft = ($expireTs > 0 && $expireTs > time()) ? (int) ceil(($expireTs - time()) / 86400) : 0;

    $subUrl = (string) ($live['subscription_url'] ?? '');
    if ($subUrl === '' && !empty($live['links']) && is_array($live['links'])) {
        $subUrl = (string) ($live['links'][0] ?? '');
    }

    $subapps = [];
    if (function_exists('subapp_apps_for') && function_exists('subapp_link') && strpos($subUrl, 'http') === 0) {
        foreach (subapp_apps_for($lang) as $app) {
            $subapps[] = [
                'id' => (string) $app['id'],
                'name' => (string) $app['name'],
                'icon' => '../subapp_assets/icons/' . rawurlencode((string) $app['icon']) . '.png',
                'accent' => (string) ($app['accent'] ?? '#3b82f6'),
                'url' => subapp_link((string) $inv['id_invoice'], (string) $app['id']),
            ];
        }
    }

    $onlineInfo = ma_format_online($live['online_at'] ?? null, $lang);

    return [
        'id_invoice' => (string) ($inv['id_invoice'] ?? ''),
        'username' => (string) ($inv['username'] ?? ''),
        'note' => (string) ($inv['note'] ?? ''),
        'product_name' => (string) ($inv['name_product'] ?? ''),
        'location' => (string) ($inv['Service_location'] ?? ''),
        'status' => $status,
        'is_online' => $onlineInfo['is_online'],
        'online_text' => $onlineInfo['online_text'],
        'used_gb' => $usedGb,
        'total_gb' => $totalGb,
        'remaining_gb' => $remGb,
        'unlimited' => ($totalGb <= 0),
        'percent' => $pct,
        'expire_ts' => $expireTs,
        'expire_date' => $expireTs > 0 ? ma_fmt_date($expireTs, $lang) : ($lang === 'fa' ? 'نامحدود' : 'Unlimited'),
        'days_left' => $daysLeft,
        'subscription_url' => $subUrl,
        'subapps' => $subapps,
    ];
}

// 1) Check activation flag first
$setting = select('setting', '*', null, null, 'select');
if (!is_array($setting) || (($setting['miniapp_status'] ?? 'offminiapp') !== 'onminiapp')) {
    ma_json(false, ['error' => 'disabled'], 503);
}

// 2) Authenticate Telegram WebApp initData
$rawBody = (string) file_get_contents('php://input');
$jsonBody = $rawBody !== '' ? (json_decode($rawBody, true) ?: []) : [];
$initData = (string) ($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? $jsonBody['initData'] ?? '');
$tgUser = ma_validate_init_data($initData, (string) ($APIKEY ?? ''));
if (!$tgUser) {
    ma_json(false, ['error' => 'unauthorized'], 401);
}

$uid = (string) $tgUser['id'];
$user = select('user', '*', 'id', $uid, 'select', ['cache' => false]);
if (!is_array($user)) {
    ma_json(false, ['error' => 'user_not_found'], 404);
}
if (($user['User_Status'] ?? '') === 'block') {
    ma_json(false, ['error' => 'blocked'], 403);
}

$lang = in_array($user['lang'] ?? '', ['fa', 'en'], true) ? (string) $user['lang'] : 'fa';
$action = (string) ($_GET['action'] ?? $jsonBody['action'] ?? 'bootstrap');

// Single-service live refresh
if ($action === 'service_refresh') {
    $invId = trim((string) ($_GET['id'] ?? $jsonBody['id'] ?? ''));
    if ($invId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invId)) {
        ma_json(false, ['error' => 'invalid_id'], 400);
    }
    $st = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ? LIMIT 1");
    $st->execute([$invId, $uid]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($inv)) {
        ma_json(false, ['error' => 'not_found'], 404);
    }
    ma_json(true, ['service' => ma_build_service_item($inv, $lang, true)]);
}

// Cryptographically verified Telegram contact sharing (ensures phone belongs to this account)
if ($action === 'verify_phone') {
    $contactResponse = (string) ($jsonBody['contact_response'] ?? '');
    $res = ma_validate_contact_response($contactResponse, (string) ($APIKEY ?? ''), $uid);
    if (empty($res['ok'])) {
        $err = (string) ($res['error'] ?? 'invalid_response');
        $status = ($err === 'contact_mismatch' || $err === 'invalid_signature') ? 403 : 400;
        ma_json(false, ['error' => $err], $status);
    }
    $phoneDigits = (string) $res['phone'];
    if (
        function_exists('feature_value')
        && feature_value('get_number', $lang, $setting['get_number'] ?? '') === 'onAuthenticationphone'
        && function_exists('phone_matches_lang')
        && !phone_matches_lang($phoneDigits, $lang)
    ) {
        $prefixes = function_exists('phone_prefixes_for_lang') ? phone_prefixes_for_lang($lang) : [];
        ma_json(false, ['error' => 'invalid_country', 'prefixes' => $prefixes], 422);
    }
    update('user', 'number', $phoneDigits, 'id', $uid);
    ma_json(true, ['phone' => $phoneDigits]);
}

// Persist user language preference (FA / EN) from Mini App using Ciro's
// multi-currency wallet switcher so balances never cross currencies.
if ($action === 'set_lang') {
    $newLang = strtolower(trim((string) ($jsonBody['lang'] ?? $_GET['lang'] ?? '')));
    if (!in_array($newLang, ['fa', 'en'], true)) {
        ma_json(false, ['error' => 'invalid_lang'], 400);
    }
    if (function_exists('wallet_switch_lang')) {
        wallet_switch_lang($uid, $newLang);
    } else {
        update('user', 'lang', $newLang, 'id', $uid);
    }
    ma_json(true, ['lang' => $newLang]);
}

// Revoke / reset subscription link for a service owned by this user
if ($action === 'revoke_sub') {
    $invId = trim((string) ($jsonBody['id'] ?? $_GET['id'] ?? ''));
    if ($invId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invId)) {
        ma_json(false, ['error' => 'invalid_id'], 400);
    }
    $st = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ? LIMIT 1");
    $st->execute([$invId, $uid]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($inv)) {
        ma_json(false, ['error' => 'not_found'], 404);
    }
    try {
        $mp = new ManagePanel();
        $out = $mp->Revoke_sub((string) ($inv['Service_location'] ?? ''), (string) ($inv['username'] ?? ''));
        if (!is_array($out) || (($out['status'] ?? '') === 'Unsuccessful')) {
            ma_json(false, ['error' => 'revoke_failed'], 502);
        }
    } catch (Throwable $e) {
        error_log('ma_revoke_sub: ' . $e->getMessage());
        ma_json(false, ['error' => 'revoke_failed'], 502);
    }
    $cacheKey = ($inv['Service_location'] ?? '') . '|' . ($inv['username'] ?? '');
    ma_cache_delete($cacheKey);
    $fresh = ma_build_service_item($inv, $lang, true);
    if ($fresh['subscription_url'] === '' && !empty($out['subscription_url'])) {
        $fresh['subscription_url'] = (string) $out['subscription_url'];
    }
    ma_json(true, ['service' => $fresh]);
}

// =========================================================================
// Reseller-only endpoints (strict server-side check: agent IN ('n', 'n2'))
// =========================================================================
function ma_require_reseller(array $user): string
{
    $tier = (string) ($user['agent'] ?? 'f');
    if (!in_array($tier, ['n', 'n2'], true)) {
        ma_json(false, ['error' => 'reseller_only'], 403);
    }
    return $tier;
}

function ma_reseller_discount_price(float $basePrice, array $user): float
{
    $disc = max(0.0, min(100.0, (float) ($user['pricediscount'] ?? 0)));
    if ($disc > 0) {
        return max(0.0, round($basePrice - ($basePrice * $disc / 100.0)));
    }
    return max(0.0, round($basePrice));
}

function ma_currency_info(string $lang): array
{
    $code = function_exists('currency_for_lang') ? (string) currency_for_lang($lang) : ($lang === 'en' ? 'USD' : 'IRT');
    $meta = function_exists('currency_get') ? currency_get($code) : null;
    $label = is_array($meta) && !empty($meta['symbol']) ? (string) $meta['symbol'] : ($code === 'IRT' ? ($lang === 'fa' ? 'تومان' : 'IRT') : $code);
    $decimals = is_array($meta) ? (int) ($meta['decimals'] ?? 0) : ($code === 'IRT' ? 0 : 2);
    return ['code' => $code, 'label' => $label, 'decimals' => $decimals];
}

function ma_reseller_hidden_panels(string $uid): array
{
    global $pdo;
    $hidden = [];
    try {
        $st = $pdo->prepare("SELECT hide_panel FROM botsaz WHERE id_user = ? LIMIT 1");
        $st->execute([$uid]);
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $arr = json_decode($raw, true);
            if (is_array($arr)) {
                foreach ($arr as $p) {
                    if (is_string($p) && trim($p) !== '') {
                        $hidden[trim($p)] = true;
                    }
                }
            }
        }
    } catch (Throwable $e) {
    }
    return $hidden;
}

function ma_panel_allowed_for_reseller(array $panelRow, string $tier, string $lang, array $hiddenPanels): bool
{
    $name = trim((string) ($panelRow['name_panel'] ?? ''));
    if ($name === '' || isset($hiddenPanels[$name])) {
        return false;
    }
    $stRaw = strtolower(trim((string) ($panelRow['status'] ?? 'active')));
    if (in_array($stRaw, ['deactive', 'disabled', 'off', '0'], true)) {
        return false;
    }
    $pAgent = trim((string) ($panelRow['agent'] ?? 'all'));
    if ($pAgent !== '' && $pAgent !== 'all' && $pAgent !== $tier) {
        return false;
    }
    $pLang = trim((string) ($panelRow['lang'] ?? 'all'));
    if ($pLang !== '' && $pLang !== 'all' && !in_array($lang, array_map('trim', explode(',', $pLang)), true)) {
        return false;
    }
    return true;
}

function ma_product_hidden_on_panel(array $productRow, string $panelName): bool
{
    $raw = (string) ($productRow['hide_panel'] ?? '');
    if ($raw === '' || $raw === '{}' || $raw === '[]') {
        return false;
    }
    $arr = json_decode($raw, true);
    return is_array($arr) && in_array($panelName, $arr, true);
}

function ma_reseller_custom_spec(array $panelRow, array $user, string $lang): ?array
{
    $tier = ma_require_reseller($user);
    $panelName = (string) ($panelRow['name_panel'] ?? '');
    if ($panelName === '' || ($panelRow['type'] ?? '') === 'Manualsale') {
        return null;
    }

    // Respect Ciro's rule: custom volume is ONLY offered when explicitly enabled
    // by the admin in cvol.php for this panel, reseller tier, and language.
    if (function_exists('cvol_cfg') && function_exists('cvol_rate')) {
        $c = cvol_cfg($panelRow);
        if (!empty($c['on']) && !empty($c['levels'][$tier]) && !empty($c['langs'][$lang]['show'])) {
            $rg = (float) (cvol_rate($c, $lang, 'gb', $tier) ?? 0);
            $rd = (float) (cvol_rate($c, $lang, 'day', $tier) ?? 0);
            if ($rg > 0 || $rd > 0) {
                $dayMin = max(1, (int) ($c['day']['min'] ?? 30));
                $dayMax = max($dayMin, (int) ($c['day']['max'] ?? 90));
                $dayDefault = max($dayMin, min($dayMax, (int) ($c['day']['default'] ?? 30)));
                return [
                    'source' => 'cvol',
                    'mode' => 'vol',
                    'vol_min' => max(1, (int) ($c['vol']['min'] ?? 5)),
                    'vol_max' => max(10, (int) ($c['vol']['max'] ?? 500)),
                    'day_min' => $dayMin,
                    'day_max' => $dayMax,
                    'days_default' => $dayDefault,
                    'rate_gb' => $rg,
                    'rate_day' => $rd,
                    'tiers' => (array) ($c['tiers'] ?? []),
                    'sale_pct' => function_exists('cvol_sale_pct') ? (int) cvol_sale_pct($c) : 0,
                    'round_step' => (float) ($c['langs'][$lang]['round'] ?? ($lang === 'fa' ? 1000 : 0)),
                    'brackets' => [],
                ];
            }
        }
    }
    return null;
}

function ma_reseller_custom_quote(array $spec, int $gb, int $days, string $lang): ?array
{
    $min = (int) ($spec['vol_min'] ?? 5);
    $max = (int) ($spec['vol_max'] ?? 500);
    $dMin = max(1, (int) ($spec['day_min'] ?? 1));
    $dMax = max($dMin, (int) ($spec['day_max'] ?? 365));
    if ($gb < $min || $gb > $max || $days < $dMin || $days > $dMax) {
        return null;
    }
    $roundStep = (float) ($spec['round_step'] ?? ($lang === 'fa' ? 1000.0 : 0.0));

    if (($spec['source'] ?? '') === 'cvol') {
        $rg = (float) ($spec['rate_gb'] ?? 0);
        $rd = (float) ($spec['rate_day'] ?? 0);
        if ($rg <= 0 && $rd <= 0) {
            return null;
        }
        $tierPct = 0;
        foreach ((array) ($spec['tiers'] ?? []) as $pair) {
            if (is_array($pair) && isset($pair[0], $pair[1]) && $gb >= (int) $pair[0]) {
                $tierPct = (int) $pair[1];
            }
        }
        $sum = $gb * $rg * (100 - $tierPct) / 100.0 + $days * $rd;
        $salePct = (int) ($spec['sale_pct'] ?? 0);
        if ($salePct > 0) {
            $sum = $sum * (100 - $salePct) / 100.0;
        }
        $price = $roundStep > 0 ? (ceil($sum / $roundStep) * $roundStep) : round($sum, 2);
        if ($price <= 0) {
            return null;
        }
        return [
            'price' => (float) $price,
            'gb' => $gb,
            'days' => $days,
            'unit_rate' => round($price / $gb, 2),
        ];
    }
    return null;
}

function ma_reseller_catalog_data(array $user, string $lang): array
{
    global $pdo;
    $tier = ma_require_reseller($user);
    $hiddenPanels = ma_reseller_hidden_panels((string) ($user['id'] ?? ''));
    $panels = [];
    try {
        $pSt = $pdo->query("SELECT * FROM marzban_panel ORDER BY name_panel ASC");
        foreach ($pSt ? ($pSt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $p) {
            if (!ma_panel_allowed_for_reseller($p, $tier, $lang, $hiddenPanels)) {
                continue;
            }
            $name = (string) ($p['name_panel'] ?? '');
            $panels[] = [
                'name' => $name,
                'type' => (string) ($p['type'] ?? ''),
                'cvol' => ma_reseller_custom_spec($p, $user, $lang),
            ];
        }
    } catch (Throwable $e) {
        error_log('ma_reseller_catalog panels: ' . $e->getMessage());
    }

    $products = [];
    try {
        $prSql = "SELECT code_product, name_product, price_product, Volume_constraint, Service_time, Location, hide_panel
                  FROM product
                  WHERE agent = ?
                    AND (FIND_IN_SET(?, lang) OR lang = 'all' OR lang IS NULL OR lang = '')
                  ORDER BY CAST(Volume_constraint AS DECIMAL(18,2)) ASC, CAST(Service_time AS UNSIGNED) ASC, CAST(price_product AS DECIMAL(18,2)) ASC";
        $prSt = $pdo->prepare($prSql);
        $prSt->execute([$tier, $lang]);
        $prRows = $prSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($prRows as $pr) {
            $base = (float) ($pr['price_product'] ?? 0);
            $final = ma_reseller_discount_price($base, $user);
            $hp = json_decode((string) ($pr['hide_panel'] ?? ''), true);
            $products[] = [
                'code' => (string) ($pr['code_product'] ?? ''),
                'name' => (string) ($pr['name_product'] ?? ''),
                'base_price' => $base,
                'price' => $final,
                'volume_gb' => (float) ($pr['Volume_constraint'] ?? 0),
                'days' => (int) ($pr['Service_time'] ?? 0),
                'location' => (string) ($pr['Location'] ?? '/all'),
                'hide_panel' => is_array($hp) ? array_values($hp) : [],
            ];
        }
    } catch (Throwable $e) {
        error_log('ma_reseller_catalog products: ' . $e->getMessage());
    }

    return ['panels' => $panels, 'products' => $products];
}

if ($action === 'reseller_catalog') {
    $tier = ma_require_reseller($user);
    ma_json(true, ma_reseller_catalog_data($user, $lang) + [
        'balance' => (float) ($user['Balance'] ?? 0),
        'tier' => $tier,
        'discount_pct' => (float) ($user['pricediscount'] ?? 0),
    ]);
}

if ($action === 'reseller_create') {
    $tier = ma_require_reseller($user);
    $mode = strtolower(trim((string) ($jsonBody['mode'] ?? 'plan')));
    if (!in_array($mode, ['plan', 'custom'], true)) {
        $mode = 'plan';
    }
    $qty = (int) ($jsonBody['qty'] ?? 1);
    if ($qty < 1 || $qty > 50) {
        ma_json(false, ['error' => 'invalid_qty', 'min' => 1, 'max' => 50], 400);
    }
    if ($qty > 1 && function_exists('set_time_limit')) {
        @set_time_limit(120);
    }
    $panelName = trim((string) ($jsonBody['panel'] ?? ''));
    $codeProduct = trim((string) ($jsonBody['code_product'] ?? ''));
    $customerNote = trim((string) ($jsonBody['note'] ?? ''));
    $customSuffix = strtolower(trim((string) ($jsonBody['username'] ?? '')));

    if ($panelName === '') {
        ma_json(false, ['error' => 'missing_fields'], 400);
    }
    if ($customSuffix !== '' && !preg_match('/^[a-z0-9_]{3,20}$/', $customSuffix)) {
        ma_json(false, ['error' => 'invalid_username'], 400);
    }
    if (function_exists('mb_substr')) {
        $customerNote = mb_substr($customerNote, 0, 80, 'UTF-8');
    } else {
        $customerNote = substr($customerNote, 0, 80);
    }

    $panelRow = select('marzban_panel', '*', 'name_panel', $panelName, 'select');
    $hiddenPanels = ma_reseller_hidden_panels($uid);
    if (!is_array($panelRow) || empty($panelRow['name_panel']) || !ma_panel_allowed_for_reseller($panelRow, $tier, $lang, $hiddenPanels)) {
        ma_json(false, ['error' => 'panel_not_found'], 403);
    }

    $basePrice = 0.0;
    $volGb = 0.0;
    $days = 0;
    $prodDisplayName = '';
    $panelCodeProduct = '';

    if ($mode === 'custom') {
        $reqGb = (int) ($jsonBody['gb'] ?? 0);
        $spec = ma_reseller_custom_spec($panelRow, $user, $lang);
        if (!is_array($spec)) {
            ma_json(false, ['error' => 'custom_unavailable'], 400);
        }
        $reqDays = (int) ($jsonBody['days'] ?? ($spec['days_default'] ?? 30));
        $quote = ma_reseller_custom_quote($spec, $reqGb, $reqDays, $lang);
        if (!is_array($quote)) {
            ma_json(false, ['error' => 'invalid_custom_spec'], 400);
        }
        $basePrice = (float) ($quote['price'] ?? 0);
        $volGb = (float) $quote['gb'];
        $days = (int) $quote['days'];
        $prodDisplayName = $lang === 'fa' ? "حجم دلخواه {$reqGb} گیگ ({$days} روزه)" : "Custom {$reqGb} GB ({$days}d)";
        $panelCodeProduct = 'customvolume';
    } else {
        if ($codeProduct === '') {
            ma_json(false, ['error' => 'missing_fields'], 400);
        }
        $pSt = $pdo->prepare(
            "SELECT * FROM product
             WHERE code_product = ?
               AND agent = ?
               AND (Location = ? OR Location = '/all')
               AND (FIND_IN_SET(?, lang) OR lang = 'all' OR lang IS NULL OR lang = '')
             LIMIT 1"
        );
        $pSt->execute([$codeProduct, $tier, $panelName, $lang]);
        $product = $pSt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($product) || ma_product_hidden_on_panel($product, $panelName)) {
            ma_json(false, ['error' => 'product_not_found'], 404);
        }
        $basePrice = (float) ($product['price_product'] ?? 0);
        $volGb = (float) ($product['Volume_constraint'] ?? 0);
        $days = (int) ($product['Service_time'] ?? 0);
        $prodDisplayName = (string) ($product['name_product'] ?? '');
        $panelCodeProduct = $codeProduct;
    }

    // Atomic balance check + lock + total deduction BEFORE panel calls (prevents race/double-spend)
    $unitPrice = 0.0;
    $totalPrice = 0.0;
    $newBalance = 0.0;
    try {
        $pdo->beginTransaction();
        $uLock = $pdo->prepare("SELECT Balance, maxbuyagent, pricediscount, agent FROM user WHERE id = ? FOR UPDATE");
        $uLock->execute([$uid]);
        $lockedUser = $uLock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser) || !in_array((string) ($lockedUser['agent'] ?? 'f'), ['n', 'n2'], true)) {
            $pdo->rollBack();
            ma_json(false, ['error' => 'reseller_only'], 403);
        }
        $unitPrice = ma_reseller_discount_price($basePrice, $lockedUser);
        $totalPrice = $unitPrice * $qty;
        $curBal = (float) ($lockedUser['Balance'] ?? 0);
        $creditFloor = ($lockedUser['agent'] === 'n2' && (int) ($lockedUser['maxbuyagent'] ?? 0) > 0)
            ? -((float) $lockedUser['maxbuyagent'])
            : 0.0;
        if (($curBal - $totalPrice) < $creditFloor) {
            $pdo->rollBack();
            ma_json(false, [
                'error' => 'insufficient_balance',
                'required' => $totalPrice,
                'unit_price' => $unitPrice,
                'qty' => $qty,
                'balance' => $curBal,
            ], 402);
        }
        $upd = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ?");
        $upd->execute([$totalPrice, $uid]);
        $pdo->commit();
        $newBalance = $curBal - $totalPrice;
        if (function_exists('clearSelectCache')) {
            clearSelectCache('user');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('ma_reseller_create lock: ' . $e->getMessage());
        ma_json(false, ['error' => 'db_error'], 500);
    }

    // Create 1..qty unified links on VPN panel using Ciro's username conventions
    // and refund any failed item automatically
    $cleanCustom = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($user['namecustom'] ?? ''));
    $basePrefix = ($cleanCustom !== '' ? strtolower(substr($cleanCustom, 0, 10)) : 'u' . substr(preg_replace('/\D+/', '', $uid), -4)) . '_';
    $batchTag = $customSuffix !== '' ? $customSuffix : substr(bin2hex(random_bytes(3)), 0, 5);
    $expireTs = $days > 0 ? strtotime("+{$days} days") : 0;
    $expireDisp = $expireTs > 0 ? ma_fmt_date($expireTs, $lang) : ($lang === 'fa' ? 'نامحدود' : 'Unlimited');
    $datac = [
        'expire' => $expireTs > 0 ? $expireTs : 0,
        'data_limit' => (int) round($volGb * 1073741824),
        'from_id' => $uid,
        'username' => (string) ($user['username'] ?? ''),
        'type' => 'buyomdh',
    ];

    $createdItems = [];
    $failedCount = 0;
    $mp = new ManagePanel();
    $notifs = json_encode(['volume' => false, 'time' => false]);
    $ins = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)");

    for ($i = 1; $i <= $qty; $i++) {
        $accUser = $qty === 1
            ? ($customSuffix !== '' ? ($basePrefix . $customSuffix) : ($basePrefix . substr(bin2hex(random_bytes(3)), 0, 6)))
            : ($basePrefix . $batchTag . '_' . $i);
        try {
            $chk = $mp->DataUser($panelName, $accUser);
            if (is_array($chk) && !empty($chk['username'])) {
                $accUser .= '_' . random_int(100, 999);
            }
            $out = $mp->createUser($panelName, $panelCodeProduct, $accUser, $datac);
            if (!is_array($out) || empty($out['username'])) {
                $failedCount++;
                continue;
            }
        } catch (Throwable $e) {
            error_log('ma_reseller_create panel #' . $i . ': ' . $e->getMessage());
            $failedCount++;
            continue;
        }

        $invId = bin2hex(random_bytes(4));
        $nowTs = time();
        $itemNote = ($qty > 1 && $customerNote !== '') ? ($customerNote . ' #' . $i) : $customerNote;
        try {
            $ins->execute([
                $uid, $invId, $accUser, (string) $nowTs, $panelName,
                $prodDisplayName, (string) $unitPrice,
                (string) $volGb, (string) $days, $itemNote, $notifs,
            ]);
            if ($mode === 'custom' && function_exists('cvol_mark_invoice')) {
                cvol_mark_invoice($invId);
            }
        } catch (Throwable $e) {
            error_log('ma_reseller_create invoice #' . $i . ': ' . $e->getMessage());
        }

        $subUrl = (string) ($out['subscription_url'] ?? '');
        if ($subUrl === '' && !empty($out['links']) && is_array($out['links'])) {
            $subUrl = (string) ($out['links'][0] ?? '');
        }
        $createdItems[] = [
            'id_invoice' => $invId,
            'username' => $accUser,
            'note' => $itemNote,
            'product_name' => $prodDisplayName,
            'location' => $panelName,
            'volume_gb' => $volGb,
            'days' => $days,
            'price' => $unitPrice,
            'subscription_url' => $subUrl,
            'expire_date' => $expireDisp,
        ];
    }

    if ($failedCount > 0) {
        $refundAmt = $failedCount * $unitPrice;
        try {
            $ref = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
            $ref->execute([$refundAmt, $uid]);
            $newBalance += $refundAmt;
            if (function_exists('clearSelectCache')) {
                clearSelectCache('user');
            }
        } catch (Throwable $e) {
            error_log('ma_reseller_create refund: ' . $e->getMessage());
        }
    }

    if (empty($createdItems)) {
        if (!empty($setting['Channel_Report']) && function_exists('telegram')) {
            try {
                $errTopic = select('topicid', 'idreport', 'report', 'errorreport', 'select');
                $eParams = [
                    'chat_id' => $setting['Channel_Report'],
                    'text' => "❌ <b>خطا در ساخت سرویس مینی‌اپ (نماینده)</b>\n👤 نماینده: <code>{$uid}</code>\n🧩 پنل: <b>" . htmlspecialchars($panelName) . "</b>\n📦 محصول: " . htmlspecialchars($prodDisplayName) . "\n🔢 تعداد درخواستی: {$qty}\n💰 مبلغ به کیف‌پول برگشت داده شد.",
                    'parse_mode' => 'HTML',
                ];
                if (is_array($errTopic) && !empty($errTopic['idreport'])) {
                    $eParams['message_thread_id'] = (int) $errTopic['idreport'];
                }
                telegram('sendmessage', $eParams);
            } catch (Throwable $e) {
            }
        }
        ma_json(false, ['error' => 'panel_create_failed'], 502);
    }

    $freshUser = select('user', '*', 'id', $uid, 'select', ['cache' => false]);
    $resSnap = (is_array($freshUser) && function_exists('rrule_reseller_snapshot')) ? rrule_reseller_snapshot($freshUser) : null;
    $createdCount = count($createdItems);
    $spentTotal = $createdCount * $unitPrice;

    // Best-effort purchase report to Ciro's report group (status-reports.md)
    if (!empty($setting['Channel_Report']) && function_exists('telegram')) {
        try {
            $buyTopic = select('topicid', 'idreport', 'report', 'reportbuy', 'select');
            $curInfo = ma_currency_info($lang);
            $priceFmt = function_exists('money') ? money($spentTotal, $curInfo['code']) : (number_format($spentTotal) . ' ' . $curInfo['label']);
            $balFmt = function_exists('money') ? money($newBalance, $curInfo['code']) : (number_format($newBalance) . ' ' . $curInfo['label']);
            $uShow = !empty($user['username']) && !in_array(strtolower((string) $user['username']), ['none', 'not_username'], true)
                ? '@' . htmlspecialchars((string) $user['username'])
                : '<code>' . htmlspecialchars($uid) . '</code>';
            $repText = "🛍 <b>خرید نماینده از مینی‌اپ</b>\n"
                . "👤 نماینده: {$uShow} (<code>{$uid}</code>)\n"
                . "🧩 پنل: <b>" . htmlspecialchars($panelName) . "</b>\n"
                . "📦 محصول: <b>" . htmlspecialchars($prodDisplayName) . "</b> × {$createdCount}" . ($failedCount > 0 ? " (ناموفق/ریفاند: {$failedCount})" : '') . "\n"
                . "💰 مبلغ کل: <b>{$priceFmt}</b>\n"
                . "👛 مانده کیف‌پول: <b>{$balFmt}</b>\n"
                . "🆔 اولین فاکتور: <code>" . htmlspecialchars((string) $createdItems[0]['id_invoice']) . "</code>";
            $rParams = [
                'chat_id' => $setting['Channel_Report'],
                'text' => $repText,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '⚙️ مدیریت کاربر', 'callback_data' => 'manageuser_' . $uid]]]], JSON_UNESCAPED_UNICODE),
            ];
            if (is_array($buyTopic) && !empty($buyTopic['idreport'])) {
                $rParams['message_thread_id'] = (int) $buyTopic['idreport'];
            }
            telegram('sendmessage', $rParams);
        } catch (Throwable $e) {
            error_log('ma_reseller_create report: ' . $e->getMessage());
        }
    }

    ma_json(true, [
        'balance' => $newBalance,
        'qty_requested' => $qty,
        'qty_created' => $createdCount,
        'qty_failed' => $failedCount,
        'unit_price' => $unitPrice,
        'total_price' => $createdCount * $unitPrice,
        'total_gb' => round($createdCount * $volGb, 2),
        'created' => $createdItems[0],
        'items' => $createdItems,
        'reseller' => $resSnap ? [
            'tier' => $resSnap['tier'],
            'quota_active' => $resSnap['quota_active'],
            'exempt' => $resSnap['exempt'],
            'sold_gb' => $resSnap['sold_gb'],
            'min_gb' => $resSnap['min_gb'],
            'percent' => $resSnap['percent'],
            'days_left' => $resSnap['days_left'],
            'end_date' => ma_fmt_date($resSnap['period_end'], $lang),
            'status' => $resSnap['status'],
        ] : null,
    ]);
}

// Bootstrap full dashboard payload
$force = !empty($_GET['refresh']);
$st = $pdo->prepare("SELECT * FROM invoice
    WHERE id_user = ?
      AND LOWER(COALESCE(Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin')
    ORDER BY CAST(time_sell AS UNSIGNED) DESC
    LIMIT 40");
$st->execute([$uid]);
$invoices = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

$services = [];
$orders = [];
$activeCount = 0;
$expiringSoon = 0;
$totalRemGb = 0.0;

foreach ($invoices as $idx => $inv) {
    $orders[] = [
        'id_invoice' => (string) ($inv['id_invoice'] ?? ''),
        'product_name' => (string) ($inv['name_product'] ?? ''),
        'location' => (string) ($inv['Service_location'] ?? ''),
        'price' => (float) ($inv['price_product'] ?? 0),
        'volume' => (string) ($inv['Volume'] ?? ''),
        'status' => (string) ($inv['Status'] ?? ''),
        'date' => ma_fmt_date($inv['time_sell'] ?? 0, $lang),
    ];
    if ($idx < 20) {
        $svc = ma_build_service_item($inv, $lang, $force && $idx < 8);
        $services[] = $svc;
        if ($svc['status'] === 'active' || $svc['status'] === 'on_hold') {
            $activeCount++;
            if (!$svc['unlimited']) {
                $totalRemGb += (float) $svc['remaining_gb'];
            }
            if ($svc['expire_ts'] > 0 && $svc['days_left'] > 0 && $svc['days_left'] <= 3) {
                $expiringSoon++;
            }
        }
    }
}

// Latest payments
$pst = $pdo->prepare("SELECT id_order, price, Payment_Method, payment_Status, time
    FROM Payment_report
    WHERE id_user = ?
    ORDER BY id DESC
    LIMIT 25");
$pst->execute([$uid]);
$payments = [];
foreach ($pst->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
    $tRaw = (string) ($p['time'] ?? '');
    $ts = ctype_digit($tRaw) ? (int) $tRaw : (strtotime(str_replace('/', '-', $tRaw)) ?: 0);
    $payments[] = [
        'id_order' => (string) ($p['id_order'] ?? ''),
        'price' => (float) ($p['price'] ?? 0),
        'method' => (string) ($p['Payment_Method'] ?? ''),
        'status' => strtolower((string) ($p['payment_Status'] ?? '')),
        'date' => ma_fmt_date($ts, $lang),
    ];
}

// Reseller minimum-sales snapshot + discount/credit metadata if active reseller
$reseller = null;
if (in_array((string) ($user['agent'] ?? 'f'), ['n', 'n2'], true) && function_exists('rrule_reseller_snapshot')) {
    $snap = rrule_reseller_snapshot($user);
    $reseller = [
        'tier' => $snap['tier'],
        'quota_active' => $snap['quota_active'],
        'exempt' => $snap['exempt'],
        'sold_gb' => $snap['sold_gb'],
        'min_gb' => $snap['min_gb'],
        'percent' => $snap['percent'],
        'days_left' => $snap['days_left'],
        'end_date' => ma_fmt_date($snap['period_end'], $lang),
        'status' => $snap['status'],
        'discount_pct' => (float) ($user['pricediscount'] ?? 0),
        'credit_limit' => (float) ($user['maxbuyagent'] ?? 0),
    ];
}

$logoPath = __DIR__ . '/assets/bot_logo.jpg';
$hasLogo = (($setting['miniapp_bot_logo'] ?? '0') === '1') && is_file($logoPath);
$botUname = function_exists('camp_bot_username')
    ? camp_bot_username()
    : ltrim(trim((string) ($usernamebot ?? '')), '@');
$displayName = trim((string) ($tgUser['first_name'] ?? '') . ' ' . (string) ($tgUser['last_name'] ?? ''));
if ($displayName === '') {
    $displayName = trim((string) ($user['first_name'] ?? $user['namecustom'] ?? ''));
}
if ($displayName === '' || $displayName === 'none') {
    $displayName = (string) ($user['username'] ?? $uid);
}
$rawPhone = trim((string) ($user['number'] ?? ''));
$phone = ($rawPhone !== '' && !in_array(strtolower($rawPhone), ['none', 'null'], true)) ? $rawPhone : '';
$referralLink = $botUname !== '' ? ('https://t.me/' . $botUname . '?start=' . $uid) : '';

// Fetch invited referrals list (username if set, otherwise numeric Telegram ID)
$referrals = [];
$invitedTotal = 0;
try {
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE (affiliates = ? OR aff_rw = ?) AND id != ?");
    $cntSt->execute([$uid, $uid, $uid]);
    $invitedTotal = (int) $cntSt->fetchColumn();

    $refSt = $pdo->prepare("SELECT id, username, register FROM user WHERE (affiliates = ? OR aff_rw = ?) AND id != ? ORDER BY CAST(register AS UNSIGNED) DESC LIMIT 50");
    $refSt->execute([$uid, $uid, $uid]);
    $refRows = $refSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    try {
        $cntSt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE affiliates = ? AND id != ?");
        $cntSt->execute([$uid, $uid]);
        $invitedTotal = (int) $cntSt->fetchColumn();

        $refSt = $pdo->prepare("SELECT id, username, register FROM user WHERE affiliates = ? AND id != ? ORDER BY CAST(register AS UNSIGNED) DESC LIMIT 50");
        $refSt->execute([$uid, $uid]);
        $refRows = $refSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e2) {
        $refRows = [];
    }
}
foreach ($refRows as $rRow) {
    $ru = trim((string) ($rRow['username'] ?? ''));
    $hasRu = ($ru !== '' && !in_array(strtolower($ru), ['none', 'null'], true));
    $rId = (string) ($rRow['id'] ?? '');
    $referrals[] = [
        'id' => $rId,
        'username' => $hasRu ? ltrim($ru, '@') : '',
        'label' => $hasRu ? ('@' . ltrim($ru, '@')) : $rId,
        'date' => ma_fmt_date($rRow['register'] ?? 0, $lang),
    ];
}
$referralsCount = max((int) ($user['affiliatescount'] ?? 0), $invitedTotal);

$rawSupport = trim((string) ($setting['id_support'] ?? ''));
$supportUrl = '';
if ($rawSupport !== '' && !in_array(strtolower($rawSupport), ['none', 'null'], true)) {
    if (preg_match('/^https?:\/\//i', $rawSupport)) {
        $supportUrl = $rawSupport;
    } else {
        $cleanSup = ltrim($rawSupport, '@');
        if ($cleanSup !== '' && preg_match('/^[A-Za-z0-9_]{3,64}$/', $cleanSup)) {
            $supportUrl = 'https://t.me/' . $cleanSup;
        }
    }
}
if ($supportUrl === '' && $botUname !== '') {
    $supportUrl = 'https://t.me/' . $botUname . '?start=support';
}

$curInfo = ma_currency_info($lang);
$defaultBrand = $botUname !== '' ? ('@' . $botUname) : 'Ciro';
ma_json(true, [
    'brand' => [
        'name' => !empty($setting['miniapp_bot_name']) ? (string) $setting['miniapp_bot_name'] : $defaultBrand,
        'theme' => in_array((string) ($setting['miniapp_theme'] ?? 'royal'), ['royal', 'gold', 'azure', 'wealth', 'crimson', 'ocean', 'noir'], true) ? (string) $setting['miniapp_theme'] : 'royal',
        'has_logo' => $hasLogo,
        'logo_url' => $hasLogo ? ('assets/bot_logo.jpg?v=' . (int) @filemtime($logoPath)) : '',
        'bot_username' => $botUname,
        'support_url' => $supportUrl,
    ],
    'profile' => [
        'id' => $uid,
        'name' => $displayName,
        'username' => (string) ($tgUser['username'] ?? ($user['username'] !== 'none' ? $user['username'] : '')),
        'photo_url' => (string) ($tgUser['photo_url'] ?? ''),
        'phone' => $phone,
        'referral_link' => $referralLink,
        'referrals_count' => $referralsCount,
        'referrals' => $referrals,
        'lang' => $lang,
        'currency_code' => $curInfo['code'],
        'currency_label' => $curInfo['label'],
        'currency_decimals' => $curInfo['decimals'],
        'balance' => (float) ($user['Balance'] ?? 0),
        'agent' => (string) ($user['agent'] ?? 'f'),
        'score' => (int) ($user['score'] ?? 0),
        'register_date' => ma_fmt_date($user['register'] ?? 0, $lang),
        'reseller' => $reseller,
    ],
    'summary' => [
        'active_count' => $activeCount,
        'total_count' => count($services),
        'expiring_soon_count' => $expiringSoon,
        'total_remaining_gb' => round($totalRemGb, 2),
    ],
    'services' => $services,
    'payments' => $payments,
    'orders' => $orders,
]);

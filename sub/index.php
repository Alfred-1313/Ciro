<?php
ini_set('display_errors', '0');
ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

$reqPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$parts = explode('/sub/', $reqPath, 2);
$token = trim((string) ($parts[1] ?? ''));
$token = trim($token, "/ \t\n\r\0\x0B");

if ($token === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $token)) {
    http_response_code(400);
    echo "Invalid subscription token.\n";
    exit;
}

try {
    $nameloc = select('invoice', '*', 'id_invoice', $token, 'select');
    if (!is_array($nameloc) || empty($nameloc['Service_location']) || empty($nameloc['username'])) {
        http_response_code(404);
        echo "Subscription not found.\n";
        exit;
    }
    $ManagePanel = new ManagePanel();
    $DataUserOut = $ManagePanel->DataUser((string) $nameloc['Service_location'], (string) $nameloc['username']);
    $links = is_array($DataUserOut) && is_array($DataUserOut['links'] ?? null) ? $DataUserOut['links'] : [];
    if (!$links) {
        http_response_code(404);
        echo "No active links available.\n";
        exit;
    }
    echo implode("\r\n", array_map('strval', $links)) . "\r\n";
} catch (Throwable $e) {
    error_log('sub/index.php: ' . $e->getMessage());
    http_response_code(500);
    echo "Temporary error. Please try again.\n";
}

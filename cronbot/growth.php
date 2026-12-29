<?php
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

// Periodic growth & reseller quota checks (registered in bot_cron_commands() with cron_heartbeat('growth'))
if (function_exists('rrule_cron_check')) {
    rrule_cron_check();
}
if (function_exists('growth_cron_run')) {
    growth_cron_run(false, 25);
}

<?php
/**
 * reseller_rules.php
 * 👑 قوانین نمایندگی:
 *   1) حداقل موجودی / اعتبار خرید برای فعال‌سازی نمایندگی (حالت اعتبار بدون کسر از کیف‌پول، یا حالت هزینه legacy)
 *   2) سهمیه فروش حجمی دوره‌ای (مثلاً ۳۰۰ گیگ در ۳۰ روز) با هشدار خودکار، تمدید دوره یا بازگشت به کاربر عادی
 */

if (!function_exists('rrule_ensure_schema')) {
    function rrule_ensure_schema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        global $pdo;
        if (!$pdo instanceof PDO) {
            return;
        }
        $done = true;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS reseller_tier_settings (
                tier VARCHAR(16) PRIMARY KEY,
                request_enabled TINYINT(1) NOT NULL DEFAULT 1,
                activation_mode VARCHAR(16) NOT NULL DEFAULT 'credit',
                min_activation_balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
                auto_activate TINYINT(1) NOT NULL DEFAULT 0,
                quota_enabled TINYINT(1) NOT NULL DEFAULT 0,
                quota_days INT UNSIGNED NOT NULL DEFAULT 30,
                quota_min_gb DECIMAL(12,2) NOT NULL DEFAULT 0,
                warn_days_before INT UNSIGNED NOT NULL DEFAULT 3,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS reseller_quota_state (
                id_user VARCHAR(100) PRIMARY KEY,
                tier VARCHAR(16) NOT NULL DEFAULT 'n',
                period_start INT UNSIGNED NOT NULL DEFAULT 0,
                period_end INT UNSIGNED NOT NULL DEFAULT 0,
                custom_min_gb DECIMAL(12,2) NULL DEFAULT NULL,
                custom_days INT UNSIGNED NULL DEFAULT NULL,
                exempt TINYINT(1) NOT NULL DEFAULT 0,
                warned_cycle_end INT UNSIGNED NOT NULL DEFAULT 0,
                cycles_passed INT UNSIGNED NOT NULL DEFAULT 0,
                last_checked_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0,
                INDEX idx_rr_period_end (period_end)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            if (function_exists('addFieldToTable')) {
                addFieldToTable('Requestagent', 'fee_paid', null, 'BIGINT NULL');
                addFieldToTable('reseller_tier_settings', 'low_credit_threshold', '0', 'BIGINT UNSIGNED');
                addFieldToTable('reseller_quota_state', 'low_credit_warned_at', '0', 'INT UNSIGNED');
            } else {
                $col = $pdo->query("SHOW COLUMNS FROM Requestagent LIKE 'fee_paid'");
                if ($col && $col->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE Requestagent ADD COLUMN fee_paid BIGINT NULL DEFAULT NULL");
                }
                $c2 = $pdo->query("SHOW COLUMNS FROM reseller_tier_settings LIKE 'low_credit_threshold'");
                if ($c2 && $c2->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE reseller_tier_settings ADD COLUMN low_credit_threshold BIGINT UNSIGNED NOT NULL DEFAULT 0");
                }
                $c3 = $pdo->query("SHOW COLUMNS FROM reseller_quota_state LIKE 'low_credit_warned_at'");
                if ($c3 && $c3->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE reseller_quota_state ADD COLUMN low_credit_warned_at INT UNSIGNED NOT NULL DEFAULT 0");
                }
            }

            $now = time();
            $legacyPrice = 0;
            try {
                $st = $pdo->query("SELECT agentreqprice FROM setting LIMIT 1");
                if ($st) {
                    $val = $st->fetchColumn();
                    if ($val !== false && is_numeric($val)) {
                        $legacyPrice = max(0, (int) $val);
                    }
                }
            } catch (Throwable $e) {
                $legacyPrice = 0;
            }

            // Preserve legacy 'fee' mode if existing shop already configured agentreqprice > 0
            $defaultMode = $legacyPrice > 0 ? 'fee' : 'credit';
            $seed = $pdo->prepare("INSERT IGNORE INTO reseller_tier_settings
                (tier, request_enabled, activation_mode, min_activation_balance, auto_activate, quota_enabled, quota_days, quota_min_gb, warn_days_before, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $seed->execute(['n', 1, $defaultMode, $legacyPrice, 0, 0, 30, 0, 3, $now]);
            $seed->execute(['n2', 0, $defaultMode, 0, 0, 0, 30, 0, 3, $now]);
        } catch (Throwable $e) {
            error_log('rrule_ensure_schema: ' . $e->getMessage());
        }
    }
}

// Ciro rule: new features ship OFF by default so existing shops' requestAgent
// behavior never changes until the admin explicitly enables reseller rules.
if (!function_exists('rrule_is_enabled')) {
    function rrule_is_enabled(): bool
    {
        global $pdo;
        if (array_key_exists('mz_rrule_master_enabled', $GLOBALS)) {
            return (bool) $GLOBALS['mz_rrule_master_enabled'];
        }
        try {
            $st = $pdo->prepare("SELECT value FROM shopSetting WHERE Namevalue = 'rrule_master_enabled' LIMIT 1");
            $st->execute();
            $val = $st->fetchColumn();
            $GLOBALS['mz_rrule_master_enabled'] = ($val !== false && (string) $val === '1');
            return $GLOBALS['mz_rrule_master_enabled'];
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('rrule_set_enabled')) {
    function rrule_set_enabled(bool $on): void
    {
        global $pdo;
        $v = $on ? '1' : '0';
        try {
            $st = $pdo->prepare("SELECT 1 FROM shopSetting WHERE Namevalue = 'rrule_master_enabled' LIMIT 1");
            $st->execute();
            if ($st->fetchColumn()) {
                $pdo->prepare("UPDATE shopSetting SET value = ? WHERE Namevalue = 'rrule_master_enabled'")->execute([$v]);
            } else {
                $pdo->prepare("INSERT INTO shopSetting (Namevalue, value) VALUES ('rrule_master_enabled', ?)")->execute([$v]);
            }
            $GLOBALS['mz_rrule_master_enabled'] = $on;
        } catch (Throwable $e) {
            error_log('rrule_set_enabled: ' . $e->getMessage());
        }
    }
}

if (!function_exists('rrule_test_service_name')) {
    function rrule_test_service_name(): string
    {
        global $textbotlang;
        $n = trim((string) ($textbotlang['common']['labels']['testServiceName'] ?? ''));
        return $n !== '' ? $n : 'سرویس تست';
    }
}

// Convert/format reseller threshold (stored in default shop currency) safely for a user's language
if (!function_exists('rrule_default_currency')) {
    function rrule_default_currency(): string
    {
        return function_exists('currency_default_code') ? (string) currency_default_code() : 'IRT';
    }
}

if (!function_exists('rrule_user_default_balance')) {
    function rrule_user_default_balance(array $userRow): float
    {
        $def = rrule_default_currency();
        if (function_exists('wallet_balances')) {
            $ws = wallet_balances($userRow);
            if (array_key_exists($def, $ws)) {
                return (float) $ws[$def];
            }
            return 0.0;
        }
        return (float) ($userRow['Balance'] ?? 0);
    }
}

if (!function_exists('rrule_tx')) {
    function rrule_tx($lang = null): array
    {
        if (function_exists('languagechange')) {
            $t = languagechange(null, $lang);
            if (is_array($t['users']['ResellerRules'] ?? null)) {
                return $t['users']['ResellerRules'];
            }
        }
        global $textbotlang;
        return is_array($textbotlang['users']['ResellerRules'] ?? null) ? $textbotlang['users']['ResellerRules'] : [];
    }
}

if (!function_exists('rrule_adm_tx')) {
    function rrule_adm_tx($lang = null): array
    {
        if (function_exists('languagechange')) {
            $t = languagechange(null, $lang);
            if (is_array($t['Admin']['ResellerRules'] ?? null)) {
                return $t['Admin']['ResellerRules'];
            }
        }
        global $textbotlang;
        return is_array($textbotlang['Admin']['ResellerRules'] ?? null) ? $textbotlang['Admin']['ResellerRules'] : [];
    }
}

if (!function_exists('rrule_panel_tx')) {
    function rrule_panel_tx($lang = null): array
    {
        if (function_exists('languagechange')) {
            $t = languagechange(null, $lang);
            if (is_array($t['panel'] ?? null)) {
                return $t['panel'];
            }
        }
        global $textbotlang;
        return is_array($textbotlang['panel'] ?? null) ? $textbotlang['panel'] : [];
    }
}

if (!function_exists('rrule_tier_label')) {
    function rrule_tier_label(string $tier, $lang = null): string
    {
        $tx = rrule_tx($lang);
        if ($tier === 'n2') {
            return (string) ($tx['tierN2'] ?? 'نماینده سطح ۲ (n2)');
        }
        return (string) ($tx['tierN'] ?? 'نماینده سطح ۱ (n)');
    }
}

if (!function_exists('rrule_format_gb')) {
    function rrule_format_gb($gb): string
    {
        $val = round((float) $gb, 2);
        if (abs($val - round($val)) < 0.005) {
            return number_format((int) round($val));
        }
        $s = number_format($val, 2, '.', ',');
        return rtrim(rtrim($s, '0'), '.');
    }
}

if (!function_exists('rrule_format_money')) {
    function rrule_format_money($amount, $lang = null): string
    {
        $amt = max(0, (float) $amount);
        // Reseller tier thresholds are stored in the shop's primary currency, so
        // always format with the primary currency (never display 3,000,000 Toman as $3,000,000!).
        $defCur = rrule_default_currency();
        if (function_exists('money')) {
            return money($amt, $defCur, true);
        }
        return number_format($amt) . ' تومان';
    }
}

if (!function_exists('rrule_format_date')) {
    function rrule_format_date(int $ts, $lang = 'fa'): string
    {
        if ($ts <= 0) {
            return '—';
        }
        if (function_exists('jdate') && ($lang === 'fa' || $lang === null)) {
            return (string) jdate('Y/m/d', $ts);
        }
        return date('Y/m/d', $ts);
    }
}

if (!function_exists('rrule_progress_bar')) {
    function rrule_progress_bar($percent, int $len = 10): string
    {
        $p = max(0, min(100, (float) $percent));
        $filled = (int) round(($p / 100) * $len);
        $filled = max(0, min($len, $filled));
        return str_repeat('█', $filled) . str_repeat('░', $len - $filled);
    }
}

if (!function_exists('rrule_default_tier')) {
    function rrule_default_tier(string $tier): array
    {
        return [
            'tier' => $tier === 'n2' ? 'n2' : 'n',
            'request_enabled' => $tier === 'n2' ? 0 : 1,
            'activation_mode' => 'credit',
            'min_activation_balance' => 0,
            'auto_activate' => 0,
            'quota_enabled' => 0,
            'quota_days' => 30,
            'quota_min_gb' => 0.0,
            'warn_days_before' => 3,
            'low_credit_threshold' => 0,
            'updated_at' => 0,
        ];
    }
}

if (!function_exists('rrule_get_tier')) {
    function rrule_get_tier(string $tier): array
    {
        rrule_ensure_schema();
        global $pdo;
        $t = $tier === 'n2' ? 'n2' : 'n';
        try {
            $stmt = $pdo->prepare("SELECT * FROM reseller_tier_settings WHERE tier = ? LIMIT 1");
            $stmt->execute([$t]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'tier' => (string) $row['tier'],
                    'request_enabled' => (int) $row['request_enabled'] === 1 ? 1 : 0,
                    'activation_mode' => $row['activation_mode'] === 'fee' ? 'fee' : 'credit',
                    'min_activation_balance' => max(0, (int) $row['min_activation_balance']),
                    'auto_activate' => (int) $row['auto_activate'] === 1 ? 1 : 0,
                    'quota_enabled' => (int) $row['quota_enabled'] === 1 ? 1 : 0,
                    'quota_days' => max(1, min(365, (int) $row['quota_days'])),
                    'quota_min_gb' => max(0.0, (float) $row['quota_min_gb']),
                    'warn_days_before' => max(0, min(60, (int) $row['warn_days_before'])),
                    'low_credit_threshold' => max(0, (int) ($row['low_credit_threshold'] ?? 0)),
                    'updated_at' => (int) $row['updated_at'],
                ];
            }
        } catch (Throwable $e) {
            error_log('rrule_get_tier: ' . $e->getMessage());
        }
        return rrule_default_tier($t);
    }
}

if (!function_exists('rrule_get_all_tiers')) {
    function rrule_get_all_tiers(): array
    {
        return [
            'n' => rrule_get_tier('n'),
            'n2' => rrule_get_tier('n2'),
        ];
    }
}

if (!function_exists('rrule_save_tier')) {
    function rrule_save_tier(string $tier, array $data): bool
    {
        rrule_ensure_schema();
        global $pdo;
        $t = $tier === 'n2' ? 'n2' : 'n';
        $cur = rrule_get_tier($t);

        $requestEnabled = array_key_exists('request_enabled', $data) ? ((int) $data['request_enabled'] ? 1 : 0) : $cur['request_enabled'];
        $activationMode = array_key_exists('activation_mode', $data) ? ($data['activation_mode'] === 'fee' ? 'fee' : 'credit') : $cur['activation_mode'];
        $minBalance = array_key_exists('min_activation_balance', $data) ? max(0, (int) $data['min_activation_balance']) : $cur['min_activation_balance'];
        $autoActivate = array_key_exists('auto_activate', $data) ? ((int) $data['auto_activate'] ? 1 : 0) : $cur['auto_activate'];
        $quotaEnabled = array_key_exists('quota_enabled', $data) ? ((int) $data['quota_enabled'] ? 1 : 0) : $cur['quota_enabled'];
        $quotaDays = array_key_exists('quota_days', $data) ? max(1, min(365, (int) $data['quota_days'])) : $cur['quota_days'];
        $quotaMinGb = array_key_exists('quota_min_gb', $data) ? max(0.0, round((float) $data['quota_min_gb'], 2)) : $cur['quota_min_gb'];
        $warnDays = array_key_exists('warn_days_before', $data) ? max(0, min(60, (int) $data['warn_days_before'])) : $cur['warn_days_before'];
        $lowCredit = array_key_exists('low_credit_threshold', $data) ? max(0, (int) $data['low_credit_threshold']) : (int) ($cur['low_credit_threshold'] ?? 0);
        $now = time();

        try {
            $stmt = $pdo->prepare("INSERT INTO reseller_tier_settings
                (tier, request_enabled, activation_mode, min_activation_balance, auto_activate, quota_enabled, quota_days, quota_min_gb, warn_days_before, low_credit_threshold, updated_at)
                VALUES (:tier, :req, :mode, :minb, :auto, :qen, :qdays, :qgb, :warn, :lowc, :upd)
                ON DUPLICATE KEY UPDATE
                    request_enabled = VALUES(request_enabled),
                    activation_mode = VALUES(activation_mode),
                    min_activation_balance = VALUES(min_activation_balance),
                    auto_activate = VALUES(auto_activate),
                    quota_enabled = VALUES(quota_enabled),
                    quota_days = VALUES(quota_days),
                    quota_min_gb = VALUES(quota_min_gb),
                    warn_days_before = VALUES(warn_days_before),
                    low_credit_threshold = VALUES(low_credit_threshold),
                    updated_at = VALUES(updated_at)");
            $stmt->execute([
                ':tier' => $t,
                ':req' => $requestEnabled,
                ':mode' => $activationMode,
                ':minb' => $minBalance,
                ':auto' => $autoActivate,
                ':qen' => $quotaEnabled,
                ':qdays' => $quotaDays,
                ':qgb' => $quotaMinGb,
                ':warn' => $warnDays,
                ':lowc' => $lowCredit,
                ':upd' => $now,
            ]);
            if ($t === 'n') {
                // keep legacy setting.agentreqprice synced for backward compatibility
                try {
                    $sync = $pdo->prepare("UPDATE setting SET agentreqprice = ?");
                    $sync->execute([(string) $minBalance]);
                } catch (Throwable $e) {
                }
            }
            return true;
        } catch (Throwable $e) {
            error_log('rrule_save_tier: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('rrule_get_user_state')) {
    function rrule_get_user_state(string $idUser): ?array
    {
        rrule_ensure_schema();
        global $pdo;
        try {
            $stmt = $pdo->prepare("SELECT * FROM reseller_quota_state WHERE id_user = ? LIMIT 1");
            $stmt->execute([(string) $idUser]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('rrule_get_user_state: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('rrule_save_user_state')) {
    function rrule_save_user_state(string $idUser, array $fields): bool
    {
        rrule_ensure_schema();
        global $pdo;
        $cur = rrule_get_user_state($idUser);
        $tier = array_key_exists('tier', $fields) ? (($fields['tier'] === 'n2') ? 'n2' : 'n') : ($cur['tier'] ?? 'n');
        $periodStart = array_key_exists('period_start', $fields) ? max(0, (int) $fields['period_start']) : (int) ($cur['period_start'] ?? 0);
        $periodEnd = array_key_exists('period_end', $fields) ? max(0, (int) $fields['period_end']) : (int) ($cur['period_end'] ?? 0);
        $customMinGb = array_key_exists('custom_min_gb', $fields)
            ? ($fields['custom_min_gb'] === null || $fields['custom_min_gb'] === '' ? null : max(0.0, round((float) $fields['custom_min_gb'], 2)))
            : ($cur !== null && $cur['custom_min_gb'] !== null ? (float) $cur['custom_min_gb'] : null);
        $customDays = array_key_exists('custom_days', $fields)
            ? ($fields['custom_days'] === null || $fields['custom_days'] === '' ? null : max(1, min(365, (int) $fields['custom_days'])))
            : ($cur !== null && $cur['custom_days'] !== null ? (int) $cur['custom_days'] : null);
        $exempt = array_key_exists('exempt', $fields) ? ((int) $fields['exempt'] ? 1 : 0) : (int) ($cur['exempt'] ?? 0);
        $warnedEnd = array_key_exists('warned_cycle_end', $fields) ? max(0, (int) $fields['warned_cycle_end']) : (int) ($cur['warned_cycle_end'] ?? 0);
        $cyclesPassed = array_key_exists('cycles_passed', $fields) ? max(0, (int) $fields['cycles_passed']) : (int) ($cur['cycles_passed'] ?? 0);
        $lastChecked = array_key_exists('last_checked_at', $fields) ? max(0, (int) $fields['last_checked_at']) : (int) ($cur['last_checked_at'] ?? 0);
        $lowCreditWarnedAt = array_key_exists('low_credit_warned_at', $fields) ? max(0, (int) $fields['low_credit_warned_at']) : (int) ($cur['low_credit_warned_at'] ?? 0);
        $now = time();

        try {
            $stmt = $pdo->prepare("INSERT INTO reseller_quota_state
                (id_user, tier, period_start, period_end, custom_min_gb, custom_days, exempt, warned_cycle_end, cycles_passed, last_checked_at, low_credit_warned_at, updated_at)
                VALUES (:uid, :tier, :ps, :pe, :cgb, :cdays, :exempt, :warned, :cycles, :checked, :lcwarn, :upd)
                ON DUPLICATE KEY UPDATE
                    tier = VALUES(tier),
                    period_start = VALUES(period_start),
                    period_end = VALUES(period_end),
                    custom_min_gb = VALUES(custom_min_gb),
                    custom_days = VALUES(custom_days),
                    exempt = VALUES(exempt),
                    warned_cycle_end = VALUES(warned_cycle_end),
                    cycles_passed = VALUES(cycles_passed),
                    last_checked_at = VALUES(last_checked_at),
                    low_credit_warned_at = VALUES(low_credit_warned_at),
                    updated_at = VALUES(updated_at)");
            $stmt->execute([
                ':uid' => (string) $idUser,
                ':tier' => $tier,
                ':ps' => $periodStart,
                ':pe' => $periodEnd,
                ':cgb' => $customMinGb,
                ':cdays' => $customDays,
                ':exempt' => $exempt,
                ':warned' => $warnedEnd,
                ':cycles' => $cyclesPassed,
                ':checked' => $lastChecked,
                ':lcwarn' => $lowCreditWarnedAt,
                ':upd' => $now,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('rrule_save_user_state: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('rrule_on_agent_activated')) {
    function rrule_on_agent_activated(string $idUser, string $tier, bool $resetCycle = true): void
    {
        rrule_ensure_schema();
        $t = $tier === 'n2' ? 'n2' : 'n';
        $cfg = rrule_get_tier($t);
        $cur = rrule_get_user_state($idUser);
        $days = ($cur !== null && $cur['custom_days'] !== null && (int) $cur['custom_days'] > 0)
            ? (int) $cur['custom_days']
            : (int) $cfg['quota_days'];
        $days = max(1, min(365, $days));

        $now = time();
        $fields = ['tier' => $t];
        if ($resetCycle || $cur === null || (int) ($cur['period_end'] ?? 0) <= 0) {
            $fields['period_start'] = $now;
            $fields['period_end'] = $now + ($days * 86400);
            $fields['warned_cycle_end'] = 0;
        }
        rrule_save_user_state($idUser, $fields);
    }
}

if (!function_exists('rrule_on_agent_deactivated')) {
    function rrule_on_agent_deactivated(string $idUser): void
    {
        rrule_ensure_schema();
        $cur = rrule_get_user_state($idUser);
        if ($cur === null) {
            return;
        }
        rrule_save_user_state($idUser, [
            'period_start' => 0,
            'period_end' => 0,
            'warned_cycle_end' => 0,
        ]);
    }
}

if (!function_exists('rrule_report_channel')) {
    function rrule_report_channel(string $text): void
    {
        global $setting;
        $channel = '';
        if (is_array($setting) && !empty($setting['Channel_Report'])) {
            $channel = (string) $setting['Channel_Report'];
        } else {
            try {
                $s = select('setting', 'Channel_Report', null, null, 'select');
                $channel = (string) ($s['Channel_Report'] ?? '');
            } catch (Throwable $e) {
                $channel = '';
            }
        }
        if ($channel === '' || !function_exists('telegram')) {
            return;
        }
        $threadId = null;
        try {
            $tp = select('topicid', 'idreport', 'report', 'otherreport', 'select');
            if (is_array($tp) && isset($tp['idreport']) && (int) $tp['idreport'] > 0) {
                $threadId = (int) $tp['idreport'];
            }
        } catch (Throwable $e) {
            $threadId = null;
        }
        $params = [
            'chat_id' => $channel,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        if ($threadId !== null) {
            $params['message_thread_id'] = $threadId;
        }
        try {
            telegram('sendmessage', $params);
        } catch (Throwable $e) {
            error_log('rrule_report_channel: ' . $e->getMessage());
        }
    }
}

if (!function_exists('rrule_revoke_reseller')) {
    function rrule_revoke_reseller(string $idUser, string $reason = 'quota', array $meta = []): bool
    {
        rrule_ensure_schema();
        global $pdo;
        try {
            $u = select('user', '*', 'id', (string) $idUser, 'select', ['cache' => false]);
        } catch (Throwable $e) {
            $u = null;
        }
        if (!is_array($u)) {
            return false;
        }
        $oldTier = (string) ($u['agent'] ?? 'f');
        if ($oldTier === 'f') {
            return false;
        }

        // Update DB first so duplicate runs cannot double-notify
        try {
            $st = $pdo->prepare("UPDATE user SET agent = 'f', expire = NULL WHERE id = ?");
            $st->execute([(string) $idUser]);
            $del = $pdo->prepare("DELETE FROM Requestagent WHERE id = ?");
            $del->execute([(string) $idUser]);
        } catch (Throwable $e) {
            error_log('rrule_revoke_reseller: ' . $e->getMessage());
            return false;
        }
        rrule_on_agent_deactivated($idUser);

        $uLang = (string) ($u['lang'] ?? 'fa');
        $tx = rrule_tx($uLang);
        $atx = rrule_adm_tx('fa');
        $uname = (string) ($u['username'] ?? '');
        $unameShow = (!in_array($uname, ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $uname : '—';

        if ($reason === 'quota') {
            $soldGb = rrule_format_gb($meta['sold_gb'] ?? 0);
            $minGb = rrule_format_gb($meta['min_gb'] ?? 0);
            $days = (int) ($meta['days'] ?? 30);
            $tierLabel = rrule_tier_label($oldTier, $uLang);
            $msg = strtr(
                (string) ($tx['quotaRevokedNotice'] ?? "❌ <b>لغو سطح نمایندگی</b>\n\nفروش دوره شما ({sold} از {min} گیگ در {days} روز) کمتر از حداقل تعیین‌شده بود.\nحساب شما به حالت کاربر عادی برگشت."),
                [
                    '{tier}' => htmlspecialchars($tierLabel),
                    '{sold}' => $soldGb,
                    '{min}' => $minGb,
                    '{days}' => (string) $days,
                ]
            );
            if (function_exists('sendmessage')) {
                sendmessage($idUser, $msg, null, 'HTML');
            }
            $rep = strtr(
                (string) ($atx['reportRevoked'] ?? "⚠️ <b>لغو نمایندگی (عدم تحقق حداقل فروش)</b>\n👤 کاربر: <code>{id}</code> ({username})\n🏷 سطح قبلی: {tier}\n📊 فروش: {sold} / {min} گیگ ({days} روز)"),
                [
                    '{id}' => htmlspecialchars($idUser),
                    '{username}' => htmlspecialchars($unameShow),
                    '{tier}' => htmlspecialchars(rrule_tier_label($oldTier, 'fa')),
                    '{sold}' => $soldGb,
                    '{min}' => $minGb,
                    '{days}' => (string) $days,
                ]
            );
            rrule_report_channel($rep);
        } elseif ($reason === 'manual') {
            $msg = (string) ($tx['manualDemotedNotice'] ?? 'ℹ️ سطح نمایندگی حساب شما توسط مدیریت لغو شد و حساب شما به کاربر عادی برگشت.');
            if (function_exists('sendmessage')) {
                sendmessage($idUser, $msg, null, 'HTML');
            }
        }
        return true;
    }
}

if (!function_exists('rrule_parse_ts')) {
    function rrule_parse_ts($val): int
    {
        $s = trim((string) $val);
        if ($s === '') {
            return 0;
        }
        if (ctype_digit($s)) {
            return (int) $s;
        }
        $normalized = str_replace('/', '-', $s);
        try {
            $tz = new DateTimeZone('Asia/Tehran');
            $dt = new DateTime($normalized, $tz);
            return $dt->getTimestamp();
        } catch (Throwable $e) {
            $t = strtotime($normalized);
            return $t !== false ? (int) $t : 0;
        }
    }
}

if (!function_exists('rrule_parse_volume_gb')) {
    function rrule_parse_volume_gb($val): float
    {
        $s = trim((string) $val);
        if ($s === '') {
            return 0.0;
        }
        if (is_numeric($s)) {
            return max(0.0, (float) $s);
        }
        $lower = strtolower($s);
        if (strpos($lower, 'unlimit') !== false || strpos($s, 'نامحدود') !== false) {
            return 0.0;
        }
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*(gb|g|گیگ|mb|m|مگ)?/iu', $s, $m)) {
            $num = (float) $m[1];
            $unit = strtolower((string) ($m[2] ?? 'gb'));
            if ($unit === 'mb' || $unit === 'm' || $unit === 'مگ') {
                return max(0.0, $num / 1024.0);
            }
            return max(0.0, $num);
        }
        return 0.0;
    }
}

if (!function_exists('rrule_sold_gb')) {
    function rrule_sold_gb(string $idUser, int $fromTs, int $toTs): array
    {
        global $pdo;
        $invGb = 0.0;
        $otherGb = 0.0;
        $ordersCount = 0;

        if ($toTs <= 0 || $fromTs > $toTs) {
            return ['total_gb' => 0.0, 'invoice_gb' => 0.0, 'other_gb' => 0.0, 'orders_count' => 0];
        }

        // 1) Paid service purchases (invoice)
        try {
            $testName = rrule_test_service_name();
            $stmt = $pdo->prepare("SELECT Volume, price_product, Status, name_product
                FROM invoice
                WHERE id_user = :uid
                  AND CAST(time_sell AS UNSIGNED) BETWEEN :from_ts AND :to_ts
                  AND CAST(COALESCE(price_product, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                  AND name_product != :test_name
                  AND LOWER(COALESCE(name_product, '')) != 'usertest'");
            $stmt->execute([
                ':uid' => (string) $idUser,
                ':from_ts' => $fromTs,
                ':to_ts' => $toTs,
                ':test_name' => $testName,
            ]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $gb = rrule_parse_volume_gb($row['Volume'] ?? '');
                if ($gb > 0) {
                    $invGb += $gb;
                    $ordersCount++;
                }
            }
        } catch (Throwable $e) {
            error_log('rrule_sold_gb invoice: ' . $e->getMessage());
        }

        // 2) Paid renewals & extra volume (service_other)
        try {
            $stmt = $pdo->prepare("SELECT type, value, output, time, price, status
                FROM service_other
                WHERE id_user = :uid
                  AND type IN ('extend_user', 'extra_user', 'extra_not_user')
                  AND (status IS NULL OR status = '' OR LOWER(status) = 'paid')
                  AND CAST(COALESCE(price, '0') AS DECIMAL(18,2)) > 0");
            $stmt->execute([':uid' => (string) $idUser]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $ts = rrule_parse_ts($row['time'] ?? '');
                if ($ts < $fromTs || $ts > $toTs) {
                    continue;
                }
                $gb = 0.0;
                $type = (string) ($row['type'] ?? '');
                if ($type === 'extend_user') {
                    $j = json_decode((string) ($row['value'] ?? ''), true);
                    if (is_array($j)) {
                        $gb = rrule_parse_volume_gb($j['volumebuy'] ?? 0);
                    }
                } elseif ($type === 'extra_user') {
                    $j = json_decode((string) ($row['value'] ?? ''), true);
                    if (is_array($j)) {
                        $gb = rrule_parse_volume_gb($j['volume_value'] ?? 0);
                    }
                } elseif ($type === 'extra_not_user') {
                    $outJ = json_decode((string) ($row['output'] ?? ''), true);
                    if (is_array($outJ)) {
                        $gb = rrule_parse_volume_gb($outJ['volume_value'] ?? 0);
                    }
                }
                if ($gb > 0) {
                    $otherGb += $gb;
                    $ordersCount++;
                }
            }
        } catch (Throwable $e) {
            error_log('rrule_sold_gb service_other: ' . $e->getMessage());
        }

        return [
            'total_gb' => round($invGb + $otherGb, 2),
            'invoice_gb' => round($invGb, 2),
            'other_gb' => round($otherGb, 2),
            'orders_count' => $ordersCount,
        ];
    }
}

if (!function_exists('rrule_reseller_snapshot')) {
    function rrule_reseller_snapshot(array $userRow): array
    {
        rrule_ensure_schema();
        $uid = (string) ($userRow['id'] ?? '');
        $tier = ((string) ($userRow['agent'] ?? 'f') === 'n2') ? 'n2' : 'n';
        $cfg = rrule_get_tier($tier);
        $state = rrule_get_user_state($uid);

        $exempt = $state !== null && (int) ($state['exempt'] ?? 0) === 1;
        $hasCustomGb = $state !== null && $state['custom_min_gb'] !== null;
        $hasCustomDays = $state !== null && $state['custom_days'] !== null;
        $minGb = $hasCustomGb ? max(0.0, (float) $state['custom_min_gb']) : (float) $cfg['quota_min_gb'];
        $days = $hasCustomDays ? max(1, (int) $state['custom_days']) : (int) $cfg['quota_days'];
        $quotaActive = !$exempt && $minGb > 0 && $days > 0 && ($cfg['quota_enabled'] === 1 || $hasCustomGb);

        $periodStart = (int) ($state['period_start'] ?? 0);
        $periodEnd = (int) ($state['period_end'] ?? 0);
        $now = time();

        if ($periodStart <= 0 || $periodEnd <= 0) {
            $sold = ['total_gb' => 0.0, 'invoice_gb' => 0.0, 'other_gb' => 0.0, 'orders_count' => 0];
            if ($quotaActive) {
                $sold = rrule_sold_gb($uid, max(0, $now - ($days * 86400)), $now);
            }
        } else {
            $sold = rrule_sold_gb($uid, $periodStart, min($now, $periodEnd));
        }

        $soldGb = (float) $sold['total_gb'];
        $remainingGb = $minGb > 0 ? max(0.0, round($minGb - $soldGb, 2)) : 0.0;
        $percent = $minGb > 0 ? min(100.0, round(($soldGb / $minGb) * 100, 1)) : 100.0;
        $secsLeft = $periodEnd > 0 ? max(0, $periodEnd - $now) : 0;
        $daysLeft = (int) ceil($secsLeft / 86400);
        $hoursLeft = (int) ceil($secsLeft / 3600);

        if ($exempt) {
            $status = 'exempt';
        } elseif (!$quotaActive) {
            $status = 'disabled';
        } elseif ($periodEnd > 0 && $now >= $periodEnd && $soldGb + 0.001 < $minGb) {
            $status = 'overdue';
        } elseif ($soldGb + 0.001 >= $minGb) {
            $status = 'met';
        } elseif ($periodEnd > 0 && $cfg['warn_days_before'] > 0 && $secsLeft <= ($cfg['warn_days_before'] * 86400)) {
            $status = 'warn';
        } else {
            $status = 'active';
        }

        return [
            'id_user' => $uid,
            'tier' => $tier,
            'tier_cfg' => $cfg,
            'state' => $state,
            'balance' => (float) ($userRow['Balance'] ?? 0),
            'quota_active' => $quotaActive,
            'exempt' => $exempt,
            'has_custom_gb' => $hasCustomGb,
            'has_custom_days' => $hasCustomDays,
            'min_gb' => $minGb,
            'days' => $days,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'sold_gb' => $soldGb,
            'invoice_gb' => (float) $sold['invoice_gb'],
            'other_gb' => (float) $sold['other_gb'],
            'orders_count' => (int) $sold['orders_count'],
            'remaining_gb' => $remainingGb,
            'percent' => $percent,
            'days_left' => $daysLeft,
            'hours_left' => $hoursLeft,
            'status' => $status,
            'cycles_passed' => (int) ($state['cycles_passed'] ?? 0),
        ];
    }
}

if (!function_exists('rrule_agent_status_card')) {
    function rrule_agent_status_card(array $userRow, $lang = null): string
    {
        $tier = (string) ($userRow['agent'] ?? 'f');
        if (!in_array($tier, ['n', 'n2'], true) || !rrule_is_enabled()) {
            return '';
        }
        $uLang = $lang ?: ($userRow['lang'] ?? 'fa');
        $tx = rrule_tx($uLang);
        $snap = rrule_reseller_snapshot($userRow);
        $tierLabel = rrule_tier_label($tier, $uLang);
        $creditText = rrule_format_money($snap['balance'], $uLang);

        $lines = [];
        $lines[] = strtr((string) ($tx['cardHeader'] ?? '👑 <b>سطح نمایندگی:</b> {tier}'), ['{tier}' => htmlspecialchars($tierLabel)]);
        $lines[] = strtr((string) ($tx['cardCredit'] ?? '💳 <b>اعتبار خرید قابل استفاده:</b> {credit}'), ['{credit}' => $creditText]);

        if ($snap['exempt']) {
            $lines[] = (string) ($tx['cardQuotaExempt'] ?? '♾ <b>حداقل فروش دوره‌ای:</b> معاف');
        } elseif ($snap['quota_active']) {
            $bar = rrule_progress_bar($snap['percent'], 10);
            $lines[] = strtr(
                (string) ($tx['cardQuotaProgress'] ?? "📊 <b>فروش این دوره:</b> {sold} / {min} گیگ ({percent}%)\n<code>{bar}</code>"),
                [
                    '{sold}' => rrule_format_gb($snap['sold_gb']),
                    '{min}' => rrule_format_gb($snap['min_gb']),
                    '{percent}' => (string) $snap['percent'],
                    '{bar}' => $bar,
                ]
            );
            if ($snap['period_end'] > 0) {
                $lines[] = strtr(
                    (string) ($tx['cardDaysLeft'] ?? '⏳ <b>باقی‌مانده تا پایان دوره:</b> {days} روز ({date})'),
                    [
                        '{days}' => (string) $snap['days_left'],
                        '{date}' => rrule_format_date($snap['period_end'], $uLang),
                    ]
                );
            }
            if ($snap['status'] === 'met') {
                $lines[] = (string) ($tx['cardQuotaMet'] ?? '✅ حداقل فروش این دوره محقق شده است.');
            } elseif ($snap['remaining_gb'] > 0) {
                $lines[] = strtr(
                    (string) ($tx['cardRemaining'] ?? '🎯 <b>مانده تا حفظ نمایندگی:</b> {rem} گیگ'),
                    ['{rem}' => rrule_format_gb($snap['remaining_gb'])]
                );
            }
        } else {
            $lines[] = (string) ($tx['cardQuotaOff'] ?? '📊 <b>حداقل فروش دوره‌ای:</b> ندارد (آزاد)');
        }

        if (!empty($userRow['expire']) && is_numeric($userRow['expire']) && (int) $userRow['expire'] > 0) {
            $lines[] = strtr(
                (string) ($tx['cardManualExpire'] ?? '📅 <b>انقضای دستی نمایندگی:</b> {date}'),
                ['{date}' => rrule_format_date((int) $userRow['expire'], $uLang)]
            );
        }

        return "\n\n<blockquote>" . implode("\n", $lines) . "</blockquote>";
    }
}

if (!function_exists('rrule_cron_check')) {
    function rrule_cron_check(bool $dryRun = false): array
    {
        rrule_ensure_schema();
        global $pdo;
        $summary = [
            'checked' => 0,
            'initialized' => 0,
            'renewed' => 0,
            'revoked' => 0,
            'warned' => 0,
        ];
        if (!rrule_is_enabled()) {
            return $summary;
        }
        try {
            $stmt = $pdo->query("SELECT * FROM user WHERE agent IN ('n', 'n2')");
            $users = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            error_log('rrule_cron_check query: ' . $e->getMessage());
            return $summary;
        }
        $now = time();

        foreach ($users as $u) {
            $summary['checked']++;
            $uid = (string) $u['id'];
            $snap = rrule_reseller_snapshot($u);

            // 🔔 Low-credit alert for active resellers (48h cooldown, independent of quota)
            $lowThresh = (int) ($snap['tier_cfg']['low_credit_threshold'] ?? 0);
            if ($lowThresh > 0) {
                $curBal = (float) ($u['Balance'] ?? 0);
                $lcWarnedAt = (int) ($snap['state']['low_credit_warned_at'] ?? 0);
                if ($curBal >= $lowThresh && $lcWarnedAt > 0 && !$dryRun) {
                    rrule_save_user_state($uid, ['tier' => $snap['tier'], 'low_credit_warned_at' => 0]);
                } elseif ($curBal < $lowThresh && ($now - $lcWarnedAt) >= 172800) {
                    if (!$dryRun) {
                        rrule_save_user_state($uid, ['tier' => $snap['tier'], 'low_credit_warned_at' => $now]);
                        $uLangLc = (string) ($u['lang'] ?? 'fa');
                        $txLc = rrule_tx($uLangLc);
                        $lcMsg = strtr(
                            (string) ($txLc['lowCreditNotice'] ?? "🔔 <b>هشدار کمبود اعتبار نمایندگی</b>\n\nاعتبار خرید فعلی شما (<b>{balance}</b>) کمتر از آستانه هشدار (<b>{threshold}</b>) است.\nلطفاً برای ادامه فروش بدون وقفه حساب خود را شارژ کنید."),
                            [
                                '{balance}' => rrule_format_money($curBal, $uLangLc),
                                '{threshold}' => rrule_format_money($lowThresh, $uLangLc),
                            ]
                        );
                        $lcKb = json_encode(['inline_keyboard' => [[
                            ['text' => (string) ($txLc['lowCreditTopupBtn'] ?? '💰 افزایش اعتبار خرید'), 'callback_data' => 'Add_Balance'],
                        ]]], JSON_UNESCAPED_UNICODE);
                        if (function_exists('sendmessage')) {
                            sendmessage($uid, $lcMsg, $lcKb, 'HTML');
                        }
                    }
                    $summary['low_credit_warned'] = (int) ($summary['low_credit_warned'] ?? 0) + 1;
                }
            }

            if (!$snap['quota_active']) {
                continue;
            }
            $state = $snap['state'];
            $minGb = (float) $snap['min_gb'];
            $days = max(1, (int) $snap['days']);
            $periodStart = (int) $snap['period_start'];
            $periodEnd = (int) $snap['period_end'];
            $warnDays = (int) ($snap['tier_cfg']['warn_days_before'] ?? 3);

            // Fair initialization for pre-existing resellers without a cycle yet
            if ($periodStart <= 0 || $periodEnd <= 0) {
                $summary['initialized']++;
                if (!$dryRun) {
                    rrule_save_user_state($uid, [
                        'tier' => $snap['tier'],
                        'period_start' => $now,
                        'period_end' => $now + ($days * 86400),
                        'warned_cycle_end' => 0,
                        'last_checked_at' => $now,
                    ]);
                }
                continue;
            }

            $sold = rrule_sold_gb($uid, $periodStart, min($now, $periodEnd));
            $soldGb = (float) $sold['total_gb'];

            if ($now >= $periodEnd) {
                if ($soldGb + 0.001 >= $minGb) {
                    $summary['renewed']++;
                    if (!$dryRun) {
                        $newEnd = $now + ($days * 86400);
                        $cycles = (int) ($state['cycles_passed'] ?? 0) + 1;
                        rrule_save_user_state($uid, [
                            'tier' => $snap['tier'],
                            'period_start' => $now,
                            'period_end' => $newEnd,
                            'warned_cycle_end' => 0,
                            'cycles_passed' => $cycles,
                            'last_checked_at' => $now,
                        ]);
                        $uLang = (string) ($u['lang'] ?? 'fa');
                        $tx = rrule_tx($uLang);
                        $msg = strtr(
                            (string) ($tx['quotaRenewedNotice'] ?? "✅ <b>حداقل فروش دوره محقق شد!</b>\nفروش: {sold} / {min} گیگ\nدوره جدید تا {date} ({days} روز) تمدید شد."),
                            [
                                '{sold}' => rrule_format_gb($soldGb),
                                '{min}' => rrule_format_gb($minGb),
                                '{days}' => (string) $days,
                                '{date}' => rrule_format_date($newEnd, $uLang),
                            ]
                        );
                        if (function_exists('sendmessage')) {
                            sendmessage($uid, $msg, null, 'HTML');
                        }
                        $atx = rrule_adm_tx('fa');
                        $uname = (string) ($u['username'] ?? '');
                        $unameShow = (!in_array($uname, ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $uname : '—';
                        $rep = strtr(
                            (string) ($atx['reportRenewed'] ?? "✅ <b>تمدید دوره نمایندگی</b>\n👤 کاربر: <code>{id}</code> ({username})\n📊 فروش: {sold} / {min} گیگ ({days} روز)"),
                            [
                                '{id}' => htmlspecialchars($uid),
                                '{username}' => htmlspecialchars($unameShow),
                                '{sold}' => rrule_format_gb($soldGb),
                                '{min}' => rrule_format_gb($minGb),
                                '{days}' => (string) $days,
                            ]
                        );
                        rrule_report_channel($rep);
                    }
                } else {
                    $summary['revoked']++;
                    if (!$dryRun) {
                        rrule_revoke_reseller($uid, 'quota', [
                            'sold_gb' => $soldGb,
                            'min_gb' => $minGb,
                            'days' => $days,
                        ]);
                    }
                }
            } else {
                $secsLeft = $periodEnd - $now;
                if ($warnDays > 0 && $soldGb + 0.001 < $minGb && $secsLeft <= ($warnDays * 86400) && (int) ($state['warned_cycle_end'] ?? 0) !== $periodEnd) {
                    $summary['warned']++;
                    if (!$dryRun) {
                        // Mark warned first so concurrent runs do not duplicate
                        rrule_save_user_state($uid, [
                            'warned_cycle_end' => $periodEnd,
                            'last_checked_at' => $now,
                        ]);
                        $uLang = (string) ($u['lang'] ?? 'fa');
                        $tx = rrule_tx($uLang);
                        $msg = strtr(
                            (string) ($tx['quotaWarnNotice'] ?? "⚠️ <b>هشدار حداقل فروش نمایندگی</b>\nفروش فعلی: {sold} / {min} گیگ\nمانده تا حفظ نمایندگی: {rem} گیگ\nزمان باقی‌مانده: {days} روز ({date})"),
                            [
                                '{sold}' => rrule_format_gb($soldGb),
                                '{min}' => rrule_format_gb($minGb),
                                '{rem}' => rrule_format_gb(max(0.0, $minGb - $soldGb)),
                                '{days}' => (string) max(1, (int) ceil($secsLeft / 86400)),
                                '{date}' => rrule_format_date($periodEnd, $uLang),
                            ]
                        );
                        if (function_exists('sendmessage')) {
                            sendmessage($uid, $msg, null, 'HTML');
                        }
                    }
                } elseif (!$dryRun) {
                    rrule_save_user_state($uid, ['last_checked_at' => $now]);
                }
            }
        }
        if (!$dryRun) {
            rrule_maybe_send_weekly_report();
        }
        return $summary;
    }
}

if (!function_exists('rrule_build_weekly_report')) {
    function rrule_build_weekly_report(): string
    {
        rrule_ensure_schema();
        global $pdo;
        $atx = rrule_adm_tx('fa');
        try {
            $st = $pdo->query("SELECT * FROM user WHERE agent IN ('n', 'n2')");
            $users = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            $users = [];
        }
        $nCount = 0;
        $n2Count = 0;
        $totalGb = 0.0;
        $totalCredit = 0.0;
        $items = [];
        $atRisk = [];

        foreach ($users as $u) {
            $snap = rrule_reseller_snapshot($u);
            if ($snap['tier'] === 'n2') {
                $n2Count++;
            } else {
                $nCount++;
            }
            $totalGb += (float) $snap['sold_gb'];
            $totalCredit += (float) $snap['balance'];
            $uname = (string) ($u['username'] ?? '');
            $label = (!in_array($uname, ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $uname : (string) $u['id'];
            $items[] = ['label' => $label, 'tier' => $snap['tier'], 'sold' => (float) $snap['sold_gb'], 'min' => (float) $snap['min_gb'], 'quota_active' => $snap['quota_active'], 'status' => $snap['status'], 'days_left' => $snap['days_left']];
            if (in_array($snap['status'], ['warn', 'overdue'], true)) {
                $atRisk[] = end($items);
            }
        }

        usort($items, fn($a, $b) => $b['sold'] <=> $a['sold']);
        $top = array_slice($items, 0, 5);

        $lines = [];
        $lines[] = (string) ($atx['weeklyReportTitle'] ?? '📊 <b>گزارش هفتگی عملکرد نمایندگان</b>');
        $lines[] = '';
        $lines[] = strtr((string) ($atx['weeklyReportSummary'] ?? "👥 کل نمایندگان: <b>{total}</b> (n: {n} | n2: {n2})\n📦 مجموع فروش دوره: <b>{gb} گیگ</b>\n💳 مجموع اعتبار نمایندگان: <b>{credit}</b>"), [
            '{total}' => (string) ($nCount + $n2Count),
            '{n}' => (string) $nCount,
            '{n2}' => (string) $n2Count,
            '{gb}' => rrule_format_gb($totalGb),
            '{credit}' => rrule_format_money($totalCredit, 'fa'),
        ]);
        if (!empty($top)) {
            $lines[] = '';
            $lines[] = '🏆 <b>پرفروش‌ترین‌ها:</b>';
            foreach ($top as $idx => $it) {
                $qTxt = $it['quota_active'] ? (' / ' . rrule_format_gb($it['min']) . ' GB') : '';
                $lines[] = ($idx + 1) . '. ' . htmlspecialchars($it['label']) . " ({$it['tier']}) — <b>" . rrule_format_gb($it['sold']) . " GB</b>{$qTxt}";
            }
        }
        if (!empty($atRisk)) {
            $lines[] = '';
            $lines[] = '⚠️ <b>در معرض لغو (کمتر از حداقل فروش) (' . count($atRisk) . '):</b>';
            foreach (array_slice($atRisk, 0, 10) as $rk) {
                $lines[] = '• ' . htmlspecialchars($rk['label']) . ' — ' . rrule_format_gb($rk['sold']) . '/' . rrule_format_gb($rk['min']) . " GB ({$rk['days_left']} روز مانده)";
            }
        }
        return implode("\n", $lines);
    }
}

if (!function_exists('rrule_send_weekly_report')) {
    function rrule_send_weekly_report(): bool
    {
        $report = rrule_build_weekly_report();
        rrule_report_channel($report);
        $stamp = __DIR__ . '/storage/rrule_weekly_report_at';
        if (!is_dir(dirname($stamp))) {
            @mkdir(dirname($stamp), 0775, true);
        }
        @file_put_contents($stamp, (string) time(), LOCK_EX);
        return true;
    }
}

if (!function_exists('rrule_maybe_send_weekly_report')) {
    function rrule_maybe_send_weekly_report(): void
    {
        $stamp = __DIR__ . '/storage/rrule_weekly_report_at';
        $last = is_file($stamp) ? (int) trim((string) @file_get_contents($stamp)) : 0;
        $now = time();
        if (($now - $last) < (7 * 86400)) {
            return;
        }
        // Send on Fridays >= 10:00 Tehran time, or anytime if never sent yet and overdue > 8 days
        $dow = (int) date('N', $now);
        $hour = (int) date('G', $now);
        if (($dow === 5 && $hour >= 10) || ($last > 0 && ($now - $last) >= (8 * 86400))) {
            rrule_send_weekly_report();
        } elseif ($last === 0) {
            if (!is_dir(dirname($stamp))) {
                @mkdir(dirname($stamp), 0775, true);
            }
            @file_put_contents($stamp, (string) $now, LOCK_EX);
        }
    }
}

if (!function_exists('rrule_tier_summary_text')) {
    function rrule_tier_summary_text(string $tier, array $userRow, $lang = null): string
    {
        $uLang = $lang ?: ($userRow['lang'] ?? 'fa');
        $tx = rrule_tx($uLang);
        $cfg = rrule_get_tier($tier);
        $balance = (float) ($userRow['Balance'] ?? 0);
        $minBal = (int) $cfg['min_activation_balance'];
        $shortfall = max(0, $minBal - (int) floor($balance));

        $lines = [];
        $lines[] = strtr((string) ($tx['tierDetailTitle'] ?? '👑 <b>{tier}</b>'), ['{tier}' => htmlspecialchars(rrule_tier_label($tier, $uLang))]);
        $lines[] = '';
        if ($cfg['activation_mode'] === 'fee') {
            $lines[] = strtr((string) ($tx['modeFeeLine'] ?? '💸 <b>هزینه فعال‌سازی:</b> {amount} (از موجودی کسر می‌شود)'), ['{amount}' => rrule_format_money($minBal, $uLang)]);
        } else {
            $lines[] = strtr((string) ($tx['modeCreditLine'] ?? '💳 <b>حداقل اعتبار خرید مورد نیاز:</b> {amount} (کسر نمی‌شود و اعتبار خرید شما می‌ماند)'), ['{amount}' => rrule_format_money($minBal, $uLang)]);
        }
        $lines[] = strtr((string) ($tx['yourBalanceLine'] ?? '👛 <b>موجودی فعلی شما:</b> {balance}'), ['{balance}' => rrule_format_money($balance, $uLang)]);
        if ($shortfall > 0) {
            $lines[] = strtr((string) ($tx['shortfallLine'] ?? '⚠️ <b>مبلغ کمبود برای فعال‌سازی:</b> {shortfall}'), ['{shortfall}' => rrule_format_money($shortfall, $uLang)]);
        }
        if ($cfg['quota_enabled'] === 1 && $cfg['quota_min_gb'] > 0) {
            $lines[] = strtr(
                (string) ($tx['quotaRuleLine'] ?? '📊 <b>حداقل فروش برای حفظ نمایندگی:</b> {gb} گیگ در هر {days} روز'),
                ['{gb}' => rrule_format_gb($cfg['quota_min_gb']), '{days}' => (string) $cfg['quota_days']]
            );
        } else {
            $lines[] = (string) ($tx['quotaRuleOffLine'] ?? '📊 <b>حداقل فروش دوره‌ای:</b> ندارد');
        }
        if ($cfg['auto_activate'] === 1) {
            $lines[] = (string) ($tx['autoActivateLine'] ?? '⚡️ فعال‌سازی این سطح پس از داشتن اعتبار، فوری و خودکار است.');
        } else {
            $lines[] = (string) ($tx['manualActivateLine'] ?? '📝 درخواست شما پس از بررسی توسط مدیریت تایید خواهد شد.');
        }
        return implode("\n", $lines);
    }
}

if (!function_exists('rrule_render_tier_screen')) {
    function rrule_render_tier_screen(string $tier, array $userRow, $lang = null): array
    {
        $uLang = $lang ?: ($userRow['lang'] ?? 'fa');
        $tx = rrule_tx($uLang);
        $cfg = rrule_get_tier($tier);
        $balance = (float) ($userRow['Balance'] ?? 0);
        $minBal = (int) $cfg['min_activation_balance'];
        $shortfall = max(0, $minBal - (int) floor($balance));

        $text = rrule_tier_summary_text($tier, $userRow, $uLang);
        $rows = [];
        if ($shortfall > 0) {
            $rows[] = [[
                'text' => strtr((string) ($tx['topupShortfallBtn'] ?? '💰 شارژ کمبود ({amount})'), ['{amount}' => rrule_format_money($shortfall, $uLang)]),
                'callback_data' => 'rr_topup_' . $tier,
            ]];
        } elseif ($cfg['auto_activate'] === 1) {
            $rows[] = [[
                'text' => (string) ($tx['activateNowBtn'] ?? '⚡️ فعال‌سازی فوری نمایندگی'),
                'callback_data' => 'rr_selfact_' . $tier,
            ]];
        } else {
            $rows[] = [[
                'text' => (string) ($tx['submitRequestBtn'] ?? '📝 ثبت درخواست نمایندگی'),
                'callback_data' => 'rr_reqform_' . $tier,
            ]];
        }
        $rows[] = [[
            'text' => (string) ($tx['backBtn'] ?? '🔙 بازگشت'),
            'callback_data' => 'requestagent',
        ]];
        return [$text, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('rrule_notify_admins_request')) {
    function rrule_notify_admins_request(string $fromId, string $username, string $firstName, string $tier, int $feePaid, float $balance, string $description): void
    {
        global $admin_ids, $textbotlang;
        if (!is_array($admin_ids) || empty($admin_ids)) {
            return;
        }
        $atx = rrule_adm_tx('fa');
        $cfg = rrule_get_tier($tier);
        $modeLabel = $feePaid > 0
            ? strtr((string) ($atx['reqModeFee'] ?? 'هزینه کسرشده: {amount}'), ['{amount}' => rrule_format_money($feePaid, 'fa')])
            : strtr((string) ($atx['reqModeCredit'] ?? 'اعتبار خرید (کسر نشده) — حداقل: {amount}'), ['{amount}' => rrule_format_money($cfg['min_activation_balance'], 'fa')]);

        $msg = strtr(
            (string) ($atx['newRequestNotice'] ?? "📣 <b>درخواست نمایندگی جدید</b>\n\nآیدی: <code>{id}</code>\nنام کاربری: @{username}\nنام: {name}\n🏷 سطح درخواستی: <b>{tier}</b>\n👛 موجودی کاربر: <b>{balance}</b>\n💳 حالت: {mode}\n\nتوضیحات:\n{desc}"),
            [
                '{id}' => htmlspecialchars($fromId),
                '{username}' => htmlspecialchars($username),
                '{name}' => htmlspecialchars($firstName),
                '{tier}' => htmlspecialchars(rrule_tier_label($tier, 'fa')),
                '{balance}' => rrule_format_money($balance, 'fa'),
                '{mode}' => $modeLabel,
                '{desc}' => htmlspecialchars($description),
            ]
        );
        $kb = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['agent']['acceptrequest'] ?? '✅ تایید درخواست', 'callback_data' => 'addagentrequest_' . $fromId],
                    ['text' => $textbotlang['users']['agent']['rejectrequest'] ?? '❌ رد درخواست', 'callback_data' => 'rejectrequesta_' . $fromId],
                ],
                [
                    ['text' => $textbotlang['users']['SendMessage'] ?? '💬 ارسال پیام', 'callback_data' => 'Response_' . $fromId],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        foreach ($admin_ids as $admin) {
            if (function_exists('sendmessage')) {
                sendmessage($admin, $msg, $kb, 'HTML');
            }
        }
    }
}

if (!function_exists('rrule_user_dispatch')) {
    function rrule_user_dispatch(): bool
    {
        global $pdo, $from_id, $message_id, $callback_query_id, $datain, $text, $user, $username, $first_name, $textbotlang, $backuser, $keyboard, $step_payment, $setting;
        if (!isset($from_id) || !$from_id) {
            return false;
        }
        $datain = (string) ($datain ?? '');
        $text = (string) ($text ?? '');
        $stepNow = (string) ($user['step'] ?? '');
        $isRequestEntry = ($text !== '' && $text === (string) ($textbotlang['textbot']['requestAgent'] ?? '')) || $datain === 'requestagent';
        $isRrCb = strpos($datain, 'rr_') === 0;
        $isRrStep = $stepNow === 'rr_getagentrequest';

        if (!$isRequestEntry && !$isRrCb && !$isRrStep) {
            return false;
        }
        if (!rrule_is_enabled()) {
            return false;
        }

        rrule_ensure_schema();
        $uLang = (string) ($user['lang'] ?? 'fa');
        $tx = rrule_tx($uLang);

        // Refresh button inside reseller panel
        if ($datain === 'rr_status') {
            global $keyboardagent;
            $fresh = select('user', '*', 'id', (string) $from_id, 'select', ['cache' => false]);
            if (!is_array($fresh) || !in_array($fresh['agent'] ?? 'f', ['n', 'n2'], true)) {
                return true;
            }
            $welcome = (string) ($textbotlang['users']['agent']['welcome'] ?? '👋 به پنل نمایندگی خوش آمدید');
            $welcome .= rrule_agent_status_card($fresh, $uLang);
            if (function_exists('Editmessagetext')) {
                Editmessagetext($from_id, $message_id, $welcome, $keyboardagent, 'HTML');
            }
            if (!empty($callback_query_id) && function_exists('telegram')) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($tx['refreshedToast'] ?? 'اطلاعات به‌روزرسانی شد')]);
            }
            return true;
        }

        // Entry: Request reseller tier picker
        if ($isRequestEntry) {
            if (($user['agent'] ?? 'f') !== 'f') {
                sendmessage($from_id, $textbotlang['users']['agent']['isagent'] ?? '❌ شما در حال حاضر نماینده هستید.', null, 'HTML');
                return true;
            }
            $countReq = select('Requestagent', '*', 'id', (string) $from_id, 'count');
            if ((int) $countReq > 0) {
                sendmessage($from_id, $textbotlang['users']['agent']['requestreport'] ?? '❌ شما یک درخواست ثبت شده دارید.', null, 'HTML');
                return true;
            }
            $tiers = rrule_get_all_tiers();
            $enabled = [];
            foreach (['n', 'n2'] as $tc) {
                if ((int) $tiers[$tc]['request_enabled'] === 1) {
                    $enabled[] = $tc;
                }
            }
            if (empty($enabled)) {
                sendmessage($from_id, (string) ($tx['noTiersEnabled'] ?? '❌ در حال حاضر امکان ثبت درخواست نمایندگی غیرفعال است.'), null, 'HTML');
                return true;
            }
            if (count($enabled) === 1) {
                [$msg, $kb] = rrule_render_tier_screen($enabled[0], $user, $uLang);
                if ($datain === 'requestagent') {
                    Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
                } else {
                    sendmessage($from_id, $msg, $kb, 'HTML');
                }
                return true;
            }
            $rows = [];
            foreach ($enabled as $tc) {
                $minB = (int) $tiers[$tc]['min_activation_balance'];
                $btnLabel = rrule_tier_label($tc, $uLang);
                if ($minB > 0) {
                    $btnLabel .= ' — ' . rrule_format_money($minB, $uLang);
                }
                $rows[] = [['text' => $btnLabel, 'callback_data' => 'rr_pick_' . $tc]];
            }
            $rows[] = [['text' => (string) ($tx['closeBtn'] ?? '❌ بستن'), 'callback_data' => 'backuser']];
            $msg = (string) ($tx['pickTierCaption'] ?? '👑 <b>درخواست نمایندگی</b>\n\nلطفاً سطح نمایندگی مورد نظر خود را انتخاب کنید:');
            $kb = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
            if ($datain === 'requestagent') {
                Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            } else {
                sendmessage($from_id, $msg, $kb, 'HTML');
            }
            return true;
        }

        // Tier selected
        if (preg_match('/^rr_pick_(n|n2)$/', $datain, $m)) {
            $tier = $m[1];
            $cfg = rrule_get_tier($tier);
            if ((int) $cfg['request_enabled'] !== 1) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($tx['tierDisabled'] ?? 'این سطح در حال حاضر غیرفعال است.'), 'show_alert' => true]);
                return true;
            }
            [$msg, $kb] = rrule_render_tier_screen($tier, $user, $uLang);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        // Top-up shortfall to qualify for reseller tier
        if (preg_match('/^rr_topup_(n|n2)$/', $datain, $m)) {
            $tier = $m[1];
            $cfg = rrule_get_tier($tier);
            $fresh = select('user', '*', 'id', (string) $from_id, 'select', ['cache' => false]);
            $balance = is_array($fresh) ? (float) $fresh['Balance'] : (float) $user['Balance'];
            $minBal = (int) $cfg['min_activation_balance'];
            $shortfall = max(1000, (int) ceil($minBal - $balance));
            if ($balance >= $minBal) {
                [$msg, $kb] = rrule_render_tier_screen($tier, $fresh ?: $user, $uLang);
                Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
                return true;
            }
            update('user', 'Processing_value', (string) $shortfall, 'id', (string) $from_id);
            update('user', 'Processing_value_tow', '', 'id', (string) $from_id);
            step('get_step_payment', $from_id);

            $payKb = function_exists('step_payment_for_amount')
                ? step_payment_for_amount($step_payment, $shortfall, $uLang)
                : $step_payment;
            $note = strtr(
                (string) ($tx['topupShortfallPrompt'] ?? "💰 <b>افزایش موجودی برای فعال‌سازی {tier}</b>\n\nمبلغ کمبود: <b>{shortfall}</b>\nپس از شارژ، مجموع موجودی شما به <b>{target}</b> می‌رسد و {modeNote}"),
                [
                    '{tier}' => htmlspecialchars(rrule_tier_label($tier, $uLang)),
                    '{shortfall}' => rrule_format_money($shortfall, $uLang),
                    '{target}' => rrule_format_money($minBal, $uLang),
                    '{modeNote}' => $cfg['activation_mode'] === 'fee'
                        ? (string) ($tx['modeShortFee'] ?? 'هزینه فعال‌سازی از آن کسر خواهد شد.')
                        : (string) ($tx['modeShortCredit'] ?? 'این مبلغ به‌عنوان اعتبار خرید در کیف‌پول شما باقی می‌ماند.'),
                ]
            );
            Editmessagetext($from_id, $message_id, $note, $payKb, 'HTML');
            return true;
        }

        // Open request description form
        if (preg_match('/^rr_reqform_(n|n2)$/', $datain, $m)) {
            $tier = $m[1];
            $cfg = rrule_get_tier($tier);
            $fresh = select('user', '*', 'id', (string) $from_id, 'select', ['cache' => false]);
            $balance = is_array($fresh) ? (float) $fresh['Balance'] : (float) $user['Balance'];
            if ((int) $cfg['request_enabled'] !== 1) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($tx['tierDisabled'] ?? 'این سطح غیرفعال است.'), 'show_alert' => true]);
                return true;
            }
            if ((string) ($fresh['agent'] ?? 'f') !== 'f') {
                sendmessage($from_id, $textbotlang['users']['agent']['isagent'] ?? '❌ شما هم‌اکنون نماینده هستید.', null, 'HTML');
                return true;
            }
            if ((int) select('Requestagent', '*', 'id', (string) $from_id, 'count') > 0) {
                sendmessage($from_id, $textbotlang['users']['agent']['requestreport'] ?? '❌ درخواست فعالی دارید.', null, 'HTML');
                return true;
            }
            if ($balance < (int) $cfg['min_activation_balance']) {
                [$msg, $kb] = rrule_render_tier_screen($tier, $fresh ?: $user, $uLang);
                Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
                return true;
            }
            update('user', 'Processing_value_one', $tier, 'id', (string) $from_id);
            step('rr_getagentrequest', $from_id);
            Editmessagetext($from_id, $message_id, (string) ($textbotlang['textbot']['agentRequestDesc'] ?? 'لطفاً توضیحات درخواست نمایندگی خود را ارسال کنید:'), $backuser, 'HTML');
            return true;
        }

        // Submit request description (atomic balance check + fee deduction + insert)
        if ($isRrStep && $text !== '') {
            $tier = ((string) ($user['Processing_value_one'] ?? 'n') === 'n2') ? 'n2' : 'n';
            $cfg = rrule_get_tier($tier);
            $minBal = (int) $cfg['min_activation_balance'];
            $desc = $text;
            $now = time();
            $feePaid = 0;
            $balAfter = 0.0;

            try {
                $pdo->beginTransaction();
                $uLock = $pdo->prepare("SELECT * FROM user WHERE id = ? FOR UPDATE");
                $uLock->execute([(string) $from_id]);
                $fresh = $uLock->fetch(PDO::FETCH_ASSOC);
                if (!is_array($fresh) || (string) ($fresh['agent'] ?? 'f') !== 'f') {
                    $pdo->rollBack();
                    step('home', $from_id);
                    sendmessage($from_id, $textbotlang['users']['agent']['isagent'] ?? '❌ شما هم‌اکنون نماینده هستید.', $keyboard, 'HTML');
                    return true;
                }
                $chkReq = $pdo->prepare("SELECT 1 FROM Requestagent WHERE id = ? LIMIT 1");
                $chkReq->execute([(string) $from_id]);
                if ($chkReq->fetchColumn()) {
                    $pdo->rollBack();
                    step('home', $from_id);
                    sendmessage($from_id, $textbotlang['users']['agent']['requestreport'] ?? '❌ درخواست فعالی دارید.', $keyboard, 'HTML');
                    return true;
                }
                $balance = rrule_user_default_balance($fresh);
                if ($balance < $minBal) {
                    $pdo->rollBack();
                    step('home', $from_id);
                    [$msg, $kb] = rrule_render_tier_screen($tier, $fresh, $uLang);
                    sendmessage($from_id, $msg, $kb, 'HTML');
                    return true;
                }
                if ($cfg['activation_mode'] === 'fee' && $minBal > 0) {
                    $feePaid = $minBal;
                    if (function_exists('wallet_credit')) {
                        wallet_credit($from_id, -$feePaid, rrule_default_currency());
                    } else {
                        $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ?")->execute([$feePaid, (string) $from_id]);
                    }
                }
                $balAfter = $balance - $feePaid;
                try {
                    $stmt = $pdo->prepare("INSERT INTO Requestagent (id, username, time, Description, status, type, fee_paid) VALUES (:id, :username, :time, :desc, 'waiting', :type, :fee_paid)");
                    $stmt->execute([
                        ':id' => (string) $from_id,
                        ':username' => (string) ($username ?? ''),
                        ':time' => (string) $now,
                        ':desc' => $desc,
                        ':type' => $tier,
                        ':fee_paid' => $feePaid,
                    ]);
                } catch (PDOException $e) {
                    $cleanDesc = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $desc);
                    $stmt = $pdo->prepare("INSERT INTO Requestagent (id, username, time, Description, status, type, fee_paid) VALUES (:id, :username, :time, :desc, 'waiting', :type, :fee_paid)");
                    $stmt->execute([
                        ':id' => (string) $from_id,
                        ':username' => (string) ($username ?? ''),
                        ':time' => (string) $now,
                        ':desc' => $cleanDesc,
                        ':type' => $tier,
                        ':fee_paid' => $feePaid,
                    ]);
                }
                $pdo->commit();
                if (function_exists('clearSelectCache')) {
                    clearSelectCache('user');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('rrule submit request tx: ' . $e->getMessage());
                step('home', $from_id);
                sendmessage($from_id, '❌ خطا در ثبت درخواست؛ هیچ مبلغی کسر نشد. لطفاً دوباره تلاش کنید.', $keyboard, 'HTML');
                return true;
            }

            step('home', $from_id);
            $doneMsg = (string) ($textbotlang['users']['agent']['endrequest'] ?? '✅ درخواست شما ثبت گردید.');
            if ($cfg['activation_mode'] === 'credit' && $minBal > 0) {
                $doneMsg .= "\n\n" . strtr((string) ($tx['creditUntouchedNote'] ?? '💳 مبلغ {amount} از موجودی شما کسر نشده و به‌عنوان اعتبار خرید در حساب شما باقی مانده است.'), ['{amount}' => rrule_format_money($minBal, $uLang)]);
            }
            sendmessage($from_id, $doneMsg, $keyboard, 'HTML');
            rrule_notify_admins_request((string) $from_id, (string) ($username ?? ''), (string) ($first_name ?? ''), $tier, $feePaid, $balAfter, $desc);
            return true;
        }

        // Instant self-activation confirmation prompt
        if (preg_match('/^rr_selfact_(n|n2)$/', $datain, $m)) {
            $tier = $m[1];
            $cfg = rrule_get_tier($tier);
            if ((int) $cfg['request_enabled'] !== 1 || (int) $cfg['auto_activate'] !== 1) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($tx['tierDisabled'] ?? 'فعال‌سازی فوری غیرفعال است.'), 'show_alert' => true]);
                return true;
            }
            $fresh = select('user', '*', 'id', (string) $from_id, 'select', ['cache' => false]);
            $balance = is_array($fresh) ? (float) $fresh['Balance'] : (float) $user['Balance'];
            $minBal = (int) $cfg['min_activation_balance'];
            if ($balance < $minBal) {
                [$msg, $kb] = rrule_render_tier_screen($tier, $fresh ?: $user, $uLang);
                Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
                return true;
            }
            $modeNote = $cfg['activation_mode'] === 'fee'
                ? strtr((string) ($tx['confirmFeeNote'] ?? '💸 مبلغ <b>{amount}</b> از موجودی شما کسر می‌شود.'), ['{amount}' => rrule_format_money($minBal, $uLang)])
                : strtr((string) ($tx['confirmCreditNote'] ?? '💳 موجودی <b>{amount}</b> کسر نمی‌شود و اعتبار خرید شما می‌ماند.'), ['{amount}' => rrule_format_money($balance, $uLang)]);
            $quotaNote = ($cfg['quota_enabled'] === 1 && $cfg['quota_min_gb'] > 0)
                ? "\n" . strtr((string) ($tx['quotaRuleLine'] ?? '📊 حداقل فروش: {gb} گیگ در {days} روز'), ['{gb}' => rrule_format_gb($cfg['quota_min_gb']), '{days}' => (string) $cfg['quota_days']])
                : '';
            $msg = strtr(
                (string) ($tx['confirmSelfActivate'] ?? "⚡️ <b>تایید فعال‌سازی {tier}</b>\n\n{modeNote}{quotaNote}\n\nآیا مایل به فعال‌سازی هستید؟"),
                ['{tier}' => htmlspecialchars(rrule_tier_label($tier, $uLang)), '{modeNote}' => $modeNote, '{quotaNote}' => $quotaNote]
            );
            $kb = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => (string) ($tx['confirmYesBtn'] ?? '✅ بله، فعال کن'), 'callback_data' => 'rr_selfact_yes_' . $tier],
                        ['text' => (string) ($tx['backBtn'] ?? '🔙 بازگشت'), 'callback_data' => 'rr_pick_' . $tier],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        // Execute instant self-activation (atomic FOR UPDATE transaction prevents double-charge)
        if (preg_match('/^rr_selfact_yes_(n|n2)$/', $datain, $m)) {
            $tier = $m[1];
            $cfg = rrule_get_tier($tier);
            if ((int) $cfg['request_enabled'] !== 1 || (int) $cfg['auto_activate'] !== 1) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($tx['tierDisabled'] ?? 'فعال‌سازی فوری غیرفعال است.'), 'show_alert' => true]);
                return true;
            }
            $minBal = (int) $cfg['min_activation_balance'];
            $balance = 0.0;
            try {
                $pdo->beginTransaction();
                $uLock = $pdo->prepare("SELECT * FROM user WHERE id = ? FOR UPDATE");
                $uLock->execute([(string) $from_id]);
                $fresh = $uLock->fetch(PDO::FETCH_ASSOC);
                if (!is_array($fresh) || (string) ($fresh['agent'] ?? 'f') !== 'f') {
                    $pdo->rollBack();
                    sendmessage($from_id, $textbotlang['users']['agent']['isagent'] ?? '❌ شما هم‌اکنون نماینده هستید.', null, 'HTML');
                    return true;
                }
                $balance = rrule_user_default_balance($fresh);
                if ($balance < $minBal) {
                    $pdo->rollBack();
                    [$msg, $kb] = rrule_render_tier_screen($tier, $fresh, $uLang);
                    Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
                    return true;
                }
                if ($cfg['activation_mode'] === 'fee' && $minBal > 0) {
                    if (function_exists('wallet_credit')) {
                        wallet_credit($from_id, -$minBal, rrule_default_currency());
                    } else {
                        $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ?")->execute([$minBal, (string) $from_id]);
                    }
                }
                $pdo->prepare("UPDATE user SET agent = ?, expire = NULL WHERE id = ?")->execute([$tier, (string) $from_id]);
                $pdo->prepare("DELETE FROM Requestagent WHERE id = ?")->execute([(string) $from_id]);
                $pdo->commit();
                if (function_exists('clearSelectCache')) {
                    clearSelectCache('user');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('rrule selfact tx: ' . $e->getMessage());
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'خطا در فعال‌سازی؛ هیچ مبلغی کسر نشد.', 'show_alert' => true]);
                return true;
            }
            rrule_on_agent_activated((string) $from_id, $tier, true);
            $updated = select('user', '*', 'id', (string) $from_id, 'select', ['cache' => false]);
            $msg = strtr(
                (string) ($tx['selfActivateDone'] ?? '🎉 <b>تبریک! حساب نمایندگی شما ({tier}) فعال شد.</b>'),
                ['{tier}' => htmlspecialchars(rrule_tier_label($tier, $uLang))]
            );
            $msg .= rrule_agent_status_card($updated ?: $fresh, $uLang);
            Editmessagetext($from_id, $message_id, $msg, null, 'HTML');

            $atx = rrule_adm_tx('fa');
            $unameShow = (!in_array((string) ($username ?? ''), ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $username : '—';
            $rep = strtr(
                (string) ($atx['reportSelfActivated'] ?? "🎉 <b>فعال‌سازی خودکار نمایندگی</b>\n👤 کاربر: <code>{id}</code> ({username})\n🏷 سطح: {tier}\n👛 اعتبار: {balance}"),
                [
                    '{id}' => htmlspecialchars((string) $from_id),
                    '{username}' => htmlspecialchars($unameShow),
                    '{tier}' => htmlspecialchars(rrule_tier_label($tier, 'fa')),
                    '{balance}' => rrule_format_money(($updated['Balance'] ?? $balance), 'fa'),
                ]
            );
            rrule_report_channel($rep);
            return true;
        }

        return false;
    }
}

if (!function_exists('rrule_admin_hub_payload')) {
    function rrule_admin_hub_payload(): array
    {
        rrule_ensure_schema();
        global $pdo;
        $atx = rrule_adm_tx('fa');
        $tiers = rrule_get_all_tiers();
        $counts = ['n' => 0, 'n2' => 0];
        try {
            $st = $pdo->query("SELECT agent, COUNT(*) AS c FROM user WHERE agent IN ('n', 'n2') GROUP BY agent");
            if ($st) {
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $counts[(string) $r['agent']] = (int) $r['c'];
                }
            }
        } catch (Throwable $e) {
        }

        $fmtTier = function (string $tc, array $cfg) use ($counts, $atx): string {
            $on = (int) $cfg['request_enabled'] === 1 ? '✅' : '❌';
            $mode = $cfg['activation_mode'] === 'fee'
                ? (string) ($atx['modeShortFee'] ?? 'کسر هزینه')
                : (string) ($atx['modeShortCredit'] ?? 'اعتبار خرید');
            $quota = ((int) $cfg['quota_enabled'] === 1 && (float) $cfg['quota_min_gb'] > 0)
                ? rrule_format_gb($cfg['quota_min_gb']) . ' GB / ' . (int) $cfg['quota_days'] . 'd'
                : (string) ($atx['offLabel'] ?? 'خاموش');
            return "<b>" . htmlspecialchars(rrule_tier_label($tc, 'fa')) . "</b> ({$counts[$tc]})\n"
                . "• درخواست: {$on} | حالت: {$mode}\n"
                . "• حداقل موجودی: <b>" . rrule_format_money($cfg['min_activation_balance'], 'fa') . "</b>\n"
                . "• حداقل فروش دوره‌ای: <b>{$quota}</b>";
        };

        $text = (string) ($atx['hubTitle'] ?? "👑 <b>مدیریت اعتبار و حداقل فروش نمایندگان</b>")
            . "\n\n<blockquote>" . $fmtTier('n', $tiers['n']) . "</blockquote>"
            . "\n\n<blockquote>" . $fmtTier('n2', $tiers['n2']) . "</blockquote>";

        $masterOn = rrule_is_enabled();
        $kb = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $masterOn ? '✅ قوانین نمایندگی: روشن' : '❌ قوانین نمایندگی: خاموش', 'callback_data' => 'rradm:master', 'style' => $masterOn ? 'success' : 'danger'],
                ],
                [
                    ['text' => '⚙️ ' . rrule_tier_label('n', 'fa'), 'callback_data' => 'rradm:tier:n'],
                    ['text' => '⚙️ ' . rrule_tier_label('n2', 'fa'), 'callback_data' => 'rradm:tier:n2'],
                ],
                [
                    ['text' => strtr((string) ($atx['listBtn'] ?? '👥 لیست نمایندگان ({n})'), ['{n}' => (string) ($counts['n'] + $counts['n2'])]), 'callback_data' => 'rradm:list:1'],
                ],
                [
                    ['text' => (string) ($atx['runCronBtn'] ?? '🔄 بررسی حداقل فروش‌ها همین الان'), 'callback_data' => 'rradm:runcron'],
                ],
                [
                    ['text' => (string) ($atx['weeklyReportBtn'] ?? '📊 ارسال گزارش هفتگی به کانال'), 'callback_data' => 'rradm:weekly'],
                ],
                [
                    ['text' => '✏️ ویرایش متن پیام‌های نمایندگی', 'callback_data' => 'bt_group|fa|rrule'],
                ],
                [
                    ['text' => '❌ بستن', 'callback_data' => 'rradm:close', 'style' => 'danger'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        return [$text, $kb];
    }
}

if (!function_exists('rrule_admin_tier_payload')) {
    function rrule_admin_tier_payload(string $tier): array
    {
        $t = $tier === 'n2' ? 'n2' : 'n';
        $cfg = rrule_get_tier($t);
        $atx = rrule_adm_tx('fa');
        $modeLabel = $cfg['activation_mode'] === 'fee'
            ? (string) ($atx['modeShortFee'] ?? 'کسر هزینه')
            : (string) ($atx['modeShortCredit'] ?? 'اعتبار خرید');

        $text = "⚙️ <b>" . htmlspecialchars(rrule_tier_label($t, 'fa')) . "</b>\n\n"
            . "• ثبت درخواست: " . ($cfg['request_enabled'] ? '✅ فعال' : '❌ غیرفعال') . "\n"
            . "• حالت فعال‌سازی: <b>{$modeLabel}</b>\n"
            . "• حداقل موجودی/اعتبار: <b>" . rrule_format_money($cfg['min_activation_balance'], 'fa') . "</b>\n"
            . "• فعال‌سازی خودکار: " . ($cfg['auto_activate'] ? '✅ روشن' : '❌ خاموش (تایید ادمین)') . "\n"
            . "• الزام حداقل فروش دوره‌ای: " . ($cfg['quota_enabled'] ? '✅ فعال' : '❌ غیرفعال') . "\n"
            . "• حداقل فروش در دوره: <b>" . rrule_format_gb($cfg['quota_min_gb']) . " GB</b>\n"
            . "• طول دوره فروش: <b>" . (int) $cfg['quota_days'] . " روز</b>\n"
            . "• هشدار قبل از پایان: <b>" . (int) $cfg['warn_days_before'] . " روز</b>\n"
            . "• هشدار کمبود اعتبار: <b>" . ((int) ($cfg['low_credit_threshold'] ?? 0) > 0 ? rrule_format_money($cfg['low_credit_threshold'], 'fa') : 'خاموش') . "</b>";

        $kb = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => ($cfg['request_enabled'] ? '✅' : '❌') . ' ثبت درخواست', 'callback_data' => "rradm:toggle:{$t}:request_enabled"],
                    ['text' => ($cfg['auto_activate'] ? '✅' : '❌') . ' تایید خودکار', 'callback_data' => "rradm:toggle:{$t}:auto_activate"],
                ],
                [
                    ['text' => "💳 حالت: {$modeLabel}", 'callback_data' => "rradm:toggle:{$t}:activation_mode"],
                    ['text' => '💰 حداقل موجودی', 'callback_data' => "rradm:edit:{$t}:min_activation_balance"],
                ],
                [
                    ['text' => ($cfg['quota_enabled'] ? '✅' : '❌') . ' الزام حداقل فروش', 'callback_data' => "rradm:toggle:{$t}:quota_enabled"],
                    ['text' => '📊 حداقل گیگ', 'callback_data' => "rradm:edit:{$t}:quota_min_gb"],
                ],
                [
                    ['text' => '📅 طول دوره (روز)', 'callback_data' => "rradm:edit:{$t}:quota_days"],
                    ['text' => '⚠️ روز هشدار', 'callback_data' => "rradm:edit:{$t}:warn_days_before"],
                ],
                [
                    ['text' => '🔔 هشدار کمبود اعتبار', 'callback_data' => "rradm:edit:{$t}:low_credit_threshold"],
                ],
                [
                    ['text' => (string) ($atx['backHubBtn'] ?? '🔙 بازگشت'), 'callback_data' => 'rradm:hub'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        return [$text, $kb];
    }
}

if (!function_exists('rrule_admin_list_payload')) {
    function rrule_admin_list_payload(int $page = 1): array
    {
        global $pdo;
        $perPage = 8;
        $page = max(1, $page);
        $total = 0;
        try {
            $total = (int) $pdo->query("SELECT COUNT(*) FROM user WHERE agent IN ('n', 'n2')")->fetchColumn();
        } catch (Throwable $e) {
        }
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;
        $rows = [];
        try {
            $st = $pdo->prepare("SELECT * FROM user WHERE agent IN ('n', 'n2') ORDER BY id ASC LIMIT $perPage OFFSET $offset");
            $st->execute();
            $users = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $users = [];
        }

        foreach ($users as $u) {
            $snap = rrule_reseller_snapshot($u);
            $uname = (string) ($u['username'] ?? '');
            $who = (!in_array($uname, ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $uname : (string) $u['id'];
            $icon = $snap['status'] === 'met' ? '✅' : ($snap['status'] === 'warn' || $snap['status'] === 'overdue' ? '⚠️' : ($snap['exempt'] ? '♾' : '🔹'));
            $prog = $snap['quota_active'] ? (rrule_format_gb($snap['sold_gb']) . '/' . rrule_format_gb($snap['min_gb']) . 'G') : ($snap['exempt'] ? 'معاف' : 'آزاد');
            $rows[] = [['text' => "{$icon} {$who} ({$snap['tier']}) — {$prog}", 'callback_data' => 'rradm:user:' . $u['id']]];
        }

        $nav = [];
        if ($page > 1) {
            $nav[] = ['text' => '◀️ قبلی', 'callback_data' => 'rradm:list:' . ($page - 1)];
        }
        if ($page < $totalPages) {
            $nav[] = ['text' => 'بعدی ▶️', 'callback_data' => 'rradm:list:' . ($page + 1)];
        }
        if (!empty($nav)) {
            $rows[] = $nav;
        }
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 'rradm:hub']];

        $text = "👥 <b>لیست نمایندگان</b> ({$total}) — صفحه {$page}/{$totalPages}";
        return [$text, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('rrule_admin_user_payload')) {
    function rrule_admin_user_payload(string $idUser): array
    {
        $u = select('user', '*', 'id', $idUser, 'select', ['cache' => false]);
        if (!is_array($u) || !in_array($u['agent'] ?? 'f', ['n', 'n2'], true)) {
            return ['❌ این کاربر در حال حاضر نماینده نیست.', json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'rradm:hub']]]], JSON_UNESCAPED_UNICODE)];
        }
        $snap = rrule_reseller_snapshot($u);
        $uname = (string) ($u['username'] ?? '');
        $unameShow = (!in_array($uname, ['', 'none', 'NOT_USERNAME'], true)) ? '@' . $uname : '—';
        $state = $snap['state'];

        $text = "👤 <b>مدیریت حداقل فروش نماینده</b>\n\n"
            . "• آیدی: <code>" . htmlspecialchars($idUser) . "</code> (" . htmlspecialchars($unameShow) . ")\n"
            . "• سطح: <b>" . htmlspecialchars(rrule_tier_label($snap['tier'], 'fa')) . "</b>\n"
            . "• موجودی / اعتبار خرید: <b>" . rrule_format_money($snap['balance'], 'fa') . "</b>\n"
            . "• معاف از حداقل فروش: " . ($snap['exempt'] ? '✅ بله' : '❌ خیر') . "\n"
            . "• حداقل فروش اختصاصی: <b>" . ($snap['has_custom_gb'] ? rrule_format_gb($snap['min_gb']) . ' GB' : 'پیش‌فرض سطح (' . rrule_format_gb($snap['min_gb']) . ' GB)') . "</b>\n"
            . "• طول دوره: <b>" . ($snap['has_custom_days'] ? $snap['days'] . ' روز (اختصاصی)' : $snap['days'] . ' روز (پیش‌فرض)') . "</b>\n"
            . "• فروش این دوره: <b>" . rrule_format_gb($snap['sold_gb']) . " / " . rrule_format_gb($snap['min_gb']) . " GB</b> (" . $snap['percent'] . "%)\n"
            . "• پایان دوره: <b>" . rrule_format_date($snap['period_end'], 'fa') . "</b>" . ($snap['period_end'] > 0 ? " ({$snap['days_left']} روز مانده)" : '');

        $rows = [
            [
                ['text' => ($snap['exempt'] ? '♾ لغو معافیت' : '♾ معاف از حداقل فروش'), 'callback_data' => "rradm:uact:{$idUser}:exempt"],
                ['text' => '🔄 شروع دوره جدید', 'callback_data' => "rradm:uact:{$idUser}:reset"],
            ],
            [
                ['text' => '📊 حداقل فروش اختصاصی (GB)', 'callback_data' => "rradm:uact:{$idUser}:editgb"],
                ['text' => '📅 دوره اختصاصی (روز)', 'callback_data' => "rradm:uact:{$idUser}:editdays"],
            ],
            [
                ['text' => '➕ تمدید +۳۰ روز', 'callback_data' => "rradm:uact:{$idUser}:ext30"],
                ['text' => '↩️ بازگشت به پیش‌فرض', 'callback_data' => "rradm:uact:{$idUser}:clearcustom"],
            ],
            [
                ['text' => '🚫 لغو نمایندگی (تبدیل به عادی)', 'callback_data' => "rradm:uact:{$idUser}:demote"],
            ],
            [
                ['text' => '👤 پروفایل کاربر', 'callback_data' => 'manageuser_' . $idUser],
                ['text' => '🔙 لیست', 'callback_data' => 'rradm:list:1'],
            ],
        ];
        return [$text, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('rrule_admin_dispatch')) {
    function rrule_admin_dispatch(): bool
    {
        global $from_id, $message_id, $callback_query_id, $datain, $text, $user, $adminrulecheck, $textbotlang, $backadmin;
        if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
            return false;
        }
        $datain = (string) ($datain ?? '');
        $text = (string) ($text ?? '');
        $stepNow = (string) ($user['step'] ?? '');
        $atx = rrule_adm_tx('fa');
        $isEntry = $text !== '' && $text === (string) ($atx['btn'] ?? '👑 قوانین و حداقل فروش نمایندگان');
        $isCb = strpos($datain, 'rradm:') === 0;
        $isStep = $stepNow === 'rradm_edit' || $stepNow === 'rradm_uedit';

        if (!$isEntry && !$isCb && !$isStep) {
            return false;
        }
        rrule_ensure_schema();

        if ($isEntry) {
            [$msg, $kb] = rrule_admin_hub_payload();
            sendmessage($from_id, $msg, $kb, 'HTML');
            return true;
        }

        if ($datain === 'rradm:close') {
            step('home', $from_id);
            deletemessage($from_id, $message_id);
            return true;
        }

        if ($datain === 'rradm:master') {
            rrule_set_enabled(!rrule_is_enabled());
            [$msg, $kb] = rrule_admin_hub_payload();
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if ($datain === 'rradm:hub') {
            step('home', $from_id);
            [$msg, $kb] = rrule_admin_hub_payload();
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if ($datain === 'rradm:weekly') {
            rrule_send_weekly_report();
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => (string) ($atx['weeklySentToast'] ?? 'گزارش هفتگی به کانال ارسال شد.'), 'show_alert' => true]);
            return true;
        }

        if ($datain === 'rradm:runcron') {
            $res = rrule_cron_check(false);
            $alert = strtr(
                (string) ($atx['cronSummaryAlert'] ?? "بررسی شد: {checked} | شروع دوره: {init} | تمدید: {renewed} | لغو: {revoked} | هشدار: {warned}"),
                [
                    '{checked}' => (string) $res['checked'],
                    '{init}' => (string) $res['initialized'],
                    '{renewed}' => (string) $res['renewed'],
                    '{revoked}' => (string) $res['revoked'],
                    '{warned}' => (string) $res['warned'],
                ]
            );
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => $alert, 'show_alert' => true]);
            [$msg, $kb] = rrule_admin_hub_payload();
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:tier:(n|n2)$/', $datain, $m)) {
            step('home', $from_id);
            [$msg, $kb] = rrule_admin_tier_payload($m[1]);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:toggle:(n|n2):(request_enabled|auto_activate|activation_mode|quota_enabled)$/', $datain, $m)) {
            $tier = $m[1];
            $field = $m[2];
            $cfg = rrule_get_tier($tier);
            if ($field === 'activation_mode') {
                $newVal = $cfg['activation_mode'] === 'fee' ? 'credit' : 'fee';
            } else {
                $newVal = (int) $cfg[$field] === 1 ? 0 : 1;
            }
            rrule_save_tier($tier, [$field => $newVal]);
            [$msg, $kb] = rrule_admin_tier_payload($tier);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:edit:(n|n2):(min_activation_balance|quota_min_gb|quota_days|warn_days_before|low_credit_threshold)$/', $datain, $m)) {
            $tier = $m[1];
            $field = $m[2];
            update('user', 'Processing_value', json_encode(['tier' => $tier, 'field' => $field]), 'id', (string) $from_id);
            step('rradm_edit', $from_id);
            $prompts = [
                'min_activation_balance' => (string) ($atx['askMinBalance'] ?? '💰 حداقل موجودی/اعتبار خرید را به عدد (تومان) ارسال کنید (۰ = بدون محدودیت):'),
                'quota_min_gb' => (string) ($atx['askMinGb'] ?? '📊 حداقل حجم فروش در هر دوره (به گیگابایت) را ارسال کنید (مثال: 300):'),
                'quota_days' => (string) ($atx['askQuotaDays'] ?? '📅 طول هر دوره فروش را به روز ارسال کنید (مثال: 30):'),
                'warn_days_before' => (string) ($atx['askWarnDays'] ?? '⚠️ چند روز قبل از پایان دوره هشدار ارسال شود؟ (۰ = بدون هشدار):'),
                'low_credit_threshold' => (string) ($atx['askLowCredit'] ?? '🔔 آستانه هشدار کمبود اعتبار نماینده را به تومان ارسال کنید (۰ = خاموش):'),
            ];
            sendmessage($from_id, $prompts[$field], $backadmin, 'HTML');
            return true;
        }

        if ($stepNow === 'rradm_edit' && $text !== '') {
            $ctx = json_decode((string) ($user['Processing_value'] ?? ''), true);
            if (!is_array($ctx) || empty($ctx['tier']) || empty($ctx['field'])) {
                step('home', $from_id);
                return true;
            }
            $tier = $ctx['tier'] === 'n2' ? 'n2' : 'n';
            $field = (string) $ctx['field'];
            $clean = str_replace([',', ' ', '٬'], '', $text);
            if ($field === 'quota_min_gb') {
                if (!is_numeric($clean) || (float) $clean < 0) {
                    sendmessage($from_id, (string) ($textbotlang['common']['invalidInput'] ?? '❌ ورودی نامعتبر است.'), $backadmin, 'HTML');
                    return true;
                }
                rrule_save_tier($tier, ['quota_min_gb' => (float) $clean]);
            } else {
                if (!ctype_digit($clean)) {
                    sendmessage($from_id, (string) ($textbotlang['common']['invalidInput'] ?? '❌ ورودی نامعتبر است.'), $backadmin, 'HTML');
                    return true;
                }
                $val = (int) $clean;
                if ($field === 'quota_days' && ($val < 1 || $val > 365)) {
                    sendmessage($from_id, (string) ($textbotlang['common']['invalidInput'] ?? '❌ عدد باید بین ۱ تا ۳۶۵ باشد.'), $backadmin, 'HTML');
                    return true;
                }
                rrule_save_tier($tier, [$field => $val]);
            }
            step('home', $from_id);
            [$msg, $kb] = rrule_admin_tier_payload($tier);
            sendmessage($from_id, "✅ ذخیره شد.\n\n" . $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:list:(\d+)$/', $datain, $m)) {
            [$msg, $kb] = rrule_admin_list_payload((int) $m[1]);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:user:(\w+)$/', $datain, $m)) {
            [$msg, $kb] = rrule_admin_user_payload($m[1]);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if (preg_match('/^rradm:uact:(\w+):(exempt|reset|ext30|demote|demotego|clearcustom|editgb|editdays)$/', $datain, $m)) {
            $uid = $m[1];
            $act = $m[2];
            $target = select('user', '*', 'id', $uid, 'select', ['cache' => false]);
            if (!is_array($target)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'کاربر یافت نشد.', 'show_alert' => true]);
                return true;
            }
            $tTier = ((string) ($target['agent'] ?? 'n') === 'n2') ? 'n2' : 'n';
            $curState = rrule_get_user_state($uid);

            if ($act === 'exempt') {
                rrule_save_user_state($uid, ['tier' => $tTier, 'exempt' => ((int) ($curState['exempt'] ?? 0) === 1 ? 0 : 1)]);
            } elseif ($act === 'reset') {
                rrule_on_agent_activated($uid, $tTier, true);
            } elseif ($act === 'ext30') {
                $base = max(time(), (int) ($curState['period_end'] ?? 0));
                $start = (int) ($curState['period_start'] ?? 0) > 0 ? (int) $curState['period_start'] : time();
                rrule_save_user_state($uid, ['tier' => $tTier, 'period_start' => $start, 'period_end' => $base + (30 * 86400), 'warned_cycle_end' => 0]);
            } elseif ($act === 'clearcustom') {
                rrule_save_user_state($uid, ['tier' => $tTier, 'custom_min_gb' => null, 'custom_days' => null]);
            } elseif ($act === 'demote') {
                $kb = json_encode(['inline_keyboard' => [
                    [['text' => '🚫 بله، لغو نمایندگی شود', 'callback_data' => "rradm:uact:{$uid}:demotego", 'style' => 'danger']],
                    [['text' => '🔙 انصراف', 'callback_data' => "rradm:user:{$uid}"]],
                ]], JSON_UNESCAPED_UNICODE);
                Editmessagetext($from_id, $message_id, "⚠️ آیا از لغو نمایندگی کاربر <code>{$uid}</code> و تبدیل به کاربر عادی مطمئن هستید؟", $kb, 'HTML');
                return true;
            } elseif ($act === 'demotego') {
                rrule_revoke_reseller($uid, 'manual');
                [$msg, $kb] = rrule_admin_list_payload(1);
                Editmessagetext($from_id, $message_id, "✅ نمایندگی کاربر <code>{$uid}</code> لغو شد.\n\n" . $msg, $kb, 'HTML');
                return true;
            } elseif ($act === 'editgb' || $act === 'editdays') {
                update('user', 'Processing_value', json_encode(['uid' => $uid, 'field' => $act]), 'id', (string) $from_id);
                step('rradm_uedit', $from_id);
                $prompt = $act === 'editgb'
                    ? '📊 حداقل گیگ فروش اختصاصی برای این نماینده را ارسال کنید (۰ یا خالی برای بازگشت به پیش‌فرض سطح):'
                    : '📅 طول دوره اختصاصی (روز) برای این نماینده را ارسال کنید (مثال: 30):';
                sendmessage($from_id, $prompt, $backadmin, 'HTML');
                return true;
            }
            [$msg, $kb] = rrule_admin_user_payload($uid);
            Editmessagetext($from_id, $message_id, $msg, $kb, 'HTML');
            return true;
        }

        if ($stepNow === 'rradm_uedit' && $text !== '') {
            $ctx = json_decode((string) ($user['Processing_value'] ?? ''), true);
            if (!is_array($ctx) || empty($ctx['uid']) || empty($ctx['field'])) {
                step('home', $from_id);
                return true;
            }
            $uid = (string) $ctx['uid'];
            $field = (string) $ctx['field'];
            $clean = str_replace([',', ' ', '٬'], '', $text);
            if ($field === 'editgb') {
                if (!is_numeric($clean) || (float) $clean < 0) {
                    sendmessage($from_id, (string) ($textbotlang['common']['invalidInput'] ?? '❌ ورودی نامعتبر است.'), $backadmin, 'HTML');
                    return true;
                }
                rrule_save_user_state($uid, ['custom_min_gb' => (float) $clean > 0 ? (float) $clean : null]);
            } else {
                if (!ctype_digit($clean) || (int) $clean < 1 || (int) $clean > 365) {
                    sendmessage($from_id, (string) ($textbotlang['common']['invalidInput'] ?? '❌ عدد باید بین ۱ تا ۳۶۵ باشد.'), $backadmin, 'HTML');
                    return true;
                }
                rrule_save_user_state($uid, ['custom_days' => (int) $clean]);
            }
            step('home', $from_id);
            [$msg, $kb] = rrule_admin_user_payload($uid);
            sendmessage($from_id, "✅ ذخیره شد.\n\n" . $msg, $kb, 'HTML');
            return true;
        }

        return false;
    }
}

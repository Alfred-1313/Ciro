<?php
/**
 * growth_automation.php
 * 1) اتوماسیون رشد و بازگشت مشتری:
 *    - پیگیری کاربرانی که تست رایگان گرفتند ولی خرید نکردند (test_no_buy)
 *    - بازگشت مشتریان غیرفعال (winback_30d) همراه با کد تخفیف یک‌بارمصرف اختصاصی
 * 2) ارسال همگانی هوشمند با سگمنت‌بندی دقیق + پشتیبانی از ایموجی پریمیوم
 */

if (!function_exists('growth_ensure_schema')) {
    function growth_ensure_schema(): void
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
            $pdo->exec("CREATE TABLE IF NOT EXISTS growth_automation_rules (
                rule_key VARCHAR(32) PRIMARY KEY,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                delay_hours INT UNSIGNED NOT NULL DEFAULT 24,
                max_age_days INT UNSIGNED NOT NULL DEFAULT 7,
                cooldown_days INT UNSIGNED NOT NULL DEFAULT 30,
                discount_enabled TINYINT(1) NOT NULL DEFAULT 1,
                discount_mode VARCHAR(16) NOT NULL DEFAULT 'percent',
                discount_value DECIMAL(12,2) NOT NULL DEFAULT 15,
                discount_valid_hours INT UNSIGNED NOT NULL DEFAULT 24,
                discount_product VARCHAR(100) NOT NULL DEFAULT 'all',
                message_fa TEXT NULL,
                message_en TEXT NULL,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS growth_automation_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                rule_key VARCHAR(32) NOT NULL,
                id_user VARCHAR(64) NOT NULL,
                discount_code VARCHAR(64) NOT NULL DEFAULT '',
                sent_at INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(24) NOT NULL DEFAULT 'sent',
                KEY idx_ga_rule_user (rule_key, id_user, sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $now = time();
            $defaultTestFa = "سلام {name} عزیز 👋\n\nامیدواریم از تست رایگان راضی بوده باشید! برای اولین خرید شما یک کد تخفیف اختصاصی <b>{value}</b> آماده کردیم:\n\n🎟 کد تخفیف: <code>{code}</code>\n⏳ اعتبار: <b>{hours} ساعت</b>\n\n<blockquote>روی دکمه زیر بزنید تا کد به‌صورت خودکار روی حسابتان فعال شود.</blockquote>";
            $defaultTestEn = "Hi {name} 👋\n\nHope you enjoyed your free trial! Here is a personal <b>{value}</b> discount for your first purchase:\n\n🎟 Code: <code>{code}</code>\n⏳ Valid for: <b>{hours}h</b>";
            $defaultWbFa = "سلام {name} عزیز 👋\n\nمدتی هست که از ما اشتراک تهیه نکردید؛ برای بازگشت شما یک کد تخفیف ویژه <b>{value}</b> فعال کردیم:\n\n🎟 کد تخفیف: <code>{code}</code>\n⏳ اعتبار: <b>{hours} ساعت</b>\n\n<blockquote>روی دکمه زیر بزنید تا کد به‌صورت خودکار روی حسابتان اعمال شود.</blockquote>";
            $defaultWbEn = "Hi {name} 👋\n\nWe miss you! Here is a personal <b>{value}</b> welcome-back discount:\n\n🎟 Code: <code>{code}</code>\n⏳ Valid for: <b>{hours}h</b>";

            $seed = $pdo->prepare("INSERT IGNORE INTO growth_automation_rules
                (rule_key, enabled, delay_hours, max_age_days, cooldown_days, discount_enabled, discount_mode, discount_value, discount_valid_hours, discount_product, message_fa, message_en, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $seed->execute(['test_no_buy', 0, 24, 7, 365, 1, 'percent', 15, 24, 'all', $defaultTestFa, $defaultTestEn, $now]);
            $seed->execute(['winback_30d', 0, 720, 90, 45, 1, 'percent', 25, 48, 'all', $defaultWbFa, $defaultWbEn, $now]);
        } catch (Throwable $e) {
            error_log('growth_ensure_schema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('growth_get_rule')) {
    function growth_get_rule(string $ruleKey): array
    {
        growth_ensure_schema();
        global $pdo;
        $key = $ruleKey === 'winback_30d' ? 'winback_30d' : 'test_no_buy';
        try {
            $st = $pdo->prepare("SELECT * FROM growth_automation_rules WHERE rule_key = ? LIMIT 1");
            $st->execute([$key]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'rule_key' => (string) $row['rule_key'],
                    'enabled' => (int) $row['enabled'] === 1 ? 1 : 0,
                    'delay_hours' => max(1, (int) $row['delay_hours']),
                    'max_age_days' => max(1, (int) $row['max_age_days']),
                    'cooldown_days' => max(1, (int) $row['cooldown_days']),
                    'discount_enabled' => (int) $row['discount_enabled'] === 1 ? 1 : 0,
                    'discount_mode' => $row['discount_mode'] === 'fixed' ? 'fixed' : 'percent',
                    'discount_value' => max(0.0, (float) $row['discount_value']),
                    'discount_valid_hours' => max(1, (int) $row['discount_valid_hours']),
                    'discount_product' => trim((string) ($row['discount_product'] ?: 'all')),
                    'message_fa' => (string) ($row['message_fa'] ?? ''),
                    'message_en' => (string) ($row['message_en'] ?? ''),
                    'updated_at' => (int) $row['updated_at'],
                ];
            }
        } catch (Throwable $e) {
            error_log('growth_get_rule: ' . $e->getMessage());
        }
        return [
            'rule_key' => $key,
            'enabled' => 0,
            'delay_hours' => $key === 'winback_30d' ? 720 : 24,
            'max_age_days' => $key === 'winback_30d' ? 90 : 7,
            'cooldown_days' => $key === 'winback_30d' ? 45 : 365,
            'discount_enabled' => 1,
            'discount_mode' => 'percent',
            'discount_value' => $key === 'winback_30d' ? 25.0 : 15.0,
            'discount_valid_hours' => $key === 'winback_30d' ? 48 : 24,
            'discount_product' => 'all',
            'message_fa' => '',
            'message_en' => '',
            'updated_at' => 0,
        ];
    }
}

if (!function_exists('growth_get_all_rules')) {
    function growth_get_all_rules(): array
    {
        return [
            'test_no_buy' => growth_get_rule('test_no_buy'),
            'winback_30d' => growth_get_rule('winback_30d'),
        ];
    }
}

if (!function_exists('growth_save_rule')) {
    function growth_save_rule(string $ruleKey, array $data): bool
    {
        growth_ensure_schema();
        global $pdo;
        $key = $ruleKey === 'winback_30d' ? 'winback_30d' : 'test_no_buy';
        $cur = growth_get_rule($key);
        $enabled = array_key_exists('enabled', $data) ? ((int) $data['enabled'] ? 1 : 0) : $cur['enabled'];
        $delayHours = max(1, (int) ($data['delay_hours'] ?? $cur['delay_hours']));
        $maxAgeDays = max(1, (int) ($data['max_age_days'] ?? $cur['max_age_days']));
        $cooldownDays = max(1, (int) ($data['cooldown_days'] ?? $cur['cooldown_days']));
        $discEnabled = array_key_exists('discount_enabled', $data) ? ((int) $data['discount_enabled'] ? 1 : 0) : $cur['discount_enabled'];
        $discMode = ($data['discount_mode'] ?? $cur['discount_mode']) === 'fixed' ? 'fixed' : 'percent';
        $discVal = max(0.0, (float) ($data['discount_value'] ?? $cur['discount_value']));
        if ($discMode === 'percent' && $discVal > 100) {
            $discVal = 100.0;
        }
        $discHours = max(1, min(720, (int) ($data['discount_valid_hours'] ?? $cur['discount_valid_hours'])));
        $discProd = trim((string) ($data['discount_product'] ?? $cur['discount_product']));
        if ($discProd === '') {
            $discProd = 'all';
        }
        $msgFa = (string) ($data['message_fa'] ?? $cur['message_fa']);
        $msgEn = (string) ($data['message_en'] ?? $cur['message_en']);

        try {
            $st = $pdo->prepare("INSERT INTO growth_automation_rules
                (rule_key, enabled, delay_hours, max_age_days, cooldown_days, discount_enabled, discount_mode, discount_value, discount_valid_hours, discount_product, message_fa, message_en, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    enabled = VALUES(enabled),
                    delay_hours = VALUES(delay_hours),
                    max_age_days = VALUES(max_age_days),
                    cooldown_days = VALUES(cooldown_days),
                    discount_enabled = VALUES(discount_enabled),
                    discount_mode = VALUES(discount_mode),
                    discount_value = VALUES(discount_value),
                    discount_valid_hours = VALUES(discount_valid_hours),
                    discount_product = VALUES(discount_product),
                    message_fa = VALUES(message_fa),
                    message_en = VALUES(message_en),
                    updated_at = VALUES(updated_at)");
            return $st->execute([
                $key, $enabled, $delayHours, $maxAgeDays, $cooldownDays,
                $discEnabled, $discMode, $discVal, $discHours, $discProd,
                $msgFa, $msgEn, time(),
            ]);
        } catch (Throwable $e) {
            error_log('growth_save_rule: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('growth_test_service_name')) {
    function growth_test_service_name(): string
    {
        global $textbotlang;
        $n = trim((string) ($textbotlang['common']['labels']['testServiceName'] ?? ''));
        return $n !== '' ? $n : 'سرویس تست';
    }
}

if (!function_exists('growth_eligible_users')) {
    function growth_eligible_users(string $ruleKey, int $limit = 25): array
    {
        growth_ensure_schema();
        global $pdo;
        $rule = growth_get_rule($ruleKey);
        $limit = max(1, min(500, $limit));
        $now = time();
        $minTs = $now - ($rule['max_age_days'] * 86400);
        $maxTs = $now - ($rule['delay_hours'] * 3600);
        $cooldownTs = $now - ($rule['cooldown_days'] * 86400);
        $testName = growth_test_service_name();

        if ($minTs >= $maxTs) {
            return [];
        }

        try {
            if ($rule['rule_key'] === 'test_no_buy') {
                $sql = "SELECT u.id, u.username, u.first_name, u.namecustom, u.lang
                    FROM user u
                    WHERE u.User_Status = 'Active'
                      AND u.agent = 'f'
                      AND EXISTS (
                          SELECT 1 FROM invoice it
                          WHERE it.id_user = u.id
                            AND (it.name_product = :tname OR LOWER(COALESCE(it.name_product, '')) = 'usertest'
                                 OR CAST(COALESCE(it.price_product, '0') AS DECIMAL(18,2)) = 0)
                            AND CAST(it.time_sell AS UNSIGNED) BETWEEN :min_ts AND :max_ts
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM invoice ip
                          WHERE ip.id_user = u.id
                            AND CAST(COALESCE(ip.price_product, '0') AS DECIMAL(18,2)) > 0
                            AND LOWER(COALESCE(ip.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                            AND ip.name_product != :tname2 AND LOWER(COALESCE(ip.name_product, '')) != 'usertest'
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM Payment_report pr
                          WHERE pr.id_user = u.id
                            AND LOWER(COALESCE(pr.payment_Status, '')) IN ('paid', 'success')
                            AND CAST(COALESCE(pr.price, '0') AS DECIMAL(18,2)) > 0
                            AND LOWER(COALESCE(pr.Payment_Method, '')) NOT IN ('add balance by admin', 'low balance by admin', 'gift', 'discount', 'commission', 'affiliate', 'reward', 'refund', 'wheel', 'bonus')
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM growth_automation_log gl
                          WHERE gl.rule_key = 'test_no_buy' AND gl.id_user = u.id
                      )
                    LIMIT $limit";
                $st = $pdo->prepare($sql);
                $st->execute([':tname' => $testName, ':tname2' => $testName, ':min_ts' => $minTs, ':max_ts' => $maxTs]);
                return $st->fetchAll(PDO::FETCH_ASSOC);
            }

            // winback_30d
            $sql = "SELECT u.id, u.username, u.first_name, u.namecustom, u.lang,
                           MAX(CAST(ip.time_sell AS UNSIGNED)) AS last_buy_ts
                FROM user u
                INNER JOIN invoice ip ON ip.id_user = u.id
                WHERE u.User_Status = 'Active'
                  AND u.agent = 'f'
                  AND CAST(COALESCE(ip.price_product, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(ip.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                  AND ip.name_product != :tname AND LOWER(COALESCE(ip.name_product, '')) != 'usertest'
                  AND NOT EXISTS (
                      SELECT 1 FROM invoice ia
                      WHERE ia.id_user = u.id
                        AND ia.Status = 'active'
                        AND CAST(COALESCE(ia.price_product, '0') AS DECIMAL(18,2)) > 0
                        AND ia.name_product != :tname2 AND LOWER(COALESCE(ia.name_product, '')) != 'usertest'
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM growth_automation_log gl
                      WHERE gl.rule_key = 'winback_30d'
                        AND gl.id_user = u.id
                        AND gl.sent_at >= :cooldown_ts
                  )
                GROUP BY u.id
                HAVING last_buy_ts BETWEEN :min_ts AND :max_ts
                LIMIT $limit";
            $st = $pdo->prepare($sql);
            $st->execute([':tname' => $testName, ':tname2' => $testName, ':cooldown_ts' => $cooldownTs, ':min_ts' => $minTs, ':max_ts' => $maxTs]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('growth_eligible_users: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('growth_eligible_count')) {
    function growth_eligible_count(string $ruleKey): int
    {
        return count(growth_eligible_users($ruleKey, 500));
    }
}

if (!function_exists('growth_cron_run')) {
    function growth_cron_run(bool $dryRun = false, int $batchLimit = 25, ?string $onlyRule = null): array
    {
        growth_ensure_schema();
        global $pdo;
        $rules = $onlyRule !== null ? [growth_get_rule($onlyRule)] : array_values(growth_get_all_rules());
        $summary = ['sent' => 0, 'blocked' => 0, 'failed' => 0, 'rules_run' => 0];
        $botUname = function_exists('camp_bot_username') ? camp_bot_username() : '';

        foreach ($rules as $rule) {
            if ($onlyRule === null && (int) $rule['enabled'] !== 1) {
                continue;
            }
            $summary['rules_run']++;
            $targets = growth_eligible_users($rule['rule_key'], $batchLimit);
            $prefix = $rule['rule_key'] === 'winback_30d' ? 'WB' : 'TS';

            foreach ($targets as $u) {
                $uid = (string) $u['id'];
                if ($dryRun) {
                    $summary['sent']++;
                    continue;
                }
                $uLang = ((string) ($u['lang'] ?? 'fa') === 'en') ? 'en' : 'fa';
                $discCode = '';
                $valLabel = '';
                // Fixed-amount automation discounts are in primary currency (fa) only;
                // never issue a 50,000 Toman fixed code to an English USD customer.
                $canIssueDisc = (int) $rule['discount_enabled'] === 1
                    && (float) $rule['discount_value'] > 0
                    && function_exists('pdisc_add_bulk')
                    && ($rule['discount_mode'] === 'percent' || $uLang === 'fa');
                if ($canIssueDisc) {
                    $bulk = pdisc_add_bulk([
                        'code_product' => $rule['discount_product'] ?: 'all',
                        'mode' => $rule['discount_mode'],
                        'value' => (float) $rule['discount_value'],
                        'limit_total' => 1,
                        'limit_per_user' => 1,
                        'expiry' => time() + ((int) $rule['discount_valid_hours'] * 3600),
                        'first_buy_only' => $rule['rule_key'] === 'test_no_buy' ? 1 : 0,
                        'agent_scope' => 'f',
                        'apply_scope' => 'both',
                        'lang' => $uLang,
                        'enabled' => 1,
                    ], 1, $prefix, 6);
                    if (!empty($bulk['codes'][0])) {
                        $discCode = (string) $bulk['codes'][0];
                    }
                    $curCode = function_exists('currency_for_lang') ? currency_for_lang($uLang) : null;
                    $valLabel = $rule['discount_mode'] === 'fixed'
                        ? (function_exists('money') ? money((float) $rule['discount_value'], $curCode) : number_format((float) $rule['discount_value']))
                        : rtrim(rtrim(number_format((float) $rule['discount_value'], 2, '.', ''), '0'), '.') . '%';
                }

                $rawName = trim((string) ($u['first_name'] ?? ''));
                if ($rawName === '' || $rawName === 'none') {
                    $rawName = ($uLang === 'en' ? 'friend' : 'دوست');
                }
                $uTx = function_exists('lang_tab_texts') ? lang_tab_texts($uLang) : [];
                $gaTx = is_array($uTx['users']['GrowthAutomation'] ?? null) ? $uTx['users']['GrowthAutomation'] : [];
                $tpl = $uLang === 'en' && trim($rule['message_en']) !== '' ? $rule['message_en'] : $rule['message_fa'];
                $msg = strtr($tpl, [
                    '{name}' => htmlspecialchars($rawName),
                    '{code}' => htmlspecialchars($discCode),
                    '{value}' => htmlspecialchars($valLabel),
                    '{hours}' => (string) $rule['discount_valid_hours'],
                ]);

                $kb = null;
                if ($discCode !== '' && $botUname !== '') {
                    $claimLbl = (string) ($gaTx['claimBtn'] ?? ($uLang === 'en' ? '🛒 Claim discount' : '🛒 استفاده از تخفیف'));
                    $kb = json_encode(['inline_keyboard' => [[
                        ['text' => $claimLbl, 'url' => "https://t.me/{$botUname}?start=disc_{$discCode}"],
                    ]]], JSON_UNESCAPED_UNICODE);
                } else {
                    $buyLbl = (string) ($gaTx['buyBtn'] ?? ($uLang === 'en' ? '🛒 Buy service' : '🛒 خرید سرویس'));
                    $btnObj = function_exists('bt_button')
                        ? bt_button($uLang, 'users.GrowthAutomation.buyBtn', $buyLbl, 'buy', 'primary')
                        : ['text' => $buyLbl, 'callback_data' => 'buy'];
                    $kb = json_encode(['inline_keyboard' => [[$btnObj]]], JSON_UNESCAPED_UNICODE);
                }

                $status = 'failed';
                if (function_exists('sendmessage')) {
                    $resp = sendmessage($uid, $msg, $kb, 'HTML');
                    if (is_array($resp) && !empty($resp['ok'])) {
                        $status = 'sent';
                        $summary['sent']++;
                    } elseif (is_array($resp) && (stripos((string) ($resp['description'] ?? ''), 'blocked') !== false || stripos((string) ($resp['description'] ?? ''), 'deactivated') !== false)) {
                        $status = 'blocked';
                        $summary['blocked']++;
                    } else {
                        $summary['failed']++;
                    }
                } else {
                    $summary['failed']++;
                }

                try {
                    $pdo->prepare("INSERT INTO growth_automation_log (rule_key, id_user, discount_code, sent_at, status) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$rule['rule_key'], $uid, $discCode, time(), $status]);
                } catch (Throwable $e) {
                    error_log('growth_cron_run log: ' . $e->getMessage());
                }
            }
        }
        return $summary;
    }
}

if (!function_exists('growth_segment_user_ids')) {
    function growth_segment_user_ids(string $segment, array $opts = []): array
    {
        global $pdo;
        $lang = (string) ($opts['lang'] ?? 'all');
        $params = [];
        $where = ["u.User_Status = 'Active'"];
        if (in_array($lang, ['fa', 'en'], true)) {
            $where[] = "u.lang = :lang";
            $params[':lang'] = $lang;
        }

        try {
            $testName = growth_test_service_name();
            if ($segment === 'test_no_buy') {
                $where[] = "EXISTS (SELECT 1 FROM invoice it WHERE it.id_user = u.id AND (it.name_product = :tname OR LOWER(COALESCE(it.name_product,'')) = 'usertest' OR CAST(COALESCE(it.price_product,'0') AS DECIMAL(18,2)) = 0))";
                $where[] = "NOT EXISTS (SELECT 1 FROM invoice ip WHERE ip.id_user = u.id AND CAST(COALESCE(ip.price_product,'0') AS DECIMAL(18,2)) > 0 AND LOWER(COALESCE(ip.Status,'')) NOT IN ('unpaid','unpiad','removebyadmin','failed','canceled','cancelled') AND ip.name_product != :tname2 AND LOWER(COALESCE(ip.name_product,'')) != 'usertest')";
                $params[':tname'] = $testName;
                $params[':tname2'] = $testName;
            } elseif ($segment === 'inactive_days') {
                $days = max(1, (int) ($opts['days'] ?? 30));
                $cut = time() - ($days * 86400);
                $where[] = "EXISTS (SELECT 1 FROM invoice ip WHERE ip.id_user = u.id AND CAST(COALESCE(ip.price_product,'0') AS DECIMAL(18,2)) > 0 AND ip.name_product != :tname AND LOWER(COALESCE(ip.name_product,'')) != 'usertest')";
                $where[] = "NOT EXISTS (SELECT 1 FROM invoice ir WHERE ir.id_user = u.id AND CAST(COALESCE(ir.price_product,'0') AS DECIMAL(18,2)) > 0 AND CAST(ir.time_sell AS UNSIGNED) >= :cut)";
                $params[':tname'] = $testName;
                $params[':cut'] = $cut;
            } elseif ($segment === 'active_buyers') {
                $where[] = "EXISTS (SELECT 1 FROM invoice ia WHERE ia.id_user = u.id AND ia.Status = 'active' AND CAST(COALESCE(ia.price_product,'0') AS DECIMAL(18,2)) > 0 AND ia.name_product != :tname AND LOWER(COALESCE(ia.name_product,'')) != 'usertest')";
                $params[':tname'] = $testName;
            } elseif ($segment === 'vip_buyers') {
                $minSpent = max(1, (int) ($opts['min_spent'] ?? 1000000));
                $where[] = "(SELECT COALESCE(SUM(CAST(COALESCE(iv.price_product,'0') AS DECIMAL(18,2))), 0) FROM invoice iv WHERE iv.id_user = u.id AND CAST(COALESCE(iv.price_product,'0') AS DECIMAL(18,2)) > 0 AND LOWER(COALESCE(iv.Status,'')) NOT IN ('unpaid','unpiad','removebyadmin','failed','canceled','cancelled') AND iv.name_product != :tname AND LOWER(COALESCE(iv.name_product,'')) != 'usertest') >= :min_spent";
                $params[':tname'] = $testName;
                $params[':min_spent'] = $minSpent;
            } elseif ($segment === 'resellers_all') {
                $where[] = "u.agent IN ('n', 'n2')";
            } elseif ($segment === 'resellers_risk') {
                $sql = "SELECT u.* FROM user u WHERE " . implode(' AND ', $where) . " AND u.agent IN ('n', 'n2')";
                $st = $pdo->prepare($sql);
                $st->execute($params);
                $ids = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    if (function_exists('rrule_reseller_snapshot')) {
                        $snap = rrule_reseller_snapshot($u);
                        if (in_array($snap['status'], ['warn', 'overdue'], true)) {
                            $ids[] = (string) $u['id'];
                        }
                    }
                }
                return $ids;
            } elseif ($segment === 'campaign') {
                $slug = function_exists('camp_slug_clean') ? camp_slug_clean((string) ($opts['slug'] ?? '')) : trim((string) ($opts['slug'] ?? ''));
                if ($slug === '') {
                    return [];
                }
                $where[] = "u.source_campaign = :slug";
                $params[':slug'] = $slug;
            }

            $sql = "SELECT u.id FROM user u WHERE " . implode(' AND ', $where);
            $st = $pdo->prepare($sql);
            $st->execute($params);
            return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            error_log('growth_segment_user_ids: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('growth_broadcast_enqueue')) {
    function growth_broadcast_enqueue(array $userIds, string $messageHtml, string $btnType, string $pin, string $lang, string $adminId): array
    {
        $cronDir = __DIR__ . '/cronbot';
        $usersFile = $cronDir . '/users.json';
        $infoFile = $cronDir . '/info';
        if (is_file($usersFile)) {
            $cur = json_decode((string) @file_get_contents($usersFile), true);
            if (is_array($cur) && count($cur) > 0) {
                return [false, 'busy'];
            }
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('strval', $userIds), fn($x) => $x !== '')));
        if (empty($cleanIds)) {
            return [false, 'empty'];
        }
        $allowedBtns = ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'];
        $btn = in_array($btnType, $allowedBtns, true) ? $btnType : 'none';
        $pinVal = $pin === 'yes' ? 'yes' : 'no';
        $langVal = in_array($lang, ['fa', 'en'], true) ? $lang : 'fa';

        $msgId = 0;
        if (function_exists('sendmessage') && $adminId !== '') {
            $resp = sendmessage($adminId, '📣 ارسال همگانی هوشمند در صف قرار گرفت — تعداد: <b>' . count($cleanIds) . '</b> کاربر', null, 'HTML');
            if (is_array($resp) && !empty($resp['result']['message_id'])) {
                $msgId = (int) $resp['result']['message_id'];
            }
        }

        $queue = array_map(fn($id) => ['id' => $id], $cleanIds);
        $info = [
            'id_admin' => $adminId,
            'type' => 'sendmessage',
            'id_message' => $msgId,
            'lang' => $langVal,
            'message' => $messageHtml,
            'btnmessage' => $btn,
            'pingmessage' => $pinVal,
            'hint' => 'smart_broadcast',
            'copy' => 0,
            'sent' => 0,
            'blocked' => 0,
            'failed' => 0,
        ];
        file_put_contents($usersFile, json_encode($queue, JSON_UNESCAPED_UNICODE), LOCK_EX);
        file_put_contents($infoFile, json_encode($info, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return [true, count($cleanIds)];
    }
}

if (!function_exists('growth_hub_payload')) {
    function growth_hub_payload(): array
    {
        global $textbotlang;
        $cap = (string) ($textbotlang['Admin']['GrowthHub']['title'] ?? "🚀 <b>مرکز رشد، تبلیغات و نمایندگی</b>\n\n<blockquote>تمام ابزارهای کمپین، اتوماسیون بازگشت مشتری، ارسال همگانی هوشمند، قوانین نمایندگی و کد تخفیف محصولات از همین‌جا قابل کنترل و خاموش/روشن هستند.</blockquote>");
        $pOn = function_exists('pdisc_is_enabled') && pdisc_is_enabled() ? '🟢' : '🔴';
        $cOn = function_exists('camp_is_enabled') && camp_is_enabled() ? '🟢' : '🔴';
        $kb = json_encode(['inline_keyboard' => [
            [
                ['text' => "{$cOn} 📈 کمپین‌ها و ردیابی تبلیغات", 'callback_data' => 'campadm:list'],
            ],
            [
                ['text' => '⏰ اتوماسیون بازگشت مشتری', 'callback_data' => 'gaadm:hub'],
            ],
            [
                ['text' => '📣 پیام همگانی هوشمند', 'callback_data' => 'bcadm:hub'],
            ],
            [
                ['text' => '👑 قوانین و حداقل فروش نمایندگان', 'callback_data' => 'rradm:hub'],
                ['text' => "{$pOn} 🎟 کد تخفیف محصولات", 'callback_data' => 'pdadm|hub|0'],
            ],
            [
                ['text' => '✏️ متن‌های تخفیف', 'callback_data' => 'bt_group|fa|pdisc'],
                ['text' => '✏️ متن‌های نمایندگی', 'callback_data' => 'bt_group|fa|rrule'],
            ],
            [
                ['text' => '❌ بستن', 'callback_data' => 'ghub:close', 'style' => 'danger'],
            ],
        ]], JSON_UNESCAPED_UNICODE);
        return [$cap, $kb];
    }
}

if (!function_exists('growth_camp_list_payload')) {
    function growth_camp_list_payload(): array
    {
        $masterOn = function_exists('camp_is_enabled') && camp_is_enabled();
        $camps = function_exists('camp_list') ? camp_list() : [];
        $rows = [];
        $rows[] = [[
            'text' => $masterOn ? '🟢 ردیابی کمپین‌ها: فعال (کلیک = خاموش)' : '🔴 ردیابی کمپین‌ها: خاموش (کلیک = روشن)',
            'callback_data' => 'campadm:master',
            'style' => $masterOn ? 'success' : 'danger',
        ]];
        foreach (array_slice($camps, 0, 20) as $c) {
            $st = camp_stats((string) $c['slug'], (int) $c['ad_spend']);
            $dot = !empty($c['enabled']) ? '🟢' : '🔴';
            $rows[] = [[
                'text' => "{$dot} {$c['title']} ({$st['starts']} استارت | {$st['buyers']} خریدار)",
                'callback_data' => 'campadm:view:' . (int) $c['id'],
            ]];
        }
        $rows[] = [['text' => '➕ ساخت کمپین جدید', 'callback_data' => 'campadm:add', 'style' => 'primary']];
        $rows[] = [['text' => '🔙 بازگشت به مرکز رشد', 'callback_data' => 'ghub:home']];
        $txt = "📈 <b>مدیریت کمپین‌ها و ردیابی تبلیغات</b>\nتعداد کمپین‌ها: <b>" . count($camps) . "</b>";
        return [$txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('growth_camp_view_payload')) {
    function growth_camp_view_payload(int $id): array
    {
        global $pdo;
        $st = $pdo->prepare("SELECT * FROM ad_campaigns WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($c)) {
            return growth_camp_list_payload();
        }
        $s = camp_stats((string) $c['slug'], (int) $c['ad_spend']);
        $bot = function_exists('camp_bot_username') ? camp_bot_username() : '';
        $link = $bot !== '' ? "https://t.me/{$bot}?start=camp_{$c['slug']}" : "?start=camp_{$c['slug']}";
        $rev = $s['cash_revenue'] > 0 ? $s['cash_revenue'] : $s['orders_revenue'];
        $onTxt = !empty($c['enabled']) ? '🟢 فعال' : '🔴 غیرفعال';
        $txt = "📈 <b>" . htmlspecialchars((string) $c['title']) . "</b> ({$onTxt})\n\n"
            . "🔗 لینک:\n<code>" . htmlspecialchars($link) . "</code>\n\n"
            . "• کلیک: <b>{$c['clicks']}</b>\n"
            . "• استارت جدید: <b>{$s['starts']}</b>\n"
            . "• تست رایگان: <b>{$s['tests']}</b>\n"
            . "• خریدار واقعی: <b>{$s['buyers']}</b> (تکراری: {$s['repeat_buyers']})\n"
            . "• نرخ تبدیل: <b>{$s['conv_rate']}%</b>\n"
            . "• درآمد: <b>" . number_format($rev) . " تومان</b>\n"
            . "• هزینه: <b>" . number_format((int) $c['ad_spend']) . " تومان</b>\n"
            . "• CAC: <b>" . ($s['cac'] > 0 ? number_format($s['cac']) . ' تومان' : '—') . "</b> | ROAS: <b>" . ((int) $c['ad_spend'] > 0 ? $s['roas'] . 'x' : '—') . "</b>";
        $rows = [
            [
                ['text' => !empty($c['enabled']) ? '🔴 خاموش کردن' : '🟢 روشن کردن', 'callback_data' => "campadm:toggle:{$id}"],
                ['text' => '💰 ویرایش هزینه', 'callback_data' => "campadm:spend:{$id}"],
            ],
            [['text' => '🗑 حذف کمپین', 'callback_data' => "campadm:delask:{$id}", 'style' => 'danger']],
            [['text' => '🔙 لیست کمپین‌ها', 'callback_data' => 'campadm:list']],
        ];
        return [$txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('growth_ga_hub_payload')) {
    function growth_ga_hub_payload(): array
    {
        growth_ensure_schema();
        $rules = growth_get_all_rules();
        $t1 = $rules['test_no_buy'];
        $t2 = $rules['winback_30d'];
        $e1 = growth_eligible_count('test_no_buy');
        $e2 = growth_eligible_count('winback_30d');
        $d1 = $t1['enabled'] ? '🟢' : '🔴';
        $d2 = $t2['enabled'] ? '🟢' : '🔴';
        $txt = "⏰ <b>اتوماسیون بازگشت مشتری</b>\n\n"
            . "• {$d1} <b>تست رایگان بدون خرید</b> ({$e1} نفر واجد شرایط)\n"
            . "• {$d2} <b>بازگشت مشتریان غیرفعال</b> ({$e2} نفر واجد شرایط)\n\n"
            . "<blockquote>هر قانون را برای خاموش/روشن کردن، ویرایش متن (با ایموجی پریمیوم) یا اجرای دستی انتخاب کنید.</blockquote>";
        $kb = json_encode(['inline_keyboard' => [
            [['text' => "{$d1} پیگیری تست رایگان بدون خرید ({$e1})", 'callback_data' => 'gaadm:rule:test_no_buy']],
            [['text' => "{$d2} بازگشت مشتریان غیرفعال ({$e2})", 'callback_data' => 'gaadm:rule:winback_30d']],
            [['text' => '🔙 بازگشت به مرکز رشد', 'callback_data' => 'ghub:home']],
        ]], JSON_UNESCAPED_UNICODE);
        return [$txt, $kb];
    }
}

if (!function_exists('growth_ga_rule_payload')) {
    function growth_ga_rule_payload(string $key): array
    {
        $r = growth_get_rule($key);
        $title = $key === 'winback_30d' ? 'بازگشت مشتریان غیرفعال' : 'پیگیری تست رایگان بدون خرید';
        $elig = growth_eligible_count($key);
        $valStr = $r['discount_mode'] === 'fixed' ? number_format((float) $r['discount_value']) . ' تومان' : rtrim(rtrim(number_format((float) $r['discount_value'], 2, '.', ''), '0'), '.') . '%';
        $previewSafe = htmlspecialchars(mb_substr(trim(strip_tags((string) $r['message_fa'])), 0, 260), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $txt = "⏰ <b>{$title}</b>\n\n"
            . "• وضعیت خودکار: " . ($r['enabled'] ? '🟢 فعال' : '🔴 خاموش') . "\n"
            . "• واجد شرایط الان: <b>{$elig} نفر</b>\n"
            . "• تاخیر ارسال: <b>{$r['delay_hours']} ساعت</b>\n"
            . "• کد تخفیف خودکار: " . ($r['discount_enabled'] ? "🟢 روشن ({$valStr} — {$r['discount_valid_hours']} ساعت)" : '🔴 خاموش') . "\n\n"
            . "📝 پیش‌نمایش پیام فارسی:\n<blockquote>{$previewSafe}</blockquote>";
        $kb = json_encode(['inline_keyboard' => [
            [
                ['text' => ($r['enabled'] ? '🟢' : '🔴') . ' وضعیت خودکار', 'callback_data' => "gaadm:tog:{$key}:enabled"],
                ['text' => ($r['discount_enabled'] ? '🟢' : '🔴') . ' کد تخفیف', 'callback_data' => "gaadm:tog:{$key}:discount_enabled"],
            ],
            [
                ['text' => '⏳ تاخیر (ساعت)', 'callback_data' => "gaadm:edit:{$key}:delay_hours"],
                ['text' => '💰 مقدار تخفیف', 'callback_data' => "gaadm:edit:{$key}:discount_value"],
            ],
            [
                ['text' => '⏱ اعتبار کد (ساعت)', 'callback_data' => "gaadm:edit:{$key}:discount_valid_hours"],
            ],
            [
                ['text' => '✏️ ویرایش متن فارسی', 'callback_data' => "gaadm:edit:{$key}:message_fa"],
                ['text' => '✏️ ویرایش متن انگلیسی', 'callback_data' => "gaadm:edit:{$key}:message_en"],
            ],
            [['text' => '🚀 اجرای یک دور الان', 'callback_data' => "gaadm:run:{$key}", 'style' => 'primary']],
            [['text' => '🔙 بازگشت', 'callback_data' => 'gaadm:hub']],
        ]], JSON_UNESCAPED_UNICODE);
        return [$txt, $kb];
    }
}

if (!function_exists('growth_bc_hub_payload')) {
    function growth_bc_hub_payload(): array
    {
        $usersFile = __DIR__ . '/cronbot/users.json';
        $left = 0;
        if (is_file($usersFile)) {
            $arr = json_decode((string) @file_get_contents($usersFile), true);
            if (is_array($arr)) {
                $left = count($arr);
            }
        }
        $rows = [];
        if ($left > 0) {
            $rows[] = [['text' => "⛔️ لغو صف ارسال فعلی ({$left} نفر مانده)", 'callback_data' => 'bcadm:cancel', 'style' => 'danger']];
        }
        $segs = [
            'test_no_buy' => 'تست بدون خرید',
            'inactive_days' => 'غیرفعال +۳۰ روز',
            'active_buyers' => 'خریداران فعال',
            'vip_buyers' => 'VIP بالای ۱ میلیون',
            'resellers_all' => 'همه نمایندگان',
            'resellers_risk' => 'نمایندگان در معرض تعلیق',
            'all' => 'همه کاربران فعال',
        ];
        foreach ($segs as $sk => $sl) {
            $cnt = count(growth_segment_user_ids($sk, ['days' => 30, 'min_spent' => 1000000]));
            $rows[] = [['text' => "👥 {$sl} ({$cnt})", 'callback_data' => "bcadm:seg:{$sk}"]];
        }
        $rows[] = [['text' => '🔙 بازگشت به مرکز رشد', 'callback_data' => 'ghub:home']];
        $txt = "📣 <b>پیام همگانی هوشمند</b>\n\n<blockquote>یک گروه هدف را انتخاب کنید. پیام شما با پشتیبانی کامل از HTML و <b>ایموجی پریمیوم تلگرام</b> ارسال می‌شود و قبل از ارسال می‌توانید یک تست برای خودتان بفرستید.</blockquote>";
        return [$txt, json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }
}

if (!function_exists('growth_admin_dispatch')) {
    function growth_admin_dispatch(): bool
    {
        global $pdo, $from_id, $message_id, $callback_query_id, $datain, $text, $update, $user, $adminrulecheck, $textbotlang, $backadmin;
        if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
            return false;
        }
        $datain = (string) ($datain ?? '');
        $text = (string) ($text ?? '');
        $stepNow = (string) ($user['step'] ?? '');
        $hubBtn = (string) ($textbotlang['Admin']['GrowthHub']['btn'] ?? '🚀 رشد، تبلیغات و نمایندگی');

        $isHub = ($text !== '' && $text === $hubBtn) || $datain === 'ghub:home' || $datain === 'ghub:close';
        $isCamp = strpos($datain, 'campadm:') === 0 || in_array($stepNow, ['campadm_slug', 'campadm_title', 'campadm_spend', 'campadm_editspend'], true);
        $isGa = strpos($datain, 'gaadm:') === 0 || $stepNow === 'gaadm_edit';
        $isBc = strpos($datain, 'bcadm:') === 0 || $stepNow === 'bcadm_msg';
        if (!$isHub && !$isCamp && !$isGa && !$isBc) {
            return false;
        }

        camp_ensure_schema();
        growth_ensure_schema();

        if ($text === $hubBtn) {
            step('home', $from_id);
            [$cap, $kb] = growth_hub_payload();
            sendmessage($from_id, $cap, $kb, 'HTML');
            return true;
        }
        if ($datain === 'ghub:close') {
            step('home', $from_id);
            deletemessage($from_id, $message_id);
            return true;
        }
        if ($datain === 'ghub:home') {
            step('home', $from_id);
            [$cap, $kb] = growth_hub_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }

        // ---- Campaigns (campadm:*) ----
        if ($datain === 'campadm:list') {
            step('home', $from_id);
            [$cap, $kb] = growth_camp_list_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if ($datain === 'campadm:master') {
            camp_set_enabled(!camp_is_enabled());
            [$cap, $kb] = growth_camp_list_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^campadm:view:(\d+)$/', $datain, $m)) {
            step('home', $from_id);
            [$cap, $kb] = growth_camp_view_payload((int) $m[1]);
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^campadm:toggle:(\d+)$/', $datain, $m)) {
            camp_toggle((int) $m[1]);
            [$cap, $kb] = growth_camp_view_payload((int) $m[1]);
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^campadm:delask:(\d+)$/', $datain, $m)) {
            $cid = (int) $m[1];
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🗑 بله، کمپین حذف شود', 'callback_data' => "campadm:del:{$cid}", 'style' => 'danger']],
                [['text' => '🔙 انصراف', 'callback_data' => "campadm:view:{$cid}"]],
            ]], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, '⚠️ آیا از حذف این کمپین مطمئن هستید؟', $kb, 'HTML');
            return true;
        }
        if (preg_match('/^campadm:del:(\d+)$/', $datain, $m)) {
            camp_delete((int) $m[1]);
            [$cap, $kb] = growth_camp_list_payload();
            Editmessagetext($from_id, $message_id, "✅ کمپین حذف شد.\n\n" . $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^campadm:spend:(\d+)$/', $datain, $m)) {
            update('user', 'Processing_value', (string) $m[1], 'id', (string) $from_id);
            step('campadm_editspend', $from_id);
            sendmessage($from_id, '💰 هزینه جدید کمپین را به تومان (عدد) ارسال کنید:', $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'campadm_editspend' && $text !== '') {
            $clean = str_replace([',', ' ', '٬'], '', $text);
            if (!ctype_digit($clean)) {
                sendmessage($from_id, '❌ فقط عدد صحیح به تومان ارسال کنید:', $backadmin, 'HTML');
                return true;
            }
            $cid = (int) ($user['Processing_value'] ?? 0);
            $pdo->prepare("UPDATE ad_campaigns SET ad_spend = ? WHERE id = ?")->execute([(int) $clean, $cid]);
            step('home', $from_id);
            [$cap, $kb] = growth_camp_view_payload($cid);
            sendmessage($from_id, "✅ هزینه ذخیره شد.\n\n" . $cap, $kb, 'HTML');
            return true;
        }
        if ($datain === 'campadm:add') {
            step('campadm_slug', $from_id);
            sendmessage($from_id, "📈 شناسه انگلیسی کمپین (slug) را بفرستید (مثلاً <code>uploader1</code> یا <code>tgads_ai</code>):", $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'campadm_slug' && $text !== '') {
            $slug = camp_slug_clean($text);
            if (strlen($slug) < 2) {
                sendmessage($from_id, '❌ شناسه نامعتبر است (حداقل ۲ حرف/عدد انگلیسی). دوباره بفرستید:', $backadmin, 'HTML');
                return true;
            }
            update('user', 'Processing_value', json_encode(['slug' => $slug]), 'id', (string) $from_id);
            step('campadm_title', $from_id);
            sendmessage($from_id, '📝 عنوان نمایشی کمپین را بفرستید (مثلاً: تبلیغ آپلودری سری ۱):', $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'campadm_title' && $text !== '') {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $draft['title'] = trim($text);
            update('user', 'Processing_value', json_encode($draft, JSON_UNESCAPED_UNICODE), 'id', (string) $from_id);
            step('campadm_spend', $from_id);
            sendmessage($from_id, '💰 هزینه تبلیغ را به تومان بفرستید (مثلاً <code>2000000</code> یا <code>0</code>):', $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'campadm_spend' && $text !== '') {
            $clean = str_replace([',', ' ', '٬'], '', $text);
            if (!ctype_digit($clean)) {
                sendmessage($from_id, '❌ فقط عدد صحیح به تومان ارسال کنید:', $backadmin, 'HTML');
                return true;
            }
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            [$ok, $res] = camp_save([
                'slug' => (string) ($draft['slug'] ?? ''),
                'title' => (string) ($draft['title'] ?? ''),
                'channel_type' => 'channel_post',
                'ad_spend' => (int) $clean,
                'enabled' => 1,
            ]);
            step('home', $from_id);
            if ($ok) {
                [$cap, $kb] = growth_camp_view_payload((int) $res);
                sendmessage($from_id, "✅ کمپین ساخته شد!\n\n" . $cap, $kb, 'HTML');
            } else {
                [$cap, $kb] = growth_camp_list_payload();
                sendmessage($from_id, "❌ خطا در ساخت کمپین ({$res}).\n\n" . $cap, $kb, 'HTML');
            }
            return true;
        }

        // ---- Growth Automation (gaadm:*) ----
        if ($datain === 'gaadm:hub') {
            step('home', $from_id);
            [$cap, $kb] = growth_ga_hub_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^gaadm:rule:(test_no_buy|winback_30d)$/', $datain, $m)) {
            step('home', $from_id);
            [$cap, $kb] = growth_ga_rule_payload($m[1]);
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^gaadm:tog:(test_no_buy|winback_30d):(enabled|discount_enabled)$/', $datain, $m)) {
            $r = growth_get_rule($m[1]);
            growth_save_rule($m[1], [$m[2] => (int) $r[$m[2]] === 1 ? 0 : 1]);
            [$cap, $kb] = growth_ga_rule_payload($m[1]);
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^gaadm:run:(test_no_buy|winback_30d)$/', $datain, $m)) {
            $res = growth_cron_run(false, 25, $m[1]);
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => "ارسال: {$res['sent']} | بلاک: {$res['blocked']} | خطا: {$res['failed']}", 'show_alert' => true]);
            [$cap, $kb] = growth_ga_rule_payload($m[1]);
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^gaadm:edit:(test_no_buy|winback_30d):(delay_hours|discount_value|discount_valid_hours|message_fa|message_en)$/', $datain, $m)) {
            update('user', 'Processing_value', json_encode(['key' => $m[1], 'field' => $m[2]]), 'id', (string) $from_id);
            step('gaadm_edit', $from_id);
            $prompts = [
                'delay_hours' => '⏳ تاخیر ارسال را به ساعت بفرستید (مثلاً 24 یا 720):',
                'discount_value' => '💰 مقدار تخفیف را بفرستید (درصد یا مبلغ ثابت):',
                'discount_valid_hours' => '⏱ مدت اعتبار کد تخفیف را به ساعت بفرستید (مثلاً 24):',
                'message_fa' => "📝 متن جدید <b>فارسی</b> را بفرستید (پشتیبانی از HTML و ایموجی پریمیوم).\nمتغیرها: <code>{name}</code> <code>{code}</code> <code>{value}</code> <code>{hours}</code>",
                'message_en' => "📝 متن جدید <b>انگلیسی</b> را بفرستید.\nمتغیرها: <code>{name}</code> <code>{code}</code> <code>{value}</code> <code>{hours}</code>",
            ];
            sendmessage($from_id, $prompts[$m[2]], $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'gaadm_edit' && $text !== '') {
            $ctx = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $rk = (($ctx['key'] ?? '') === 'winback_30d') ? 'winback_30d' : 'test_no_buy';
            $field = (string) ($ctx['field'] ?? '');
            if (in_array($field, ['message_fa', 'message_en'], true)) {
                $richText = function_exists('topup_caption_text_from_update') ? topup_caption_text_from_update($text, $update) : $text;
                growth_save_rule($rk, [$field => $richText]);
            } else {
                $clean = str_replace([',', ' ', '٬'], '', $text);
                if (!is_numeric($clean) || (float) $clean < 0) {
                    sendmessage($from_id, '❌ مقدار عددی نامعتبر است:', $backadmin, 'HTML');
                    return true;
                }
                growth_save_rule($rk, [$field => (float) $clean]);
            }
            step('home', $from_id);
            [$cap, $kb] = growth_ga_rule_payload($rk);
            sendmessage($from_id, "✅ ذخیره شد.\n\n" . $cap, $kb, 'HTML');
            return true;
        }

        // ---- Smart Broadcast (bcadm:*) ----
        if ($datain === 'bcadm:hub') {
            step('home', $from_id);
            [$cap, $kb] = growth_bc_hub_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if ($datain === 'bcadm:cancel') {
            @file_put_contents(__DIR__ . '/cronbot/users.json', '[]');
            @unlink(__DIR__ . '/cronbot/users.json');
            @unlink(__DIR__ . '/cronbot/info');
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'صف ارسال لغو شد.', 'show_alert' => true]);
            [$cap, $kb] = growth_bc_hub_payload();
            Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
            return true;
        }
        if (preg_match('/^bcadm:seg:([a-z_]+)$/', $datain, $m)) {
            $seg = $m[1];
            update('user', 'Processing_value', json_encode(['seg' => $seg]), 'id', (string) $from_id);
            step('bcadm_msg', $from_id);
            sendmessage($from_id, "📣 متن پیام خود را بفرستید (پشتیبانی کامل از <b>HTML</b> و <b>ایموجی پریمیوم تلگرام</b>).\nبعد از ارسال، قبل از پخش همگانی دکمه «ارسال تست» نشان داده می‌شود.", $backadmin, 'HTML');
            return true;
        }
        if ($stepNow === 'bcadm_msg' && $text !== '') {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $seg = (string) ($draft['seg'] ?? 'all');
            $richText = function_exists('topup_caption_text_from_update') ? topup_caption_text_from_update($text, $update) : $text;
            $draft['msg'] = $richText;
            $draft['btn'] = $draft['btn'] ?? 'buy';
            $draft['pin'] = $draft['pin'] ?? 'no';
            $draft['lang'] = $draft['lang'] ?? 'all';
            update('user', 'Processing_value', json_encode($draft, JSON_UNESCAPED_UNICODE), 'id', (string) $from_id);
            step('home', $from_id);
            $cnt = count(growth_segment_user_ids($seg, ['lang' => $draft['lang'], 'days' => 30, 'min_spent' => 1000000]));
            $safePrev = htmlspecialchars(mb_substr(trim(strip_tags($richText)), 0, 450), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🔘 دکمه: خرید (تغییر)', 'callback_data' => 'bcadm:opt:btn'], ['text' => '📌 پین: خیر', 'callback_data' => 'bcadm:opt:pin']],
                [['text' => '🌐 زبان: همه', 'callback_data' => 'bcadm:opt:lang']],
                [['text' => '🧪 ارسال تست به خودم', 'callback_data' => 'bcadm:test']],
                [['text' => "🚀 شروع ارسال به {$cnt} نفر", 'callback_data' => 'bcadm:go', 'style' => 'success']],
                [['text' => '❌ انصراف', 'callback_data' => 'bcadm:hub', 'style' => 'danger']],
            ]], JSON_UNESCAPED_UNICODE);
            sendmessage($from_id, "📋 پیام آماده ارسال به <b>{$cnt} نفر</b> است.\n\n<blockquote>{$safePrev}</blockquote>", $kb, 'HTML');
            return true;
        }
        if (preg_match('/^bcadm:opt:(btn|pin|lang)$/', $datain, $om)) {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $seg = (string) ($draft['seg'] ?? 'all');
            $richText = (string) ($draft['msg'] ?? '');
            if ($om[1] === 'btn') {
                $cycle = ['buy' => 'usertestbtn', 'usertestbtn' => 'addbalance', 'addbalance' => 'start', 'start' => 'none', 'none' => 'buy'];
                $draft['btn'] = $cycle[(string) ($draft['btn'] ?? 'buy')] ?? 'buy';
            } elseif ($om[1] === 'pin') {
                $draft['pin'] = (($draft['pin'] ?? 'no') === 'yes') ? 'no' : 'yes';
            } else {
                $cycle = ['all' => 'fa', 'fa' => 'en', 'en' => 'all'];
                $draft['lang'] = $cycle[(string) ($draft['lang'] ?? 'all')] ?? 'all';
            }
            update('user', 'Processing_value', json_encode($draft, JSON_UNESCAPED_UNICODE), 'id', (string) $from_id);
            $btnNames = ['buy' => 'خرید', 'usertestbtn' => 'تست', 'addbalance' => 'شارژ', 'start' => 'شروع', 'none' => 'بدون دکمه'];
            $langNames = ['all' => 'همه', 'fa' => 'فارسی', 'en' => 'English'];
            $cnt = count(growth_segment_user_ids($seg, ['lang' => $draft['lang'] ?? 'all', 'days' => 30, 'min_spent' => 1000000]));
            $safePrev = htmlspecialchars(mb_substr(trim(strip_tags($richText)), 0, 450), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $kb = json_encode(['inline_keyboard' => [
                [['text' => '🔘 دکمه: ' . ($btnNames[$draft['btn'] ?? 'buy'] ?? 'خرید'), 'callback_data' => 'bcadm:opt:btn'], ['text' => '📌 پین: ' . (($draft['pin'] ?? 'no') === 'yes' ? 'بله' : 'خیر'), 'callback_data' => 'bcadm:opt:pin']],
                [['text' => '🌐 زبان: ' . ($langNames[$draft['lang'] ?? 'all'] ?? 'همه'), 'callback_data' => 'bcadm:opt:lang']],
                [['text' => '🧪 ارسال تست به خودم', 'callback_data' => 'bcadm:test']],
                [['text' => "🚀 شروع ارسال به {$cnt} نفر", 'callback_data' => 'bcadm:go', 'style' => 'success']],
                [['text' => '❌ انصراف', 'callback_data' => 'bcadm:hub', 'style' => 'danger']],
            ]], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, "📋 پیام آماده ارسال به <b>{$cnt} نفر</b> است.\n\n<blockquote>{$safePrev}</blockquote>", $kb, 'HTML');
            return true;
        }
        if ($datain === 'bcadm:test') {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $msg = (string) ($draft['msg'] ?? '');
            if ($msg !== '') {
                sendmessage($from_id, $msg, null, 'HTML');
            }
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'پیام تست برای شما ارسال شد.']);
            return true;
        }
        if ($datain === 'bcadm:go') {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $seg = (string) ($draft['seg'] ?? 'all');
            $msg = (string) ($draft['msg'] ?? '');
            $dLang = (string) ($draft['lang'] ?? 'all');
            $dBtn = (string) ($draft['btn'] ?? 'buy');
            $dPin = (string) ($draft['pin'] ?? 'no');
            $ids = growth_segment_user_ids($seg, ['lang' => $dLang, 'days' => 30, 'min_spent' => 1000000]);
            $enqLang = $dLang === 'en' ? 'en' : 'fa';
            [$ok, $res] = growth_broadcast_enqueue($ids, $msg, $dBtn, $dPin, $enqLang, (string) $from_id);
            if ($ok) {
                Editmessagetext($from_id, $message_id, "✅ پیام با موفقیت در صف ارسال برای <b>{$res} نفر</b> قرار گرفت.", null, 'HTML');
            } else {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => $res === 'busy' ? 'یک صف ارسال دیگر فعال است!' : 'کاربری یافت نشد.', 'show_alert' => true]);
            }
            return true;
        }

        return false;
    }
}

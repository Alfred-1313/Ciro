<?php
/**
 * ad_tracker.php
 * 📈 ردیابی لینک‌های کمپین و تبلیغات (?start=camp_<slug>)
 * محاسبه دقیق: کلیک، استارت جدید، تست رایگان، خریدار واقعی، نرخ تبدیل، فروش نقدی، CAC و ROAS
 */

if (!function_exists('camp_ensure_schema')) {
    function camp_ensure_schema(): void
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
            $pdo->exec("CREATE TABLE IF NOT EXISTS ad_campaigns (
                id INT AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(48) NOT NULL,
                title VARCHAR(180) NOT NULL DEFAULT '',
                channel_type VARCHAR(32) NOT NULL DEFAULT 'channel_post',
                ad_spend BIGINT UNSIGNED NOT NULL DEFAULT 0,
                clicks INT UNSIGNED NOT NULL DEFAULT 0,
                notes TEXT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_ad_camp_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            if (function_exists('addFieldToTable')) {
                addFieldToTable('user', 'source_campaign', null, 'VARCHAR(64) NULL');
                addFieldToTable('user', 'source_campaign_at', '0', 'INT UNSIGNED');
            } else {
                $c1 = $pdo->query("SHOW COLUMNS FROM `user` LIKE 'source_campaign'");
                if ($c1 && $c1->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE `user` ADD COLUMN `source_campaign` VARCHAR(64) NULL DEFAULT NULL");
                }
                $c2 = $pdo->query("SHOW COLUMNS FROM `user` LIKE 'source_campaign_at'");
                if ($c2 && $c2->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE `user` ADD COLUMN `source_campaign_at` INT UNSIGNED NOT NULL DEFAULT 0");
                }
            }
        } catch (Throwable $e) {
            error_log('camp_ensure_schema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('camp_slug_clean')) {
    function camp_slug_clean(string $slug): string
    {
        $s = strtolower(trim($slug));
        $s = preg_replace('/[^a-z0-9_-]/', '', $s);
        if (strlen($s) > 40) {
            $s = substr($s, 0, 40);
        }
        return $s;
    }
}

if (!function_exists('camp_bot_username')) {
    function camp_bot_username(): string
    {
        global $usernamebot, $APIKEY;
        if (isset($usernamebot) && trim((string) $usernamebot) !== '') {
            return ltrim(trim((string) $usernamebot), '@');
        }
        $cacheFile = __DIR__ . '/storage/bot_username.txt';
        if (is_file($cacheFile)) {
            $cached = trim((string) @file_get_contents($cacheFile));
            if ($cached !== '' && (time() - (int) @filemtime($cacheFile)) < 86400) {
                return ltrim($cached, '@');
            }
        }
        if (function_exists('telegram')) {
            try {
                $me = telegram('getMe', []);
                $uname = trim((string) ($me['result']['username'] ?? ''));
                if ($uname !== '') {
                    if (!is_dir(dirname($cacheFile))) {
                        @mkdir(dirname($cacheFile), 0775, true);
                    }
                    @file_put_contents($cacheFile, $uname, LOCK_EX);
                    return $uname;
                }
            } catch (Throwable $e) {
            }
        }
        if (isset($APIKEY) && $APIKEY !== '' && function_exists('curl_init')) {
            try {
                $ch = curl_init("https://api.telegram.org/bot{$APIKEY}/getMe");
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3]);
                $raw = curl_exec($ch);
                curl_close($ch);
                $j = json_decode((string) $raw, true);
                $uname = trim((string) ($j['result']['username'] ?? ''));
                if ($uname !== '') {
                    if (!is_dir(dirname($cacheFile))) {
                        @mkdir(dirname($cacheFile), 0775, true);
                    }
                    @file_put_contents($cacheFile, $uname, LOCK_EX);
                    return $uname;
                }
            } catch (Throwable $e) {
            }
        }
        return '';
    }
}

if (!function_exists('camp_get_by_slug')) {
    function camp_get_by_slug(string $slug): ?array
    {
        camp_ensure_schema();
        global $pdo;
        $clean = camp_slug_clean($slug);
        if ($clean === '') {
            return null;
        }
        $st = $pdo->prepare("SELECT * FROM ad_campaigns WHERE slug = ? LIMIT 1");
        $st->execute([$clean]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('camp_list')) {
    function camp_list(): array
    {
        camp_ensure_schema();
        global $pdo;
        try {
            $st = $pdo->query("SELECT * FROM ad_campaigns ORDER BY id DESC");
            return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            error_log('camp_list: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('camp_save')) {
    function camp_save(array $data, int $editId = 0): array
    {
        camp_ensure_schema();
        global $pdo;
        $slug = camp_slug_clean((string) ($data['slug'] ?? ''));
        if (strlen($slug) < 2) {
            return [false, 'invalid_slug'];
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $title = $slug;
        }
        $allowedTypes = ['telegram_ads', 'channel_post', 'uploader_bot', 'proxy_sponsor', 'mini_app', 'influencer', 'other'];
        $chType = in_array($data['channel_type'] ?? '', $allowedTypes, true) ? (string) $data['channel_type'] : 'channel_post';
        $spend = max(0, (int) ($data['ad_spend'] ?? 0));
        $notes = trim((string) ($data['notes'] ?? ''));
        $enabled = !empty($data['enabled']) ? 1 : 0;

        try {
            if ($editId > 0) {
                $dup = $pdo->prepare("SELECT id FROM ad_campaigns WHERE slug = ? AND id != ? LIMIT 1");
                $dup->execute([$slug, $editId]);
                if ($dup->fetchColumn()) {
                    return [false, 'duplicate'];
                }
                $st = $pdo->prepare("UPDATE ad_campaigns SET slug = ?, title = ?, channel_type = ?, ad_spend = ?, notes = ?, enabled = ? WHERE id = ?");
                $st->execute([$slug, $title, $chType, $spend, $notes, $enabled, $editId]);
                return [true, $editId];
            }
            $dup = $pdo->prepare("SELECT id FROM ad_campaigns WHERE slug = ? LIMIT 1");
            $dup->execute([$slug]);
            if ($dup->fetchColumn()) {
                return [false, 'duplicate'];
            }
            $st = $pdo->prepare("INSERT INTO ad_campaigns (slug, title, channel_type, ad_spend, clicks, notes, enabled, created_at)
                VALUES (?, ?, ?, ?, 0, ?, ?, ?)");
            $st->execute([$slug, $title, $chType, $spend, $notes, $enabled, time()]);
            return [true, (int) $pdo->lastInsertId()];
        } catch (Throwable $e) {
            error_log('camp_save: ' . $e->getMessage());
            return [false, 'db_error'];
        }
    }
}

if (!function_exists('camp_is_enabled')) {
    function camp_is_enabled(): bool
    {
        global $pdo;
        if (array_key_exists('mz_camp_master_enabled', $GLOBALS)) {
            return (bool) $GLOBALS['mz_camp_master_enabled'];
        }
        try {
            $st = $pdo->prepare("SELECT value FROM shopSetting WHERE Namevalue = 'camp_master_enabled' LIMIT 1");
            $st->execute();
            $val = $st->fetchColumn();
            if ($val === false || $val === null || $val === '') {
                // Ciro rule: new features ship OFF by default
                $GLOBALS['mz_camp_master_enabled'] = false;
                return false;
            }
            $GLOBALS['mz_camp_master_enabled'] = ((string) $val === '1');
            return $GLOBALS['mz_camp_master_enabled'];
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('camp_set_enabled')) {
    function camp_set_enabled(bool $on): void
    {
        global $pdo;
        $v = $on ? '1' : '0';
        try {
            $st = $pdo->prepare("SELECT 1 FROM shopSetting WHERE Namevalue = 'camp_master_enabled' LIMIT 1");
            $st->execute();
            if ($st->fetchColumn()) {
                $pdo->prepare("UPDATE shopSetting SET value = ? WHERE Namevalue = 'camp_master_enabled'")->execute([$v]);
            } else {
                $pdo->prepare("INSERT INTO shopSetting (Namevalue, value) VALUES ('camp_master_enabled', ?)")->execute([$v]);
            }
            $GLOBALS['mz_camp_master_enabled'] = $on;
        } catch (Throwable $e) {
            error_log('camp_set_enabled: ' . $e->getMessage());
        }
    }
}

if (!function_exists('camp_toggle')) {
    function camp_toggle(int $id): ?int
    {
        camp_ensure_schema();
        global $pdo;
        try {
            $st = $pdo->prepare("SELECT enabled FROM ad_campaigns WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $cur = $st->fetchColumn();
            if ($cur === false) {
                return null;
            }
            $new = ((int) $cur === 1) ? 0 : 1;
            $pdo->prepare("UPDATE ad_campaigns SET enabled = ? WHERE id = ?")->execute([$new, $id]);
            return $new;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('camp_delete')) {
    function camp_delete(int $id): bool
    {
        camp_ensure_schema();
        global $pdo;
        try {
            $st = $pdo->prepare("DELETE FROM ad_campaigns WHERE id = ?");
            return $st->execute([$id]);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('camp_record_start')) {
    function camp_record_start(string $userId, string $rawSlug, bool $isBrandNewUser, ?array $userRow = null): ?array
    {
        if (!camp_is_enabled()) {
            return null;
        }
        camp_ensure_schema();
        global $pdo;
        $slug = camp_slug_clean($rawSlug);
        if (strlen($slug) < 2 || $userId === '') {
            return null;
        }
        try {
            // Only track campaigns explicitly created by an admin (prevents DB spam via random /start camp_* links)
            $camp = camp_get_by_slug($slug);
            if (!$camp || (int) ($camp['enabled'] ?? 1) !== 1) {
                return null;
            }
            $pdo->prepare("UPDATE ad_campaigns SET clicks = clicks + 1 WHERE id = ?")->execute([(int) $camp['id']]);

            // First-touch attribution: only set if brand new OR never attributed before
            $existing = is_array($userRow) ? trim((string) ($userRow['source_campaign'] ?? '')) : '';
            if (!$isBrandNewUser && $existing === '' && $userRow === null) {
                $chk = $pdo->prepare("SELECT source_campaign FROM user WHERE id = ? LIMIT 1");
                $chk->execute([$userId]);
                $existing = trim((string) ($chk->fetchColumn() ?: ''));
            }
            if ($isBrandNewUser || $existing === '') {
                $upd = $pdo->prepare("UPDATE user SET source_campaign = ?, source_campaign_at = ? WHERE id = ? AND (source_campaign IS NULL OR source_campaign = '')");
                $upd->execute([$slug, time(), $userId]);
            }
            return $camp;
        } catch (Throwable $e) {
            error_log('camp_record_start: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('camp_test_service_name')) {
    function camp_test_service_name(): string
    {
        global $textbotlang;
        $n = trim((string) ($textbotlang['common']['labels']['testServiceName'] ?? ''));
        return $n !== '' ? $n : 'سرویس تست';
    }
}

if (!function_exists('camp_stats')) {
    function camp_stats(string $slug, int $adSpend = 0, ?int $fromTs = null, ?int $toTs = null): array
    {
        camp_ensure_schema();
        global $pdo;
        $clean = camp_slug_clean($slug);
        $testName = camp_test_service_name();
        $out = [
            'starts' => 0,
            'tests' => 0,
            'buyers' => 0,
            'repeat_buyers' => 0,
            'cash_revenue' => 0.0,
            'orders_revenue' => 0.0,
            'revenue_by_currency' => [],
            'conv_rate' => 0.0,
            'cac' => 0,
            'roas' => 0.0,
        ];
        if ($clean === '') {
            return $out;
        }
        $dateCondU = '';
        $dateParamsU = [];
        if ($fromTs !== null && $fromTs > 0 && $toTs !== null && $toTs > 0) {
            $dateCondU = " AND (CASE WHEN u.source_campaign_at > 0 THEN u.source_campaign_at ELSE CAST(u.register AS UNSIGNED) END) BETWEEN ? AND ?";
            $dateParamsU = [$fromTs, $toTs];
        }

        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM user u WHERE u.source_campaign = ?{$dateCondU}");
            $st->execute(array_merge([$clean], $dateParamsU));
            $out['starts'] = (int) $st->fetchColumn();

            if ($out['starts'] === 0) {
                return $out;
            }

            // Free test takers (matches Ciro's real testServiceName as well as legacy 'usertest')
            $st = $pdo->prepare("SELECT COUNT(DISTINCT i.id_user)
                FROM invoice i
                INNER JOIN user u ON u.id = i.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND (i.name_product = ? OR LOWER(COALESCE(i.name_product, '')) = 'usertest'
                       OR CAST(COALESCE(i.price_product, '0') AS DECIMAL(18,2)) = 0)");
            $st->execute(array_merge([$clean], $dateParamsU, [$testName]));
            $out['tests'] = (int) $st->fetchColumn();

            // Primary-currency (FA/IRT) cash revenue + per-currency breakdown (never mix currencies)
            $defaultCur = function_exists('currency_default_code') ? (string) currency_default_code() : 'IRT';
            $st = $pdo->prepare("SELECT
                    COALESCE(NULLIF(p.currency, ''), CASE WHEN u.lang = 'en' THEN 'USD' ELSE ? END) AS cur,
                    COALESCE(SUM(CAST(COALESCE(p.price, '0') AS DECIMAL(18,2))), 0) AS cash_rev
                FROM Payment_report p
                INNER JOIN user u ON u.id = p.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND LOWER(COALESCE(p.payment_Status, '')) IN ('paid', 'success')
                  AND CAST(COALESCE(p.price, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(p.Payment_Method, '')) NOT IN (
                      'add balance by admin', 'low balance by admin', 'gift', 'discount',
                      'commission', 'affiliate', 'reward', 'refund', 'wheel', 'bonus'
                  )
                GROUP BY cur");
            $st->execute(array_merge([$defaultCur, $clean], $dateParamsU));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pr) {
                $cc = (string) ($pr['cur'] ?: $defaultCur);
                $val = round((float) ($pr['cash_rev'] ?? 0), 2);
                $out['revenue_by_currency'][$cc] = ($out['revenue_by_currency'][$cc] ?? 0.0) + $val;
                if ($cc === $defaultCur) {
                    $out['cash_revenue'] = $val;
                }
            }

            // Distinct buyers across paid invoices OR real paid top-ups
            $st = $pdo->prepare("SELECT COUNT(DISTINCT x.uid) FROM (
                SELECT i.id_user AS uid
                FROM invoice i
                INNER JOIN user u ON u.id = i.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND CAST(COALESCE(i.price_product, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(i.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                  AND i.name_product != ? AND LOWER(COALESCE(i.name_product, '')) != 'usertest'
                UNION
                SELECT p.id_user AS uid
                FROM Payment_report p
                INNER JOIN user u ON u.id = p.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND LOWER(COALESCE(p.payment_Status, '')) IN ('paid', 'success')
                  AND CAST(COALESCE(p.price, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(p.Payment_Method, '')) NOT IN (
                      'add balance by admin', 'low balance by admin', 'gift', 'discount',
                      'commission', 'affiliate', 'reward', 'refund', 'wheel', 'bonus'
                  )
            ) x");
            $st->execute(array_merge([$clean], $dateParamsU, [$testName, $clean], $dateParamsU));
            $out['buyers'] = (int) $st->fetchColumn();

            // Orders revenue in default currency (paid invoices + paid service_other)
            $st = $pdo->prepare("SELECT COALESCE(SUM(CAST(COALESCE(i.price_product, '0') AS DECIMAL(18,2))), 0)
                FROM invoice i
                INNER JOIN user u ON u.id = i.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND (i.currency = ? OR ((i.currency IS NULL OR i.currency = '') AND COALESCE(u.lang, 'fa') != 'en'))
                  AND CAST(COALESCE(i.price_product, '0') AS DECIMAL(18,2)) > 0
                  AND LOWER(COALESCE(i.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                  AND i.name_product != ? AND LOWER(COALESCE(i.name_product, '')) != 'usertest'");
            $st->execute(array_merge([$clean], $dateParamsU, [$defaultCur, $testName]));
            $invRev = (float) $st->fetchColumn();

            $st = $pdo->prepare("SELECT COALESCE(SUM(CAST(COALESCE(s.price, '0') AS DECIMAL(18,2))), 0)
                FROM service_other s
                INNER JOIN user u ON u.id = s.id_user
                WHERE u.source_campaign = ?{$dateCondU}
                  AND COALESCE(u.lang, 'fa') != 'en'
                  AND s.type IN ('extend_user', 'extra_user', 'extra_not_user')
                  AND (s.status IS NULL OR s.status = '' OR LOWER(s.status) = 'paid')
                  AND CAST(COALESCE(s.price, '0') AS DECIMAL(18,2)) > 0");
            $st->execute(array_merge([$clean], $dateParamsU));
            $otherRev = (float) $st->fetchColumn();
            $out['orders_revenue'] = round($invRev + $otherRev, 2);

            // Repeat buyers (2+ paid invoices or renewals)
            $st = $pdo->prepare("SELECT COUNT(*) FROM (
                SELECT x.uid, COUNT(*) AS cnt FROM (
                    SELECT i.id_user AS uid FROM invoice i
                    INNER JOIN user u ON u.id = i.id_user
                    WHERE u.source_campaign = ?{$dateCondU}
                      AND CAST(COALESCE(i.price_product, '0') AS DECIMAL(18,2)) > 0
                      AND LOWER(COALESCE(i.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled')
                      AND i.name_product != ? AND LOWER(COALESCE(i.name_product, '')) != 'usertest'
                    UNION ALL
                    SELECT s.id_user AS uid FROM service_other s
                    INNER JOIN user u ON u.id = s.id_user
                    WHERE u.source_campaign = ?{$dateCondU}
                      AND s.type = 'extend_user'
                      AND (s.status IS NULL OR s.status = '' OR LOWER(s.status) = 'paid')
                      AND CAST(COALESCE(s.price, '0') AS DECIMAL(18,2)) > 0
                ) x
                GROUP BY x.uid
                HAVING cnt >= 2
            ) r");
            $st->execute(array_merge([$clean], $dateParamsU, [$testName, $clean], $dateParamsU));
            $out['repeat_buyers'] = (int) $st->fetchColumn();

            $out['conv_rate'] = $out['starts'] > 0 ? round(($out['buyers'] / $out['starts']) * 100, 1) : 0.0;
            $out['cac'] = ($adSpend > 0 && $out['buyers'] > 0) ? (int) round($adSpend / $out['buyers']) : 0;
            $revForRoas = $out['cash_revenue'] > 0 ? $out['cash_revenue'] : $out['orders_revenue'];
            $out['roas'] = $adSpend > 0 ? round($revForRoas / $adSpend, 2) : 0.0;
        } catch (Throwable $e) {
            error_log('camp_stats: ' . $e->getMessage());
        }
        return $out;
    }
}

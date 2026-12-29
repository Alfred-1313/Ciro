<?php
// Per-product discount codes (product_discounts.php).
// Allows assigning one or multiple independent discount codes to each specific
// product (or store-wide with code_product = 'all'), supporting percent and
// fixed discounts, total & per-user limits, expiry, first-purchase-only,
// user-tier (agent) scope, and buy/renew scope.
//
// Used by the customer bot (buy pre-invoice & renewal invoice), the admin bot
// (product management hub), and the web admin panel (panel/product_discounts.php).

if (!function_exists('pdisc_ensure_schema')) {
    function pdisc_ensure_schema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        global $pdo;
        if (!($pdo instanceof PDO)) {
            return;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS product_discount_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(64) NOT NULL,
                code_product VARCHAR(100) NOT NULL DEFAULT 'all',
                mode VARCHAR(16) NOT NULL DEFAULT 'percent',
                value DECIMAL(18,2) NOT NULL DEFAULT 0,
                limit_total INT NOT NULL DEFAULT 0,
                used_count INT NOT NULL DEFAULT 0,
                limit_per_user INT NOT NULL DEFAULT 1,
                expiry INT NOT NULL DEFAULT 0,
                first_buy_only TINYINT(1) NOT NULL DEFAULT 0,
                agent_scope VARCHAR(32) NOT NULL DEFAULT 'all',
                apply_scope VARCHAR(16) NOT NULL DEFAULT 'both',
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                created_at INT NOT NULL DEFAULT 0,
                UNIQUE KEY uq_pdisc_code_prod (code, code_product),
                KEY idx_pdisc_prod (code_product),
                KEY idx_pdisc_code (code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS product_discount_uses (
                id INT AUTO_INCREMENT PRIMARY KEY,
                discount_id INT NOT NULL,
                code VARCHAR(64) NOT NULL,
                code_product VARCHAR(100) NOT NULL,
                id_user VARCHAR(64) NOT NULL,
                id_invoice VARCHAR(128) NOT NULL DEFAULT '',
                action_type VARCHAR(16) NOT NULL DEFAULT 'buy',
                original_price DECIMAL(18,2) NOT NULL DEFAULT 0,
                discount_amount DECIMAL(18,2) NOT NULL DEFAULT 0,
                final_price DECIMAL(18,2) NOT NULL DEFAULT 0,
                used_at INT NOT NULL DEFAULT 0,
                KEY idx_pdisc_use_du (discount_id, id_user),
                KEY idx_pdisc_use_inv (id_invoice)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS product_discount_pending (
                id_user VARCHAR(64) PRIMARY KEY,
                discount_id INT NOT NULL DEFAULT 0,
                code VARCHAR(64) NOT NULL DEFAULT '',
                code_product VARCHAR(100) NOT NULL DEFAULT '',
                action_type VARCHAR(16) NOT NULL DEFAULT 'buy',
                prompt_msg_id INT NOT NULL DEFAULT 0,
                set_at INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS product_discount_reservations (
                ref_id VARCHAR(128) PRIMARY KEY,
                discount_id INT NOT NULL,
                id_user VARCHAR(64) NOT NULL,
                code_product VARCHAR(100) NOT NULL,
                action_type VARCHAR(16) NOT NULL DEFAULT 'buy',
                original_price DECIMAL(18,2) NOT NULL DEFAULT 0,
                discount_amount DECIMAL(18,2) NOT NULL DEFAULT 0,
                final_price DECIMAL(18,2) NOT NULL DEFAULT 0,
                created_at INT NOT NULL DEFAULT 0,
                KEY idx_pdisc_res_user (id_user)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            if (function_exists('addFieldToTable')) {
                addFieldToTable('product_discount_codes', 'lang', 'all', 'VARCHAR(16)');
            } else {
                $colL = $pdo->query("SHOW COLUMNS FROM product_discount_codes LIKE 'lang'");
                if ($colL && $colL->rowCount() === 0) {
                    $pdo->exec("ALTER TABLE product_discount_codes ADD COLUMN lang VARCHAR(16) NOT NULL DEFAULT 'all'");
                }
            }
        } catch (Throwable $e) {
            error_log('pdisc_ensure_schema error: ' . $e->getMessage());
        }
    }

    function pdisc_test_service_name(): string
    {
        global $textbotlang;
        $n = trim((string) ($textbotlang['common']['labels']['testServiceName'] ?? ''));
        return $n !== '' ? $n : 'سرویس تست';
    }

    function pdisc_normalize_code(string $code): string
    {
        return strtoupper(trim($code));
    }

    function pdisc_valid_code_format(string $code): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{2,32}$/', trim($code)) === 1;
    }

    function pdisc_tx(string $lang): array
    {
        $tx = function_exists('lang_tab_texts') ? lang_tab_texts($lang) : ($GLOBALS['textbotlang'] ?? []);
        if (isset($tx['users']['ProductDiscount']) && is_array($tx['users']['ProductDiscount'])) {
            return $tx['users']['ProductDiscount'];
        }
        $fa = function_exists('lang_tab_texts') ? lang_tab_texts('fa') : [];
        return $fa['users']['ProductDiscount'] ?? [];
    }

    function pdisc_admin_tx(): array
    {
        $tx = function_exists('panel_texts') ? panel_texts() : ($GLOBALS['textbotlang'] ?? []);
        return $tx['Admin']['ProductDiscount'] ?? [];
    }

    function pdisc_status(array $row): string
    {
        if (empty($row['enabled'])) {
            return 'disabled';
        }
        $exp = (int) ($row['expiry'] ?? 0);
        if ($exp > 0 && time() >= $exp) {
            return 'expired';
        }
        $lim = (int) ($row['limit_total'] ?? 0);
        $used = (int) ($row['used_count'] ?? 0);
        if ($lim > 0 && $used >= $lim) {
            return 'exhausted';
        }
        return 'active';
    }

    function pdisc_status_label(string $status, array $atx = []): string
    {
        if (!$atx) {
            $atx = pdisc_admin_tx();
        }
        $map = [
            'active' => $atx['statusActive'] ?? 'فعال',
            'disabled' => $atx['statusDisabled'] ?? 'غیرفعال',
            'expired' => $atx['statusExpired'] ?? 'منقضی‌شده',
            'exhausted' => $atx['statusExhausted'] ?? 'تکمیل‌شده',
        ];
        return $map[$status] ?? $status;
    }

    function pdisc_value_label(array $row, ?string $currency = null): string
    {
        $mode = ($row['mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $val = (float) ($row['value'] ?? 0);
        $num = rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
        if ($mode === 'fixed') {
            return function_exists('money') ? money($val, $currency) : number_format($val);
        }
        return $num . '%';
    }

    function pdisc_expiry_label(int $ts, string $lang = 'fa'): string
    {
        if ($ts <= 0) {
            return $lang === 'fa' ? 'نامحدود' : 'No expiry';
        }
        if ($ts <= time()) {
            return $lang === 'fa' ? 'منقضی‌شده' : 'Expired';
        }
        $daysLeft = (int) ceil(($ts - time()) / 86400);
        $dateStr = ($lang === 'fa' && function_exists('jdate')) ? jdate('Y/m/d', $ts) : date('Y-m-d', $ts);
        return $lang === 'fa' ? "{$dateStr} ({$daysLeft} روز)" : "{$dateStr} ({$daysLeft}d)";
    }

    function pdisc_scope_label(string $scope, array $atx = []): string
    {
        if (!$atx) {
            $atx = pdisc_admin_tx();
        }
        $map = [
            'buy' => $atx['scopeBuy'] ?? 'فقط خرید',
            'renew' => $atx['scopeRenew'] ?? 'فقط تمدید',
            'both' => $atx['scopeBoth'] ?? 'خرید و تمدید',
        ];
        return $map[$scope] ?? $scope;
    }

    function pdisc_agent_label(string $agent, array $atx = []): string
    {
        if (!$atx) {
            $atx = pdisc_admin_tx();
        }
        $map = [
            'all' => $atx['agentAll'] ?? 'همه کاربران',
            'f' => $atx['agentF'] ?? 'کاربر عادی',
            'n' => $atx['agentN'] ?? 'نماینده',
            'n2' => $atx['agentN2'] ?? 'نماینده پیشرفته',
        ];
        return $map[$agent] ?? $agent;
    }

    function pdisc_product_map(): array
    {
        global $pdo;
        $map = [];
        try {
            $rows = $pdo->query("SELECT id, code_product, name_product, price_product, currency, Location, lang FROM product ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $map[(string) $r['code_product']] = $r;
            }
        } catch (Throwable $e) {
            error_log('pdisc_product_map error: ' . $e->getMessage());
        }
        return $map;
    }

    function pdisc_product_code_by_id(int $pid): string
    {
        if ($pid <= 0) {
            return 'all';
        }
        global $pdo;
        try {
            $st = $pdo->prepare("SELECT code_product FROM product WHERE id = ? LIMIT 1");
            $st->execute([$pid]);
            $cp = (string) ($st->fetchColumn() ?: '');
            return $cp !== '' ? $cp : 'all';
        } catch (Throwable $e) {
            return 'all';
        }
    }

    function pdisc_product_cb_token(string $codeProduct, array $pmap): string
    {
        if ($codeProduct === 'all') {
            return 'all';
        }
        if (isset($pmap[$codeProduct]['id'])) {
            return 'id' . (int) $pmap[$codeProduct]['id'];
        }
        return substr($codeProduct, 0, 40);
    }

    function pdisc_resolve_cb_product(string $tok): string
    {
        if ($tok === 'all') {
            return 'all';
        }
        if (preg_match('/^id(\d+)$/', $tok, $m)) {
            return pdisc_product_code_by_id((int) $m[1]);
        }
        return $tok;
    }

    function pdisc_counts_by_product(): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $out = [];
        try {
            $rows = $pdo->query("SELECT code_product, COUNT(*) AS cnt FROM product_discount_codes GROUP BY code_product")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $out[(string) $r['code_product']] = (int) $r['cnt'];
            }
        } catch (Throwable $e) {
            error_log('pdisc_counts_by_product error: ' . $e->getMessage());
        }
        return $out;
    }

    function pdisc_list(?string $codeProduct = null): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $pmap = pdisc_product_map();
        if ($codeProduct !== null && $codeProduct !== '') {
            $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE code_product = ? ORDER BY id DESC");
            $st->execute([$codeProduct]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $pdo->query("SELECT * FROM product_discount_codes ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as &$r) {
            $cp = (string) ($r['code_product'] ?? 'all');
            $r['product_name'] = $cp === 'all'
                ? (pdisc_admin_tx()['allProducts'] ?? 'همه محصولات')
                : ($pmap[$cp]['name_product'] ?? $cp);
            $r['product_currency'] = $cp === 'all' ? null : ($pmap[$cp]['currency'] ?? null);
            $r['status'] = pdisc_status($r);
        }
        unset($r);
        return $rows;
    }

    function pdisc_get(int $id): ?array
    {
        global $pdo;
        pdisc_ensure_schema();
        $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    function pdisc_add(array $data): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $code = pdisc_normalize_code((string) ($data['code'] ?? ''));
        $codeProduct = trim((string) ($data['code_product'] ?? 'all'));
        if ($codeProduct === '') {
            $codeProduct = 'all';
        }
        $mode = ($data['mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $value = (float) ($data['value'] ?? 0);
        $limitTotal = max(0, (int) ($data['limit_total'] ?? 0));
        $limitPerUser = max(0, (int) ($data['limit_per_user'] ?? 1));
        $expiry = max(0, (int) ($data['expiry'] ?? 0));
        $firstBuyOnly = !empty($data['first_buy_only']) ? 1 : 0;
        $agentScope = in_array($data['agent_scope'] ?? 'all', ['all', 'f', 'n', 'n2'], true) ? $data['agent_scope'] : 'all';
        $applyScope = in_array($data['apply_scope'] ?? 'both', ['buy', 'renew', 'both'], true) ? $data['apply_scope'] : 'both';
        $langScope = in_array($data['lang'] ?? 'all', ['all', 'fa', 'en'], true) ? (string) $data['lang'] : 'all';
        if ($mode === 'fixed' && $codeProduct === 'all' && $langScope === 'all') {
            // Fixed-amount global codes default to primary language currency so Toman never applies to USD
            $langScope = 'fa';
        }
        $enabled = isset($data['enabled']) ? (!empty($data['enabled']) ? 1 : 0) : 1;

        if (!pdisc_valid_code_format($code)) {
            return [false, 'invalid_code'];
        }
        if ($value <= 0) {
            return [false, 'invalid_value'];
        }
        if ($mode === 'percent' && $value > 100) {
            return [false, 'percent_max'];
        }

        $chk = $pdo->prepare("SELECT id FROM product_discount_codes WHERE LOWER(code) = LOWER(?) AND code_product = ? LIMIT 1");
        $chk->execute([$code, $codeProduct]);
        if ($chk->fetchColumn()) {
            return [false, 'duplicate'];
        }

        try {
            $st = $pdo->prepare("INSERT INTO product_discount_codes
                (code, code_product, mode, value, limit_total, used_count, limit_per_user, expiry, first_buy_only, agent_scope, apply_scope, lang, enabled, created_at)
                VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)");
            $st->execute([$code, $codeProduct, $mode, $value, $limitTotal, $limitPerUser, $expiry, $firstBuyOnly, $agentScope, $applyScope, $langScope, $enabled, time()]);
            return [true, (int) $pdo->lastInsertId()];
        } catch (Throwable $e) {
            error_log('pdisc_add error: ' . $e->getMessage());
            return [false, 'db_error'];
        }
    }

    function pdisc_update(int $id, array $data): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $old = pdisc_get($id);
        if (!$old) {
            return [false, 'not_found'];
        }
        $code = isset($data['code']) ? pdisc_normalize_code((string) $data['code']) : (string) $old['code'];
        $codeProduct = isset($data['code_product']) ? (trim((string) $data['code_product']) ?: 'all') : (string) $old['code_product'];
        $mode = ($data['mode'] ?? $old['mode']) === 'fixed' ? 'fixed' : 'percent';
        $value = isset($data['value']) ? (float) $data['value'] : (float) $old['value'];
        $limitTotal = isset($data['limit_total']) ? max(0, (int) $data['limit_total']) : (int) $old['limit_total'];
        $limitPerUser = isset($data['limit_per_user']) ? max(0, (int) $data['limit_per_user']) : (int) $old['limit_per_user'];
        $expiry = array_key_exists('expiry', $data) ? max(0, (int) $data['expiry']) : (int) $old['expiry'];
        $firstBuyOnly = array_key_exists('first_buy_only', $data) ? (!empty($data['first_buy_only']) ? 1 : 0) : (int) $old['first_buy_only'];
        $agentScope = in_array($data['agent_scope'] ?? $old['agent_scope'], ['all', 'f', 'n', 'n2'], true) ? ($data['agent_scope'] ?? $old['agent_scope']) : 'all';
        $applyScope = in_array($data['apply_scope'] ?? $old['apply_scope'], ['buy', 'renew', 'both'], true) ? ($data['apply_scope'] ?? $old['apply_scope']) : 'both';
        $langScope = in_array($data['lang'] ?? ($old['lang'] ?? 'all'), ['all', 'fa', 'en'], true) ? (string) ($data['lang'] ?? ($old['lang'] ?? 'all')) : 'all';
        if ($mode === 'fixed' && $codeProduct === 'all' && $langScope === 'all') {
            $langScope = 'fa';
        }
        $enabled = array_key_exists('enabled', $data) ? (!empty($data['enabled']) ? 1 : 0) : (int) $old['enabled'];

        if (!pdisc_valid_code_format($code)) {
            return [false, 'invalid_code'];
        }
        if ($value <= 0) {
            return [false, 'invalid_value'];
        }
        if ($mode === 'percent' && $value > 100) {
            return [false, 'percent_max'];
        }

        $chk = $pdo->prepare("SELECT id FROM product_discount_codes WHERE LOWER(code) = LOWER(?) AND code_product = ? AND id <> ? LIMIT 1");
        $chk->execute([$code, $codeProduct, $id]);
        if ($chk->fetchColumn()) {
            return [false, 'duplicate'];
        }

        try {
            $st = $pdo->prepare("UPDATE product_discount_codes
                SET code = ?, code_product = ?, mode = ?, value = ?, limit_total = ?, limit_per_user = ?, expiry = ?, first_buy_only = ?, agent_scope = ?, apply_scope = ?, lang = ?, enabled = ?
                WHERE id = ?");
            $st->execute([$code, $codeProduct, $mode, $value, $limitTotal, $limitPerUser, $expiry, $firstBuyOnly, $agentScope, $applyScope, $langScope, $enabled, $id]);
            return [true, $id];
        } catch (Throwable $e) {
            error_log('pdisc_update error: ' . $e->getMessage());
            return [false, 'db_error'];
        }
    }

    function pdisc_delete(int $id): bool
    {
        global $pdo;
        pdisc_ensure_schema();
        try {
            $pdo->prepare("DELETE FROM product_discount_pending WHERE discount_id = ?")->execute([$id]);
            $st = $pdo->prepare("DELETE FROM product_discount_codes WHERE id = ?");
            $st->execute([$id]);
            return $st->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('pdisc_delete error: ' . $e->getMessage());
            return false;
        }
    }

    function pdisc_toggle(int $id): ?int
    {
        global $pdo;
        pdisc_ensure_schema();
        $row = pdisc_get($id);
        if (!$row) {
            return null;
        }
        $newState = empty($row['enabled']) ? 1 : 0;
        $pdo->prepare("UPDATE product_discount_codes SET enabled = ? WHERE id = ?")->execute([$newState, $id]);
        return $newState;
    }

    function pdisc_reset_usage(int $id): bool
    {
        global $pdo;
        pdisc_ensure_schema();
        try {
            $pdo->prepare("DELETE FROM product_discount_uses WHERE discount_id = ?")->execute([$id]);
            $pdo->prepare("UPDATE product_discount_codes SET used_count = 0 WHERE id = ?")->execute([$id]);
            return true;
        } catch (Throwable $e) {
            error_log('pdisc_reset_usage error: ' . $e->getMessage());
            return false;
        }
    }

    function pdisc_is_enabled(?string $lang = null): bool
    {
        global $pdo;
        if (!array_key_exists('mz_pdisc_master_enabled', $GLOBALS)) {
            $GLOBALS['mz_pdisc_master_enabled'] = false;
            try {
                $st = $pdo->prepare("SELECT value FROM shopSetting WHERE Namevalue = 'pdisc_master_enabled' LIMIT 1");
                $st->execute();
                $val = $st->fetchColumn();
                // Ciro rule: new features ship OFF by default
                $GLOBALS['mz_pdisc_master_enabled'] = ($val !== false && (string) $val === '1');
            } catch (Throwable $e) {
                $GLOBALS['mz_pdisc_master_enabled'] = false;
            }
        }
        if (!$GLOBALS['mz_pdisc_master_enabled']) {
            return false;
        }
        if ($lang !== null && $lang !== '' && function_exists('feature_value')) {
            $perLang = feature_value('pdisc_on', $lang, '1');
            if ((string) $perLang === '0' || (string) $perLang === 'off') {
                return false;
            }
        }
        return true;
    }

    function pdisc_set_enabled(bool $on): void
    {
        global $pdo;
        $v = $on ? '1' : '0';
        try {
            $st = $pdo->prepare("SELECT 1 FROM shopSetting WHERE Namevalue = 'pdisc_master_enabled' LIMIT 1");
            $st->execute();
            if ($st->fetchColumn()) {
                $pdo->prepare("UPDATE shopSetting SET value = ? WHERE Namevalue = 'pdisc_master_enabled'")->execute([$v]);
            } else {
                $pdo->prepare("INSERT INTO shopSetting (Namevalue, value) VALUES ('pdisc_master_enabled', ?)")->execute([$v]);
            }
            $GLOBALS['mz_pdisc_master_enabled'] = $on;
        } catch (Throwable $e) {
            error_log('pdisc_set_enabled: ' . $e->getMessage());
        }
    }

    function pdisc_has_active_for(string $codeProduct, string $actionType = 'buy'): bool
    {
        global $pdo;
        pdisc_ensure_schema();
        if (!pdisc_is_enabled()) {
            return false;
        }
        if ($codeProduct === '' || $codeProduct === 'customvolume' || $codeProduct === 'custom_volume') {
            return false;
        }
        $now = time();
        try {
            $st = $pdo->prepare("SELECT 1 FROM product_discount_codes
                WHERE enabled = 1
                  AND (code_product = ? OR code_product = 'all')
                  AND (apply_scope = 'both' OR apply_scope = ?)
                  AND (expiry = 0 OR expiry > ?)
                  AND (limit_total = 0 OR used_count < limit_total)
                LIMIT 1");
            $st->execute([$codeProduct, $actionType, $now]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            error_log('pdisc_has_active_for error: ' . $e->getMessage());
            return false;
        }
    }

    function pdisc_find_for_product(string $code, string $codeProduct): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $code = trim($code);
        if ($code === '') {
            return ['row' => null, 'wrong_product' => false];
        }
        $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE LOWER(code) = LOWER(?) AND code_product = ? LIMIT 1");
        $st->execute([$code, $codeProduct]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return ['row' => $row, 'wrong_product' => false];
        }
        $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE LOWER(code) = LOWER(?) AND code_product = 'all' LIMIT 1");
        $st->execute([$code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return ['row' => $row, 'wrong_product' => false];
        }
        $chk = $pdo->prepare("SELECT 1 FROM product_discount_codes WHERE LOWER(code) = LOWER(?) LIMIT 1");
        $chk->execute([$code]);
        return ['row' => null, 'wrong_product' => (bool) $chk->fetchColumn()];
    }

    function pdisc_calc_price(array $row, float $basePrice, ?string $currency = null): array
    {
        $base = max(0.0, $basePrice);
        $dec = 0;
        if ($currency !== null && function_exists('currency_get')) {
            $c = currency_get($currency);
            $dec = (int) ($c['decimals'] ?? 0);
        }
        $mode = ($row['mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $val = max(0.0, (float) ($row['value'] ?? 0));
        if ($mode === 'fixed') {
            $disc = min($base, $val);
        } else {
            $pct = min(100.0, $val);
            $disc = $base * ($pct / 100.0);
        }
        $disc = round($disc, $dec);
        $final = max(0.0, round($base - $disc, $dec));
        return ['discount_amount' => $disc, 'final_price' => $final];
    }

    function pdisc_user_used_count(int $discountId, string $userId): int
    {
        global $pdo;
        pdisc_ensure_schema();
        $st = $pdo->prepare("SELECT COUNT(*) FROM product_discount_uses WHERE discount_id = ? AND id_user = ?");
        $st->execute([$discountId, $userId]);
        return (int) $st->fetchColumn();
    }

    function pdisc_user_has_paid_buy(string $userId): bool
    {
        global $pdo;
        if ($userId === '') {
            return false;
        }
        $testName = pdisc_test_service_name();
        $st = $pdo->prepare("SELECT 1 FROM invoice WHERE id_user = ? AND LOWER(COALESCE(Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin', 'failed', 'canceled', 'cancelled') AND name_product != ? AND LOWER(COALESCE(name_product, '')) != 'usertest' AND CAST(COALESCE(price_product, '0') AS DECIMAL(18,2)) > 0 LIMIT 1");
        $st->execute([$userId, $testName]);
        if ((bool) $st->fetchColumn()) {
            return true;
        }
        if (function_exists('topup_disc_user_has_any_paid_topup') && topup_disc_user_has_any_paid_topup($userId)) {
            return true;
        }
        return false;
    }

    function pdisc_validate_for_user(array $userRow, string $code, string $codeProduct, string $actionType, float $basePrice, string $lang = 'fa'): array
    {
        global $pdo;
        pdisc_ensure_schema();
        $t = pdisc_tx($lang);
        $code = trim($code);

        if (!pdisc_valid_code_format($code)) {
            return ['ok' => false, 'error' => $t['invalidCode'] ?? '❌ کد تخفیف نامعتبر است.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $found = pdisc_find_for_product($code, $codeProduct);
        if (!$found['row']) {
            $msg = $found['wrong_product']
                ? ($t['wrongProduct'] ?? '❌ این کد تخفیف مخصوص این محصول نیست.')
                : ($t['invalidCode'] ?? '❌ کد تخفیف نامعتبر است.');
            return ['ok' => false, 'error' => $msg, 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $row = $found['row'];
        if (empty($row['enabled'])) {
            return ['ok' => false, 'error' => $t['disabled'] ?? '❌ این کد تخفیف در حال حاضر غیرفعال است.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $exp = (int) ($row['expiry'] ?? 0);
        if ($exp > 0 && time() >= $exp) {
            return ['ok' => false, 'error' => $t['expired'] ?? '❌ مهلت استفاده از این کد تخفیف به پایان رسیده است.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $applyScope = (string) ($row['apply_scope'] ?? 'both');
        if ($applyScope !== 'both' && $applyScope !== $actionType) {
            $msg = $applyScope === 'renew'
                ? ($t['onlyRenew'] ?? '❌ این کد تخفیف فقط برای تمدید سرویس است.')
                : ($t['onlyBuy'] ?? '❌ این کد تخفیف فقط برای خرید جدید است.');
            return ['ok' => false, 'error' => $msg, 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $agentScope = (string) ($row['agent_scope'] ?? 'all');
        $userAgent = (string) ($userRow['agent'] ?? 'f');
        if ($agentScope !== 'all' && $agentScope !== $userAgent) {
            return ['ok' => false, 'error' => $t['wrongAgent'] ?? '❌ این کد تخفیف برای سطح کاربری شما مجاز نیست.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $rowLang = (string) ($row['lang'] ?? 'all');
        if ($rowLang !== 'all' && $rowLang !== '' && $rowLang !== $lang) {
            return ['ok' => false, 'error' => $t['wrongProduct'] ?? '❌ این کد تخفیف برای این زبان/ارز فعال نیست.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        if (($row['mode'] ?? 'percent') === 'fixed' && ($row['code_product'] ?? 'all') === 'all' && $rowLang === 'all' && $lang !== 'fa') {
            return ['ok' => false, 'error' => $t['wrongProduct'] ?? '❌ This fixed discount code is not valid for this currency.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        if (!empty($row['first_buy_only'])) {
            $userIdChk = (string) ($userRow['id'] ?? '');
            if (pdisc_user_has_paid_buy($userIdChk)) {
                return ['ok' => false, 'error' => $t['firstBuyOnly'] ?? '❌ این کد تخفیف فقط مخصوص خرید اول است.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
            }
        }
        $limTotal = (int) ($row['limit_total'] ?? 0);
        if ($limTotal > 0 && (int) ($row['used_count'] ?? 0) >= $limTotal) {
            return ['ok' => false, 'error' => $t['exhausted'] ?? '❌ ظرفیت استفاده از این کد تخفیف تکمیل شده است.', 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
        }
        $limPerUser = (int) ($row['limit_per_user'] ?? 0);
        if ($limPerUser > 0) {
            $usedByUser = pdisc_user_used_count((int) $row['id'], (string) ($userRow['id'] ?? ''));
            if ($usedByUser >= $limPerUser) {
                $msg = str_replace('{limit}', (string) $limPerUser, $t['userLimit'] ?? '❌ شما قبلاً به سقف مجاز استفاده ({limit} بار) از این کد رسیده‌اید.');
                return ['ok' => false, 'error' => $msg, 'row' => null, 'discount_amount' => 0.0, 'final_price' => $basePrice];
            }
        }
        $cur = function_exists('currency_for_user') ? currency_for_user($userRow) : null;
        $calc = pdisc_calc_price($row, $basePrice, $cur);
        return [
            'ok' => true,
            'error' => '',
            'row' => $row,
            'discount_amount' => $calc['discount_amount'],
            'final_price' => $calc['final_price'],
        ];
    }

    function pdisc_pending_get(string $userId, string $codeProduct = '', string $actionType = ''): ?array
    {
        global $pdo;
        pdisc_ensure_schema();
        $st = $pdo->prepare("SELECT * FROM product_discount_pending WHERE id_user = ? LIMIT 1");
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ((int) ($row['set_at'] ?? 0) < time() - 86400) {
            pdisc_pending_clear($userId);
            return null;
        }
        $rowProd = (string) ($row['code_product'] ?? '');
        if ($codeProduct !== '' && $rowProd !== 'all' && $rowProd !== $codeProduct) {
            return null;
        }
        $rowAct = (string) ($row['action_type'] ?? '');
        if ($actionType !== '' && $rowAct !== 'both' && $rowAct !== $actionType) {
            return null;
        }
        return $row;
    }

    function pdisc_find_by_code(string $code): ?array
    {
        global $pdo;
        pdisc_ensure_schema();
        $norm = pdisc_normalize_code($code);
        if ($norm === '') {
            return null;
        }
        $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE UPPER(code) = ? ORDER BY enabled DESC, id DESC LIMIT 1");
        $st->execute([$norm]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    function pdisc_handle_start_deeplink(array $userRow, string $rawCode): array
    {
        pdisc_ensure_schema();
        $lang = (string) ($userRow['lang'] ?? 'fa');
        $tx = pdisc_tx($lang);
        if (!pdisc_is_enabled()) {
            return ['ok' => false, 'message' => (string) ($tx['disabled'] ?? '❌ این کد تخفیف در حال حاضر غیرفعال است.')];
        }
        $userId = (string) ($userRow['id'] ?? '');
        $norm = pdisc_normalize_code($rawCode);
        if ($userId === '' || !pdisc_valid_code_format($norm)) {
            return ['ok' => false, 'message' => (string) ($tx['invalidCode'] ?? '❌ کد تخفیف نامعتبر است.')];
        }
        $row = pdisc_find_by_code($norm);
        if (!$row) {
            return ['ok' => false, 'message' => (string) ($tx['invalidCode'] ?? '❌ کد تخفیف نامعتبر است.')];
        }
        $st = pdisc_status($row);
        if ($st === 'disabled') {
            return ['ok' => false, 'message' => (string) ($tx['disabled'] ?? '❌ این کد تخفیف در حال حاضر غیرفعال است.')];
        }
        if ($st === 'expired') {
            return ['ok' => false, 'message' => (string) ($tx['expired'] ?? '❌ مهلت استفاده از این کد تخفیف به پایان رسیده است.')];
        }
        if ($st === 'exhausted') {
            return ['ok' => false, 'message' => (string) ($tx['exhausted'] ?? '❌ ظرفیت استفاده از این کد تخفیف تکمیل شده است.')];
        }
        $limUser = (int) ($row['limit_per_user'] ?? 0);
        if ($limUser > 0 && pdisc_user_used_count((int) $row['id'], $userId) >= $limUser) {
            return ['ok' => false, 'message' => strtr((string) ($tx['userLimit'] ?? '❌ شما قبلاً به سقف استفاده ({limit} بار) رسیده‌اید.'), ['{limit}' => (string) $limUser])];
        }
        $agentScope = (string) ($row['agent_scope'] ?? 'all');
        $userAgent = (string) ($userRow['agent'] ?? 'f');
        if ($agentScope !== 'all' && $agentScope !== $userAgent) {
            return ['ok' => false, 'message' => (string) ($tx['wrongAgent'] ?? '❌ این کد تخفیف برای سطح کاربری شما مجاز نیست.')];
        }
        if (!empty($row['first_buy_only']) && function_exists('pdisc_user_has_paid_buy') && pdisc_user_has_paid_buy($userId)) {
            return ['ok' => false, 'message' => (string) ($tx['firstBuyOnly'] ?? '❌ این کد تخفیف فقط مخصوص خرید اول است.')];
        }
        $codeProd = (string) ($row['code_product'] ?? 'all');
        $actionScope = (string) ($row['apply_scope'] ?? 'both');
        pdisc_pending_set($userId, (int) $row['id'], (string) $row['code'], $codeProd, $actionScope, 0);

        $pmap = pdisc_product_map();
        $prodName = $codeProd === 'all'
            ? ($lang === 'fa' ? 'همه محصولات' : 'all products')
            : (string) ($pmap[$codeProd]['name_product'] ?? $codeProd);
        $valStr = pdisc_value_label($row, $pmap[$codeProd]['currency'] ?? null);
        $msg = strtr(
            (string) ($tx['deepLinkApplied'] ?? "🎟 <b>کد تخفیف <code>{code}</code> روی حساب شما فعال شد!</b>\nمقدار تخفیف: <b>{value}</b>\nمحصول هدف: <b>{product}</b>\n\n<blockquote>تا ۲۴ ساعت آینده در مرحله خرید یا تمدید به‌صورت خودکار روی فاکتور شما اعمال می‌شود.</blockquote>"),
            [
                '{code}' => htmlspecialchars((string) $row['code']),
                '{value}' => htmlspecialchars($valStr),
                '{product}' => htmlspecialchars($prodName),
            ]
        );
        return ['ok' => true, 'message' => $msg, 'row' => $row];
    }

    function pdisc_add_bulk(array $basePayload, int $count, string $prefix = 'CIRO', int $randLen = 6): array
    {
        pdisc_ensure_schema();
        $count = max(1, min(100, $count));
        $randLen = max(4, min(12, $randLen));
        $cleanPrefix = preg_replace('/[^A-Za-z0-9_-]/', '', strtoupper(trim($prefix)));
        if (strlen($cleanPrefix) > 10) {
            $cleanPrefix = substr($cleanPrefix, 0, 10);
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $alphaLen = strlen($alphabet);
        $codes = [];
        $failed = 0;

        for ($i = 0; $i < $count; $i++) {
            $inserted = false;
            for ($try = 0; $try < 6; $try++) {
                $rand = '';
                for ($j = 0; $j < $randLen; $j++) {
                    $rand .= $alphabet[random_int(0, $alphaLen - 1)];
                }
                $code = ($cleanPrefix !== '' ? $cleanPrefix . '-' : '') . $rand;
                $payload = $basePayload;
                $payload['code'] = $code;
                [$ok, $res] = pdisc_add($payload);
                if ($ok) {
                    $codes[] = $code;
                    $inserted = true;
                    break;
                }
                if ($res !== 'duplicate') {
                    break;
                }
            }
            if (!$inserted) {
                $failed++;
            }
        }
        return [
            'ok' => count($codes) > 0,
            'codes' => $codes,
            'created' => count($codes),
            'failed' => $failed,
        ];
    }

    function pdisc_pending_set(string $userId, int $discountId, string $code, string $codeProduct, string $actionType = 'buy', int $promptMsgId = 0): void
    {
        global $pdo;
        pdisc_ensure_schema();
        $st = $pdo->prepare("REPLACE INTO product_discount_pending (id_user, discount_id, code, code_product, action_type, prompt_msg_id, set_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$userId, $discountId, pdisc_normalize_code($code), $codeProduct, $actionType, $promptMsgId, time()]);
    }

    function pdisc_pending_clear(string $userId): void
    {
        global $pdo;
        pdisc_ensure_schema();
        try {
            $pdo->prepare("DELETE FROM product_discount_pending WHERE id_user = ?")->execute([$userId]);
        } catch (Throwable $e) {
            error_log('pdisc_pending_clear error: ' . $e->getMessage());
        }
    }

    function pdisc_active_applied(array $userRow, string $codeProduct, string $actionType, float $basePrice): ?array
    {
        if (!pdisc_is_enabled()) {
            return null;
        }
        $userId = (string) ($userRow['id'] ?? '');
        if ($userId === '' || $codeProduct === '' || $codeProduct === 'customvolume' || $codeProduct === 'custom_volume') {
            return null;
        }
        $pend = pdisc_pending_get($userId, $codeProduct, $actionType);
        if (!$pend || (int) ($pend['discount_id'] ?? 0) <= 0 || trim((string) ($pend['code'] ?? '')) === '') {
            return null;
        }
        $res = pdisc_validate_for_user($userRow, (string) $pend['code'], $codeProduct, $actionType, $basePrice, (string) ($userRow['lang'] ?? 'fa'));
        if (!$res['ok']) {
            pdisc_pending_clear($userId);
            return null;
        }
        return $res;
    }

    function pdisc_consume(array $row, array $userRow, string $codeProduct, string $actionType, float $originalPrice, float $discountAmount, float $finalPrice, string $invoiceId = ''): bool
    {
        global $pdo;
        pdisc_ensure_schema();
        $id = (int) ($row['id'] ?? 0);
        $userId = (string) ($userRow['id'] ?? '');
        if ($id <= 0 || $userId === '') {
            return false;
        }
        $ownTx = !$pdo->inTransaction();
        try {
            if ($ownTx) {
                $pdo->beginTransaction();
            }
            $st = $pdo->prepare("SELECT * FROM product_discount_codes WHERE id = ? FOR UPDATE");
            $st->execute([$id]);
            $cur = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($cur) || empty($cur['enabled'])) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return false;
            }
            $exp = (int) ($cur['expiry'] ?? 0);
            if ($exp > 0 && time() >= $exp) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return false;
            }
            $limTotal = (int) ($cur['limit_total'] ?? 0);
            if ($limTotal > 0 && (int) ($cur['used_count'] ?? 0) >= $limTotal) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return false;
            }
            if ($invoiceId !== '') {
                $dupInv = $pdo->prepare("SELECT 1 FROM product_discount_uses WHERE id_invoice = ? LIMIT 1");
                $dupInv->execute([$invoiceId]);
                if ($dupInv->fetchColumn()) {
                    if ($ownTx && $pdo->inTransaction()) {
                        $pdo->commit();
                    }
                    pdisc_pending_clear($userId);
                    return true;
                }
            }
            $limPerUser = (int) ($cur['limit_per_user'] ?? 0);
            if ($limPerUser > 0) {
                $uCnt = $pdo->prepare("SELECT COUNT(*) FROM product_discount_uses WHERE discount_id = ? AND id_user = ?");
                $uCnt->execute([$id, $userId]);
                if ((int) $uCnt->fetchColumn() >= $limPerUser) {
                    if ($ownTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return false;
                }
            }
            if (!empty($cur['first_buy_only'])) {
                $testName = pdisc_test_service_name();
                $invChk = $pdo->prepare("SELECT 1 FROM invoice WHERE id_user = ? AND LOWER(COALESCE(Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin') AND name_product != ? AND LOWER(COALESCE(name_product, '')) != 'usertest' AND CAST(price_product AS DECIMAL(18,2)) > 0 LIMIT 1");
                $invChk->execute([$userId, $testName]);
                $hasPaid = (bool) $invChk->fetchColumn() || (function_exists('topup_disc_user_has_any_paid_topup') && topup_disc_user_has_any_paid_topup($userId));
                if ($hasPaid) {
                    if ($ownTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return false;
                }
            }
            $up = $pdo->prepare("UPDATE product_discount_codes SET used_count = used_count + 1 WHERE id = ?");
            $up->execute([$id]);
            $ins = $pdo->prepare("INSERT INTO product_discount_uses
                (discount_id, code, code_product, id_user, id_invoice, action_type, original_price, discount_amount, final_price, used_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$id, (string) $cur['code'], $codeProduct, $userId, $invoiceId, $actionType, $originalPrice, $discountAmount, $finalPrice, time()]);
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            pdisc_pending_clear($userId);
            pdisc_report_use((string) $cur['code'], $userRow, $codeProduct, $actionType, $discountAmount, $finalPrice, $invoiceId);
            return true;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('pdisc_consume error: ' . $e->getMessage());
            return false;
        }
    }

    function pdisc_report_use(string $code, array $userRow, string $codeProduct, string $actionType, float $discountAmount, float $finalPrice, string $invoiceId = ''): void
    {
        global $setting;
        if (empty($setting['Channel_Report']) || !function_exists('telegram')) {
            return;
        }
        try {
            $tp = select('topicid', 'idreport', 'report', 'otherreport', 'select');
            $uid = (string) ($userRow['id'] ?? '');
            $uLang = (string) ($userRow['lang'] ?? 'fa');
            $cur = function_exists('currency_for_lang') ? currency_for_lang($uLang) : null;
            $dFmt = function_exists('money') ? money($discountAmount, $cur) : number_format($discountAmount);
            $fFmt = function_exists('money') ? money($finalPrice, $cur) : number_format($finalPrice);
            $uName = trim((string) ($userRow['username'] ?? ''));
            $who = ($uName !== '' && !in_array(strtolower($uName), ['none', 'not_username'], true)) ? '@' . htmlspecialchars($uName) : '<code>' . htmlspecialchars($uid) . '</code>';
            $actLbl = $actionType === 'renew' ? 'تمدید سرویس' : 'خرید سرویس';
            $msg = "🎟 <b>استفاده از کد تخفیف محصول</b>\n"
                . "👤 کاربر: {$who} (<code>" . htmlspecialchars($uid) . "</code>)\n"
                . "🏷 کد: <code>" . htmlspecialchars($code) . "</code> ({$actLbl})\n"
                . "📦 محصول: <code>" . htmlspecialchars($codeProduct) . "</code>\n"
                . "💸 مبلغ تخفیف: <b>{$dFmt}</b> | نهایی: <b>{$fFmt}</b>"
                . ($invoiceId !== '' ? "\n🆔 فاکتور: <code>" . htmlspecialchars($invoiceId) . "</code>" : '');
            $params = [
                'chat_id' => $setting['Channel_Report'],
                'text' => $msg,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '⚙️ مدیریت کاربر', 'callback_data' => 'manageuser_' . $uid]]]], JSON_UNESCAPED_UNICODE),
            ];
            if (is_array($tp) && !empty($tp['idreport'])) {
                $params['message_thread_id'] = (int) $tp['idreport'];
            }
            telegram('sendmessage', $params);
        } catch (Throwable $e) {
            error_log('pdisc_report_use: ' . $e->getMessage());
        }
    }

    function pdisc_reserve_order(string $refId, array $row, array $userRow, string $codeProduct, string $actionType, float $originalPrice, float $discountAmount, float $finalPrice): void
    {
        global $pdo;
        pdisc_ensure_schema();
        $id = (int) ($row['id'] ?? 0);
        $uid = (string) ($userRow['id'] ?? '');
        if ($refId === '' || $id <= 0 || $uid === '') {
            return;
        }
        try {
            $pdo->prepare("REPLACE INTO product_discount_reservations (ref_id, discount_id, id_user, code_product, action_type, original_price, discount_amount, final_price, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$refId, $id, $uid, $codeProduct, $actionType, $originalPrice, $discountAmount, $finalPrice, time()]);
        } catch (Throwable $e) {
            error_log('pdisc_reserve_order: ' . $e->getMessage());
        }
    }

    function pdisc_consume_reserved(string $refId, ?array $userRow = null): bool
    {
        global $pdo;
        pdisc_ensure_schema();
        if ($refId === '') {
            return false;
        }
        try {
            $st = $pdo->prepare("SELECT * FROM product_discount_reservations WHERE ref_id = ? LIMIT 1");
            $st->execute([$refId]);
            $res = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($res)) {
                return false;
            }
            $pdo->prepare("DELETE FROM product_discount_reservations WHERE ref_id = ?")->execute([$refId]);
            $row = pdisc_get((int) $res['discount_id']);
            if (!$row) {
                return false;
            }
            if (!is_array($userRow)) {
                $userRow = select('user', '*', 'id', (string) $res['id_user'], 'select') ?: ['id' => (string) $res['id_user'], 'lang' => 'fa'];
            }
            return pdisc_consume(
                $row,
                $userRow,
                (string) $res['code_product'],
                (string) $res['action_type'],
                (float) $res['original_price'],
                (float) $res['discount_amount'],
                (float) $res['final_price'],
                $refId
            );
        } catch (Throwable $e) {
            error_log('pdisc_consume_reserved: ' . $e->getMessage());
            return false;
        }
    }

    function pdisc_append_button(string $kbJson, string $lang, string $codeProduct, string $actionType, ?array $applied): string
    {
        if ($codeProduct === '' || $codeProduct === 'customvolume' || $codeProduct === 'custom_volume') {
            return $kbJson;
        }
        $kb = json_decode($kbJson, true);
        if (!is_array($kb) || !isset($kb['inline_keyboard']) || !is_array($kb['inline_keyboard'])) {
            return $kbJson;
        }
        $t = pdisc_tx($lang);
        $btn = null;
        if ($applied !== null && !empty($applied['row']['code'])) {
            $txt = str_replace('{code}', (string) $applied['row']['code'], $t['removeBtn'] ?? '❌ حذف کد تخفیف ({code})');
            $btn = [function_exists('bt_button') ? bt_button($lang, 'users.ProductDiscount.removeBtn', $txt, "pdisc_clr_{$actionType}", 'danger') : ['text' => $txt, 'callback_data' => "pdisc_clr_{$actionType}", 'style' => 'danger']];
        } elseif (pdisc_has_active_for($codeProduct, $actionType)) {
            if (!function_exists('bt_button_hidden') || !bt_button_hidden($lang, 'users.ProductDiscount.haveCodeBtn')) {
                $lbl = $t['haveCodeBtn'] ?? '🎟 کد تخفیف دارم';
                $btn = [function_exists('bt_button') ? bt_button($lang, 'users.ProductDiscount.haveCodeBtn', $lbl, "pdisc_ask_{$actionType}", 'primary') : ['text' => $lbl, 'callback_data' => "pdisc_ask_{$actionType}", 'style' => 'primary']];
            }
        }
        if ($btn === null) {
            return $kbJson;
        }
        $rows = $kb['inline_keyboard'];
        if (count($rows) >= 1) {
            $last = array_pop($rows);
            $rows[] = $btn;
            $rows[] = $last;
        } else {
            $rows[] = $btn;
        }
        $kb['inline_keyboard'] = $rows;
        return json_encode($kb);
    }

    function pdisc_discount_summary_line(array $applied, string $lang, ?string $currency = null): string
    {
        if (empty($applied['row']['code'])) {
            return '';
        }
        $t = pdisc_tx($lang);
        $row = $applied['row'];
        $discFmt = function_exists('money') ? money((float) $applied['discount_amount'], $currency) : number_format((float) $applied['discount_amount']);
        $valLabel = pdisc_value_label($row, $currency);
        $tpl = $t['appliedSummary'] ?? "<blockquote>🎟 کد تخفیف <code>{code}</code> اعمال شد ({value} — کسر {discount})</blockquote>";
        return strtr($tpl, [
            '{code}' => htmlspecialchars((string) $row['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{value}' => $valLabel,
            '{discount}' => $discFmt,
        ]);
    }

    // Rebuilds the customer's buy pre-invoice screen (used after entering or clearing a discount code)
    function pdisc_render_buy_preinvoice(array $userRow, int $targetMsgId, bool $editMode = true): void
    {
        global $pdo, $textbotlang, $customer_texts, $payment;
        $fromId = (string) ($userRow['id'] ?? '');
        $lang = (string) ($userRow['lang'] ?? 'fa');
        $userdate = json_decode((string) ($userRow['Processing_value'] ?? ''), true);
        $codeProduct = (string) ($userRow['Processing_value_one'] ?? '');
        $usernameAc = (string) ($userRow['Processing_value_tow'] ?? '');
        if (!is_array($userdate) || empty($userdate['name_panel']) || $codeProduct === '' || $codeProduct === 'customvolume') {
            pdisc_pending_clear($fromId);
            step('home', $fromId);
            return;
        }
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :location OR Location = '/all') AND (FIND_IN_SET(:userlang, lang) OR lang = 'all' OR lang IS NULL OR lang = '') LIMIT 1");
        $stmt->execute([
            ':code_product' => $codeProduct,
            ':location' => $userdate['name_panel'],
            ':userlang' => $lang,
        ]);
        $infoProduct = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$infoProduct) {
            pdisc_pending_clear($fromId);
            sendmessage($fromId, $textbotlang['users']['Balance']['confirmError'] ?? '❌ خطا در بارگذاری محصول.', null, 'HTML');
            step('home', $fromId);
            return;
        }
        $basePrice = (float) $infoProduct['price_product'];
        if (intval($userRow['pricediscount'] ?? 0) != 0) {
            $basePrice -= ($basePrice * intval($userRow['pricediscount'])) / 100;
        }
        $applied = pdisc_active_applied($userRow, $codeProduct, 'buy', $basePrice);
        $displayPrice = $applied ? (float) $applied['final_price'] : $basePrice;
        $vol = (float) $infoProduct['Volume_constraint'] <= 0 ? $textbotlang['users']['status']['unlimited'] : $infoProduct['Volume_constraint'];
        $stime = intval($infoProduct['Service_time']) == 0 ? $textbotlang['users']['status']['unlimited'] : $infoProduct['Service_time'];
        $cur = $infoProduct['currency'] ?? null;
        $priceFmt = money($displayPrice, $cur);
        $userBalance = money($userRow['Balance'], currency_for_user($userRow));
        $replacements = [
            '{username}' => $usernameAc,
            '{name_product}' => $infoProduct['name_product'],
            '{Service_time}' => $stime,
            '{note}' => $infoProduct['note'],
            '{price}' => $priceFmt,
            '{Volume}' => $vol,
            '{userBalance}' => $userBalance,
        ];
        $replacements = array_merge($replacements, bottext_user_placeholders($userRow, $fromId));
        $textin = strtr($textbotlang['textbot']['preInvoice'], $replacements);
        if ((float) $infoProduct['Volume_constraint'] <= 0) {
            $textin = str_replace($textbotlang['common']['units']['gb'], '', $textin);
        }
        if ($applied) {
            $textin .= "\n" . pdisc_discount_summary_line($applied, $lang, $cur);
        }
        $dpConfirmKb = (function_exists('dpay_path_on') && dpay_path_on($lang, 'buy'))
            ? dpay_confirm_kb($lang, $customer_texts ?? $textbotlang, 'confirmandgetservice', 'buybacktow', 'dpaybuy')
            : $payment;
        $dpConfirmKb = pdisc_append_button($dpConfirmKb, $lang, $codeProduct, 'buy', $applied);
        step('payment', $fromId);
        if ($editMode && $targetMsgId > 0) {
            Editmessagetext($fromId, $targetMsgId, $textin, $dpConfirmKb, 'HTML');
        } else {
            sendmessage($fromId, $textin, $dpConfirmKb, 'HTML');
        }
    }

    // Rebuilds the customer's renewal invoice screen (used after entering or clearing a discount code)
    function pdisc_render_renew_invoice(array $userRow, int $targetMsgId, bool $editMode = true): void
    {
        global $pdo, $textbotlang;
        $fromId = (string) ($userRow['id'] ?? '');
        $lang = (string) ($userRow['lang'] ?? 'fa');
        $userdata = json_decode((string) ($userRow['Processing_value'] ?? ''), true);
        if (!is_array($userdata) || empty($userdata['id_invoice']) || empty($userdata['code_product'])) {
            pdisc_pending_clear($fromId);
            step('home', $fromId);
            return;
        }
        $nameloc = select('invoice', '*', 'id_invoice', $userdata['id_invoice'], 'select');
        if (!$nameloc) {
            pdisc_pending_clear($fromId);
            step('home', $fromId);
            return;
        }
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :service_location OR Location = '/all') AND agent = :agent AND code_product = :code_product AND (FIND_IN_SET(:userlang, lang) OR lang = 'all' OR lang IS NULL OR lang = '') LIMIT 1");
        $stmt->execute([
            ':service_location' => $nameloc['Service_location'],
            ':agent' => $userRow['agent'],
            ':code_product' => $userdata['code_product'],
            ':userlang' => $lang,
        ]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            pdisc_pending_clear($fromId);
            step('home', $fromId);
            return;
        }
        list($textextend, $keyboardextend) = render_extend_invoice_from_product($userRow, $textbotlang, $nameloc, $product);
        step('home', $fromId);
        if ($editMode && $targetMsgId > 0) {
            Editmessagetext($fromId, $targetMsgId, $textextend, $keyboardextend, 'HTML');
        } else {
            sendmessage($fromId, $textextend, $keyboardextend, 'HTML');
        }
    }

    // ---- Customer Telegram Bot Dispatcher ----
    function pdisc_user_dispatch(): bool
    {
        global $pdo, $user, $from_id, $datain, $text, $message_id, $callback_query_id;
        if (!is_array($user) || empty($from_id)) {
            return false;
        }
        $userId = (string) $from_id;
        $lang = (string) ($user['lang'] ?? 'fa');
        $t = pdisc_tx($lang);
        $step = (string) ($user['step'] ?? '');

        if (!pdisc_is_enabled($lang) && (strpos((string) $datain, 'pdisc_') === 0 || $step === 'pdisc_enter_buy' || $step === 'pdisc_enter_renew')) {
            pdisc_pending_clear($userId);
            step('home', $userId);
            if (!empty($callback_query_id)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => strip_tags($t['disabled'] ?? 'سیستم کد تخفیف غیرفعال است.'), 'show_alert' => true]);
            }
            return true;
        }

        // Clear any stale applied code when user starts over (preserve deep-linked codes)
        if ($text === '/start' || $datain === 'start' || $text === 'start') {
            if (empty($GLOBALS['mz_deeplink_armed'])) {
                pdisc_pending_clear($userId);
            }
            return false;
        }
        if ($datain === 'buybacktow') {
            $pendRow = pdisc_pending_get($userId);
            if ($pendRow && (int) ($pendRow['prompt_msg_id'] ?? 0) > 0) {
                pdisc_pending_clear($userId);
            }
            return false;
        }

        // Open code entry prompt
        if ($datain === 'pdisc_ask_buy' || $datain === 'pdisc_ask_renew') {
            $actionType = $datain === 'pdisc_ask_buy' ? 'buy' : 'renew';
            if ($actionType === 'buy') {
                if ($step !== 'payment') {
                    telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => strip_tags($t['staleScreen'] ?? 'این فاکتور دیگر فعال نیست.'), 'show_alert' => true]);
                    return true;
                }
                $codeProduct = (string) ($user['Processing_value_one'] ?? '');
            } else {
                $ud = json_decode((string) ($user['Processing_value'] ?? ''), true);
                if (!is_array($ud) || empty($ud['id_invoice']) || empty($ud['code_product'])) {
                    telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => strip_tags($t['staleScreen'] ?? 'این فاکتور دیگر فعال نیست.'), 'show_alert' => true]);
                    return true;
                }
                $codeProduct = (string) $ud['code_product'];
            }
            if ($codeProduct === '' || $codeProduct === 'customvolume' || $codeProduct === 'custom_volume') {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => strip_tags($t['notSupported'] ?? 'کد تخفیف برای این محصول فعال نیست.'), 'show_alert' => true]);
                return true;
            }
            pdisc_pending_set($userId, 0, '', $codeProduct, $actionType, (int) $message_id);
            step("pdisc_enter_{$actionType}", $userId);
            $kb = json_encode(['inline_keyboard' => [[['text' => $t['backToInvoiceBtn'] ?? '🔙 بازگشت به فاکتور', 'callback_data' => "pdisc_back_{$actionType}", 'style' => 'danger']]]]);
            Editmessagetext($userId, $message_id, $t['askCode'] ?? "🎟 لطفاً کد تخفیف خود را ارسال کنید:\n<blockquote>برای انصراف روی دکمه بازگشت بزنید.</blockquote>", $kb, 'HTML');
            return true;
        }

        // Back to invoice (cancel prompt) or clear applied code
        if (in_array($datain, ['pdisc_back_buy', 'pdisc_clr_buy', 'pdisc_back_renew', 'pdisc_clr_renew'], true)) {
            $isClear = strpos($datain, 'pdisc_clr_') === 0;
            $actionType = substr($datain, -3) === 'buy' ? 'buy' : 'renew';
            if ($isClear) {
                pdisc_pending_clear($userId);
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => strip_tags($t['removedToast'] ?? 'کد تخفیف حذف شد.')]);
            } else {
                $pend = pdisc_pending_get($userId);
                if ($pend && (int) ($pend['discount_id'] ?? 0) === 0) {
                    pdisc_pending_clear($userId);
                }
            }
            if ($actionType === 'buy') {
                pdisc_render_buy_preinvoice($user, (int) $message_id, true);
            } else {
                pdisc_render_renew_invoice($user, (int) $message_id, true);
            }
            return true;
        }

        // User typed a discount code
        if ($step === 'pdisc_enter_buy' || $step === 'pdisc_enter_renew') {
            if ($datain !== '') {
                // Other inline button tapped: let it proceed after clearing prompt step
                pdisc_pending_clear($userId);
                step('home', $userId);
                return false;
            }
            $actionType = $step === 'pdisc_enter_buy' ? 'buy' : 'renew';
            $pend = pdisc_pending_get($userId);
            if (!$pend || empty($pend['code_product'])) {
                pdisc_pending_clear($userId);
                step('home', $userId);
                return false;
            }
            $codeProduct = (string) $pend['code_product'];
            $promptMsgId = (int) ($pend['prompt_msg_id'] ?? 0);
            $typed = trim((string) $text);

            // Compute base price for validation
            $basePrice = 0.0;
            if ($actionType === 'buy') {
                $userdate = json_decode((string) ($user['Processing_value'] ?? ''), true);
                $stmt = $pdo->prepare("SELECT price_product FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') LIMIT 1");
                $stmt->execute([$codeProduct, is_array($userdate) ? ($userdate['name_panel'] ?? '') : '']);
                $basePrice = (float) ($stmt->fetchColumn() ?: 0);
            } else {
                $ud = json_decode((string) ($user['Processing_value'] ?? ''), true);
                $nameloc = is_array($ud) && !empty($ud['id_invoice']) ? select('invoice', '*', 'id_invoice', $ud['id_invoice'], 'select') : false;
                if ($nameloc) {
                    $stmt = $pdo->prepare("SELECT price_product FROM product WHERE (Location = ? OR Location = '/all') AND agent = ? AND code_product = ? LIMIT 1");
                    $stmt->execute([$nameloc['Service_location'], $user['agent'], $codeProduct]);
                    $basePrice = (float) ($stmt->fetchColumn() ?: 0);
                }
            }
            if (intval($user['pricediscount'] ?? 0) != 0) {
                $basePrice -= ($basePrice * intval($user['pricediscount'])) / 100;
            }

            deletemessage($userId, $message_id);
            $res = pdisc_validate_for_user($user, $typed, $codeProduct, $actionType, $basePrice, $lang);
            if (!$res['ok']) {
                $kb = json_encode(['inline_keyboard' => [[['text' => $t['backToInvoiceBtn'] ?? '🔙 بازگشت به فاکتور', 'callback_data' => "pdisc_back_{$actionType}", 'style' => 'danger']]]]);
                $errText = $res['error'] . "\n\n" . ($t['askCodeAgain'] ?? 'لطفاً کد دیگری ارسال کنید یا به فاکتور برگردید:');
                if ($promptMsgId > 0) {
                    Editmessagetext($userId, $promptMsgId, $errText, $kb, 'HTML');
                } else {
                    sendmessage($userId, $errText, $kb, 'HTML');
                }
                return true;
            }

            pdisc_pending_set($userId, (int) $res['row']['id'], (string) $res['row']['code'], $codeProduct, $actionType, $promptMsgId);
            if ($actionType === 'buy') {
                pdisc_render_buy_preinvoice($user, $promptMsgId, $promptMsgId > 0);
            } else {
                pdisc_render_renew_invoice($user, $promptMsgId, $promptMsgId > 0);
            }
            return true;
        }

        return false;
    }

    // ---- Admin Telegram Bot Hub & Wizard ----
    function pdisc_admin_hub_payload(int $page = 0): array
    {
        $atx = pdisc_admin_tx();
        $counts = pdisc_counts_by_product();
        $pmap = pdisc_product_map();
        $allCnt = $counts['all'] ?? 0;
        $rows = [];
        $masterOn = pdisc_is_enabled();
        $rows[] = [[
            'text' => $masterOn ? '🟢 سیستم کد تخفیف: فعال (کلیک = خاموش)' : '🔴 سیستم کد تخفیف: خاموش (کلیک = روشن)',
            'callback_data' => 'pdadm|mastertoggle|0',
            'style' => $masterOn ? 'success' : 'danger',
        ]];
        $rows[] = [['text' => '✏️ ویرایش متن پیام‌های کد تخفیف', 'callback_data' => 'bt_group|fa|pdisc', 'style' => 'primary']];
        $rows[] = [['text' => ($atx['allProducts'] ?? '🌐 همه محصولات') . " ({$allCnt})", 'callback_data' => 'pdadm|prod|all', 'style' => 'primary']];

        $perPage = 10;
        $keys = array_keys($pmap);
        $total = count($keys);
        $maxPage = max(0, (int) ceil($total / $perPage) - 1);
        $page = max(0, min($page, $maxPage));
        $slice = array_slice($keys, $page * $perPage, $perPage);
        foreach ($slice as $cp) {
            $c = $counts[$cp] ?? 0;
            $label = '📦 ' . mb_substr((string) $pmap[$cp]['name_product'], 0, 32) . ($c > 0 ? " ({$c})" : '');
            $tok = pdisc_product_cb_token($cp, $pmap);
            $rows[] = [['text' => $label, 'callback_data' => "pdadm|prod|{$tok}", 'style' => $c > 0 ? 'success' : '']];
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '◀️ قبلی', 'callback_data' => 'pdadm|hub|' . ($page - 1)];
        }
        if ($page < $maxPage) {
            $nav[] = ['text' => 'بعدی ▶️', 'callback_data' => 'pdadm|hub|' . ($page + 1)];
        }
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [['text' => '❌ بستن', 'callback_data' => 'pdadm|close|0', 'style' => 'danger']];
        $caption = $atx['hubCaption'] ?? "🎟 <b>مدیریت کد تخفیف محصولات</b>\n\n<blockquote>یک محصول را انتخاب کنید تا کدهای تخفیف اختصاصی آن را ببینید یا کد جدید بسازید.\nهر محصول می‌تواند چند کد تخفیف همزمان داشته باشد.</blockquote>";
        return [$caption, json_encode(['inline_keyboard' => $rows])];
    }

    function pdisc_admin_product_payload(string $codeProduct): array
    {
        $atx = pdisc_admin_tx();
        $pmap = pdisc_product_map();
        $title = $codeProduct === 'all' ? ($atx['allProducts'] ?? '🌐 همه محصولات') : ($pmap[$codeProduct]['name_product'] ?? $codeProduct);
        $codes = pdisc_list($codeProduct);
        $cur = $codeProduct === 'all' ? null : ($pmap[$codeProduct]['currency'] ?? null);

        $lines = ["🎟 <b>" . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>"];
        $lines[] = "➖➖➖➖➖➖➖➖➖➖";
        $rows = [];
        if (!$codes) {
            $lines[] = "<blockquote>هنوز کد تخفیفی برای این محصول ساخته نشده است.</blockquote>";
        } else {
            foreach ($codes as $c) {
                $st = pdisc_status($c);
                $dot = $st === 'active' ? '🟢' : '🔴';
                $lim = (int) $c['limit_total'] > 0 ? "{$c['used_count']}/{$c['limit_total']}" : (string) $c['used_count'];
                $valLbl = pdisc_value_label($c, $cur);
                $btnLbl = "{$dot} {$c['code']} · {$valLbl} · {$lim}";
                $rows[] = [['text' => $btnLbl, 'callback_data' => 'pdadm|view|' . (int) $c['id'], 'style' => $st === 'active' ? 'success' : '']];
            }
            $lines[] = "تعداد کدها: <b>" . count($codes) . "</b>";
        }
        $tok = pdisc_product_cb_token($codeProduct, $pmap);
        $rows[] = [['text' => $atx['addCodeBtn'] ?? '➕ افزودن کد تخفیف جدید', 'callback_data' => "pdadm|add|{$tok}", 'style' => 'primary']];
        $rows[] = [['text' => '🔙 بازگشت به لیست محصولات', 'callback_data' => 'pdadm|hub|0', 'style' => 'danger']];
        return [implode("\n", $lines), json_encode(['inline_keyboard' => $rows])];
    }

    function pdisc_admin_view_payload(int $id): ?array
    {
        $c = pdisc_get($id);
        if (!$c) {
            return null;
        }
        $atx = pdisc_admin_tx();
        $pmap = pdisc_product_map();
        $cp = (string) $c['code_product'];
        $prodName = $cp === 'all' ? ($atx['allProducts'] ?? 'همه محصولات') : ($pmap[$cp]['name_product'] ?? $cp);
        $cur = $cp === 'all' ? null : ($pmap[$cp]['currency'] ?? null);
        $st = pdisc_status($c);
        $lim = (int) $c['limit_total'] > 0 ? "{$c['used_count']} / {$c['limit_total']}" : "{$c['used_count']} / نامحدود";
        $perUser = (int) $c['limit_per_user'] > 0 ? "{$c['limit_per_user']} بار" : 'نامحدود';

        $langLbl = ['all' => 'همه زبان‌ها', 'fa' => '🇮🇷 فارسی', 'en' => '🇬🇧 English'][(string) ($c['lang'] ?? 'all')] ?? 'همه زبان‌ها';
        $tok = pdisc_product_cb_token($cp, $pmap);
        $text = "🎟 <b>کد تخفیف: <code>" . htmlspecialchars($c['code']) . "</code></b>\n"
            . "➖➖➖➖➖➖➖➖➖➖\n"
            . "📦 محصول: <b>" . htmlspecialchars($prodName) . "</b>\n"
            . "📊 وضعیت: <b>" . pdisc_status_label($st, $atx) . "</b>\n"
            . "💰 مقدار تخفیف: <b>" . pdisc_value_label($c, $cur) . "</b> (" . (($c['mode'] ?? 'percent') === 'fixed' ? 'مبلغ ثابت' : 'درصدی') . ")\n"
            . "🔢 استفاده کل: <b>{$lim}</b>\n"
            . "👤 سهمیه هر کاربر: <b>{$perUser}</b>\n"
            . "⏳ انقضا: <b>" . pdisc_expiry_label((int) $c['expiry'], 'fa') . "</b>\n"
            . "🎯 محدوده: <b>" . pdisc_scope_label((string) $c['apply_scope'], $atx) . "</b>\n"
            . "👥 سطح کاربر: <b>" . pdisc_agent_label((string) $c['agent_scope'], $atx) . "</b>\n"
            . "🌐 زبان مجاز: <b>{$langLbl}</b>\n"
            . "🥇 فقط خرید اول: <b>" . (!empty($c['first_buy_only']) ? 'بله ✅' : 'خیر') . "</b>";

        $togText = !empty($c['enabled']) ? '🔴 غیرفعال کردن' : '🟢 فعال کردن';
        $togStyle = !empty($c['enabled']) ? 'danger' : 'success';
        $kb = json_encode(['inline_keyboard' => [
            [['text' => $togText, 'callback_data' => "pdadm|tog|{$id}", 'style' => $togStyle]],
            [
                ['text' => (!empty($c['first_buy_only']) ? '✅' : '❌') . ' فقط خرید اول', 'callback_data' => "pdadm|firstbuy|{$id}"],
                ['text' => '👥 تغییر سطح کاربر', 'callback_data' => "pdadm|agent|{$id}"],
            ],
            [
                ['text' => '🌐 تغییر زبان مجاز', 'callback_data' => "pdadm|lang|{$id}"],
                ['text' => '🔁 ریست شمارنده', 'callback_data' => "pdadm|rstask|{$id}"],
            ],
            [['text' => '🗑 حذف این کد', 'callback_data' => "pdadm|delask|{$id}", 'style' => 'danger']],
            [['text' => '🔙 بازگشت به محصول', 'callback_data' => "pdadm|prod|{$tok}"]],
        ]]);
        return [$text, $kb];
    }

    function pdisc_admin_dispatch(): bool
    {
        global $user, $from_id, $datain, $text, $message_id, $callback_query_id, $adminrulecheck, $btpromptcancel;
        if (!is_array($adminrulecheck) || ($adminrulecheck['rule'] ?? '') !== 'administrator') {
            return false;
        }
        $atx = pdisc_admin_tx();
        $btnLabel = $atx['btn'] ?? '🎟 کد تخفیف محصولات';
        $step = (string) ($user['step'] ?? '');

        if ($text === $btnLabel) {
            step('home', $from_id);
            [$cap, $kb] = pdisc_admin_hub_payload(0);
            sendmessage($from_id, $cap, $kb, 'HTML');
            return true;
        }

        if (is_string($datain) && preg_match('/^pdadm\|([a-z]+)\|(.+)$/', $datain, $m)) {
            $act = $m[1];
            $arg = $m[2];
            if ($act === 'close') {
                step('home', $from_id);
                deletemessage($from_id, $message_id);
                return true;
            }
            if ($act === 'mastertoggle') {
                pdisc_set_enabled(!pdisc_is_enabled());
                [$cap, $kb] = pdisc_admin_hub_payload(0);
                Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
                return true;
            }
            if ($act === 'hub') {
                step('home', $from_id);
                [$cap, $kb] = pdisc_admin_hub_payload((int) $arg);
                Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
                return true;
            }
            if ($act === 'prod') {
                step('home', $from_id);
                $resolvedCp = pdisc_resolve_cb_product($arg);
                [$cap, $kb] = pdisc_admin_product_payload($resolvedCp);
                Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
                return true;
            }
            if ($act === 'view') {
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                } else {
                    telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'این کد دیگر وجود ندارد.', 'show_alert' => true]);
                }
                return true;
            }
            if ($act === 'tog') {
                pdisc_toggle((int) $arg);
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            if ($act === 'firstbuy') {
                $row = pdisc_get((int) $arg);
                if ($row) {
                    pdisc_update((int) $arg, ['first_buy_only' => empty($row['first_buy_only']) ? 1 : 0]);
                }
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            if ($act === 'agent') {
                $row = pdisc_get((int) $arg);
                if ($row) {
                    $cycle = ['all' => 'f', 'f' => 'n', 'n' => 'n2', 'n2' => 'all'];
                    $next = $cycle[(string) ($row['agent_scope'] ?? 'all')] ?? 'all';
                    pdisc_update((int) $arg, ['agent_scope' => $next]);
                }
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            if ($act === 'lang') {
                $row = pdisc_get((int) $arg);
                if ($row) {
                    $cycle = ['all' => 'fa', 'fa' => 'en', 'en' => 'all'];
                    $next = $cycle[(string) ($row['lang'] ?? 'all')] ?? 'fa';
                    pdisc_update((int) $arg, ['lang' => $next]);
                }
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            if ($act === 'rstask') {
                $id = (int) $arg;
                $row = pdisc_get($id);
                if ($row) {
                    $kb = json_encode(['inline_keyboard' => [
                        [['text' => '✅ بله، شمارنده صفر شود', 'callback_data' => "pdadm|rst|{$id}", 'style' => 'danger']],
                        [['text' => '🔙 انصراف', 'callback_data' => "pdadm|view|{$id}"]],
                    ]]);
                    Editmessagetext($from_id, $message_id, "⚠️ شمارنده استفاده کد <code>" . htmlspecialchars((string) $row['code']) . "</code> صفر شود؟", $kb, 'HTML');
                }
                return true;
            }
            if ($act === 'rst') {
                pdisc_reset_usage((int) $arg);
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'شمارنده استفاده این کد صفر شد ✅', 'show_alert' => true]);
                $payload = pdisc_admin_view_payload((int) $arg);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            if ($act === 'delask') {
                $id = (int) $arg;
                $row = pdisc_get($id);
                if ($row) {
                    $kb = json_encode(['inline_keyboard' => [
                        [['text' => '🗑 بله، حذف شود', 'callback_data' => "pdadm|del|{$id}", 'style' => 'danger']],
                        [['text' => '🔙 انصراف', 'callback_data' => "pdadm|view|{$id}"]],
                    ]]);
                    Editmessagetext($from_id, $message_id, "⚠️ کد تخفیف <code>" . htmlspecialchars((string) $row['code']) . "</code> برای همیشه حذف شود؟", $kb, 'HTML');
                }
                return true;
            }
            if ($act === 'del') {
                $row = pdisc_get((int) $arg);
                $cp = $row ? (string) $row['code_product'] : 'all';
                pdisc_delete((int) $arg);
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'کد تخفیف حذف شد 🗑']);
                [$cap, $kb] = pdisc_admin_product_payload($cp);
                Editmessagetext($from_id, $message_id, $cap, $kb, 'HTML');
                return true;
            }
            if ($act === 'add') {
                $resolvedCp = pdisc_resolve_cb_product($arg);
                $draft = ['code_product' => $resolvedCp, 'cb_tok' => $arg, 'msg_id' => (int) $message_id];
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_code', $from_id);
                Editmessagetext($from_id, $message_id, "🎟 <b>ساخت کد تخفیف جدید</b>\n\nنام کد را بفرستید (فقط حروف انگلیسی، عدد، <code>-</code> و <code>_</code> — بین ۲ تا ۳۲ کاراکتر):", json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "pdadm|prod|{$arg}", 'style' => 'danger']]]]), 'HTML');
                return true;
            }
            if ($act === 'mode' && $step === 'pdadm_mode') {
                $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
                $draft['mode'] = $arg === 'fixed' ? 'fixed' : 'percent';
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_value', $from_id);
                $tok = (string) ($draft['cb_tok'] ?? 'all');
                $hint = $draft['mode'] === 'fixed' ? 'مبلغ ثابت تخفیف را به عدد بفرستید:' : 'درصد تخفیف را بین ۱ تا ۱۰۰ بفرستید:';
                Editmessagetext($from_id, $message_id, "💰 {$hint}", json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "pdadm|prod|{$tok}", 'style' => 'danger']]]]), 'HTML');
                return true;
            }
            if ($act === 'scope' && $step === 'pdadm_scope') {
                $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
                $draft['apply_scope'] = in_array($arg, ['buy', 'renew', 'both'], true) ? $arg : 'both';
                [$ok, $res] = pdisc_add($draft);
                step('home', $from_id);
                if (!$ok) {
                    $errMap = ['duplicate' => 'این کد برای این محصول قبلاً ثبت شده است.', 'invalid_code' => 'فرمت کد نامعتبر است.', 'invalid_value' => 'مقدار تخفیف نامعتبر است.', 'percent_max' => 'درصد نباید بیشتر از ۱۰۰ باشد.'];
                    Editmessagetext($from_id, $message_id, '❌ ' . ($errMap[$res] ?? 'خطا در ذخیره کد.'), json_encode(['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'pdadm|prod|' . ($draft['code_product'] ?? 'all')]]]]), 'HTML');
                    return true;
                }
                $payload = pdisc_admin_view_payload((int) $res);
                if ($payload) {
                    Editmessagetext($from_id, $message_id, "✅ <b>کد تخفیف با موفقیت ساخته شد!</b>\n\n" . $payload[0], $payload[1], 'HTML');
                }
                return true;
            }
            return true;
        }

        // Wizard text steps
        if (strpos($step, 'pdadm_') === 0 && $datain === '') {
            $draft = json_decode((string) ($user['Processing_value'] ?? ''), true) ?: [];
            $cp = (string) ($draft['code_product'] ?? 'all');
            $backKb = json_encode(['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => "pdadm|prod|{$cp}", 'style' => 'danger']]]]);

            if ($step === 'pdadm_code') {
                $code = pdisc_normalize_code((string) $text);
                if (!pdisc_valid_code_format($code)) {
                    sendmessage($from_id, '❌ فرمت کد نامعتبر است. فقط حروف انگلیسی، عدد، خط تیره و آندرلاین (۲ تا ۳۲ کاراکتر):', $backKb, 'HTML');
                    return true;
                }
                $draft['code'] = $code;
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_mode', $from_id);
                $kb = json_encode(['inline_keyboard' => [
                    [
                        ['text' => '٪ درصدی', 'callback_data' => 'pdadm|mode|percent', 'style' => 'primary'],
                        ['text' => '💰 مبلغ ثابت', 'callback_data' => 'pdadm|mode|fixed', 'style' => 'primary'],
                    ],
                    [['text' => '❌ انصراف', 'callback_data' => "pdadm|prod|{$cp}", 'style' => 'danger']],
                ]]);
                sendmessage($from_id, "کد <code>{$code}</code> انتخاب شد.\nنوع تخفیف را انتخاب کنید:", $kb, 'HTML');
                return true;
            }
            if ($step === 'pdadm_value') {
                $val = trim((string) $text);
                if (!is_numeric($val) || (float) $val <= 0 || (($draft['mode'] ?? 'percent') === 'percent' && (float) $val > 100)) {
                    sendmessage($from_id, '❌ مقدار نامعتبر است. عدد مثبت وارد کنید (برای درصد حداکثر ۱۰۰):', $backKb, 'HTML');
                    return true;
                }
                $draft['value'] = (float) $val;
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_total', $from_id);
                sendmessage($from_id, '🔢 حداکثر تعداد استفاده کل این کد؟ (<code>0</code> = نامحدود)', $backKb, 'HTML');
                return true;
            }
            if ($step === 'pdadm_total') {
                $n = trim((string) $text);
                if (!ctype_digit($n)) {
                    sendmessage($from_id, '❌ فقط عدد صحیح (۰ یا بیشتر) ارسال کنید:', $backKb, 'HTML');
                    return true;
                }
                $draft['limit_total'] = (int) $n;
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_peruser', $from_id);
                sendmessage($from_id, '👤 هر کاربر چند بار بتواند استفاده کند؟ (<code>0</code> = نامحدود، مثلاً <code>1</code>)', $backKb, 'HTML');
                return true;
            }
            if ($step === 'pdadm_peruser') {
                $n = trim((string) $text);
                if (!ctype_digit($n)) {
                    sendmessage($from_id, '❌ فقط عدد صحیح (۰ یا بیشتر) ارسال کنید:', $backKb, 'HTML');
                    return true;
                }
                $draft['limit_per_user'] = (int) $n;
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_days', $from_id);
                sendmessage($from_id, '⏳ چند روز اعتبار داشته باشد؟ (<code>0</code> = بدون انقضا)', $backKb, 'HTML');
                return true;
            }
            if ($step === 'pdadm_days') {
                $n = trim((string) $text);
                if (!ctype_digit($n)) {
                    sendmessage($from_id, '❌ فقط عدد صحیح (۰ یا بیشتر) ارسال کنید:', $backKb, 'HTML');
                    return true;
                }
                $draft['expiry'] = (int) $n > 0 ? time() + ((int) $n * 86400) : 0;
                update('user', 'Processing_value', json_encode($draft), 'id', $from_id);
                step('pdadm_scope', $from_id);
                $kb = json_encode(['inline_keyboard' => [
                    [
                        ['text' => '🛒 فقط خرید', 'callback_data' => 'pdadm|scope|buy'],
                        ['text' => '🔄 فقط تمدید', 'callback_data' => 'pdadm|scope|renew'],
                    ],
                    [['text' => '✅ خرید و تمدید (هر دو)', 'callback_data' => 'pdadm|scope|both', 'style' => 'success']],
                    [['text' => '❌ انصراف', 'callback_data' => "pdadm|prod|{$cp}", 'style' => 'danger']],
                ]]);
                sendmessage($from_id, '🎯 این کد تخفیف روی چه سفارش‌هایی اعمال شود؟', $kb, 'HTML');
                return true;
            }
        }

        return false;
    }
}

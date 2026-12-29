<?php
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../jdf.php';

$textbotlang = languagechange();
$setting = select("setting", "*", null, null, "select");

//________________[ Nightly Daily Report (23:45 Asia/Tehran) ]________________
$midnight_time = date("H:i");
$topicRow = select("topicid", "idreport", "report", "reportnight", "select");
$reportnight = is_array($topicRow) ? ($topicRow['idreport'] ?? null) : null;

if ($midnight_time === "23:45" && !empty($setting['Channel_Report'])) {
    if (function_exists('wallet_ensure_schema')) {
        wallet_ensure_schema();
    }
    $fromTs = (int) strtotime('today 00:00:00');
    $toTs = (int) strtotime('today 23:59:59');
    $dtFrom = date('Y/m/d H:i:s', $fromTs);
    $dtTo = date('Y/m/d H:i:s', $toTs);
    $testName = (string) ($textbotlang['common']['labels']['testServiceName'] ?? $textbotlang['Admin']['adminphp']['db_test_service_name'] ?? '');
    $jalaliDay = function_exists('jdate') ? jdate('Y/m/d', $fromTs, '', 'Asia/Tehran', 'en') : date('Y/m/d', $fromTs);

    $sdOne = function (string $sql, array $params = []) use ($pdo): array {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    $paidInv = "LOWER(COALESCE(i.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin')";
    $invTime = "i.time_sell REGEXP '^[0-9]+$' AND CAST(i.time_sell AS UNSIGNED) BETWEEN ? AND ?";
    $soTime = "((s.time REGEXP '^[0-9]+$' AND CAST(s.time AS UNSIGNED) BETWEEN ? AND ?) OR (s.time NOT REGEXP '^[0-9]+$' AND s.time BETWEEN ? AND ?))";
    $tzOff = (int) date('Z');
    $paySecExpr = "(CASE WHEN p.time REGEXP '^[0-9]+$' THEN CAST(p.time AS UNSIGNED) ELSE TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', STR_TO_DATE(p.time, '%Y/%m/%d %H:%i:%s')) - {$tzOff} END)";

    $gwNames = [
        'cart to cart' => $textbotlang['textbot']['cartToCart'] ?? 'کارت‌به‌کارت',
        'aqayepardakht' => $textbotlang['textbot']['aqayePardakht'] ?? 'آقای پرداخت',
        'zarinpal' => $textbotlang['textbot']['zarinPal'] ?? 'زرین‌پال',
        'plisio' => $textbotlang['textbot']['nowPayment'] ?? 'پلیسیو',
        'arze digital offline' => $textbotlang['textbot']['nowPaymentTron'] ?? 'ارز دیجیتال آفلاین',
        'Currency Rial 1' => $textbotlang['textbot']['iranPay2'] ?? 'درگاه ریالی ۱',
        'Currency Rial 2' => $textbotlang['textbot']['iranPay3'] ?? 'درگاه ریالی ۲',
        'Currency Rial 3' => $textbotlang['textbot']['iranPay1'] ?? 'درگاه ریالی ۳',
        'paymentnotverify' => $textbotlang['textbot']['paymentNotVerify'] ?? 'پرداخت بدون احراز',
        'Star Telegram' => $textbotlang['textbot']['starTelegram'] ?? 'استارز تلگرام',
        'USDT-BEP20' => $textbotlang['textbot']['usdtbepPayment'] ?? 'USDT-BEP20',
        'TON' => 'TON',
        'TRX' => 'TRX',
        'frenzyex' => 'FrenzyEx',
        'FrenzyEx' => 'FrenzyEx',
        'tronado' => 'Tronado',
        'Tronado' => 'Tronado',
        'hooshpay' => 'HooshPay',
        'HooshPay' => 'HooshPay',
    ];

    $buildLangSummary = function (string $lang) use ($pdo, $sdOne, $fromTs, $toTs, $dtFrom, $dtTo, $testName, $paidInv, $invTime, $soTime, $paySecExpr, $gwNames): array {
        $cur = function_exists('currency_for_lang') ? currency_for_lang($lang) : ($lang === 'en' ? 'USD' : 'IRT');
        [$iw, $ip] = function_exists('stats_lang_where') ? stats_lang_where($lang, 'i') : ['1=1', []];
        [$bw, $bp] = function_exists('stats_lang_where') ? stats_lang_where($lang, 'i', false) : ['1=1', []];
        [$sw, $sp] = function_exists('stats_lang_where') ? stats_lang_where($lang, 's', false) : ['1=1', []];
        [$pw, $pp] = function_exists('stats_lang_where') ? stats_lang_where($lang, 'p') : ['1=1', []];
        [$uw, $up] = function_exists('user_lang_where') ? user_lang_where($lang) : ['1=1', []];

        $orders = $sdOne(
            "SELECT COUNT(*) c,
                    COALESCE(SUM(CAST(i.price_product AS DECIMAL(18,2))), 0) s,
                    COALESCE(SUM(CASE WHEN i.Volume REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(i.Volume AS DECIMAL(18,2)) ELSE 0 END), 0) gb
             FROM invoice i
             WHERE {$invTime} AND {$paidInv} AND i.name_product != ? AND {$iw}",
            array_merge([$fromTs, $toTs, $testName], $ip)
        );
        $buyersCount = (int) ($sdOne(
            "SELECT COUNT(DISTINCT i.id_user) c FROM invoice i WHERE {$invTime} AND {$paidInv} AND i.name_product != ? AND {$bw}",
            array_merge([$fromTs, $toTs, $testName], $bp)
        )['c'] ?? 0);
        $testsCount = (int) ($sdOne(
            "SELECT COUNT(*) c FROM invoice i WHERE {$invTime} AND i.name_product = ? AND {$iw}",
            array_merge([$fromTs, $toTs, $testName], $ip)
        )['c'] ?? 0);
        $newUsers = (int) ($sdOne(
            "SELECT COUNT(*) c FROM user WHERE register REGEXP '^[0-9]+$' AND CAST(register AS UNSIGNED) BETWEEN ? AND ? AND {$uw}",
            array_merge([$fromTs, $toTs], $up)
        )['c'] ?? 0);

        $other = [];
        $otherSum = 0.0;
        foreach (['extend_user', 'extra_user', 'extra_time_user', 'change_location'] as $type) {
            $paid = $type === 'extend_user' ? " AND LOWER(COALESCE(s.status, '')) != 'unpaid'" : '';
            $r = $sdOne(
                "SELECT COUNT(*) c, COALESCE(SUM(CAST(s.price AS DECIMAL(18,2))), 0) s
                 FROM service_other s
                 WHERE {$soTime} AND s.type = ?{$paid} AND {$sw}",
                array_merge([$fromTs, $toTs, $dtFrom, $dtTo, $type], $sp)
            );
            $other[$type] = $r;
            $otherSum += (float) ($r['s'] ?? 0);
        }

        $payRows = [];
        $depCount = 0;
        $depSum = 0.0;
        try {
            $pst = $pdo->prepare(
                "SELECT p.Payment_Method m, COUNT(*) c, COALESCE(SUM(CAST(p.price AS DECIMAL(18,2))), 0) s
                 FROM Payment_report p
                 WHERE LOWER(COALESCE(p.payment_Status, '')) IN ('paid', 'success')
                   AND p.Payment_Method NOT IN ('add balance by admin', 'low balance by admin')
                   AND {$paySecExpr} BETWEEN ? AND ?
                   AND {$pw}
                 GROUP BY p.Payment_Method
                 ORDER BY s DESC"
            );
            $pst->execute(array_merge([$fromTs, $toTs], $pp));
            $payRows = $pst->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($payRows as $pr) {
                $depCount += (int) ($pr['c'] ?? 0);
                $depSum += (float) ($pr['s'] ?? 0);
            }
        } catch (Throwable $e) {
            error_log('statusday pay: ' . $e->getMessage());
        }

        $orderSum = (float) ($orders['s'] ?? 0);
        $totalRev = $orderSum + $otherSum;
        $hasActivity = ((int) ($orders['c'] ?? 0) > 0) || $otherSum > 0 || $depCount > 0 || $newUsers > 0 || $testsCount > 0;

        return [
            'lang' => $lang,
            'cur' => $cur,
            'orders' => $orders,
            'buyers' => $buyersCount,
            'tests' => $testsCount,
            'new_users' => $newUsers,
            'other' => $other,
            'order_sum' => $orderSum,
            'total_rev' => $totalRev,
            'sold_gb' => round((float) ($orders['gb'] ?? 0), 1),
            'pay_rows' => $payRows,
            'dep_count' => $depCount,
            'dep_sum' => $depSum,
            'has_activity' => $hasActivity,
        ];
    };

    $fmtMoney = function (float $amt, string $cur): string {
        if (function_exists('money')) {
            return money($amt, $cur);
        }
        return number_format($amt) . ' ' . $cur;
    };

    // 1) Main Daily Summary — separated by language/currency (never mixes Toman & USD)
    $faStats = $buildLangSummary('fa');
    $enStats = $buildLangSummary('en');

    $renderBlock = function (array $st, string $titleLine) use ($fmtMoney, $gwNames, $fromTs, $toTs): array {
        $cur = $st['cur'];
        $lines = [
            $titleLine,
            '━━━━━━━━━━━━━━━━━━',
            '💰 <b>جمع کل درآمد امروز:</b> <code>' . $fmtMoney($st['total_rev'], $cur) . '</code>',
            '🛍 <b>سفارش‌های جدید:</b> <code>' . number_format((int) ($st['orders']['c'] ?? 0)) . '</code> عدد — <code>' . $fmtMoney($st['order_sum'], $cur) . "</code> (<code>{$st['sold_gb']} GB</code>)",
            '🔄 <b>تمدیدها:</b> <code>' . number_format((int) ($st['other']['extend_user']['c'] ?? 0)) . '</code> عدد — <code>' . $fmtMoney((float) ($st['other']['extend_user']['s'] ?? 0), $cur) . '</code>',
            '📦 <b>حجم اضافه:</b> <code>' . number_format((int) ($st['other']['extra_user']['c'] ?? 0)) . '</code> عدد — <code>' . $fmtMoney((float) ($st['other']['extra_user']['s'] ?? 0), $cur) . '</code>',
            '⏱ <b>زمان اضافه:</b> <code>' . number_format((int) ($st['other']['extra_time_user']['c'] ?? 0)) . '</code> عدد — <code>' . $fmtMoney((float) ($st['other']['extra_time_user']['s'] ?? 0), $cur) . '</code>',
            '📍 <b>تغییر لوکیشن:</b> <code>' . number_format((int) ($st['other']['change_location']['c'] ?? 0)) . '</code> عدد — <code>' . $fmtMoney((float) ($st['other']['change_location']['s'] ?? 0), $cur) . '</code>',
            '',
            "👥 <b>کاربران جدید:</b> <code>{$st['new_users']}</code> نفر | 🛒 <b>خریداران امروز:</b> <code>{$st['buyers']}</code> نفر",
            "🧪 <b>اکانت‌های تست:</b> <code>{$st['tests']}</code> عدد",
            '',
            "💳 <b>واریزی‌های موفق امروز:</b> <code>{$st['dep_count']}</code> مورد — <code>" . $fmtMoney($st['dep_sum'], $cur) . '</code>',
        ];
        foreach ($st['pay_rows'] as $g) {
            $gName = htmlspecialchars((string) ($gwNames[$g['m']] ?? $g['m']));
            $lines[] = "  ▫️ {$gName}: <code>" . number_format((int) $g['c']) . '</code> مورد — <code>' . $fmtMoney((float) $g['s'], $cur) . '</code>';
        }
        if (function_exists('payg_stats_line')) {
            $pgLine = trim((string) payg_stats_line($st['lang'], $fromTs, $toTs));
            if ($pgLine !== '') {
                $lines[] = '';
                $lines[] = $pgLine;
            }
        }
        return $lines;
    };

    $lines = $renderBlock($faStats, "📊 <b>گزارش جامع روزانه ربات (🇮🇷 فارسی)</b> — <code>{$jalaliDay}</code>");
    if ($enStats['has_activity']) {
        $lines[] = '';
        $lines = array_merge($lines, $renderBlock($enStats, "🌍 <b>بخش انگلیسی (🇺🇸 USD)</b> — <code>{$jalaliDay}</code>"));
    }
    $textReport = implode("\n", $lines);

    // 2) Top Resellers Today (grouped per user & currency so currencies never mix)
    $topAgentsStmt = $pdo->prepare(
        "SELECT u.id, u.username, COALESCE(NULLIF(i.currency, ''), 'IRT') AS cur,
                COALESCE(SUM(CAST(i.price_product AS DECIMAL(18,2))), 0) AS total_spent,
                COALESCE(SUM(CASE WHEN i.Volume REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(i.Volume AS DECIMAL(18,2)) ELSE 0 END), 0) AS total_gb
         FROM user u
         INNER JOIN invoice i ON i.id_user = u.id
         WHERE u.agent IN ('n', 'n2')
           AND {$invTime}
           AND {$paidInv}
           AND i.name_product != ?
         GROUP BY u.id, u.username, cur
         ORDER BY total_gb DESC, total_spent DESC
         LIMIT 5"
    );
    $topAgentsStmt->execute([$fromTs, $toTs, $testName]);
    $listAgents = $topAgentsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $agentLines = ["👑 <b>پرفروش‌ترین نمایندگان امروز</b> — <code>{$jalaliDay}</code>", '━━━━━━━━━━━━━━━━━━'];
    if (!$listAgents) {
        $agentLines[] = 'امروز فروش نمایندگی ثبت نشده است.';
    } else {
        foreach ($listAgents as $idx => $ag) {
            $uname = trim((string) ($ag['username'] ?? ''));
            $who = ($uname !== '' && !in_array(strtolower($uname), ['none', 'not_username'], true)) ? '@' . htmlspecialchars($uname) : '<code>' . htmlspecialchars((string) $ag['id']) . '</code>';
            $gb = round((float) ($ag['total_gb'] ?? 0), 1);
            $agCur = (string) ($ag['cur'] ?? 'IRT');
            $agentLines[] = ($idx + 1) . ". {$who} — <code>" . $fmtMoney((float) $ag['total_spent'], $agCur) . "</code> (<code>{$gb} GB</code>)";
        }
    }
    $textAgent = implode("\n", $agentLines);

    // 3) Per-Panel Sales (per currency) + Today's Top Ad Campaigns
    $panels = select("marzban_panel", "*", null, null, "fetchAll") ?: [];
    $panelLines = ["🧩 <b>گزارش فروش پنل‌ها امروز</b> — <code>{$jalaliDay}</code>", '━━━━━━━━━━━━━━━━━━'];
    foreach ($panels as $panel) {
        $pName = (string) ($panel['name_panel'] ?? '');
        if ($pName === '') {
            continue;
        }
        $pst = $pdo->prepare(
            "SELECT COALESCE(NULLIF(i.currency, ''), 'IRT') AS cur,
                    COUNT(*) c,
                    COALESCE(SUM(CAST(i.price_product AS DECIMAL(18,2))), 0) s,
                    COALESCE(SUM(CASE WHEN i.Volume REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(i.Volume AS DECIMAL(18,2)) ELSE 0 END), 0) gb
             FROM invoice i
             WHERE {$invTime} AND {$paidInv} AND i.Service_location = ? AND i.name_product != ?
             GROUP BY cur"
        );
        $pst->execute([$fromTs, $toTs, $pName, $testName]);
        $pRows = $pst->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$pRows) {
            $panelLines[] = '▫️ <b>' . htmlspecialchars($pName) . ':</b> <code>0</code> سفارش';
        } else {
            $totC = 0;
            $totGb = 0.0;
            $revParts = [];
            foreach ($pRows as $pr) {
                $totC += (int) ($pr['c'] ?? 0);
                $totGb += (float) ($pr['gb'] ?? 0);
                $revParts[] = '<code>' . $fmtMoney((float) ($pr['s'] ?? 0), (string) ($pr['cur'] ?? 'IRT')) . '</code>';
            }
            $panelLines[] = '▫️ <b>' . htmlspecialchars($pName) . ':</b> <code>' . $totC . '</code> سفارش — ' . implode(' + ', $revParts) . ' (<code>' . round($totGb, 1) . ' GB</code>)';
        }
    }

    // Active campaign conversions today (only if campaign tracking is enabled)
    if (function_exists('camp_is_enabled') && camp_is_enabled()) {
        try {
            $campStmt = $pdo->prepare(
                "SELECT u.source_campaign slug, COUNT(DISTINCT u.id) new_u,
                        COALESCE(SUM(CASE WHEN {$paidInv} AND i.name_product != ? AND {$invTime} AND COALESCE(NULLIF(i.currency, ''), 'IRT') = 'IRT' THEN CAST(i.price_product AS DECIMAL(18,2)) ELSE 0 END), 0) rev_irt,
                        COALESCE(SUM(CASE WHEN {$paidInv} AND i.name_product != ? AND {$invTime} AND i.currency = 'USD' THEN CAST(i.price_product AS DECIMAL(18,2)) ELSE 0 END), 0) rev_usd
                 FROM user u
                 LEFT JOIN invoice i ON i.id_user = u.id
                 WHERE u.source_campaign IS NOT NULL AND u.source_campaign != ''
                   AND u.register REGEXP '^[0-9]+$' AND CAST(u.register AS UNSIGNED) BETWEEN ? AND ?
                 GROUP BY u.source_campaign
                 ORDER BY new_u DESC, rev_irt DESC
                 LIMIT 5"
            );
            $campStmt->execute([$testName, $fromTs, $toTs, $testName, $fromTs, $toTs, $fromTs, $toTs]);
            $campRows = $campStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($campRows) {
                $panelLines[] = '';
                $panelLines[] = '📈 <b>کمپین‌های فعال امروز:</b>';
                foreach ($campRows as $cr) {
                    $cParts = [];
                    if ((float) ($cr['rev_irt'] ?? 0) > 0 || (float) ($cr['rev_usd'] ?? 0) <= 0) {
                        $cParts[] = '<code>' . $fmtMoney((float) ($cr['rev_irt'] ?? 0), 'IRT') . '</code>';
                    }
                    if ((float) ($cr['rev_usd'] ?? 0) > 0) {
                        $cParts[] = '<code>' . $fmtMoney((float) ($cr['rev_usd'] ?? 0), 'USD') . '</code>';
                    }
                    $panelLines[] = '  ▫️ <code>' . htmlspecialchars((string) $cr['slug']) . '</code>: <code>' . (int) $cr['new_u'] . '</code> کاربر — ' . implode(' + ', $cParts);
                }
            }
        } catch (Throwable $e) {
            // source_campaign column may not exist on older DBs yet
        }
    }
    $textPanel = implode("\n", $panelLines);

    foreach ([$textAgent, $textReport, $textPanel] as $msgText) {
        $payload = [
            'chat_id' => $setting['Channel_Report'],
            'text' => $msgText,
            'parse_mode' => 'HTML',
        ];
        if (!empty($reportnight)) {
            $payload['message_thread_id'] = $reportnight;
        }
        telegram('sendmessage', $payload);
    }
}

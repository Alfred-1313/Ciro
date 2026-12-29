<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/langsync.php';
require_once __DIR__ . '/inc/daterange.php';
require_auth();

// a language tab ('' = all): its users, orders and payments, the way the bot's 📊 splits them
$lang = web_lang_pick('lang', '');
[$uw, $up] = $lang !== '' ? user_lang_where($lang) : ['1 = 1', []];
[$iw, $ip] = $lang !== '' ? stats_lang_where($lang, 'i') : ['1 = 1', []];
[$pw, $pp] = $lang !== '' ? stats_lang_where($lang, 'p') : ['1 = 1', []];

// 🗓 the time filter (?range=...): the figures and the recent lists of that range
$dr = dr_read();
$dpU = $dpI = $dpP = [];
$drU = dr_cond($dr, dr_secs('register'), $dpU);
$drI = dr_cond($dr, dr_secs('i.time_sell'), $dpI);
$drP = dr_cond($dr, dr_pay_secs('p.time'), $dpP);

// 🧹 a figure the owner started over (cleanup.php): counted from that moment on,
// nothing deleted. One moment for every language tab.
$baseRev = clean_stat_base('rev');
$baseAct = clean_stat_base('act');
$baseTx = clean_stat_base('tx');
$revFrom = $baseRev > 0 ? ' AND ' . dr_secs('i.time_sell') . ' > ' . $baseRev : '';
$actFrom = $baseAct > 0 ? ' AND ' . dr_secs('i.time_sell') . ' > ' . $baseAct : '';
$txFrom = $baseTx > 0 ? ' AND ' . dr_pay_secs('p.time') . ' > ' . $baseTx : '';

$totalUsers = 0;
$newToday = 0;
$newInRange = 0;
$txInRange = 0;
$txPaidSum = [];
$totalRevenue = [];
$ordersRevenue = [];
$otherRevenue = [];
$ordersCountRange = 0;
$renewCountRange = 0;
$soldGbRange = 0.0;
$activeNow = 0;
$pendingPay = 0;
$txToday = 0;
$langCounts = [];
$testProdName = (string) ($textbotlang['common']['labels']['testServiceName'] ?? '');

try {
    $totalUsers = db_count($pdo, "SELECT COUNT(*) FROM user WHERE $uw", $up);
    $newToday = db_count($pdo, "SELECT COUNT(*) FROM user WHERE " . dr_secs('register') . " >= ? AND $uw", array_merge([strtotime('today')], $up));
    if ($dr['active']) {
        $newInRange = db_count($pdo, "SELECT COUNT(*) FROM user WHERE $drU AND $uw", array_merge($dpU, $up));
    }
    $cnt = um_lang_counts();
    $langCounts = ['' => $cnt['total']] + array_intersect_key($cnt, array_flip(panel_langs()));
} catch (Exception $e) {
}

try {
    $paidInvSql = "LOWER(COALESCE(i.Status, '')) NOT IN ('unpaid', 'unpiad', 'removebyadmin') AND i.name_product != ?";
    $ordersRevenue = web_sum_by_currency(
        "SELECT COALESCE(SUM(CAST(i.price_product AS DECIMAL(18,2))),0) FROM invoice i WHERE {$paidInvSql}" . $revFrom . ($drI !== '' ? " AND $drI" : '') . " AND {lang}",
        array_merge([$testProdName], $dpI),
        'i',
        $lang
    );
    // Include paid renewals, extra volume, extra time & location changes in revenue
    $dpS = [];
    $drS = dr_cond($dr, dr_pay_secs('s.time'), $dpS);
    $revFromS = $baseRev > 0 ? ' AND ' . dr_pay_secs('s.time') . ' > ' . $baseRev : '';
    foreach ($lang !== '' ? [$lang] : panel_langs() as $sl) {
        [$sw, $sp] = stats_lang_where($sl, 's', false);
        $sCode = currency_for_lang($sl);
        $sVal = (float) db_query(
            $pdo,
            "SELECT COALESCE(SUM(CAST(s.price AS DECIMAL(18,2))),0) FROM service_other s WHERE s.type IN ('extend_user','extra_user','extra_time_user','change_location') AND (s.type != 'extend_user' OR LOWER(COALESCE(s.status, '')) != 'unpaid')" . $revFromS . ($drS !== '' ? " AND $drS" : '') . " AND $sw",
            array_merge($dpS, $sp)
        )->fetchColumn();
        $otherRevenue[$sCode] = ($otherRevenue[$sCode] ?? 0.0) + $sVal;
    }
    foreach (array_unique(array_merge(array_keys($ordersRevenue), array_keys($otherRevenue))) as $cCode) {
        $totalRevenue[$cCode] = ($ordersRevenue[$cCode] ?? 0.0) + ($otherRevenue[$cCode] ?? 0.0);
    }

    $ordStats = db_query(
        $pdo,
        "SELECT COUNT(*) c, COALESCE(SUM(CASE WHEN i.Volume REGEXP '^[0-9]+(\\.[0-9]+)?$' THEN CAST(i.Volume AS DECIMAL(18,2)) ELSE 0 END), 0) gb FROM invoice i WHERE {$paidInvSql}" . $revFrom . ($drI !== '' ? " AND $drI" : '') . " AND $iw",
        array_merge([$testProdName], $dpI, $ip)
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $ordersCountRange = (int) ($ordStats['c'] ?? 0);
    $soldGbRange = round((float) ($ordStats['gb'] ?? 0), 1);

    [$swAll, $spAll] = $lang !== '' ? stats_lang_where($lang, 's', false) : ['1 = 1', []];
    $renewCountRange = db_count(
        $pdo,
        "SELECT COUNT(*) FROM service_other s WHERE s.type = 'extend_user' AND LOWER(COALESCE(s.status, '')) != 'unpaid'" . $revFromS . ($drS !== '' ? " AND $drS" : '') . " AND $swAll",
        array_merge($dpS, $spAll)
    );
    $activeNow = db_count($pdo, "SELECT COUNT(*) FROM invoice i WHERE i.Status='active'" . $actFrom . " AND $iw", $ip);
} catch (Exception $e) {
}

try {
    $pendingPay = db_count($pdo, "SELECT COUNT(*) FROM Payment_report p WHERE p.payment_Status='waiting' AND $pw", $pp);
    $txToday = db_count($pdo, "SELECT COUNT(*) FROM Payment_report p WHERE " . dr_pay_secs('p.time') . " >= ? AND LOWER(COALESCE(p.payment_Status,'')) IN ('paid','success') AND $pw" . $txFrom, array_merge([strtotime('today')], $pp));
    $txCond = $dr['active'] ? $drP : (dr_pay_secs('p.time') . ' >= ?');
    $txParams = $dr['active'] ? $dpP : [strtotime('today')];
    $txInRange = db_count(
        $pdo,
        "SELECT COUNT(*) FROM Payment_report p WHERE {$txCond} AND LOWER(COALESCE(p.payment_Status,'')) IN ('paid','success') AND p.Payment_Method NOT IN ('add balance by admin','low balance by admin') AND $pw" . $txFrom,
        array_merge($txParams, $pp)
    );
    $txPaidSum = web_sum_by_currency(
        "SELECT COALESCE(SUM(CAST(p.price AS DECIMAL(18,2))),0) FROM Payment_report p WHERE {$txCond} AND LOWER(COALESCE(p.payment_Status,'')) IN ('paid','success') AND p.Payment_Method NOT IN ('add balance by admin','low balance by admin')" . $txFrom . " AND {lang}",
        $txParams,
        'p',
        $lang
    );
} catch (Exception $e) {
}

// ⏱ what hourly services brought in: their invoices cost nothing, the money
// comes by the minute (payg_charge) - shown once the feature has been used
$paygEver = 0;
$paygOpen = 0;
$paygIncome = [];
try {
    payg_ensure_schema();
    [$pgW, $pgP] = $lang !== '' ? ['lang = ?', [$lang]] : ['1 = 1', []];
    $paygEver = db_count($pdo, "SELECT COUNT(*) FROM payg_service WHERE $pgW", $pgP);
    $paygOpen = db_count($pdo, "SELECT COUNT(*) FROM payg_service WHERE status IN ('waiting', 'active', 'stopped', 'paused') AND $pgW", $pgP);
    $pgDrParams = [];
    $pgDrSql = dr_cond($dr, 'hour_at', $pgDrParams);
    foreach (db_fetchAll($pdo, "SELECT currency, SUM(amount) s FROM payg_charge WHERE $pgW" . ($baseRev > 0 ? ' AND hour_at > ' . $baseRev : '') . ($pgDrSql !== '' ? " AND $pgDrSql" : '') . " GROUP BY currency", array_merge($pgP, $pgDrParams)) as $pgRow) {
        $paygIncome[$pgRow['currency']] = (float) $pgRow['s'];
    }
} catch (Exception $e) {
}

$recentInvoices = [];
$recentUsers = [];
try {
    $recentInvoices = db_fetchAll($pdo, "SELECT * FROM invoice i WHERE $iw" . ($drI !== '' ? " AND $drI" : '') . " ORDER BY CAST(time_sell AS UNSIGNED) DESC LIMIT 8", array_merge($ip, $dpI));
} catch (Exception $e) {
}
try {
    $recentUsers = db_fetchAll($pdo, "SELECT * FROM user WHERE $uw" . ($drU !== '' ? " AND $drU" : '') . " ORDER BY CAST(register AS UNSIGNED) DESC LIMIT 8", array_merge($up, $dpU));
} catch (Exception $e) {
}
$langQ = '?' . http_build_query(array_filter(['lang' => $lang] + dr_params($dr), fn($v) => $v !== '' && $v !== null));
if ($langQ === '?') {
    $langQ = '';
}

$pageTitle = $textbotlang['panel']['dashboardTitle'];
$activeNav = 'dashboard';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
echo web_lang_assets();
?>

<?= web_lang_tabs($lang, fn($c) => 'index.php?' . http_build_query(['lang' => $c ?: null] + dr_params($dr)), true, $langCounts) ?>

<form method="GET" class="toolbar-end dash-range">
    <?php if ($lang !== ''): ?><input type="hidden" name="lang" value="<?= htmlspecialchars($lang) ?>"><?php endif; ?>
    <?= dr_control($dr) ?>
</form>

<?php
// ↺ on a figure: it starts over from now (cleanup.php), and comes back the same way
$statBtn = function (string $key, int $base) use ($textbotlang, $lang) {
    $t = $textbotlang['panel'];
    $form = fn($act, $label, $title, $confirm) => '<form method="POST" action="cleanup.php" class="stat-reset" data-ajax="off"'
        . ($confirm ? ' onsubmit="return confirm(' . htmlspecialchars(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
        . '<input type="hidden" name="_csrf" value="' . csrf_token() . '"><input type="hidden" name="card" value="stat">'
        . '<input type="hidden" name="back" value="dash"><input type="hidden" name="key" value="' . $key . '"><input type="hidden" name="act" value="' . $act . '">'
        . ($lang !== '' ? '<input type="hidden" name="lang" value="' . htmlspecialchars($lang) . '">' : '')
        . '<button type="submit" title="' . htmlspecialchars($title) . '" aria-label="' . htmlspecialchars($title) . '">' . $label . '</button></form>';
    return ($base > 0 ? $form('clear', '⟦i:undo-2⟧', $t['clnStatBack'], '') : '') . $form('reset', '⟦i:rotate-ccw⟧', $t['clnStatReset'], $t['clnStatConfirm']);
};
$statSince = fn(int $base, bool $lead = true) => $base > 0 ? ' <span class="stat-since">' . ($lead ? '· ' : '') . htmlspecialchars(sprintf($textbotlang['panel']['clnStatSince'], safe_date($base, 'Y/m/d H:i'))) . '</span>' : '';
?>
<style>
  .stat-reset { position: absolute; inset-block-start: 8px; inset-inline-end: 8px; margin: 0; display: inline-flex; }
  .stat-reset + .stat-reset { inset-inline-end: 38px; }
  .stat-reset button { width: 26px; height: 26px; border-radius: 7px; border: 1px solid var(--bd); background: transparent; color: var(--mute); font-size: .85rem; line-height: 1; cursor: pointer; opacity: .55; transition: opacity .15s, background-color .15s, color .15s; }
  .stat-reset button:focus-visible { opacity: 1; outline: 2px solid var(--ac); outline-offset: 1px; }
  @media (hover: hover) and (pointer: fine) { .stat:hover .stat-reset button { opacity: 1; } .stat-reset button:hover { background: var(--hl); color: var(--text); } }
  .stat-since { color: var(--mute); }
  @media (prefers-reduced-motion: reduce) { .stat-reset button { transition: none; } }
</style>

<div class="stats fade-up">
    <div class="stat">
        <div class="stat-label">⟦i:users⟧ <?= $textbotlang['panel']['dashTotalUsers'] ?></div>
        <div class="stat-num"><?= number_format($totalUsers) ?></div>
        <div class="stat-meta"><?= $dr['active']
            ? ($newInRange > 0 ? '<span class="up">+' . number_format($newInRange) . '</span> ' . htmlspecialchars(dr_text($dr)) : htmlspecialchars(dr_text($dr)) . ' · ' . $textbotlang['panel']['dashNoChange'])
            : ($newToday > 0 ? '<span class="up">+' . $newToday . $textbotlang['panel']['dashTodaySpan'] : $textbotlang['panel']['dashNoChange']) ?>
        </div>
    </div>
    <div class="stat ok">
        <?= $statBtn('rev', $baseRev) ?>
        <div class="stat-label">⟦i:coins⟧ <?= $textbotlang['panel']['dashTotalRevenue'] ?></div>
        <div class="stat-num"<?= count($totalRevenue) > 1 ? ' style="font-size:1.15rem;line-height:1.6"' : '' ?>><?= web_money_lines($totalRevenue) ?></div>
        <div class="stat-meta"><?= $dr['active'] ? htmlspecialchars(dr_text($dr)) . ' · ' : '' ?><?= number_format($ordersCountRange) ?> <?= $textbotlang['panel']['dashRecentOrders'] ?><?= $renewCountRange > 0 ? ' · ' . number_format($renewCountRange) . ' ' . icon('refresh-cw', 12) : '' ?><?= $soldGbRange > 0 ? ' · ' . $soldGbRange . ' GB' : '' ?><?= $statSince($baseRev) ?></div>
    </div>
    <div class="stat warn">
        <?= $statBtn('act', $baseAct) ?>
        <div class="stat-label">⟦i:shield-check⟧ <?= $textbotlang['panel']['dashActiveService'] ?></div>
        <div class="stat-num"><?= number_format($activeNow) ?></div>
        <?php if ($baseAct > 0): ?><div class="stat-meta"><?= $statSince($baseAct, false) ?></div><?php endif; ?>
    </div>
    <div class="stat <?= $pendingPay > 0 ? 'no' : '' ?>">
        <?= $statBtn('tx', $baseTx) ?>
        <div class="stat-label">⟦i:receipt-text⟧ <?= $dr['active'] ? htmlspecialchars(dr_text($dr)) : $textbotlang['panel']['dashTodayTransaction'] ?></div>
        <div class="stat-num"<?= count($txPaidSum) > 1 ? ' style="font-size:1.15rem;line-height:1.6"' : '' ?>><?= web_money_lines($txPaidSum) ?></div>
        <div class="stat-meta">
            <?= number_format($txInRange) ?> <?= $textbotlang['panel']['dashStatusRegistered'] ?><?= $pendingPay > 0 ? ' · <a href="payment.php?status=waiting" style="color:var(--no);font-weight:700">' . number_format($pendingPay) . ' ' . $textbotlang['panel']['dashPendingPayment'] . '</a>' : '' ?><?= $statSince($baseTx) ?>
        </div>
    </div>
    <?php if ($paygEver > 0): ?>
    <div class="stat">
        <div class="stat-label"><a href="payg.php<?= $langQ ?>" style="color:inherit">⟦i:timer⟧ <?= htmlspecialchars($textbotlang['panel']['pgPageTitle']) ?></a></div>
        <div class="stat-num"<?= count($paygIncome) > 1 ? ' style="font-size:1.15rem;line-height:1.6"' : '' ?>><?= web_money_lines($paygIncome) ?></div>
        <div class="stat-meta"><?= htmlspecialchars(sprintf($textbotlang['panel']['pgDashMeta'], number_format($paygOpen))) ?></div>
    </div>
    <?php endif; ?>
</div>

<div class="two-col">
    <div class="card fade-up d1">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['dashRecentOrders'] ?></div>
                <div class="card-subtitle"><?= count($recentInvoices) ?> <?= $textbotlang['panel']['dashRecentItem'] ?></div>
            </div>
            <a href="invoice.php<?= $langQ ?>" class="btn-link" style="font-size:.78rem"><?= $textbotlang['panel']['dashViewAll'] ?></a>
        </div>
        <div class="tbl-wrap">
            <table class="tbl-sm">
                <thead>
                    <tr>
                        <th data-m="0"><?= $textbotlang['panel']['dashColUser'] ?></th>
                        <th><?= $textbotlang['panel']['dashColProduct'] ?></th>
                        <th><?= $textbotlang['panel']['dashColAmount'] ?></th>
                        <th><?= $textbotlang['panel']['dashColStatus'] ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentInvoices)): ?>
                        <tr>
                            <td colspan="4">
                                <div class="empty" style="padding:24px">
                                    <p><?= $textbotlang['panel']['dashNoOrdersYet'] ?></p>
                                </div>
                            </td>
                        </tr>
                    <?php else:
                        $statusMap = [
                            'active' => ['tag-ok', $textbotlang['panel']['dashStatusActive']],
                            'end_of_time' => ['tag-warn', $textbotlang['panel']['dashStatusExpired']],
                            'end_of_volume' => ['tag-no', $textbotlang['panel']['dashStatusVolumeFinished']],
                            'sendedwarn' => ['tag-warn', $textbotlang['panel']['dashStatusWarning']],
                            'send_on_hold' => ['tag-plain', $textbotlang['panel']['dashStatusWaiting']],
                        ];
                        foreach ($recentInvoices as $inv):
                            [$tagClass, $label] = $statusMap[$inv['Status'] ?? ''] ?? ['tag-plain', $inv['Status'] ?? '—'];
                            ?>
                            <tr>
                                <td class="cm cf" data-m="0"><?= user_link($inv['id_user'] ?? '') ?></td>
                                <td class="cs"
                                    style="max-width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                    <?= htmlspecialchars(trunc($inv['name_product'] ?? '—', 20)) ?>
                                </td>
                                <td class="cn" style="white-space:nowrap">
                                    <?= htmlspecialchars(money($inv['price_product'] ?? 0, invoice_currency($inv))) ?>
                                </td>
                                <td><span class="tag <?= $tagClass ?>"><?= $label ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card fade-up d2">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['dashRecentUsers'] ?></div>
                <div class="card-subtitle"><?= count($recentUsers) ?> <?= $textbotlang['panel']['dashRecentItem2'] ?></div>
            </div>
            <a href="users.php<?= $langQ ?>" class="btn-link" style="font-size:.78rem"><?= $textbotlang['panel']['dashViewAll2'] ?></a>
        </div>
        <div class="tbl-wrap">
            <table class="tbl-sm">
                <thead>
                    <tr>
                        <th data-m="0"><?= $textbotlang['panel']['dashColId'] ?></th>
                        <th><?= $textbotlang['panel']['dashColName'] ?></th>
                        <th><?= $textbotlang['panel']['dashColBalance'] ?></th>
                        <th><?= $textbotlang['panel']['dashColGroup'] ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentUsers)): ?>
                        <tr>
                            <td colspan="4">
                                <div class="empty" style="padding:24px">
                                    <p><?= $textbotlang['panel']['dashNoUsersYet'] ?></p>
                                </div>
                            </td>
                        </tr>
                    <?php else:
                        foreach ($recentUsers as $u):
                            $agent = $u['agent'] ?? 'f';
                            $isBlocked = ($u['User_Status'] ?? '') === 'block';
                            $name = $u['namecustom'] ?? '';
                            if ($name === 'none')
                                $name = '';
                            $uname = $u['username'] ?? '';
                            if ($uname === 'none')
                                $uname = '';
                            ?>
                            <tr>
                                <td class="cm cf" data-m="0"><?= user_link($u['id']) ?></td>
                                <td>
                                    <?php if ($name): ?>
                                        <span class="cs"><?= htmlspecialchars(trunc($name, 14)) ?></span>
                                    <?php elseif ($uname): ?>
                                        <span class="cm" style="color:var(--ac)">@<?= htmlspecialchars(trunc($uname, 12)) ?></span>
                                    <?php else: ?>
                                        <span class="cf">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="cn" style="white-space:nowrap">
                                    <?= htmlspecialchars(money($u['Balance'] ?? 0, currency_for_user($u))) ?>
                                </td>
                                <td>
                                    <?php if ($isBlocked): ?>
                                        <span class="tag tag-no" style="font-size:.65rem"><?= $textbotlang['panel']['dashLabelBlocked'] ?></span>
                                    <?php else: ?>
                                        <span class="tag <?= user_role_tag($agent) ?>" style="font-size:.65rem">
                                            <?= user_role_label($agent) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
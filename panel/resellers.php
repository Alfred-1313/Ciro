<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/langsync.php';
require_auth();

rrule_ensure_schema();
$t = $textbotlang['panel'];
$filterTier = trim((string) ($_GET['tier'] ?? 'all'));
$searchQ = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_tier') {
        $tier = (($_POST['tier'] ?? 'n') === 'n2') ? 'n2' : 'n';
        $minBalRaw = str_replace([',', ' ', '٬'], '', trim((string) ($_POST['min_activation_balance'] ?? '0')));
        $quotaGbRaw = str_replace([',', ' ', '٬'], '', trim((string) ($_POST['quota_min_gb'] ?? '0')));
        $quotaDaysRaw = trim((string) ($_POST['quota_days'] ?? '30'));
        $warnDaysRaw = trim((string) ($_POST['warn_days_before'] ?? '3'));
        $lowCreditRaw = str_replace([',', ' ', '٬'], '', trim((string) ($_POST['low_credit_threshold'] ?? '0')));

        if (!ctype_digit($minBalRaw) || !is_numeric($quotaGbRaw) || (float) $quotaGbRaw < 0 || !ctype_digit($quotaDaysRaw) || (int) $quotaDaysRaw < 1 || (int) $quotaDaysRaw > 365 || !ctype_digit($warnDaysRaw) || !ctype_digit($lowCreditRaw)) {
            flash('error', $t['rrErrInvalid']);
        } else {
            $ok = rrule_save_tier($tier, [
                'request_enabled' => !empty($_POST['request_enabled']) ? 1 : 0,
                'activation_mode' => ($_POST['activation_mode'] ?? 'credit') === 'fee' ? 'fee' : 'credit',
                'min_activation_balance' => (int) $minBalRaw,
                'auto_activate' => !empty($_POST['auto_activate']) ? 1 : 0,
                'quota_enabled' => !empty($_POST['quota_enabled']) ? 1 : 0,
                'quota_days' => (int) $quotaDaysRaw,
                'quota_min_gb' => (float) $quotaGbRaw,
                'warn_days_before' => min(60, (int) $warnDaysRaw),
                'low_credit_threshold' => (int) $lowCreditRaw,
            ]);
            flash($ok ? 'success' : 'error', $ok ? $t['rrTierSaved'] : $t['rrErrDb']);
        }
    } elseif ($action === 'update_reseller') {
        $uid = trim((string) ($_POST['id_user'] ?? ''));
        $cgbRaw = str_replace([',', ' ', '٬'], '', trim((string) ($_POST['custom_min_gb'] ?? '')));
        $cdaysRaw = trim((string) ($_POST['custom_days'] ?? ''));
        if ($uid === '') {
            flash('error', $t['rrErrInvalid']);
        } elseif ($cgbRaw !== '' && (!is_numeric($cgbRaw) || (float) $cgbRaw < 0)) {
            flash('error', $t['rrErrInvalid']);
        } elseif ($cdaysRaw !== '' && (!ctype_digit($cdaysRaw) || (int) $cdaysRaw < 1 || (int) $cdaysRaw > 365)) {
            flash('error', $t['rrErrInvalid']);
        } else {
            $uRow = db_fetch($pdo, "SELECT id, agent FROM user WHERE id = ?", [$uid]);
            $uTier = ($uRow && ($uRow['agent'] ?? '') === 'n2') ? 'n2' : 'n';
            rrule_save_user_state($uid, [
                'tier' => $uTier,
                'custom_min_gb' => ($cgbRaw === '' || (float) $cgbRaw <= 0) ? null : (float) $cgbRaw,
                'custom_days' => $cdaysRaw === '' ? null : (int) $cdaysRaw,
                'exempt' => !empty($_POST['exempt']) ? 1 : 0,
            ]);
            flash('success', $t['rrUserSaved']);
        }
    } elseif ($action === 'reset_cycle') {
        $uid = trim((string) ($_POST['id_user'] ?? ''));
        $uRow = $uid !== '' ? db_fetch($pdo, "SELECT id, agent FROM user WHERE id = ?", [$uid]) : null;
        if ($uRow && in_array($uRow['agent'] ?? 'f', ['n', 'n2'], true)) {
            rrule_on_agent_activated($uid, (string) $uRow['agent'], true);
            flash('success', $t['rrCycleReset']);
        }
    } elseif ($action === 'extend_cycle') {
        $uid = trim((string) ($_POST['id_user'] ?? ''));
        $uRow = $uid !== '' ? db_fetch($pdo, "SELECT id, agent FROM user WHERE id = ?", [$uid]) : null;
        if ($uRow && in_array($uRow['agent'] ?? 'f', ['n', 'n2'], true)) {
            $tCfg = rrule_get_tier((string) $uRow['agent']);
            $addDays = max(1, (int) ($tCfg['quota_days'] ?? 30));
            $st = rrule_get_user_state($uid);
            $base = max(time(), (int) ($st['period_end'] ?? 0));
            $start = (int) ($st['period_start'] ?? 0) > 0 ? (int) $st['period_start'] : time();
            rrule_save_user_state($uid, [
                'tier' => (string) $uRow['agent'],
                'period_start' => $start,
                'period_end' => $base + ($addDays * 86400),
                'warned_cycle_end' => 0,
            ]);
            flash('success', sprintf($t['rrCycleExtended'], $addDays));
        }
    } elseif ($action === 'demote_reseller') {
        $uid = trim((string) ($_POST['id_user'] ?? ''));
        if ($uid !== '') {
            db_query($pdo, "UPDATE user SET agent = 'f', expire = NULL WHERE id = ?", [$uid]);
            db_query($pdo, "DELETE FROM Requestagent WHERE id = ?", [$uid]);
            rrule_on_agent_deactivated($uid);
            flash('success', $t['rrDemoted']);
        }
    } elseif ($action === 'toggle_master') {
        rrule_set_enabled(!rrule_is_enabled());
        flash('success', $t['rrMasterToggled'] ?? $t['rrTierSaved']);
    } elseif ($action === 'send_weekly') {
        rrule_send_weekly_report();
        flash('success', $t['rrWeeklySent']);
    } elseif ($action === 'run_cron') {
        $sum = rrule_cron_check(false);
        flash('success', strtr($t['rrCronDone'], [
            '{checked}' => (string) $sum['checked'],
            '{init}' => (string) $sum['initialized'],
            '{renewed}' => (string) $sum['renewed'],
            '{revoked}' => (string) $sum['revoked'],
            '{warned}' => (string) $sum['warned'],
        ]));
    }

    $redirParams = [];
    if ($filterTier !== '' && $filterTier !== 'all') {
        $redirParams['tier'] = $filterTier;
    }
    if ($searchQ !== '') {
        $redirParams['q'] = $searchQ;
    }
    header('Location: resellers.php' . ($redirParams ? '?' . http_build_query($redirParams) : ''));
    exit;
}

$tiers = rrule_get_all_tiers();
$allResellers = db_fetchAll($pdo, "SELECT * FROM user WHERE agent IN ('n', 'n2') ORDER BY CAST(Balance AS DECIMAL(20,2)) DESC");

$rows = [];
$statTotal = 0;
$statMet = 0;
$statRisk = 0;
$creditByCur = [];

foreach ($allResellers as $u) {
    $snap = rrule_reseller_snapshot($u);
    $statTotal++;
    $uCur = function_exists('currency_for_user') ? currency_for_user($u) : 'IRT';
    $creditByCur[$uCur] = ($creditByCur[$uCur] ?? 0.0) + (float) $snap['balance'];
    if ($snap['status'] === 'met') {
        $statMet++;
    } elseif ($snap['status'] === 'warn' || $snap['status'] === 'overdue') {
        $statRisk++;
    }

    if ($filterTier === 'n' && $snap['tier'] !== 'n') {
        continue;
    }
    if ($filterTier === 'n2' && $snap['tier'] !== 'n2') {
        continue;
    }
    if ($filterTier === 'risk' && !in_array($snap['status'], ['warn', 'overdue'], true)) {
        continue;
    }
    if ($searchQ !== '') {
        $hay = strtolower((string) ($u['id'] ?? '') . ' ' . (string) ($u['username'] ?? '') . ' ' . (string) ($u['first_name'] ?? '') . ' ' . (string) ($u['namecustom'] ?? ''));
        if (strpos($hay, strtolower($searchQ)) === false) {
            continue;
        }
    }
    $rows[] = ['user' => $u, 'snap' => $snap];
}
$totalRows = count($rows);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$pagedRows = array_slice($rows, ($page - 1) * $perPage, $perPage);
$rrMasterOn = function_exists('rrule_is_enabled') ? rrule_is_enabled() : false;

$pageTitle = $t['rrPageTitle'];
$pageLede = $t['rrPageLede'];
$activeNav = 'resellers';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="stats fade-up" style="margin-bottom:18px">
  <div class="stat fade-up">
    <div class="stat-label"><?= htmlspecialchars($t['rrStatActive']) ?></div>
    <div class="stat-num"><?= number_format($statTotal) ?></div>
    <div class="stat-meta"><?= icon('crown', 13) ?> n / n2</div>
  </div>
  <div class="stat ok fade-up d1">
    <div class="stat-label"><?= htmlspecialchars($t['rrStatMet']) ?></div>
    <div class="stat-num"><?= number_format($statMet) ?></div>
    <div class="stat-meta"><?= icon('check', 13) ?> <?= htmlspecialchars($t['rrStatusMet']) ?></div>
  </div>
  <div class="stat warn fade-up d2">
    <div class="stat-label"><?= htmlspecialchars($t['rrStatRisk']) ?></div>
    <div class="stat-num"><?= number_format($statRisk) ?></div>
    <div class="stat-meta"><?= icon('circle-alert', 13) ?> <?= htmlspecialchars($t['rrStatusWarn']) ?></div>
  </div>
  <div class="stat fade-up d3">
    <div class="stat-label"><?= htmlspecialchars($t['rrStatCredit']) ?></div>
    <div class="stat-num"<?= count($creditByCur) > 1 ? ' style="font-size:1.15rem;line-height:1.6"' : '' ?>><?= $creditByCur ? web_money_lines($creditByCur) : '0' ?></div>
    <div class="stat-meta"><?= icon('coins', 13) ?> <?= htmlspecialchars($rrMasterOn ? ($t['rrMasterOn'] ?? $t['rrTagOn']) : ($t['rrMasterOff'] ?? $t['rrTagOff'])) ?></div>
  </div>
</div>

<div class="card fade-up" style="margin-bottom:14px">
  <div class="card-body" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <div style="font-size:.86rem;font-weight:600"><?= icon('crown', 15) ?> <?= htmlspecialchars($rrMasterOn ? ($t['rrMasterOn'] ?? $t['rrTagOn']) : ($t['rrMasterOff'] ?? $t['rrTagOff'])) ?></div>
    <form method="POST" style="margin:0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="toggle_master">
      <button type="submit" class="btn btn-sm <?= $rrMasterOn ? 'btn-ok' : 'btn-no' ?>"><?= icon('zap', 13) ?> <?= htmlspecialchars($rrMasterOn ? ($t['rrMasterOn'] ?? $t['rrTagOn']) : ($t['rrMasterOff'] ?? $t['rrTagOff'])) ?></button>
    </form>
  </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:16px;margin-bottom:18px">
  <?php foreach (['n', 'n2'] as $tc):
    $cfg = $tiers[$tc];
    $tierTitle = $tc === 'n2' ? $t['rrTierN2Title'] : $t['rrTierNTitle'];
  ?>
  <div class="card fade-up">
    <div class="card-head">
      <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <?= icon($tc === 'n2' ? 'crown' : 'shield-check', 16) ?>
        <?= htmlspecialchars($tierTitle) ?>
      </div>
      <span class="tag <?= $cfg['request_enabled'] ? 'tag-ok' : 'tag-plain' ?>">
        <?= $cfg['request_enabled'] ? htmlspecialchars($t['rrTagOn']) : htmlspecialchars($t['rrTagOff']) ?>
      </span>
    </div>
    <form method="POST" class="card-body" style="display:flex;flex-direction:column;gap:12px">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="save_tier">
      <input type="hidden" name="tier" value="<?= $tc ?>">

      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <label style="display:flex;align-items:center;gap:7px;cursor:pointer;font-size:.86rem">
          <input type="checkbox" name="request_enabled" value="1"<?= $cfg['request_enabled'] ? ' checked' : '' ?>>
          <?= htmlspecialchars($t['rrFieldReqEnabled']) ?>
        </label>
        <label style="display:flex;align-items:center;gap:7px;cursor:pointer;font-size:.86rem">
          <input type="checkbox" name="auto_activate" value="1"<?= $cfg['auto_activate'] ? ' checked' : '' ?>>
          <?= htmlspecialchars($t['rrFieldAutoActivate']) ?>
        </label>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['rrFieldMinBalance']) ?></label>
          <input type="number" name="min_activation_balance" class="input" min="0" step="1000" value="<?= (int) $cfg['min_activation_balance'] ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['rrFieldMode']) ?></label>
          <select name="activation_mode" class="select">
            <option value="credit"<?= $cfg['activation_mode'] === 'credit' ? ' selected' : '' ?>><?= htmlspecialchars($t['rrModeCredit']) ?></option>
            <option value="fee"<?= $cfg['activation_mode'] === 'fee' ? ' selected' : '' ?>><?= htmlspecialchars($t['rrModeFee']) ?></option>
          </select>
        </div>
      </div>
      <div class="field-hint" style="margin-top:-6px"><?= htmlspecialchars($t['rrCreditHint']) ?></div>

      <div style="height:1px;background:var(--bd)"></div>

      <label style="display:flex;align-items:center;gap:7px;cursor:pointer;font-size:.86rem">
        <input type="checkbox" name="quota_enabled" value="1"<?= $cfg['quota_enabled'] ? ' checked' : '' ?>>
        <?= htmlspecialchars($t['rrFieldQuotaEnabled']) ?>
      </label>

      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px">
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['rrFieldQuotaGb']) ?></label>
          <input type="number" name="quota_min_gb" class="input" min="0" step="0.5" value="<?= htmlspecialchars((string) $cfg['quota_min_gb']) ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['rrFieldQuotaDays']) ?></label>
          <input type="number" name="quota_days" class="input" min="1" max="365" value="<?= (int) $cfg['quota_days'] ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['rrFieldWarnDays']) ?></label>
          <input type="number" name="warn_days_before" class="input" min="0" max="60" value="<?= (int) $cfg['warn_days_before'] ?>">
        </div>
      </div>
      <div class="field-hint" style="margin-top:-6px"><?= htmlspecialchars($t['rrQuotaHint']) ?></div>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['rrFieldLowCredit']) ?></label>
        <input type="number" name="low_credit_threshold" class="input" min="0" step="10000" value="<?= (int) ($cfg['low_credit_threshold'] ?? 0) ?>">
      </div>

      <div style="display:flex;justify-content:flex-end">
        <button type="submit" class="btn btn-primary btn-sm"><?= icon('check', 13) ?> <?= htmlspecialchars($t['rrSaveTierBtn']) ?></button>
      </div>
    </form>
  </div>
  <?php endforeach; ?>
</div>

<div class="card fade-up d1">
  <div class="toolbar" style="flex-wrap:wrap;gap:10px">
    <div class="toolbar-title"><?= htmlspecialchars($t['rrListTitle']) ?> <small>(<?= count($rows) ?>)</small></div>
    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <?php
      $tabs = [
        'all' => $t['rrFilterAll'],
        'n' => $t['rrFilterN'],
        'n2' => $t['rrFilterN2'],
        'risk' => $t['rrFilterRisk'],
      ];
      foreach ($tabs as $fk => $fl):
        $qs = http_build_query(array_filter(['tier' => $fk === 'all' ? '' : $fk, 'q' => $searchQ]));
      ?>
        <a href="resellers.php<?= $qs ? '?' . $qs : '' ?>" class="btn btn-sm <?= $filterTier === $fk ? 'btn-primary' : 'btn-ghost' ?>"><?= htmlspecialchars($fl) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="toolbar-end" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-inline-start:auto">
      <form method="GET" action="resellers.php" style="display:flex;gap:6px;align-items:center">
        <?php if ($filterTier !== 'all'): ?><input type="hidden" name="tier" value="<?= htmlspecialchars($filterTier) ?>"><?php endif; ?>
        <input type="text" name="q" class="input" style="width:180px;height:32px;font-size:.8rem" placeholder="<?= htmlspecialchars($t['rrSearchPlaceholder']) ?>" value="<?= htmlspecialchars($searchQ) ?>">
        <button type="submit" class="btn btn-ghost btn-sm"><?= icon('search', 13) ?></button>
      </form>
      <a href="bottext.php?group=rrule" class="btn btn-ghost btn-sm"><?= icon('edit', 13) ?> <?= htmlspecialchars($t['rrEditTextsBtn']) ?></a>
      <form method="POST" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="run_cron">
        <button type="submit" class="btn btn-ghost btn-sm"><?= icon('refresh-cw', 13) ?> <?= htmlspecialchars($t['rrRunCronBtn']) ?></button>
      </form>
      <form method="POST" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="send_weekly">
        <button type="submit" class="btn btn-ghost btn-sm"><?= icon('chart-line', 13) ?> <?= htmlspecialchars($t['rrSendWeeklyBtn']) ?></button>
      </form>
    </div>
  </div>

  <?php if (empty($rows)): ?>
    <div class="empty" style="padding:50px 20px">
      <p><?= htmlspecialchars($t['rrEmpty']) ?></p>
    </div>
  <?php else: ?>
    <div class="tbl-wrap">
      <table class="tbl-lg">
        <thead>
          <tr>
            <th><?= htmlspecialchars($t['rrColUser']) ?></th>
            <th><?= htmlspecialchars($t['rrColTier']) ?></th>
            <th><?= htmlspecialchars($t['rrColBalance']) ?></th>
            <th><?= htmlspecialchars($t['rrColSales']) ?></th>
            <th><?= htmlspecialchars($t['rrColCycle']) ?></th>
            <th><?= htmlspecialchars($t['rrColStatus']) ?></th>
            <th><?= htmlspecialchars($t['rrColActions']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pagedRows as $item):
            $u = $item['user'];
            $snap = $item['snap'];
            $uid = (string) $u['id'];
            $uCur = function_exists('currency_for_user') ? currency_for_user($u) : 'IRT';
            $uBalLabel = function_exists('money') ? money((float) $snap['balance'], $uCur) : (number_format((float) $snap['balance']) . ' ' . $t['rrUnitToman']);
            $uname = (string) ($u['username'] ?? '');
            if ($uname === 'none' || $uname === 'NOT_USERNAME') {
                $uname = '';
            }
            $stTag = [
                'met' => ['tag-ok', $t['rrStatusMet']],
                'warn' => ['tag-warn', $t['rrStatusWarn']],
                'overdue' => ['tag-no', $t['rrStatusOverdue']],
                'exempt' => ['tag-plain', $t['rrStatusExempt']],
                'disabled' => ['tag-plain', $t['rrStatusFree']],
                'active' => ['tag-ok', $t['rrStatusActive']],
            ][$snap['status']] ?? ['tag-plain', $snap['status']];
            $barColor = $snap['status'] === 'met' ? 'var(--ok, #22c55e)' : ($snap['status'] === 'warn' || $snap['status'] === 'overdue' ? 'var(--warn, #f59e0b)' : 'var(--ac)');
            $editPayload = htmlspecialchars(json_encode([
                'id_user' => $uid,
                'label' => $uname !== '' ? '@' . $uname : $uid,
                'custom_min_gb' => $snap['has_custom_gb'] ? (string) $snap['min_gb'] : '',
                'custom_days' => $snap['has_custom_days'] ? (string) $snap['days'] : '',
                'exempt' => $snap['exempt'] ? 1 : 0,
            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
          ?>
            <tr>
              <td>
                <a href="user.php?id=<?= urlencode($uid) ?>" style="color:var(--ac);font-weight:500"><?= htmlspecialchars($uname !== '' ? '@' . $uname : $uid) ?></a>
                <div class="cf cm" style="font-size:.72rem"><?= htmlspecialchars($uid) ?></div>
              </td>
              <td><span class="tag <?= user_role_tag($snap['tier']) ?>"><?= htmlspecialchars($snap['tier']) ?></span></td>
              <td class="cn cs" style="white-space:nowrap"><?= htmlspecialchars($uBalLabel) ?></td>
              <td style="min-width:170px">
                <?php if ($snap['quota_active']): ?>
                  <div style="display:flex;justify-content:space-between;font-size:.78rem;margin-bottom:4px">
                    <span class="cn"><?= rrule_format_gb($snap['sold_gb']) ?> / <?= rrule_format_gb($snap['min_gb']) ?> GB</span>
                    <span class="cf"><?= $snap['percent'] ?>%</span>
                  </div>
                  <div style="height:6px;background:var(--sf3);border-radius:99px;overflow:hidden">
                    <div style="height:100%;width:<?= min(100, (float) $snap['percent']) ?>%;background:<?= $barColor ?>;border-radius:99px"></div>
                  </div>
                <?php else: ?>
                  <span class="cf"><?= rrule_format_gb($snap['sold_gb']) ?> GB</span>
                <?php endif; ?>
              </td>
              <td class="cf" style="white-space:nowrap">
                <?php if ($snap['period_end'] > 0): ?>
                  <div><?= safe_date($snap['period_end'], 'Y/m/d') ?></div>
                  <div style="font-size:.72rem"><?= sprintf($t['rrDaysLeft'], $snap['days_left']) ?></div>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td><span class="tag <?= $stTag[0] ?>"><?= htmlspecialchars($stTag[1]) ?></span></td>
              <td>
                <div style="display:flex;gap:4px;align-items:center">
                  <button type="button" class="btn btn-ghost btn-sm" title="<?= htmlspecialchars($t['rrEditUserBtn']) ?>" onclick='openRrEdit(<?= $editPayload ?>)'><?= icon('edit', 13) ?></button>
                  <form method="POST" style="margin:0">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="reset_cycle">
                    <input type="hidden" name="id_user" value="<?= htmlspecialchars($uid) ?>">
                    <button type="submit" class="btn btn-ghost btn-sm" title="<?= htmlspecialchars($t['rrResetCycleBtn']) ?>"><?= icon('rotate-ccw', 13) ?></button>
                  </form>
                  <form method="POST" style="margin:0" onsubmit="return confirm(<?= htmlspecialchars(json_encode(sprintf($t['rrDemoteConfirm'], $uname !== '' ? '@' . $uname : $uid), JSON_UNESCAPED_UNICODE)) ?>)">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="demote_reseller">
                    <input type="hidden" name="id_user" value="<?= htmlspecialchars($uid) ?>">
                    <button type="submit" class="btn btn-no btn-sm" title="<?= htmlspecialchars($t['rrDemoteBtn']) ?>"><?= icon('ban', 13) ?></button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1):
      $rrQs = fn(int $p) => 'resellers.php?' . http_build_query(array_filter(['tier' => $filterTier !== 'all' ? $filterTier : '', 'q' => $searchQ, 'page' => $p]));
    ?>
      <div class="card-foot" style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--bd)">
        <span class="cf" style="font-size:.8rem"><?= number_format($totalRows) ?> · <?= $page ?> / <?= $totalPages ?></span>
        <div class="pager">
          <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= $rrQs(max(1, $page - 1)) ?>">‹</a>
          <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
            <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= $rrQs($p) ?>"><?= $p ?></a>
          <?php endfor; ?>
          <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= $rrQs(min($totalPages, $page + 1)) ?>">›</a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="modal-veil" id="rrEditModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= htmlspecialchars($t['rrEditUserTitle']) ?> <span id="rrEditWho" class="cm" style="font-size:.82rem;color:var(--ac)"></span></h3>
      <button class="modal-x" onclick="closeModal('rrEditModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="update_reseller">
        <input type="hidden" name="id_user" id="rrEditId" value="">
        <div class="field">
          <label><?= htmlspecialchars($t['rrFieldCustomGb']) ?></label>
          <input type="number" name="custom_min_gb" id="rrEditGb" class="input" min="0" step="0.5" placeholder="300">
          <span class="field-hint"><?= htmlspecialchars($t['rrCustomHint']) ?></span>
        </div>
        <div class="field">
          <label><?= htmlspecialchars($t['rrFieldCustomDays']) ?></label>
          <input type="number" name="custom_days" id="rrEditDays" class="input" min="1" max="365" placeholder="30">
        </div>
        <div class="field">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <input type="checkbox" name="exempt" id="rrEditExempt" value="1">
            <?= htmlspecialchars($t['rrFieldExempt']) ?>
          </label>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= htmlspecialchars($t['rrSaveBtn']) ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('rrEditModal')"><?= htmlspecialchars($t['categoryCancelBtn']) ?></button>
      </div>
    </form>
  </div>
</div>

<script>
function openRrEdit(data) {
  document.getElementById('rrEditId').value = data.id_user || '';
  document.getElementById('rrEditWho').textContent = data.label || '';
  document.getElementById('rrEditGb').value = data.custom_min_gb || '';
  document.getElementById('rrEditDays').value = data.custom_days || '';
  document.getElementById('rrEditExempt').checked = !!data.exempt;
  openModal('rrEditModal');
}
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>

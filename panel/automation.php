<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/daterange.php';
require_auth();

growth_ensure_schema();
$t = $textbotlang['panel'];
$products = db_fetchAll($pdo, "SELECT code_product, name_product FROM product ORDER BY id");
$dr = dr_read();
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$offset = ($page - 1) * $perPage;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_rule') {
        $rk = (($_POST['rule_key'] ?? '') === 'winback_30d') ? 'winback_30d' : 'test_no_buy';
        $ok = growth_save_rule($rk, [
            'enabled' => !empty($_POST['enabled']) ? 1 : 0,
            'delay_hours' => max(1, (int) ($_POST['delay_hours'] ?? 24)),
            'max_age_days' => max(1, (int) ($_POST['max_age_days'] ?? 7)),
            'cooldown_days' => max(1, (int) ($_POST['cooldown_days'] ?? 30)),
            'discount_enabled' => !empty($_POST['discount_enabled']) ? 1 : 0,
            'discount_mode' => ($_POST['discount_mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent',
            'discount_value' => (float) str_replace(',', '', (string) ($_POST['discount_value'] ?? '0')),
            'discount_valid_hours' => max(1, (int) ($_POST['discount_valid_hours'] ?? 24)),
            'discount_product' => (string) ($_POST['discount_product'] ?? 'all'),
            'message_fa' => (string) ($_POST['message_fa'] ?? ''),
            'message_en' => (string) ($_POST['message_en'] ?? ''),
        ]);
        flash($ok ? 'success' : 'error', $ok ? $t['gaSaved'] : $t['rrErrDb']);
    } elseif ($action === 'run_now') {
        $rk = (($_POST['rule_key'] ?? '') === 'winback_30d') ? 'winback_30d' : 'test_no_buy';
        $res = growth_cron_run(false, 25, $rk);
        flash('success', strtr($t['gaRunDone'], [
            '{sent}' => (string) $res['sent'],
            '{blocked}' => (string) $res['blocked'],
            '{failed}' => (string) $res['failed'],
        ]));
    }
    header('Location: automation.php');
    exit;
}

$rules = growth_get_all_rules();
$logParams = [];
$drSql = dr_cond($dr, 'sent_at', $logParams);
$logWhere = $drSql !== '' ? "WHERE {$drSql}" : '';
$totalLogsRow = db_fetch($pdo, "SELECT COUNT(*) c FROM growth_automation_log {$logWhere}", $logParams);
$totalLogs = (int) ($totalLogsRow['c'] ?? 0);
$totalPages = max(1, (int) ceil($totalLogs / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}
$logs = db_fetchAll($pdo, "SELECT * FROM growth_automation_log {$logWhere} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}", $logParams);

$pageTitle = $t['gaPageTitle'];
$pageLede = $t['gaPageLede'];
$activeNav = 'automation';
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:16px;margin-bottom:18px">
  <?php foreach (['test_no_buy', 'winback_30d'] as $rk):
    $r = $rules[$rk];
    $elig = growth_eligible_count($rk);
    $rTitle = $rk === 'test_no_buy' ? $t['gaRuleTestTitle'] : $t['gaRuleWinbackTitle'];
  ?>
  <div class="card fade-up">
    <div class="card-head">
      <div class="card-title" style="display:flex;align-items:center;gap:8px">
        <?= icon($rk === 'test_no_buy' ? 'zap' : 'bell-ring', 16) ?>
        <?= htmlspecialchars($rTitle) ?>
      </div>
      <div style="display:flex;gap:6px;align-items:center">
        <span class="tag tag-info"><?= sprintf($t['gaEligibleBadge'], $elig) ?></span>
        <span class="tag <?= $r['enabled'] ? 'tag-ok' : 'tag-plain' ?>"><?= $r['enabled'] ? htmlspecialchars($t['rrTagOn']) : htmlspecialchars($t['rrTagOff']) ?></span>
      </div>
    </div>
    <form method="POST" class="card-body" style="display:flex;flex-direction:column;gap:11px">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="rule_key" value="<?= $rk ?>">

      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.86rem">
        <input type="checkbox" name="enabled" value="1"<?= $r['enabled'] ? ' checked' : '' ?>>
        <?= htmlspecialchars($t['gaFieldEnabled']) ?>
      </label>

      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px">
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['gaFieldDelayHours']) ?></label>
          <input type="number" name="delay_hours" class="input" min="1" value="<?= (int) $r['delay_hours'] ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['gaFieldMaxAge']) ?></label>
          <input type="number" name="max_age_days" class="input" min="1" value="<?= (int) $r['max_age_days'] ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['gaFieldCooldown']) ?></label>
          <input type="number" name="cooldown_days" class="input" min="1" value="<?= (int) $r['cooldown_days'] ?>">
        </div>
      </div>

      <div style="height:1px;background:var(--bd)"></div>

      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.86rem">
        <input type="checkbox" name="discount_enabled" value="1"<?= $r['discount_enabled'] ? ' checked' : '' ?>>
        <?= htmlspecialchars($t['gaFieldDiscEnabled']) ?>
      </label>

      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px">
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['pdiscFieldMode']) ?></label>
          <select name="discount_mode" class="select">
            <option value="percent"<?= $r['discount_mode'] === 'percent' ? ' selected' : '' ?>>%</option>
            <option value="fixed"<?= $r['discount_mode'] === 'fixed' ? ' selected' : '' ?>><?= htmlspecialchars($t['discFixed']) ?></option>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['pdiscFieldValue']) ?></label>
          <input type="number" name="discount_value" class="input" min="0" step="1" value="<?= htmlspecialchars((string) $r['discount_value']) ?>">
        </div>
        <div class="field" style="margin:0">
          <label><?= htmlspecialchars($t['gaFieldValidHours']) ?></label>
          <input type="number" name="discount_valid_hours" class="input" min="1" max="720" value="<?= (int) $r['discount_valid_hours'] ?>">
        </div>
      </div>

      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['pdiscFieldProduct']) ?></label>
        <select name="discount_product" class="select">
          <option value="all"><?= htmlspecialchars($t['pdiscAllProducts']) ?></option>
          <?php foreach ($products as $pr): $cp = (string) $pr['code_product']; ?>
            <option value="<?= htmlspecialchars($cp) ?>"<?= $r['discount_product'] === $cp ? ' selected' : '' ?>><?= htmlspecialchars((string) $pr['name_product']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['gaFieldMsgFa']) ?></label>
        <textarea name="message_fa" class="input" rows="4"><?= htmlspecialchars($r['message_fa']) ?></textarea>
        <span class="field-hint">{name} · {code} · {value} · {hours} — HTML &amp; &lt;tg-emoji&gt;</span>
      </div>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['gaFieldMsgEn']) ?></label>
        <textarea name="message_en" class="input" dir="ltr" rows="3"><?= htmlspecialchars($r['message_en']) ?></textarea>
      </div>

      <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
        <button type="submit" name="action" value="save_rule" class="btn btn-primary btn-sm"><?= icon('check', 13) ?> <?= htmlspecialchars($t['gaSaveBtn']) ?></button>
        <button type="submit" name="action" value="run_now" class="btn btn-ghost btn-sm"><?= icon('rocket', 13) ?> <?= htmlspecialchars($t['gaRunNowBtn']) ?></button>
      </div>
    </form>
  </div>
  <?php endforeach; ?>
</div>

<div class="card fade-up d1">
  <div class="toolbar" style="flex-wrap:wrap;gap:10px">
    <div class="toolbar-title"><?= htmlspecialchars($t['gaLogTitle']) ?> <small>(<?= number_format($totalLogs) ?>)</small></div>
    <form method="GET" action="automation.php" style="margin:0;margin-inline-start:auto">
      <?= dr_control($dr) ?>
    </form>
  </div>
  <?php if (empty($logs)): ?>
    <div class="empty" style="padding:40px 20px"><p><?= htmlspecialchars($t['gaLogEmpty']) ?></p></div>
  <?php else: ?>
    <div class="tbl-wrap">
      <table class="tbl-md">
        <thead>
          <tr>
            <th><?= htmlspecialchars($t['gaColRule']) ?></th>
            <th><?= htmlspecialchars($t['rrColUser']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColCode']) ?></th>
            <th><?= htmlspecialchars($t['rrColStatus']) ?></th>
            <th><?= htmlspecialchars($t['userColDate']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($logs as $lg):
            $stCls = $lg['status'] === 'sent' ? 'tag-ok' : ($lg['status'] === 'blocked' ? 'tag-warn' : 'tag-no');
          ?>
            <tr>
              <td><?= htmlspecialchars($lg['rule_key'] === 'test_no_buy' ? $t['gaRuleTestTitle'] : $t['gaRuleWinbackTitle']) ?></td>
              <td><a href="user.php?id=<?= urlencode((string) $lg['id_user']) ?>" class="cm" style="color:var(--ac)"><?= htmlspecialchars((string) $lg['id_user']) ?></a></td>
              <td><?= $lg['discount_code'] !== '' ? '<code dir="ltr">' . htmlspecialchars((string) $lg['discount_code']) . '</code>' : '—' ?></td>
              <td><span class="tag <?= $stCls ?>"><?= htmlspecialchars((string) $lg['status']) ?></span></td>
              <td class="cf"><?= safe_date((int) $lg['sent_at'], 'Y/m/d H:i') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1):
      $gaQs = fn(int $p) => 'automation.php?' . http_build_query(dr_params($dr) + ['page' => $p]);
    ?>
      <div class="card-foot" style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--bd)">
        <span class="cf" style="font-size:.8rem"><?= number_format($totalLogs) ?> · <?= $page ?> / <?= $totalPages ?></span>
        <div class="pager">
          <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= $gaQs(max(1, $page - 1)) ?>">‹</a>
          <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
            <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= $gaQs($p) ?>"><?= $p ?></a>
          <?php endfor; ?>
          <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= $gaQs(min($totalPages, $page + 1)) ?>">›</a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>

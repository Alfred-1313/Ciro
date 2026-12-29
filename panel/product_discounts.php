<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

pdisc_ensure_schema();
$t = $textbotlang['panel'];
$atx = pdisc_admin_tx();
$products = db_fetchAll($pdo, "SELECT code_product, name_product, price_product, currency, Location FROM product ORDER BY id");
$pmap = [];
foreach ($products as $pr) {
    $pmap[(string) $pr['code_product']] = $pr;
}
$filterProduct = trim((string) ($_GET['product'] ?? ''));

$errMap = [
    'invalid_code' => $t['pdiscErrInvalidCode'],
    'invalid_value' => $t['pdiscErrInvalidValue'],
    'percent_max' => $t['pdiscErrPercentMax'],
    'duplicate' => $t['pdiscErrDuplicate'],
    'not_found' => $t['pdiscErrNotFound'],
    'db_error' => $t['pdiscErrDb'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');
    $redirectProduct = trim((string) ($_POST['filter_product'] ?? $filterProduct));
    $redir = 'product_discounts.php' . ($redirectProduct !== '' ? '?' . http_build_query(['product' => $redirectProduct]) : '');

    if ($action === 'add' || $action === 'edit') {
        $codeProduct = trim((string) ($_POST['code_product'] ?? 'all'));
        if ($codeProduct === '') {
            $codeProduct = 'all';
        }
        $daysRaw = trim((string) ($_POST['days'] ?? ''));
        $daysWas = trim((string) ($_POST['days_was'] ?? ''));
        $payload = [
            'code' => (string) ($_POST['code'] ?? ''),
            'code_product' => $codeProduct,
            'mode' => ($_POST['mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent',
            'value' => (float) str_replace(',', '', trim((string) ($_POST['value'] ?? '0'))),
            'limit_total' => max(0, (int) ($_POST['limit_total'] ?? 0)),
            'limit_per_user' => max(0, (int) ($_POST['limit_per_user'] ?? 1)),
            'apply_scope' => in_array($_POST['apply_scope'] ?? 'both', ['buy', 'renew', 'both'], true) ? $_POST['apply_scope'] : 'both',
            'agent_scope' => in_array($_POST['agent_scope'] ?? 'all', ['all', 'f', 'n', 'n2'], true) ? $_POST['agent_scope'] : 'all',
            'lang' => in_array($_POST['lang'] ?? 'all', ['all', 'fa', 'en'], true) ? $_POST['lang'] : 'all',
            'first_buy_only' => !empty($_POST['first_buy_only']) ? 1 : 0,
            'enabled' => !empty($_POST['enabled']) ? 1 : 0,
        ];
        if ($action === 'add' || $daysRaw !== $daysWas) {
            if ($daysRaw === '' || $daysRaw === '0') {
                $payload['expiry'] = 0;
            } elseif (ctype_digit($daysRaw)) {
                $payload['expiry'] = time() + ((int) $daysRaw * 86400);
            } else {
                flash('error', $t['discNumberInvalid']);
                header('Location: ' . $redir);
                exit;
            }
        }
        if ($action === 'add') {
            [$ok, $res] = pdisc_add($payload);
        } else {
            [$ok, $res] = pdisc_update((int) ($_POST['edit_id'] ?? 0), $payload);
        }
        flash($ok ? 'success' : 'error', $ok ? $t['pdiscSaved'] : ($errMap[$res] ?? $t['pdiscErrDb']));
    } elseif ($action === 'bulk_add') {
        $codeProduct = trim((string) ($_POST['code_product'] ?? 'all'));
        if ($codeProduct === '') {
            $codeProduct = 'all';
        }
        $daysRaw = trim((string) ($_POST['days'] ?? '0'));
        $count = max(1, min(100, (int) ($_POST['bulk_count'] ?? 10)));
        $prefix = (string) ($_POST['bulk_prefix'] ?? 'CIRO');
        $payload = [
            'code_product' => $codeProduct,
            'mode' => ($_POST['mode'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent',
            'value' => (float) str_replace(',', '', trim((string) ($_POST['value'] ?? '0'))),
            'limit_total' => max(0, (int) ($_POST['limit_total'] ?? 1)),
            'limit_per_user' => max(0, (int) ($_POST['limit_per_user'] ?? 1)),
            'apply_scope' => in_array($_POST['apply_scope'] ?? 'both', ['buy', 'renew', 'both'], true) ? $_POST['apply_scope'] : 'both',
            'agent_scope' => in_array($_POST['agent_scope'] ?? 'all', ['all', 'f', 'n', 'n2'], true) ? $_POST['agent_scope'] : 'all',
            'lang' => in_array($_POST['lang'] ?? 'all', ['all', 'fa', 'en'], true) ? $_POST['lang'] : 'all',
            'first_buy_only' => !empty($_POST['first_buy_only']) ? 1 : 0,
            'enabled' => 1,
            'expiry' => ($daysRaw !== '' && ctype_digit($daysRaw) && (int) $daysRaw > 0) ? (time() + ((int) $daysRaw * 86400)) : 0,
        ];
        if ($payload['value'] <= 0) {
            flash('error', $t['pdiscErrInvalidValue']);
        } elseif ($payload['mode'] === 'percent' && $payload['value'] > 100) {
            flash('error', $t['pdiscErrPercentMax']);
        } else {
            $bulk = pdisc_add_bulk($payload, $count, $prefix, 6);
            if ($bulk['ok']) {
                $_SESSION['pdisc_bulk_result'] = $bulk['codes'];
                flash('success', sprintf($t['pdiscBulkDone'], (int) $bulk['created']));
            } else {
                flash('error', $t['pdiscErrDb']);
            }
        }
    } elseif ($action === 'toggle_master') {
        pdisc_set_enabled(!pdisc_is_enabled());
        flash('success', $t['pdiscMasterToggled']);
    } elseif ($action === 'toggle') {
        pdisc_toggle((int) ($_POST['id'] ?? 0));
        flash('success', $t['pdiscToggled']);
    } elseif ($action === 'reset') {
        pdisc_reset_usage((int) ($_POST['id'] ?? 0));
        flash('success', $t['pdiscResetDone']);
    } elseif ($action === 'delete') {
        pdisc_delete((int) ($_POST['id'] ?? 0));
        flash('success', $t['pdiscDeleted']);
    }
    header('Location: ' . $redir);
    exit;
}

$codes = pdisc_list($filterProduct !== '' ? $filterProduct : null);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 30;
$totalCodesFiltered = count($codes);
$totalPages = max(1, (int) ceil($totalCodesFiltered / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$pagedCodes = array_slice($codes, ($page - 1) * $perPage, $perPage);
$counts = pdisc_counts_by_product();
$totalCodes = array_sum($counts);
$botUname = function_exists('camp_bot_username') ? camp_bot_username() : (string) ($usernamebot ?? '');
$bulkResult = $_SESSION['pdisc_bulk_result'] ?? [];
unset($_SESSION['pdisc_bulk_result']);

$pageTitle = $t['pdiscPageTitle'];
$pageLede = $t['pdiscPageLede'];
$activeNav = 'product_discounts';
include __DIR__ . '/inc/layout_head.php';
?>

<?php if (!empty($bulkResult) && is_array($bulkResult)): ?>
<div class="card fade-up" style="margin-bottom:14px">
  <div class="card-head">
    <div class="card-title"><?= icon('layers', 15) ?> <?= htmlspecialchars($t['pdiscBulkResultTitle']) ?> (<?= count($bulkResult) ?>)</div>
    <button type="button" class="btn btn-ghost btn-sm" onclick="copyText('pdiscBulkOut', this)"><?= icon('copy', 13) ?> <?= htmlspecialchars($t['pdiscCopyAllBtn']) ?></button>
  </div>
  <div class="card-body">
    <textarea id="pdiscBulkOut" class="input" dir="ltr" rows="6" readonly style="font-family:monospace;font-size:.82rem"><?= htmlspecialchars(implode("\n", array_map(function ($bc) use ($botUname) {
      return $botUname !== '' ? ($bc . "  ->  https://t.me/{$botUname}?start=disc_{$bc}") : $bc;
    }, $bulkResult))) ?></textarea>
  </div>
</div>
<?php endif; ?>

<div class="card fade-up" style="margin-bottom:14px">
  <div class="card-body" style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap">
    <form method="GET" action="product_discounts.php" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <select name="product" class="select" style="width:auto;min-width:220px" onchange="this.form.submit()">
        <option value=""><?= htmlspecialchars($t['pdiscAllFilter']) ?> (<?= $totalCodes ?>)</option>
        <option value="all"<?= $filterProduct === 'all' ? ' selected' : '' ?>><?= htmlspecialchars($t['pdiscAllProducts']) ?> (<?= $counts['all'] ?? 0 ?>)</option>
        <?php foreach ($products as $pr): $cp = (string) $pr['code_product']; ?>
          <option value="<?= htmlspecialchars($cp) ?>"<?= $filterProduct === $cp ? ' selected' : '' ?>><?= htmlspecialchars((string) $pr['name_product']) ?> (<?= $counts[$cp] ?? 0 ?>)</option>
        <?php endforeach; ?>
      </select>
      <?php if ($filterProduct !== ''): ?>
        <a class="btn btn-ghost btn-sm" href="product_discounts.php"><?= htmlspecialchars($t['pdiscAllFilter']) ?></a>
      <?php endif; ?>
    </form>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <?php $pdiscMasterOn = pdisc_is_enabled(); ?>
      <form method="POST" action="product_discounts.php" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="toggle_master">
        <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
        <button type="submit" class="btn btn-sm <?= $pdiscMasterOn ? 'btn-ok' : 'btn-no' ?>"><?= icon('zap', 13) ?> <?= htmlspecialchars($pdiscMasterOn ? $t['pdiscMasterOn'] : $t['pdiscMasterOff']) ?></button>
      </form>
      <a class="btn btn-ghost btn-sm" href="bottext.php?group=pdisc"><?= icon('edit', 13) ?> <?= htmlspecialchars($t['pdiscEditTextsBtn']) ?></a>
      <a class="btn btn-ghost" href="product.php"><?= icon('package', 14) ?> <?= htmlspecialchars($t['productsTitle']) ?></a>
      <button class="btn btn-ghost" onclick="openModal('pdiscBulkModal')"><?= icon('layers', 14) ?> <?= htmlspecialchars($t['pdiscBulkBtn']) ?></button>
      <button class="btn btn-primary" onclick="openPdisc(null)"><?= icon('plus', 14) ?> <?= htmlspecialchars($t['pdiscAddBtn']) ?></button>
    </div>
  </div>
</div>

<div class="card fade-up d1">
  <?php if (empty($codes)): ?>
    <div class="empty" style="padding:60px 20px">
      <p><?= htmlspecialchars($t['pdiscEmpty']) ?></p>
      <button class="btn btn-primary" style="margin-top:14px" onclick="openPdisc(null)"><?= icon('plus', 14) ?> <?= htmlspecialchars($t['pdiscAddBtn']) ?></button>
    </div>
  <?php else: ?>
    <div class="toolbar">
      <div class="toolbar-title"><?= htmlspecialchars($t['pdiscPageTitle']) ?> <small>(<?= count($codes) ?>)</small></div>
      <div class="search-box" style="min-width:220px">
        <?= icon('search', 14) ?>
        <input type="text" placeholder="<?= htmlspecialchars($t['pdiscSearchPlaceholder']) ?>" data-filter="pdiscTbl">
        <button type="button" class="search-clear">✕</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table id="pdiscTbl" class="tbl-xl">
        <thead>
          <tr>
            <th>#</th>
            <th><?= htmlspecialchars($t['pdiscColCode']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColProduct']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColValue']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColUsage']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColExpiry']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColScope']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColStatus']) ?></th>
            <th><?= htmlspecialchars($t['pdiscColActions']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $rowOffset = ($page - 1) * $perPage;
          foreach ($pagedCodes as $i => $c):
            $st = (string) $c['status'];
            $limTotal = (int) ($c['limit_total'] ?? 0);
            $usageText = $limTotal > 0 ? ((int) $c['used_count'] . ' / ' . $limTotal) : ((int) $c['used_count'] . ' / ' . $t['pdiscUnlimited']);
            $daysLeft = (int) ($c['expiry'] ?? 0) <= 0 ? '0' : ((int) $c['expiry'] > time() ? (string) (int) ceil(((int) $c['expiry'] - time()) / 86400) : '');
            $cForJs = $c + ['days_left' => $daysLeft];
            $tagCls = $st === 'active' ? 'tag-ok' : 'tag-no';
          ?>
            <tr>
              <td class="cf"><?= $rowOffset + $i + 1 ?></td>
              <td><code dir="ltr" style="font-weight:700"><?= htmlspecialchars((string) $c['code']) ?></code></td>
              <td><?= htmlspecialchars((string) $c['product_name']) ?></td>
              <td class="cn cs"><?= htmlspecialchars(pdisc_value_label($c, $c['product_currency'] ?? null)) ?></td>
              <td class="cn"><?= htmlspecialchars($usageText) ?><div class="set-hint"><?= htmlspecialchars($t['pdiscFieldLimitPerUser']) ?>: <?= (int) $c['limit_per_user'] > 0 ? (int) $c['limit_per_user'] : htmlspecialchars($t['pdiscUnlimited']) ?></div></td>
              <td class="cf"><?= htmlspecialchars(pdisc_expiry_label((int) ($c['expiry'] ?? 0), 'fa')) ?></td>
              <td><span class="tag tag-info"><?= htmlspecialchars(pdisc_scope_label((string) $c['apply_scope'], $atx)) ?></span><?php if (!empty($c['first_buy_only'])): ?><div class="set-hint"><?= htmlspecialchars($t['pdiscFieldFirstBuy']) ?></div><?php endif; ?></td>
              <td><span class="tag <?= $tagCls ?>"><?= htmlspecialchars(pdisc_status_label($st, $atx)) ?></span></td>
              <td>
                <div style="display:flex;gap:5px;flex-wrap:wrap">
                  <?php if ($botUname !== ''): $dlUrl = 'https://t.me/' . rawurlencode($botUname) . '?start=disc_' . rawurlencode((string) $c['code']); ?>
                    <button type="button" class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($t['pdiscCopyLinkBtn']) ?>" onclick="copyStr(<?= htmlspecialchars(json_encode($dlUrl), ENT_QUOTES) ?>, this)"><?= icon('link', 13) ?></button>
                  <?php endif; ?>
                  <form method="POST" action="product_discounts.php" style="display:inline">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" title="<?= !empty($c['enabled']) ? htmlspecialchars($atx['statusDisabled'] ?? 'غیرفعال') : htmlspecialchars($atx['statusActive'] ?? 'فعال') ?>"><?= icon('power', 13) ?></button>
                  </form>
                  <button type="button" class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($t['pdiscEditTitle']) ?>"
                    onclick="openPdisc(<?= htmlspecialchars(json_encode($cForJs, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>)"><?= icon('edit', 13) ?></button>
                  <form method="POST" action="product_discounts.php" style="display:inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(sprintf($t['pdiscResetConfirm'], $c['code']), JSON_UNESCAPED_UNICODE)) ?>)">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="reset">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
                    <button type="submit" class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($t['discResetUsage']) ?>"><?= icon('repeat', 13) ?></button>
                  </form>
                  <form method="POST" action="product_discounts.php" style="display:inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode(sprintf($t['pdiscDeleteConfirm'], $c['code']), JSON_UNESCAPED_UNICODE)) ?>)">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
                    <button type="submit" class="btn btn-no btn-sm btn-icon" title="<?= htmlspecialchars($t['productDeleteBtn']) ?>"><?= icon('trash', 13) ?></button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages > 1):
      $pdQs = fn(int $p) => 'product_discounts.php?' . http_build_query(array_filter(['product' => $filterProduct, 'page' => $p]));
    ?>
      <div class="card-foot" style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--bd)">
        <span class="cf" style="font-size:.8rem"><?= number_format($totalCodesFiltered) ?> · <?= $page ?> / <?= $totalPages ?></span>
        <div class="pager">
          <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= $pdQs(max(1, $page - 1)) ?>">‹</a>
          <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
            <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= $pdQs($p) ?>"><?= $p ?></a>
          <?php endfor; ?>
          <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= $pdQs(min($totalPages, $page + 1)) ?>">›</a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="modal-veil" id="pdiscModal">
  <div class="modal">
    <div class="modal-head">
      <h3 id="pdiscTitle"><?= htmlspecialchars($t['pdiscAddTitle']) ?></h3>
      <button class="modal-x" onclick="closeModal('pdiscModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST" action="product_discounts.php">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" id="pdiscAction" value="add">
        <input type="hidden" name="edit_id" id="pdiscId" value="">
        <input type="hidden" name="days_was" id="pdiscDaysWas" value="0">
        <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
        <div class="form-grid">
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldCode']) ?> *</label>
            <div style="display:flex;gap:6px">
              <input type="text" name="code" id="pdiscCode" class="input" dir="ltr" maxlength="32" placeholder="OFF30" required>
              <button type="button" class="btn btn-ghost btn-sm" onclick="genPdiscCode()"><?= htmlspecialchars($t['pdiscRandomBtn']) ?></button>
            </div>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldProduct']) ?></label>
            <select name="code_product" id="pdiscProduct" class="select">
              <option value="all"><?= htmlspecialchars($t['pdiscAllProducts']) ?></option>
              <?php foreach ($products as $pr): ?>
                <option value="<?= htmlspecialchars((string) $pr['code_product']) ?>"><?= htmlspecialchars((string) $pr['name_product']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldMode']) ?></label>
            <select name="mode" id="pdiscMode" class="select">
              <option value="percent"><?= htmlspecialchars($t['discPercent']) ?> (%)</option>
              <option value="fixed"><?= htmlspecialchars($t['discFixed']) ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldValue']) ?> *</label>
            <input type="text" name="value" id="pdiscValue" class="input" inputmode="decimal" dir="ltr" placeholder="20" required>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLimitTotal']) ?></label>
            <input type="number" name="limit_total" id="pdiscLimitTotal" class="input" min="0" value="0">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLimitPerUser']) ?></label>
            <input type="number" name="limit_per_user" id="pdiscLimitPerUser" class="input" min="0" value="1">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldDays']) ?></label>
            <input type="text" name="days" id="pdiscDays" class="input" inputmode="numeric" dir="ltr" value="0">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldScope']) ?></label>
            <select name="apply_scope" id="pdiscScope" class="select">
              <option value="both"><?= htmlspecialchars($atx['scopeBoth'] ?? 'خرید و تمدید') ?></option>
              <option value="buy"><?= htmlspecialchars($atx['scopeBuy'] ?? 'فقط خرید') ?></option>
              <option value="renew"><?= htmlspecialchars($atx['scopeRenew'] ?? 'فقط تمدید') ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldAgent']) ?></label>
            <select name="agent_scope" id="pdiscAgent" class="select">
              <option value="all"><?= htmlspecialchars($atx['agentAll'] ?? 'همه کاربران') ?></option>
              <option value="f"><?= htmlspecialchars($atx['agentF'] ?? 'کاربر عادی') ?></option>
              <option value="n"><?= htmlspecialchars($atx['agentN'] ?? 'نماینده') ?></option>
              <option value="n2"><?= htmlspecialchars($atx['agentN2'] ?? 'نماینده پیشرفته') ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLang'] ?? $t['bcFieldLang']) ?></label>
            <select name="lang" id="pdiscLang" class="select">
              <option value="all"><?= htmlspecialchars($t['bcLangAll']) ?></option>
              <option value="fa">فارسی (fa)</option>
              <option value="en">English (en)</option>
            </select>
          </div>
          <div class="field" style="display:flex;align-items:flex-end;gap:14px;padding-bottom:8px">
            <label class="lang-chip"><input type="checkbox" name="first_buy_only" id="pdiscFirstBuy" value="1"> <?= htmlspecialchars($t['pdiscFieldFirstBuy']) ?></label>
            <label class="lang-chip"><input type="checkbox" name="enabled" id="pdiscEnabled" value="1" checked> <?= htmlspecialchars($t['pdiscFieldEnabled']) ?></label>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= htmlspecialchars($t['pdiscSaveBtn']) ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('pdiscModal')"><?= htmlspecialchars($t['categoryCancelBtn']) ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-veil" id="pdiscBulkModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= htmlspecialchars($t['pdiscBulkTitle']) ?></h3>
      <button class="modal-x" onclick="closeModal('pdiscBulkModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST" action="product_discounts.php">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="bulk_add">
        <input type="hidden" name="filter_product" value="<?= htmlspecialchars($filterProduct) ?>">
        <div class="form-grid">
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscBulkCount']) ?></label>
            <input type="number" name="bulk_count" class="input" min="1" max="100" value="10" required>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscBulkPrefix']) ?></label>
            <input type="text" name="bulk_prefix" class="input" dir="ltr" maxlength="10" value="CIRO" placeholder="CIRO">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldProduct']) ?></label>
            <select name="code_product" class="select">
              <option value="all"><?= htmlspecialchars($t['pdiscAllProducts']) ?></option>
              <?php foreach ($products as $pr): ?>
                <option value="<?= htmlspecialchars((string) $pr['code_product']) ?>"<?= $filterProduct === (string) $pr['code_product'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $pr['name_product']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldMode']) ?></label>
            <select name="mode" class="select">
              <option value="percent"><?= htmlspecialchars($t['discPercent']) ?> (%)</option>
              <option value="fixed"><?= htmlspecialchars($t['discFixed']) ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldValue']) ?> *</label>
            <input type="text" name="value" class="input" inputmode="decimal" dir="ltr" placeholder="20" required>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLimitTotal']) ?></label>
            <input type="number" name="limit_total" class="input" min="0" value="1">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLimitPerUser']) ?></label>
            <input type="number" name="limit_per_user" class="input" min="0" value="1">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldDays']) ?></label>
            <input type="text" name="days" class="input" inputmode="numeric" dir="ltr" value="7">
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldScope']) ?></label>
            <select name="apply_scope" class="select">
              <option value="both"><?= htmlspecialchars($atx['scopeBoth'] ?? 'خرید و تمدید') ?></option>
              <option value="buy"><?= htmlspecialchars($atx['scopeBuy'] ?? 'فقط خرید') ?></option>
              <option value="renew"><?= htmlspecialchars($atx['scopeRenew'] ?? 'فقط تمدید') ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['pdiscFieldLang'] ?? $t['bcFieldLang']) ?></label>
            <select name="lang" class="select">
              <option value="all"><?= htmlspecialchars($t['bcLangAll']) ?></option>
              <option value="fa">فارسی (fa)</option>
              <option value="en">English (en)</option>
            </select>
          </div>
          <div class="field" style="display:flex;align-items:flex-end;gap:14px;padding-bottom:8px">
            <label class="lang-chip"><input type="checkbox" name="first_buy_only" value="1"> <?= htmlspecialchars($t['pdiscFieldFirstBuy']) ?></label>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('layers', 13) ?> <?= htmlspecialchars($t['pdiscBulkSubmitBtn']) ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('pdiscBulkModal')"><?= htmlspecialchars($t['categoryCancelBtn']) ?></button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  window.copyStr = function (s, btn) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(s);
    } else {
      var ta = document.createElement('textarea'); ta.value = s; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta);
    }
    if (btn) { var old = btn.style.opacity; btn.style.opacity = '0.5'; setTimeout(function () { btn.style.opacity = old; }, 350); }
  };
  window.copyText = function (id, btn) {
    var el = document.getElementById(id);
    if (!el) return;
    window.copyStr(el.value, btn);
  };
  var defaultProd = <?= json_encode($filterProduct !== '' ? $filterProduct : 'all') ?>;
  var $ = function (id) { return document.getElementById(id); };
  window.genPdiscCode = function () {
    var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    var out = 'CIRO-';
    for (var i = 0; i < 6; i++) out += chars.charAt(Math.floor(Math.random() * chars.length));
    $('pdiscCode').value = out;
  };
  window.openPdisc = function (c) {
    var edit = !!c;
    c = c || {};
    $('pdiscTitle').textContent = edit ? <?= json_encode($t['pdiscEditTitle']) ?> : <?= json_encode($t['pdiscAddTitle']) ?>;
    $('pdiscAction').value = edit ? 'edit' : 'add';
    $('pdiscId').value = c.id || '';
    $('pdiscCode').value = c.code || '';
    $('pdiscProduct').value = edit ? (c.code_product || 'all') : defaultProd;
    $('pdiscMode').value = c.mode || 'percent';
    $('pdiscValue').value = edit ? String(c.value || '').replace(/\.00$/, '') : '';
    $('pdiscLimitTotal').value = edit ? (c.limit_total || 0) : 0;
    $('pdiscLimitPerUser').value = edit ? (c.limit_per_user != null ? c.limit_per_user : 1) : 1;
    var dl = edit ? (c.days_left != null ? String(c.days_left) : '0') : '0';
    $('pdiscDays').value = dl;
    $('pdiscDaysWas').value = dl;
    $('pdiscScope').value = c.apply_scope || 'both';
    $('pdiscAgent').value = c.agent_scope || 'all';
    if ($('pdiscLang')) $('pdiscLang').value = c.lang || 'all';
    $('pdiscFirstBuy').checked = edit ? (String(c.first_buy_only) === '1') : false;
    $('pdiscEnabled').checked = edit ? (String(c.enabled) === '1') : true;
    openModal('pdiscModal');
  };
})();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>

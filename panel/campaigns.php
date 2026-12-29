<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/inc/langsync.php';
require_once __DIR__ . '/inc/daterange.php';
require_auth();

camp_ensure_schema();
$t = $textbotlang['panel'];
$botUname = camp_bot_username();
$dr = dr_read();
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

$channelTypes = [
    'telegram_ads' => $t['campTypeTgAds'],
    'channel_post' => $t['campTypeChannel'],
    'uploader_bot' => $t['campTypeUploader'],
    'proxy_sponsor' => $t['campTypeProxy'],
    'mini_app' => $t['campTypeMiniApp'],
    'influencer' => $t['campTypeInfluencer'],
    'other' => $t['campTypeOther'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $editId = max(0, (int) ($_POST['edit_id'] ?? 0));
        $spendRaw = str_replace([',', ' ', '٬'], '', trim((string) ($_POST['ad_spend'] ?? '0')));
        [$ok, $err] = camp_save([
            'slug' => (string) ($_POST['slug'] ?? ''),
            'title' => (string) ($_POST['title'] ?? ''),
            'channel_type' => (string) ($_POST['channel_type'] ?? 'channel_post'),
            'ad_spend' => ctype_digit($spendRaw) ? (int) $spendRaw : 0,
            'notes' => (string) ($_POST['notes'] ?? ''),
            'enabled' => 1,
        ], $editId);
        if ($ok) {
            flash('success', $t['campSaved']);
        } else {
            $errText = $err === 'duplicate' ? $t['campErrDup'] : ($err === 'invalid_slug' ? $t['campErrSlug'] : $t['campErrDb']);
            flash('error', $errText);
        }
    } elseif ($action === 'toggle_master') {
        camp_set_enabled(!camp_is_enabled());
        flash('success', $t['campMasterToggled']);
    } elseif ($action === 'toggle') {
        camp_toggle((int) ($_POST['id'] ?? 0));
        flash('success', $t['campToggled']);
    } elseif ($action === 'delete') {
        camp_delete((int) ($_POST['id'] ?? 0));
        flash('success', $t['campDeleted']);
    }

    header('Location: campaigns.php');
    exit;
}

$campaigns = camp_list();
$enriched = [];
$totStarts = 0;
$totBuyers = 0;
$totCash = 0.0;
$totRevByCur = [];
$totSpend = 0;

foreach ($campaigns as $c) {
    $st = camp_stats((string) $c['slug'], (int) $c['ad_spend'], $dr['from'], $dr['to']);
    $totStarts += $st['starts'];
    $totBuyers += $st['buyers'];
    $totCash += $st['cash_revenue'] > 0 ? $st['cash_revenue'] : $st['orders_revenue'];
    foreach (($st['revenue_by_currency'] ?? []) as $curCode => $curAmt) {
        $totRevByCur[$curCode] = ($totRevByCur[$curCode] ?? 0.0) + (float) $curAmt;
    }
    $totSpend += (int) $c['ad_spend'];
    $enriched[] = ['camp' => $c, 'stats' => $st];
}
$totalCamps = count($enriched);
$totalPages = max(1, (int) ceil($totalCamps / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$pagedEnriched = array_slice($enriched, ($page - 1) * $perPage, $perPage);

$avgConv = $totStarts > 0 ? round(($totBuyers / $totStarts) * 100, 1) : 0.0;
$totalRoas = $totSpend > 0 ? round($totCash / $totSpend, 2) : 0.0;

$pageTitle = $t['campPageTitle'];
$pageLede = $t['campPageLede'];
$activeNav = 'campaigns';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="stats fade-up" style="margin-bottom:18px">
  <div class="stat fade-up">
    <div class="stat-label"><?= htmlspecialchars($t['campStatCount']) ?></div>
    <div class="stat-num"><?= number_format(count($campaigns)) ?></div>
    <div class="stat-meta"><?= icon('link', 13) ?> start=camp_</div>
  </div>
  <div class="stat fade-up d1">
    <div class="stat-label"><?= htmlspecialchars($t['campStatStarts']) ?></div>
    <div class="stat-num"><?= number_format($totStarts) ?></div>
    <div class="stat-meta"><?= icon('users', 13) ?> <?= htmlspecialchars($t['campStatUnique']) ?></div>
  </div>
  <div class="stat ok fade-up d2">
    <div class="stat-label"><?= htmlspecialchars($t['campStatBuyers']) ?></div>
    <div class="stat-num"><?= number_format($totBuyers) ?></div>
    <div class="stat-meta"><?= icon('trending-up', 13) ?> <?= $avgConv ?>% <?= htmlspecialchars($t['campColConv']) ?></div>
  </div>
  <div class="stat fade-up d3">
    <div class="stat-label"><?= htmlspecialchars($t['campStatRevenue']) ?></div>
    <div class="stat-num"<?= count($totRevByCur) > 1 ? ' style="font-size:1.15rem;line-height:1.6"' : '' ?>><?= $totRevByCur ? web_money_lines($totRevByCur) : '0' ?></div>
    <div class="stat-meta"><?= icon('coins', 13) ?> ROAS: <?= $totSpend > 0 ? $totalRoas . 'x' : '—' ?><?= $dr['active'] ? ' · ' . htmlspecialchars(dr_text($dr)) : '' ?></div>
  </div>
</div>

<div class="card fade-up d1">
  <div class="toolbar" style="flex-wrap:wrap;gap:10px">
    <div class="toolbar-title"><?= htmlspecialchars($t['campPageTitle']) ?> <small>(<?= count($campaigns) ?>)</small></div>
    <form method="GET" action="campaigns.php" style="display:flex;gap:8px;align-items:center;margin:0">
      <?= dr_control($dr) ?>
    </form>
    <div class="toolbar-end" style="margin-inline-start:auto;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <?php $campMasterOn = camp_is_enabled(); ?>
      <form method="POST" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="toggle_master">
        <button type="submit" class="btn btn-sm <?= $campMasterOn ? 'btn-ok' : 'btn-no' ?>"><?= icon('zap', 13) ?> <?= htmlspecialchars($campMasterOn ? $t['campMasterOn'] : $t['campMasterOff']) ?></button>
      </form>
      <button type="button" class="btn btn-primary btn-sm" onclick="openCampModal(null)"><?= icon('plus', 13) ?> <?= htmlspecialchars($t['campAddBtn']) ?></button>
    </div>
  </div>

  <?php if (empty($enriched)): ?>
    <div class="empty" style="padding:55px 20px">
      <p><?= htmlspecialchars($t['campEmpty']) ?></p>
      <button type="button" class="btn btn-primary" style="margin-top:12px" onclick="openCampModal(null)"><?= icon('plus', 14) ?> <?= htmlspecialchars($t['campAddBtn']) ?></button>
    </div>
  <?php else: ?>
    <div class="tbl-wrap">
      <table class="tbl-xl">
        <thead>
          <tr>
            <th><?= htmlspecialchars($t['campColTitle']) ?></th>
            <th><?= htmlspecialchars($t['campColType']) ?></th>
            <th><?= htmlspecialchars($t['campColClicks']) ?></th>
            <th><?= htmlspecialchars($t['campColStarts']) ?></th>
            <th><?= htmlspecialchars($t['campColTests']) ?></th>
            <th><?= htmlspecialchars($t['campColBuyers']) ?></th>
            <th><?= htmlspecialchars($t['campColConv']) ?></th>
            <th><?= htmlspecialchars($t['campColRevenue']) ?></th>
            <th><?= htmlspecialchars($t['campColSpend']) ?></th>
            <th>CAC / ROAS</th>
            <th><?= htmlspecialchars($t['campColActions']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pagedEnriched as $item):
            $c = $item['camp'];
            $s = $item['stats'];
            $slug = (string) $c['slug'];
            $link = $botUname !== '' ? "https://t.me/{$botUname}?start=camp_{$slug}" : "?start=camp_{$slug}";
            $revByCur = is_array($s['revenue_by_currency'] ?? null) ? $s['revenue_by_currency'] : [];
            $roasCls = $s['roas'] >= 2.0 ? 'tag-ok' : ($s['roas'] >= 1.0 ? 'tag-warn' : ($c['ad_spend'] > 0 ? 'tag-no' : 'tag-plain'));
            $jsObj = htmlspecialchars(json_encode([
                'id' => (int) $c['id'],
                'slug' => $slug,
                'title' => (string) $c['title'],
                'channel_type' => (string) $c['channel_type'],
                'ad_spend' => (int) $c['ad_spend'],
                'notes' => (string) ($c['notes'] ?? ''),
            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
          ?>
            <tr>
              <td>
                <div style="display:flex;align-items:center;gap:6px;font-weight:600">
                  <?= htmlspecialchars((string) $c['title']) ?>
                  <span class="tag <?= !empty($c['enabled']) ? 'tag-ok' : 'tag-no' ?>" style="font-size:.66rem"><?= !empty($c['enabled']) ? htmlspecialchars($t['rrTagOn']) : htmlspecialchars($t['rrTagOff']) ?></span>
                </div>
                <div class="cm cf" dir="ltr" style="font-size:.72rem">camp_<?= htmlspecialchars($slug) ?></div>
              </td>
              <td><span class="tag tag-plain"><?= htmlspecialchars($channelTypes[$c['channel_type']] ?? $c['channel_type']) ?></span></td>
              <td class="cn"><?= number_format((int) $c['clicks']) ?></td>
              <td class="cn cs"><?= number_format($s['starts']) ?></td>
              <td class="cn"><?= number_format($s['tests']) ?></td>
              <td class="cn cs"><?= number_format($s['buyers']) ?><?php if ($s['repeat_buyers'] > 0): ?><div class="cf" style="font-size:.7rem"><?= $s['repeat_buyers'] ?> <?= htmlspecialchars($t['campRepeatLabel']) ?></div><?php endif; ?></td>
              <td class="cn"><?= $s['conv_rate'] ?>%</td>
              <td class="cn cs" style="white-space:nowrap"><?= $revByCur ? web_money_lines($revByCur) : '0' ?></td>
              <td class="cn" style="white-space:nowrap"><?= (int) $c['ad_spend'] > 0 ? number_format((int) $c['ad_spend']) : '—' ?></td>
              <td style="white-space:nowrap">
                <div class="cn" style="font-size:.78rem"><?= $s['cac'] > 0 ? number_format($s['cac']) : '—' ?></div>
                <span class="tag <?= $roasCls ?>"><?= (int) $c['ad_spend'] > 0 ? ($s['roas'] . 'x') : '—' ?></span>
              </td>
              <td>
                <div style="display:flex;gap:5px">
                  <form method="POST" style="margin:0">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <button type="submit" class="btn <?= !empty($c['enabled']) ? 'btn-ghost' : 'btn-ok' ?> btn-sm btn-icon" title="<?= !empty($c['enabled']) ? htmlspecialchars($t['rrTagOff']) : htmlspecialchars($t['rrTagOn']) ?>"><?= icon('power', 13) ?></button>
                  </form>
                  <button type="button" class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($t['campCopyLinkBtn']) ?>" onclick="copyCamp(<?= htmlspecialchars(json_encode($link), ENT_QUOTES) ?>, this)"><?= icon('copy', 13) ?></button>
                  <button type="button" class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($t['campEditTitle']) ?>" onclick='openCampModal(<?= $jsObj ?>)'><?= icon('edit', 13) ?></button>
                  <form method="POST" style="margin:0" onsubmit="return confirm(<?= htmlspecialchars(json_encode(sprintf($t['campDeleteConfirm'], $c['title']), JSON_UNESCAPED_UNICODE)) ?>)">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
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
      $cpQs = fn(int $p) => 'campaigns.php?' . http_build_query(dr_params($dr) + ['page' => $p]);
    ?>
      <div class="card-foot" style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--bd)">
        <span class="cf" style="font-size:.8rem"><?= number_format($totalCamps) ?> · <?= $page ?> / <?= $totalPages ?></span>
        <div class="pager">
          <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= $cpQs(max(1, $page - 1)) ?>">‹</a>
          <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
            <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= $cpQs($p) ?>"><?= $p ?></a>
          <?php endfor; ?>
          <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= $cpQs(min($totalPages, $page + 1)) ?>">›</a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="modal-veil" id="campModal">
  <div class="modal">
    <div class="modal-head">
      <h3 id="campModalTitle"><?= htmlspecialchars($t['campAddTitle']) ?></h3>
      <button class="modal-x" onclick="closeModal('campModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="edit_id" id="campEditId" value="0">
        <div class="form-grid">
          <div class="field">
            <label><?= htmlspecialchars($t['campFieldSlug']) ?> *</label>
            <input type="text" name="slug" id="campSlug" class="input" dir="ltr" maxlength="40" placeholder="uploader1" required>
            <span class="field-hint"><?= htmlspecialchars($t['campSlugHint']) ?></span>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['campFieldTitle']) ?> *</label>
            <input type="text" name="title" id="campTitle" class="input" maxlength="150" placeholder="<?= htmlspecialchars($t['campTitlePlaceholder']) ?>" required>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['campFieldType']) ?></label>
            <select name="channel_type" id="campType" class="select">
              <?php foreach ($channelTypes as $ck => $cl): ?>
                <option value="<?= $ck ?>"><?= htmlspecialchars($cl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= htmlspecialchars($t['campFieldSpend']) ?></label>
            <input type="number" name="ad_spend" id="campSpend" class="input" min="0" step="1000" value="0">
          </div>
        </div>
        <div class="field">
          <label><?= htmlspecialchars($t['campFieldNotes']) ?></label>
          <textarea name="notes" id="campNotes" class="input" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= htmlspecialchars($t['campSaveBtn']) ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('campModal')"><?= htmlspecialchars($t['categoryCancelBtn']) ?></button>
      </div>
    </form>
  </div>
</div>

<script>
function copyCamp(text, btn) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text);
  } else {
    var ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta);
  }
  var o = btn.style.opacity; btn.style.opacity = '0.45'; setTimeout(function () { btn.style.opacity = o; }, 350);
}
function openCampModal(c) {
  var edit = !!c;
  c = c || {};
  document.getElementById('campModalTitle').textContent = edit ? <?= json_encode($t['campEditTitle']) ?> : <?= json_encode($t['campAddTitle']) ?>;
  document.getElementById('campEditId').value = c.id || 0;
  document.getElementById('campSlug').value = c.slug || '';
  document.getElementById('campTitle').value = c.title || '';
  document.getElementById('campType').value = c.channel_type || 'channel_post';
  document.getElementById('campSpend').value = c.ad_spend || 0;
  document.getElementById('campNotes').value = c.notes || '';
  openModal('campModal');
}
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>

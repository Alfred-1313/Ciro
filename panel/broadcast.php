<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

growth_ensure_schema();
camp_ensure_schema();
$t = $textbotlang['panel'];
$campaigns = camp_list();

$segments = [
    'test_no_buy' => $t['bcSegTestNoBuy'],
    'inactive_days' => $t['bcSegInactive'],
    'active_buyers' => $t['bcSegActiveBuyers'],
    'vip_buyers' => $t['bcSegVip'],
    'resellers_all' => $t['bcSegResellersAll'],
    'resellers_risk' => $t['bcSegResellersRisk'],
    'campaign' => $t['bcSegCampaign'],
    'all' => $t['bcSegAll'],
];

$selSeg = (string) ($_POST['segment'] ?? $_GET['segment'] ?? 'test_no_buy');
if (!array_key_exists($selSeg, $segments)) {
    $selSeg = 'test_no_buy';
}
$selLang = (string) ($_POST['lang'] ?? $_GET['lang'] ?? 'all');
$selDays = max(1, (int) ($_POST['days'] ?? $_GET['days'] ?? 30));
$selMinSpent = max(1, (int) ($_POST['min_spent'] ?? $_GET['min_spent'] ?? 1000000));
$selSlug = (string) ($_POST['slug'] ?? $_GET['slug'] ?? '');
$msgDraft = (string) ($_POST['message'] ?? '');
$btnType = (string) ($_POST['btn_type'] ?? 'buy');
$pinMsg = (($_POST['pin'] ?? 'no') === 'yes') ? 'yes' : 'no';

$cronDir = dirname(__DIR__) . '/cronbot';
$usersFile = $cronDir . '/users.json';
$infoFile = $cronDir . '/info';
$queueLeft = 0;
if (is_file($usersFile)) {
    $qData = json_decode((string) @file_get_contents($usersFile), true);
    if (is_array($qData)) {
        $queueLeft = count($qData);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'cancel_queue') {
        @file_put_contents($usersFile, '[]');
        @unlink($usersFile);
        @unlink($infoFile);
        flash('success', $t['bcQueueCanceled']);
        header('Location: broadcast.php');
        exit;
    }

    if ($action === 'send_test') {
        $adminRow = db_fetch($pdo, "SELECT id_admin FROM admin WHERE username = ?", [$_SESSION['admin_user'] ?? '']);
        $adminId = (string) ($adminRow['id_admin'] ?? '');
        if ($adminId === '' || trim($msgDraft) === '') {
            flash('error', $t['bcErrEmpty']);
        } else {
            $resp = sendmessage($adminId, $msgDraft, null, 'HTML');
            flash(is_array($resp) && !empty($resp['ok']) ? 'success' : 'error', is_array($resp) && !empty($resp['ok']) ? $t['bcTestSent'] : $t['bcTestFailed']);
        }
    } elseif ($action === 'enqueue') {
        if (trim($msgDraft) === '') {
            flash('error', $t['bcErrEmpty']);
        } else {
            $ids = growth_segment_user_ids($selSeg, [
                'lang' => $selLang,
                'days' => $selDays,
                'min_spent' => $selMinSpent,
                'slug' => $selSlug,
            ]);
            $adminRow = db_fetch($pdo, "SELECT id_admin FROM admin WHERE username = ?", [$_SESSION['admin_user'] ?? '']);
            $adminId = (string) ($adminRow['id_admin'] ?? '');
            $enqueueLang = $selLang === 'en' ? 'en' : 'fa';
            [$ok, $res] = growth_broadcast_enqueue($ids, $msgDraft, $btnType, $pinMsg, $enqueueLang, $adminId);
            if ($ok) {
                flash('success', sprintf($t['bcEnqueued'], (int) $res));
                header('Location: broadcast.php');
                exit;
            }
            flash('error', $res === 'busy' ? $t['bcErrBusy'] : $t['bcErrNoTargets']);
        }
    }
}

$targetIds = growth_segment_user_ids($selSeg, [
    'lang' => $selLang,
    'days' => $selDays,
    'min_spent' => $selMinSpent,
    'slug' => $selSlug,
]);
$targetCount = count($targetIds);

$pageTitle = $t['bcPageTitle'];
$pageLede = $t['bcPageLede'];
$activeNav = 'broadcast';
include __DIR__ . '/inc/layout_head.php';
?>

<?php if ($queueLeft > 0): ?>
<div class="notice notice-warn fade-up" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
  <span><?= icon('clock', 15) ?> <?= sprintf($t['bcQueueActive'], $queueLeft) ?></span>
  <form method="POST" style="margin:0">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="action" value="cancel_queue">
    <button type="submit" class="btn btn-no btn-sm"><?= icon('close', 13) ?> <?= htmlspecialchars($t['bcCancelQueueBtn']) ?></button>
  </form>
</div>
<?php endif; ?>

<div class="card fade-up" style="margin-bottom:16px">
  <div class="card-head">
    <div class="card-title"><?= icon('users', 16) ?> <?= htmlspecialchars($t['bcStepSegment']) ?></div>
    <span class="tag tag-info"><?= sprintf($t['bcMatchedCount'], number_format($targetCount)) ?></span>
  </div>
  <form method="GET" action="broadcast.php" class="card-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end">
    <div class="field" style="margin:0">
      <label><?= htmlspecialchars($t['bcFieldSegment']) ?></label>
      <select name="segment" class="select" onchange="this.form.submit()">
        <?php foreach ($segments as $sk => $sl): ?>
          <option value="<?= $sk ?>"<?= $selSeg === $sk ? ' selected' : '' ?>><?= htmlspecialchars($sl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="margin:0">
      <label><?= htmlspecialchars($t['bcFieldLang']) ?></label>
      <select name="lang" class="select" onchange="this.form.submit()">
        <option value="all"<?= $selLang === 'all' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcLangAll']) ?></option>
        <option value="fa"<?= $selLang === 'fa' ? ' selected' : '' ?>>فارسی (fa)</option>
        <option value="en"<?= $selLang === 'en' ? ' selected' : '' ?>>English (en)</option>
      </select>
    </div>
    <?php if ($selSeg === 'inactive_days'): ?>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['bcFieldDays']) ?></label>
        <input type="number" name="days" class="input" min="1" value="<?= $selDays ?>">
      </div>
    <?php elseif ($selSeg === 'vip_buyers'): ?>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['bcFieldMinSpent']) ?></label>
        <input type="number" name="min_spent" class="input" min="1000" step="50000" value="<?= $selMinSpent ?>">
      </div>
    <?php elseif ($selSeg === 'campaign'): ?>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['campFieldSlug']) ?></label>
        <select name="slug" class="select">
          <option value="">—</option>
          <?php foreach ($campaigns as $cp): ?>
            <option value="<?= htmlspecialchars((string) $cp['slug']) ?>"<?= $selSlug === (string) $cp['slug'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $cp['title']) ?> (<?= htmlspecialchars((string) $cp['slug']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>
    <div>
      <button type="submit" class="btn btn-ghost btn-sm"><?= icon('refresh-cw', 13) ?> <?= htmlspecialchars($t['bcPreviewBtn']) ?></button>
    </div>
  </form>
</div>

<div class="card fade-up d1">
  <div class="card-head">
    <div class="card-title"><?= icon('send', 16) ?> <?= htmlspecialchars($t['bcStepCompose']) ?></div>
  </div>
  <form method="POST" class="card-body" style="display:flex;flex-direction:column;gap:12px">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="segment" value="<?= htmlspecialchars($selSeg) ?>">
    <input type="hidden" name="lang" value="<?= htmlspecialchars($selLang) ?>">
    <input type="hidden" name="days" value="<?= $selDays ?>">
    <input type="hidden" name="min_spent" value="<?= $selMinSpent ?>">
    <input type="hidden" name="slug" value="<?= htmlspecialchars($selSlug) ?>">

    <div class="field" style="margin:0">
      <label><?= htmlspecialchars($t['bcFieldMessage']) ?></label>
      <textarea name="message" class="input" rows="7" placeholder="<?= htmlspecialchars($t['bcMsgPlaceholder']) ?>" required><?= htmlspecialchars($msgDraft) ?></textarea>
      <span class="field-hint"><?= htmlspecialchars($t['bcMsgHint']) ?></span>
    </div>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;max-width:460px">
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['bcFieldBtn']) ?></label>
        <select name="btn_type" class="select">
          <option value="none"<?= $btnType === 'none' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcBtnNone']) ?></option>
          <option value="buy"<?= $btnType === 'buy' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcBtnBuy']) ?></option>
          <option value="usertestbtn"<?= $btnType === 'usertestbtn' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcBtnTest']) ?></option>
          <option value="addbalance"<?= $btnType === 'addbalance' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcBtnTopup']) ?></option>
          <option value="start"<?= $btnType === 'start' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcBtnStart']) ?></option>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= htmlspecialchars($t['bcFieldPin']) ?></label>
        <select name="pin" class="select">
          <option value="no"<?= $pinMsg === 'no' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcPinNo']) ?></option>
          <option value="yes"<?= $pinMsg === 'yes' ? ' selected' : '' ?>><?= htmlspecialchars($t['bcPinYes']) ?></option>
        </select>
      </div>
    </div>

    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <button type="submit" name="action" value="send_test" class="btn btn-ghost"><?= icon('sparkles', 14) ?> <?= htmlspecialchars($t['bcSendTestBtn']) ?></button>
      <button type="submit" name="action" value="enqueue" class="btn btn-primary" onclick="return confirm(<?= htmlspecialchars(json_encode(sprintf($t['bcConfirmEnqueue'], $targetCount), JSON_UNESCAPED_UNICODE)) ?>)"><?= icon('send', 14) ?> <?= sprintf($t['bcSendBtn'], number_format($targetCount)) ?></button>
    </div>
  </form>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>

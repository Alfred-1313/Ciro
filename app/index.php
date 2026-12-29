<?php
/**
 * app/index.php
 * RoyalV Telegram Mini App — Phase 1 Customer Dashboard
 * Disabled by default until admin enables setting.miniapp_status = 'onminiapp'.
 */
ini_set('display_errors', '0');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';

$setting = select('setting', '*', null, null, 'select');
$isOn = is_array($setting) && (($setting['miniapp_status'] ?? 'offminiapp') === 'onminiapp');
$brandName = !empty($setting['miniapp_bot_name']) ? (string) $setting['miniapp_bot_name'] : 'RoyalV Shop';
$logoPath = __DIR__ . '/assets/bot_logo.jpg';
$hasLogo = is_array($setting) && (($setting['miniapp_bot_logo'] ?? '0') === '1') && is_file($logoPath);
$cssV = (int) @filemtime(__DIR__ . '/assets/style.css');
$qrV = (int) @filemtime(__DIR__ . '/assets/qrcode.js');
$themeBgs = [
    'royal'   => '#07080f',
    'gold'    => '#0a0906',
    'azure'   => '#f2f7ff',
    'wealth'  => '#05110c',
    'crimson' => '#0c0608',
    'ocean'   => '#050c14',
    'noir'    => '#060608',
];
$reqTheme = strtolower(trim((string) ($_GET['theme'] ?? ($setting['miniapp_theme'] ?? 'royal'))));
$activeTheme = isset($themeBgs[$reqTheme]) ? $reqTheme : 'royal';
$themeBg = $themeBgs[$activeTheme];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="<?= htmlspecialchars($activeTheme) ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no,viewport-fit=cover">
  <meta name="theme-color" content="<?= htmlspecialchars($themeBg) ?>">
  <title><?= htmlspecialchars($brandName) ?></title>
  <script src="https://telegram.org/js/telegram-web-app.js"></script>
  <link rel="stylesheet" href="assets/style.css?v=<?= $cssV ?>">
</head>
<body>
<?php if (!$isOn): ?>
  <div class="wrap" style="padding-top:20vh;text-align:center">
    <div class="card">
      <div style="font-size:34px;margin-bottom:10px">🔒</div>
      <h2 style="margin:0 0 8px;font-size:17px"><?= htmlspecialchars($brandName) ?></h2>
      <p style="margin:0;color:var(--mute);font-size:13px">پنل کاربری وب‌اپ در حال حاضر غیرفعال است.</p>
    </div>
  </div>
</body>
</html>
<?php exit; endif; ?>

<div class="wrap">
  <header class="topbar">
    <div class="brand">
      <?php if ($hasLogo): ?>
        <img src="assets/bot_logo.jpg?v=<?= (int) @filemtime($logoPath) ?>" alt="" class="brand-logo">
      <?php else: ?>
        <div class="brand-logo">♛</div>
      <?php endif; ?>
      <div>
        <div class="brand-name" id="brandName"><?= htmlspecialchars($brandName) ?></div>
        <div class="brand-sub" id="brandSub">پنل کاربری</div>
      </div>
    </div>
    <div class="top-actions">
      <button type="button" class="lang-btn" id="btnLang" title="Language">EN</button>
      <button type="button" class="profile-pill" id="btnProfile" aria-label="Profile">
        <span class="profile-av" id="profileAv">👤</span>
        <span class="profile-pill-name" id="profilePillName">...</span>
        <span class="profile-pill-chev">▾</span>
      </button>
      <button type="button" class="icon-btn" id="btnRefresh" title="به‌روزرسانی" aria-label="Refresh">↻</button>
    </div>
  </header>

  <main id="appMain">
    <section id="pane-home">
      <div class="card wallet-card">
        <div class="wallet-label">
          <span id="lblBalance">موجودی کیف‌پول</span>
          <span class="badge b-gold" id="roleBadge">...</span>
        </div>
        <div class="wallet-amount"><span id="balanceVal">—</span><span class="wallet-unit" id="unitToman">تومان</span></div>
        <div style="font-size:11px;color:var(--mute)" id="userIdLine"></div>
        <div class="wallet-actions">
          <button type="button" class="wallet-btn wallet-btn-primary" id="btnWalletTopup" data-bot-action="topup">+ شارژ کیف‌پول</button>
          <button type="button" class="wallet-btn" id="btnWalletBuy" data-bot-action="buy">خرید اشتراک</button>
        </div>
      </div>

      <div class="kpi-grid">
        <div class="kpi">
          <div class="kpi-val" id="kpiActive" style="color:var(--ok)">—</div>
          <div class="kpi-lbl" id="lblKpiActive">سرویس فعال</div>
        </div>
        <div class="kpi">
          <div class="kpi-val" id="kpiRemGb" style="color:var(--ac)">—</div>
          <div class="kpi-lbl" id="lblKpiGb">گیگ باقی‌مانده</div>
        </div>
        <div class="kpi">
          <div class="kpi-val" id="kpiExpiring" style="color:var(--warn)">—</div>
          <div class="kpi-lbl" id="lblKpiExp">رو به اتمام</div>
        </div>
      </div>

      <div class="card hidden" id="resellerCard" style="margin-top:12px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
          <strong style="font-size:13px" id="lblQuotaTitle">حداقل فروش ماهانه نمایندگی</strong>
          <span class="badge b-info" id="quotaDaysBadge">—</span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:6px">
          <span id="quotaSalesTxt">—</span>
          <span id="quotaPctTxt" style="color:var(--gold2);font-weight:700">0%</span>
        </div>
        <div class="bar-track"><div class="bar-fill" id="quotaBar" style="width:0%;background:var(--gold)"></div></div>
        <div style="font-size:11px;color:var(--mute);margin-top:6px" id="lblQuotaHint">حداقل فروش الزامی برای حفظ پنل نمایندگی</div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;margin:16px 2px 8px">
        <strong style="font-size:13px" id="lblQuickSvcs">سرویس‌های فعال شما</strong>
        <button type="button" style="background:none;border:0;color:var(--gold2);font-family:inherit;font-size:12px;cursor:pointer" id="btnSeeAll">مشاهده همه</button>
      </div>
      <div id="homeSvcs"><div class="card"><div class="skeleton"></div></div></div>
    </section>

    <section id="pane-services" class="hidden">
      <div class="chips" id="svcChips">
        <button type="button" class="chip active" data-filter="all" id="chipAll">همه</button>
        <button type="button" class="chip" data-filter="active" id="chipActive">فعال</button>
        <button type="button" class="chip" data-filter="ended" id="chipEnded">پایان‌یافته</button>
      </div>
      <input type="search" class="search-input" id="svcSearch" placeholder="جستجو نام سرویس یا لوکیشن...">
      <div id="servicesList"></div>
    </section>

    <section id="pane-history" class="hidden">
      <div class="seg-tabs">
        <button type="button" class="seg-tab active" data-hist="payments" id="tabPay">واریزی‌ها</button>
        <button type="button" class="seg-tab" data-hist="orders" id="tabOrd">سفارش‌ها</button>
      </div>
      <div id="historyList"></div>
    </section>

    <section id="pane-reseller" class="hidden">
      <div class="card rs-hero">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <strong style="font-size:14px" id="rsHeroTitle">👑 پنل نمایندگی</strong>
          <span class="badge b-info" id="rsDaysBadge">—</span>
        </div>
        <div class="rs-stats">
          <div class="rs-stat">
            <div class="rs-stat-v" id="rsCreditVal">—</div>
            <div class="rs-stat-l" id="rsCreditLbl">اعتبار خرید باقی‌مانده</div>
          </div>
          <div class="rs-stat">
            <div class="rs-stat-v" id="rsSoldVal">—</div>
            <div class="rs-stat-l" id="rsSoldLbl">فروش این دوره (حداقل)</div>
          </div>
        </div>
        <div class="bar-track" style="margin-top:10px"><div class="bar-fill" id="rsQuotaBar" style="width:0%;background:var(--bar-grad)"></div></div>
        <div style="display:flex;justify-content:space-between;align-items:center;font-size:11px;color:var(--mute);margin-top:6px">
          <span id="rsQuotaHint">حداقل فروش الزامی برای حفظ پنل نمایندگی</span>
          <span id="rsQuotaPct" style="color:var(--gold2);font-weight:700">0%</span>
        </div>
        <button type="button" class="btn btn-gold" style="width:100%;margin-top:10px" id="rsTopupBtn" data-bot-action="topup">+ افزایش اعتبار خرید</button>
      </div>

      <div class="card" style="margin-top:12px">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
          <strong style="font-size:13px" id="rsCreateTitle">⚡️ ساخت اکانت سریع برای مشتری</strong>
        </div>
        <div class="rs-field hidden" id="rsPanelWrap">
          <label class="rs-label" for="rsPanelSel" id="rsPanelLbl">پنل / سرور</label>
          <select class="rs-select" id="rsPanelSel"></select>
        </div>
        <div class="seg-tabs hidden" id="rsModeTabs" style="margin-top:10px;margin-bottom:4px">
          <button type="button" class="seg-tab active" data-rsmode="plan" id="rsTabPlan">📦 پلن‌های آماده</button>
          <button type="button" class="seg-tab" data-rsmode="custom" id="rsTabCustom">🎚 حجم دلخواه</button>
        </div>
        <div class="rs-field" id="rsPlanWrap">
          <label class="rs-label" id="rsProdLbl">انتخاب حجم و پلن</label>
          <input type="hidden" id="rsProdSel" value="">
          <div class="rs-plan-grid" id="rsPlanGrid"></div>
        </div>
        <div class="hidden" id="rsCustomWrap">
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
            <div class="rs-field">
              <label class="rs-label" for="rsCustomGb" id="rsCustomGbLbl">حجم (گیگابایت)</label>
              <input type="number" class="rs-input" id="rsCustomGb" min="5" max="500" value="30" inputmode="numeric">
            </div>
            <div class="rs-field">
              <label class="rs-label" for="rsCustomDaysFixed" id="rsCustomDaysLbl">مدت زمان</label>
              <input type="text" class="rs-input" id="rsCustomDaysFixed" value="۶۰ روز (ثابت)" readonly style="opacity:.82;cursor:not-allowed;text-align:center;font-weight:700">
            </div>
          </div>
        </div>
        <div class="rs-field">
          <label class="rs-label" for="rsQtyIn" id="rsQtyLbl">تعداد اکانت (ساخت تکی یا عمده ۱ تا ۵۰)</label>
          <div class="rs-qty-row">
            <input type="number" class="rs-input rs-qty-input" id="rsQtyIn" min="1" max="50" value="1" inputmode="numeric">
            <div class="rs-qty-pills">
              <button type="button" class="rs-qty-pill active" data-qty="1">1×</button>
              <button type="button" class="rs-qty-pill" data-qty="5">5×</button>
              <button type="button" class="rs-qty-pill" data-qty="10">10×</button>
              <button type="button" class="rs-qty-pill" data-qty="20">20×</button>
            </div>
          </div>
        </div>
        <div class="rs-field">
          <label class="rs-label" for="rsNoteIn" id="rsNoteLbl">نام یا یادداشت مشتری (اختیاری)</label>
          <input type="text" class="rs-input" id="rsNoteIn" maxlength="80" placeholder="مثلاً: علی رضایی">
        </div>
        <div class="rs-field">
          <label class="rs-label" for="rsUserIn" id="rsUserLbl">پسوند نام کاربری (اختیاری — انگلیسی)</label>
          <input type="text" class="rs-input" id="rsUserIn" maxlength="20" dir="ltr" placeholder="auto">
        </div>
        <div class="rs-price-bar">
          <div>
            <div id="rsPriceLbl">مبلغ کسر از اعتبار:</div>
            <div id="rsPriceSub" style="font-size:10px;color:var(--mute);margin-top:2px"></div>
          </div>
          <strong id="rsPriceVal" style="color:var(--label);text-align:end">—</strong>
        </div>
        <button type="button" class="btn btn-gold" style="width:100%;margin-top:10px" id="rsCreateBtn">ساخت فوری و دریافت لینک</button>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;margin:16px 2px 8px">
        <strong style="font-size:13px" id="rsCrmTitle">لیست اکانت‌های فروخته‌شده شما</strong>
        <span class="badge b-gold" id="rsCrmCount">0</span>
      </div>
      <input type="search" class="search-input" id="rsCrmSearch" placeholder="جستجو مشتری، نام کاربری یا سرور...">
      <div id="rsCrmList"></div>
    </section>
  </main>
</div>

<nav class="bottom-nav">
  <div class="bottom-nav-inner" id="bottomNavInner">
    <button type="button" class="nav-btn active" data-tab="home"><span>⌂</span><span id="navHome">خانه</span></button>
    <button type="button" class="nav-btn" data-tab="services"><span>◈</span><span id="navServices">سرویس‌ها</span></button>
    <button type="button" class="nav-btn" data-tab="history"><span>☰</span><span id="navHistory">تراکنش‌ها</span></button>
    <button type="button" class="nav-btn hidden" id="navBtnReseller" data-tab="reseller"><span>♛</span><span id="navReseller">نمایندگی</span></button>
  </div>
</nav>

<div class="sheet-veil" id="qrVeil">
  <div class="sheet" style="text-align:center">
    <div class="sheet-head">
      <strong id="qrTitle">QR Code</strong>
      <button type="button" class="icon-btn" data-close="qrVeil">✕</button>
    </div>
    <div id="qrBox" style="display:inline-block;padding:12px;background:#fff;border-radius:16px"></div>
    <div style="margin-top:12px;font-size:11px;color:var(--mute);word-break:break-all;direction:ltr" id="qrUrl"></div>
    <button type="button" class="btn btn-gold" style="width:100%;margin-top:12px" id="qrCopyBtn">کپی لینک اشتراک</button>
  </div>
</div>

<div class="sheet-veil" id="appsVeil">
  <div class="sheet">
    <div class="sheet-head">
      <strong id="appsTitle">اتصال ۱-کلیکی به برنامه</strong>
      <button type="button" class="icon-btn" data-close="appsVeil">✕</button>
    </div>
    <div id="appsBody"></div>
  </div>
</div>

<div class="sheet-veil" id="profileVeil">
  <div class="sheet">
    <div class="sheet-head">
      <strong id="profileSheetTitle">پروفایل کاربری</strong>
      <button type="button" class="icon-btn" data-close="profileVeil">✕</button>
    </div>
    <div id="profileBody"></div>
  </div>
</div>

<div class="confirm-veil" id="confirmVeil">
  <div class="confirm-card">
    <div style="font-size:26px;margin-bottom:6px">🔄</div>
    <strong style="font-size:15px" id="confirmTitle">تغییر لینک اشتراک</strong>
    <p style="font-size:12px;color:var(--mute);margin:8px 0 14px;line-height:1.6" id="confirmText">لینک اشتراک قبلی از کار می‌افتد و یک لینک جدید ساخته می‌شود. ادامه می‌دهید؟</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
      <button type="button" class="btn" id="confirmCancel">انصراف</button>
      <button type="button" class="btn btn-gold" id="confirmOk">تغییر لینک</button>
    </div>
  </div>
</div>

<div class="sheet-veil" id="deliveryVeil">
  <div class="sheet" style="text-align:center">
    <div class="sheet-head">
      <strong id="delivTitle">✅ اکانت با موفقیت ساخته شد</strong>
      <button type="button" class="icon-btn" data-close="deliveryVeil">✕</button>
    </div>
    <div id="delivQr" style="display:inline-block;padding:10px;background:#fff;border-radius:14px"></div>
    <div class="rs-delivery-msg" id="delivMsg"></div>
    <div class="ref-actions">
      <button type="button" class="btn" id="delivCopyLink">کپی لینک</button>
      <button type="button" class="btn btn-gold" id="delivCopyMsg">کپی متن تحویل</button>
    </div>
    <button type="button" class="support-btn" id="delivShare" style="margin-top:8px">ارسال مستقیم به مشتری</button>
  </div>
</div>

<div class="toast" id="toast"></div>

<script src="assets/qrcode.js?v=<?= $qrV ?>"></script>
<script>
(function () {
  var tg = window.Telegram && window.Telegram.WebApp ? window.Telegram.WebApp : null;
  var THEME_META = {
    royal:   { bg: '#07080f', sw: 'linear-gradient(135deg,#8b5cf6,#07080f)' },
    gold:    { bg: '#0a0906', sw: 'linear-gradient(135deg,#facc15,#0a0906)' },
    azure:   { bg: '#f2f7ff', sw: 'linear-gradient(135deg,#2563eb,#f2f7ff)' },
    wealth:  { bg: '#05110c', sw: 'linear-gradient(135deg,#10b981,#d4af37)' },
    crimson: { bg: '#0c0608', sw: 'linear-gradient(135deg,#f43f5e,#0c0608)' },
    ocean:   { bg: '#050c14', sw: 'linear-gradient(135deg,#06b6d4,#050c14)' },
    noir:    { bg: '#060608', sw: 'linear-gradient(135deg,#e2e8f0,#060608)' }
  };
  var THEME_KEYS = ['royal', 'gold', 'azure', 'wealth', 'crimson', 'ocean', 'noir'];
  function applyUserTheme(key, persist) {
    if (!THEME_META[key]) key = 'royal';
    document.documentElement.setAttribute('data-theme', key);
    var bg = THEME_META[key].bg;
    var mt = document.querySelector('meta[name="theme-color"]');
    if (mt) mt.content = bg;
    if (tg) {
      try { tg.setHeaderColor(bg); tg.setBackgroundColor(bg); } catch (e) {}
    }
    if (persist) {
      try { localStorage.setItem('royalv_ma_theme', key); } catch (e) {}
    }
  }
  var initialTheme = document.documentElement.getAttribute('data-theme') || 'royal';
  try {
    var savedTheme = localStorage.getItem('royalv_ma_theme');
    if (savedTheme && THEME_META[savedTheme] && !/[?&]theme=/.test(location.search)) {
      initialTheme = savedTheme;
    }
  } catch (e) {}
  if (tg) {
    try { tg.ready(); tg.expand(); } catch (e) {}
  }
  applyUserTheme(initialTheme, false);

  var state = { data: null, tab: 'home', svcFilter: 'all', histTab: 'payments', lang: 'fa', rsCatalog: null, rsMode: 'plan' };
  var I18N = {
    fa: {
      balance: 'موجودی کیف‌پول', toman: 'تومان', active: 'سرویس فعال', remGb: 'گیگ باقی‌مانده', expiring: 'رو به اتمام',
      quotaTitle: 'حداقل فروش ماهانه نمایندگی', quotaHint: 'حداقل فروش الزامی برای حفظ پنل نمایندگی', quickSvcs: 'سرویس‌های فعال شما', seeAll: 'مشاهده همه',
      all: 'همه', ended: 'پایان‌یافته', payments: 'واریزی‌ها', orders: 'سفارش‌ها',
      home: 'خانه', services: 'سرویس‌ها', history: 'تراکنش‌ها',
      copy: 'کپی لینک', qr: 'QR کد', apps: 'اتصال', copied: 'لینک کپی شد ✓', copiedGeneric: 'کپی شد ✓', empty: 'موردی یافت نشد.',
      unlimited: 'نامحدود', daysLeft: 'روز مانده', openApp: 'باز کردن',
      searchPlaceholder: 'جستجو نام سرویس یا لوکیشن...', copySub: 'کپی لینک اشتراک', appsTitle: 'اتصال ۱-کلیکی به برنامه',
      refreshTitle: 'به‌روزرسانی', connError: 'خطا در برقراری ارتباط',
      paySt: { paid: 'موفق', success: 'موفق', pending: 'در انتظار', waiting: 'در انتظار', failed: 'ناموفق', rejected: 'رد شده', canceled: 'لغو شده' },
      panelSub: 'پنل کاربری', profileTitle: 'پروفایل کاربری', numericId: 'آیدی عددی تلگرام',
      username: 'آیدی کاربر', phone: 'شماره موبایل', phoneVerified: 'تایید شده', notSet: 'ثبت نشده',
      verifyPhoneTitle: 'شماره موبایل تایید نشده است',
      verifyPhoneSub: 'تلگرام بررسی می‌کند که شماره دقیقاً متعلق به همین اکانت باشد.',
      verifyPhoneBtn: 'تایید شماره اکانت تلگرام', verifying: 'در حال تایید...',
      verifySuccess: 'شماره موبایل شما با موفقیت تایید شد ✓',
      verifyCancelled: 'ارسال شماره لغو شد.',
      verifyNotSupported: 'نسخه تلگرام شما قدیمی است؛ لطفاً از منوی ربات شماره را تایید کنید.',
      verifyMismatch: 'خطا: شماره ارسال‌شده متعلق به این اکانت تلگرام نیست!',
      verifyInvalidCountry: 'پیش‌شماره کشور مجاز نیست',
      verifyFailed: 'تایید شماره ناموفق بود. دوباره تلاش کنید.',
      referralTitle: 'لینک دعوت (رفرال) شما', referralsCount: 'دعوت', copyBtn: 'کپی', copyRef: 'کپی لینک', shareRef: 'ارسال به دوستان',
      shareRefText: 'سرویس پرسرعت و پایدار RoyalV رو با لینک دعوت من تست کن:',
      supportBtn: '💬 ارتباط با پشتیبانی', walletTopup: '+ شارژ کیف‌پول', walletBuy: 'خرید اشتراک',
      renewBtn: '⚡ تمدید سریع در ربات', resetLinkBtn: '🔄 تغییر لینک اشتراک',
      resetConfirmTitle: 'تغییر لینک اشتراک', resetConfirmText: 'لینک اشتراک قبلی این سرویس از کار می‌افتد و یک لینک جدید ساخته می‌شود. ادامه می‌دهید؟',
      cancelBtn: 'انصراف', resetConfirmOk: 'تایید تغییر لینک', resetting: 'در حال تغییر...',
      resetSuccess: 'لینک اشتراک جدید ساخته شد ✓', resetFailed: 'تغییر لینک ناموفق بود. دوباره تلاش کنید.',
      lastSeenPrefix: 'آخرین اتصال:', langSaved: 'زبان به فارسی تغییر کرد ✓',
      navReseller: 'نمایندگی', rsHeroTitle: '👑 پنل نمایندگی',
      rsCreditLbl: 'اعتبار خرید باقی‌مانده', rsSoldLbl: 'فروش این دوره (حداقل)',
      rsTopupBtn: '+ افزایش اعتبار خرید', rsCreateTitle: '⚡️ ساخت اکانت سریع برای مشتری',
      rsPanelLbl: 'پنل / سرور', rsProdLbl: 'انتخاب حجم و پلن',
      rsTabPlan: '📦 پلن‌های آماده', rsTabCustom: '🎚 حجم دلخواه', rsCustomGbLbl: 'حجم (گیگابایت)', rsCustomDaysLbl: 'مدت زمان', rsFixed60: '۶۰ روز (ثابت)', rsPerGb: 'تومان/گیگ',
      rsQtyLbl: 'تعداد اکانت (ساخت تکی یا عمده ۱ تا ۵۰)', rsErrQty: 'تعداد باید بین ۱ تا ۵۰ باشد.',
      rsErrCustom: 'حجم یا مدت انتخاب‌شده خارج از بازه مجاز است.',
      rsNoteLbl: 'نام یا یادداشت مشتری (اختیاری)', rsNotePh: 'مثلاً: علی رضایی',
      rsUserLbl: 'پسوند نام کاربری (اختیاری — انگلیسی)', rsPriceLbl: 'مبلغ کسر از اعتبار:',
      rsCreateBtn: 'ساخت فوری و دریافت لینک', rsCreateBulkBtn: 'ساخت فوری {n} اکانت و دریافت لینک‌ها', rsCreating: 'در حال ساخت...',
      rsCrmTitle: 'لیست اکانت‌های فروخته‌شده شما', rsCrmPh: 'جستجو مشتری، نام کاربری یا سرور...',
      rsNoCatalog: 'هیچ پنل یا پلن نمایندگی فعالی یافت نشد.',
      rsErrBal: 'اعتبار خرید شما برای این تعداد/پلن کافی نیست.',
      rsErrUser: 'پسوند نام کاربری فقط حروف کوچک انگلیسی، عدد و _ (۳ تا ۲۰ کاراکتر).',
      rsErrCreate: 'ساخت اکانت روی سرور ناموفق بود (اعتبار برگشت داده شد).',
      delivTitle: '✅ اکانت با موفقیت ساخته شد', delivBulkTitle: '✅ {n} اکانت با موفقیت ساخته شد',
      delivCopyLink: 'کپی لینک', delivCopyAllLinks: 'کپی همه لینک‌ها',
      delivCopyMsg: 'کپی متن تحویل', delivShare: 'ارسال مستقیم به مشتری',
      delivCreated: 'اکانت جدید ساخته شد و به فروش دوره اضافه شد ✓',
      delivBulkCreated: '{n} اکانت ساخته شد و به فروش دوره اضافه شد ✓',
      delivPartialWarn: '⚠️ {f} مورد ساخته نشد و مبلغ آن به اعتبار شما برگشت داده شد.',
      invitedListTitle: 'افراد دعوت‌شده توسط شما', noInvitedYet: 'هنوز کسی با لینک شما عضو نشده است.',
      themeBoxTitle: '🎨 تم رنگی اپلیکیشن', themeChanged: 'تم رنگی تغییر کرد ✓',
      themes: { royal: 'کهکشان', gold: 'طلای سیاه', azure: 'آسمان', wealth: 'زمرد سلطنتی', crimson: 'یاقوت شب', ocean: 'اقیانوس', noir: 'کربن' },
      roles: { f: 'کاربر عادی', n: 'نماینده سطح ۱', n2: 'نماینده پیشرفته' },
      st: { active: 'فعال', on_hold: 'در انتظار اتصال', limited: 'اتمام حجم', expired: 'منقضی', disabled: 'غیرفعال' },
      errAuth: 'لطفاً این صفحه را از داخل ربات تلگرام باز کنید.',
    },
    en: {
      balance: 'Wallet balance', toman: 'Toman', active: 'Active', remGb: 'GB left', expiring: 'Expiring',
      quotaTitle: 'Minimum Monthly Sales', quotaHint: 'Required minimum sales to keep reseller tier', quickSvcs: 'Active services', seeAll: 'See all',
      all: 'All', ended: 'Ended', payments: 'Payments', orders: 'Orders',
      home: 'Home', services: 'Services', history: 'History',
      copy: 'Copy link', qr: 'QR Code', apps: 'Connect', copied: 'Link copied ✓', copiedGeneric: 'Copied ✓', empty: 'Nothing here yet.',
      unlimited: 'Unlimited', daysLeft: 'days left', openApp: 'Open',
      searchPlaceholder: 'Search service name or location...', copySub: 'Copy subscription link', appsTitle: '1-Click Connect App',
      refreshTitle: 'Refresh', connError: 'Connection error',
      paySt: { paid: 'Paid', success: 'Paid', pending: 'Pending', waiting: 'Pending', failed: 'Failed', rejected: 'Rejected', canceled: 'Canceled' },
      panelSub: 'Customer Panel', profileTitle: 'User Profile', numericId: 'Telegram Numeric ID',
      username: 'Username', phone: 'Phone Number', phoneVerified: 'Verified', notSet: 'Not set',
      verifyPhoneTitle: 'Phone number not verified',
      verifyPhoneSub: 'Telegram verifies that the shared number belongs to this exact account.',
      verifyPhoneBtn: 'Verify Telegram Phone', verifying: 'Verifying...',
      verifySuccess: 'Your phone number is now verified ✓',
      verifyCancelled: 'Phone sharing cancelled.',
      verifyNotSupported: 'Your Telegram app is outdated; please verify via the bot menu.',
      verifyMismatch: 'Error: Shared phone number does not belong to this Telegram account!',
      verifyInvalidCountry: 'Country code not allowed',
      verifyFailed: 'Verification failed. Please try again.',
      referralTitle: 'Your Referral Link', referralsCount: 'invites', copyBtn: 'Copy', copyRef: 'Copy Link', shareRef: 'Share in Telegram',
      shareRefText: 'Try fast & reliable RoyalV VPN via my invite link:',
      supportBtn: '💬 Contact Support', walletTopup: '+ Top Up Wallet', walletBuy: 'Buy Plan',
      renewBtn: '⚡ Quick Renew in Bot', resetLinkBtn: '🔄 Reset Link',
      resetConfirmTitle: 'Reset Subscription Link', resetConfirmText: 'Your current subscription link will stop working and a new link will be generated. Continue?',
      cancelBtn: 'Cancel', resetConfirmOk: 'Reset Link', resetting: 'Resetting...',
      resetSuccess: 'New subscription link generated ✓', resetFailed: 'Failed to reset link. Please try again.',
      lastSeenPrefix: 'Last seen:', langSaved: 'Language switched to English ✓',
      navReseller: 'Reseller', rsHeroTitle: '👑 Reseller Hub',
      rsCreditLbl: 'Available Purchasing Credit', rsSoldLbl: 'Cycle Sales (Min)',
      rsTopupBtn: '+ Add Credit', rsCreateTitle: '⚡️ Quick Create for Customer',
      rsPanelLbl: 'Server / Panel', rsProdLbl: 'Select Volume & Plan',
      rsTabPlan: '📦 Preset Plans', rsTabCustom: '🎚 Custom Volume', rsCustomGbLbl: 'Volume (GB)', rsCustomDaysLbl: 'Duration', rsFixed60: '60 days (Fixed)', rsPerGb: 'Toman/GB',
      rsQtyLbl: 'Quantity (Single or Bulk 1–50)', rsErrQty: 'Quantity must be between 1 and 50.',
      rsErrCustom: 'Selected volume or duration is out of allowed range.',
      rsNoteLbl: 'Customer Name / Note (optional)', rsNotePh: 'e.g. Ali Rezaei',
      rsUserLbl: 'Username suffix (optional — a-z, 0-9, _)', rsPriceLbl: 'Deducted from credit:',
      rsCreateBtn: 'Create & Get Link', rsCreateBulkBtn: 'Create {n} Accounts & Get Links', rsCreating: 'Creating...',
      rsCrmTitle: 'Your Sold Customer Accounts', rsCrmPh: 'Search customer, username or server...',
      rsNoCatalog: 'No active reseller panels or plans found.',
      rsErrBal: 'Insufficient purchasing credit for this order.',
      rsErrUser: 'Username suffix must be 3-20 lowercase letters, digits or _.',
      rsErrCreate: 'Panel creation failed (credit refunded).',
      delivTitle: '✅ Account Created', delivBulkTitle: '✅ {n} Accounts Created',
      delivCopyLink: 'Copy Link', delivCopyAllLinks: 'Copy All Links',
      delivCopyMsg: 'Copy Delivery Text', delivShare: 'Send in Telegram',
      delivCreated: 'Account created and added to your cycle sales ✓',
      delivBulkCreated: '{n} accounts created and added to your cycle sales ✓',
      delivPartialWarn: '⚠️ {f} failed and were automatically refunded to your credit.',
      invitedListTitle: 'People you invited', noInvitedYet: 'No one has joined with your link yet.',
      themeBoxTitle: '🎨 App Color Theme', themeChanged: 'Theme updated ✓',
      themes: { royal: 'Galaxy', gold: 'Black Gold', azure: 'Skyline', wealth: 'Royal Emerald', crimson: 'Night Ruby', ocean: 'Deep Ocean', noir: 'Carbon' },
      roles: { f: 'Member', n: 'Reseller L1', n2: 'Pro Reseller' },
      st: { active: 'Active', on_hold: 'On hold', limited: 'Limit reached', expired: 'Expired', disabled: 'Disabled' },
      errAuth: 'Please open this Mini App from inside the Telegram bot.',
    },
  };

  function tr(k) { return (I18N[state.lang] || I18N.fa)[k] || k; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (m) { return ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' })[m]; }); }
  function fmtNum(n) { return Number(n || 0).toLocaleString('en-US'); }
  function haptic() { try { tg && tg.HapticFeedback && tg.HapticFeedback.impactOccurred('light'); } catch (e) {} }
  function toast(msg) {
    var el = document.getElementById('toast');
    el.textContent = msg; el.classList.add('show');
    clearTimeout(toast._t); toast._t = setTimeout(function () { el.classList.remove('show'); }, 1800);
  }
  function copyText(txt, msg) {
    if (!txt) return;
    haptic();
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(txt).catch(function () {});
    else { var ta = document.createElement('textarea'); ta.value = txt; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta); }
    toast(msg || tr('copied'));
  }

  function avatarInitial(name) {
    var s = String(name || '').trim();
    return s ? s.charAt(0).toUpperCase() : '👤';
  }
  function renderAvatarHtml(profile, sizeClass) {
    var init = esc(avatarInitial(profile.name));
    var url = String(profile.photo_url || '');
    if (url && /^https:\/\//i.test(url)) {
      return '<img class="' + sizeClass + '" src="' + esc(url) + '" alt="" data-fallback="' + init + '">';
    }
    return '<span class="' + sizeClass + '">' + init + '</span>';
  }
  function applyHeaderAvatar(profile) {
    var wrap = document.getElementById('profileAv');
    if (!wrap) return;
    var init = avatarInitial(profile.name);
    var url = String(profile.photo_url || '');
    wrap.textContent = '';
    if (url && /^https:\/\//i.test(url)) {
      var img = document.createElement('img');
      img.className = 'profile-av';
      img.src = url;
      img.alt = '';
      img.style.border = '0';
      img.onerror = function () { wrap.textContent = init; };
      wrap.appendChild(img);
    } else {
      wrap.textContent = init;
    }
  }

  function applyLang() {
    document.documentElement.lang = state.lang;
    document.documentElement.dir = state.lang === 'en' ? 'ltr' : 'rtl';
    var m = {
      brandSub: 'panelSub', profileSheetTitle: 'profileTitle',
      lblBalance: 'balance', unitToman: 'toman', lblKpiActive: 'active', lblKpiGb: 'remGb', lblKpiExp: 'expiring',
      lblQuotaTitle: 'quotaTitle', lblQuotaHint: 'quotaHint', lblQuickSvcs: 'quickSvcs', btnSeeAll: 'seeAll',
      btnWalletTopup: 'walletTopup', btnWalletBuy: 'walletBuy',
      confirmTitle: 'resetConfirmTitle', confirmText: 'resetConfirmText',
      confirmCancel: 'cancelBtn', confirmOk: 'resetConfirmOk',
      navReseller: 'navReseller', rsHeroTitle: 'rsHeroTitle',
      rsCreditLbl: 'rsCreditLbl', rsSoldLbl: 'rsSoldLbl', rsQuotaHint: 'quotaHint',
      rsTopupBtn: 'rsTopupBtn', rsCreateTitle: 'rsCreateTitle',
      rsPanelLbl: 'rsPanelLbl', rsProdLbl: 'rsProdLbl',
      rsTabPlan: 'rsTabPlan', rsTabCustom: 'rsTabCustom', rsCustomGbLbl: 'rsCustomGbLbl', rsCustomDaysLbl: 'rsCustomDaysLbl',
      rsQtyLbl: 'rsQtyLbl', rsNoteLbl: 'rsNoteLbl',
      rsUserLbl: 'rsUserLbl', rsPriceLbl: 'rsPriceLbl', rsCreateBtn: 'rsCreateBtn',
      rsCrmTitle: 'rsCrmTitle', delivTitle: 'delivTitle', delivCopyLink: 'delivCopyLink',
      delivCopyMsg: 'delivCopyMsg', delivShare: 'delivShare',
      chipAll: 'all', chipActive: 'active', chipEnded: 'ended', tabPay: 'payments', tabOrd: 'orders',
      navHome: 'home', navServices: 'services', navHistory: 'history',
    };
    Object.keys(m).forEach(function (id) { var el = document.getElementById(id); if (el) el.textContent = tr(m[id]); });
    var lb = document.getElementById('btnLang'); if (lb) lb.textContent = state.lang === 'fa' ? 'EN' : 'FA';
    var srch = document.getElementById('svcSearch'); if (srch) srch.placeholder = tr('searchPlaceholder');
    var rsNote = document.getElementById('rsNoteIn'); if (rsNote) rsNote.placeholder = tr('rsNotePh');
    var rsCrmS = document.getElementById('rsCrmSearch'); if (rsCrmS) rsCrmS.placeholder = tr('rsCrmPh');
    var qcb = document.getElementById('qrCopyBtn'); if (qcb) qcb.textContent = tr('copySub');
    var apt = document.getElementById('appsTitle'); if (apt) apt.textContent = tr('appsTitle');
    var rfb = document.getElementById('btnRefresh'); if (rfb) rfb.title = tr('refreshTitle');
    var dFix = document.getElementById('rsCustomDaysFixed'); if (dFix) dFix.value = tr('rsFixed60');
  }

  function openTgUrl(url, closeAfter) {
    if (!url) return;
    haptic();
    if (tg && typeof tg.openTelegramLink === 'function' && /^https:\/\/t\.me\//i.test(url)) {
      try { tg.openTelegramLink(url); } catch (e) { window.open(url, '_blank', 'noopener'); }
      if (closeAfter && typeof tg.close === 'function') {
        setTimeout(function () { try { tg.close(); } catch (e) {} }, 150);
      }
    } else {
      window.open(url, '_blank', 'noopener');
    }
  }

  async function toggleLanguage() {
    var nextLang = state.lang === 'fa' ? 'en' : 'fa';
    haptic();
    state.lang = nextLang;
    if (state.data && state.data.profile) state.data.profile.lang = nextLang;
    renderAll();
    if (document.getElementById('profileVeil').classList.contains('open')) openProfileSheet();
    toast(tr('langSaved'));
    var initData = tg ? (tg.initData || '') : '';
    if (!initData) return;
    try {
      await fetch('api.php?action=set_lang', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': initData },
        body: JSON.stringify({ lang: nextLang }),
        cache: 'no-store',
      });
      if (state.lang === nextLang) {
        loadData(false);
      }
    } catch (e) {}
  }

  var pendingRevokeId = '';
  function openRevokeConfirm(invId) {
    haptic();
    pendingRevokeId = invId;
    var okBtn = document.getElementById('confirmOk');
    okBtn.disabled = false;
    okBtn.textContent = tr('resetConfirmOk');
    document.getElementById('confirmVeil').classList.add('open');
  }

  async function runRevokeSub() {
    if (!pendingRevokeId) return;
    var okBtn = document.getElementById('confirmOk');
    okBtn.disabled = true;
    okBtn.textContent = tr('resetting');
    try {
      var res = await fetch('api.php?action=revoke_sub', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': tg ? (tg.initData || '') : '' },
        body: JSON.stringify({ id: pendingRevokeId }),
        cache: 'no-store',
      });
      var j = await res.json();
      document.getElementById('confirmVeil').classList.remove('open');
      if (j.ok && j.service && state.data && Array.isArray(state.data.services)) {
        state.data.services = state.data.services.map(function (x) {
          return x.id_invoice === j.service.id_invoice ? j.service : x;
        });
        renderAll();
        toast(tr('resetSuccess'));
      } else {
        toast(tr('resetFailed'));
      }
    } catch (e) {
      document.getElementById('confirmVeil').classList.remove('open');
      toast(tr('connError'));
    } finally {
      pendingRevokeId = '';
      okBtn.disabled = false;
      okBtn.textContent = tr('resetConfirmOk');
    }
  }

  function requestPhoneVerify() {
    var btn = document.getElementById('btnVerifyPhone');
    if (!tg || typeof tg.requestContact !== 'function') {
      toast(tr('verifyNotSupported'));
      return;
    }
    haptic();
    if (btn) { btn.disabled = true; btn.textContent = tr('verifying'); }
    function resetBtn() {
      if (btn) { btn.disabled = false; btn.textContent = tr('verifyPhoneBtn'); }
    }
    try {
      tg.requestContact(async function (sent, ev) {
        if (!sent || (ev && ev.status && ev.status !== 'sent')) {
          resetBtn();
          toast(tr('verifyCancelled'));
          return;
        }
        var rawResp = ev && typeof ev.response === 'string' ? ev.response : '';
        if (rawResp) {
          try {
            var res = await fetch('api.php?action=verify_phone', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'X-Telegram-Init-Data': tg.initData || '',
              },
              body: JSON.stringify({ contact_response: rawResp }),
              cache: 'no-store',
            });
            var j = await res.json();
            if (j.ok && j.phone) {
              state.data.profile.phone = j.phone;
              toast(tr('verifySuccess'));
              openProfileSheet();
            } else if (j.error === 'contact_mismatch') {
              resetBtn();
              toast(tr('verifyMismatch'));
            } else if (j.error === 'invalid_country') {
              resetBtn();
              var pref = Array.isArray(j.prefixes) && j.prefixes.length ? ' (+' + j.prefixes.join(' / +') + ')' : '';
              toast(tr('verifyInvalidCountry') + pref);
            } else {
              resetBtn();
              toast(tr('verifyFailed'));
            }
          } catch (e) {
            resetBtn();
            toast(tr('connError'));
          }
          return;
        }
        // Fallback for older Telegram clients that send the contact via bot webhook
        async function pollPhone(attempt) {
          await loadData(false);
          if (state.data && state.data.profile && state.data.profile.phone) {
            toast(tr('verifySuccess'));
            openProfileSheet();
          } else if (attempt < 1) {
            setTimeout(function () { pollPhone(attempt + 1); }, 1500);
          } else {
            resetBtn();
          }
        }
        setTimeout(function () { pollPhone(0); }, 1500);
      });
    } catch (e) {
      resetBtn();
      toast(tr('verifyNotSupported'));
    }
  }

  function openProfileSheet() {
    if (!state.data || !state.data.profile) return;
    haptic();
    var p = state.data.profile;
    var roleTxt = (I18N[state.lang].roles)[p.agent] || p.agent;
    var unameVal = p.username ? '@' + p.username : '';
    var phoneDisp = p.phone ? ('+' + String(p.phone).replace(/^\+/, '')) : '';
    var phoneBlock = phoneDisp
      ? '<div class="kv-row"><div><div class="kv-lbl">' + tr('phone') + '</div><div class="kv-val" dir="ltr">' + esc(phoneDisp) + '</div></div>'
        + '<span class="badge b-ok">' + tr('phoneVerified') + '</span></div>'
      : '<div class="verify-box">'
        + '<div style="font-size:12px;font-weight:700;color:#fbbf24">' + tr('verifyPhoneTitle') + '</div>'
        + '<div style="font-size:11px;color:var(--mute);margin-top:3px">' + tr('verifyPhoneSub') + '</div>'
        + '<button type="button" class="btn-verify" id="btnVerifyPhone">' + tr('verifyPhoneBtn') + '</button>'
        + '</div>';
    var html = '<div class="profile-hero">'
      + renderAvatarHtml(p, 'profile-av-lg')
      + '<div style="min-width:0">'
      + '<div style="font-size:15px;font-weight:800;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(p.name) + '</div>'
      + '<div style="margin-top:4px"><span class="badge b-gold">' + esc(roleTxt) + '</span></div>'
      + '</div></div>'
      + '<div class="kv-list">'
      + '<div class="kv-row"><div><div class="kv-lbl">' + tr('numericId') + '</div><div class="kv-val" dir="ltr">' + esc(p.id) + '</div></div>'
      + '<button type="button" class="mini-copy" data-copy="' + esc(p.id) + '" data-copy-msg="' + esc(tr('copiedGeneric')) + '">' + tr('copyBtn') + '</button></div>'
      + '<div class="kv-row"><div><div class="kv-lbl">' + tr('username') + '</div>'
      + '<div class="kv-val" dir="ltr" style="' + (unameVal ? '' : 'color:var(--mute);font-weight:500') + '">' + esc(unameVal || tr('notSet')) + '</div></div>'
      + (unameVal ? '<button type="button" class="mini-copy" data-copy="' + esc(unameVal) + '" data-copy-msg="' + esc(tr('copiedGeneric')) + '">' + tr('copyBtn') + '</button>' : '')
      + '</div>'
      + phoneBlock
      + '</div>';
    var curTh = document.documentElement.getAttribute('data-theme') || 'royal';
    var thLabels = (I18N[state.lang] && I18N[state.lang].themes) || {};
    html += '<div class="theme-box">'
      + '<div class="theme-box-head"><span>' + tr('themeBoxTitle') + '</span></div>'
      + '<div class="theme-pills">'
      + THEME_KEYS.map(function (k) {
          var on = k === curTh;
          return '<button type="button" class="theme-pill' + (on ? ' active' : '') + '" data-pick-theme="' + k + '">'
            + '<span class="theme-dot" style="background:' + THEME_META[k].sw + '"></span>'
            + '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(thLabels[k] || k) + '</span>'
            + '</button>';
        }).join('')
      + '</div></div>';
    if (p.referral_link) {
      var refList = Array.isArray(p.referrals) ? p.referrals : [];
      var refBadge = (p.referrals_count > 0)
        ? '<span class="badge b-info">' + fmtNum(p.referrals_count) + ' ' + tr('referralsCount') + '</span>'
        : '';
      var invitedHtml = '<div class="ref-list-head"><span>' + tr('invitedListTitle') + '</span>'
        + '<span>' + fmtNum(refList.length) + '</span></div>';
      if (refList.length) {
        invitedHtml += '<div class="ref-list">' + refList.map(function (r) {
          var lbl = r.username ? ('@' + r.username) : ('ID: ' + r.id);
          return '<div class="ref-item"><span class="ref-item-id">' + esc(lbl) + '</span>'
            + '<span class="ref-item-date">' + esc(r.date || '') + '</span></div>';
        }).join('') + '</div>';
      } else {
        invitedHtml += '<div style="text-align:center;color:var(--mute);font-size:11px;padding:10px 4px">' + tr('noInvitedYet') + '</div>';
      }
      html += '<div class="ref-box">'
        + '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px">'
        + '<strong style="font-size:12px">' + tr('referralTitle') + '</strong>' + refBadge + '</div>'
        + '<div class="ref-url">' + esc(p.referral_link) + '</div>'
        + '<div class="ref-actions">'
        + '<button type="button" class="btn" data-copy="' + esc(p.referral_link) + '">' + tr('copyRef') + '</button>'
        + '<button type="button" class="btn btn-gold" data-share-ref="1">' + tr('shareRef') + '</button>'
        + '</div>'
        + invitedHtml
        + '</div>';
    }
    if (state.data.brand && state.data.brand.support_url) {
      html += '<button type="button" class="support-btn" data-open-support="1">' + tr('supportBtn') + '</button>';
    }
    var body = document.getElementById('profileBody');
    body.innerHTML = html;
    var verifyBtn = document.getElementById('btnVerifyPhone');
    if (verifyBtn) verifyBtn.addEventListener('click', requestPhoneVerify);
    var heroImg = body.querySelector('img[data-fallback]');
    if (heroImg) {
      heroImg.onerror = function () {
        var sp = document.createElement('span');
        sp.className = heroImg.className;
        sp.textContent = heroImg.dataset.fallback || '👤';
        heroImg.replaceWith(sp);
      };
    }
    document.getElementById('profileVeil').classList.add('open');
  }

  function stBadge(st) {
    var cls = st === 'active' ? 'b-ok' : (st === 'on_hold' ? 'b-info' : (st === 'limited' || st === 'expired' ? 'b-warn' : 'b-no'));
    return '<span class="badge ' + cls + '">' + esc((I18N[state.lang].st)[st] || st) + '</span>';
  }

  function serviceCardHtml(s) {
    var barClr = s.status !== 'active' ? 'var(--mute)' : (s.percent >= 85 ? 'var(--warn)' : 'var(--ok)');
    var volTxt = s.unlimited ? tr('unlimited') : (s.used_gb + ' / ' + s.total_gb + ' GB');
    var expTxt = s.expire_ts > 0 ? (s.expire_date + (s.days_left > 0 ? ' · ' + s.days_left + ' ' + tr('daysLeft') : '')) : s.expire_date;
    var onlineLbl = s.is_online ? esc(s.online_text) : (tr('lastSeenPrefix') + ' ' + esc(s.online_text || '—'));
    var needsRenew = (s.status !== 'active' && s.status !== 'on_hold')
      || (s.days_left > 0 && s.days_left <= 3)
      || (!s.unlimited && s.percent >= 85);
    var canReset = !!s.subscription_url && (s.status === 'active' || s.status === 'on_hold');
    var subRow = '';
    if (canReset || needsRenew) {
      subRow = '<div class="svc-sub-actions">'
        + (canReset ? '<button type="button" class="btn-sub" data-revoke="' + esc(s.id_invoice) + '">' + tr('resetLinkBtn') + '</button>' : '')
        + (needsRenew ? '<button type="button" class="btn-sub btn-sub-warn" data-bot-action="services">' + tr('renewBtn') + '</button>' : '')
        + '</div>';
    }
    return '<div class="card">'
      + '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">'
      + '<div><div style="font-weight:700;font-size:14px">' + esc(s.product_name || s.username) + '</div>'
      + '<div style="font-size:11px;color:var(--mute);margin-top:2px" dir="ltr">' + esc(s.username) + (s.location ? ' · ' + esc(s.location) : '') + '</div>'
      + '<div class="online-row"><span class="' + (s.is_online ? 'dot-on' : 'dot-off') + '"></span><span>' + onlineLbl + '</span></div></div>'
      + stBadge(s.status) + '</div>'
      + '<div style="display:flex;justify-content:space-between;font-size:12px;margin:11px 0 5px"><span>' + esc(volTxt) + '</span><span style="color:var(--mute)">' + esc(expTxt) + '</span></div>'
      + (s.unlimited ? '' : '<div class="bar-track"><div class="bar-fill" style="width:' + Math.min(100, s.percent) + '%;background:' + barClr + '"></div></div>')
      + (s.subscription_url ? '<div class="svc-actions">'
        + '<button type="button" class="btn btn-gold" data-copy="' + esc(s.subscription_url) + '">' + tr('copy') + '</button>'
        + '<button type="button" class="btn" data-qr="' + esc(s.subscription_url) + '" data-title="' + esc(s.username) + '">' + tr('qr') + '</button>'
        + '<button type="button" class="btn" data-apps="' + esc(s.id_invoice) + '">' + tr('apps') + '</button>'
        + '</div>' : '')
      + subRow
      + '</div>';
  }

  function renderAll() {
    var d = state.data;
    if (!d) return;
    state.lang = d.profile.lang === 'en' ? 'en' : 'fa';
    applyLang();

    document.getElementById('brandName').textContent = d.brand.name;
    document.getElementById('profilePillName').textContent = d.profile.name;
    applyHeaderAvatar(d.profile);
    document.getElementById('balanceVal').textContent = fmtNum(d.profile.balance);
    document.getElementById('roleBadge').textContent = I18N[state.lang].roles[d.profile.agent] || d.profile.agent;
    document.getElementById('userIdLine').textContent = 'ID: ' + d.profile.id;
    document.getElementById('kpiActive').textContent = fmtNum(d.summary.active_count);
    document.getElementById('kpiRemGb').textContent = fmtNum(d.summary.total_remaining_gb);
    document.getElementById('kpiExpiring').textContent = fmtNum(d.summary.expiring_soon_count);

    var rc = document.getElementById('resellerCard');
    if (d.profile.reseller && d.profile.reseller.quota_active) {
      var r = d.profile.reseller;
      rc.classList.remove('hidden');
      document.getElementById('quotaSalesTxt').textContent = r.sold_gb + ' / ' + r.min_gb + ' GB';
      document.getElementById('quotaPctTxt').textContent = r.percent + '%';
      document.getElementById('quotaBar').style.width = Math.min(100, r.percent) + '%';
      document.getElementById('quotaDaysBadge').textContent = r.days_left + ' ' + tr('daysLeft');
    } else {
      rc.classList.add('hidden');
    }

    var activeSvcs = d.services.filter(function (s) { return s.status === 'active' || s.status === 'on_hold'; }).slice(0, 2);
    document.getElementById('homeSvcs').innerHTML = activeSvcs.length ? activeSvcs.map(serviceCardHtml).join('') : '<div class="card" style="text-align:center;color:var(--mute)">' + tr('empty') + '</div>';

    var isRs = d.profile && (d.profile.agent === 'n' || d.profile.agent === 'n2');
    document.getElementById('navBtnReseller').classList.toggle('hidden', !isRs);
    document.getElementById('bottomNavInner').classList.toggle('cols-4', isRs);
    if (isRs) {
      renderResellerTab();
    } else if (state.tab === 'reseller') {
      switchTab('home');
    }

    renderServices();
    renderHistory();
  }

  function filteredRsProducts() {
    if (!state.rsCatalog || !Array.isArray(state.rsCatalog.products)) return [];
    var loc = document.getElementById('rsPanelSel').value || '';
    return state.rsCatalog.products.filter(function (p) {
      return !loc || p.location === '/all' || p.location === loc;
    });
  }

  function currentRsPanel() {
    if (!state.rsCatalog || !Array.isArray(state.rsCatalog.panels)) return null;
    var name = document.getElementById('rsPanelSel').value || '';
    return state.rsCatalog.panels.find(function (p) { return p.name === name; }) || state.rsCatalog.panels[0] || null;
  }

  function calcCustomPrice(cvol, gb) {
    if (!cvol || gb <= 0) return 0;
    var minV = cvol.vol_min || 5, maxV = cvol.vol_max || 500;
    if (gb < minV || gb > maxV) return 0;
    var days = 60;
    var step = cvol.round_step || 0;
    var raw = 0;
    if (cvol.source === 'cvol') {
      var tier = 0;
      (cvol.tiers || []).forEach(function (pair) { if (gb >= pair[0]) tier = pair[1]; });
      raw = gb * (cvol.rate_gb || 0) * (100 - tier) / 100 + days * (cvol.rate_day || 0);
      if (cvol.sale_pct > 0) raw = raw * (100 - cvol.sale_pct) / 100;
    } else if (Array.isArray(cvol.brackets) && cvol.brackets.length) {
      var chosen = cvol.brackets[0];
      for (var i = 0; i < cvol.brackets.length; i++) {
        if (gb >= cvol.brackets[i].vol) chosen = cvol.brackets[i];
        else break;
      }
      raw = gb * (chosen.rate || 0);
      if (gb >= chosen.vol && raw < chosen.price) raw = chosen.price;
    }
    var basePrice = step > 0 ? (Math.ceil(raw / step) * step) : Math.round(raw);
    var disc = (state.rsCatalog && state.rsCatalog.discount_pct) ? state.rsCatalog.discount_pct : 0;
    if (disc > 0) basePrice = Math.round(basePrice - (basePrice * disc / 100));
    return Math.max(0, Math.round(basePrice));
  }

  function currentRsQty() {
    var v = parseInt(document.getElementById('rsQtyIn').value, 10);
    if (isNaN(v) || v < 1) return 1;
    if (v > 50) return 50;
    return v;
  }

  function syncQtyPills(q) {
    document.querySelectorAll('.rs-qty-pill').forEach(function (b) {
      b.classList.toggle('active', parseInt(b.dataset.qty, 10) === q);
    });
  }

  function updateRsPricePreview() {
    var p = currentRsPanel();
    var qty = currentRsQty();
    syncQtyPills(qty);
    var unitPrice = 0, unitGb = 0;
    if (state.rsMode === 'custom' && p && p.cvol) {
      var gb = parseInt(document.getElementById('rsCustomGb').value, 10) || 0;
      unitPrice = calcCustomPrice(p.cvol, gb);
      unitGb = gb;
    } else {
      var sel = document.getElementById('rsProdSel');
      var list = filteredRsProducts();
      var prod = list.find(function (x) { return x.code === sel.value; });
      if (prod) { unitPrice = prod.price; unitGb = prod.volume_gb; }
    }
    var totalPrice = unitPrice * qty;
    var subEl = document.getElementById('rsPriceSub');
    if (unitPrice > 0) {
      document.getElementById('rsPriceVal').textContent = fmtNum(totalPrice) + ' ' + tr('toman');
      var perGbTxt = (state.rsMode === 'custom' && unitGb > 0)
        ? (' · ' + fmtNum(Math.round(unitPrice / unitGb)) + ' ' + tr('rsPerGb'))
        : '';
      subEl.textContent = qty > 1
        ? (qty + ' × ' + fmtNum(unitPrice) + ' · +' + fmtNum(Math.round(unitGb * qty * 10) / 10) + ' GB' + perGbTxt)
        : ('+' + fmtNum(unitGb) + ' GB' + perGbTxt);
    } else {
      document.getElementById('rsPriceVal').textContent = '—';
      subEl.textContent = '';
    }
    var btn = document.getElementById('rsCreateBtn');
    if (btn && !btn.disabled) {
      btn.textContent = qty > 1 ? tr('rsCreateBulkBtn').replace('{n}', fmtNum(qty)) : tr('rsCreateBtn');
    }
  }

  function setRsMode(mode) {
    var p = currentRsPanel();
    var hasCvol = !!(p && p.cvol);
    var prods = filteredRsProducts();
    if (mode === 'custom' && !hasCvol) mode = 'plan';
    if (mode === 'plan' && prods.length === 0 && hasCvol) mode = 'custom';
    state.rsMode = mode;
    document.querySelectorAll('[data-rsmode]').forEach(function (b) { b.classList.toggle('active', b.dataset.rsmode === mode); });
    document.getElementById('rsPlanWrap').classList.toggle('hidden', mode !== 'plan');
    document.getElementById('rsCustomWrap').classList.toggle('hidden', mode !== 'custom');
    updateRsPricePreview();
  }

  function renderResellerCatalog() {
    var pSel = document.getElementById('rsPanelSel');
    var prSel = document.getElementById('rsProdSel');
    var panels = (state.rsCatalog && state.rsCatalog.panels) || [];
    var oldP = pSel.value;
    pSel.innerHTML = panels.map(function (p) {
      return '<option value="' + esc(p.name) + '">' + esc(p.name) + '</option>';
    }).join('');
    if (oldP && panels.some(function (x) { return x.name === oldP; })) pSel.value = oldP;

    // Hide server dropdown completely when there is only 1 panel
    document.getElementById('rsPanelWrap').classList.toggle('hidden', panels.length <= 1);

    var prods = filteredRsProducts();
    var oldCode = prSel.value;
    if (!oldCode || !prods.some(function (x) { return x.code === oldCode; })) {
      prSel.value = prods.length ? prods[0].code : '';
    }
    var curCode = prSel.value;
    var grid = document.getElementById('rsPlanGrid');
    if (grid) {
      grid.innerHTML = prods.length ? prods.map(function (pr) {
        var on = pr.code === curCode;
        var volLbl = pr.volume_gb > 0 ? (fmtNum(pr.volume_gb) + ' GB') : tr('unlimited');
        var durLbl = pr.days > 0
          ? (state.lang === 'fa' ? (fmtNum(pr.days) + ' روزه') : (fmtNum(pr.days) + 'd'))
          : tr('unlimited');
        return '<button type="button" class="rs-plan-card' + (on ? ' active' : '') + '" data-plan-code="' + esc(pr.code) + '">'
          + '<span class="rs-plan-check">✓</span>'
          + '<div class="rs-plan-top"><span class="rs-plan-vol">' + esc(volLbl) + '</span><span class="rs-plan-dur">' + esc(durLbl) + '</span></div>'
          + '<div class="rs-plan-price">' + fmtNum(pr.price) + ' ' + tr('toman') + '</div>'
          + '</button>';
      }).join('') : '<div style="grid-column:1/-1;text-align:center;color:var(--mute);font-size:12px;padding:10px">' + tr('rsNoCatalog') + '</div>';
    }

    var curP = currentRsPanel();
    var cvol = curP ? curP.cvol : null;
    document.getElementById('rsModeTabs').classList.toggle('hidden', !(cvol && prods.length > 0));
    if (cvol) {
      var gbIn = document.getElementById('rsCustomGb');
      gbIn.min = cvol.vol_min || 5;
      gbIn.max = cvol.vol_max || 500;
    }
    setRsMode(prods.length > 0 ? state.rsMode : (cvol ? 'custom' : 'plan'));
    document.getElementById('rsCreateBtn').disabled = (panels.length === 0 || (prods.length === 0 && !cvol));
    updateRsPricePreview();
  }

  async function loadResellerCatalog() {
    var initData = tg ? (tg.initData || '') : '';
    if (!initData) return;
    try {
      var res = await fetch('api.php?action=reseller_catalog', {
        headers: { 'X-Telegram-Init-Data': initData },
        cache: 'no-store',
      });
      var j = await res.json();
      if (j.ok) {
        state.rsCatalog = j;
        renderResellerCatalog();
      }
    } catch (e) {}
  }

  function renderResellerTab() {
    var d = state.data; if (!d || !d.profile) return;
    var r = d.profile.reseller;
    document.getElementById('rsCreditVal').textContent = fmtNum(d.profile.balance) + ' ' + tr('toman');
    if (r) {
      document.getElementById('rsSoldVal').textContent = r.quota_active ? (r.sold_gb + ' / ' + r.min_gb + ' GB') : (r.sold_gb + ' GB');
      document.getElementById('rsDaysBadge').textContent = r.quota_active ? (r.days_left + ' ' + tr('daysLeft')) : (r.exempt ? 'Exempt' : 'Active');
      document.getElementById('rsQuotaBar').style.width = Math.min(100, r.percent || 0) + '%';
      document.getElementById('rsQuotaPct').textContent = (r.percent || 0) + '%';
    }
    var q = (document.getElementById('rsCrmSearch').value || '').toLowerCase();
    var list = (d.services || []).filter(function (s) {
      if (!q) return true;
      return (s.username + ' ' + (s.note || '') + ' ' + s.product_name + ' ' + s.location).toLowerCase().indexOf(q) !== -1;
    });
    document.getElementById('rsCrmCount').textContent = fmtNum(list.length);
    document.getElementById('rsCrmList').innerHTML = list.length ? list.map(function (s) {
      var title = s.note ? (s.note + ' · ' + s.username) : (s.product_name || s.username);
      var clone = Object.assign({}, s, { product_name: title });
      return serviceCardHtml(clone);
    }).join('') : '<div class="card" style="text-align:center;color:var(--mute)">' + tr('empty') + '</div>';
  }

  async function submitResellerCreate() {
    var btn = document.getElementById('rsCreateBtn');
    var p = currentRsPanel();
    var panel = p ? p.name : '';
    var code = document.getElementById('rsProdSel').value || '';
    var qty = parseInt(document.getElementById('rsQtyIn').value, 10);
    if (isNaN(qty) || qty < 1 || qty > 50) { toast(tr('rsErrQty')); return; }
    var note = (document.getElementById('rsNoteIn').value || '').trim();
    var uname = (document.getElementById('rsUserIn').value || '').trim().toLowerCase();
    var payload = { mode: state.rsMode, panel: panel, qty: qty, note: note, username: uname };
    if (!panel) { toast(tr('rsNoCatalog')); return; }
    if (state.rsMode === 'custom') {
      payload.gb = parseInt(document.getElementById('rsCustomGb').value, 10) || 0;
      payload.days = 60;
      var cMin = (p && p.cvol && p.cvol.vol_min) ? p.cvol.vol_min : 5;
      var cMax = (p && p.cvol && p.cvol.vol_max) ? p.cvol.vol_max : 500;
      if (payload.gb < cMin || payload.gb > cMax) { toast(tr('rsErrCustom')); return; }
    } else {
      if (!code) { toast(tr('rsNoCatalog')); return; }
      payload.code_product = code;
    }
    if (uname && !/^[a-z0-9_]{3,20}$/.test(uname)) { toast(tr('rsErrUser')); return; }
    haptic();
    btn.disabled = true;
    btn.textContent = tr('rsCreating') + (qty > 1 ? (' (0/' + qty + ')') : '');
    try {
      var res = await fetch('api.php?action=reseller_create', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Telegram-Init-Data': tg ? (tg.initData || '') : '' },
        body: JSON.stringify(payload),
        cache: 'no-store',
      });
      var j = await res.json();
      if (!j.ok) {
        if (j.error === 'insufficient_balance') toast(tr('rsErrBal'));
        else if (j.error === 'invalid_username') toast(tr('rsErrUser'));
        else if (j.error === 'invalid_qty') toast(tr('rsErrQty'));
        else if (j.error === 'invalid_custom_spec') toast(tr('rsErrCustom'));
        else toast(tr('rsErrCreate'));
        return;
      }
      var items = Array.isArray(j.items) && j.items.length ? j.items : (j.created ? [j.created] : []);
      var cr = items[0];
      if (!cr) { toast(tr('rsErrCreate')); return; }
      if (state.data && state.data.profile) {
        state.data.profile.balance = j.balance;
        if (j.reseller) state.data.profile.reseller = j.reseller;
      }
      document.getElementById('rsNoteIn').value = '';
      document.getElementById('rsUserIn').value = '';
      document.getElementById('rsQtyIn').value = '1';
      var isBulk = items.length > 1;
      var qrBox = document.getElementById('delivQr');
      var allLinks = items.map(function (it) { return it.subscription_url; }).filter(Boolean).join('\n');
      var msgText = '';
      if (isBulk) {
        document.getElementById('delivTitle').textContent = tr('delivBulkTitle').replace('{n}', fmtNum(items.length));
        qrBox.classList.add('hidden');
        qrBox.innerHTML = '';
        var warnLine = j.qty_failed > 0 ? (tr('delivPartialWarn').replace('{f}', fmtNum(j.qty_failed)) + '\n\n') : '';
        var header = state.lang === 'en'
          ? 'RoyalV Bulk Accounts (' + items.length + '× ' + cr.product_name + ' · ' + cr.volume_gb + ' GB)\nExpiry: ' + cr.expire_date + '\n\n'
          : 'ساخت عمده RoyalV (' + items.length + ' عدد ' + cr.product_name + ' · ' + cr.volume_gb + ' گیگ)\nانقضا: ' + cr.expire_date + '\n\n';
        var lines = items.map(function (it, idx) {
          return (idx + 1) + ') ' + it.username + (it.note ? ' (' + it.note + ')' : '') + '\n' + it.subscription_url;
        }).join('\n\n');
        msgText = warnLine + header + lines;
        document.getElementById('delivCopyLink').textContent = tr('delivCopyAllLinks');
      } else {
        document.getElementById('delivTitle').textContent = tr('delivTitle');
        qrBox.classList.remove('hidden');
        qrBox.innerHTML = cr.subscription_url ? window.RoyalQR.svg(cr.subscription_url, 170) : '';
        msgText = (state.lang === 'en'
          ? 'RoyalV VPN Account\n'
            + 'Plan: ' + cr.product_name + '\n'
            + 'Volume: ' + cr.volume_gb + ' GB | Expiry: ' + cr.expire_date + '\n'
            + (cr.note ? ('Note: ' + cr.note + '\n') : '')
            + 'Link:\n' + cr.subscription_url
          : 'سرویس اختصاصی RoyalV\n'
            + 'پلن: ' + cr.product_name + '\n'
            + 'حجم: ' + cr.volume_gb + ' گیگ | انقضا: ' + cr.expire_date + '\n'
            + (cr.note ? ('نام مشتری: ' + cr.note + '\n') : '')
            + 'لینک اشتراک:\n' + cr.subscription_url);
        document.getElementById('delivCopyLink').textContent = tr('delivCopyLink');
      }
      document.getElementById('delivMsg').textContent = msgText;
      document.getElementById('delivCopyLink').onclick = function () { copyText(allLinks || cr.subscription_url); };
      document.getElementById('delivCopyMsg').onclick = function () { copyText(msgText, tr('copiedGeneric')); };
      document.getElementById('delivShare').onclick = function () {
        var shareUrl = isBulk
          ? ('https://t.me/share/url?url=' + encodeURIComponent('https://t.me/' + ((state.data && state.data.brand && state.data.brand.bot_username) || '')) + '&text=' + encodeURIComponent(msgText))
          : ('https://t.me/share/url?url=' + encodeURIComponent(cr.subscription_url || '') + '&text=' + encodeURIComponent(msgText));
        openTgUrl(shareUrl, false);
      };
      document.getElementById('deliveryVeil').classList.add('open');
      toast(isBulk ? tr('delivBulkCreated').replace('{n}', fmtNum(items.length)) : tr('delivCreated'));
      loadData(false);
    } catch (e) {
      toast(tr('connError'));
    } finally {
      btn.disabled = false;
      updateRsPricePreview();
    }
  }

  function renderServices() {
    var d = state.data; if (!d) return;
    var q = (document.getElementById('svcSearch').value || '').toLowerCase();
    var list = d.services.filter(function (s) {
      if (state.svcFilter === 'active' && s.status !== 'active' && s.status !== 'on_hold') return false;
      if (state.svcFilter === 'ended' && (s.status === 'active' || s.status === 'on_hold')) return false;
      if (q && (s.username + ' ' + s.product_name + ' ' + s.location).toLowerCase().indexOf(q) === -1) return false;
      return true;
    });
    document.getElementById('servicesList').innerHTML = list.length ? list.map(serviceCardHtml).join('') : '<div class="card" style="text-align:center;color:var(--mute)">' + tr('empty') + '</div>';
  }

  function renderHistory() {
    var d = state.data; if (!d) return;
    var box = document.getElementById('historyList');
    if (state.histTab === 'payments') {
      box.innerHTML = d.payments.length ? d.payments.map(function (p) {
        var stKey = String(p.status || '').toLowerCase();
        var ok = stKey === 'paid' || stKey === 'success';
        var stLbl = (I18N[state.lang].paySt && I18N[state.lang].paySt[stKey]) || p.status;
        return '<div class="card" style="display:flex;justify-content:space-between;align-items:center">'
          + '<div><div style="font-weight:700">' + fmtNum(p.price) + ' ' + tr('toman') + '</div>'
          + '<div style="font-size:11px;color:var(--mute)">' + esc(p.method) + ' · ' + esc(p.date) + '</div></div>'
          + '<span class="badge ' + (ok ? 'b-ok' : 'b-warn') + '">' + esc(stLbl) + '</span></div>';
      }).join('') : '<div class="card" style="text-align:center;color:var(--mute)">' + tr('empty') + '</div>';
    } else {
      box.innerHTML = d.orders.length ? d.orders.map(function (o) {
        return '<div class="card" style="display:flex;justify-content:space-between;align-items:center">'
          + '<div><div style="font-weight:700">' + esc(o.product_name) + '</div>'
          + '<div style="font-size:11px;color:var(--mute)">' + esc(o.location) + ' · ' + esc(o.date) + '</div></div>'
          + '<div style="text-align:end"><div style="font-weight:700;font-size:13px">' + fmtNum(o.price) + '</div>' + stBadge(o.status === 'active' ? 'active' : 'expired') + '</div></div>';
      }).join('') : '<div class="card" style="text-align:center;color:var(--mute)">' + tr('empty') + '</div>';
    }
  }

  function switchTab(tab) {
    haptic();
    state.tab = tab;
    ['home', 'services', 'history', 'reseller'].forEach(function (k) {
      document.getElementById('pane-' + k).classList.toggle('hidden', k !== tab);
    });
    document.querySelectorAll('.nav-btn').forEach(function (b) { b.classList.toggle('active', b.dataset.tab === tab); });
    if (tab === 'reseller' && !state.rsCatalog) loadResellerCatalog();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  async function loadData(refresh) {
    var initData = tg ? (tg.initData || '') : '';
    if (!initData) {
      document.getElementById('homeSvcs').innerHTML = '<div class="card" style="text-align:center;color:var(--warn)">' + tr('errAuth') + '</div>';
      return;
    }
    try {
      var res = await fetch('api.php?action=bootstrap' + (refresh ? '&refresh=1' : ''), {
        headers: { 'X-Telegram-Init-Data': initData },
        cache: 'no-store',
      });
      var j = await res.json();
      if (!j.ok) {
        document.getElementById('homeSvcs').innerHTML = '<div class="card" style="text-align:center;color:var(--no)">' + esc(j.error || 'Error') + '</div>';
        return;
      }
      state.data = j;
      renderAll();
    } catch (e) {
      document.getElementById('homeSvcs').innerHTML = '<div class="card" style="text-align:center;color:var(--no)">' + tr('connError') + '</div>';
    }
  }

  document.querySelectorAll('.nav-btn').forEach(function (b) { b.addEventListener('click', function () { switchTab(b.dataset.tab); }); });
  document.getElementById('btnSeeAll').addEventListener('click', function () { switchTab('services'); });
  document.getElementById('btnLang').addEventListener('click', toggleLanguage);
  document.getElementById('btnProfile').addEventListener('click', openProfileSheet);
  document.getElementById('btnRefresh').addEventListener('click', function () { haptic(); loadData(true); });
  document.getElementById('confirmCancel').addEventListener('click', function () { document.getElementById('confirmVeil').classList.remove('open'); });
  document.getElementById('confirmOk').addEventListener('click', runRevokeSub);
  document.getElementById('svcSearch').addEventListener('input', renderServices);
  document.getElementById('rsCrmSearch').addEventListener('input', renderResellerTab);
  document.getElementById('rsPanelSel').addEventListener('change', renderResellerCatalog);
  document.getElementById('rsCustomGb').addEventListener('input', updateRsPricePreview);
  document.getElementById('rsQtyIn').addEventListener('input', updateRsPricePreview);
  document.querySelectorAll('.rs-qty-pill').forEach(function (b) {
    b.addEventListener('click', function () {
      haptic();
      document.getElementById('rsQtyIn').value = b.dataset.qty;
      updateRsPricePreview();
    });
  });
  document.querySelectorAll('[data-rsmode]').forEach(function (b) {
    b.addEventListener('click', function () { haptic(); setRsMode(b.dataset.rsmode); });
  });
  document.getElementById('rsCreateBtn').addEventListener('click', submitResellerCreate);
  document.querySelectorAll('.chip').forEach(function (c) {
    c.addEventListener('click', function () {
      haptic(); state.svcFilter = c.dataset.filter;
      document.querySelectorAll('.chip').forEach(function (x) { x.classList.toggle('active', x === c); });
      renderServices();
    });
  });
  document.querySelectorAll('.seg-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      haptic(); state.histTab = t.dataset.hist;
      document.querySelectorAll('.seg-tab').forEach(function (x) { x.classList.toggle('active', x === t); });
      renderHistory();
    });
  });

  document.addEventListener('click', function (ev) {
    if (ev.target.classList && (ev.target.classList.contains('sheet-veil') || ev.target.classList.contains('confirm-veil'))) {
      ev.target.classList.remove('open');
      return;
    }
    var rv = ev.target.closest('[data-revoke]');
    if (rv) { openRevokeConfirm(rv.dataset.revoke); return; }
    var pc = ev.target.closest('[data-plan-code]');
    if (pc) {
      haptic();
      document.getElementById('rsProdSel').value = pc.dataset.planCode;
      document.querySelectorAll('.rs-plan-card').forEach(function (el) {
        el.classList.toggle('active', el.dataset.planCode === pc.dataset.planCode);
      });
      updateRsPricePreview();
      return;
    }
    var pt = ev.target.closest('[data-pick-theme]');
    if (pt) {
      haptic();
      applyUserTheme(pt.dataset.pickTheme, true);
      openProfileSheet();
      toast(tr('themeChanged'));
      return;
    }
    var sh = ev.target.closest('[data-share-ref]');
    if (sh && state.data && state.data.profile && state.data.profile.referral_link) {
      var shareUrl = 'https://t.me/share/url?url=' + encodeURIComponent(state.data.profile.referral_link)
        + '&text=' + encodeURIComponent(tr('shareRefText'));
      openTgUrl(shareUrl, false);
      return;
    }
    var sp = ev.target.closest('[data-open-support]');
    if (sp && state.data && state.data.brand && state.data.brand.support_url) {
      openTgUrl(state.data.brand.support_url, true);
      return;
    }
    var ba = ev.target.closest('[data-bot-action]');
    if (ba && state.data && state.data.brand && state.data.brand.bot_username) {
      openTgUrl('https://t.me/' + state.data.brand.bot_username + '?start=' + encodeURIComponent(ba.dataset.botAction), true);
      return;
    }
    var cp = ev.target.closest('[data-copy]');
    if (cp) { copyText(cp.dataset.copy, cp.dataset.copyMsg); return; }
    var qr = ev.target.closest('[data-qr]');
    if (qr) {
      haptic();
      document.getElementById('qrTitle').textContent = qr.dataset.title || 'QR Code';
      document.getElementById('qrUrl').textContent = qr.dataset.qr;
      document.getElementById('qrBox').innerHTML = window.RoyalQR.svg(qr.dataset.qr, 210);
      document.getElementById('qrCopyBtn').onclick = function () { copyText(qr.dataset.qr); };
      document.getElementById('qrVeil').classList.add('open');
      return;
    }
    var ap = ev.target.closest('[data-apps]');
    if (ap && state.data) {
      haptic();
      var svc = state.data.services.find(function (x) { return x.id_invoice === ap.dataset.apps; });
      if (!svc) return;
      var body = document.getElementById('appsBody');
      body.innerHTML = (svc.subapps || []).map(function (a) {
        return '<a class="app-row" href="' + esc(a.url) + '" target="_blank" rel="noopener">'
          + '<div style="display:flex;align-items:center;gap:10px"><img class="app-ico" src="' + esc(a.icon) + '" alt=""><strong>' + esc(a.name) + '</strong></div>'
          + '<span class="badge b-gold">' + tr('openApp') + '</span></a>';
      }).join('') || '<div style="color:var(--mute);text-align:center">' + tr('empty') + '</div>';
      document.getElementById('appsVeil').classList.add('open');
      return;
    }
    var cl = ev.target.closest('[data-close]');
    if (cl) { document.getElementById(cl.dataset.close).classList.remove('open'); }
  });

  loadData(false);
})();
</script>
</body>
</html>

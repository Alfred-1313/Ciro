<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_miniapp') {
    csrf_check_post();
    $maInstalled = is_file(dirname(__DIR__) . '/app/index.php');
    $wantOn = !empty($_POST['miniapp_enabled']);
    $newStatus = ($wantOn && $maInstalled) ? 'onminiapp' : 'offminiapp';
    $allowedThemes = ['royal', 'gold', 'azure', 'wealth', 'crimson', 'ocean', 'noir'];
    $newTheme = strtolower(trim((string) ($_POST['miniapp_theme'] ?? 'royal')));
    if (!in_array($newTheme, $allowedThemes, true)) {
        $newTheme = 'royal';
    }
    $brandName = trim((string) ($_POST['miniapp_bot_name'] ?? ''));
    if (function_exists('mb_substr')) {
        $brandName = mb_substr($brandName, 0, 40, 'UTF-8');
    } else {
        $brandName = substr($brandName, 0, 40);
    }
    if (function_exists('addFieldToTable')) {
        addFieldToTable('setting', 'miniapp_theme', 'royal', 'VARCHAR(24)');
        addFieldToTable('setting', 'miniapp_bot_name', '', 'VARCHAR(80)');
    }
    update('setting', 'miniapp_status', $newStatus);
    update('setting', 'miniapp_theme', $newTheme);
    update('setting', 'miniapp_bot_name', $brandName);
    if ($newStatus === 'onminiapp' && !empty($domainhosts)) {
        $menuBtnText = trim((string) ($textbotlang['keyboard']['miniAppMenuBtn'] ?? '📱 پنل کاربری'));
        telegram('setChatMenuButton', [
            'menu_button' => json_encode([
                'type' => 'web_app',
                'text' => $menuBtnText !== '' ? $menuBtnText : '📱 پنل کاربری',
                'web_app' => ['url' => "https://{$domainhosts}/app/"],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    } else {
        telegram('setChatMenuButton', [
            'menu_button' => json_encode(['type' => 'default']),
        ]);
    }
    if ($wantOn && !$maInstalled) {
        flash('error', $textbotlang['keyboard']['miniAppNotInstalledAlert'] ?? 'Mini App is not installed.');
    } else {
        flash('success', $textbotlang['panel']['miniAppSaved'] ?? 'Saved.');
    }
    header('Location: settings.php?tab=miniapp');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    csrf_check_post();
    $cur = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $admin = db_fetch($pdo, "SELECT * FROM admin WHERE username = ?", [$_SESSION['admin_user']]);
    $valid = password_verify($cur, $admin['password']) || $cur === $admin['password'];

    if (!$valid) {
        flash('error', $textbotlang['panel']['settingsCurrentPasswordWrong']);
    } elseif ($new !== $confirm) {
        flash('error', $textbotlang['panel']['settingsNewPasswordMismatch']);
    } elseif (strlen($new) < 6) {
        flash('error', $textbotlang['panel']['settingsPasswordMinLength']);
    } else {
        db_query(
            $pdo,
            "UPDATE admin SET password = ? WHERE username = ?",
            [password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), $_SESSION['admin_user']]
        );
        flash('success', $textbotlang['panel']['settingsPasswordChanged']);
    }
    header('Location: settings.php?tab=security');
    exit;
}

$tab = $_GET['tab'] ?? 'appearance';

$themes = [
    'shab' => ['name' => $textbotlang['panel']['settingsThemeShab'], 'desc' => $textbotlang['panel']['settingsThemeShabDesc'], 'c' => ['#14151C', '#1D1E26', '#BA4DFF', '#C44FFF'], 'dark' => true],
    'gold' => ['name' => $textbotlang['panel']['settingsThemeObsidianGold'], 'desc' => $textbotlang['panel']['settingsThemeObsidianGoldDesc'], 'c' => ['#0B0A08', '#161410', '#FACC15', '#CA8A04'], 'dark' => true],
    'royal' => ['name' => $textbotlang['panel']['settingsThemeNoirViolet'], 'desc' => $textbotlang['panel']['settingsThemeNoirVioletDesc'], 'c' => ['#07070D', '#12121D', '#A855F7', '#6D28D9'], 'dark' => true],
    'wealth' => ['name' => $textbotlang['panel']['settingsThemeOldMoney'], 'desc' => $textbotlang['panel']['settingsThemeOldMoneyDesc'], 'c' => ['#06140E', '#0C2219', '#D4AF37', '#10B981'], 'dark' => true],
    'crimson' => ['name' => $textbotlang['panel']['settingsThemeCrimsonNoir'], 'desc' => $textbotlang['panel']['settingsThemeCrimsonNoirDesc'], 'c' => ['#0D0709', '#191013', '#F43F5E', '#BE123C'], 'dark' => true],
    'navy' => ['name' => $textbotlang['panel']['settingsThemeBlueSea'], 'desc' => $textbotlang['panel']['settingsThemeBlueSeaDesc'], 'c' => ['#0F172A', '#1E293B', '#06B6D4', '#22C55E'], 'dark' => true],
    'purple' => ['name' => $textbotlang['panel']['settingsThemeDreamPurple'], 'desc' => $textbotlang['panel']['settingsThemeDreamPurpleDesc'], 'c' => ['#180D2E', '#231545', '#A855F7', '#F43F5E'], 'dark' => true],
    'emerald' => ['name' => $textbotlang['panel']['settingsThemeEmeraldGreen'], 'desc' => $textbotlang['panel']['settingsThemeEmeraldGreenDesc'], 'c' => ['#0A1F1C', '#132E2A', '#10B981', '#84CC16'], 'dark' => true],
    'sunset' => ['name' => $textbotlang['panel']['settingsThemeWarmSunset'], 'desc' => $textbotlang['panel']['settingsThemeWarmSunsetDesc'], 'c' => ['#1A0D0D', '#2A1615', '#F97316', '#FBBF24'], 'dark' => true],
    'slate' => ['name' => $textbotlang['panel']['settingsThemeBlack'], 'desc' => $textbotlang['panel']['settingsThemeBlackDesc'], 'c' => ['#080808', '#141414', '#E2E8F0', '#22C55E'], 'dark' => true],
    'azure' => ['name' => $textbotlang['panel']['settingsThemeAzureWhite'], 'desc' => $textbotlang['panel']['settingsThemeAzureWhiteDesc'], 'c' => ['#F5F9FF', '#FFFFFF', '#2563EB', '#1D4ED8'], 'dark' => false],
    'rose' => ['name' => $textbotlang['panel']['settingsThemeRosePorcelain'], 'desc' => $textbotlang['panel']['settingsThemeRosePorcelainDesc'], 'c' => ['#FFF5F7', '#FFFFFF', '#BE185D', '#DB2777'], 'dark' => false],
    'light' => ['name' => $textbotlang['panel']['settingsThemeLightWhite'], 'desc' => $textbotlang['panel']['settingsThemeLightWhiteDesc'], 'c' => ['#F1F5F9', '#FFFFFF', '#0891B2', '#16A34A'], 'dark' => false],
    'linen' => ['name' => $textbotlang['panel']['settingsThemeCreamPaper'], 'desc' => $textbotlang['panel']['settingsThemeCreamPaperDesc'], 'c' => ['#FAF7F2', '#FFFFFF', '#B87333', '#5D7C4A'], 'dark' => false],
    'mint' => ['name' => $textbotlang['panel']['settingsThemeMintGreen'], 'desc' => $textbotlang['panel']['settingsThemeMintGreenDesc'], 'c' => ['#F0FDF4', '#FFFFFF', '#166534', '#1D4ED8'], 'dark' => false],
    'lavender' => ['name' => $textbotlang['panel']['settingsThemeLavender'], 'desc' => $textbotlang['panel']['settingsThemeLavenderDesc'], 'c' => ['#FAF5FF', '#FFFFFF', '#6D28D9', '#15803D'], 'dark' => false],
];

$tabs = [
    'appearance' => ['icon' => 'settings', 'label' => $textbotlang['panel']['settingsTabAppearance']],
    'miniapp' => ['icon' => 'smartphone', 'label' => $textbotlang['panel']['settingsTabMiniApp'] ?? 'مینی‌اپ'],
    'security' => ['icon' => 'block', 'label' => $textbotlang['panel']['settingsTabSecurity']],
    'system' => ['icon' => 'dashboard', 'label' => $textbotlang['panel']['settingsTabSystem']],
];

$pageTitle = $textbotlang['panel']['settingsTitle'];
$activeNav = 'settings';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;gap:4px;width:fit-content;max-width:100%;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:14px;padding:4px;overflow-x:auto"
    class="fade-up">
    <?php foreach ($tabs as $key => $tab_data): ?>
        <a href="?tab=<?= $key ?>"
            style="display:flex;align-items:center;gap:6px;padding:8px 14px;border-radius:10px;font-size:.82rem;font-weight:600;white-space:nowrap;flex-shrink:0;transition:all .15s;text-decoration:none;
                  <?= $tab === $key ? 'background:var(--sf3);color:var(--text)' : 'color:var(--mute)' ?>">
            <?= icon($tab_data['icon'], 15) ?>     <?= $tab_data['label'] ?>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'appearance'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsHeading'] ?></div>
                <div class="card-subtitle"><?= $textbotlang['panel']['settingsAppearanceSection'] ?></div>
            </div>
        </div>
        <div class="card-body">
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);margin-bottom:10px">
                <?= $textbotlang['panel']['settingsThemeLabel'] ?></div>
            <div class="theme-grid" style="margin-bottom:20px">
                <?php foreach ($themes as $key => $theme):
                    if (!$theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);margin-bottom:10px">
                <?= $textbotlang['panel']['settingsSecuritySection'] ?></div>
            <div class="theme-grid">
                <?php foreach ($themes as $key => $theme):
                    if ($theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview" style="border:1px solid var(--bd)">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="card fade-up d1" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsCurrentPasswordLabel'] ?></div>
            </div>
        </div>
        <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap">
            <button onclick="setSidebarMode(false)" class="btn btn-ghost" id="modeExpanded"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="13" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="9" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="9" height="2" rx="1" fill="var(--bd)" />
                    <rect x="15" y="0" width="29" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsNewPasswordLabel'] ?></span>
            </button>
            <button onclick="setSidebarMode(true)" class="btn btn-ghost" id="modeCollapsed"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="7" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="3" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="3" height="2" rx="1" fill="var(--bd)" />
                    <rect x="9" y="0" width="35" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsConfirmPasswordLabel'] ?></span>
            </button>
        </div>
    </div>

<?php elseif ($tab === 'miniapp'):
    $maSetting = select('setting', '*', null, null, 'select', ['cache' => false]) ?: [];
    $maInstalled = is_file(dirname(__DIR__) . '/app/index.php');
    $maIsOn = (($maSetting['miniapp_status'] ?? 'offminiapp') === 'onminiapp');
    $maCurTheme = strtolower(trim((string) ($maSetting['miniapp_theme'] ?? 'royal')));
    $maBrandName = (string) ($maSetting['miniapp_bot_name'] ?? '');
    $kbL = $textbotlang['keyboard'] ?? [];
    $maThemes = [
        'royal' => $kbL['miniAppThemeRoyal'] ?? '🟣 کهکشان (پیش‌فرض)',
        'gold' => $kbL['miniAppThemeGold'] ?? '🟡 طلای سیاه',
        'azure' => $kbL['miniAppThemeAzure'] ?? '🔵 آسمان (روشن)',
        'wealth' => $kbL['miniAppThemeWealth'] ?? '🟢 زمرد سلطنتی',
        'crimson' => $kbL['miniAppThemeCrimson'] ?? '🔴 یاقوت شب',
        'ocean' => $kbL['miniAppThemeOcean'] ?? '🌊 اقیانوس',
        'noir' => $kbL['miniAppThemeNoir'] ?? '⚪️ کربن',
    ];
    if (!isset($maThemes[$maCurTheme])) {
        $maCurTheme = 'royal';
    }
?>
    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= icon('smartphone', 16) ?> <?= htmlspecialchars($textbotlang['panel']['settingsTabMiniApp'] ?? 'تنظیمات مینی‌اپ') ?></div>
                <div class="card-subtitle"><?= !empty($domainhosts) ? htmlspecialchars("https://{$domainhosts}/app/") : '/app/' ?></div>
            </div>
            <span class="tag <?= $maIsOn ? 'tag-ok' : 'tag-plain' ?>">
                <?= $maIsOn ? htmlspecialchars($textbotlang['panel']['rrTagOn'] ?? 'فعال') : htmlspecialchars($textbotlang['panel']['rrTagOff'] ?? 'خاموش') ?>
            </span>
        </div>
        <?php if (!$maInstalled): ?>
            <div class="card-body">
                <div class="notice notice-warn"><?= htmlspecialchars($kbL['miniAppNotInstalledAlert'] ?? 'Mini App is not installed.') ?></div>
            </div>
        <?php endif; ?>
        <form method="POST" class="card-body" style="display:flex;flex-direction:column;gap:14px;max-width:540px">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_miniapp">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.88rem;font-weight:600">
                <input type="checkbox" name="miniapp_enabled" value="1"<?= $maIsOn ? ' checked' : '' ?><?= !$maInstalled ? ' disabled' : '' ?>>
                <?= htmlspecialchars($textbotlang['panel']['miniAppStatusLabel'] ?? 'فعال‌سازی مینی‌اپ و دکمه منوی تلگرام') ?>
            </label>
            <div class="field" style="margin:0">
                <label><?= htmlspecialchars($textbotlang['panel']['miniAppThemeLabel'] ?? 'تم رنگی مینی‌اپ') ?></label>
                <select name="miniapp_theme" class="select">
                    <?php foreach ($maThemes as $tk => $tl): ?>
                        <option value="<?= htmlspecialchars($tk) ?>"<?= $maCurTheme === $tk ? ' selected' : '' ?>><?= htmlspecialchars($tl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field" style="margin:0">
                <label><?= htmlspecialchars($textbotlang['panel']['miniAppBrandNameLabel'] ?? 'نام نمایشی بالای مینی‌اپ (حداکثر ۴۰ کاراکتر)') ?></label>
                <input type="text" name="miniapp_bot_name" class="input" maxlength="40" value="<?= htmlspecialchars($maBrandName) ?>" placeholder="Ciro">
            </div>
            <div>
                <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars($textbotlang['panel']['miniAppSaveBtn'] ?? 'ذخیره تنظیمات مینی‌اپ') ?></button>
            </div>
        </form>
    </div>

<?php elseif ($tab === 'security'): ?>

    <div class="two-col">
        <div class="card fade-up">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsChangePasswordBtn'] ?></div>
                    <div class="card-subtitle"><?= $textbotlang['panel']['settingsSystemSection'] ?></div>
                </div>
            </div>
            <form method="POST" class="card-body">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="change_password">
                <div style="display:flex;flex-direction:column;gap:14px">
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsSaveBtn'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="current_password" id="pw1" class="input" required
                                autocomplete="current-password" style="padding-left:40px">
                            <button type="button" onclick="togglePw('pw1', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsCurrentPasswordPlaceholder'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="new_password" id="pw2" class="input" minlength="6" required
                                autocomplete="new-password" style="padding-left:40px" oninput="checkPwStr(this.value)">
                            <button type="button" onclick="togglePw('pw2', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                        <div style="height:4px;background:var(--sf3);border-radius:99px;margin-top:5px">
                            <div id="pwBar"
                                style="height:100%;width:0;border-radius:99px;transition:all .3s;background:var(--no)">
                            </div>
                        </div>
                        <span id="pwHint" class="field-hint"><?= $textbotlang['panel']['settingsNewPasswordPlaceholder'] ?></span>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsConfirmPasswordPlaceholder'] ?></label>
                        <input type="password" name="confirm_password" class="input" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= $textbotlang['panel']['settingsPasswordStrengthLabel'] ?></button>
                </div>
            </form>
        </div>

        <div class="card fade-up d1" style="height:fit-content">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsLogoutBtn'] ?></div>
                </div>
                <a href="logout.php" class="btn btn-no btn-sm"><?= icon('logout', 13) ?> <?= $textbotlang['panel']['settingsSystemInfoTitle'] ?></a>
            </div>
            <div class="kv-list">
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsThemePreviewLabel'] ?></span>
                    <span class="kv-val"><?= htmlspecialchars($_SESSION['admin_user']) ?></span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsApplyThemeBtn'] ?></span>
                    <span class="kv-val">
                        <?= isset($_SESSION['login_time']) ? date('Y/m/d H:i:s', $_SESSION['login_time']) : '—' ?>
                    </span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsSidebarToggleLabel'] ?></span>
                    <span class="kv-val cm"><?= htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? '—') ?></span>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'system'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsAboutPanelLabel'] ?></div>
            </div>
        </div>
        <div class="kv-list">
            <?php
            $dbVer = '—';
            try {
                $dbVer = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            } catch (Exception $e) {
            }
            $sysInfo = [
                [$textbotlang['panel']['settingsPanelVersion'], 1.0],
                ['PHP', phpversion()],
                ['MySQL', $dbVer],
                [$textbotlang['panel']['settingsWebServer'], $_SERVER['SERVER_SOFTWARE'] ?? '—'],
                [$textbotlang['panel']['settingsCurrentAdmin'], $_SESSION['admin_user']],
                [$textbotlang['panel']['settingsServerTime'], date('Y/m/d H:i:s')],
                [$textbotlang['panel']['settingsPhpMemory'], ini_get('memory_limit')],
            ];
            foreach ($sysInfo as [$key, $value]):
                ?>
                <div class="kv">
                    <span class="kv-key"><?= $key ?></span>
                    <span class="kv-val cm" style="font-size:.78rem"><?= htmlspecialchars($value) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

<?php endif; ?>

<script src="js/settings.js"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
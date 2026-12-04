<?php
/**
 * Shared application header and primary navigation.
 *
 * Expected variables:
 * - $shellTitle: page title
 * - $shellIcon: Font Awesome icon class without the fa- prefix
 * - $shellActive: dashboard, toner, dealer, or alerts
 * - $shellPreferences: current user preferences
 * Optional:
 * - $shellRefreshId: render a refresh button with this DOM id
 */
$shellTitle = $shellTitle ?? APP_NAME;
$shellIcon = $shellIcon ?? 'print';
$shellActive = $shellActive ?? '';
$shellPreferences = $shellPreferences ?? [];
$shellRefreshId = $shellRefreshId ?? null;
$shellDealerCode = trim((string)($shellPreferences['dealerCode'] ?? DEFAULT_DEALER_CODE));
$shellNavigation = [
    'dashboard' => ['index.php', 'gauge-high', 'Dashboard'],
    'toner' => ['toner-alerts.php', 'print', 'Toner Alerts'],
    'dealer' => ['dealer.php', 'chart-line', 'Dealer Dashboard'],
    'alerts' => ['command-center.php', 'shield-halved', 'Alerts'],
];
?>
<header class="mpsm-shell-header" data-active-dealer="<?= htmlspecialchars($shellDealerCode, ENT_QUOTES, 'UTF-8') ?>">
    <div class="mpsm-shell-container mpsm-shell-header__inner">
        <a class="mpsm-shell-brand" href="index.php" aria-label="MPSM Dashboard home">
            <span class="mpsm-shell-brand__icon"><i class="fas fa-print" aria-hidden="true"></i></span>
            <span class="mpsm-shell-brand__name">MPSM</span>
        </a>
        <div class="mpsm-shell-page-title">
            <i class="fas fa-<?= htmlspecialchars($shellIcon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
            <span><?= htmlspecialchars($shellTitle, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="mpsm-shell-actions">
            <span class="mpsm-shell-dealer" title="Active dealership">
                <i class="fas fa-building" aria-hidden="true"></i>
                <span><?= htmlspecialchars($shellDealerCode, ENT_QUOTES, 'UTF-8') ?></span>
            </span>
            <?php if ($shellRefreshId): ?>
                <button id="<?= htmlspecialchars($shellRefreshId, ENT_QUOTES, 'UTF-8') ?>" class="mpsm-shell-icon-button" type="button" title="Refresh" aria-label="Refresh">
                    <i class="fas fa-rotate" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
            <button id="mpsm-shell-theme-toggle" class="mpsm-shell-icon-button" type="button" title="Toggle theme" aria-label="Toggle theme">
                <i class="fas fa-moon" aria-hidden="true"></i>
            </button>
            <button id="mpsm-shell-logout" class="mpsm-shell-icon-button" type="button" title="Logout" aria-label="Logout">
                <i class="fas fa-sign-out-alt" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</header>
<nav class="mpsm-shell-menu" aria-label="Primary navigation">
    <div class="mpsm-shell-container mpsm-shell-menu__inner">
        <?php foreach ($shellNavigation as $key => [$href, $icon, $label]): ?>
            <a class="mpsm-shell-menu__link<?= $shellActive === $key ? ' is-active' : '' ?>"
               href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"
               aria-label="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>"
               <?= $shellActive === $key ? 'aria-current="page"' : '' ?>>
                <i class="fas fa-<?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                <span class="mpsm-shell-menu__label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ($key === 'alerts'): ?>
                    <span id="notification-badge" class="notification-badge" style="display:none;">0</span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>
</nav>

<?php
/*
CHANGELOG
2026-12-02 Codex
- Added the shared application header, active-dealer indicator, actions, and primary navigation used by all user-facing pages.
- Preserved the dashboard notification badge inside the shared Alerts navigation item.
- Exposed the rendered dealer for dealer-specific browser state.
2026-12-03 Codex
- Named navigation links when their visible labels are hidden on small screens.
*/
?>

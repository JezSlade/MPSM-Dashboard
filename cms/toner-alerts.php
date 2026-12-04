<?php
/**
 * Toner Alerts - all toner supply alerts for a selectable dealer + customer
 * Following Engineering Standards Rule 5: Flat File Structure
 */
require 'config.php';
require 'functions.php';

$layout = match ($_GET['view'] ?? '') {
    'mobile' => 'mobile',
    'desktop' => 'desktop',
    default => 'auto',
};
$returnTo = 'toner-alerts.php' . ($layout === 'auto' ? '' : '?view=' . $layout);
$signInUrl = 'login.html?' . http_build_query(['returnTo' => $returnTo]);
header('Cache-Control: no-store');
if (!isLoggedIn()) {
    header('Location: ' . $signInUrl);
    exit;
}
requireAuth();
trackVisit('/toner-alerts');

$userId = $_SESSION['user_id'];
$preferences = getUserPreferences($userId);
$theme = htmlspecialchars($preferences['theme'] ?? 'light', ENT_QUOTES, 'UTF-8');
$styleVersion = substr(hash_file('sha256', __DIR__ . '/assets/toner-alerts.css'), 0, 12);
$scriptVersion = substr(hash_file('sha256', __DIR__ . '/assets/toner-alerts.js'), 0, 12);
$sharedVersion = substr(hash_file('sha256', __DIR__ . '/assets/shared.js'), 0, 12);
$historyVersion = substr(hash_file('sha256', __DIR__ . '/assets/toner-history.js'), 0, 12);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= $theme ?>" data-toner-theme="<?= $theme ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#121924">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="MPSM">
    <title><?= APP_NAME ?> - Toner Alerts</title>
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/toner-alerts.css?v=<?= $styleVersion ?>">
    <link rel="stylesheet" href="assets/site-shell.css?v=<?= filemtime(__DIR__ . '/assets/site-shell.css') ?>">
</head>
<body class="toner-alerts ta-layout-<?= $layout ?>"
      data-theme="<?= $theme ?>"
      data-toner-history-url="assets/toner-history.js?v=<?= $historyVersion ?>"
      data-dealer-code="<?= htmlspecialchars($preferences['dealerCode'] ?? DEFAULT_DEALER_CODE) ?>"
      data-customer-code="<?= htmlspecialchars($preferences['customerCode'] ?? '') ?>">
    <?php
    $shellTitle = 'Toner Alerts';
    $shellIcon = 'print';
    $shellActive = 'toner';
    $shellPreferences = $preferences;
    require __DIR__ . '/partials/site-shell.php';
    ?>

    <div class="ta-filters">
        <div class="ta-layout-links" aria-label="Toner Alerts layout">
            <a class="ta-mobile-link" href="toner-alerts.php?view=mobile"><i class="fas fa-mobile-screen" aria-hidden="true"></i> Mobile view</a>
            <a class="ta-desktop-link" href="toner-alerts.php?view=desktop"><i class="fas fa-desktop" aria-hidden="true"></i> Desktop view</a>
        </div>
        <div>
            <label for="ta-dealer">Dealership</label>
            <select id="ta-dealer"><option value="">Loading dealers...</option></select>
        </div>
        <div>
            <label for="ta-customer">Customer</label>
            <select id="ta-customer"><option value="">All Customers</option></select>
        </div>
        <div>
            <label for="ta-sort">Sort</label>
            <select id="ta-sort">
                <option value="daysOpen:desc">Days Open - oldest first</option>
                <option value="daysOpen:asc">Days Open - newest first</option>
                <option value="toner:asc">Toner - lowest first</option>
                <option value="toner:desc">Toner - highest first</option>
                <option value="model:asc">Device Model - A to Z</option>
                <option value="model:desc">Device Model - Z to A</option>
                <option value="equipmentId:asc">Equipment ID - A to Z</option>
                <option value="equipmentId:desc">Equipment ID - Z to A</option>
                <option value="serial:asc">Serial Number - A to Z</option>
                <option value="serial:desc">Serial Number - Z to A</option>
                <option value="location:asc">Location - A to Z</option>
                <option value="location:desc">Location - Z to A</option>
            </select>
        </div>
        <button id="ta-refresh"><i class="fas fa-sync-alt"></i> Refresh</button>
        <button id="ta-search" type="button"><i class="fas fa-search"></i> Search</button>
    </div>

    <div class="ta-summary" id="ta-summary" role="status"></div>

    <section id="ta-sign-in" class="ta-sign-in" hidden>
        <p role="status">Your dashboard session ended. Sign in again to reload toner alerts.</p>
        <a href="<?= htmlspecialchars($signInUrl, ENT_QUOTES) ?>">Sign in again</a>
    </section>

    <div class="ta-table-wrap">
        <table class="ta-table" role="table" aria-label="Toner alerts by device">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">Toner Alerts</th>
                    <th scope="col" role="columnheader">Device Model</th>
                    <th scope="col" role="columnheader">Systel Equip ID</th>
                    <th scope="col" role="columnheader">Serial Number</th>
                    <th scope="col" role="columnheader">Location</th>
                    <th scope="col" role="columnheader">Days Open</th>
                </tr>
            </thead>
            <tbody id="ta-rows" role="rowgroup">
                <tr><td colspan="6" class="ta-loading">Select a dealership to load toner alerts...</td></tr>
            </tbody>
        </table>
    </div>

    <div class="ta-pagination">
        <button id="ta-prev" disabled>&larr; Prev</button>
        <span id="ta-page-label"></span>
        <button id="ta-next" disabled>Next &rarr;</button>
    </div>

    <dialog id="ta-device-dialog" class="ta-modal" aria-labelledby="ta-modal-title">
        <button id="ta-modal-close" type="button" class="ta-modal-close" aria-label="Close device details" autofocus>
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
        <div id="ta-modal-body"></div>
    </dialog>

    <script src="assets/shared.js?v=<?= $sharedVersion ?>"></script>
    <script src="assets/toner-alerts.js?v=<?= $scriptVersion ?>"></script>
    <script src="assets/site-shell.js?v=<?= filemtime(__DIR__ . '/assets/site-shell.js') ?>"></script>
</body>
</html>

<?php
/*
CHANGELOG
2026-11-25 Codex
- Renamed the toner-alert age column from Occurrences to Days Open.
2026-11-27 Codex
- Link mobile and desktop layouts and use a native device details dialog.
- Version Toner Alerts assets so returning browsers load the JavaScript and CSS that match the page.
2026-11-28 Codex
- Preserve the selected Toner Alerts layout through sign-in and show a recovery link on session expiry.
- Version the on-demand toner history module alongside the page assets.
- Restore the Toner Alerts theme before displaying the page and offer a theme switch in both layouts.
2026-11-29 Codex
- Added PWA manifest, theme, and Apple home-screen icon metadata.
2026-11-30 Codex
- Added compact sorting and device-search controls that work in both page layouts.
2026-12-02 Codex
- Replaced the Toner-specific header and browser-only theme state with the shared application shell and account theme.
*/
?>

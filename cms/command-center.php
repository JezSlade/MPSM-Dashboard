<?php
require 'config.php';
require 'functions.php';

requireAuth();
trackVisit('/command-center');
$userId = $_SESSION['user_id'] ?? null;
$preferences = getUserPreferences($userId);
$theme = htmlspecialchars($preferences['theme'] ?? 'light', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= $theme ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alerts - MPSM Dashboard</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet" href="assets/site-shell.css?v=<?= filemtime(__DIR__ . '/assets/site-shell.css') ?>">
</head>
<body data-theme="<?= $theme ?>" data-alert-center-standalone="1">
    <?php
    $shellTitle = 'Alerts';
    $shellIcon = 'shield-halved';
    $shellActive = 'alerts';
    $shellPreferences = $preferences;
    $shellRefreshId = 'refresh-btn';
    require __DIR__ . '/partials/site-shell.php';
    ?>

    <main>
        <?php require __DIR__ . '/partials/alert-center.php'; ?>
    </main>
    <div id="toast-container"></div>
    <?php require __DIR__ . '/partials/device-modal.php'; ?>

    <script src="assets/shared.js?v=<?= filemtime(__DIR__ . '/assets/shared.js') ?>"></script>
    <script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>"></script>
    <script src="assets/command-center.js?v=<?= filemtime(__DIR__ . '/assets/command-center.js') ?>"></script>
    <script src="assets/site-shell.js?v=<?= filemtime(__DIR__ . '/assets/site-shell.js') ?>"></script>
</body>
</html>
<!--
CHANGELOG
2025-11-26 Codex
- Added searchable datalist suggestions for Alert/Device/Customer patterns in rule modal.
- No layout change to markup structure; relies on new modal CSS for proper sizing and scrolling.
2025-11-28 Codex
- Added Alert Labels CRUD: Create Label button, definition modal, Edit/Delete action buttons
- Removed "Manage in full" link (functionality now integrated into Command Center)
- Fixed Tools tab: Removed iframes, replaced with tool cards linking to standalone tools
- Tool cards now open device-lifecycle.php and payload-debugger.php in new tabs
2026-12-02 Codex
- Replaced the standalone header with the shared application shell and navigation.
2026-12-03 Codex
- Made this the shared Alerts destination and retained its in-page device drilldown.
-->

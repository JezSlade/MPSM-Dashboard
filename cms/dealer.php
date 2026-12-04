<?php
/**
 * Dealer Dashboard - Dealer-Level Intelligence View
 * Presents aggregate metrics across all customers for dealer decision-making
 * Following Engineering Standards Rule 5: Flat File Structure
 */

require 'config.php';
require 'functions.php';

requireAuth();
trackVisit('/dealer');

// Get user preferences
$userId = $_SESSION['user_id'];
$preferences = getUserPreferences($userId);
$selectedDealer = getSelectedDealer($userId);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($preferences['theme'] ?? 'light') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= APP_NAME ?> - Dealer Dashboard</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css">
    <link rel="stylesheet" href="assets/dealer.css">
    <link rel="stylesheet" href="assets/site-shell.css?v=<?= filemtime(__DIR__ . '/assets/site-shell.css') ?>">
</head>
<body data-theme="<?= htmlspecialchars($preferences['theme'] ?? 'light') ?>">
    <?php
    $shellTitle = 'Dealer Dashboard';
    $shellIcon = 'chart-line';
    $shellActive = 'dealer';
    $shellPreferences = $preferences;
    $shellRefreshId = 'refresh-btn';
    require __DIR__ . '/partials/site-shell.php';
    ?>

    <!-- Main Content -->
    <main class="container">
        <section class="section">
            <div class="section-header">
                <h2><i class="fas fa-chart-column"></i> Dealer Insights</h2>
            </div>
            <div id="sales-insights">
                <div class="loading">Loading dealer insights...</div>
            </div>
        </section>

        <!-- Dealer Scorecard -->
        <section class="section">
            <div class="section-header">
                <h2><i class="fas fa-tachometer-alt"></i> Dealer Scorecard</h2>
                <div class="section-actions">
                    <button class="btn-refresh" onclick="loadDealerDashboard(true)">
                        <i class="fas fa-sync-alt"></i> Force Refresh
                    </button>
                </div>
            </div>
            <div id="dealer-scorecard" class="dealer-scorecard">
                <div class="loading">Loading metrics...</div>
            </div>
        </section>

        <!-- Dealer Triage Workspace -->
        <section class="section">
            <div class="section-header">
                <h2><i class="fas fa-triangle-exclamation"></i> Operational Triage</h2>
            </div>
            <div class="triage-stack">
                <div class="triage-block triage-signals">
                    <h3><i class="fas fa-bolt"></i> Incident Signals</h3>
                    <div id="incident-panels">
                        <div class="loading">Loading incident signals...</div>
                    </div>
                </div>

                <div class="triage-block triage-portfolio">
                    <div class="section-header section-header-inline">
                        <h3><i class="fas fa-building"></i> Customer Portfolio</h3>
                        <div class="section-actions">
                            <input type="search" id="portfolio-search" placeholder="Search customers..." autocomplete="off">
                            <select id="portfolio-filter">
                                <option value="all">All Customers</option>
                                <option value="critical">Critical Health (&lt;70%)</option>
                                <option value="attention">Needs Attention (70-90%)</option>
                                <option value="healthy">Healthy (90%+)</option>
                            </select>
                        </div>
                    </div>
                    <div id="portfolio-table-container">
                        <div class="loading">Loading portfolio...</div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Footer -->
        <footer style="text-align: center; padding: 2rem 0; color: var(--text-secondary); font-size: 0.875rem;">
            <p><?= APP_NAME ?> Dealer Dashboard &copy; <?= date('Y') ?></p>
            <p style="margin-top: 0.5rem;">
                Dealer: <strong><?= htmlspecialchars($selectedDealer['dealerCode']) ?></strong> |
                User: <strong><?= htmlspecialchars($_SESSION['username'] ?? 'Unknown') ?></strong>
            </p>
        </footer>
    </main>

    <!-- Toast Container -->
    <div id="toast-container" style="position: fixed; top: 20px; right: 20px; z-index: 9999;"></div>

    <!-- Scripts -->
    <script src="assets/shared.js"></script>
    <script src="assets/dealer.js?v=<?= filemtime(__DIR__ . '/assets/dealer.js') ?>"></script>
    <script src="assets/site-shell.js?v=<?= filemtime(__DIR__ . '/assets/site-shell.js') ?>"></script>
</body>
</html>

<?php
/*
CHANGELOG
2025-12-02 Claude
- Initial implementation: Dealer dashboard for dealer-level intelligence
- Three main sections: Dealer Scorecard (12 metrics), Data Quality Dashboard (4 metrics), Customer Portfolio (table)
- Reuses existing authentication, theme system, and UI patterns from index.php
- Integrates with dealer.js for data fetching and rendering
- Provides drill-down to customer view via portfolio table
2025-12-06 Codex
- Rebranded page strings, assets, IDs, and tracking path from Executive to Dealer throughout the dashboard shell.
2026-12-02 Codex
- Replaced the standalone header with the shared application shell and navigation.
- Rendered the footer from the authorized selected dealer instead of the default constant.
- Versioned the dealer script so browsers receive the scoped usage error handling.
*/
?>

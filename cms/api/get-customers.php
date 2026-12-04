<?php
/**
 * Get Customers API
 * Proxies Customer/GetCustomers for a given dealer. Uses the current user's
 * personal MPS Monitor login when saved, so switched dealers resolve.
 */
require '../config.php';
require '../functions.php';

requireAuth();

try {
    $customers = getSelectedDealerCustomers(null, ($_GET['refresh'] ?? '') === '1');

    jsonSuccess([
        'customers' => $customers,
        'total' => count($customers)
    ]);
} catch (Exception $e) {
    jsonError('Failed to fetch customers: ' . $e->getMessage());
}

/*
CHANGELOG
2026-10-21 Claude
- Switched to shared queryMpsApi() helper so a saved personal MPS Monitor login
  is used for dealers the shared service account cannot access (dealer switcher).
2026-12-02 Codex
- Reused the selected-dealer customer scope for the dropdown and alert filters.
2026-12-03 Codex
- Let an explicit roster retry bypass the session and vendor proxy caches.
*/

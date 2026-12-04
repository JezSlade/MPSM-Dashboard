<?php
/**
 * Remove Dealer Profile API
 */
require '../config.php';
require '../functions.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$userId = $_SESSION['user_id'];
$data = json_decode(file_get_contents('php://input'), true) ?: [];
$dealerCode = trim($data['dealerCode'] ?? '');

if (!$dealerCode) {
    jsonError('dealerCode is required', 400);
}

try {
    $prefs = getUserPreferences($userId);
    $profiles = array_values(array_filter(
        $prefs['dealerProfiles'] ?? [],
        fn($p) => ($p['dealerCode'] ?? null) !== $dealerCode
    ));
    $updates = ['dealerProfiles' => $profiles];
    if (($prefs['dealerCode'] ?? DEFAULT_DEALER_CODE) === $dealerCode) {
        $updates += [
            'dealerCode' => DEFAULT_DEALER_CODE,
            'dealerId' => DEFAULT_DEALER_ID,
            'customerCode' => DEFAULT_CUSTOMER_CODE,
            'customerId' => DEFAULT_CUSTOMER_ID,
            'customerName' => DEFAULT_CUSTOMER_NAME
        ];
    }
    saveUserPreferences($userId, $updates);
    jsonSuccess(['removed' => $dealerCode]);
} catch (Exception $e) {
    jsonError('Failed to remove dealer: ' . $e->getMessage());
}

/*
CHANGELOG
2026-12-02 Codex
- Reset the active context to the default dealer when its saved dealer profile is removed.
*/

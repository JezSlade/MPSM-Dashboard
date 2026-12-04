<?php
/**
 * Aggregate device details from multiple MPS Monitor endpoints.
 */

require '../config.php';
require '../functions.php';

requireAuth();

$deviceId = isset($_GET['deviceId']) ? trim((string) $_GET['deviceId']) : '';
$dealer = getSelectedDealer((int)$_SESSION['user_id']);
$preferences = getUserPreferences((int)$_SESSION['user_id']);
$dealerId = $dealer['dealerId'];
$customerCode = isset($_GET['customerCode']) && $_GET['customerCode'] !== ''
    ? trim((string) $_GET['customerCode'])
    : trim((string)($preferences['customerCode'] ?? ''));
try {
    if ($customerCode !== '') {
        requireSelectedDealerCustomer($customerCode);
    }
} catch (InvalidArgumentException $error) {
    jsonError($error->getMessage(), 403);
} catch (Throwable $error) {
    jsonError('Selected dealer customer scope unavailable.', 502);
}

if ($deviceId === '') {
    jsonError('Device ID is required', 400);
}

/**
 * Call the mps-api proxy for a given action.
 *
 * @param string $action
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function callBackendAction(string $action, array $params = []): array
{
    return queryMpsApi($action, $params, (int)$_SESSION['user_id']);
}

$actions = [
    'Device/GetDeviceAdditionalInfos',
    'Device/GetDeviceGapInfos',
    'Device/GetSuppliesDetails',
    'Device/GetSuppliesDetailsSummary',
    'Device/GetLfpCounters',
    'SdsDevice/GetCounters',
    'SdsDevice/GetSupplyDetails'
];

$results = [];

foreach ($actions as $action) {
    try {
        $response = callBackendAction($action, ['id' => $deviceId]);
        $results[] = [
            'action' => $action,
            'success' => true,
            'data' => $response['data'] ?? null,
            'meta' => $response['meta'] ?? null
        ];
    } catch (Exception $e) {
        $results[] = [
            'action' => $action,
            'success' => false,
            'error' => $e->getMessage()
        ];
    }
}

jsonSuccess([
    'deviceId' => $deviceId,
    'dealerId' => $dealerId,
    'customerCode' => $customerCode,
    'results' => $results
]);

/*
CHANGELOG
2026-12-02 Codex
- Routed device drilldown requests through the selected dealer's authorized credential profile.
*/

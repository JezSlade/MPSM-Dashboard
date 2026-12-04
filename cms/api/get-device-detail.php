<?php
/**
 * Get Device Detail API
 * Live device drill-down for the toner alerts page. Deliberately not the
 * cache-backed get-device-deep-dive.php - that cache only covers the
 * default dealer's devices, and this needs to work for any dealer the
 * user has added a credential profile for.
 */
require '../config.php';
require '../functions.php';
require_once 'toner-catalog.php';
require_once 'supply-alert-filters.php';

requireAuth();

$deviceId = $_GET['deviceId'] ?? '';
$dealerCode = $_GET['dealerCode'] ?? DEFAULT_DEALER_CODE;
$ageOnly = filter_var($_GET['ageOnly'] ?? false, FILTER_VALIDATE_BOOLEAN);
$historyOnly = filter_var($_GET['historyOnly'] ?? false, FILTER_VALIDATE_BOOLEAN);
$fallbackBrand = is_string($_GET['brand'] ?? null) ? trim($_GET['brand']) : '';
$fallbackModel = is_string($_GET['model'] ?? null) ? trim($_GET['model']) : '';
$fallbackBrand = substr($fallbackBrand, 0, 100);
$fallbackModel = substr($fallbackModel, 0, 200);

if (!$deviceId) {
    jsonError('deviceId is required', 400);
}

try {
    if ($historyOnly) {
        $history = [];
        $sourceTotal = 0;
        for ($page = 1; $page <= 10; $page++) {
            $response = queryMpsApi('Device/MaintenanceAlerts/List', [
                'idInstalledProduct' => $deviceId,
                'filterByOpened' => true,
                'filterByClosed' => true,
                'pageNumber' => $page,
                'pageRows' => 100,
                'sortColumn' => 'Opened',
                'sortOrder' => 'Desc',
            ], $_SESSION['user_id'], $dealerCode);
            $rows = supplyAlertResponseRows($response);
            $raw = $response['data'] ?? [];
            $sourceTotal = max($sourceTotal, (int)($response['meta']['total_rows'] ?? $raw['TotalRows'] ?? count($rows)));
            foreach ($rows as $row) {
                if (is_array($row) && isClosedNonTonerAlert($row)) {
                    $history[] = [
                        'Code' => $row['Code'] ?? null,
                        'Description' => $row['Description'] ?? null,
                        'Opened' => $row['Opened'] ?? null,
                        'Closed' => $row['Closed'] ?? null,
                    ];
                }
            }
            if (!$rows || count($rows) < 100 || ($page * 100) >= $sourceTotal) {
                break;
            }
        }
        usort($history, static fn(array $a, array $b): int =>
            (strtotime($b['Opened'] ?? '') ?: 0) <=> (strtotime($a['Opened'] ?? '') ?: 0));
        jsonSuccess([
            'alerts' => $history,
            'total' => count($history),
            'truncated' => $sourceTotal > 1000,
        ]);
        return;
    }

    $data = queryMpsApi('Device/Get', ['Id' => $deviceId], $_SESSION['user_id'], $dealerCode);
    $device = $data['data'] ?? null;
    $maintenance = is_array($device['MaintenanceAlerts'] ?? null) ? $device['MaintenanceAlerts'] : [];
    $openedDates = tonerMaintenanceOpenedDates($maintenance);
    $oldestOpenedDate = oldestTonerAlertOpenedDate(array_values($openedDates));

    if ($ageOnly) {
        jsonSuccess([
            'tonerAlertOpenedDates' => (object)$openedDates,
            'oldestTonerAlertOpenedDate' => $oldestOpenedDate,
        ]);
        return;
    }

    $product = is_array($device['Product'] ?? null) ? $device['Product'] : [];
    $brand = $device['ProductBrand'] ?? $device['Brand'] ?? $product['Brand'] ?? $fallbackBrand;
    $model = $device['ProductModel'] ?? $device['Model'] ?? $product['Model'] ?? $fallbackModel;
    $tonerLookup = resolveTonerPartNumbers((string)$brand, (string)$model);

    jsonSuccess([
        'device' => $device,
        'tonerAlertOpenedDates' => (object)$openedDates,
        'oldestTonerAlertOpenedDate' => $oldestOpenedDate,
        'tonerPartNumbers' => $tonerLookup['colors'],
        'tonerCatalogMatch' => [
            'matched' => $tonerLookup['matched'],
            'brand' => $tonerLookup['brand'],
            'model' => $tonerLookup['model'],
            'matchedAliases' => $tonerLookup['matchedAliases'],
        ],
    ]);
} catch (Exception $e) {
    jsonError('Failed to fetch device: ' . $e->getMessage());
}

/*
CHANGELOG
2026-11-25 Codex
- Enriched toner-alert device details with exact OEM part-number matches.
- Added alert brand/model fallbacks while preserving the existing device payload.
2026-11-28 Codex
- Return verified opening dates for color-matched active toner alerts in the device response.
2026-11-29 Codex
- Add a lightweight age-only response with the oldest verified active toner opening.
2026-11-30 Codex
- Add an on-demand paginated history response for closed non-toner-level maintenance alerts.
*/

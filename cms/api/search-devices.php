<?php
/**
 * Search Devices API
 * Fast-paths through the MySQL cache (mpsm_cache_devices) and only falls back to the upstream API if nothing is found.
 * Uses indexed fields (serial_number, customer_code) plus key JSON attributes for partial matching.
 */

require '../config.php';
require '../functions.php';

requireAuth();

set_time_limit(30);
ini_set('max_execution_time', '30');

$query = trim((string)($_GET['query'] ?? ''));
$dealer = getSelectedDealer((int)$_SESSION['user_id']);
$dealerCode = $dealer['dealerCode'];
$dealerId = $dealer['dealerId'];
$customerCode = trim((string)($_GET['customerCode'] ?? ''));
$query = substr($query, 0, 150);

if (empty($query) || strlen($query) < 2) {
    jsonSuccess([
        'devices' => [],
        'total' => 0,
        'query' => $query,
        'message' => 'Query too short (minimum 2 characters)'
    ]);
    exit;
}

function searchCache(PDO $pdo, string $query, string $customerCode = '', int $limit = 25): array
{
    $prefix = DB_PREFIX;
    $like = '%' . $query . '%';
    $customerFilter = $customerCode === '' ? '' : 'AND customer_code = :customerCode';

    $sql = "
        SELECT
            device_data,
            is_uninstalled
        FROM {$prefix}cache_devices
        CROSS JOIN (SELECT :like AS pattern, :exact AS exact_serial) AS search_term
        WHERE (serial_number LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.EquipmentId')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.EquipmentID')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.DeviceEquipmentId')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.DeviceEquipmentID')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.AssetNumber')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.ExternalIdentifier')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.Product.Model')) LIKE search_term.pattern
           OR JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.IpAddress')) LIKE search_term.pattern)
        {$customerFilter}
        ORDER BY CASE WHEN UPPER(serial_number) = UPPER(search_term.exact_serial) THEN 0 ELSE 1 END, serial_number
        LIMIT :limit
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':like', $like, PDO::PARAM_STR);
    $stmt->bindValue(':exact', $query, PDO::PARAM_STR);
    if ($customerCode !== '') {
        $stmt->bindValue(':customerCode', $customerCode, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $devices = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $decoded = json_decode($row['device_data'] ?? '', true);
        if (is_array($decoded)) {
            // Ensure uninstalled flag is present for UI badges
            if (!isset($decoded['IsUninstalled'])) {
                $decoded['IsUninstalled'] = (bool)($row['is_uninstalled'] ?? false);
            }
            $devices[] = $decoded;
        }
    }

    return $devices;
}

function searchUpstream(string $query, string $dealerCode, string $dealerId, string $customerCode): array
{
    $startTime = microtime(true);
    $params = [
        'FilterDealerCodes' => [$dealerCode],
        'SerialNumber' => $query,
        'PageNumber' => 1,
        'PageRows' => 25,
        'SortColumn' => 'SerialNumber',
        'SortOrder' => 'Asc',
    ];
    if ($dealerId !== '') {
        $params['FilterDealerId'] = $dealerId;
    }
    if ($customerCode !== '') {
        $params['FilterCustomerCodes'] = [$customerCode];
    }
    $response = queryMpsApi('Device/List', $params, $_SESSION['user_id'], $dealerCode);
    $responseTime = round((microtime(true) - $startTime) * 1000);
    $raw = $response['data'] ?? [];
    if (isset($raw['Items']) && is_array($raw['Items'])) {
        $devices = $raw['Items'];
    } elseif (isset($raw['Result']) && is_array($raw['Result'])) {
        $devices = $raw['Result'];
    } elseif (is_array($raw)) {
        $devices = $raw;
    } else {
        $devices = [];
    }
    usort($devices, static function (array $a, array $b) use ($query): int {
        $aSerial = (string)($a['SerialNumber'] ?? $a['DeviceSerialNumber'] ?? '');
        $bSerial = (string)($b['SerialNumber'] ?? $b['DeviceSerialNumber'] ?? '');
        return (int)(strcasecmp($bSerial, $query) === 0) <=> (int)(strcasecmp($aSerial, $query) === 0)
            ?: strnatcasecmp($aSerial, $bSerial);
    });

    return [
        'devices' => $devices,
        'responseTime' => $responseTime
    ];
}

try {
    if ($customerCode !== '') {
        requireSelectedDealerCustomer($customerCode);
    }
    $pdo = getDatabase();
    $started = microtime(true);
    $source = 'cache';
    $devices = [];
    $cacheError = null;

    try {
        if (selectedDealerOwnsDatabaseCache($pdo)) {
            $devices = searchCache($pdo, $query, $customerCode);
        }
    } catch (Throwable $cacheEx) {
        $cacheError = $cacheEx;
        error_log("[search-devices] Cache search failed: " . $cacheEx->getMessage());
    }

    $responseTime = round((microtime(true) - $started) * 1000);

    // Fallback to upstream API if cache misses or cache unavailable
    if (count($devices) === 0) {
        try {
            $upstream = searchUpstream($query, $dealerCode, $dealerId, $customerCode);
            $devices = $upstream['devices'] ?? [];
            $responseTime = $upstream['responseTime'] ?? $responseTime;
            $source = $cacheError ? 'api_fallback_no_cache' : 'api';
        } catch (Exception $apiEx) {
            // Graceful degradation: return empty set instead of hard failure
            error_log("[search-devices] Upstream fallback failed for '{$query}': " . $apiEx->getMessage());
            $source = $cacheError ? 'cache_unavailable_api_failed' : 'api_failed';
            jsonSuccess([
                'devices' => [],
                'total' => 0,
                'query' => $query,
                'responseTime' => $responseTime,
                'source' => $source,
                'warning' => 'Upstream search unavailable; showing cached results only'
            ]);
            return;
        }
    }

    jsonSuccess([
        'devices' => $devices,
        'total' => count($devices),
        'query' => $query,
        'responseTime' => $responseTime,
        'source' => $source
    ]);

} catch (Exception $e) {
    jsonError("Search failed: " . $e->getMessage());
}

/*
CHANGELOG
2025-11-28 Codex
- Reworked search to read from the local cache (mpsm_cache_devices) with JSON field matching and only fall back to the upstream API on cache misses to eliminate multi-minute waits.
2026-11-30 Codex
- Scope device search to the selected dealer/customer, rank exact serial matches first, and use saved dealer credentials for live fallback.
- Include the selected dealer ID required by Device/List for non-default dealer profiles.
- Use Device/List's dedicated serial-number filter instead of its unrelated general text filter.
2026-12-02 Codex
- Derived dealer scope only from the authorized saved selection and skipped a SQL cache owned by another dealer.
*/

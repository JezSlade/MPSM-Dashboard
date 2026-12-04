<?php
/**
 * Dealer Summary API - Hybrid (Cache OR Live API Fallback)
 * If cache empty, fetches live data from MPS API
 */

require '../config.php';
require '../functions.php';

requireAuth();
session_write_close();
define('MPSM_REPORT_DEADLINE', microtime(true) + 12);

$forceRefresh = isset($_GET['force']) && $_GET['force'] === '1';

try {
    $cacheKey = 'dealer-summary-hybrid';
    $cacheTTL = 1800; // 30 minutes

    $pdo = getDatabase();
    $cachedDeviceCount = selectedDealerOwnsDatabaseCache($pdo) ? getCachedDeviceCount($pdo) : 0;

    // Try cache first unless force refresh
    $cachedPayload = null;
    $cachedAgeSeconds = null;
    if (!$forceRefresh) {
        $cached = cacheGet($cacheKey);
        if ($cached !== null) {
            $decoded = is_string($cached) ? json_decode($cached, true) : $cached;
            if (is_array($decoded) && isset($decoded['timestamp'], $decoded['summary'])) {
                $cachedPayload = $decoded;
                $cachedAgeSeconds = time() - (int)$decoded['timestamp'];
            }
        }
    }

    // Return cached snapshot only when it matches current data-source state
    if ($cachedPayload !== null && $cachedAgeSeconds !== null && $cachedAgeSeconds < $cacheTTL) {
        $cachedSource = $cachedPayload['summary']['_dataSource'] ?? null;
        $cachedTotalDevices = $cachedPayload['summary']['totalDevices'] ?? 0;

        if ($cachedDeviceCount > 0 && $cachedSource === 'cache' && $cachedTotalDevices > 0) {
            jsonSuccess([
                'summary' => $cachedPayload['summary'],
                'cached' => true,
                'cache_age_seconds' => $cachedAgeSeconds
            ]);
        }

        if ($cachedDeviceCount === 0 && $cachedSource === 'live_api') {
            jsonSuccess([
                'summary' => $cachedPayload['summary'],
                'cached' => true,
                'cache_age_seconds' => $cachedAgeSeconds
            ]);
        }
    }

    // Build fresh summary preferring cache data when available
    $summary = $cachedDeviceCount > 0
        ? buildCachedMetrics($pdo)
        : buildLiveMetrics();

    // Cache result
    cacheStore($cacheKey, json_encode([
        'timestamp' => time(),
        'summary' => $summary
    ]));

    jsonSuccess([
        'summary' => $summary,
        'cached' => false,
        'cache_age_seconds' => 0
    ]);

} catch (Exception $e) {
    error_log("Dealer Summary Hybrid Error: " . $e->getMessage());
    jsonError("Failed to generate dealer summary: " . $e->getMessage(), $e->getCode() === 503 ? 503 : 500);
}

function buildLiveMetrics() {
    // Fetch directly from MPS API (slow but always works)
    $metrics = initializeMetrics();

    try {
        // Get dealer code
        $dealerCode = getSelectedDealer()['dealerCode'];

        // Fetch customers with required pagination params
        $customers = getSelectedDealerCustomers();

        if ($customers && is_array($customers)) {
            $metrics['totalCustomers'] = count($customers);

            // Process ALL customers for accurate dealer-wide metrics
            // Note: This takes longer but ensures complete accuracy
            $totalDevices = 0;
            $totalOffline = 0;

            $totalAlerts = 0;
            $totalConnectors = 0;
            $totalGhost7d = 0;
            $totalDuplicateIPs = 0;
            $totalPanelErrors = 0;

            foreach ($customers as $customer) {
                $customerCode = $customer['Code'] ?? '';
                if (!$customerCode) continue;

                // Get customer dashboard
                $dashboard = queryMpsApi('CustomerDashboard/Get', [
                    'Code' => $customerCode,
                    'DealerCode' => $dealerCode
                ])['data'] ?? [];
                if ($dashboard && is_array($dashboard)) {
                    $totalDevices += (int)($dashboard['TotalManagedDevices'] ?? 0);
                    $totalConnectors += (int)($dashboard['TotalConnectors'] ?? 0);

                    // Calculate offline and ghost devices from ContactedDevices
                    $contacted = $dashboard['ContactedDevices'] ?? [];
                    $online = 0;
                    $recentContact = 0;  // Today, Yesterday, BeforeYesterday
                    foreach ($contacted as $day) {
                        if ($day['Key'] === 'Today' || $day['Key'] === 'Yesterday') {
                            $online += (int)($day['Value'] ?? 0);
                        }
                        if ($day['Key'] === 'Today' || $day['Key'] === 'Yesterday' || $day['Key'] === 'BeforeYesterday') {
                            $recentContact += (int)($day['Value'] ?? 0);
                        }
                    }
                    $customerDevices = (int)($dashboard['TotalManagedDevices'] ?? 0);
                    $customerOffline = max(0, $customerDevices - $online);
                    $totalOffline += $customerOffline;

                    // Ghost devices: devices that haven't contacted in 3+ days
                    $customerGhost = max(0, $customerDevices - $recentContact);
                    $totalGhost7d += $customerGhost;

                    // Sum supply alerts
                    $supplyAlerts = $dashboard['SupplyAlerts'] ?? [];
                    foreach ($supplyAlerts as $alert) {
                        if ($alert['Key'] === 'ToManage') {
                            $totalAlerts += (int)($alert['Value'] ?? 0);
                        }
                    }

                    // Extract duplicate IPs from Warnings (same as single customer dashboard)
                    $warnings = $dashboard['Warnings'] ?? [];
                    foreach ($warnings as $warning) {
                        if (isset($warning['Key']) && $warning['Key'] === 'IP_Duplicated') {
                            $totalDuplicateIPs++;
                        }
                        if (isset($warning['Key']) && $warning['Key'] === 'PanelErrorCount') {
                            $totalPanelErrors += (int)($warning['Value'] ?? 0);
                        }
                    }
                }
            }

            // Fetch ALL devices to calculate duplicate IPs, ages, uninstalled (MISSION CRITICAL)
            // Note: This is slower but necessary for accurate duplicate IP detection
            // PAGINATION LOOP: Device/List may return limited results per page
            $allDevices = [];
            $pageNumber = 1;
            $pageRows = 100;   // Vendor hard-limits to 100 per page
            $maxPages = 600;   // Safety limit (~60,000 devices at 100/page)
            $ipCounts = [];

            do {
                $pageDevices = extractDevicesFromResponse(queryMpsApi('Device/List', [
                    'DealerCode' => $dealerCode,
                    'FilterDealerCodes' => [$dealerCode],
                    'FilterDealerId' => getSelectedDealer()['dealerId'],
                    'PageNumber' => $pageNumber,
                    'PageRows' => $pageRows,
                    'SortColumn' => 'SerialNumber',
                    'SortOrder' => 'Asc'
                ]));

                if (!$pageDevices || !is_array($pageDevices) || count($pageDevices) === 0) {
                    break;  // No more devices
                }

                $allDevices = array_merge($allDevices, $pageDevices);
                $pageNumber++;

            } while (count($pageDevices) >= $pageRows && $pageNumber <= $maxPages);

            if ($allDevices && is_array($allDevices)) {
                $ages = ['under1yr' => 0, 'age1to3yr' => 0, 'age3to5yr' => 0, 'over5yr' => 0, 'unknown' => 0];
                $uninstalledCount = 0;
                $computedDuplicateIPs = 0;

                foreach ($allDevices as $device) {
                    // Count uninstalled devices
                    if (!empty($device['Uninstall'])) {
                        $uninstalledCount++;
                        continue; // Skip uninstalled devices from other calcs
                    }

                    // Track IP addresses for duplicate detection
                    $ip = $device['IpAddress'] ?? null;
                    if ($ip && $ip !== '' && $ip !== '0.0.0.0') {
                        $ipCounts[$ip] = ($ipCounts[$ip] ?? 0) + 1;
                    }

                    // Calculate device age
                    $installDate = $device['Install'] ?? null;
                    if ($installDate) {
                        $install = strtotime($installDate);
                        $ageYears = (time() - $install) / (365.25 * 24 * 3600);
                        if ($ageYears < 1) {
                            $ages['under1yr']++;
                        } elseif ($ageYears < 3) {
                            $ages['age1to3yr']++;
                        } elseif ($ageYears < 5) {
                            $ages['age3to5yr']++;
                        } else {
                            $ages['over5yr']++;
                        }
                    } else {
                        $ages['unknown']++;
                    }
                }

                foreach ($ipCounts as $count) {
                    if ($count > 1) {
                        $computedDuplicateIPs++;
                    }
                }

                // Store fleet age and uninstalled data from Device/List
                $metrics['fleetAgeDistribution'] = $ages;
                $metrics['uninstalledDevices'] = $uninstalledCount;
                $metrics['totalDevices'] = max(0, count($allDevices) - $uninstalledCount);
                $metrics['duplicateIPs'] = $computedDuplicateIPs;
            }

            // Use actual totals from ALL customers (no extrapolation needed)
            $metrics['offlineDevices'] = max(0, min($totalOffline, $metrics['totalDevices']));
            $metrics['totalAlerts'] = $totalAlerts;
            $metrics['totalConnectors'] = $totalConnectors;
            $metrics['ghostDevices7d'] = $totalGhost7d;
            if (empty($metrics['duplicateIPs'])) {
                $metrics['duplicateIPs'] = $totalDuplicateIPs;
            }
            $metrics['panelMessagesLast24h'] = $totalPanelErrors;
            $metrics['devicesByStatus']['online'] = max(0, $metrics['totalDevices'] - $metrics['offlineDevices']);
            $metrics['devicesByStatus']['offline'] = $metrics['offlineDevices'];
        }

        $metrics['_dataSource'] = 'live_api';
        $metrics['_note'] = 'Processed ALL ' . $metrics['totalCustomers'] . ' customers. Fetched ' . count($allDevices ?? []) . ' devices for fleet age. Duplicate IPs and panel errors from Warnings.';

    } catch (Exception $e) {
        error_log('Live metrics error: ' . $e->getMessage());
        throw $e;
    }

    return $metrics;
}

function buildCachedMetrics($pdo) {
    $metrics = initializeMetrics();

    // Total devices from cache
    $deviceStats = $pdo->query("
        SELECT
            COUNT(*) as total,
            SUM(CASE WHEN is_uninstalled = 1 THEN 1 ELSE 0 END) as uninstalled
        FROM mpsm_cache_devices
    ")->fetch(PDO::FETCH_ASSOC);

    $metrics['totalDevices'] = (int)($deviceStats['total'] ?? 0) - (int)($deviceStats['uninstalled'] ?? 0);
    $metrics['uninstalledDevices'] = (int)($deviceStats['uninstalled'] ?? 0);

    // Total customers
    try {
        $customerCount = $pdo->query("
            SELECT COUNT(DISTINCT customer_code) as count
            FROM mpsm_cache_devices
            WHERE customer_code IS NOT NULL AND customer_code != ''
        ")->fetch(PDO::FETCH_ASSOC);
        $metrics['totalCustomers'] = (int)($customerCount['count'] ?? 0);
    } catch (Exception $e) {
        // customer_code column might not exist
    }

    // Duplicate IPs
    try {
        $dupIPs = $pdo->query("
            SELECT COUNT(*) as count
            FROM (
                SELECT JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.IpAddress')) as ip
                FROM mpsm_cache_devices
                WHERE is_uninstalled = 0
                  AND JSON_EXTRACT(device_data, '$.IpAddress') IS NOT NULL
                GROUP BY JSON_UNQUOTE(JSON_EXTRACT(device_data, '$.IpAddress'))
                HAVING COUNT(*) > 1
            ) as dups
        ")->fetch(PDO::FETCH_ASSOC);
        $metrics['duplicateIPs'] = (int)($dupIPs['count'] ?? 0);
    } catch (Exception $e) {
        // Ignore JSON errors
    }

    // Panel messages
    if (checkTableExists($pdo, 'mpsm_panel_messages')) {
        try {
            $panelParams = [];
            $panelScope = selectedDealerCustomerCondition('customer_code', $panelParams);
            $panelStmt = $pdo->prepare("
                SELECT
                    COUNT(CASE WHEN received_at >= NOW() - INTERVAL 24 HOUR THEN 1 END) as last_24h,
                    COUNT(CASE WHEN received_at >= NOW() - INTERVAL 7 DAY THEN 1 END) as last_7d
                FROM mpsm_panel_messages
                WHERE {$panelScope}
            ");
            $panelStmt->execute($panelParams);
            $panelStats = $panelStmt->fetch(PDO::FETCH_ASSOC);

            $metrics['panelMessagesLast24h'] = (int)($panelStats['last_24h'] ?? 0);
            $metrics['panelMessagesLast7d'] = (int)($panelStats['last_7d'] ?? 0);
        } catch (Exception $e) {
            // Ignore
        }
    }

    // Cache health
    try {
        $cacheStats = $pdo->query("
            SELECT AVG(TIMESTAMPDIFF(SECOND, cached_at, NOW())) as avg_age_seconds
            FROM mpsm_cache_devices
            WHERE is_uninstalled = 0
        ")->fetch(PDO::FETCH_ASSOC);

        $metrics['cacheFreshnessAvg'] = round((float)($cacheStats['avg_age_seconds'] ?? 0));

        if (checkTableExists($pdo, 'mpsm_cache_device_drilldown')) {
            $drillDownCount = $pdo->query("SELECT COUNT(*) as count FROM mpsm_cache_device_drilldown")->fetch(PDO::FETCH_ASSOC);
            $metrics['drillDownCoverage'] = $metrics['totalDevices'] > 0
                ? round(((int)($drillDownCount['count'] ?? 0) / $metrics['totalDevices']) * 100, 1)
                : 0;
        }

        $freshnessScore = min(100, max(0, 100 - ($metrics['cacheFreshnessAvg'] / 3600 * 10)));
        $metrics['cacheHealthScore'] = round(($freshnessScore + $metrics['drillDownCoverage']) / 2, 1);
    } catch (Exception $e) {
        // Ignore
    }

    $metrics['_dataSource'] = 'cache';

    return $metrics;
}

function initializeMetrics() {
    return [
        'totalCustomers' => 0,
        'totalDevices' => 0,
        'offlineDevices' => 0,
        'totalAlerts' => 0,
        'totalConnectors' => 0,
        'activeConnectorsLastDay' => 0,
        'devicesByStatus' => ['online' => 0, 'offline' => 0, 'error' => 0],
        'missingAssetNumbers' => 0,
        'assetNumberCompleteness' => 100,
        'duplicateIPs' => 0,
        'duplicateIPsList' => [],
        'unmappedDevices' => 0,
        'ghostDevices7d' => 0,
        'ghostDevices30d' => 0,
        'fleetAgeDistribution' => ['under1yr' => 0, 'age1to3yr' => 0, 'age3to5yr' => 0, 'over5yr' => 0, 'unknown' => 0],
        'uninstalledDevices' => 0,
        'panelMessagesLast24h' => 0,
        'panelMessagesLast7d' => 0,
        'problemDevices' => 0,
        'topProblemDevices' => [],
        'connectorHealthScore' => 95,
        'connectorsOffline' => 0,
        'cacheHealthScore' => 0,
        'cacheFreshnessAvg' => 0,
        'drillDownCoverage' => 0,
        'alertDefinitionCoverage' => 0,
        'unmappedAlertCodes' => 0,
        'topCustomersByDevices' => [],
        'topCustomersByAlerts' => []
    ];
}

function checkTableExists($pdo, $tableName) {
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE '{$tableName}'");
        return $stmt->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function getCachedDeviceCount($pdo) {
    try {
        $stats = $pdo->query("SELECT COUNT(*) as count FROM mpsm_cache_devices WHERE is_uninstalled = 0")->fetch(PDO::FETCH_ASSOC);
        return (int)($stats['count'] ?? 0);
    } catch (Exception $e) {
        error_log('getCachedDeviceCount error: ' . $e->getMessage());
        return 0;
    }
}

/*
CHANGELOG
2025-12-02 Claude
- Hybrid implementation: uses cache if available, falls back to live API if empty
- Samples first 10 customers for quick live metrics (extrapolates to full base)
- Always returns data (never shows zeros if live API works)
- Indicates data source in response (_dataSource field)
2025-12-06 Codex
- Rebranded error logging from Executive to Dealer naming to match new summary endpoints.
2025-12-03 Codex
- Removed duplicate callMPSAPI helper and now use shared callMPSQuery() for live customer/dashboard fetches to avoid redeclaration fatals.
2025-12-03 Codex
- Enforced cache-first summaries when cache tables are populated and bypass stale live snapshots; re-cache fresh data on every rebuild.
- Fixed live pagination (100-per-page vendor limit), duplicate IP counting, and clamped device status totals to prevent negative online values and truncated device totals.
2026-12-02 Codex
- Limited SQL summary metrics and the automatically dealer-namespaced response cache to the selected dealer.
*/

<?php

require_once __DIR__ . '/supply-alert-filters.php';

/** Collect a complete vendor list before reporting counts or paging the mixed feed. */
function alertFeedVendorRows(string $action, callable $pageParams, int $pageSize): array
{
    $rows = [];
    $seenPages = [];
    for ($page = 1; $page <= 10; $page++) {
        $response = queryMpsApi($action, $pageParams($page, $pageSize));
        $payload = $response['data'] ?? null;
        if (!is_array($payload) || (!array_is_list($payload)
            && !is_array($payload['Items'] ?? $payload['Result'] ?? null))) {
            throw new UnexpectedValueException('MPS Monitor returned an unexpected alert or device response.');
        }
        $items = supplyAlertResponseRows($response);
        $total = $response['meta']['total_rows'] ?? $response['data']['TotalRows'] ?? null;
        if ($items) {
            $pageKey = hash('sha256', serialize(array_column($items, 'Id')));
            if (isset($seenPages[$pageKey])) {
                break;
            }
            $seenPages[$pageKey] = true;
            array_push($rows, ...$items);
        }
        if ($total !== null ? count($rows) >= (int)$total : count($items) < $pageSize) {
            return $rows;
        }
        if (!$items) {
            break;
        }
    }
    throw new RuntimeException('MPS Monitor did not return a complete supply or device list.');
}

function alertFeedSupplyRow(array $alert): ?array
{
    foreach (['CanceledOn', 'TonerInstalled'] as $field) {
        if (tonerAlertDate($alert[$field] ?? null) !== null) {
            return null;
        }
    }
    if (filter_var($alert['IsHidden'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        return null;
    }

    $type = trim((string)(($alert['SupplyTypeDescriptionTranslated'] ?? '') ?: ($alert['SupplyTypeDescription'] ?? '')));
    $isToner = strcasecmp($type, 'toner') === 0 || (string)($alert['SupplyType'] ?? '') === '3';
    if ($isToner && !isCurrentTonerAlert($alert)) {
        return null;
    }

    $fields = tonerAlertDisplayFields($alert);
    $level = $alert['ActualResidualPercentage'] ?? $alert['InitialResidualPercentage'] ?? null;
    $label = $isToner
        ? trim(ucfirst($fields['TonerColor'] ?? '') . ' toner')
        : (trim((string)($alert['Warning'] ?? '')) ?: ($type ?: 'Supply alert'));
    if (is_numeric($level) && $level >= 0 && $level <= 100) {
        $label .= ' · ' . (float)$level . '%';
    }

    $vendorId = trim((string)($alert['Id'] ?? ''));
    $serial = trim((string)($alert['SerialNumber'] ?? ''));
    $deviceId = trim((string)($alert['DeviceId'] ?? ''));
    if ($vendorId === '' || ($serial === '' && $deviceId === '')) {
        return null;
    }

    return [
        'id' => 'live-supply-' . $vendorId,
        'severity' => $isToner && is_numeric($level) && $level <= 5 ? 'critical' : 'warning',
        'alert_code' => '',
        'alert_display_name' => ucfirst($label),
        'alert_description' => ucfirst($label),
        'model' => trim((string)($alert['ProductBrand'] ?? '') . ' ' . (string)($alert['ProductModel'] ?? '')),
        'equipment_id' => $fields['TonerEquipmentId'] ?? '',
        'device_serial' => $serial,
        'department' => $fields['TonerLocation'] ?? '',
        'ip_address' => $alert['IpAddress'] ?? '',
        'occurrence_count' => 1,
        'last_seen' => $fields['TonerReadingDate'] ?? $fields['SupplyRecordOpenedDate'] ?? '',
        'source' => 'live supply',
        'customer_code' => (string)($alert['CustomerCode'] ?? ''),
        'customer_description' => $alert['CustomerDescription'] ?? '',
        'device_id' => $deviceId,
    ];
}

function getAlertFeedSupplyRows(string $customerCode): array
{
    $dealer = getSelectedDealer();
    $allowedCustomers = array_fill_keys(array_column(getSelectedDealerCustomers(), 'Code'), true);
    $cachePrefix = 'alert-feed-open-supplies-v1-';
    $cacheKey = $cachePrefix . hash('sha256', $customerCode);
    $rows = @cacheGet($cacheKey);
    if ($rows === null && $customerCode !== '') {
        $rows = @cacheGet($cachePrefix . hash('sha256', ''));
    }
    if ($rows === null) {
        // Keep live reads bounded on the two-worker dashboard host.
        if (!defined('MPSM_REPORT_DEADLINE')) {
            define('MPSM_REPORT_DEADLINE', microtime(true) + 11);
        }
        $code = $customerCode === '' ? null : $customerCode;
        $raw = alertFeedVendorRows('SupplyAlert/List', static fn(int $page, int $size) =>
            buildSupplyAlertListParams($dealer['dealerCode'], $code, null, $page, $size, 'Id', 'Desc', true), 1000);
        $raw = array_filter($raw, static fn(array $alert): bool =>
            ($alert['DealerCode'] ?? '') === $dealer['dealerCode']
            && isset($allowedCustomers[$alert['CustomerCode'] ?? ''])
            && ($code === null || $alert['CustomerCode'] === $code));

        $rows = [];
        if ($raw) {
            $offline = alertFeedVendorRows('Device/List', static fn(int $page, int $size) =>
                buildOverPeriodDeviceListParams($dealer['dealerCode'], $dealer['dealerId'], $code, $page, $size), 500);
            foreach (excludeTonerAlertsForDevices($raw, $offline) as $alert) {
                $row = alertFeedSupplyRow($alert);
                if ($row !== null) {
                    $rows[$row['id']] = $row;
                }
            }
        }
        @cacheStore($cacheKey, $rows, 120);
    }
    return array_filter($rows, static fn(array $row): bool =>
        isset($allowedCustomers[$row['customer_code']])
        && ($customerCode === '' || $row['customer_code'] === $customerCode));
}

/*
CHANGELOG
2026-12-03 Codex
- Loaded and mapped current vendor supply records for the selected alert feed scope.
*/

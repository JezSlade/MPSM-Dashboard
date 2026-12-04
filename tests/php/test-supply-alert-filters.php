<?php
/**
 * Pure PHP coverage for current-only SupplyAlert/List request filters.
 */

require_once dirname(__DIR__, 2) . '/cms/api/supply-alert-filters.php';

$base = ['D1', null, 'Toner', 1, 100, 'InitialDate', 'Desc'];
$all = buildSupplyAlertListParams(...[...$base, false]);
$current = buildSupplyAlertListParams(...[...$base, true]);

$expected = [
    'ManageOption' => 'All',
    'InstallationOption' => 'NotInstalled',
    'CancelOption' => 'NotCanceled',
    'HiddenOption' => 'NotHidden',
    'ExcludeForStockShippedSupplies' => true,
];

foreach ($expected as $key => $value) {
    if (($current[$key] ?? null) !== $value) {
        fwrite(STDERR, "Current-only filter failed for {$key}.\n");
        exit(1);
    }
}

foreach (array_keys($expected) as $key) {
    if ($key !== 'ManageOption' && array_key_exists($key, $all)) {
        fwrite(STDERR, "Default request unexpectedly filters {$key}.\n");
        exit(1);
    }
}

if ($all['ManageOption'] !== null || $current['SupplyType'] !== 'Toner') {
    fwrite(STDERR, "Base supply-alert parameters changed unexpectedly.\n");
    exit(1);
}

$statusParams = buildOverPeriodDeviceListParams('D1', 'DEALER-ID', 'C1', 2);
if (($statusParams['CommunicationStatus'] ?? null) !== 'OverPeriod'
    || ($statusParams['FilterDealerCodes'] ?? null) !== ['D1']
    || ($statusParams['FilterDealerId'] ?? null) !== 'DEALER-ID'
    || ($statusParams['FilterCustomerCodes'] ?? null) !== ['C1']
    || ($statusParams['PageNumber'] ?? null) !== 2
    || ($statusParams['pageNumber'] ?? null) !== 2
    || ($statusParams['PageRows'] ?? null) !== 500
    || ($statusParams['pageRows'] ?? null) !== 500) {
    fwrite(STDERR, "Over-period device request must preserve dealer/customer scope and both pagination casings.\n");
    exit(1);
}

$filteredByStatus = excludeTonerAlertsForDevices([
    ['DeviceId' => 'offline-id', 'CustomerCode' => 'UNCG', 'SerialNumber' => 'VNB3B06177'],
    ['CustomerCode' => 'UNCG', 'SerialNumber' => 'SERIAL-FALLBACK'],
    ['CustomerCode' => 'OTHER', 'SerialNumber' => 'SERIAL-FALLBACK'],
    ['DeviceId' => 'live-id', 'CustomerCode' => 'UNCG', 'SerialNumber' => 'LIVE'],
], [
    ['Id' => 'offline-id', 'CustomerCode' => 'UNCG', 'SerialNumber' => 'VNB3B06177'],
    ['CustomerCode' => 'UNCG', 'SerialNumber' => 'SERIAL-FALLBACK'],
]);
if (array_column($filteredByStatus, 'SerialNumber') !== ['SERIAL-FALLBACK', 'LIVE']) {
    fwrite(STDERR, "Over-period filtering must use device ID first and customer-scoped serial fallback.\n");
    exit(1);
}

$active = ['SupplyType' => 'Toner', 'ActualResidualPercentage' => 25];
$cases = [
    [['SupplyType' => 'Toner', 'ActualResidualPercentage' => 0], true, 'empty toner'],
    [$active, true, 'low toner boundary'],
    [['SupplyType' => 'Toner', 'ActualResidualPercentage' => 26], false, 'OK toner level'],
    [$active + ['CanceledOn' => '2026-11-25T10:00:00Z'], false, 'canceled alert'],
    [$active + ['TonerInstalled' => '2026-11-25T10:00:00Z'], false, 'installed toner'],
    [$active + ['IsHidden' => true], false, 'hidden alert'],
    [['SupplyType' => 'PhotoConductor', 'ActualResidualPercentage' => 5], false, 'non-toner supply'],
    [['SupplyType' => 'Toner'], false, 'unknown current level'],
];

foreach ($cases as [$alert, $expectedResult, $label]) {
    if (isCurrentTonerAlert($alert) !== $expectedResult) {
        fwrite(STDERR, "Current toner predicate failed for {$label}.\n");
        exit(1);
    }
}

$history = [
    ['Code' => '1104', 'Description' => 'Cyan toner almost empty', 'Opened' => '2026-03-10T08:00:00Z', 'Closed' => null],
    ['Code' => '1101', 'Description' => 'Cyan toner empty', 'Opened' => '2026-03-20T08:00:00Z', 'Closed' => null],
    ['Code' => '1104', 'Description' => 'Black toner almost empty', 'Opened' => '2025-12-01T08:00:00Z', 'Closed' => null],
    ['Code' => '1104', 'Description' => 'Yellow toner almost empty', 'Opened' => '2025-11-01T08:00:00Z', 'Closed' => '2025-11-05T08:00:00Z'],
    ['Code' => '1104', 'Description' => 'Marker alert', 'PanelMessageAlertConfiguration' => ['Description' => 'Magenta toner almost empty'], 'Opened' => '2026-04-01T08:00:00Z', 'Closed' => null],
];

if (tonerMaintenanceOpenedDate($history, 'Cyan') !== '2026-03-10T08:00:00Z') {
    fwrite(STDERR, "Cyan alert should use the first active low/empty event.\n");
    exit(1);
}
if (tonerMaintenanceOpenedDate($history, 'Black1') !== '2025-12-01T08:00:00Z') {
    fwrite(STDERR, "Black variants should match the black maintenance event.\n");
    exit(1);
}
if (tonerMaintenanceOpenedDate($history, 'Yellow') !== null) {
    fwrite(STDERR, "Closed toner events must not supply Days Open.\n");
    exit(1);
}
if (tonerMaintenanceOpenedDate($history, 'Magenta') !== '2026-04-01T08:00:00Z') {
    fwrite(STDERR, "Nested panel configuration descriptions must identify toner color.\n");
    exit(1);
}

$openedDates = tonerMaintenanceOpenedDates($history);
if (($openedDates['cyan'] ?? null) !== '2026-03-10T08:00:00Z'
    || ($openedDates['black'] ?? null) !== '2025-12-01T08:00:00Z'
    || ($openedDates['magenta'] ?? null) !== '2026-04-01T08:00:00Z'
    || isset($openedDates['yellow'])
    || oldestTonerAlertOpenedDate(array_values($openedDates)) !== '2025-12-01T08:00:00Z') {
    fwrite(STDERR, "Device age must use the oldest opening among active toner alerts only.\n");
    exit(1);
}

$unverifiedHistory = [
    ['Code' => '1104', 'Description' => 'Low toner', 'Opened' => '2023-12-20T10:00:00Z'],
    ['Code' => '1104', 'Description' => 'Black and cyan toner low', 'Opened' => '2023-12-20T10:00:00Z'],
    ['Code' => '1104', 'Description' => 'Black toner low', 'Opened' => '2023-12-20 10:00:00'],
    ['Code' => '1104', 'Description' => 'Black toner low', 'Opened' => '2999-12-20T10:00:00Z'],
    ['Code' => '1104', 'Description' => 'Black toner low', 'Opened' => '2023-12-20T10:00:00Z', 'Closed' => '2023-12-21T10:00:00Z'],
];
if (tonerMaintenanceOpenedDate($unverifiedHistory, 'black', true) !== null
    || tonerMaintenanceOpenedDate(array_merge($unverifiedHistory, $history), 'black', true) !== '2025-12-01T08:00:00Z') {
    fwrite(STDERR, "Verified opening dates must be active, unambiguous, and timezone-qualified.\n");
    exit(1);
}

$datedReadings = [
    ['SerialNumber' => 'A', 'SupplyRecordOpenedDate' => '2023-12-20T10:00:00Z'],
    ['SerialNumber' => 'B', 'TonerReadingDate' => '2026-11-24T08:00:00Z'],
    ['SerialNumber' => 'C', 'TonerReadingDate' => '2026-11-25T08:00:00Z'],
];

$runs = tonerHistoryLowRuns([
    ['at' => '2026-11-20T08:00:00Z', 'black' => 12, 'cyan' => 40, 'magenta' => 15, 'yellow' => 15],
    ['at' => '2026-11-25T08:00:00Z', 'black' => 30, 'cyan' => 25, 'magenta' => 20, 'yellow' => 55],
    ['at' => '2026-11-26T08:00:00Z', 'black' => 25, 'cyan' => null, 'magenta' => null, 'yellow' => 70],
    ['at' => '2026-11-27T08:00:00Z', 'black' => 0, 'cyan' => 18, 'magenta' => 21, 'yellow' => 60],
]);
if ($runs['black'] !== [
    'firstLowAt' => '2026-11-26T08:00:00Z',
    'lastLowAt' => '2026-11-27T08:00:00Z',
    'aboveBeforeAt' => '2026-11-25T08:00:00Z',
] || $runs['cyan']['firstLowAt'] !== '2026-11-25T08:00:00Z'
    || $runs['cyan']['aboveBeforeAt'] !== null
    || $runs['magenta']['firstLowAt'] !== '2026-11-25T08:00:00Z'
    || isset($runs['yellow'])) {
    fwrite(STDERR, "History must bracket a recent crossing, stop at data gaps, and ignore recovered toner.\n");
    exit(1);
}

sortTonerAlertsByReadingDate($datedReadings);
if (array_column($datedReadings, 'SerialNumber') !== ['C', 'B', 'A']) {
    fwrite(STDERR, "The grouped device list must sort by reading timestamps.\n");
    exit(1);
}

$sortable = [
    ['SerialNumber' => 'NO-DATE', 'AlertOpenedDate' => null],
    ['SerialNumber' => 'NEW', 'AlertOpenedDate' => '2026-03-20T08:00:00Z'],
    ['SerialNumber' => 'OLD', 'AlertOpenedDate' => '2026-03-10T08:00:00Z'],
];
sortTonerAlertsByOpenedDate($sortable);
if (array_column($sortable, 'SerialNumber') !== ['OLD', 'NEW', 'NO-DATE']) {
    fwrite(STDERR, "Toner alerts must sort by active event date with missing dates last.\n");
    exit(1);
}

$groupedSortable = [
    [
        'SerialNumber' => 'NEW',
        'ProductBrand' => 'Ricoh',
        'ProductModel' => 'M 320',
        'TonerEquipmentId' => 'E10',
        'TonerLocation' => 'West',
        'SupplyRecordOpenedDate' => '2026-03-20T08:00:00Z',
        'TonerAlerts' => [['Percentage' => 5]],
    ],
    [
        'SerialNumber' => 'OLD',
        'ProductBrand' => 'HP',
        'ProductModel' => 'M404',
        'TonerEquipmentId' => 'E2',
        'TonerLocation' => 'East',
        'AlertOpenedDate' => '2026-03-10T08:00:00Z',
        'TonerAlerts' => [['Percentage' => 1], ['Percentage' => 9]],
    ],
    [
        'SerialNumber' => 'NO-DATE',
        'ProductModel' => 'Unknown',
        'TonerAlerts' => [['Percentage' => null]],
    ],
];
sortGroupedTonerDevices($groupedSortable, 'daysOpen', 'desc');
if (array_column($groupedSortable, 'SerialNumber') !== ['OLD', 'NEW', 'NO-DATE']) {
    fwrite(STDERR, "Days Open descending must put the oldest grouped alert first and missing dates last.\n");
    exit(1);
}
sortGroupedTonerDevices($groupedSortable, 'daysOpen', 'asc');
if (array_column($groupedSortable, 'SerialNumber') !== ['NEW', 'OLD', 'NO-DATE']) {
    fwrite(STDERR, "Days Open ascending must put the newest grouped alert first and missing dates last.\n");
    exit(1);
}
sortGroupedTonerDevices($groupedSortable, 'equipmentId', 'asc');
if (array_column($groupedSortable, 'SerialNumber') !== ['OLD', 'NEW', 'NO-DATE']) {
    fwrite(STDERR, "Equipment IDs must use natural ascending order with missing values last.\n");
    exit(1);
}
sortGroupedTonerDevices($groupedSortable, 'toner', 'asc');
if (array_column($groupedSortable, 'SerialNumber') !== ['OLD', 'NEW', 'NO-DATE']) {
    fwrite(STDERR, "Toner sorting must use the lowest active cartridge percentage.\n");
    exit(1);
}
if (normalizeTonerDeviceSort('not-a-column', 'sideways') !== ['daysOpen', 'desc']) {
    fwrite(STDERR, "Grouped sort input must fall back to the safe default.\n");
    exit(1);
}

$historyCases = [
    [['Code' => '801', 'Description' => 'Tray empty', 'Closed' => '2026-11-20T10:00:00Z'], true],
    [['Code' => '1104', 'Description' => 'Black toner almost empty', 'Closed' => '2026-11-20T10:00:00Z'], false],
    [['Code' => '99', 'Description' => 'Waste toner full', 'Closed' => '2026-11-20T10:00:00Z'], true],
    [['Code' => '801', 'Description' => 'Tray empty', 'Closed' => null], false],
];
foreach ($historyCases as [$alert, $expectedHistory]) {
    if (isClosedNonTonerAlert($alert) !== $expectedHistory) {
        fwrite(STDERR, "Closed non-toner alert history filtering failed.\n");
        exit(1);
    }
}

$panelHistory = [
    ['maintenance_alert_code' => '1104', 'received_at' => '2025-12-01 08:00:00', 'panel_configuration' => 'Black toner almost empty', 'payload' => '{}'],
    ['maintenance_alert_code' => '1101', 'received_at' => '2026-03-20 08:00:00', 'panel_configuration' => 'Cyan toner empty', 'payload' => '{}'],
    ['maintenance_alert_code' => '1104', 'received_at' => '2026-03-10 08:00:00', 'panel_configuration' => 'Cyan toner almost empty', 'payload' => '{}'],
];
if (tonerPanelEventOpenedDate($panelHistory, 'Cyan') !== '2026-03-20 08:00:00') {
    fwrite(STDERR, "Panel history should use the latest matching low/empty event.\n");
    exit(1);
}
if (tonerPanelEventOpenedDate($panelHistory, 'Black') !== '2025-12-01 08:00:00') {
    fwrite(STDERR, "Panel history must remain color-specific.\n");
    exit(1);
}

$initialDate = '2026-03-10T08:00:00Z';
$actualDate = '2026-03-25T08:00:00Z';
$display = tonerAlertDisplayFields([
    'ColorType' => '4',
    'Department' => 'EB409 S 052015 Service Room',
    'Office' => ['Description' => 'DEFAULT'],
    'ActualResidualPercentage' => 0,
    'ActualDate' => $actualDate,
    'InitialDate' => $initialDate,
]);
if ($display !== [
    'TonerColor' => 'magenta',
    'TonerEquipmentId' => 'EB409',
    'TonerEquipmentIdFromDepartment' => true,
    'TonerLocation' => 'Service Room',
    'TonerReadingDate' => $actualDate,
    'SupplyRecordOpenedDate' => $initialDate,
]) {
    fwrite(STDERR, "Current alert metadata must retain the source of the zero-percent reading and tagged location.\n");
    exit(1);
}

$display = tonerAlertDisplayFields([
    'ColorType' => 'Black2',
    'AssetNumber' => ' ',
    'ExternalIdentifier' => 'A123',
    'Department' => 'EB409 S 052015',
    'Office' => ['Description' => 'default'],
    'InitialResidualPercentage' => 5,
    'ActualDate' => $actualDate,
    'InitialDate' => $initialDate,
]);
if ($display['TonerColor'] !== 'black 2' || $display['TonerEquipmentId'] !== 'A123'
    || $display['TonerEquipmentIdFromDepartment'] || $display['TonerLocation'] !== null
    || $display['TonerReadingDate'] !== $initialDate
    || tonerAlertDate('0001-01-01T00:00:00Z') !== null
    || tonerPanelEventOpenedDate($panelHistory, '3') !== '2026-03-20 08:00:00'
    || array_map('normalizeTonerColor', ['2', '3', '4', '5']) !== ['black', 'cyan', 'magenta', 'yellow']
    || normalizeTonerColor('black 2') !== 'black') {
    fwrite(STDERR, "Color slots, structured asset IDs, date provenance and vendor colors must remain accurate.\n");
    exit(1);
}

$sameDevice = ['CustomerCode' => 'A', 'SerialNumber' => 'S1'];
$toGroup = [
    $sameDevice + ['AlertOpenedDate' => '2026-03-18T08:00:00Z', 'TonerColor' => 'cyan', 'ActualResidualPercentage' => 0],
    $sameDevice + ['DeviceId' => 'one', 'SupplyRecordOpenedDate' => $initialDate, 'TonerColor' => 'magenta', 'InitialResidualPercentage' => 7],
    ['CustomerCode' => 'A', 'SerialNumber' => 'S2', 'DeviceId' => 'two'],
    ['CustomerCode' => 'A', 'SerialNumber' => 'S2', 'DeviceId' => 'three'],
    ['CustomerCode' => 'A', 'SerialNumber' => 'S2', 'TonerColor' => 'black'],
    ['CustomerCode' => 'B', 'SerialNumber' => 'S1', 'DeviceId' => 'one'],
    ['CustomerCode' => 'A', 'TonerColor' => 'yellow'],
    ['CustomerCode' => 'A', 'TonerColor' => 'cyan'],
];
sortTonerAlertsByOpenedDate($toGroup);
$groups = groupTonerAlertsByDevice($toGroup);
if (count($groups) !== 7
    || $groups[0]['DeviceId'] !== 'one'
    || ($groups[0]['SupplyRecordOpenedDate'] ?? null) !== $initialDate
    || ($groups[0]['AlertOpenedDate'] ?? null) !== '2026-03-18T08:00:00Z'
    || array_column($groups[0]['TonerAlerts'], 'TonerColor') !== ['magenta', 'cyan']
    || array_column($groups[0]['TonerAlerts'], 'Percentage') !== [7, 0]
    || array_column($groups[0]['TonerAlerts'], 'AlertOpenedDate') !== [null, '2026-03-18T08:00:00Z']
    || array_column($groups[0]['TonerAlerts'], 'SupplyRecordOpenedDate') !== [$initialDate, null]) {
    fwrite(STDERR, "Group only alerts with the same device identity and preserve age order and every toner reading.\n");
    exit(1);
}

echo "Supply alert current-only filter tests passed.\n";

/*
CHANGELOG
2026-11-25 Codex
- Added coverage for current-only lifecycle filters and unchanged default behavior.
- Added low/empty boundary and completed-record rejection cases.
- Added color-matched maintenance-event date and actual-date sorting coverage.
- Added batched panel-history event selection coverage.
2026-11-27 Codex
- Cover vendor color codes, equipment tags, reading and supply-record dates, and device grouping.
2026-11-28 Codex
- Cover strict opening-date evidence and separate reading-time ordering.
- Validate low-history intervals, replacements, missing levels, and long telemetry gaps.
2026-11-29 Codex
- Cover oldest-active device age, grouped date preservation, and spaced black slots.
- Verify grouped cartridges retain supply-record dates for oldest-current-alert fallback ages.
2026-11-30 Codex
- Cover grouped Days Open, natural text, toner percentage, missing-value, and input-normalization sorting.
- Cover closed-alert history filtering without hiding waste-toner maintenance events.
2026-11-30 Codex
- Cover over-period request scoping, pagination override, and exact alert exclusion.
*/

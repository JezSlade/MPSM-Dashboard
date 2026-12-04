<?php
declare(strict_types=1);

/** MPS Monitor panel webhook. Only configured dealer credentials can submit events. */
define('MPS_ENGINE_ACCESS', true);
ini_set('display_errors', '0');
require_once __DIR__ . '/panel-message-common.php';
require_once __DIR__ . '/payload-sanitizer.php';

function panelCallbackReply(int $status, array $data): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    panelCallbackReply(405, ['success' => false, 'error' => 'Method not allowed']);
}
$credential = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer ([a-f0-9]{64})$/iD', $credential, $matches)) {
    panelCallbackReply(401, ['success' => false, 'error' => 'Unauthorized']);
}
$configured = @file_get_contents('/etc/mpsm/panel-callbacks.json');
$principals = json_decode($configured === false ? '' : $configured, true);
$principal = null;
$fingerprint = hash('sha256', $matches[1]);
foreach (is_array($principals) ? $principals : [] as $entry) {
    if (hash_equals((string)($entry['credential_sha256'] ?? ''), $fingerprint)) {
        $principal = $entry;
        break;
    }
}
if (!$principal) {
    panelCallbackReply(401, ['success' => false, 'error' => 'Unauthorized']);
}

$contentType = trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]);
if (strcasecmp($contentType, 'application/json') !== 0) {
    panelCallbackReply(415, ['success' => false, 'error' => 'JSON required']);
}
$raw = file_get_contents('php://input', false, null, 0, 65537);
if ($raw === false || strlen($raw) > 65536) {
    panelCallbackReply(413, ['success' => false, 'error' => 'Payload too large']);
}
$payload = json_decode(sanitizeRawPayload($raw), true, 64, JSON_INVALID_UTF8_SUBSTITUTE);
if (!is_array($payload) || array_is_list($payload)) {
    panelCallbackReply(400, ['success' => false, 'error' => 'Expected a JSON object']);
}
foreach (array_keys($payload) as $key) {
    if (in_array(strtolower((string)$key), ['secret', 'callbacksecret', 'authorization'], true)) {
        unset($payload[$key]);
    }
}

$dealer = (string)$principal['dealer'];
$customerCode = trim((string)($payload['customer']['code'] ?? $payload['Customer_Code'] ?? ''));
$claimedDealer = trim((string)($payload['dealer']['code'] ?? $payload['Dealer_Code'] ?? ''));
if (!isset($principal['customers'][$customerCode]) || ($claimedDealer !== '' && $claimedDealer !== $dealer)) {
    panelCallbackReply(403, ['success' => false, 'error' => 'Customer is outside the callback dealer scope']);
}
$serial = truncateField(extractDeviceSerial($payload), 150);
$alertCode = truncateField($payload['maintenanceAlert']['code'] ?? $payload['MaintenanceAlert_Code'] ?? null, 150);
if ($serial === null || $alertCode === null) {
    panelCallbackReply(422, ['success' => false, 'error' => 'Device serial and maintenance alert code required']);
}
$alertId = truncateField($payload['maintenanceAlert']['id'] ?? $payload['MaintenanceAlert_Id'] ?? null, 150);
$customerName = truncateField($principal['customers'][$customerCode], 255);
$panelConfiguration = truncateField($payload['maintenanceAlert']['panelConfiguration'] ?? $payload['PanelMessageConfiguration_Description'] ?? null, 255);
$installedProduct = $payload['installedProduct'] ?? [];
$message = [
    'device_serial' => $serial,
    'device_identifier' => truncateField($installedProduct['assetNumber'] ?? $installedProduct['systemName'] ?? $payload['InstalledProduct_AssetNumber'] ?? $serial, 150),
    'device_model' => truncateField(($installedProduct['product']['brand'] ?? '') . ' ' . ($installedProduct['product']['model'] ?? ''), 150),
    'maintenance_alert_code' => $alertCode,
    'maintenance_alert_id' => $alertId,
    'maintenance_alert_description' => truncateField($payload['maintenanceAlert']['description'] ?? $payload['MaintenanceAlert_Description'] ?? null, 500),
    'customer_code' => $customerCode,
    'customer_description' => $customerName,
    'panel_configuration' => $panelConfiguration,
];

require_once dirname(__DIR__, 2) . '/cms/config.php';
require_once dirname(__DIR__, 2) . '/cms/functions.php';
require_once __DIR__ . '/command-center-engine.php';
ini_set('display_errors', '0');

try {
    $pdo = getDatabase();
    $table = DB_PREFIX . 'panel_messages';
    $payload['mpsmReceiverDealerCode'] = $dealer;
    $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    $lock = 'mpsm-panel-' . substr(hash('sha256', json_encode([$dealer, $customerCode, $serial, $alertCode])), 0, 48);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    $acquire->execute([$lock]);
    if ((int)$acquire->fetchColumn() !== 1) {
        panelCallbackReply(503, ['success' => false, 'error' => 'Receiver busy']);
    }
    try {
        $pdo->beginTransaction();
        $duplicate = false;
        if ($alertId !== null) {
            $prior = $pdo->prepare("SELECT 1 FROM {$table} WHERE customer_code = ? AND device_serial = ?
                AND maintenance_alert_id = ? AND BINARY payload = ? LIMIT 1");
            $prior->execute([$customerCode, $serial, $alertId, $encoded]);
            $duplicate = (bool)$prior->fetchColumn();
        }
        if (!$duplicate) {
            $stmt = $pdo->prepare("INSERT INTO {$table}
                (ny_received_at, customer_code, customer_description, device_serial, maintenance_alert_code,
                 maintenance_alert_id, panel_configuration, payload, source_ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([getNYTimestamp(), $customerCode, $customerName, $serial, $alertCode,
                $alertId, $panelConfiguration, $encoded, $_SERVER['REMOTE_ADDR'] ?? null]);
            $messageId = (int)$pdo->lastInsertId();
            updateAlertAggregation($pdo, $message, $messageId);
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lock]);
    }
    if (!$duplicate && $dealer === DEFAULT_DEALER_CODE) {
        processNotificationRules($pdo, $messageId, $message, false);
    }
    error_log('MPS Monitor panel callback ' . ($duplicate ? 'deduplicated' : 'stored') . ' for ' . $dealer);
    panelCallbackReply(200, ['success' => true, 'stored' => !$duplicate, 'duplicate' => $duplicate]);
} catch (Throwable $error) {
    error_log('MPS Monitor panel callback storage failed');
    panelCallbackReply(500, ['success' => false, 'error' => 'Unable to store callback']);
}

/*
CHANGELOG
2025-11-11 Codex
- Introduced the shared payload sanitizer for vendor messages.
2026-12-03 Codex
- Authenticated before touching the database, restricted submissions to the credential's dealer roster, and stripped credentials from stored payloads.
- Committed the event and aggregate together, deduplicated exact vendor retries, and kept legacy notification rules scoped to the default dealer.
*/

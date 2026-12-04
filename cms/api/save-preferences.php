<?php
/**
 * Save User Preferences API
 */

require '../config.php';
require '../functions.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$userId = $_SESSION['user_id'];
$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data) || !$data) {
    jsonError('No preferences provided', 400);
}

// Credential profiles are written only by the verified profile endpoints.
unset($data['dealerProfiles'], $data['dealerId']);

try {
    saveUserPreferences($userId, $data);
    jsonSuccess(['message' => 'Preferences saved']);
} catch (InvalidArgumentException $e) {
    jsonError($e->getMessage(), 403);
} catch (Exception $e) {
    jsonError($e->getMessage());
}

/*
CHANGELOG
2026-12-02 Codex
- Restricted preference writes to authorized dealer selections and server-owned dealer IDs.
*/

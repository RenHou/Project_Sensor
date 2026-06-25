<?php
/*
  api/ingest.php
  Receives sensor readings directly from the ESP32 via HTTP POST (JSON body).
  This replaces the MQTT broker + subscriber.php entirely.

  POST /api/ingest.php
  Body (JSON): {
    "device_id": "ESP32_001",
    "temp": 28.5,
    "humidity": 60,
    "gas": 120,
    "light": 430,
    "alert_enabled": true,
    "status": "Normal"
  }
*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

require __DIR__ . '/../db.php';
$db = getDb();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Only POST is allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON body']);
    exit;
}

$deviceId = $input['device_id'] ?? null;
$temperature = $input['temp'] ?? null;
$humidity = $input['humidity'] ?? null;
$gas = $input['gas'] ?? null;
$light = $input['light'] ?? null;
$status = $input['status'] ?? 'Unknown';
$alertEnabled = isset($input['alert_enabled']) ? (int) (bool) $input['alert_enabled'] : 1;

if ($deviceId === null) {
    http_response_code(400);
    echo json_encode(['error' => 'device_id is required']);
    exit;
}

try {
    date_default_timezone_set('Asia/Kuala_Lumpur');
    $time = date('Y-m-d H:i:s');

    $stmt = $db->prepare("
    SELECT COUNT(*)
    FROM device_settings
    WHERE device_id = ?
");

    $stmt->execute([$deviceId]);

    $exists = $stmt->fetchColumn();

    if (!$exists) {

        $stmt = $db->prepare("
        INSERT INTO device_settings (
            device_id,
            temp_threshold,
            humidity_threshold,
            gas_threshold,
            light_threshold,
            fan_status,
            wifi_status
        )
        VALUES (?, 35, 60, 300, 1000, 'OFF', 'ONLINE')
    ");

        $stmt->execute([$deviceId]);

        error_log("New device registered: " . $deviceId);
    }

    $stmt = $db->prepare("
    INSERT INTO sensor_data 
    (device_id, temperature, humidity, gas, light, status, alert_enabled, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $deviceId,
        $temperature,
        $humidity,
        $gas,
        $light,
        $status,
        $alertEnabled,
        $time
    ]);

    // Keep device_settings fresh so dashboard can show "last seen" / online state
    $stmt2 = $db->prepare("
        UPDATE device_settings
        SET wifi_status = 'connected', updated_at = ?
        WHERE device_id = ?
    ");
    $stmt2->execute([$time, $deviceId]);

    if ($stmt2->rowCount() === 0) {
        // device not in settings table yet -- insert default row
        $insert = $db->prepare("INSERT INTO device_settings (device_id, wifi_status) VALUES (?, 'connected')");
        $insert->execute([$deviceId]);
    }

    echo json_encode(['success' => true]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}

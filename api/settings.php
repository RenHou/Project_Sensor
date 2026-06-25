<?php
/*
  api/settings.php
  GET  /api/settings.php?device_id=ESP32_001          -> returns current settings
  POST /api/settings.php  (JSON body)                  -> updates settings

  The ESP32 polls this GET endpoint every 15s and applies temp_threshold /
  gas_threshold locally (see pollSettings() in the firmware).
*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type');

require __DIR__ . '/../db.php';
$db = getDb();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $deviceId = $_GET['device_id'] ?? 'ESP32_001';
    $stmt = $db->prepare("SELECT * FROM device_settings WHERE device_id = ?");
    $stmt->execute([$deviceId]);
    $row = $stmt->fetch();

    if (!$row) {
        echo json_encode(['error' => 'Device not found']);
        exit;
    }

    // IMPORTANT: PDO_SQLITE returns numeric columns as strings (e.g. "36.00"
    // instead of 36.00). json_encode() then sends a JSON string, not a JSON
    // number. ArduinoJson's `doc["temp_threshold"] | tempThreshold` checks
    // the JSON type before using the value -- a string fails that check and
    // it silently falls back to the OLD value every time. This is why your
    // threshold changes were never reaching the ESP32. Casting explicitly
    // here forces real JSON numbers.
    $row['temp_threshold']     = (float)$row['temp_threshold'];
    $row['gas_threshold']      = (int)$row['gas_threshold'];
    $row['humidity_threshold'] = (float)$row['humidity_threshold'];
    $row['light_threshold']    = (int)$row['light_threshold'];
    $row['upload_interval']    = (int)$row['upload_interval'];
    $row['alert_enabled']      = (int)$row['alert_enabled'];
    $row['fan_status']         = $row['fan_status'] ?? 'OFF';
    $row['settings_version']   = (int)($row['settings_version'] ?? 0);

    echo json_encode($row);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input) || empty($input['device_id'])) {
        http_response_code(400);
        echo json_encode(['error' => 'device_id is required']);
        exit;
    }

    $deviceId       = $input['device_id'];
    $tempThreshold  = $input['temp_threshold']  ?? null;
    $gasThreshold   = $input['gas_threshold']   ?? null;
    $humidityThreshold = $input['humidity_threshold'] ?? null;
    $lightThreshold = $input['light_threshold'] ?? null;
    $uploadInterval = $input['upload_interval'] ?? null;
    $alertEnabled   = isset($input['alert_enabled']) ? (int)(bool)$input['alert_enabled'] : null;
    $fanStatus      = $input['fan_status'] ?? null;
    if ($fanStatus !== null) {
        $fanStatus = (strtoupper((string)$fanStatus) === 'ON' || $fanStatus === 1 || $fanStatus === '1') ? 'ON' : 'OFF';
    }

    $fields = [];
    $values = [];
    foreach ([
        'temp_threshold'     => $tempThreshold,
        'gas_threshold'      => $gasThreshold,
        'humidity_threshold' => $humidityThreshold,
        'light_threshold'    => $lightThreshold,
        'upload_interval'    => $uploadInterval,
        'alert_enabled'      => $alertEnabled,
        'fan_status'         => $fanStatus,
    ] as $col => $val) {
        if ($val !== null) {
            $fields[] = "$col = ?";
            $values[] = $val;
        }
    }

    if (empty($fields)) {
        echo json_encode(['error' => 'No fields to update']);
        exit;
    }

    $fields[] = "settings_version = settings_version + 1";
    $fields[] = "updated_at = CURRENT_TIMESTAMP";
    $values[] = $deviceId;

    $sql = "UPDATE device_settings SET " . implode(', ', $fields) . " WHERE device_id = ?";
    $stmt = $db->prepare($sql);
    $stmt->execute($values);

    if ($stmt->rowCount() === 0) {
        // device not found -- insert it
        $stmt = $db->prepare("INSERT INTO device_settings (device_id) VALUES (?)");
        $stmt->execute([$deviceId]);
    }

    echo json_encode(['success' => true]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
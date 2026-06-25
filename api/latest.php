<?php
/*
  api/latest.php
  Returns the most recent sensor reading for a given device.
  GET /api/latest.php?device_id=ESP32_001

*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require __DIR__ . '/../db.php';
$db = getDb();

$deviceId = $_GET['device_id'] ?? null;

if ($deviceId !== null) {
    $stmt = $db->prepare("SELECT * FROM sensor_data WHERE device_id = ? ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$deviceId]);
    $row = $stmt->fetch();
} else {
    $row = $db->query("SELECT * FROM sensor_data ORDER BY created_at DESC LIMIT 1")->fetch();
}

if (!$row) {
    echo json_encode(['error' => 'No data yet']);
    exit;
}

// Add a simple "online" flag based on how recently we received data
$lastTime = strtotime($row['created_at']);
$secondsAgo = time() - $lastTime;
$row['seconds_ago'] = $secondsAgo;
$row['online'] = $secondsAgo < 30; // consider offline if no data in 30s

echo json_encode($row);
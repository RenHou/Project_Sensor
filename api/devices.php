<?php
/*
  api/devices.php
  Returns the list of known devices, so the dashboard can build a device
  picker dynamically instead of hardcoding device_id.

  GET /api/devices.php

  A device counts as "online" if it has sent sensor data in the last 30s
  (same cutoff latest.php uses).
*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require __DIR__ . '/../db.php';
$db = getDb();

// Pull every device we have settings for, plus its most recent reading time.
// LEFT JOIN so a device with settings but no readings yet still shows up.
$rows = $db->query("
    SELECT
        ds.device_id,
        ds.wifi_status,
        ds.updated_at AS settings_updated_at,
        (SELECT MAX(created_at) FROM sensor_data sd WHERE sd.device_id = ds.device_id) AS last_seen
    FROM device_settings ds
    ORDER BY ds.device_id ASC
")->fetchAll();

$now = time();
foreach ($rows as &$row) {
    $lastSeen = $row['last_seen'];
    $secondsAgo = $lastSeen ? ($now - strtotime($lastSeen)) : null;
    $row['seconds_ago'] = $secondsAgo;
    $row['online'] = $secondsAgo !== null && $secondsAgo < 30;
}

echo json_encode($rows);

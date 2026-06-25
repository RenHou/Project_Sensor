<?php
/*
  api/analysis.php
  Returns exactly 4 insights:
    1. Average room temperature (24h)
    2. Number of poor air quality events (24h)
    3. Light usage pattern (24h)
    4. Recommendation for ventilation/lighting

  GET /api/analysis.php
*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require __DIR__ . '/../db.php';
$db = getDb();

$result = [];
$deviceId = $_GET['device_id'] ?? null;

// 1. Average room temperature (last 24h)
$stmt = $db->prepare("
    SELECT AVG(temperature) as avg_temp
    FROM sensor_data
    WHERE created_at >= datetime('now', '-1 day', '+8 hours')
    AND device_id = ?
");

$stmt->execute([$deviceId]);
$avgTemp = $stmt->fetch();
$result['avg_room_temp'] = $avgTemp['avg_temp'] !== null ? round((float)$avgTemp['avg_temp'], 1) : null;

// 2. Number of poor air quality events (last 24h)
$stmt = $db->prepare("
    SELECT COUNT(*) as count
    FROM sensor_data
    WHERE (status LIKE '%Air Quality%' OR status LIKE '%Dangerous%')
    AND created_at >= datetime('now', '-1 day', '+8 hours')
    AND device_id = ?
");
$stmt->execute([$deviceId]);
$gasEvents = $stmt->fetch();
$poorAirEvents = (int)$gasEvents['count'];
$result['poor_air_quality_events'] = $poorAirEvents;

// 3. Light usage pattern (last 24h)
// Raw LDR value, higher = darker (per the sensor wiring).
// We bucket readings into Bright / Moderate / Dark and report the dominant one,
// plus the average raw value for reference.
$stmt = $db->prepare("
    SELECT light
    FROM sensor_data
    WHERE created_at >= datetime('now', '-1 day', '+8 hours') AND light IS NOT NULL AND device_id = ?
");
$stmt->execute([$deviceId]);
$lightRows = $stmt->fetchAll();

// fetch the device's configured light threshold
$stmt = $db->prepare("SELECT light_threshold FROM device_settings WHERE device_id = ?");
$stmt->execute([$deviceId]);
$settingsRow = $stmt->fetch();
$lightThreshold = $settingsRow ? (int)$settingsRow['light_threshold'] : 2800;

$lightPattern = 'No data';
$avgLight = null;
$pctDark = 0;
if (count($lightRows) > 0) {
    $values = array_column($lightRows, 'light');
    $avgLight = round(array_sum($values) / count($values));

    $darkCount = 0;
    foreach ($values as $v) {
        if ($v > $lightThreshold) $darkCount++; // tune this cutoff to your LDR's real range
    }
    $pctDark = round(($darkCount / count($values)) * 100);

    if ($pctDark >= 60) {
        $lightPattern = "Mostly dark ($pctDark% of readings) - room likely unlit much of the day";
    } elseif ($pctDark <= 20) {
        $lightPattern = "Mostly bright ($pctDark% dark readings) - good natural/artificial lighting";
    } else {
        $lightPattern = "Mixed lighting ($pctDark% dark readings)";
    }
}
$result['light_usage_pattern'] = $lightPattern;
$result['avg_light_raw'] = $avgLight;

// 4. Recommendation (ACTION-BASED)
$actions = [];

// Air quality logic
if ($poorAirEvents >= 10) {
    $actions[] = "ACTION: Turn ON ventilation system immediately (fan/exhaust).";
    $actions[] = "WARNING: Air quality is consistently poor today.";
} elseif ($poorAirEvents > 0) {
    $actions[] = "ACTION: Increase ventilation (open window or use fan).";
    $actions[] = "NOTE: Occasional air quality issues detected.";
}

// Lighting logic
if ($avgLight !== null) {
    if ($pctDark >= 60) {
        $actions[] = "ACTION: Turn ON room lights or improve natural lighting.";
        $actions[] = "TIP: Consider automatic lighting schedule (evening/day control).";
    } elseif ($pctDark <= 20) {

    } else {
        $actions[] = "ACTION: Adjust lighting schedule for consistency.";
    }
}

// Temperature logic (optional improvement)
$avgTemp = $avgTemp['avg_temp'] ?? null;
if ($avgTemp !== null) {
    if ($avgTemp >= 30) {
        $actions[] = "ACTION: Turn ON fan or cooling system (room is hot).";
    } elseif ($avgTemp <= 20) {
        $actions[] = "ACTION: Room is cool — reduce cooling usage if unnecessary.";
    }
}

$result['recommendation'] = implode(" ", $actions);

echo json_encode($result);
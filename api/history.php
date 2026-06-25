<?php
/*
  api/history.php
  Returns historical readings for charts/tables.
  GET /api/history.php?limit=50
*/

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require __DIR__ . '/../db.php';
$db = getDb();

$limit = isset($_GET['limit']) ? max(1, min(500, (int)$_GET['limit'])) : 50;
$deviceId = $_GET['device_id'] ?? null;
$stmt = $db->prepare("SELECT * FROM sensor_data WHERE device_id = ? ORDER BY created_at DESC LIMIT ?");

$stmt->bindValue(1, $deviceId, PDO::PARAM_STR);
$stmt->bindValue(2, $limit, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

// Return in chronological order (oldest first) so charts plot left-to-right correctly
echo json_encode(array_reverse($rows));

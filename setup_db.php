<?php
/*
  setup_db.php
  Run this ONCE to create the SQLite database and tables.
  Usage: php setup_db.php
  (Or just visit it once in the browser: http://localhost/projectSensor/setup_db.php)
*/

$dbFile = __DIR__ . '/sensor.db';
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
CREATE TABLE IF NOT EXISTS sensor_data (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    device_id TEXT NOT NULL,
    temperature REAL,
    humidity REAL,
    gas INTEGER,
    light INTEGER,
    status TEXT,
    alert_enabled INTEGER,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
");

$db->exec("
CREATE TABLE IF NOT EXISTS device_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    device_id TEXT NOT NULL UNIQUE,
    wifi_status TEXT,
    temp_threshold REAL DEFAULT 35,
    gas_threshold INTEGER DEFAULT 300,
    humidity_threshold REAL DEFAULT 40,
    light_threshold INTEGER DEFAULT 2800,
    upload_interval INTEGER DEFAULT 5000,
    alert_enabled INTEGER DEFAULT 1,
    fan_status TEXT DEFAULT 'OFF',
    settings_version INTEGER DEFAULT 1,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
");


echo "Database initialized at $dbFile\n";
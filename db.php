<?php
/*
  db.php
  Shared SQLite connection helper. Include this in any script that needs $db.
*/

function getDb() {
    static $db = null;
    if ($db === null) {
        $dbFile = __DIR__ . '/sensor.db';
        $db = new PDO('sqlite:' . $dbFile);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }
    return $db;
}

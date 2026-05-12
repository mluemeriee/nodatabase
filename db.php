<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/json_pdo.php';

/*
 * The application still uses the familiar $pdo variable, but storage is now
 * file-backed JSON in /data instead of a remote MySQL database.
 */
$pdo = new JsonPDO(envValue('JSON_DB_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'data'));

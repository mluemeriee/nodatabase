<?php

$actionMap = [
    'kick_member' => 'remove_student',
    'update_class' => 'update_settings',
];

if (isset($_POST['action'], $actionMap[$_POST['action']])) {
    $_POST['action'] = $actionMap[$_POST['action']];
}

$classId = trim($_POST['class_id'] ?? $_GET['class_id'] ?? $_GET['id'] ?? '');
if ($classId !== '') {
    $_GET['id'] = $classId;
}

require __DIR__ . '/class.php';

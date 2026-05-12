<?php
$classId = trim($_GET['class_id'] ?? $_GET['id'] ?? '');
$target = 'class.php';
if ($classId !== '') {
    $target .= '?id=' . urlencode($classId);
}

header('Location: ' . $target);
exit();

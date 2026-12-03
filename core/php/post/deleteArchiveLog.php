<?php
require_once("../class/core.php");
$core = new core();
require_once("../class/session.php");
$session = new session();
if(!$session->startSession())
{
	echo json_encode(array("error" => 14));
	exit();
}
if(!$session->validate())
{
	echo json_encode(array("error" => 18));
	exit();
}
require_once __DIR__.'/../class/logArchive.php';
$type = logArchive::type($_POST['type'] ?? null);
if ($type === null) {
    echo json_encode(['error' => 1074]);
    exit;
}
$directory = logArchive::directory($type);
$action = $_POST['actionType'] ?? 'single';
if ($directory === null || !in_array($action, ['single', 'all'], true)) {
    echo json_encode(['error' => 1074]);
    exit;
}
try {
    $lock = logArchive::lock($directory);
    try {
        $targets = $action === 'all' ? logArchive::names($directory) : [$_POST['file'] ?? null];
        $success = true;
        foreach ($targets as $name) {
            $success = logArchive::delete($directory, $name) && $success;
        }
        echo json_encode($success ? true : ['error' => 1074]);
    } finally {
        fclose($lock);
    }
} catch (RuntimeException $error) {
    echo json_encode(['error' => 1073]);
}

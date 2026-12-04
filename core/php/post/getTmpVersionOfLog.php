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
$entry = $directory === null ? null : logArchive::entry($directory, $_POST['file'] ?? null);
try {
    if ($entry === null) {
        throw new RuntimeException('Saved log is unavailable');
    }
    echo json_encode(logArchive::read($entry), JSON_THROW_ON_ERROR);
} catch (RuntimeException | JsonException $error) {
    echo json_encode(['error' => 1074]);
}

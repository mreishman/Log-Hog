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
$type = logArchive::type($_POST['type'] ?? $_POST['subFolder'] ?? null);
if ($type === null) {
    echo json_encode(['error' => 1074]);
    exit;
}
$directory = logArchive::directory($type, true);
$key = $_POST['key'] ?? null;
if ($directory === null || !is_string($key)) {
    echo json_encode(['error' => 1073]);
    exit;
}

$profile = $session->returnCurrentSelectedThemeAjax();
$config = settingsData::read(__DIR__.'/../../../local/'.$profile.'/conf/config.json', 'config');
$settings = array_replace(settingsData::defaults('config'), $config);
$limit = $type === 'history' ? $settings['saveTmpLogNum'] : $settings['saveArchiveLogNum'];
if ($type === 'archive' && $settings['saveArchiveLogLimit'] === 'false') {
    $limit = null;
}
try {
    $saved = logArchive::save($directory, $key, $_POST['log'] ?? null, $limit);
    echo json_encode($saved ? true : ['error' => 1073]);
} catch (RuntimeException | JsonException $error) {
    echo json_encode(['error' => 1073]);
}

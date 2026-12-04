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
$verifyFile = false;
if(isset($_POST['file']))
{
	$verifyFile = trim($_POST['file']);
}
$type = trim($_POST['type']);
$returnData = array(
	"success"		=> "false",
	"file"			=>	$verifyFile,
	"fileFound"		=>	"false",
	"actionSuccess"	=>	"true"
);
$currentSelectedTheme = $session->returnCurrentSelectedThemeAjax();
$baseUrl = "../../../local/".$currentSelectedTheme."/";
$config = settingsData::read($baseUrl.'conf/config.json', 'config');
require_once('../class/poll.php');
$poll = new poll();
foreach (($config['watchList'] ?? []) as $value)
{
	$path = $value["Location"] ?? null;
	$resolved = logPaths::resolve($path);
	if ($resolved === null)
	{
		continue;
	}
	$files = is_dir($resolved) ? $poll->getListOfFiles([
		"path" => $path,
		"filter" => $value["Pattern"],
		"response" => [],
		"recursive" => "false",
	]) : [$path];
	foreach ($files as $file)
	{
		if ($file !== $verifyFile && $type !== "clearAllLogs")
		{
			continue;
		}
		$resolvedFile = logPaths::file($file);
		if ($resolvedFile === null)
		{
			continue;
		}
		$returnData["fileFound"] = "true";
		$returnData["success"] = "true";
		if ($type === "deleteLog")
		{
			$success = logPaths::deleteFile($file);
		}
		else
		{
			$stream = @fopen($resolvedFile, "r+b");
			$success = $stream !== false && ftruncate($stream, 0);
			if ($stream !== false)
			{
				fclose($stream);
			}
			clearstatcache(true, $resolvedFile);
			$returnData['extra'] = filesize($resolvedFile);
		}
		if (!$success)
		{
			$returnData["actionSuccess"] = "false";
		}
		if ($type !== "clearAllLogs")
		{
			break 2;
		}
	}
}
echo json_encode($returnData);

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
$requested = $_POST["currentFolder"] ?? '';
$path = logPaths::resolve($requested);
$response = [];
$type = "none";
$image = "defaultRedErrorIcon";
$info = "";
if ($requested === '/' || $requested === '')
{
	foreach (logPaths::roots() as $root)
	{
		$response[$root] = [
			"type" => "folder",
			"filename" => $root,
			"image" => "defaultFolderIcon",
			"fullpath" => $root,
		];
	}
}
elseif ($path !== null && (is_dir($path) || is_file($path)))
{
	$type = is_dir($path) ? "Folder" : "File";
	if ($type === "Folder")
	{
		$filter = $_POST["filter"] ?? '$';
		$response = $core->getFileInfoFromDir([
			"path" => rtrim($requested, "/".DIRECTORY_SEPARATOR),
			"recursive" => $_POST["recursive"] ?? false,
			"filter" => is_string($filter) ? $filter : '$',
		], []);
	}
	$image = "default".$type.(!is_readable($path) ? "NR" : (!is_writable($path) ? "NW" : ""))."Icon";
	$info = $core->filePermsDisplay($path);
}
echo json_encode([
	"data" => $response,
	"orgPath" => is_string($requested) ? $requested : '',
	"img" => $image,
	"type" => strtolower($type),
	"fileInfo" => $info,
]);

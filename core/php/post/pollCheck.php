<?php
try
{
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
	$baseModifier = "../../../";
	$currentSelectedTheme = $session->returnCurrentSelectedThemeAjax();
	$baseUrl = $baseModifier."local/".$currentSelectedTheme."/";
	$config = settingsData::read($baseUrl.'conf/config.json', 'config');
	$defaultConfig = settingsData::defaults('config');
	$globalConfig = settingsData::read($baseModifier.'local/conf/globalConfig.json', 'globalConfig');
	$defaultGlobalConfig = settingsData::defaults('globalConfig');
	require_once('../configStatic.php');
	require_once('../class/poll.php');
	$poll = new poll();
}
catch (Exception $e)
{
	echo json_encode("error in file permissions");
	exit();
}

foreach (array("shellOrPhp", "watchList", "lineCountFromJS","sliceSize") as $varLoadLite)
{
	$$varLoadLite = $defaultConfig[$varLoadLite];
	if(isset($config[$varLoadLite]))
	{
		$$varLoadLite = $config[$varLoadLite];
	}
}

$response = array();
$responseFilelist = array();
$currentVersionPost = $configStatic["version"];
if(isset($_POST['currentVersion']))
{
	$currentVersionPost = $_POST['currentVersion'];
}
$fileDataPOST = null;
if(isset($_POST["fileData"]))
{
	$fileDataPOST = $_POST["fileData"];
}

if($configStatic['version'] != $currentVersionPost)
{
	echo json_encode(false);
	exit();
}
$currentTime = time();
$watchListFolder = array();
foreach($watchList as $key => $value)
{
	if($value["SaveGroup"] === "true")
	{
		continue;
	}
	$path = $value["Location"];
	$resolved = logPaths::resolve($path);
	if ($resolved === null)
	{
		continue;
	}
	$filter = $value["Pattern"];
	$fileData = json_decode($value["FileInformation"], true);
	if(is_dir($resolved))
	{
		$watchListFolder[$key] = $poll->getListOfFiles(array(
			"path" 			=> $path,
			"filter"		=> $filter,
			"response"		=> array(),
			"recursive"		=> $value["Recursive"],
			"data"			=> $fileData
		));
		if($value["AutoDeleteFiles"] !== "")
		{
			foreach ($watchListFolder[$key] as $file)
			{
				$resolvedFile = logPaths::file($file);
				if ($resolvedFile === null)
				{
					continue;
				}
				$boolToDelete = true;
				if(isset($fileData[$file]))
				{
					if($fileData[$file]["Delete"] === "true")
					{
						$boolToDelete = false;
					}
				}
				if($boolToDelete)
				{
					if(round(($currentTime-filemtime($resolvedFile))/86400) > (int)$value["AutoDeleteFiles"] && logPaths::deleteFile($file))
					{
						$keyInSubArray = array_search($file, $watchListFolder[$key]);
						unset($watchListFolder[$key][$keyInSubArray]);
					}
				}
			}
		}
		$responseFilelist = array_merge($responseFilelist, $watchListFolder[$key]);
	}
	elseif(is_file($resolved))
	{
		$responseFilelist[] =  $path;
	}
}

foreach ($responseFilelist as $file)
{
	$resolvedFile = logPaths::file($file);
	if ($resolvedFile === null)
	{
		continue;
	}
	$currentFileSize = $poll->getFileSize($resolvedFile, $shellOrPhp);
	$response[$file]["size"] = $currentFileSize;
	$responseFileLineCount = -1;
	if($lineCountFromJS === "false")
	{
		if($fileDataPOST !== null && isset($fileDataPOST[$file]) && $fileDataPOST[$file]["size"] === $currentFileSize)
		{
			$responseFileLineCount = $fileDataPOST[$file]["lineCount"];
		}
		else
		{
			$responseFileLineCount = $poll->getLineCount($resolvedFile, $shellOrPhp);
		}
	}
	$response[$file]["lineCount"] = $responseFileLineCount;
	$response[$file]["sliceSize"] = $sliceSize;
	if($fileDataPOST !== null && isset($fileDataPOST[$file]) && isset($fileDataPOST[$file]["sliceSize"]))
	{
		$response[$file]["sliceSize"] = $fileDataPOST[$file]["sliceSize"];
	}
	$found = false;
	$keyFound = "";
	foreach ($watchList as $key => $value)
	{
		if($value["Location"] === $file)
		{
			$keyFound = $key;
			$found = true;
			break;
		}
	}

	if($found) //this is a file that is set in watchlist, use that info
	{
		$response[$file]["ExcludeTrim"] = $watchList[$keyFound]["ExcludeTrim"];
		$response[$file]["Name"] = $watchList[$keyFound]["Name"];
		$response[$file]["AlertEnabled"] = $watchList[$keyFound]["AlertEnabled"];
		$response[$file]["Group"] = $watchList[$keyFound]["Group"];
		$response[$file]["GrepFilter"] = $watchList[$keyFound]["GrepFilter"];
		continue;
	}
	foreach ($watchListFolder as $key => $value)
	{
		$found = false;
		foreach ($value as $fileInner)
		{
			if($fileInner === $file)
			{
				$found = true;
				break;
			}
		}
		if($found)
		{
			$response[$file]["ExcludeTrim"] = $watchList[$key]["ExcludeTrim"];
			$response[$file]["Name"] = "";
			$response[$file]["AlertEnabled"] = $watchList[$key]["AlertEnabled"];
			$response[$file]["GrepFilter"] = "";
			$response[$file]["Group"] = $watchList[$key]["Group"];

			$filesInFolderData = json_decode($watchList[$key]["FileInformation"], true);
			if(isset($filesInFolderData[$file])) //this file is in that folder, use that info
			{
				$dataToUse = $filesInFolderData[$file];
				$response[$file]["ExcludeTrim"] = $dataToUse["Trim"];
				$response[$file]["Name"] = $dataToUse["Name"];
				if($watchList[$key]["AlertEnabled"] !== "false")
				{
					$response[$file]["AlertEnabled"] = $dataToUse["Alert"];
				}
				if(isset($dataToUse["GrepFilter"]))
				{
					$response[$file]["GrepFilter"] = $dataToUse["GrepFilter"];
				}
			}
			break;
		}
	}
}
echo json_encode($response);

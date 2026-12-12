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
$baseModifier = "../../../";
$currentSelectedTheme = $session->returnCurrentSelectedThemeAjax();
$baseUrl = $baseModifier."local/".$currentSelectedTheme."/";
$config = settingsData::read($baseUrl.'conf/config.json', 'config');
$defaultConfig = settingsData::defaults('config');
require_once('../configStatic.php');
require_once('../class/poll.php');
$poll = new poll();

$varsLoadLite = array("logTrimOn", "logSizeLimit","logTrimType","TrimSize","enableLogging","buffer","sliceSize","lineCountFromJS","showErrorPhpFileOpen","moduleDisabledList","logFormatFileEnable","logFormatFileLinePadding","logFormatFilePermissions","filePathAlternatives","filePathViewAlternatives");

foreach ($varsLoadLite as $varLoadLite)
{
	$$varLoadLite = $defaultConfig[$varLoadLite];
	if(array_key_exists($varLoadLite, $config))
	{
		$$varLoadLite = $config[$varLoadLite];
	}
}

$arrayOfDisabledModules = json_decode($moduleDisabledList, true);

$logSizeLimit = intval($logSizeLimit);

$modifier = "lines";
if($logTrimType == 'size')
{
	$modifier = $TrimSize;
	$logSizeLimit = $poll->convertToSize($TrimSize, $logSizeLimit);
}

$filePathAlternativesArray = json_decode($filePathAlternatives, true);
$sortedFilePathAlternativesArray = [];
$arrayToAdd = [];
if(is_array($filePathAlternativesArray) && !empty($filePathAlternativesArray))
{
	$toggle = false;
	foreach($filePathAlternativesArray as $jsonData)
	{
		$arrayToAdd[] = $jsonData["value"];
		if($toggle)
		{
			$sortedFilePathAlternativesArray[] = $arrayToAdd;
			$arrayToAdd = [];
		}
		$toggle = !$toggle;
	}
}

$filePathViewAlternativesArray = json_decode($filePathViewAlternatives, true);
$sortedFilePathViewAlternativesArray = [];
$arrayToAdd = [];
if(is_array($filePathViewAlternativesArray) && !empty($filePathViewAlternativesArray))
{
	$toggle = false;
	foreach($filePathViewAlternativesArray as $jsonData)
	{
		$arrayToAdd[] = $jsonData["value"];
		if($toggle)
		{
			$sortedFilePathViewAlternativesArray[] = $arrayToAdd;
			$arrayToAdd = [];
		}
		$toggle = !$toggle;
	}
}

$arrayToUpdate = array();
$response = array();

if(isset($_POST['arrayToUpdate']))
{
	$arrayToUpdate = $_POST['arrayToUpdate'];
	foreach($arrayToUpdate as $path => $pathData)
	{
		try
		{
			$requestedSlice = filter_var($pathData["sliceSize"] ?? null, FILTER_VALIDATE_INT, [
				'options' => ['min_range' => 1],
			]);
			$localSliceSize = $requestedSlice === false ? max(1, (int) $sliceSize) : $requestedSlice;
			$time_start = microtime(true);
			$lineCount = "---";
			$filename = logPaths::file($path);
			if ($filename === null)
			{
				$dataVar = "Error - File does not exist";
			}
			elseif(!is_readable($filename))
			{
				$dataVar = "Error - File is not Readable";
			}
			elseif(filesize($filename) === 0)
			{
				$dataVar = "This file is empty. This should not be displayed.";
			}
			else
			{
				//trim file
				if($logTrimOn == "true" && $pathData["ExcludeTrim"] === "false")
				{
					if($logTrimType == 'lines')
					{
						$poll->trimLogLine($filename, $logSizeLimit,$buffer, $showErrorPhpFileOpen);
					}
					elseif($logTrimType == 'size') //compair to trimsize value
					{
						$poll->trimLogSize($filename, $logSizeLimit,$buffer, $showErrorPhpFileOpen);
					}

					if($lineCountFromJS === "false")
					{
						$lineCount = $poll->getLineCount($filename);
					}
				}
				//poll logic
				if($pathData["GrepFilter"] == "")
				{
					$dataVar =  $poll->tail($filename, $localSliceSize);
				}
				else
				{
					$dataVar = $poll->tailWithGrep($filename, $localSliceSize, $pathData["GrepFilter"]);
				}
			}
			$dataVar = htmlentities($dataVar);
			if(!in_array('advancedLogFormatEnabled', $arrayOfDisabledModules) && $logFormatFileEnable === "true")
			{
				//try and get file path and file lines
				$arrayOfFiles = array();
				$tmpLog = explode(PHP_EOL, $dataVar);
				foreach ($tmpLog as $tmpLogLine)
				{
					//check for line here, add file path to array if there
					preg_match_all('/(in|at) (.?)([\/]+)((([^&\r\n\t:]*)(on line))|(([^&\r\n\t]*)(\D:\d)))(.?)(\d{1,10})/', $tmpLogLine, $matches);
					if(count($matches) > 0)
					{
						foreach($matches as $filePaths)
						{
							if(!isset($filePaths[0]))
							{
								continue;
							}
							foreach($filePaths as $filePath)
							{
								preg_match('/(in|at) (.?)([\/]+)([^&\r\n\t]*)(\D:\d)(.?)(\d{1,10})/', $filePath, $match);
								$type = 1;
								if(count($match) < 1)
								{
									preg_match('/(in|at) (.?)([\/]+)([^&\r\n\t:]*)(on line)(.?)(\d{1,10})/', $filePath, $match);
									$type = 2;
								}
								if(count($match) < 1)
								{
									continue;
								}
								if(!isset($arrayOfFiles[$match[0]]))
								{
									$fileData = "Error - File Not Found";
									if($type === 1)
									{
										//this one is \D:\d match
										$lastPartOfFile = explode(":", $match[5]);
										$fileName = trim($match[3].$match[4].$lastPartOfFile[0]);
										$match[7] = $match[6] . $match[7];
										if(count($lastPartOfFile) > 1)
										{
											$match[7] = $lastPartOfFile[1].$match[7];
										}
									}
									else
									{
										$fileName = trim($match[3].$match[4]);
										$match[7] = $match[6] . $match[7];
									}
									$originalFileName = $fileName;
									$resolvedFile = logPaths::file($fileName);
									//this one is on line match
									if ($resolvedFile === null)
									{
										//try one of the alternitive paths
										if(!empty($sortedFilePathAlternativesArray))
										{
											foreach($sortedFilePathAlternativesArray as $pathToTest)
											{
												if(strpos($fileName, $pathToTest[0]) !== false)
												{
													$possibleNewPath = str_replace($pathToTest[0], $pathToTest[1], $fileName);
													if (($candidate = logPaths::file($possibleNewPath)) !== null)
													{
														$resolvedFile = $candidate;
													}
												}
											}
										}
									}
									if ($resolvedFile !== null)
									{
										$fileData = "Error - File Not Readable";
										if(is_readable($resolvedFile))
										{
											$linePadding = $logFormatFileLinePadding;
											$totalPading = $linePadding * 2;
											$currentLine = intval($match[7]) - $linePadding;
											if($currentLine < 0)
											{
												$totalPading = $totalPading + $currentLine;
												$currentLine = 0;
											}
											$totalPading++;
											$lineCountLocal = $poll->getLineCount($resolvedFile);
											//check to see if line is greater than file length
											$fileData = "Error - File Changed, line no longer in file";
											if($lineCountLocal >= $currentLine)
											{
												$fileData = $poll->readLines($resolvedFile, max(0, $currentLine - 1), $totalPading);
											}
										}
									}
									$permissions = "";
									if ($resolvedFile !== null && ($logFormatFilePermissions === "always" || ($logFormatFilePermissions === "sometimes" && strpos($fileData, "Permission denied") > -1)))
									{
										$permissions = $core->filePermsDisplay($resolvedFile);
									}

									$displayPath = html_entity_decode($originalFileName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
									$visibleFileName = $displayPath;
									if(!empty($sortedFilePathViewAlternativesArray))
									{
										foreach($sortedFilePathViewAlternativesArray as $pathToTest)
										{
											if(strpos($displayPath, $pathToTest[0]) !== false)
											{
												$visibleFileName = str_replace($pathToTest[0], $pathToTest[1], $displayPath);
												break;
											}
										}
									}

									//found a match, add to thing
									$arrayOfFiles[$match[0]] = array(
										"pregMatchData"		=>	$match,
										"fileData"			=>	$fileData,
										"fileName"			=>	$originalFileName,
										"visibleFileName"	=>	$visibleFileName,
										"permissions"		=>	$permissions
									);
								}
							}
						}	
					}
					
				}
				$response[$path]["fileData"] = $arrayOfFiles;
			}
			$response[$path]["data"] = "";
			if($enableLogging != "false")
			{
				$time = (microtime(true) - $time_start)*1000;
				$response[$path]["data"] = " Limit: ".$logSizeLimit."(".($logSizeLimit+$buffer).") ".$modifier." | Line Count: ".$lineCount." | Time: ".round($time);
			}
			$response[$path]["lineCount"] = $lineCount;
			$response[$path]["log"] = $dataVar;
		}
		catch (Exception $e)
		{
			$response[$path]["log"] = "Error - ".$e." ";
			$response[$path]["data"] = " Limit: ".$logSizeLimit."(".($logSizeLimit+$buffer).") ".$modifier." | Line Count: --- | Time: ---";
			$response[$path]["lineCount"] = "---";
		}
	}
}
echo json_encode($response);

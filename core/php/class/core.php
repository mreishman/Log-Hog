<?php
require_once __DIR__ . '/settingsData.php';
require_once __DIR__ . '/logPaths.php';
class core
{
	protected $moduleList = [];

	public function clean_url($url)
	{
	    $parts = parse_url($url);
	    return $parts['path'];
	}

	public function baseURL()
	{
		$tmpFuncBaseURL = "";
		$boolBaseURL = file_exists($tmpFuncBaseURL."error.php");
		while(!$boolBaseURL)
		{
			$tmpFuncBaseURL .= "../";
			$boolBaseURL = file_exists($tmpFuncBaseURL."error.php");
		}
		return $tmpFuncBaseURL;
	}

	public function loadSpecificVar($default, $custom, $configLookFor)
	{
		$currentTheme = $default[$configLookFor];
		if(isset($custom[$configLookFor]))
		{
			$currentTheme = $custom[$configLookFor];
		}
		return $currentTheme;
	}

	public function echoErrorJavaScript($urlPath, $mainMessage, $errorNumber)
	{
		$urlPath .= 'error.php?'.http_build_query(['error' => $errorNumber, 'page' => $mainMessage]);
		echo '<script>window.location.href = '.json_encode($urlPath, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';</script>';
		exit();
	}

	public function logWindowLayout($layout): ?string
	{
		return is_string($layout) && preg_match('/\A[1-3]x[1-3]\z/', $layout) ? $layout : null;
	}

	public function loadCSS($base, $baseUrl, $version)
	{
		$stringToReturn = "<link rel=\"stylesheet\" type=\"text/css\" href=\"".$baseUrl."template/theme.css?v=".$version."\">";
		$stringToReturn .= "<link rel=\"stylesheet\" type=\"text/css\" href=\"".$base."core/template/base.css?v=".$version."\">";
		return $stringToReturn;
	}

	public function getCookieRedirect()
	{
		$path = $_COOKIE["locationRedirectLogHogUpgrade"] ?? null;
		return $this->isLocalUpgradePath($path) ? $path : "../../../";
	}

	public function setCookieRedirect()
	{
		$path = $_SERVER['REQUEST_URI'] ?? null;
		if (!$this->isLocalUpgradePath($path))
		{
			return;
		}
		// Share the return destination across the app's setup and upgrade directories.
		$depth = 1 + substr_count($this->baseURL(), '../');
		$appPath = rtrim(dirname($_SERVER['SCRIPT_NAME'], $depth), '/').'/';
		setcookie("locationRedirectLogHogUpgrade", $path, [
			'expires' => time() + 3600,
			'path' => $appPath,
			'httponly' => true,
			'samesite' => 'Lax',
			'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
		]);
	}

	private function isLocalUpgradePath($path): bool
	{
		if (!is_string($path) || !str_starts_with($path, '/') || str_contains($path, '\\')
			|| preg_match('/[\x00-\x20\x7f]/', $path))
		{
			return false;
		}
		$decodedPath = rawurldecode(substr($path, 0, strcspn($path, '?#')));
		return !str_starts_with($decodedPath, '//') && !str_contains($decodedPath, '\\')
			&& !preg_match('/[\x00-\x1f\x7f]/', $decodedPath);
	}

	public function filePermsDisplay($key)
	{
		$info = "u---------";
		if(file_exists($key))
		{
			$info = $this->returnActualFilePerms($key);
		}
		return $info;
	}

	private function returnActualFilePerms($key)
	{
		$perms  =  fileperms($key);

		switch ($perms & 0xF000)
		{
		    case 0xC000: // socket
		        $info = 's';
		        break;
		    case 0xA000: // symbolic link
		        $info = 'l';
		        break;
		    case 0x8000: // regular
		        $info = 'f';
		        break;
		    case 0x6000: // block special
		        $info = 'b';
		        break;
		    case 0x4000: // directory
		        $info = 'd';
		        break;
		    case 0x2000: // character special
		        $info = 'c';
		        break;
		    case 0x1000: // FIFO pipe
		        $info = 'p';
		        break;
		    default: // unknown
		        $info = 'u';
		}

		$filePermsArray = array(
			"Owner" => array(
				"Read"		=> array(
					"Boolval"	=> ($perms & 0x0100)
				),
				"Write"		=> array(
					"Boolval"	=>	($perms & 0x0080)
				),
				"Execute"	=> array(
					"Boolval"	=>	($perms & 0x0040),
					"Boolval2"	=>	($perms & 0x0800)
				)
			),
			"Group" => array(
				"Read"		=> array(
					"Boolval"	=> ($perms & 0x0020)
				),
				"Write"		=> array(
					"Boolval"	=>	($perms & 0x0010)
				),
				"Execute"	=> array(
					"Boolval"	=>	($perms & 0x0008),
					"Boolval2"	=>	($perms & 0x0400)
				)
			),
			"Owner" => array(
				"Read"		=> array(
					"Boolval"	=> ($perms & 0x0004)
				),
				"Write"		=> array(
					"Boolval"	=>	($perms & 0x0002)
				),
				"Execute"	=> array(
					"Boolval"	=>	($perms & 0x0001),
					"Boolval2"	=>	($perms & 0x0200)
				)
			),
		);

		foreach ($filePermsArray as $key => $value)
		{
			$info .= $this->evaluateBool(
				$value["Read"]["Boolval"],
				"r",
				"-"
			);
			$info .= $this->evaluateBool(
				$value["Write"]["Boolval"],
				"w",
				"-"
			);
			$info .= $this->evaluateBool(
				$value["Execute"]["Boolval"],
				$this->evaluateBool(
					$value["Execute"]["Boolval2"],
					"s",
					"x"
				),
				$this->evaluateBool(
					$value["Execute"]["Boolval2"],
					"S",
					"-"
				)
			);
		}
		return $info;
	}

	private function evaluateBool($boolVal, $trueVal, $falseVal)
	{
		if($boolVal)
		{
			return $trueVal;
		}
		return $falseVal;
	}

	public function getFileTime($filePath, $default)
	{
		$basePath = $this->baseURL();
		if(file_exists($basePath . $filePath))
		{
			$returnValue = filemtime($basePath . $filePath);
			if($returnValue) //can be false
			{
				return $returnValue;
			}
		}
		return $default;
	}

	public function getScript($filePath)
	{
		echo "<script src=\"" . $filePath['filePath'] . "?v=" . $this->getFileTime($filePath['baseFilePath'], $filePath['default']) . "\"></script>";
	}

	public function getScripts($filePathArr)
	{
		foreach ($filePathArr as $filePath)
		{
			$this->getScript($filePath);
		}
	}

	public function putIntoCorrectJSFormat($keyKey, $keyValue, $value, $defineVar = true)
	{
		$stringToReturn = "";
		if($defineVar)
		{
			$stringToReturn .= " var ";
		}
		if(is_string($value))
		{
			return $stringToReturn .$keyKey." = '".trim(preg_replace('/\s\s+/', ' ', $keyValue))."';";
		}

		if(is_array($value))
		{
			return $stringToReturn .$keyKey." = ".json_encode($keyValue).";";
		}

		return $stringToReturn .$keyKey." = ".trim(preg_replace('/\s\s+/', ' ', $keyValue)).";";
	}

	public function generateImage($imageArray, $customConfig)
	{
		$currentImgVersion = strtotime("now");
		if(isset($imageArray["version"]))
		{
			$currentImgVersion = $imageArray["version"];
		}
		$image = "<img ";
		if(isset($customConfig["data-id"]))
		{
			$image .=  " data-id=\"".$customConfig["data-id"]."\" ";
		}
		if(isset($customConfig["data-src"]))
		{
			if(is_array($customConfig["data-src"]))
			{
				$image .=  " data-src=\"";
				if(isset($customConfig["srcModifier"]))
				{
					$image .= $customConfig["srcModifier"];
				}
				$image .= $customConfig["data-src"]["src"] . "?v=" . $currentImgVersion."\" ";
				if(!isset($customConfig["title"]) && isset($customConfig["data-src"]["title"]))
				{
					$image .=  " data-title=\"".$customConfig["data-src"]["title"]."\" ";
				}
				if(!isset($customConfig["alt"]) && isset($customConfig["data-src"]["alt"]))
				{
					$image .=  " data-alt=\"".$customConfig["data-src"]["alt"]."\" ";
				}
			}
			else
			{
				$image .=  " data-src=\"";
				if(isset($customConfig["srcModifier"]))
				{
					$image .= $customConfig["srcModifier"];
				}
				$image .= $customConfig["data-src"]."\" ";
			}
		}
		if(isset($customConfig["id"]))
		{
			$image .=  " id=\"".$customConfig["id"]."\" ";
		}
		if(isset($customConfig["class"]))
		{
			$image .= " class=\"".$customConfig["class"]."\" ";
		}
		$image .= " src=\"";
		if(isset($customConfig["srcModifier"]))
		{
			$image .= $customConfig["srcModifier"];
		}
		$image .= $imageArray["src"] . "?v=" . $currentImgVersion . "\" ";
		if(isset($customConfig["alt"]))
		{
			if($customConfig["alt"] !== null)
			{
				$image .= " alt=\"".$customConfig["alt"]."\" ";
			}
		}
		else
		{
			$image .= " alt=\"".$imageArray["alt"]."\" ";
		}
		if(isset($customConfig["title"]))
		{
			if($customConfig["title"] !== null)
			{
				$image .= " title=\"".$customConfig["title"]."\" ";
			}
		}
		else
		{
			$image .= " title=\"".$imageArray["title"]."\" ";
		}
		if(isset($customConfig["style"]))
		{
			$image .= " style=\"".$customConfig["style"]."\" ";
		}
		if(isset($customConfig["height"]))
		{
			$image .= " height=\"".$customConfig["height"]."\" ";
		}
		if(isset($customConfig["width"]))
		{
			$image .= " width=\"".$customConfig["width"]."\" ";
		}
		$image .= " >";
		return $image;
	}

	public function getFileInfoFromDir($data, $response)
	{
		$path = $data["path"];
		$directory = logPaths::resolve($path);
		$recursive = $data["recursive"];
		$filter = $data["filter"];
		if($directory === null || !is_dir($directory) || !is_readable($directory))
		{
			return $response;
		}
		$scannedDir = scandir($directory);
		if(!is_array($scannedDir))
		{
			$scannedDir = array($scannedDir);
		}
		$files = array_diff($scannedDir, array('..', '.'));
		if($files)
		{
			foreach($files as $k => $filename)
			{
				$fullPath = $path;
				if($path != "/")
				{
					$fullPath .= DIRECTORY_SEPARATOR;
				}
				$fullPath .= $filename;
				$resolved = logPaths::resolve($fullPath);
				if ($resolved === null)
				{
					continue;
				}
				if(is_dir($resolved))
				{
					$subImg = "defaultFolderIcon";
					if(!is_readable($resolved))
					{
						$subImg = "defaultFolderNRIcon";
					}
					elseif(!is_writeable($resolved))
					{
						$subImg = "defaultFolderNWIcon";
					}
					$response[$fullPath] = array(
						"type"		=>	"folder",
						"filename"	=>	$filename,
						"image"		=>	$subImg,
						"fullpath"	=>	$fullPath
					);
					if($recursive === "true" && !is_link($fullPath))
					{
						$response = $this->getFileInfoFromDir(
							array(
								"path"		=>	$fullPath,
								"recursive"	=>	$recursive,
								"filter"	=>	$filter
							),
							$response
						);
					}
				}
				elseif(preg_match('/' . $filter . '/S', $filename) && is_file($resolved))
				{
					$subImg = "defaultFileIcon";
					if(!is_readable($resolved))
					{
						$subImg = "defaultFileNRIcon";
					}
					elseif(!is_writeable($resolved))
					{
						$subImg = "defaultFileNWIcon";
					}
					$response[$fullPath] = array(
						"type"		=>	"file",
						"filename"	=>	$filename,
						"image"		=>	$subImg,
						"fullpath"	=>	$fullPath
					);
				}
			}
		}
		return $response;
	}

	public function getModules($moduleDisabledList)
	{
		if(!empty($this->moduleList))
		{
			return $this->moduleList;
		}

		$arrayOfDisabledModules = json_decode($moduleDisabledList, true);

		$modulesList = [];
		$baseUrl = $this->baseURL();
		$moduleFolders = array_diff(scandir($baseUrl . "Modules/"), array('..', '.'));
		foreach($moduleFolders as $moduleFolder)
		{
			$moduleDir = $baseUrl . "Modules/" . $moduleFolder;
			if(is_dir($moduleDir))
			{
				$filePath = $moduleDir . "/module.json";
				if(file_exists($filePath))
				{
					$moduleData =  json_decode(file_get_contents($filePath), true);
					$modulesList[] = array(
						"key"		=> $moduleData["key"],
						"name"		=> $moduleData["name"],
						"id"		=> $moduleData["key"],
						"enabled"	=> (!in_array($moduleData["key"], $arrayOfDisabledModules)),
						"path"		=> "Modules/" . $moduleFolder
					);
				}
			}
		}

		$this->moduleList = $modulesList;
		return $this->moduleList;
	}
}

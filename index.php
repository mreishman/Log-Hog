<?php
require_once("core/php/class/core.php");
$core = new core();
require_once("core/php/class/errorCheck.php");
$errorCheck = new errorCheck();
require_once("core/php/class/session.php");
$session = new session();
if(!$session->startSession())
{
	$core->echoErrorJavaScript("", "", 14);
}
$currentPage = "index.php";
$errorCheck->checkIfFilesExist(
	array("core/conf/config.php","core/php/configStatic.php","core/php/loadVars.php","core/php/loadVarsToJs.php","core/js/jquery.js","core/php/customCSS.php","core/php/template/popup.php","core/js/main.js","setup/setupProcessFile.php","error.php"),
	 "",
	 $currentPage);
$errorCheck->checkIfFilesAreReadable(
	array("core/conf/config.php","core/php/configStatic.php","core/php/loadVars.php","core/php/loadVarsToJs.php","core/js/jquery.js","core/php/customCSS.php","core/php/template/popup.php","core/js/main.js","setup/setupProcessFile.php","error.php"),
	 "",
	 $currentPage);
require_once("core/php/class/settings.php");
$settings = new settings();
$core->setCookieRedirect();
$currentSelectedTheme = $session->returnCurrentSelectedTheme();
$baseUrl = "local/".$currentSelectedTheme."/";
$varTemplateSrcModifier = "";
if(!settingsData::exists($baseUrl.'conf/config.json'))
{
	require_once("setup/setupProcessFile.php");
	if($setupProcess !== "finished")
	{
		if($setupProcess === 'preStart')
		{
			header('Location: setup/welcome.php', true, 302);
			exit();
		}
	}
}
$config = settingsData::read($baseUrl.'conf/config.json', 'config');
$defaultConfig = settingsData::defaults('config');
$defaultGlobalConfig = settingsData::defaults('globalConfig');

if(settingsData::exists('local/conf/globalConfig.json'))
{
	$globalConfig = settingsData::read('local/conf/globalConfig.json', 'globalConfig');
}
else
{
	$globalConfig = array();
}
$currentTheme = $core->loadSpecificVar($defaultConfig, $config, "currentTheme");
$defaultSettingsDir = 'core/Themes/'.$currentTheme."/defaultSetting.json";
if(is_dir('local/Themes/'.$currentTheme))
{
	$defaultSettingsDir = 'local/Themes/'.$currentTheme."/defaultSetting.json";
}
$themeDefaultSettings = settingsData::read($defaultSettingsDir, 'themeDefaultSettings');
require_once('core/php/configStatic.php');
require_once('core/php/loadVars.php');
require_once('core/php/loadVarsToJs.php');
$settingsUrlModifier = "";
require_once("core/php/defaultConfData.php");
require_once('core/php/defaultLogSidebarData.php');
require_once('core/php/defaultIndexHeaderData.php');

/* USED IN ABOUT PAGE (template/about.php) */
$otherPageImageModifier = "";
/* Override window config if multi log is disabled */
$windowLayoutOptions = array_column($arrayOfwindowConfigOptions, 'value');
$currentSessionValue = $core->logWindowLayout($windowConfig) ?? '1x1';
$lastSessionLogArray = null;
if($logLoadPrevious === "true" && is_string($_COOKIE["windowConfig"] ?? null))
{
	$savedLayout = $core->logWindowLayout(json_decode($_COOKIE["windowConfig"]));
	if($savedLayout !== null)
	{
		$currentSessionValue = $savedLayout;
		$savedPanes = $_COOKIE["logDisplayArray"] ?? null;
		$panes = is_string($savedPanes) ? json_decode($savedPanes, true) : null;
		[$rows, $columns] = explode('x', $savedLayout);
		if(is_array($panes) && array_is_list($panes) && count($panes) <= $rows * $columns)
		{
			$lastSessionLogArray = $panes;
			foreach($panes as $pane)
			{
				if(!is_array($pane) || !array_key_exists('id', $pane)
					|| ($pane['id'] !== null && !is_string($pane['id']))
					|| !is_bool($pane['scroll'] ?? null) || !is_bool($pane['pin'] ?? null))
				{
					$lastSessionLogArray = null;
					break;
				}
			}
		}
	}
}
if(in_array('enableMultiLog', $arrayOfDisabledModules))
{
	$windowConfig = "1x1";
	$currentSessionValue = $windowConfig;
	if($lastSessionLogArray !== null)
	{
		$lastSessionLogArray = array_slice($lastSessionLogArray, 0, 1);
	}
}
$windowDisplayConfig = explode("x", $currentSessionValue);
/* Used for full screen menu */
$externalLinkImage = $core->generateImage(
	$arrayOfImages["loadingImg"],
	$imageConfig = array(
		"height"	=>	"15px",
		"class"		=>	"mainMenuImage",
		"style"		=>	"margin-bottom: -10px;",
		"data-src"	=>  $arrayOfImages["externalLink"]
		)
	);
$needRefresh = $core->generateImage(
	$arrayOfImages["loadingImg"],
	$imageConfig = array(
		"height"	=>	"15px",
		"class"		=>	"mainMenuImage",
		"style"		=>	"margin-bottom: -10px;",
		"title"		=>	"Refresh Required",
		"data-src"	=>  $arrayOfImages["refresh"]
		)
	);
?>
<!doctype html>
<head>
	<title>Log Hog | Index</title>
	<link rel="icon" type="image/png" href="core/img/favicon.png" />
	<link rel="stylesheet" type="text/css" href="core/template/load.css?v=<?php echo $core->getFileTime("core/template/load.css",$configStatic["version"]);?>">
	<script type="text/javascript">
		var baseUrl = "<?php echo $baseUrl;?>";
		var Rightclick_ID_list = [];
		var lastSessionLogArray = <?php echo json_encode($lastSessionLogArray, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
	</script>
	<?php $core->getScripts(
		array(
			array(
				"filePath"		=> "core/js/lazyLoadImg.js",
				"baseFilePath"	=> "core/js/lazyLoadImg.js",
				"default"		=> $configStatic["version"]
			),
			array(
				"filePath"		=> "core/js/jquery.js",
				"baseFilePath"	=> "core/js/jquery.js",
				"default"		=> $configStatic["version"]
			),
			array(
				"filePath"		=> "core/js/indexJs.js",
				"baseFilePath"	=> "core/js/indexJs.js",
				"default"		=> $configStatic["version"]
			)
		)
	); ?>
	<?php require_once("core/php/indexJsObjectCreator.php"); ?>
</head>
<body>
	<span id="mainContent" style="display: none;"  >
		<?php
		require_once("core/php/customCSS.php");
		require_once("core/php/customIndexCSS.php");
		?>
		<div <?php if($enablePollTimeLogging == "false"){ echo "style = 'display: none;'";} ?> id="loggTimerPollStyle" class="noticeBar">
			<span id="loggingTimerPollRate" >### MS /<?php echo $pollingRate; ?> MS</span> | <span id="loggSkipCount" >0</span>/<?php echo $pollForceTrue; ?> | <span id="loggAllCount" >0</span>/<?php echo $pollRefreshAll; ?>
		</div>
			<div id="noticeBar" class="noticeBar" style="display: none;" >
				<span id="connectionNotice">
					Notice  - <?php echo ($pollForceTrue * 2); ?> poll requests have failed. Please check server connectivity or refresh page.
				</span>
				<span id="connectionWarning">
					Warning - <?php echo ($pollForceTrue * 4); ?> poll requests have failed. Please check server connectivity or refresh page.
				</span>
			</div>
		<div id="inlineNotifications" class="inlineNotificationsClass" ></div>
		<div style="overflow: hidden; display: block;">
			<?php require_once("core/php/template/indexHeader.php"); ?>
			<div class="backgroundForMenus" id="menu" style="position: absolute; display: none;"></div>
			<span id="stars" style="display: block;" ></span>
			<span id="stars2" style="display: block;" ></span>
			<span id="stars3" style="display: block;" ></span>
		</div>
		<div id="popupSelectContainer" class="backgroundForMenus addBorder menu"  style="display: none;"></div>
		<div style="display: inline-block; position: absolute; top: 0; left: 0; z-index: 5;" >
			<div id="notificationIcon">
				<span onclick="toggleNotifications();" id="notificationBadge"></span>
			</div>
			<div id="historyDropdown" class="dropdownMenu" >
				<div class="notificationTriangle"></div>
			</div>
		</div>
		<div id="main">
			<div id="settingsSideBar" class="fullScreenMenuLeftSidebar">
				<?php require_once('core/php/template/settingsSideBar.php'); ?>
			</div>
			<table id="log" cellspacing="0" cellpadding="0">
				<tbody><tr><td></td></tr></tbody>
			</table>
			<div id="firstLoad"></div>
			<div id="noLogToDisplay" class='errorMessageLog errorMessageGreenBG' style="display: none; margin-top: 2%;" > There are currently no logs to display. </div>
			<div id="moreInfoSideBar" class="fullScreenMenuLeftSidebar" style="display: none;"></div>
		</div>
		<div id="storage">
			<?php
				readfile('core/html/indexStorage.html');
				require_once('core/php/template/indexStorage.php');
			?>
		</div>
		<div id="fullScreenMenu" class="smallBlur" style="display: none;">
			<?php require_once('core/php/template/fullScreenMenu.php'); ?>
		</div>

		<form id="localLayout" style="display: none;" >
			<?php include("core/php/template/logLayoutInner.php"); ?>
		</form>
		<script>

			<?php //needs to be moved out of index at some point
			if(!(in_array('rightClickMenuEnable', $arrayOfDisabledModules))): ?>
				if(document.getElementById('deleteImage'))
				{
					Rightclick_ID_list.push('deleteImage');
				}
				if(document.getElementById('pauseImage'))
				{
					Rightclick_ID_list.push('pauseImage');
				}
				if(document.getElementById('notificationBadge'))
				{
					Rightclick_ID_list.push('notificationBadge');
				}
				if(document.getElementById("notificationCount"))
				{
					Rightclick_ID_list.push('notificationCount');
				}
				if(document.getElementById("searchFieldInput"))
				{
					Rightclick_ID_list.push('searchFieldInput');
				}
				<?php
			endif;
			echo "var colorArrayLength = ".count($currentSelectedThemeColorValues).";";
			echo "var windowDisplayConfigRowCount = ".$windowDisplayConfig[0].";";
			echo "var windowDisplayConfigColCount = ".$windowDisplayConfig[1].";";
			$srcForLoadImage = "core/img/loading.gif";
			if(isset($arrayOfImages))
			{
				$srcForLoadImage = $arrayOfImages["loading"]["src"];
			}
			?>
			var srcForLoadImage = "<?php echo $srcForLoadImage; ?>";
			var currentVersion = "<?php echo $configStatic['version'];?>";
			var saveVerifyImage = <?php echo json_encode($core->generateImage(
				$arrayOfImages["greenCheck"],
				array(
					"height"		=>	"50px"
				)
			)); ?>
		</script>
		<?php require_once('core/php/template/popup.php'); ?>
		<nav id="context-menu" class="context-menu">
		  <ul id="context-menu-items" class="context-menu__items">
		  </ul>
		</nav>
	</span>
	<span id="initialLoadContent">
		<span id="initialLoadContentContent">
			<table style="width: 100%; height: 100%; padding: 25px;">
				<tr>
					<td>
						<h1>Log-Hog <?php echo $configStatic["version"]; ?></h1>
						<h2 id="initialLoadContentInfo" >Loading CSS Files</h2>
						<h3>
							<span id="initialLoadContentCountInfo" ></span>
							<span id="initialLoadContentEvenMoreInfo" >File Check <span id="initialLoadCountCheck" >1</span> of 1000</span>
						</h3>
					</td>
				</tr>
				<tr>
					<th>
						<p><progress id="initialLoadProgress" value="0" max="100" style="width: 100%;height: 10px;"></progress></p>
						<h2 style="display: none;" id="initialLoadContentEvenEvenMoreInfo" >This file looks like it is taking a while to load</h2>
					</th>
				</tr>
				<tr <?php if($enableInitialFileLoadLogging === 'false'): ?> style="display:none;" <?php endif; ?> >
					<td>
						<h4 id="initialLoadContentMoreInfo" ></h4>
					</td>
				</tr>
			</table>
		</span>
		<span id="initialLoadContentBlurBackground">
		</span>
		</span>
	<span id="initialLoadContentBackground">

	</span>
	<script type="text/javascript">
		var themeChangeLogicDirModifier = "core/php/post/";
		var themeErrorLogicDirModifier = "";
		function redirectToLocationFromUpgradeTheme()
		{
			location.reload();
		}
		document.addEventListener("DOMContentLoaded", function(event)
		{
			arrayOfJsFilesKeys = Object.keys(arrayOfJsFiles);
			lengthOfArrayOfJsFiles = arrayOfJsFilesKeys.length;
		  	setTimeout(function() {
				timerForLoadJS = setInterval(tryLoadJSStuff, 25);
			}, 25);
		});
	</script>
</body>

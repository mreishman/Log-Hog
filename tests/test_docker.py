"""HTTP smoke tests and regression checks against the built Log-Hog image."""

import http.client
import http.cookiejar
import json
import os
import re
import subprocess
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
import uuid
from pathlib import Path


IMAGE = os.environ.get("LOGHOG_TEST_IMAGE", "loghog:test")
POST_DIR = "/core/php/post/"
LOG_PATH = "/var/www/logs/loghog-fixture.log"
ROOT = Path(__file__).resolve().parents[1]


def module_catalog():
    for descriptor in sorted((ROOT / "Modules").glob("*/module.json")):
        module = json.loads(descriptor.read_text(encoding="utf-8"))
        manifest = descriptor.parent / "json/index/links.json"
        entries = json.loads(manifest.read_text(encoding="utf-8")) if manifest.is_file() else {}
        scripts = [entry for entry in entries.values() if entry["type"] == "js_module"]
        yield module["key"], (
            {entry["name"] for entry in scripts},
            {entry["name"] for entry in scripts if "condition" not in entry},
        )


def docker(*args, input_text=None):
    return subprocess.run(
        ["docker", *args], input=input_text, text=True, check=True,
        stdout=subprocess.PIPE, timeout=45,
    ).stdout.strip()


class DockerTests(unittest.TestCase):
    def setUp(self):
        self.name = "loghog-test-" + uuid.uuid4().hex[:10]
        self.local_volume = self.name + "-local"
        self.history_volume = self.name + "-history"
        for volume in (self.local_volume, self.history_volume):
            docker("volume", "create", volume)
            self.addCleanup(docker, "volume", "rm", volume)
        self.addCleanup(self.remove_container)
        self.start_container()

    def remove_container(self):
        containers = docker("ps", "-aq", "--filter", f"name=^/{self.name}$")
        if containers:
            docker("rm", "-f", self.name)

    def start_container(self, authenticated=False):
        docker(
            "run", "-d", "--name", self.name, "-p", "127.0.0.1::80",
            "-v", f"{self.local_volume}:/var/www/html/local",
            "-v", f"{self.history_volume}:/var/www/html/tmp", IMAGE,
            *(("apache2-foreground", "-D", "LOGHOG_AUTH") if authenticated else ()),
        )
        docker("exec", self.name, "install", "-d", "-o", "www-data", "-g", "www-data", "/var/www/logs")
        self.base_url = "http://" + docker("port", self.name, "80/tcp")
        handlers = [urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())]
        if authenticated:
            docker("exec", self.name, "mkdir", "-p", "/run/loghog")
            docker("exec", "-i", self.name, "htpasswd", "-ciB", "/run/loghog/htpasswd", "test-admin",
                   input_text="test-password\n")
            passwords = urllib.request.HTTPPasswordMgrWithDefaultRealm()
            passwords.add_password(None, self.base_url, "test-admin", "test-password")
            handlers.append(urllib.request.HTTPBasicAuthHandler(passwords))
        self.browser = urllib.request.build_opener(
            *handlers
        )
        for _ in range(40):
            try:
                self.request("/setup/updateSetupCheck.php")
                return
            except OSError:
                time.sleep(0.25)
        self.fail("Apache did not start:\n" + docker("logs", self.name))

    def test_apache_authentication_covers_pages_assets_and_api(self):
        self.remove_container()
        self.start_container(authenticated=True)
        for path in ("/", "/core/js/jquery.js", POST_DIR + "poll.php", "/setup/updateSetupCheck.php"):
            with self.subTest(path=path):
                with self.assertRaises(urllib.error.HTTPError) as error:
                    urllib.request.urlopen(self.base_url + path, timeout=3)
                error.exception.close()
                self.assertEqual(error.exception.code, 401)
        self.complete_setup()
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request("/local/conf/globalConfig.json")
        error.exception.close()
        self.assertEqual(error.exception.code, 403)

    def test_upgrade_requests_require_the_session_form_key(self):
        key = self.complete_setup()
        self.assertRegex(key, r"\A[0-9a-f]{64}\Z")
        for script in ("upgradeConfig-5.php", "upgradeLayout-1.php"):
            with self.subTest(script=script):
                with self.assertRaises(urllib.error.HTTPError) as error:
                    self.request("/core/php/upgradeScript/" + script, {"version": "5"})
                self.assertEqual(error.exception.code, 403)
                error.exception.close()
        _, result = self.request(POST_DIR + "checkVersionOfConfig.php", {"form_key": key, "version": "5"})
        self.assertIs(json.loads(result), True)

    def test_setup_redirect_preserves_the_request_origin(self):
        connection = http.client.HTTPConnection(urllib.parse.urlsplit(self.base_url).netloc, timeout=3)
        self.addCleanup(connection.close)
        connection.request("GET", "/")
        with connection.getresponse() as response:
            self.assertEqual(response.status, 302)
            self.assertEqual(response.getheader("Location"), "setup/welcome.php")
            cookie = response.getheader("Set-Cookie").lower()
            self.assertIn("httponly", cookie)
            self.assertIn("samesite=lax", cookie)

    def request(self, path, fields=None):
        data = urllib.parse.urlencode(fields).encode() if fields is not None else None
        with self.browser.open(self.base_url + path, data=data, timeout=3) as response:
            return urllib.parse.urlsplit(response.url).path, response.read().decode()

    def form_key(self, page):
        match = re.search(r'var formKey = "([^"]+)"', page)
        self.assertIsNotNone(match, "Missing form key")
        return match[1]

    def post(self, endpoint, form_key, **fields):
        _, body = self.request(endpoint, {"formKey": form_key, **fields})
        return json.loads(body)

    def complete_setup(self):
        path, page = self.request("/")
        self.assertEqual(path, "/setup/welcome.php")
        key = self.form_key(page)
        self.assertEqual(self.post("/setup/updateSetupStatus.php", key, status="finished"), "finished")
        self.assertIs(self.post(POST_DIR + "settingsSaveAjax.php", key), True)

        path, page = self.request("/")
        self.assertEqual(path, "/core/php/template/upgradeTheme.php")
        key = self.form_key(page)
        self.request("/Modules/Themes/js/upgradeTheme.js")
        self.assertIs(self.post(POST_DIR + "themeChangeLogic.php", key), True)

        path, page = self.request("/")
        self.assertEqual(path, "/")
        self.assertIn('id="mainContent"', page)
        self.assertNotIn('name":"local\\/profiles\\/default\\/","', page)
        return self.form_key(page)

    def test_setup_log_poll_and_recreation(self):
        key = self.complete_setup()
        docker(
            "exec", "-i", "-u", "www-data", self.name, "php",
            input_text="""<?php
require 'core/conf/config.php';
$config = json_decode(file_get_contents('local/profiles/default/conf/config.json'), true);
$path = '/var/www/logs/loghog-fixture.log';
file_put_contents($path, 'INFO sample log line'.chr(10));
$config['watchList'] = ['Fixture' => array_replace(
    $defaultConfig['watchList']['HHVM'], ['Location' => $path, 'Name' => 'Fixture']
)];
file_put_contents('local/profiles/default/conf/config.json', json_encode($config));
""",
        )
        logs = self.post(POST_DIR + "pollCheck.php", key)
        self.assertEqual(logs[LOG_PATH]["Name"], "Fixture")
        self.assertEqual(int(logs[LOG_PATH]["size"]), len("INFO sample log line\n"))

        self.assertIs(self.post(
            POST_DIR + "saveTmpVersionOfLog.php", key,
            subFolder="tmp/loghogBackupHistoryLogs/", key="fixture", log="INFO sample log line",
        ), True)
        self.remove_container()
        self.start_container()
        self.assertEqual(json.loads(self.request("/setup/updateSetupCheck.php")[1]), "finished")
        path, page = self.request("/")
        self.assertEqual(path, "/")
        key = self.form_key(page)
        history = self.post(POST_DIR + "getListOfTmpLogs.php", key, type="history")
        filenames = history.values() if isinstance(history, dict) else history
        self.assertTrue(any(name.startswith("Backupfixture.json-") for name in filenames))
        config = json.loads(docker("exec", self.name, "cat", "local/profiles/default/conf/config.json"))
        self.assertEqual(config["watchList"]["Fixture"]["Location"], LOG_PATH)


    def install_fixtures(self, key):
        self.php("""<?php
$root = '/var/www/logs/loghog-fixtures';
mkdir($root.'/nested', 0777, true);
file_put_contents($root.'/web.log', implode(chr(10), [
    'INFO dashboard request', 'WARN queue slowdown', 'INFO request complete', '',
]));
file_put_contents($root.'/nested/worker.log', 'INFO worker ready'.chr(10));
file_put_contents($root.'/ignored.txt', 'ignore this file');
file_put_contents($root.'/empty.log', '');
""")
        folder = {
            "AlertEnabled": "true", "AutoDeleteFiles": "", "ExcludeTrim": "false",
            "FileInformation": "{}", "FileType": "folder", "GrepFilter": "",
            "Group": "", "Location": "/var/www/logs/loghog-fixtures", "Name": "",
            "Pattern": "[.]log$", "Recursive": "true", "SaveGroup": "false",
        }
        fields = {"watchListKey1" + name: value for name, value in folder.items()}
        self.assertIs(self.post(
            POST_DIR + "settingsSaveAjax.php", key, numberOfRows="1",
            watchListKey1="Example folder", logTrimOn="false",
            filterContentLinePadding="0", **fields,
        ), True)

    def php(self, source):
        return docker("exec", "-i", "-u", "www-data", self.name, "php", input_text=source)

    def test_folders_polling_and_log_actions(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        root = "/var/www/logs/loghog-fixtures"
        web = root + "/web.log"
        worker = root + "/nested/worker.log"
        self.assertEqual(self.post(POST_DIR + "getFileFolderList.php", key)["Example folder"]["Location"], root)
        folder = self.post(
            POST_DIR + "getFileFolderData.php", key,
            currentFolder=root, filter="[.]log$", recursive="true",
        )
        self.assertEqual(folder["type"], "folder")
        self.assertIn(worker, folder["data"])
        self.assertNotIn(root + "/ignored.txt", folder["data"])
        shallow = self.post(
            POST_DIR + "getFileFolderData.php", key,
            currentFolder=root, filter="[.]log$", recursive="false",
        )
        self.assertNotIn(worker, shallow["data"])
        self.assertEqual(self.post(POST_DIR + "getFileFolderData.php", key, currentFolder=web)["type"], "file")
        self.assertEqual(self.post(POST_DIR + "getFileFolderData.php", key, currentFolder=root + "/missing")["type"], "none")
        logs = self.post(POST_DIR + "pollCheck.php", key)
        self.assertIn(web, logs)
        self.assertNotIn(root + "/ignored.txt", logs)
        self.assertEqual(int(logs[root + "/empty.log"]["size"]), 0)
        fields = {f"arrayToUpdate[{web}][ExcludeTrim]": "true",
                  f"arrayToUpdate[{web}][GrepFilter]": "",
                  f"arrayToUpdate[{web}][sliceSize]": "20"}
        self.assertIn("WARN queue slowdown", self.post(POST_DIR + "poll.php", key, **fields)[web]["log"])
        self.assertEqual(self.post(POST_DIR + "clearLog.php", key, file=web, type="clearLog")["success"], "true")
        self.assertEqual(int(self.post(POST_DIR + "pollCheck.php", key)[web]["size"]), 0)
        self.assertEqual(self.post(POST_DIR + "clearLog.php", key, file=web, type="deleteLog")["actionSuccess"], "true")
        self.assertNotIn(web, self.post(POST_DIR + "pollCheck.php", key))

    def test_log_access_stays_within_approved_directories(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        root = "/var/www/logs/loghog-fixtures"
        docker("exec", self.name, "install", "-d", "-o", "www-data", "-g", "www-data", "/var/www/logs-other")
        self.php("""<?php
$root = '/var/www/logs/loghog-fixtures';
$outside = '/var/www/logs-other';
file_put_contents($outside.'/private.log', 'outside fixture');
symlink($outside.'/private.log', $root.'/outside.log');
symlink($outside, $root.'/outside-folder');
symlink($root.'/web.log', $root.'/inside.log');
file_put_contents($root.'/report.log', 'PHP error in '.$outside.'/private.log on line 1'.chr(10));
""")
        virtual = self.post(POST_DIR + "getFileFolderData.php", key, currentFolder="/")
        self.assertEqual(list(virtual["data"]), ["/var/www/logs"])
        folder = self.post(POST_DIR + "getFileFolderData.php", key, currentFolder=root, filter="[.]log$", recursive="true")
        self.assertIn(root + "/inside.log", folder["data"])
        self.assertNotIn(root + "/outside-folder", folder["data"])
        logs = self.post(POST_DIR + "pollCheck.php", key)
        self.assertIn(root + "/inside.log", logs)
        for path in ("/var/www/logs-other/private.log", root + "/outside.log", root + "/outside-folder/private.log"):
            with self.subTest(path=path):
                self.assertNotIn(path, folder["data"])
                self.assertNotIn(path, logs)
                self.assertEqual(self.post(POST_DIR + "getFileFolderData.php", key, currentFolder=path)["type"], "none")
                fields = {f"arrayToUpdate[{path}][ExcludeTrim]": "true", f"arrayToUpdate[{path}][GrepFilter]": ""}
                self.assertEqual(self.post(POST_DIR + "poll.php", key, **fields)[path]["log"], "Error - File does not exist")
                self.assertEqual(self.post(POST_DIR + "clearLog.php", key, file=path, type="clearLog")["fileFound"], "false")
        report = root + "/report.log"
        fields = {f"arrayToUpdate[{report}][ExcludeTrim]": "true", f"arrayToUpdate[{report}][GrepFilter]": ""}
        preview = self.post(POST_DIR + "poll.php", key, **fields)[report]["fileData"]
        self.assertEqual([item["fileData"] for item in preview.values()], ["Error - File Not Found"])
        self.assertEqual(self.php("<?php echo file_get_contents('/var/www/logs-other/private.log');"), "outside fixture")

    def test_settings_backup_restore_and_global_options(self):
        key = self.complete_setup()
        for endpoint, version in (("checkVersionOfConfig.php", 5), ("checkVersionOfLayout.php", 1)):
            with self.subTest(endpoint=endpoint):
                self.assertIs(self.post(POST_DIR + endpoint, key, version=version), True)
        self.assertIs(self.post(POST_DIR + "settingsSaveAjax.php", key, sliceSize="40"), True)
        self.assertIs(self.post(POST_DIR + "settingsSaveAjax.php", key, sliceSize="73"), True)
        backup = self.post(POST_DIR + "configVersionsPopup.php", key)
        self.assertTrue(backup["backupCopiesPresent"])
        self.assertTrue(backup["arrayOfDiffs"])
        self.assertIs(self.post(POST_DIR + "restoreConfig.php", key, restoreTo=1), True)
        self.assertEqual(self.php("<?php $config = json_decode(file_get_contents('local/profiles/default/conf/config.json'), true); echo $config['sliceSize'];"), "40")
        self.post(POST_DIR + "clearConfigBackups.php", key)
        self.assertFalse(self.post(POST_DIR + "configVersionsPopup.php", key)["backupCopiesPresent"])
        self.assertIs(self.post(POST_DIR + "globalConfigSaveAjax.php", key, successVerifyNum="3"), True)
        self.assertEqual(self.php("<?php $globalConfig = json_decode(file_get_contents('local/conf/globalConfig.json'), true); echo $globalConfig['successVerifyNum'];"), "3")

    def test_history_round_trip(self):
        key = self.complete_setup()
        for kind, directory in (("history", "loghogBackupHistoryLogs"),
                                ("archive", "loghogBackupArchiveLogs")):
            with self.subTest(kind=kind):
                content = ["INFO synthetic example", "WARN synthetic example"]
                fields = {"log[0]": content[0], "log[1]": content[1]}
                self.assertIs(self.post(
                    POST_DIR + "saveTmpVersionOfLog.php", key,
                    subFolder=f"tmp/{directory}/", key="demo", **fields,
                ), True)
                saved = self.post(POST_DIR + "getListOfTmpLogs.php", key, type=kind)
                filename, = saved.values() if isinstance(saved, dict) else saved
                self.assertEqual(self.post(POST_DIR + "getTmpVersionOfLog.php", key, type=kind, file=filename), content)
                self.post(POST_DIR + "deleteArchiveLog.php", key, type=kind, file=filename)
                self.assertEqual(self.post(POST_DIR + "getListOfTmpLogs.php", key, type=kind), [])

    def test_saved_logs_use_fixed_storage_and_data_only_reads(self):
        key = self.complete_setup()
        self.php("""<?php
$dir = 'tmp/loghogBackupHistoryLogs/';
file_put_contents('tmp/BackupUnrelated.json', '"outside fixture"');
symlink('../BackupUnrelated.json', $dir.'BackupOutside.json');
file_put_contents($dir.'BackupLegacy.php-2020-01-01-00-00-00',
    '<?php $logData = '.json_encode('Log at /var/log/demo.log').'; ?>');
file_put_contents($dir.'BackupExpression.php', '<?php $logData = "one" . "two";');
""")
        self.assertIn("error", self.post(POST_DIR + "saveTmpVersionOfLog.php", key,
                                       subFolder="tmp/", key="demo", log="test"))
        self.assertNotIn("BackupOutside.json", self.post(POST_DIR + "getListOfTmpLogs.php", key, type="history"))
        for endpoint in ("getTmpVersionOfLog.php", "deleteArchiveLog.php"):
            for name in ("BackupOutside.json", "../BackupUnrelated.json"):
                with self.subTest(endpoint=endpoint, name=name):
                    self.assertIn("error", self.post(POST_DIR + endpoint, key, type="history", file=name))
        self.assertEqual(self.post(POST_DIR + "getTmpVersionOfLog.php", key, type="history",
                                   file="BackupLegacy.php-2020-01-01-00-00-00"), "Log at /var/log/demo.log")
        self.assertIn("error", self.post(POST_DIR + "getTmpVersionOfLog.php", key, type="history",
                                       file="BackupExpression.php"))
        for marker in ("first", "second", "third"):
            self.assertIs(self.post(POST_DIR + "saveTmpVersionOfLog.php", key, type="history",
                                    key="retention", log=marker), True)
        saved = self.post(POST_DIR + "getListOfTmpLogs.php", key, type="history")
        kept = [self.post(POST_DIR + "getTmpVersionOfLog.php", key, type="history", file=name)
                for name in saved if name.startswith("Backupretention.json-")]
        self.assertEqual(kept, ["second", "third"])
        self.assertIs(self.post(POST_DIR + "deleteArchiveLog.php", key, type="history", actionType="all"), True)
        self.assertEqual(self.post(POST_DIR + "getListOfTmpLogs.php", key, type="history"), [])
        self.assertEqual(self.php("<?php echo file_get_contents('tmp/BackupUnrelated.json');"), '"outside fixture"')

    def test_custom_theme_lifecycle(self):
        key = self.complete_setup()
        endpoint = POST_DIR + "customThemeFiles.php"
        theme = "../../local/Themes/Custom-Theme-1"
        for suffix in ("", "/img", "/template"):
            self.assertIs(self.post(endpoint, key, action="createFolder", path=theme + suffix), True)
        self.assertIs(self.post(
            POST_DIR + "saveCustomThemeDefaults.php", key, themeNumber="1", displayName="Demo Theme",
        ), True)
        self.assertIs(self.post(
            endpoint, key, action="verifyFileIsThere", path=theme + "/defaultSetting.json", isThere="true",
        ), True)
        self.assertIs(self.post(POST_DIR + "copyImagesToNewTheme.php", key, themeNumber="1"), True)
        assets = self.post(endpoint, key, action="verifyFileIsThere", path=theme + "/img/Gear.png", isThere="true")
        self.assertIn('href="../../local/Themes/Custom-Theme-1/template/theme.css?',
                      self.request("/core/Themes/example.php?type=Custom-Theme-1")[1])
        self.assertIs(self.post(endpoint, key, action="deleteTheme", path=theme), True)
        self.assertIs(self.post(endpoint, key, action="verifyDirIsThere", path=theme), False)
        self.assertIs(assets, True)

    def test_pages_and_form_validation(self):
        key = self.complete_setup()
        for path, marker in (("/settings.php", "settingsHeader"),
                             ("/settings/about.php", "aboutSpanChangelog"),
                             ("/error.php?error=42", "General Error")):
            with self.subTest(path=path):
                self.assertIn(marker, self.request(path)[1])
        for endpoint in ("pollCheck.php", "clearLog.php", "settingsSaveAjax.php", "customThemeFiles.php"):
            self.assertEqual(self.post(POST_DIR + endpoint, "wrong-key"), {"error": 18})

    def test_page_query_values_are_validated_or_rendered_as_text(self):
        self.complete_setup()
        label = '<em>Example "label"</em>'
        cases = (
            ("/settings.php", {"tab": label, "id": label}, 'var openTabClass = "main";'),
            ("/settings.php", {"tab": "advanced", "id[]": "settingsAdvancedActions"}, 'var openTabId = "";'),
            ("/settings/about.php", {"pageType": label}, 'showAboutTab("about");'),
            ("/error.php", {"error[]": "42", "page": label}, '&lt;em&gt;Example &quot;label&quot;&lt;/em&gt;'),
            ("/core/Themes/example.php", {"type": label}, 'href="./Default/template/theme.css?'),
        )
        for path, fields, expected in cases:
            with self.subTest(path=path, fields=fields):
                page = self.request(path + "?" + urllib.parse.urlencode(fields))[1]
                self.assertIn(expected, page)
                self.assertNotIn(label, page)
        self.assertIn('var openTabId = "settingsAdvancedActions";',
                      self.request("/settings.php?tab=advanced&id=settingsAdvancedActions")[1])
        self.assertIn('showAboutTab("changelog");', self.request("/settings/about.php?pageType=changelog")[1])
        self.assertIn('href="./Ocean/template/theme.css?',
                      self.request("/core/Themes/example.php?type=Ocean")[1])

    def test_dashboard_in_chrome(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.php("""<?php
require 'core/conf/config.php';
$file = 'local/profiles/default/conf/config.json';
$config = json_decode(file_get_contents($file), true);
$config['watchList']['Example folder']['Recursive'] = 'false';
$config['watchList']['Worker'] = array_replace($defaultConfig['watchList']['HHVM'], [
    'Location' => '/var/www/logs/loghog-fixtures/nested/worker.log', 'Name' => 'Worker',
]);
file_put_contents($file, json_encode($config));
""")
        subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name], check=True, timeout=65,
        )

    def test_switching_themes_in_chrome(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.assertIs(self.post(
            POST_DIR + "globalConfigSaveAjax.php", key, successVerifyNum="1",
        ), True)
        subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name, "theme-switching"],
            check=True, timeout=85,
        )

    def test_background_polling_with_auto_pause_enabled(self):
        self.check_background_polling(True)

    def test_unsaved_changes_in_inline_settings_and_watchlist(self):
        self.check_unsaved_changes("unsaved-inline")

    def test_unsaved_changes_in_standalone_settings(self):
        self.check_unsaved_changes("unsaved-standalone")

    def check_unsaved_changes(self, mode):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.php("""<?php
require 'core/conf/config.php';
$file = 'local/profiles/default/conf/config.json';
$config = json_decode(file_get_contents($file), true);
$config['folderColorArrays'] = $defaultConfig['folderColorArrays'];
$config['folderColorArrays']['theme-user-1'] = $defaultConfig['folderColorArrays']['theme-default-1'];
file_put_contents($file, json_encode($config));
""")
        self.assertIs(self.post(
            POST_DIR + "globalConfigSaveAjax.php", key, successVerifyNum="1",
        ), True)
        subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name, mode],
            check=True, timeout=360,
        )

    def test_background_polling_with_auto_pause_disabled(self):
        self.check_background_polling(False)

    def check_background_polling(self, auto_pause):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.assertIs(self.post(
            POST_DIR + "settingsSaveAjax.php", key,
            pauseOnNotFocus="true" if auto_pause else "false",
            backgroundPollingRate="500", backgroundPollingRateType="Milliseconds",
        ), True)
        subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name,
             "auto-pause-on" if auto_pause else "auto-pause-off"],
            check=True, timeout=95,
        )

    def test_live_log_file_lifecycle_in_chrome(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.php("""<?php
require 'core/conf/config.php';
$file = 'local/profiles/default/conf/config.json';
$config = json_decode(file_get_contents($file), true);
$root = '/var/www/logs/loghog-fixtures';
$config['watchList']['Example folder']['Recursive'] = 'false';
$config['notificationNewLog'] = 'false';
$config['notificationNewLine'] = 'false';
$config['pollRefreshAllBool'] = 'false';
foreach (['direct.log', 'late.log'] as $name) {
    $path = $root.'/nested/'.$name;
    $config['watchList'][$name] = array_replace($defaultConfig['watchList']['HHVM'], [
        'Location' => $path, 'AlertEnabled' => 'false',
    ]);
}
file_put_contents($root.'/nested/direct.log', 'DIRECT original record'.chr(10));
file_put_contents($file, json_encode($config));
""")
        subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name, "log-lifecycle"],
            check=True, timeout=120,
        )

    def test_all_saved_module_configurations(self):
        key = self.complete_setup()
        catalog = dict(module_catalog())
        self.assertEqual(len(catalog), 8, "Update the module coverage when the module catalog changes")
        checked_assets = set()
        for mask in range(1 << len(catalog)):
            disabled = [name for index, name in enumerate(catalog) if mask & (1 << index)]
            with self.subTest(mask=mask, disabled=disabled):
                settings = {"moduleDisabledList": json.dumps(disabled, separators=(",", ":"))}
                saved = self.post(POST_DIR + "settingsSaveAjax.php", key, **settings)
                self.assertIs(saved, True)
                self.assertIs(self.post(POST_DIR + "saveCheck.php", key, **settings), True)
                url, page = self.request("/")
                self.assertEqual(url, "/")
                self.assertIn('id="mainContent"', page)
                match = re.search(r"var arrayOfJsFiles = (.*?);\s*\n", page)
                self.assertIsNotNone(match, "Missing startup asset manifest")
                assets = json.loads(match[1])
                for item in assets:
                    self.assertTrue(item["name"] and item["size"], item)
                paths = {item["name"] for item in assets}
                for name, (scripts, required) in catalog.items():
                    if name in disabled:
                        self.assertTrue(paths.isdisjoint(scripts), name)
                    else:
                        self.assertTrue(required <= paths, name)
                for asset in sorted(paths - checked_assets):
                    with self.browser.open(self.base_url + "/" + asset, timeout=3) as response:
                        self.assertEqual(response.status, 200, asset)
                    checked_assets.add(asset)

    def test_disabling_backups_preserves_profile(self):
        key = self.complete_setup()
        saved = self.post(POST_DIR + "settingsSaveAjax.php", key, moduleDisabledList='["backupNumConfigEnabled"]')
        self.assertIs(saved, True)
        self.assertEqual(self.php("<?php echo is_file('local/profiles/default/conf/config.json') ? 'present' : 'missing';"), "present")
        self.assertEqual(self.request("/")[0], "/")

    def test_watch_entry_grep_filters_log_lines(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        web = "/var/www/logs/loghog-fixtures/web.log"
        fields = {f"arrayToUpdate[{web}][ExcludeTrim]": "true",
                  f"arrayToUpdate[{web}][GrepFilter]": "WARN",
                  f"arrayToUpdate[{web}][sliceSize]": "20"}
        filtered = self.post(POST_DIR + "poll.php", key, **fields)[web]["log"]
        self.assertIn("WARN queue slowdown", filtered)
        self.assertNotIn("INFO dashboard request", filtered)

    def test_module_switches_in_chrome(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        self.assertIs(self.post(POST_DIR + "globalConfigSaveAjax.php", key, successVerifyNum="1"), True)
        self.php("<?php copy('local/profiles/default/conf/config.json', '/tmp/loghog-module-profile.json');")
        individual = subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name, "modules"],
            check=True, timeout=180, stdout=subprocess.PIPE, text=True,
        )
        self.assertIn("Completed individual module toggles", individual.stdout)
        self.seed_module_profile(list(dict(module_catalog())))
        cold = subprocess.run(
            ["node", "tests/browser.mjs", self.base_url, self.name, "modules-cold"],
            check=True, timeout=60, stdout=subprocess.PIPE, text=True,
        )
        self.assertIn("Completed live toggles for 8 modules", cold.stdout)
        print("\n" + (individual.stdout + cold.stdout).strip(), flush=True)

    def seed_module_profile(self, disabled):
        settings = json.dumps(disabled, separators=(",", ":"))
        self.php("<?php $config = json_decode(file_get_contents('/tmp/loghog-module-profile.json'), true); "
                 f"$config['moduleDisabledList'] = '{settings}'; "
                 "if (!file_put_contents('local/profiles/default/conf/config.json', "
                 "json_encode($config))) exit(1);")

    def test_recursive_poll_reports_nested_log(self):
        key = self.complete_setup()
        self.install_fixtures(key)
        root = "/var/www/logs/loghog-fixtures"
        worker = root + "/nested/worker.log"
        late = root + "/nested/new/late.log"
        before = self.post(POST_DIR + "pollCheck.php", key)
        self.assertIn(root + "/web.log", before)
        self.assertNotIn(late, before)
        self.php("""<?php
$root = '/var/www/logs/loghog-fixtures/nested';
file_put_contents($root.'/worker.log', 'update'.chr(10), FILE_APPEND);
mkdir($root.'/new');
file_put_contents($root.'/new/late.log', 'new nested fixture'.chr(10));
""")
        after = self.post(POST_DIR + "pollCheck.php", key)
        self.assertEqual(int(after[worker]["size"]), int(before[worker]["size"]) + 7)
        self.assertEqual(int(after[late]["size"]), 19)

    def test_global_config_version_matches(self):
        key = self.complete_setup()
        self.assertEqual(self.php("<?php $globalConfig = json_decode(file_get_contents('local/conf/globalConfig.json'), true); echo $globalConfig['globalConfVersion'];"), "1")
        result = self.post(POST_DIR + "checkVersionOfGlobalConfig.php", key, version=1)
        self.assertIs(result, True)

    def test_upgrade_redirects_keep_local_return_path(self):
        self.complete_setup()
        local_path = "/settings.php?tab=advanced&id=settingsAdvancedActions"
        self.request(local_path)
        templates = (
            ("upgradeConfig.php", "var upgradeConfigUrlToRedirectTo"),
            ("upgradeGlobalConfig.php", "var upgradeConfigUrlToRedirectTo"),
            ("upgradeLayout.php", "var upgradeConfigUrlToRedirectTo"),
            ("upgradeTheme.php?forceThemeUpdate=1", "window.location.href"),
        )
        for template, variable in templates:
            with self.subTest(template=template):
                path = "/core/php/template/" + template
                pattern = re.escape(variable) + r' = ("[^"]*");'
                _, page = self.request(path)
                encoded = re.search(pattern, page)[1]
                self.assertEqual(json.loads(encoded), local_path)
                self.assertIn(r"\u0026", encoded)

                request = urllib.request.Request(self.base_url + path, headers={
                    "Cookie": "locationRedirectLogHogUpgrade=https%3A%2F%2Fexample.invalid%2F",
                    "Referer": "https://example.invalid/",
                })
                with urllib.request.urlopen(request, timeout=3) as response:
                    page = response.read().decode()
                self.assertEqual(json.loads(re.search(pattern, page)[1]), "../../../")

    def test_legacy_profile_migration(self):
        self.complete_setup()
        self.php("""<?php
$file = 'local/profiles/default/conf/config.json';
$config = json_decode(file_get_contents($file), true);
$config['configVersion'] = 4;
$config['sliceSize'] = 73;
$config['watchList']['Legacy'] = ['Location' => 'C:'.chr(92).'logs'.chr(92)."O'Reilly.log"];
file_put_contents(substr($file, 0, -5).'.php', '<?php $config = '.var_export($config, true).';');
unlink($file);
""")
        path, page = self.request("/")
        self.assertEqual(path, "/core/php/template/upgradeConfig.php")
        key = self.form_key(page)
        self.assertEqual(self.post("/core/php/upgradeScript/upgradeConfig-5.php", key, version=5), "5")
        self.assertIs(self.post(POST_DIR + "checkVersionOfConfig.php", key, version=5), True)
        self.assertEqual(self.php("<?php $config = json_decode(file_get_contents('local/profiles/default/conf/config.json'), true); echo $config['sliceSize'];"), "73")
        self.assertEqual(self.php("""<?php
$config = json_decode(file_get_contents('local/profiles/default/conf/config.json'), true);
echo $config['watchList']['Legacy']['Location'];
"""), r"C:\logs\O'Reilly.log")
        self.assertEqual(self.request("/")[0], "/")

    def test_legacy_settings_reject_nonliteral_values(self):
        result = self.php("""<?php
require 'core/php/class/settingsData.php';
$file = '/tmp/nonliteral-settings';
file_put_contents($file.'.php', '<?php $config = array("sliceSize" => 40 + 2);');
try {
    settingsData::read($file.'.json', 'config');
} catch (UnexpectedValueException $error) {
    echo is_file($file.'.json') ? 'migrated' : 'rejected';
}
""")
        self.assertEqual(result, "rejected")

    def test_protected_paths_and_retired_updater(self):
        for status, paths in (
            (403, ("/local/conf/globalConfig.json", "/local/conf/globalConfig.php", "/local/layout.php", "/session/.htaccess")),
            (404, ("/update/updater.php", "/staticUpdate.php", "/restore/restore.php",
                   "/core/php/performSettingsInstallUpdateAction.php")),
        ):
            for path in paths:
                with self.subTest(path=path):
                    with self.assertRaises(urllib.error.HTTPError) as error:
                        self.request(path)
                    error.exception.close()
                    self.assertEqual(error.exception.code, status)


class NativeLogReaderTests(unittest.TestCase):
    def test_reads_and_trims_without_shell_functions(self):
        actual = docker(
            "run", "--rm", "-i", IMAGE, "php", "-d", "disable_functions=shell_exec,exec,system,passthru,proc_open,popen",
            input_text="""<?php
require 'core/php/class/core.php';
require 'core/php/class/poll.php';
$path = '/tmp/sample log.log';
file_put_contents($path, implode(chr(10), ['header', 'first', 'second', 'third', 'last', '']));
$poll = new poll();
$result = [
    $poll->getFileSize($path), $poll->getLineCount($path),
    $poll->tail($path, 2), $poll->readLines($path, 2, 1),
];
$poll->trimLogLine($path, 3, 0, 'false');
$result[] = file_get_contents($path);
echo json_encode($result);
""",
        )
        self.assertEqual(json.loads(actual), ["31", 5, "third\nlast", "second\n", "header\n\nlast\n"])

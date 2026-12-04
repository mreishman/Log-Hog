<?php
require_once('setupProcessFile.php');

$destination = match ($setupProcess) {
    'preStart' => 'welcome.php',
    'finished' => '../index.php',
    default => $setupProcess.'.php',
};
header('Location: '.$destination, true, 302);
exit();

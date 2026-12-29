<?php

/** @var \Psy\Configuration $config */

use MohamedLamineTbal\TinkerSafe\SafeTinkerCommand;
use Psy\ConfigPaths;

$usersFile = SafeTinkerCommand::$psyshConfig ?? (new ConfigPaths)->configFiles(['config.php', 'rc.php'])[0] ?? null;

if ($usersFile) {
    $config->loadConfigFile($usersFile);
}

// Tinker normally copies its process before each line. SQLite loses its locks
// in the copy, so other processes could write in the middle of the transaction.
$config->setUsePcntl(false);

#!/usr/bin/env php
<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
if (php_sapi_name() !== 'cli') {
    exit('This script can only be run from the command line.');
}

// Clientlix core patch: every command refuses root on an install owned by another user, before loading: loading already
// writes cache files into storage/, and root-owned files break the site and later updates. system:update always refuses root.
// cron:run switches to that user instead, as cron.php does.
if (in_array('cron:run', $_SERVER['argv'] ?? [], true)) {
    require_once dirname(__DIR__) . '/app/core/Clientlix/SiteUser.php';
    Clientlix\SiteUser::switchFromRoot(dirname(__DIR__));
}
$siteOwner = fileowner(is_dir(dirname(__DIR__) . '/storage') ? dirname(__DIR__) . '/storage' : __FILE__);
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && ($siteOwner !== 0 || in_array('system:update', $_SERVER['argv'] ?? [], true))) {
    $owner = $siteOwner !== 0 && function_exists('posix_getpwuid') ? (posix_getpwuid((int) $siteOwner)['name'] ?? '') : '';
    fwrite(STDERR, "Do not run console.php as root: the files it writes would belong to root and break the site and later updates. Run it as the site's user: sudo -u " . ($owner !== '' ? $owner : '<site user>') . " php bin/console.php ...\n");
    exit(1);
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'load.php';

use Clientlix\Version;
use Symfony\Component\Console\Application;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

$di = include Path::join(PATH_APP, 'di.php');

$di['translate']();

$application = new Application();
$filesystem = new Filesystem();

// Setting the application constraints
$application->setName('Clientlix');
$application->setVersion(Version::CLIENTLIX . ' (based on FOSSBilling ' . Version::VERSION . ')');

$modules = $di['mod']('extension')->getCoreModules();

// Check if the config file exists. If it does, the database is likely already initialized and this will work.
if ($filesystem->exists(PATH_CONFIG)) {
    // Try to load the modules from the database. If this fails, the database might not initialized yet. We will use the list of the core modules instead.
    try {
        $modules = $di['mod_service']('extension')->getCoreAndActiveModules();
    } catch (Exception) {
        // Do nothing
    }
}

// Dynamically load the commands from the modules
foreach ($modules as $module) {
    // Our manifests declare the names in lowercase, but the module directories start with an uppercase letter.
    $cap = ucfirst((string) $module);

    $commandsPath = Path::join(PATH_MODS, $cap, 'Commands');

    // Skip if Commands directory doesn't exist
    // Clientlix core patch: and a module that cannot run on this PHP (Module::cannotRun()): its commands are its code.
    if (!$filesystem->exists($commandsPath) || $di['mod']($module)->cannotRun() !== null) {
        continue;
    }

    $finder = new Finder();
    $finder->files()->in($commandsPath)->name('*.php');

    foreach ($finder as $file) {
        $command = $file->getFilenameWithoutExtension();
        $class = "Clientlix\\Mod\\{$cap}\\Commands\\{$command}";

        $command = new $class();
        $command->setDi($di);
        $application->addCommand($command);
    }
}

$application->run();

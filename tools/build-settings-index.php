<?php

declare(strict_types=1);

/**
 * Writes src/app/modules/Clientlix/settings-index.json, the settings the admin Ctrl+K search finds
 * (SettingsIndex.php). Run it after changing a settings template; a unit test fails until then.
 *
 *   php tools/build-settings-index.php
 */
require dirname(__DIR__) . '/src/app/modules/Clientlix/SettingsIndex.php';

$entries = Clientlix\Mod\Clientlix\SettingsIndex::build(dirname(__DIR__) . '/src/app/modules');
file_put_contents(Clientlix\Mod\Clientlix\SettingsIndex::FILE, json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo count($entries) . " settings entries\n";

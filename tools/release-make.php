<?php

declare(strict_types=1);
/**
 * Clientlix: builds a signed release from a Clientlix folder, for the release feed on clientlix.medialix.in.
 *
 *     php release-make.php <clientlix folder> <output folder> <private key file> [--notes=<file.md>]
 *                          [--url=https://clientlix.medialix.in/releases/] [--date=YYYY-MM-DD]
 *
 * Writes <output>/clientlix-<version>.zip and <output>/latest.json (version, release_date, minimum_php_version,
 * download_url, sha256, signature, notes), and library/Clientlix/release-files.json in the folder (the SHA-256 of each
 * file, which System → Update and the health page compare the site's files with). The version is Version::CLIENTLIX:
 * raise it before each release. The folder's own settings and data stay out: config.php, data/ (but its .htaccess and
 * index.html files), and version-control, editor and log files. Publish the archive first, then latest.json.
 *
 * Copyright 2026 Medialix Communications LLP
 * SPDX-License-Identifier: Apache-2.0.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '--')));
$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m) === 1) {
        $options[$m[1]] = $m[2];
    }
}
if (count($args) !== 3) {
    fail('Usage: php release-make.php <clientlix folder> <output folder> <private key file> [--notes=file.md] [--url=...] [--date=YYYY-MM-DD]');
}
[$tree, $out, $keyFile] = $args;
$tree = rtrim(realpath($tree) ?: fail("No folder {$args[0]}."), '/\\');
if (!is_file($tree . '/app/core/Clientlix/Version.php')) {
    fail("{$tree} is not a Clientlix folder.");
}
foreach (['sodium_crypto_sign_detached', 'hash_file'] as $function) {
    function_exists($function) || fail("This needs the PHP {$function}() function (sodium extension).");
}
class_exists(ZipArchive::class) || fail('This needs the PHP zip extension.');

$base = $options['url'] ?? 'https://clientlix.medialix.in/releases/';
if (preg_match('#^https://[^/]+/(.*/)?$#', $base) !== 1) {
    fail('--url must be an https:// folder address ending in /.');
}
$date = $options['date'] ?? date('Y-m-d');
preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 || fail('--date must be YYYY-MM-DD.');
$notes = '';
if (isset($options['notes'])) {
    $notes = trim((string) (file_get_contents($options['notes']) ?: fail("Cannot read {$options['notes']}.")));
}

// The version, as Updates::parse() checks it.
preg_match("/const string CLIENTLIX = '([^']+)'/", (string) file_get_contents($tree . '/app/core/Clientlix/Version.php'), $m) === 1 || fail('Version::CLIENTLIX not found.');
$version = $m[1];
$semver = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';
preg_match($semver, $version) === 1 || fail("Not a semantic version: {$version}");

$secret = base64_decode(trim((string) (file_get_contents($keyFile) ?: fail("Cannot read {$keyFile}."))), true);
($secret !== false && strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) || fail("{$keyFile} is not a release private key (release-keygen.php).");

// The files of the release.
$skip = '#(^config/config(\.old)?\.php$|^\.update-lock$|^public/uploads/|^storage/(?!(?:.*/)?(?:\.htaccess|index\.html|\.gitkeep)$)|^(tools|dev|docs)/|(^|/)(\.git|\.svn|\.idea|\.vscode|node_modules)(/|$)|(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$|\.(log|bak|swp|tmp)$|(^|/)\.env(\.|$))#i';
$listed = 'app/core/Clientlix/release-files.json';
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $entry) {
    $rel = str_replace('\\', '/', substr($entry->getPathname(), strlen($tree) + 1));
    if (preg_match($skip, $rel) === 1 || $rel === $listed) {
        continue;
    }
    if ($entry->isLink()) {
        fail("Symbolic link in the folder: {$rel}");
    }
    if ($entry->isFile()) {
        $files[$rel] = $entry->getPathname();
    }
}
ksort($files, SORT_STRING);
isset($files['public/index.php'], $files['app/core/Clientlix/App.php']) || fail('The folder is missing Clientlix files.');

// release-files.json: the GeoIP databases are left out, the cron replaces them every week.
$hashes = [];
foreach ($files as $rel => $path) {
    if (!(str_starts_with($rel, 'app/core/Clientlix/GeoIP/Databases/') && str_ends_with($rel, '.mmdb'))) {
        $hashes[$rel] = hash_file('sha256', $path);
    }
}
file_put_contents($tree . '/' . $listed, json_encode(['version' => $version, 'files' => $hashes], JSON_UNESCAPED_SLASHES)) !== false || fail("Cannot write {$listed}.");
$files[$listed] = $tree . '/' . $listed;
ksort($files, SORT_STRING);

is_dir($out) || mkdir($out, 0o755, true) || fail("Cannot make {$out}.");
$name = "clientlix-{$version}.zip";
$archive = rtrim($out, '/\\') . '/' . $name;
@unlink($archive . '.part');
$zip = new ZipArchive();
$zip->open($archive . '.part', ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || fail("Cannot write {$archive}.");
foreach ($files as $rel => $path) {
    $zip->addFile($path, $rel) || fail("Cannot add {$rel}.");
    $zip->setCompressionName($rel, ZipArchive::CM_DEFLATE);
}
$zip->close() || fail("Cannot finish {$archive}.");
rename($archive . '.part', $archive) || fail("Cannot write {$archive}.");

$sha = hash_file('sha256', $archive);
$message = "clientlix-release:v1\n" . $version . "\n" . $sha;
$feed = [
    'version' => $version,
    'release_date' => $date,
    'minimum_php_version' => '8.3',
    'download_url' => $base . $name,
    'sha256' => $sha,
    'signature' => base64_encode(sodium_crypto_sign_detached($message, $secret)),
    'notes' => $notes,
];
sodium_memzero($secret);
file_put_contents(rtrim($out, '/\\') . '/latest.json', json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") !== false || fail('Cannot write latest.json.');

printf("%s  (%d files, %d KB)\n%s  version %s, sha256 %s, signed\nPublish the zip first, then latest.json, in %s\n", $archive, count($files), intdiv((int) filesize($archive), 1024), rtrim($out, '/\\') . '/latest.json', $version, $sha, $base);

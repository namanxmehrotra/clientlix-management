<?php

declare(strict_types=1);
/**
 * Clientlix: makes the release signing key pair, once.
 *
 *     php release-keygen.php <private key file>
 *
 * Writes the private key (base64) to the file, which must not exist yet, and prints the public key. Put the public key
 * in each site's config.php as update.release_key; keep the private key off the web servers, backed up and secret:
 * whoever has it can publish releases those sites install. release-make.php signs with it.
 *
 * Copyright 2026 Medialix Communications LLP
 * SPDX-License-Identifier: Apache-2.0.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "This needs the PHP sodium extension.\n");
    exit(1);
}
$file = $argv[1] ?? '';
if ($file === '') {
    fwrite(STDERR, "Usage: php release-keygen.php <private key file>\n");
    exit(1);
}
if (file_exists($file)) {
    fwrite(STDERR, "{$file} exists already: a new key would stop sites with the old public key from installing releases.\n");
    exit(1);
}
$pair = sodium_crypto_sign_keypair();
$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
$public = base64_encode(sodium_crypto_sign_publickey($pair));
is_dir(dirname($file)) || mkdir(dirname($file), 0o700, true);
$old = umask(0o077);
if (file_put_contents($file, $secret . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "Could not write {$file}.\n");
    exit(1);
}
umask($old);
@chmod($file, 0o600);
sodium_memzero($pair);

echo "Private key written to {$file}. Keep it secret and backed up, never on a web server.\n\n";
echo "Public key, for config.php on each site:\n\n";
echo "    'update' => [\n        'release_key' => '{$public}',\n    ],\n";

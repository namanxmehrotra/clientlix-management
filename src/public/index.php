<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

// Clientlix: only public/ is served; the application is in app/ beside it.
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'load.php';
global $di;

use DebugBar\DataCollector\TimeDataCollector;
use Clientlix\Http\RequestFactory;
use Clientlix\Http\PaymentReturn;

$config = Clientlix\Config::getConfig();
$debugBar = null;
$timeCollector = null;
/* @var Symfony\Component\HttpFoundation\Request $request */
global $request;

// Clientlix core patch (0.8.9 port): return to the invoice before any session is started.
$paymentReturn = PaymentReturn::createResponse($request, $di['url']);
if ($paymentReturn !== null) {
    emitResponse($paymentReturn);
}
// Clientlix core patch: the accounting program's return reaches the Strict staff session the same way.
$accountingReturn = \Clientlix\Mod\Invoice\Accounting\Sync::returnHop($request, $di['url'])
    // Clientlix core patch: and the Google Drive or OneDrive sign-in of the cloud backups (Clientlix/CloudBackups.php).
    ?? \Clientlix\Mod\Invoice\Accounting\Sync::returnHop($request, $di['url'], \Clientlix\Mod\Clientlix\CloudBackups::CALLBACK);
if ($accountingReturn !== null) {
    emitResponse($accountingReturn);
}
// Clientlix core patch: an affiliate link sets its cookie and returns to the page without the code (Client/Affiliates/Link.php).
$affiliateHop = \Clientlix\Mod\Client\Affiliates\Link::hop($request, $di);
if ($affiliateHop !== null) {
    emitResponse($affiliateHop);
}

if ((bool) ($config['debug_and_monitoring']['debug'] ?? false)) {
    // Setting up the debug bar
    $debugBar = new DebugBar\StandardDebugBar();
    $timeCollector = $debugBar->getCollector('time');

    if (!$timeCollector instanceof TimeDataCollector) {
        throw new RuntimeException('Time collector not found in debug bar.');
    }

    // PDO collector
    $pdoCollector = new DebugBar\DataCollector\PDO\PDOCollector();

    // RedBean
    $pdoCollector->addConnection($di['pdo'], 'RedBeanPHP');

    // Doctrine
    $connection = $di['em']->getConnection();
    $native = $connection->getNativeConnection();

    if ($native instanceof PDO) {
        $pdoCollector->addConnection(new DebugBar\DataCollector\PDO\TraceablePDO($native), 'Doctrine');
    }

    $debugBar->addCollector($pdoCollector);

    $config['info']['salt'] = '********';
    $config['db'] = array_fill_keys(array_keys($config['db']), '********');

    $configCollector = new DebugBar\DataCollector\ConfigCollector($config);

    $debugBar->addCollector($configCollector);
}

$url = RequestFactory::normalizeRoutePath($request);
$http_err_code = RequestFactory::getHttpErrorCode($request);

$timeCollector?->startMeasure('session_start', 'Starting / restoring the session');

// Clientlix core patch (0.8.9 port): session recovery is restricted to the bound Google callback.
if ($url === '/google-sign-in/callback') {
    $restoredSessionId = \Clientlix\Mod\Client\Google::consumeRestoreToken($di, $request->query->all(), (string) $request->cookies->get(\Clientlix\Mod\Client\Google::COOKIE, ''));
    if ($restoredSessionId !== null) {
        session_id($restoredSessionId);
    }
}

$di['session']->getId();
$timeCollector?->stopMeasure('session_start');

// Clientlix core patch: the admin prefix as whole path segments (Url::inAdminArea()).
if (\Clientlix\Url::inAdminArea($url)) {
    define('ADMIN_AREA', true);
    $urlWithoutQueryString = parse_url($url, PHP_URL_PATH) ?? $url;
    // Clientlix core patch: only the leading prefix goes (a prefix of /staff kept /staff/staff/login from its route).
    $adminRelativeUrl = substr((string) $urlWithoutQueryString, strlen(ADMIN_PREFIX));
    $appUrl = $adminRelativeUrl;
    $app = new \Clientlix\AppAdmin([], $debugBar);
} else {
    define('ADMIN_AREA', false);
    $appUrl = $url;
    $app = new \Clientlix\AppClient([], $debugBar);
}

$app->setUrl($appUrl);
$app->setDi($di);

$timeCollector?->startMeasure('translate', 'Setting up translations');
$di['translate']();
$timeCollector?->stopMeasure('translate');

// If HTTP error code has been passed, handle it.
if (!is_null($http_err_code)) {
    switch ($http_err_code) {
        case 404:
            $e = new Clientlix\Exception('Page :url not found', [':url' => $url], 404);
            $response = $app->show404($e);

            break;
        default:
            $e = new Clientlix\Exception('HTTP Error :err_code occurred while attempting to load :url', [':err_code' => $http_err_code, ':url' => $url], $http_err_code);
            $response = $app->errorResponse($e);
    }
} else {
    // If no HTTP error passed, run the app.
    $response = $app->run();
}

$di['cookie_queue']->applyToResponse($response);

emitResponse($response);

<?php

$documentRoot = realpath(__DIR__);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? rawurldecode($requestPath) : '/';

if (strpos($requestPath, "\0") !== false) {
    http_response_code(404);
    exit;
}

if ($requestPath === '/') {
    $requestPath = '/index.php';
}

$relativePath = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $requestPath), DIRECTORY_SEPARATOR);
$target = realpath($documentRoot . DIRECTORY_SEPARATOR . $relativePath);
$rootPrefix = rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

if ($target === false
    || ($target !== $documentRoot && stripos($target, $rootPrefix) !== 0)
    || !is_file($target)) {
    http_response_code(404);
    exit;
}

$canonicalRelativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($target, strlen($rootPrefix)));
$pathParts = explode('/', $canonicalRelativePath);
$blockedDirectories = ['.vscode', 'config', 'database', 'includes', 'logs', 'screenshot', 'docs', 'storage', 'tests'];
$extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
$filename = basename($target);
$hasHiddenPathPart = false;
foreach ($pathParts as $pathPart) {
    if ($pathPart !== '' && $pathPart[0] === '.') {
        $hasHiddenPathPart = true;
        break;
    }
}

if (in_array(strtolower($pathParts[0]), $blockedDirectories, true)
    || $filename === 'dev_server_router.php'
    || $hasHiddenPathPart
    || in_array($extension, ['env', 'log', 'md', 'sql'], true)
    || in_array('.', $pathParts, true)
    || in_array('..', $pathParts, true)) {
    http_response_code(404);
    exit;
}

if (strtolower($pathParts[0]) === 'uploads') {
    require_once $documentRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'session.php';
    if (!isLoggedIn()) {
        http_response_code(401);
        exit;
    }
}

if ($extension === 'php') {
    $_SERVER['SCRIPT_FILENAME'] = $target;
    $_SERVER['SCRIPT_NAME'] = $requestPath;
    $_SERVER['PHP_SELF'] = $requestPath;
    require $target;
    return true;
}

$publicStaticExtensions = ['css', 'eot', 'gif', 'ico', 'jpeg', 'jpg', 'js', 'map', 'png', 'svg', 'ttf', 'webp', 'woff', 'woff2'];
if (in_array($extension, $publicStaticExtensions, true)) {
    return false;
}

http_response_code(404);

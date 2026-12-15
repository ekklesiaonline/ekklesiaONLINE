<?php

/**
 * Ephemeral CI DAST router for PHP's built-in development server.
 *
 * Mirrors CodeIgniter's system/rewrite.php while adding X-Content-Type-Options: nosniff
 * to static files (e.g. robots.txt, assets/*) to match Apache's mod_headers rules
 * in public/.htaccess.
 */

$uri = urldecode(
    parse_url('http://127.0.0.1' . ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? ''
);

$_SERVER['SCRIPT_NAME'] = '/index.php';

$docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), DIRECTORY_SEPARATOR);
$realDoc = realpath($docRoot);
$path    = $docRoot . DIRECTORY_SEPARATOR . ltrim($uri, '/');
$real    = realpath($path);

if ($uri !== '/' && $realDoc !== false && $real !== false && str_starts_with($real, $realDoc . DIRECTORY_SEPARATOR) && is_file($real)) {
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    if ($ext !== 'php') {
        $mimeMap = [
            'css'  => 'text/css; charset=UTF-8',
            'js'   => 'application/javascript; charset=UTF-8',
            'json' => 'application/json; charset=UTF-8',
            'txt'  => 'text/plain; charset=UTF-8',
            'ico'  => 'image/x-icon',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'svg'  => 'image/svg+xml',
            'woff2'=> 'font/woff2',
        ];
        if (isset($mimeMap[$ext])) {
            header('Content-Type: ' . $mimeMap[$ext]);
        }
        header('X-Content-Type-Options: nosniff');
        readfile($real);
        return true;
    }
}

unset($uri, $docRoot, $realDoc, $path, $real, $ext, $mimeMap);

require_once $_SERVER['DOCUMENT_ROOT'] . DIRECTORY_SEPARATOR . 'index.php';

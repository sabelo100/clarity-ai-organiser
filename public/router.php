<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server:
 *   php -S localhost:8000 -t public public/router.php
 *
 * Security:
 * - Resolves static files with realpath() and ensures they stay strictly inside /public
 *   to block path traversal attempts (e.g. /../.env or /../data/organiser.sqlite).
 * - Blocks direct access to dotfiles (.env, .htaccess, etc.).
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

// Block any attempt to access dotfiles or traverse outside /public
if (str_contains($uri, '..') || preg_match('#/\.#', $uri)) {
    http_response_code(403);
    exit('Forbidden');
}

// Route /api/* requests to public/api.php
if ($uri === '/api' || str_starts_with($uri, '/api/')) {
    require __DIR__ . '/api.php';
    return true;
}

// Serve static assets directly only if they resolve inside public/
$publicRoot = realpath(__DIR__);
$candidate = realpath(__DIR__ . $uri);
if (
    $uri !== '/' &&
    $publicRoot !== false &&
    $candidate !== false &&
    str_starts_with($candidate, $publicRoot . DIRECTORY_SEPARATOR) &&
    is_file($candidate)
) {
    return false;
}

// Fall back to the main web UI
require __DIR__ . '/index.php';
return true;

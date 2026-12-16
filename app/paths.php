<?php
declare(strict_types=1);

function app_base_path(): string
{
    $basePath = trim((string)(getenv('APP_BASE_PATH') ?: ''));
    $basePath = trim($basePath, '/');
    return $basePath === '' ? '' : '/' . $basePath;
}

function app_url(string $path): string
{
    return app_base_path() . '/' . ltrim($path, '/');
}

function app_request_path(string $requestUri): ?string
{
    $path = parse_url($requestUri, PHP_URL_PATH);
    $path = is_string($path) && $path !== '' ? $path : '/';
    $basePath = app_base_path();

    if ($basePath === '') {
        return $path;
    }
    if ($path === $basePath) {
        return '/';
    }
    if (!str_starts_with($path, $basePath . '/')) {
        return null;
    }

    return substr($path, strlen($basePath));
}

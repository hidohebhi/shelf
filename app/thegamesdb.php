<?php
declare(strict_types=1);

const THEGAMESDB_BY_NAME_URL = 'https://api.thegamesdb.net/v1.1/Games/ByGameName';

function thegamesdb_text_key(string $value): string
{
    $value = trim($value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function thegamesdb_platform_key(string $value): string
{
    $value = thegamesdb_text_key(str_replace(['-', '_'], ' ', trim($value)));
    $value = trim((string)preg_replace('/\s+/', ' ', $value));
    return match ($value) {
        'switch', 'nintendo switch' => 'nintendo switch',
        '3ds', 'nintendo 3ds' => 'nintendo 3ds',
        'wii u', 'nintendo wii u' => 'wii u',
        default => $value,
    };
}

function thegamesdb_cdn_url(string $baseUrl, string $filename): ?string
{
    $base = parse_url($baseUrl);
    if (!is_array($base)
        || strtolower((string)($base['scheme'] ?? '')) !== 'https'
        || strtolower((string)($base['host'] ?? '')) !== 'cdn.thegamesdb.net'
        || isset($base['user'])
        || isset($base['pass'])
        || (isset($base['port']) && $base['port'] !== 443)
        || isset($base['query'])
        || isset($base['fragment'])
        || !str_starts_with((string)($base['path'] ?? ''), '/images/')
        || !str_ends_with((string)($base['path'] ?? ''), '/')
    ) {
        return null;
    }

    if ($filename === ''
        || str_starts_with($filename, '/')
        || str_contains($filename, '\\')
        || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $filename)
        || preg_match('/[^A-Za-z0-9._\\/-]/', $filename)
        || in_array('..', explode('/', $filename), true)
    ) {
        return null;
    }

    $url = rtrim($baseUrl, '/') . '/' . $filename;
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && strtolower((string)($parts['host'] ?? '')) === 'cdn.thegamesdb.net'
        && !isset($parts['user'])
        && !isset($parts['pass'])
        && (!isset($parts['port']) || $parts['port'] === 443)
        && !isset($parts['query'])
        && !isset($parts['fragment'])
        ? $url
        : null;
}

function thegamesdb_front_cover(array $response, array $item): ?string
{
    $games = $response['data']['games'] ?? null;
    $platforms = $response['include']['platform']['data'] ?? [];
    $boxart = $response['include']['boxart'] ?? [];
    if (!is_array($games) || !is_array($platforms) || !is_array($boxart)) {
        return null;
    }

    $title = thegamesdb_text_key((string)($item['name'] ?? ''));
    if ($title === '') {
        return null;
    }
    $wantedPlatform = thegamesdb_text_key((string)($item['platform'] ?? ''));
    $matches = [];
    foreach ($games as $game) {
        if (!is_array($game)
            || !isset($game['game_title'])
            || thegamesdb_text_key((string)$game['game_title']) !== $title
        ) {
            continue;
        }

        if ($wantedPlatform !== '') {
            $platformId = (string)($game['platform'] ?? '');
            $platform = $platforms[$platformId] ?? null;
            $wantedPlatformKey = thegamesdb_platform_key($wantedPlatform);
            $platformKeys = is_array($platform)
                ? [
                    thegamesdb_platform_key((string)($platform['name'] ?? '')),
                    thegamesdb_platform_key((string)($platform['alias'] ?? '')),
                ]
                : [];
            if (!in_array($wantedPlatformKey, $platformKeys, true)) {
                continue;
            }
        }
        $matches[] = $game;
    }

    if (count($matches) !== 1) {
        return null;
    }

    $gameId = (string)($matches[0]['id'] ?? '');
    $artworks = $boxart['data'][$gameId] ?? null;
    if (!is_array($artworks)) {
        return null;
    }
    foreach ($artworks as $artwork) {
        if (is_array($artwork) && strtolower((string)($artwork['side'] ?? '')) === 'front') {
            $url = thegamesdb_cdn_url(
                (string)($boxart['base_url']['original'] ?? ''),
                (string)($artwork['filename'] ?? '')
            );
            if ($url !== null) {
                return $url;
            }
        }
    }
    return null;
}

function thegamesdb_http_get(string $url): string
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 8,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => "Accept: application/json\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) {
            $status = (int)$match[1];
        }
    }
    if (!is_string($body) || $status < 200 || $status >= 300) {
        throw new RuntimeException('TheGamesDB request failed');
    }
    return $body;
}

function lookup_and_cache_thegamesdb_artwork(
    PDO $db,
    array $item,
    ?callable $request = null
): string {
    if (($item['kind'] ?? '') !== 'game') {
        return 'not_game';
    }
    if (trim((string)($item['image_url'] ?? '')) !== '') {
        return 'existing';
    }
    $apiKey = getenv('THEGAMESDB_API_KEY') ?: '';
    if ($apiKey === '') {
        return 'missing_key';
    }

    try {
        $url = THEGAMESDB_BY_NAME_URL . '?' . http_build_query([
            'apikey' => $apiKey,
            'name' => (string)$item['name'],
            'include' => 'boxart,platform',
        ]);
        $body = ($request ?? 'thegamesdb_http_get')($url);
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($response)
            || (isset($response['code']) && (int)$response['code'] !== 200)
            || (isset($response['status']) && $response['status'] !== 'Success')
            || !is_array($response['data']['games'] ?? null)
            || !is_array($response['include']['platform']['data'] ?? null)
            || !is_array($response['include']['boxart']['base_url'] ?? null)
            || !is_array($response['include']['boxart']['data'] ?? null)
        ) {
            return 'provider_error';
        }
        $imageUrl = thegamesdb_front_cover($response, $item);
        if ($imageUrl === null) {
            return 'no_match';
        }
    } catch (Throwable) {
        return 'provider_error';
    }

    $update = $db->prepare(
        "UPDATE items SET image_url = ? WHERE id = ? AND kind = 'game'
         AND (image_url IS NULL OR TRIM(image_url) = '')"
    );
    $update->execute([$imageUrl, $item['id']]);
    return $update->rowCount() === 1 ? 'saved' : 'existing';
}

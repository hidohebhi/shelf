<?php
declare(strict_types=1);

$dataDir = __DIR__ . '/runtime-data';
putenv('DATA_DIR=' . $dataDir);
putenv('AMIIBO_API_URL=https://example.invalid/api');
$db = null;
if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('PDO SQLite is required to run tests');
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir()) {
            remove_tree($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($path);
}

function request_app(string $method, string $path, array $data = []): array
{
    global $baseUrl, $csrfToken, $cookieHeader, $lastSetCookie;
    if ($method === 'POST' && !array_key_exists('csrf_token', $data) && is_string($csrfToken)) {
        $data['csrf_token'] = $csrfToken;
    }
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($cookieHeader !== '') {
        $headers[] = 'Cookie: ' . $cookieHeader;
    }
    $options = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => http_build_query($data),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 2,
        ],
    ];
    $response = @file_get_contents($baseUrl . $path, false, stream_context_create($options));
    $responseHeaders = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s/', $responseHeaders[0] ?? '', $statusMatch);
    $location = '';
    foreach ($responseHeaders as $header) {
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, strlen('Location:')));
        }
        if (stripos($header, 'Set-Cookie: SHELFSESSID=') === 0) {
            $lastSetCookie = trim(substr($header, strlen('Set-Cookie: ')));
            $cookieHeader = explode(';', $lastSetCookie)[0];
        }
    }
    $body = $response === false ? '' : $response;
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $body, $csrfMatch)) {
        $csrfToken = html_entity_decode($csrfMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return [(int)($statusMatch[1] ?? 0), $body, $location];
}

remove_tree($dataDir);
mkdir($dataDir, 0775, true);

try {
    $legacy = new PDO('sqlite:' . $dataDir . '/collection.db');
    $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $legacy->exec(
        'CREATE TABLE items (
            id INTEGER NOT NULL PRIMARY KEY, kind VARCHAR(10) NOT NULL, name VARCHAR(255) NOT NULL,
            platform VARCHAR(50), series VARCHAR(255), image_url VARCHAR(500), external_id VARCHAR(255) UNIQUE
        )'
    );
    $legacy->exec(
        'CREATE TABLE copies (
            id INTEGER NOT NULL PRIMARY KEY, item_id INTEGER NOT NULL REFERENCES items (id) ON DELETE CASCADE,
            status VARCHAR(10) NOT NULL, condition VARCHAR(10), price FLOAT, purchase_date DATE, notes TEXT
        )'
    );
    $legacy->exec("INSERT INTO items (id, kind, name) VALUES (42, 'game', 'Saved game')");
    $legacy->exec("INSERT INTO copies (id, item_id, status, notes) VALUES (7, 42, 'owned', 'Keep this')");
    require_once dirname(__DIR__) . '/app/db.php';
    migrate_schema($legacy);
    migrate_schema($legacy);
    $preserved = $legacy->query('SELECT item_id, status, notes, estimated_price FROM copies WHERE id = 7')->fetch(PDO::FETCH_ASSOC);
    check($preserved === ['item_id' => 42, 'status' => 'owned', 'notes' => 'Keep this', 'estimated_price' => null], 'Legacy migration lost data');
    $legacy = null;

    require_once dirname(__DIR__) . '/app/importer.php';
    require_once dirname(__DIR__) . '/app/thegamesdb.php';
    $db = database();
    $records = [
        [
            'head' => '00000000',
            'tail' => '00000002',
            'name' => 'Mario',
            'amiiboSeries' => 'Super Mario',
            'image' => 'https://example.invalid/mario.png',
            'gamesSwitch' => [[
                'gameName' => 'Super Mario Odyssey',
                'amiiboUsage' => [['Usage' => 'Unlocks a costume']],
            ]],
            'games3DS' => [],
            'gamesWiiU' => [],
        ],
        [
            'head' => '01000000',
            'tail' => '00000e00',
            'name' => 'Link',
            'amiiboSeries' => 'Legend Of Zelda',
            'image' => 'https://example.invalid/link.png',
            'gamesSwitch' => [['gameName' => 'Super Mario Odyssey', 'amiiboUsage' => []]],
            'games3DS' => [],
            'gamesWiiU' => [],
        ],
    ];
    check(import_amiibo($db, $records) === ['amiibo' => 2, 'games' => 1, 'links' => 2], 'Catalog import counts are incorrect');
    check(import_amiibo($db, $records) === ['amiibo' => 0, 'games' => 0, 'links' => 0], 'Catalog import is not idempotent');

    $gameId = (int)$db->query("SELECT id FROM items WHERE name = 'Super Mario Odyssey'")->fetchColumn();
    $gameItem = $db->query("SELECT * FROM items WHERE id = {$gameId}")->fetch(PDO::FETCH_ASSOC);
    $gameItem['platform'] = 'Switch';
    $apiResponse = [
        'code' => 200,
        'status' => 'Success',
        'data' => ['games' => [
            ['id' => 999, 'game_title' => 'Super Mario Odyssey Deluxe', 'platform' => 1],
            ['id' => 123, 'game_title' => '  super mario odyssey ', 'platform' => 18],
        ]],
        'include' => [
            'platform' => ['data' => ['18' => ['id' => 18, 'name' => ' switch ']]],
            'boxart' => [
                'base_url' => ['original' => 'https://cdn.thegamesdb.net/images/original/'],
                'data' => ['123' => [
                    ['side' => 'back', 'filename' => 'boxart/back/123-2.jpg'],
                    ['side' => 'front', 'filename' => 'boxart/front/123-1.jpg'],
                ]],
            ],
        ],
    ];
    $requestedUrl = '';
    $mockRequest = static function (string $url) use (&$requestedUrl, $apiResponse): string {
        $requestedUrl = $url;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        check(
            parse_url($url, PHP_URL_HOST) === 'api.thegamesdb.net'
                && parse_url($url, PHP_URL_PATH) === '/v1.1/Games/ByGameName'
                && ($query['name'] ?? '') === 'Super Mario Odyssey'
                && ($query['include'] ?? '') === 'boxart,platform'
                && ($query['apikey'] ?? '') === 'test-only-fake-key',
            'TheGamesDB request did not use the expected endpoint and parameters'
        );
        return json_encode($apiResponse, JSON_THROW_ON_ERROR);
    };
    check(
        thegamesdb_front_cover($apiResponse, $gameItem)
            === 'https://cdn.thegamesdb.net/images/original/boxart/front/123-1.jpg',
        'Exact case-insensitive title/platform match did not select the front cover URL'
    );
    $switchPlatformResponse = $apiResponse;
    $switchPlatformResponse['include']['platform']['data']['18'] = [
        'id' => 18,
        'name' => 'Nintendo Switch',
        'alias' => 'nintendo-switch',
    ];
    check(
        thegamesdb_front_cover($switchPlatformResponse, $gameItem)
            === 'https://cdn.thegamesdb.net/images/original/boxart/front/123-1.jpg',
        'The imported Switch platform did not match TheGamesDB platform metadata'
    );
    $wrongPlatform = $gameItem;
    $wrongPlatform['platform'] = 'Wii U';
    check(thegamesdb_front_cover($apiResponse, $wrongPlatform) === null, 'A game on the wrong platform was matched');
    $ambiguousResponse = $apiResponse;
    $ambiguousResponse['data']['games'][] = ['id' => 124, 'game_title' => 'Super Mario Odyssey', 'platform' => 18];
    check(thegamesdb_front_cover($ambiguousResponse, $gameItem) === null, 'Ambiguous exact matches were accepted');
    $noFrontResponse = $apiResponse;
    $noFrontResponse['include']['boxart']['data']['123'] = [
        ['side' => 'back', 'filename' => 'boxart/back/123-2.jpg'],
    ];
    check(thegamesdb_front_cover($noFrontResponse, $gameItem) === null, 'Artwork without a front cover was accepted');
    $unsafeImageResponse = $apiResponse;
    $unsafeImageResponse['include']['boxart']['data']['123'][1]['filename'] = 'https://evil.example/cover.jpg';
    check(thegamesdb_front_cover($unsafeImageResponse, $gameItem) === null, 'A non-CDN artwork URL was accepted');

    $emptyGameItem = $gameItem;
    $emptyGameItem['image_url'] = null;
    $originalApiKey = getenv('THEGAMESDB_API_KEY');
    putenv('THEGAMESDB_API_KEY=');
    $unexpectedRequest = static function (): string {
        throw new RuntimeException('Request must not be made without a key');
    };
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $unexpectedRequest) === 'missing_key',
        'Missing API key did not produce the configuration result'
    );
    putenv('THEGAMESDB_API_KEY=test-only-fake-key');

    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $mockRequest) === 'saved',
        'Mocked artwork lookup did not save a matching cover'
    );
    check(
        str_contains($requestedUrl, 'apikey=test-only-fake-key')
            && $db->query("SELECT image_url FROM items WHERE id = {$gameId}")->fetchColumn()
                === 'https://cdn.thegamesdb.net/images/original/boxart/front/123-1.jpg',
        'The matched cover URL was not cached in items.image_url'
    );
    $cachedGameItem = $db->query("SELECT * FROM items WHERE id = {$gameId}")->fetch(PDO::FETCH_ASSOC);
    check(
        lookup_and_cache_thegamesdb_artwork($db, $cachedGameItem, $unexpectedRequest) === 'existing'
            && $db->query("SELECT image_url FROM items WHERE id = {$gameId}")->fetchColumn()
                === 'https://cdn.thegamesdb.net/images/original/boxart/front/123-1.jpg',
        'A cached image was overwritten or looked up again'
    );
    $errorRequest = static function (): string {
        throw new RuntimeException('The API key must never be shown in errors');
    };
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $errorRequest) === 'provider_error',
        'Network failure did not produce a safe provider error'
    );
    $invalidJsonRequest = static fn(): string => '{invalid json';
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $invalidJsonRequest) === 'provider_error',
        'Invalid JSON did not produce a safe provider error'
    );
    $providerErrorRequest = static fn(): string => '{"code":403,"status":"Error"}';
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $providerErrorRequest) === 'provider_error',
        'Provider API error was not handled safely'
    );
    $malformedResponseRequest = static fn(): string => '{"code":200,"status":"Success","data":[]}';
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $malformedResponseRequest) === 'provider_error',
        'Malformed provider response was not handled safely'
    );
    $noMatchRequest = static fn(): string => json_encode(
        [
            'code' => 200,
            'status' => 'Success',
            'data' => ['games' => []],
            'include' => [
                'platform' => ['data' => []],
                'boxart' => ['base_url' => ['original' => 'https://cdn.thegamesdb.net/images/original/'], 'data' => []],
            ],
        ],
        JSON_THROW_ON_ERROR
    );
    check(
        lookup_and_cache_thegamesdb_artwork($db, $emptyGameItem, $noMatchRequest) === 'no_match',
        'No-match response was not handled safely'
    );
    check(
        lookup_and_cache_thegamesdb_artwork($db, ['kind' => 'amiibo'], $unexpectedRequest) === 'not_game',
        'Artwork lookup accepted a non-game item'
    );
    if ($originalApiKey === false) {
        putenv('THEGAMESDB_API_KEY');
    } else {
        putenv('THEGAMESDB_API_KEY=' . $originalApiKey);
    }
    $db->exec("INSERT INTO items (kind, name, platform) VALUES ('game', 'Artwork lookup test game', 'Switch')");
    $lookupGameId = (int)$db->lastInsertId();

    $serverPort = random_int(18000, 28000);
    $baseUrl = 'http://127.0.0.1:' . $serverPort;
    $csrfToken = null;
    $cookieHeader = '';
    $lastSetCookie = '';
    $logPath = $dataDir . '/server.log';
    $environment = getenv();
    if (!is_array($environment)) {
        $environment = [];
    }
    $environment['DATA_DIR'] = $dataDir;
    $environment['APP_BASE_PATH'] = '';
    $environment['THEGAMESDB_API_KEY'] = '';
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() === false) {
        $command = array_merge($command, [
            '-d',
            'extension_dir=' . ini_get('extension_dir'),
            '-d',
            'extension=pdo_sqlite',
        ]);
    }
    $command = array_merge($command, [
        '-S',
        '127.0.0.1:' . $serverPort,
        '-t',
        dirname(__DIR__) . '/public',
        dirname(__DIR__) . '/public/router.php',
    ]);
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $logPath, 'a'],
        2 => ['file', $logPath, 'a'],
    ], $pipes, dirname(__DIR__), $environment);
    check(is_resource($process), 'Could not start PHP test server');
    fclose($pipes[0]);
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            [$status, , $location] = request_app('GET', '/');
            if ($status === 303 && $location === '/setup') {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        check($ready, 'PHP test server did not start');
        check(
            stripos($lastSetCookie, 'Path=/;') !== false
                && stripos($lastSetCookie, 'HttpOnly') !== false
                && stripos($lastSetCookie, 'SameSite=Lax') !== false
                && stripos($lastSetCookie, 'Secure') === false,
            'HTTP session cookie flags are incorrect'
        );
        $anonymousSessionCookie = $cookieHeader;

        [$status, $stylesheet] = request_app('GET', '/static/style.css');
        check(
            $status === 200
                && str_contains($stylesheet, '--bg: #f2f4f3;')
                && str_contains($stylesheet, 'body { margin: 0;'),
            'Stylesheet was not served with the expected CSS'
        );

        [$status, $setup] = request_app('GET', '/setup');
        check(
            $status === 200
                && str_contains($setup, 'Setup is open')
                && str_contains($setup, 'HTTP does not encrypt passwords')
                && str_contains($setup, 'name="csrf_token"'),
            'First-run setup page or security notice is missing'
        );
        [$status] = request_app('POST', '/setup', [
            'csrf_token' => 'invalid',
            'password' => 'correct horse battery staple',
            'confirm_password' => 'correct horse battery staple',
        ]);
        check($status === 403, 'Setup accepted an invalid CSRF token');
        [$status] = request_app('POST', '/setup', [
            'password' => 'too short',
            'confirm_password' => 'too short',
        ]);
        check($status === 400 && !$db->query('SELECT 1 FROM admin_account WHERE id = 1')->fetchColumn(), 'Setup accepted a weak password or created an account prematurely');
        [$status] = request_app('POST', '/setup', [
            'password' => 'correct horse battery staple',
            'confirm_password' => 'correct horse battery staple',
        ]);
        check($status === 303, 'Initial admin setup failed');
        check($cookieHeader !== $anonymousSessionCookie, 'Setup did not regenerate the session ID');
        $account = $db->query('SELECT username, password_hash FROM admin_account WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        check(
            $account['username'] === 'admin'
                && $account['password_hash'] !== 'correct horse battery staple'
                && password_verify('correct horse battery staple', $account['password_hash']),
            'Admin password was not stored as a password hash'
        );
        [$status, , $location] = request_app('GET', '/setup');
        check($status === 303 && $location === '/', 'One-time setup remained open after creating the account');
        [$status, $home] = request_app('GET', '/');
        check($status === 200 && str_contains($home, 'Mario') && str_contains($home, 'Link'), 'Collection page did not render catalog');
        $cookieHeader = '';
        [$status, , $location] = request_app('GET', '/');
        check($status === 303 && $location === '/login', 'Anonymous collection access was not redirected to login');
        [$status, , $location] = request_app('GET', '/items/new');
        check($status === 303 && $location === '/login', 'Anonymous item form access was not protected');
        request_app('GET', '/login');
        [$status, , $location] = request_app('POST', '/items/' . $gameId . '/lookup-artwork');
        check($status === 303 && $location === '/login', 'Anonymous artwork lookup was not protected');
        [$status, , $location] = request_app('GET', '/export.csv');
        check($status === 303 && $location === '/login', 'Anonymous CSV export was not protected');
        [$status, $login] = request_app('GET', '/login');
        check($status === 200 && str_contains($login, 'name="csrf_token"'), 'Login form did not render with CSRF protection');
        [$status, , $location] = request_app('POST', '/import/amiibo');
        check($status === 303 && $location === '/login', 'Anonymous catalog import was not protected');
        [$status] = request_app('POST', '/login', [
            'csrf_token' => 'invalid',
            'username' => 'admin',
            'password' => 'incorrect password',
        ]);
        check($status === 403, 'Login accepted an invalid CSRF token');
        [$status, $loginError] = request_app('POST', '/login', [
            'username' => 'admin',
            'password' => 'incorrect password',
        ]);
        check($status === 401 && str_contains($loginError, 'Invalid username or password'), 'Incorrect login did not return a generic error');
        $anonymousSessionCookie = $cookieHeader;
        [$status, , $location] = request_app('POST', '/login', [
            'username' => 'admin',
            'password' => 'correct horse battery staple',
        ]);
        check($status === 303 && $location === '/', 'Correct login failed');
        check($cookieHeader !== $anonymousSessionCookie, 'Successful login did not regenerate the session ID');
        [$status, $home] = request_app('GET', '/');
        check($status === 200, 'Authenticated collection page failed');
        [$status] = request_app('POST', '/logout', ['csrf_token' => 'invalid']);
        check($status === 403, 'Logout accepted an invalid CSRF token');
        [$status, , $location] = request_app('POST', '/logout');
        check($status === 303 && $location === '/login', 'Logout failed');
        request_app('GET', '/login');
        [$status, , $location] = request_app('POST', '/login', [
            'username' => 'admin',
            'password' => 'correct horse battery staple',
        ]);
        check($status === 303 && $location === '/', 'Login after logout failed');
        [$status, $home] = request_app('GET', '/');
        check($status === 200, 'Authenticated collection page did not load');
        check(
            str_contains($home, 'href="/static/style.css"')
                && str_contains($home, 'action="/import/amiibo"'),
            'Root deployment template URLs changed'
        );
        check(str_contains($home, 'const homeUrl = "/";'), 'Root home URL was not generated');
        check(str_contains($home, "fetch(homeUrl + '?' + params"), 'Root fetch URL was not generated');
        check(str_contains($home, "history.replaceState(null, '', homeUrl + '?' + params"), 'Root history URL was not generated');
        [$status, $search] = request_app('GET', '/?q=zelda');
        check($status === 200 && str_contains($search, 'Link') && !str_contains($search, '>Mario<'), 'Search filter failed');

        $mario = $db->query("SELECT id FROM items WHERE name = 'Mario'")->fetchColumn();
        [$status, , $location] = request_app('POST', '/items/' . $mario . '/copies', [
            'status' => 'wishlist',
            'estimated_price' => '9.50',
        ]);
        check($status === 303 && $location === '/items/' . $mario, 'Adding a wishlist copy failed');
        [$status, $home] = request_app('GET', '/');
        check(
            $status === 200
                && str_contains($home, '<a href="/?status=owned"><b>1</b> owned</a>')
                && str_contains($home, '<a href="/?status=wishlist"><b>1</b> on wishlist</a>')
                && str_contains($home, '<div><b>$0.00</b> spent</div>'),
            'Owned or wishlist stats did not link to their filtered results'
        );
        [$status, $wishlistResults] = request_app('GET', '/?status=wishlist');
        check(
            $status === 200 && str_contains($wishlistResults, '>Mario<') && !str_contains($wishlistResults, '>Link<'),
            'Wishlist stats destination did not show wishlist results'
        );
        [$status, $detail] = request_app('GET', '/items/' . $mario);
        check($status === 200 && str_contains($detail, 'value="9.50"') && str_contains($detail, 'Search eBay'), 'Wishlist detail failed');

        $copyId = (int)$db->query("SELECT id FROM copies WHERE item_id = {$mario} AND status = 'wishlist' ORDER BY id DESC LIMIT 1")->fetchColumn();
        [$status] = request_app('POST', '/copies/' . $copyId . '/estimate', ['estimate' => '-1']);
        check($status === 400, 'Negative estimate was accepted');
        [$status] = request_app('POST', '/copies/' . $copyId . '/estimate', ['estimate' => '12.25']);
        check($status === 303, 'Updating a wishlist estimate failed');
        [$status, $detail] = request_app('GET', '/items/' . $mario);
        check(str_contains($detail, 'value="12.25"'), 'Updated estimate was not shown');
        [$status] = request_app('POST', '/copies/' . $copyId . '/estimate', ['clear' => 'true']);
        [$status, $detail] = request_app('GET', '/items/' . $mario);
        check((bool)preg_match('/name="estimate"[^>]*value=""/', $detail), 'Clearing the wishlist estimate failed');
        request_app('POST', '/copies/' . $copyId . '/estimate', ['estimate' => '12.25']);
        [$status, $csv] = request_app('GET', '/export.csv');
        check($status === 200 && str_contains($csv, 'estimated_price') && str_contains($csv, 'Mario'), 'CSV export failed');
        [$status] = request_app('POST', '/copies/' . $copyId . '/own');
        check($status === 303, 'Wishlist-to-owned flow failed');
        [$status, $ownedResults] = request_app('GET', '/?status=owned');
        check(
            $status === 200 && str_contains($ownedResults, '>Mario<') && !str_contains($ownedResults, '>Link<'),
            'Owned stats destination did not show owned results'
        );
        check($db->query("SELECT estimated_price FROM copies WHERE id = {$copyId}")->fetchColumn() === null, 'Owned conversion did not clear the estimate');
        $game = $db->query("SELECT id FROM items WHERE name = 'Super Mario Odyssey'")->fetchColumn();
        [$status, $gameDetail] = request_app('GET', '/items/' . $game);
        check($status === 200 && str_contains($gameDetail, 'You own 1 of 2.'), 'Compatibility page did not reflect owned amiibo');
        [$status, $gameDetail] = request_app('GET', '/items/' . $lookupGameId);
        check(
            $status === 200
                && str_contains($gameDetail, 'action="/items/' . $lookupGameId . '/lookup-artwork"')
                && str_contains($gameDetail, 'Look up cover artwork'),
            'Game without artwork did not render the on-demand lookup form'
        );
        [$status] = request_app('POST', '/items/' . $lookupGameId . '/lookup-artwork', ['csrf_token' => 'invalid']);
        check($status === 403, 'Artwork lookup accepted an invalid CSRF token');
        [$status, , $location] = request_app('POST', '/items/' . $lookupGameId . '/lookup-artwork');
        check(
            $status === 303 && str_contains($location, '/items/' . $lookupGameId . '?artwork=missing_key'),
            'Missing API key did not produce a safe artwork lookup message'
        );
        [$status, $gameDetail] = request_app('GET', $location);
        check(
            $status === 200
                && str_contains($gameDetail, 'Set THEGAMESDB_API_KEY')
                && !str_contains($gameDetail, 'test-only-fake-key'),
            'Missing-key notice was not rendered safely'
        );
        [$status] = request_app('POST', '/items/' . $mario . '/delete');
        check($status === 400, 'Imported catalog item could be deleted');

        [$status, , $manualLocation] = request_app('POST', '/items', [
            'kind' => 'game',
            'name' => 'Metroid & Samus',
            'platform' => 'Switch',
        ]);
        check($status === 303 && preg_match('#^/items/[0-9]+$#', $manualLocation), 'Manual item creation failed');
        [$status, $manualDetail] = request_app('GET', $manualLocation);
        check($status === 200 && str_contains($manualDetail, 'Metroid &amp; Samus'), 'Manual item was not escaped and displayed');
        [$status] = request_app('POST', $manualLocation . '/delete');
        check($status === 303, 'Manual item deletion failed');

        [$status, $passwordPage] = request_app('GET', '/password');
        check($status === 200 && str_contains($passwordPage, 'name="csrf_token"'), 'Password change page is missing CSRF protection');
        [$status] = request_app('POST', '/password', [
            'csrf_token' => 'invalid',
            'current_password' => 'correct horse battery staple',
            'password' => 'a brand new secure password',
            'confirm_password' => 'a brand new secure password',
        ]);
        check($status === 403, 'Password change accepted an invalid CSRF token');
        [$status] = request_app('POST', '/password', [
            'current_password' => 'incorrect',
            'password' => 'a brand new secure password',
            'confirm_password' => 'a brand new secure password',
        ]);
        check($status === 400, 'Password change accepted an incorrect current password');
        [$status, , $location] = request_app('POST', '/password', [
            'current_password' => 'correct horse battery staple',
            'password' => 'a brand new secure password',
            'confirm_password' => 'a brand new secure password',
        ]);
        check($status === 303 && str_contains($location, '/password?changed=1'), 'Password change failed');
        $newHash = $db->query('SELECT password_hash FROM admin_account WHERE id = 1')->fetchColumn();
        check(password_verify('a brand new secure password', $newHash), 'Changed password was not saved');
        request_app('POST', '/logout');
        request_app('GET', '/login');
        [$status] = request_app('POST', '/login', ['username' => 'admin', 'password' => 'correct horse battery staple']);
        check($status === 401, 'Old password remained valid after password change');
        [$status, , $location] = request_app('POST', '/login', ['username' => 'admin', 'password' => 'a brand new secure password']);
        check($status === 303 && $location === '/', 'New password did not authenticate');

    } finally {
        proc_terminate($process);
        proc_close($process);
    }

    $serverPort = random_int(18000, 28000);
    $baseUrl = 'http://127.0.0.1:' . $serverPort;
    $csrfToken = null;
    $cookieHeader = '';
    $lastSetCookie = '';
    $environment['APP_BASE_PATH'] = '/shelf';
    $command = [PHP_BINARY];
    if (php_ini_loaded_file() === false) {
        $command = array_merge($command, [
            '-d',
            'extension_dir=' . ini_get('extension_dir'),
            '-d',
            'extension=pdo_sqlite',
        ]);
    }
    $command = array_merge($command, [
        '-S',
        '127.0.0.1:' . $serverPort,
        '-t',
        dirname(__DIR__) . '/public',
        dirname(__DIR__) . '/public/router.php',
    ]);
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $logPath, 'a'],
        2 => ['file', $logPath, 'a'],
    ], $pipes, dirname(__DIR__), $environment);
    check(is_resource($process), 'Could not start subdirectory test server');
    fclose($pipes[0]);
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            [$status, , $location] = request_app('GET', '/shelf/');
            if ($status === 303 && $location === '/shelf/login') {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        check($ready, 'Subdirectory PHP test server did not start');

        [$status, $login] = request_app('GET', '/shelf/login');
        check($status === 200 && str_contains($login, 'action="/shelf/login"'), 'Subdirectory login URL is incorrect');
        [$status, , $location] = request_app('POST', '/shelf/login', [
            'username' => 'admin',
            'password' => 'a brand new secure password',
        ]);
        check($status === 303 && $location === '/shelf/', 'Subdirectory login failed');
        check(
            stripos($lastSetCookie, 'Path=/shelf;') !== false
                && stripos($lastSetCookie, 'HttpOnly') !== false
                && stripos($lastSetCookie, 'SameSite=Lax') !== false,
            'Subdirectory session cookie is not restricted to the configured path'
        );
        [$status, $stylesheet] = request_app('GET', '/shelf/static/style.css');
        check(
            $status === 200
                && str_contains($stylesheet, '--bg: #f2f4f3;')
                && str_contains($stylesheet, 'body { margin: 0;'),
            'Subdirectory stylesheet was not served'
        );
        [$status, $home] = request_app('GET', '/shelf/');
        check(
            $status === 200
                && str_contains($home, 'Mario')
                && str_contains($home, 'href="/shelf/static/style.css"')
                && str_contains($home, 'href="/shelf/items/new"')
                && str_contains($home, 'href="/shelf/?status=owned"')
                && str_contains($home, 'href="/shelf/?status=wishlist"')
                && str_contains($home, 'action="/shelf/import/amiibo"')
                && str_contains($home, 'const homeUrl = "/shelf/";')
                && str_contains($home, "fetch(homeUrl + '?' + params")
                && str_contains($home, "history.replaceState(null, '', homeUrl + '?' + params"),
            'Subdirectory collection page URLs are incorrect'
        );
        [$status, $newItem] = request_app('GET', '/shelf/items/new');
        check($status === 200 && str_contains($newItem, 'action="/shelf/items"'), 'Subdirectory add-item form URL is incorrect');
        [$status] = request_app('GET', '/static/style.css');
        check($status === 404, 'Unprefixed asset was accepted for a subdirectory deployment');
        [$status] = request_app('GET', '/shelfish/items/new');
        check($status === 404, 'A non-matching base-path prefix was accepted');

        [$status, , $subdirectoryLocation] = request_app('POST', '/shelf/items', [
            'kind' => 'game',
            'name' => 'Subdirectory game',
        ]);
        check(
            $status === 303 && preg_match('#^/shelf/items/[0-9]+$#', $subdirectoryLocation),
            'Subdirectory item creation redirect omitted its base path'
        );
        [$status, $detail] = request_app('GET', $subdirectoryLocation);
        check(
            $status === 200
                && str_contains($detail, 'Subdirectory game')
                && str_contains($detail, 'action="' . $subdirectoryLocation . '/copies"'),
            'Subdirectory item detail page or form URL is incorrect'
        );
        [$status, $detail] = request_app('GET', '/shelf/items/' . $lookupGameId);
        check(
            $status === 200 && str_contains($detail, 'action="/shelf/items/' . $lookupGameId . '/lookup-artwork"'),
            'Subdirectory artwork lookup form omitted its base path'
        );
        [$status, , $location] = request_app('POST', '/shelf/items/' . $lookupGameId . '/lookup-artwork');
        check(
            $status === 303 && str_contains($location, '/shelf/items/' . $lookupGameId . '?artwork=missing_key'),
            'Subdirectory artwork lookup redirect omitted its base path'
        );
        [$status, , $copyLocation] = request_app('POST', $subdirectoryLocation . '/copies', [
            'status' => 'owned',
        ]);
        check($status === 303 && $copyLocation === $subdirectoryLocation, 'Subdirectory copy redirect omitted its base path');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
    echo "All PHP Shelf tests passed.\n";
} finally {
    $db = null;
    remove_tree($dataDir);
}

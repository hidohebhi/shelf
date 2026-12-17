<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/db.php';
require_once dirname(__DIR__) . '/app/importer.php';
require_once dirname(__DIR__) . '/app/paths.php';
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/thegamesdb.php';

start_app_session();

const PAGE_SIZE = 60;
const CONDITIONS = ['sealed', 'boxed', 'loose'];

function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safe_image_url(?string $value): string
{
    $scheme = strtolower((string)parse_url((string)$value, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? (string)$value : '';
}

function render(string $view, array $data = [], bool $layout = true): void
{
    extract($data, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/app/views/' . $view . '.php';
    $content = ob_get_clean();
    if (!$layout) {
        echo $content;
        return;
    }
    require dirname(__DIR__) . '/app/views/base.php';
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function not_found(string $message): never
{
    http_response_code(404);
    render('error', ['message' => $message]);
    exit;
}

function bad_request(string $message): never
{
    http_response_code(400);
    render('error', ['message' => $message]);
    exit;
}

function form_float(string $value): ?float
{
    $value = trim($value);
    if ($value === '' || !is_numeric($value)) {
        return null;
    }
    $number = (float)$value;
    return is_finite($number) ? $number : null;
}

function estimated_price(string $value): ?float
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $number = form_float($value);
    if ($number === null || $number < 0) {
        bad_request('Estimated price must be a non-negative number');
    }
    return $number;
}

function form_date(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : null;
}

function ebay_search_url(string $name): string
{
    return 'https://www.ebay.com/sch/i.html?' . http_build_query(['_nkw' => $name]);
}

function item_by_id(PDO $db, int $id): array
{
    $statement = $db->prepare('SELECT * FROM items WHERE id = ?');
    $statement->execute([$id]);
    $item = $statement->fetch();
    if (!$item) {
        not_found('Item not found');
    }
    return $item;
}

function copy_by_id(PDO $db, int $id): array
{
    $statement = $db->prepare('SELECT * FROM copies WHERE id = ?');
    $statement->execute([$id]);
    $copy = $statement->fetch();
    if (!$copy) {
        not_found('Copy not found');
    }
    return $copy;
}

function integer_route_id(string $value): int
{
    return ctype_digit($value) && (int)$value > 0 ? (int)$value : 0;
}

$path = app_request_path($_SERVER['REQUEST_URI'] ?? '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$db = database();

if ($path === null) {
    not_found('Page not found');
}

if ($method === 'POST' && !csrf_is_valid()) {
    http_response_code(403);
    render('error', ['message' => 'Invalid CSRF token. Reload the page and try again.'], false);
    exit;
}

if ($path === '/setup') {
    if (admin_account_exists($db)) {
        redirect(app_url(is_authenticated() ? '/' : '/login'));
    }
    if ($method === 'GET') {
        header('Cache-Control: no-store');
        render('setup', ['csrf' => csrf_field()], false);
        exit;
    }
    if ($method === 'POST') {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $message = password_policy_error($password);
        if ($message === null && !hash_equals($password, $confirm)) {
            $message = 'Passwords do not match.';
        }
        if ($message !== null) {
            http_response_code(400);
            render('setup', ['csrf' => csrf_field(), 'error' => $message], false);
            exit;
        }

        $db->exec('BEGIN IMMEDIATE');
        try {
            if (admin_account_exists($db)) {
                $db->exec('ROLLBACK');
                redirect(app_url('/login'));
            }
            $insert = $db->prepare('INSERT INTO admin_account (id, username, password_hash) VALUES (1, ?, ?)');
            $insert->execute(['admin', password_hash($password, PASSWORD_DEFAULT)]);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        regenerate_authenticated_session();
        redirect(app_url('/'));
    }
}

if ($path === '/login') {
    if (!admin_account_exists($db)) {
        redirect(app_url('/setup'));
    }
    if (is_authenticated()) {
        redirect(app_url('/'));
    }
    if ($method === 'GET') {
        header('Cache-Control: no-store');
        render('login', ['csrf' => csrf_field()], false);
        exit;
    }
    if ($method === 'POST') {
        $password = (string)($_POST['password'] ?? '');
        $statement = $db->prepare('SELECT password_hash FROM admin_account WHERE id = 1 AND username = ?');
        $statement->execute(['admin']);
        $hash = $statement->fetchColumn();
        if (is_string($hash) && password_verify($password, $hash)) {
            regenerate_authenticated_session();
            redirect(app_url('/'));
        }
        http_response_code(401);
        render('login', ['csrf' => csrf_field(), 'error' => 'Invalid username or password.'], false);
        exit;
    }
}

if ($path === '/logout' && $method === 'POST') {
    require_authentication();
    unset($_SESSION['authenticated']);
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    redirect(app_url('/login'));
}

if ($path === '/password') {
    require_authentication();
    if ($method === 'GET') {
        header('Cache-Control: no-store');
        render('password', ['csrf' => csrf_field()], false);
        exit;
    }
    if ($method === 'POST') {
        $current = (string)($_POST['current_password'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $statement = $db->prepare('SELECT password_hash FROM admin_account WHERE id = 1');
        $statement->execute();
        $hash = $statement->fetchColumn();
        if (!is_string($hash) || !password_verify($current, $hash)) {
            http_response_code(400);
            render('password', ['csrf' => csrf_field(), 'error' => 'Current password is incorrect.'], false);
            exit;
        }
        $message = password_policy_error($password);
        if ($message !== null) {
            http_response_code(400);
            render('password', ['csrf' => csrf_field(), 'error' => $message], false);
            exit;
        }
        if (!hash_equals($password, $confirm)) {
            http_response_code(400);
            render('password', ['csrf' => csrf_field(), 'error' => 'Passwords do not match.'], false);
            exit;
        }
        $update = $db->prepare('UPDATE admin_account SET password_hash = ? WHERE id = 1');
        $update->execute([password_hash($password, PASSWORD_DEFAULT)]);
        redirect(app_url('/password?changed=1'));
    }
}

if (!in_array($path, ['/setup', '/login'], true)) {
    if (!admin_account_exists($db)) {
        redirect(app_url('/setup'));
    }
    require_authentication();
}

if ($path === '/' && $method === 'GET') {
    $q = trim((string)($_GET['q'] ?? ''));
    $kind = (string)($_GET['kind'] ?? '');
    $status = (string)($_GET['status'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $partial = (int)($_GET['partial'] ?? 0) === 1;
    $conditions = [];
    $params = [];
    if ($q !== '') {
        $conditions[] = '(lower(i.name) LIKE lower(?) OR lower(i.series) LIKE lower(?))';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
    }
    if (in_array($kind, ['amiibo', 'game'], true)) {
        $conditions[] = 'i.kind = ?';
        $params[] = $kind;
    } else {
        $kind = '';
    }
    if (in_array($status, ['owned', 'wishlist'], true)) {
        $conditions[] = 'EXISTS (SELECT 1 FROM copies c WHERE c.item_id = i.id AND c.status = ?)';
        $params[] = $status;
    } elseif ($status === 'missing') {
        $conditions[] = 'NOT EXISTS (SELECT 1 FROM copies c WHERE c.item_id = i.id)';
    } else {
        $status = '';
    }
    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $count = $db->prepare('SELECT COUNT(*) FROM items i' . $where);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max((int)ceil($total / PAGE_SIZE), 1);
    $page = min($page, $pages);
    $itemsQuery = $db->prepare(
        'SELECT i.* FROM items i' . $where . ' ORDER BY i.kind, i.name LIMIT ? OFFSET ?'
    );
    foreach ($params as $index => $value) {
        $itemsQuery->bindValue($index + 1, $value);
    }
    $itemsQuery->bindValue(count($params) + 1, PAGE_SIZE, PDO::PARAM_INT);
    $itemsQuery->bindValue(count($params) + 2, ($page - 1) * PAGE_SIZE, PDO::PARAM_INT);
    $itemsQuery->execute();
    $items = $itemsQuery->fetchAll();
    $counts = [];
    if ($items) {
        $ids = array_column($items, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $countQuery = $db->prepare(
            "SELECT item_id, status, COUNT(*) AS n FROM copies WHERE item_id IN ({$placeholders}) GROUP BY item_id, status"
        );
        $countQuery->execute($ids);
        foreach ($countQuery->fetchAll() as $row) {
            $counts[$row['item_id']][$row['status']] = (int)$row['n'];
        }
    }
    $stats = [
        'catalog' => (int)$db->query('SELECT COUNT(*) FROM items')->fetchColumn(),
        'owned' => (int)$db->query("SELECT COUNT(DISTINCT item_id) FROM copies WHERE status = 'owned'")->fetchColumn(),
        'wishlist' => (int)$db->query("SELECT COUNT(DISTINCT item_id) FROM copies WHERE status = 'wishlist'")->fetchColumn(),
        'spent' => (float)$db->query("SELECT COALESCE(SUM(price), 0) FROM copies WHERE status = 'owned'")->fetchColumn(),
    ];
    $data = [
        'items' => $items,
        'counts' => $counts,
        'stats' => $stats,
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'q' => $q,
        'kind' => $kind,
        'status' => $status,
        'qs' => http_build_query(['q' => $q, 'kind' => $kind, 'status' => $status]),
        'msg' => (string)($_GET['msg'] ?? ''),
    ];
    render($partial ? 'table' : 'index', $data, !$partial);
    exit;
}

if ($path === '/items/new' && $method === 'GET') {
    render('new_item');
    exit;
}

if ($path === '/items' && $method === 'POST') {
    $kind = in_array($_POST['kind'] ?? '', ['amiibo', 'game'], true) ? $_POST['kind'] : 'game';
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') {
        bad_request('Name is required');
    }
    $insert = $db->prepare(
        'INSERT INTO items (kind, name, platform, series) VALUES (?, ?, ?, ?)'
    );
    $insert->execute([
        $kind,
        $name,
        trim((string)($_POST['platform'] ?? '')) ?: null,
        trim((string)($_POST['series'] ?? '')) ?: null,
    ]);
    redirect(app_url('/items/' . $db->lastInsertId()));
}

if (preg_match('#^/items/([0-9]+)$#', $path, $match) && $method === 'GET') {
    $item = item_by_id($db, integer_route_id($match[1]));
    $copiesQuery = $db->prepare(
        'SELECT * FROM copies WHERE item_id = ? ORDER BY status, purchase_date'
    );
    $copiesQuery->execute([$item['id']]);
    $copies = $copiesQuery->fetchAll();
    $mine = $item['kind'] === 'amiibo' ? 'amiibo_id' : 'game_id';
    $other = $item['kind'] === 'amiibo' ? 'game_id' : 'amiibo_id';
    $linksQuery = $db->prepare(
        "SELECT c.usage, i.*, EXISTS (
            SELECT 1 FROM copies owned WHERE owned.item_id = i.id AND owned.status = 'owned'
        ) AS owned
        FROM compat c JOIN items i ON i.id = c.{$other}
        WHERE c.{$mine} = ? ORDER BY i.platform, i.name"
    );
    $linksQuery->execute([$item['id']]);
    $links = $linksQuery->fetchAll();
    usort($links, static fn(array $a, array $b): int => (int)$b['owned'] <=> (int)$a['owned']);
    $ownedLinks = count(array_filter($links, static fn(array $link): bool => (bool)$link['owned']));
    $artworkMessages = [
        'saved' => 'Cover found and saved.',
        'existing' => 'This game already has artwork; the existing image was left unchanged.',
        'missing_key' => 'Artwork lookup is not configured. Set THEGAMESDB_API_KEY in the server environment and try again.',
        'no_match' => 'No unambiguous exact game and platform match with a front cover was found.',
        'provider_error' => 'TheGamesDB could not be reached or returned an invalid response. Try again later.',
        'not_game' => 'Artwork lookup is only available for games.',
    ];
    render('item', [
        'item' => $item,
        'copies' => $copies,
        'links' => $links,
        'conditions' => CONDITIONS,
        'ownedLinks' => $ownedLinks,
        'ebaySearchUrl' => ebay_search_url($item['name']),
        'artworkMessage' => $artworkMessages[(string)($_GET['artwork'] ?? '')] ?? null,
    ]);
    exit;
}

if (preg_match('#^/items/([0-9]+)/lookup-artwork$#', $path, $match) && $method === 'POST') {
    $item = item_by_id($db, integer_route_id($match[1]));
    $result = lookup_and_cache_thegamesdb_artwork($db, $item);
    redirect(app_url('/items/' . $item['id']) . '?' . http_build_query(['artwork' => $result]));
}

if (preg_match('#^/items/([0-9]+)/copies$#', $path, $match) && $method === 'POST') {
    $itemId = integer_route_id($match[1]);
    item_by_id($db, $itemId);
    $status = in_array($_POST['status'] ?? '', ['owned', 'wishlist'], true) ? $_POST['status'] : 'owned';
    $condition = in_array($_POST['condition'] ?? '', CONDITIONS, true) ? $_POST['condition'] : null;
    $insert = $db->prepare(
        'INSERT INTO copies (item_id, status, condition, price, estimated_price, purchase_date, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([
        $itemId,
        $status,
        $condition,
        form_float((string)($_POST['price'] ?? '')),
        $status === 'wishlist' ? estimated_price((string)($_POST['estimated_price'] ?? '')) : null,
        form_date((string)($_POST['purchase_date'] ?? '')),
        trim((string)($_POST['notes'] ?? '')) ?: null,
    ]);
    redirect(app_url('/items/' . $itemId));
}

if (preg_match('#^/copies/([0-9]+)/estimate$#', $path, $match) && $method === 'POST') {
    $copy = copy_by_id($db, integer_route_id($match[1]));
    if ($copy['status'] !== 'wishlist') {
        bad_request('Estimated prices are only available for wishlist entries');
    }
    $estimate = isset($_POST['clear']) ? null : estimated_price((string)($_POST['estimate'] ?? ''));
    $update = $db->prepare('UPDATE copies SET estimated_price = ? WHERE id = ?');
    $update->execute([$estimate, $copy['id']]);
    redirect(app_url('/items/' . $copy['item_id']));
}

if (preg_match('#^/copies/([0-9]+)/own$#', $path, $match) && $method === 'POST') {
    $copy = copy_by_id($db, integer_route_id($match[1]));
    $update = $db->prepare(
        "UPDATE copies SET status = 'owned', purchase_date = COALESCE(purchase_date, date('now')),
         estimated_price = NULL WHERE id = ?"
    );
    $update->execute([$copy['id']]);
    redirect(app_url('/items/' . $copy['item_id']));
}

if (preg_match('#^/copies/([0-9]+)/delete$#', $path, $match) && $method === 'POST') {
    $copy = copy_by_id($db, integer_route_id($match[1]));
    $delete = $db->prepare('DELETE FROM copies WHERE id = ?');
    $delete->execute([$copy['id']]);
    redirect(app_url('/items/' . $copy['item_id']));
}

if (preg_match('#^/items/([0-9]+)/delete$#', $path, $match) && $method === 'POST') {
    $item = item_by_id($db, integer_route_id($match[1]));
    if ($item['external_id'] !== null) {
        bad_request("Imported catalog entries can't be deleted");
    }
    $delete = $db->prepare('DELETE FROM items WHERE id = ?');
    $delete->execute([$item['id']]);
    redirect(app_url('/'));
}

if ($path === '/import/amiibo' && $method === 'POST') {
    try {
        $stats = import_amiibo($db);
        $message = "Imported {$stats['amiibo']} new amiibo, {$stats['games']} new games and {$stats['links']} compatibility links.";
    } catch (Throwable $error) {
        $message = 'Import failed: ' . $error->getMessage();
    }
    redirect(app_url('/') . '?' . http_build_query(['msg' => $message]));
}

if ($path === '/export.csv' && $method === 'GET') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="collection.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['kind', 'name', 'platform', 'series', 'status', 'condition', 'price', 'estimated_price', 'purchase_date', 'notes']);
    $rows = $db->query(
        'SELECT i.kind, i.name, i.platform, i.series, c.status, c.condition, c.price,
         c.estimated_price, c.purchase_date, c.notes
         FROM items i JOIN copies c ON c.item_id = i.id ORDER BY i.kind, i.name'
    );
    while ($row = $rows->fetch()) {
        fputcsv($output, array_map(static fn($value): string => $value === null ? '' : (string)$value, array_values($row)));
    }
    fclose($output);
    exit;
}

not_found('Page not found');

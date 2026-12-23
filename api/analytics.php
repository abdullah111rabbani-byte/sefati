<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

ini_set('display_errors', '0');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigin = rtrim((string) getenv('APP_ORIGIN'), '/');
if ($origin !== '' && $origin !== $allowedOrigin) {
    jsonResponse(['error' => 'Origin not allowed'], 403);
}

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => getenv('APP_ENV') === 'production',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$dbPath = getenv('ANALYTICS_DB') ?: __DIR__ . '/../data/analytics.sqlite';
$dbDirectory = dirname($dbPath);
if (!is_dir($dbDirectory) && !mkdir($dbDirectory, 0700, true)) {
    jsonResponse(['error' => 'Analytics storage unavailable'], 500);
}

try {
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    initializeSchema($db);
} catch (Throwable $error) {
    jsonResponse(['error' => 'Analytics service unavailable'], 500);
}

$action = $_GET['action'] ?? '';
if ($action === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = jsonInput()['action'] ?? '';
}

try {
    switch ($action) {
        case 'login':
            requireMethod('POST');
            requireCsrf();
            login($db);
            break;
        case 'logout':
            requireMethod('POST');
            requireAuth();
            requireCsrf();
            session_destroy();
            jsonResponse(['ok' => true]);
            break;
        case 'session':
            requireMethod('GET');
            requireAuth();
            jsonResponse(['authenticated' => true, 'csrf' => $_SESSION['csrf'] ?? null]);
            break;
        case 'dashboard':
            requireMethod('GET');
            requireAuth();
            jsonResponse(dashboardData($db));
            break;
        case 'track':
            requireMethod('POST');
            requirePublicOrigin();
            trackVisit($db);
            break;
        case 'lead':
            requireMethod('POST');
            requirePublicOrigin();
            recordLead($db);
            break;
        default:
            jsonResponse(['error' => 'Unknown action'], 404);
    }
} catch (HttpException $error) {
    jsonResponse(['error' => $error->getMessage()], $error->getCode());
}

function initializeSchema(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS visits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        visitor_hash TEXT NOT NULL,
        path TEXT NOT NULL,
        referrer_host TEXT,
        occurred_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS visits_occurred_idx ON visits(occurred_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS visits_visitor_idx ON visits(visitor_hash)');
    $db->exec('CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT,
        phone TEXT,
        service TEXT NOT NULL,
        marketplace TEXT,
        message TEXT,
        status TEXT NOT NULL,
        visitor_hash TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS leads_created_idx ON leads(created_at)');
}

function jsonInput(): array {
    static $data;
    if ($data !== null) return $data;
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

function requireMethod(string $method): void {
    if ($_SERVER['REQUEST_METHOD'] !== $method) throw new HttpException('Method not allowed', 405);
}

function requirePublicOrigin(): void {
    $allowedOrigin = rtrim((string) getenv('APP_ORIGIN'), '/');
    $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($allowedOrigin === '' || ($requestOrigin !== '' && $requestOrigin !== $allowedOrigin)) {
        throw new HttpException('Public API origin is not configured', 503);
    }
}

function requireCsrf(): void {
    if (empty($_SESSION['admin_authenticated'])) {
        if (empty($_SESSION['csrf']) && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return;
    }
    if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        throw new HttpException('Invalid request token', 403);
    }
}

function requireAuth(): void {
    if (!hash_equals('1', (string) ($_SESSION['admin_authenticated'] ?? ''))) {
        throw new HttpException('Authentication required', 401);
    }
}

function login(PDO $db): void {
    $input = jsonInput();
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $key = hash('sha256', (string) $_SERVER['REMOTE_ADDR'] . '|' . $username);
    $attemptKey = 'attempts:' . $key;
    $untilKey = 'locked_until:' . $key;
    if ((int) ($_SESSION[$untilKey] ?? 0) > time()) throw new HttpException('Too many attempts', 429);

    $expectedUser = (string) getenv('ADMIN_USERNAME');
    $expectedHash = (string) getenv('ADMIN_PASSWORD_HASH');
    $valid = $username !== '' && $username === $expectedUser && password_verify($password, $expectedHash);
    if (!$valid) {
        $attempts = (int) ($_SESSION[$attemptKey] ?? 0) + 1;
        $_SESSION[$attemptKey] = $attempts;
        if ($attempts >= 5) {
            $_SESSION[$untilKey] = time() + 900;
            unset($_SESSION[$attemptKey]);
        }
        throw new HttpException('Invalid credentials', 401);
    }

    session_regenerate_id(true);
    $_SESSION['admin_authenticated'] = '1';
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    unset($_SESSION[$attemptKey], $_SESSION[$untilKey]);
    jsonResponse(['ok' => true, 'csrf' => $_SESSION['csrf']]);
}

function trackVisit(PDO $db): void {
    $input = jsonInput();
    $consent = ($input['consent'] ?? '') === 'granted';
    if (!$consent) jsonResponse(['ok' => true, 'tracked' => false]);

    $path = normalizePath((string) ($input['path'] ?? '/'));
    $referrer = parse_url((string) ($input['referrer'] ?? ''), PHP_URL_HOST);
    $statement = $db->prepare('INSERT INTO visits(visitor_hash,path,referrer_host) VALUES(?,?,?)');
    $statement->execute([visitorHash(), $path, is_string($referrer) ? substr($referrer, 0, 200) : null]);
    jsonResponse(['ok' => true, 'tracked' => true]);
}

function recordLead(PDO $db): void {
    $input = jsonInput();
    $required = ['name', 'email', 'service'];
    foreach ($required as $field) {
        if (trim((string) ($input[$field] ?? '')) === '') throw new HttpException('Missing required field', 422);
    }
    $email = trim((string) $input['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new HttpException('Invalid email', 422);

    $statement = $db->prepare('INSERT INTO leads(name,email,phone,service,marketplace,message,status,visitor_hash) VALUES(?,?,?,?,?,?,?,?)');
    $statement->execute([
        substr(trim((string) $input['name']), 0, 120),
        substr($email, 0, 254),
        substr(trim((string) $input['phone'] ?? ''), 0, 50),
        substr(trim((string) $input['service']), 0, 160),
        substr(trim((string) $input['marketplace'] ?? ''), 0, 80),
        substr(trim((string) $input['message'] ?? ''), 0, 5000),
        'Successful',
        visitorHash(),
    ]);
    jsonResponse(['ok' => true, 'lead_id' => (int) $db->lastInsertId()]);
}

function dashboardData(PDO $db): array {
    $from = validDate($_GET['from'] ?? '') ?: date('Y-m-d', strtotime('-29 days'));
    $to = validDate($_GET['to'] ?? '') ?: date('Y-m-d');
    if ($from > $to) throw new HttpException('Invalid date range', 422);

    $rangeSql = "occurred_at >= ? AND occurred_at < date(?, '+1 day')";
    $summary = $db->prepare("SELECT
        COUNT(*) AS total_visitors,
        COUNT(DISTINCT visitor_hash) AS unique_visitors,
        (SELECT COUNT(*) FROM leads WHERE created_at >= ? AND created_at < date(?, '+1 day')) AS total_leads,
        (SELECT COUNT(*) FROM leads WHERE status='Successful' AND created_at >= ? AND created_at < date(?, '+1 day')) AS successful_leads
        FROM visits WHERE $rangeSql");
    $summary->execute([$from, $to, $from, $to, $from, $to]);
    $summaryData = $summary->fetch();
    $conversion = (int) $summaryData['unique_visitors'] > 0
        ? (int) $summaryData['successful_leads'] / (int) $summaryData['unique_visitors'] * 100
        : 0;

    $seriesStatement = $db->prepare("SELECT date(occurred_at) AS date, COUNT(*) AS count
        FROM visits WHERE $rangeSql GROUP BY date(occurred_at) ORDER BY date(occurred_at)");
    $seriesStatement->execute([$from, $to]);

    $leadStatement = $db->prepare("SELECT name,email,phone,service,marketplace,status,created_at
        FROM leads WHERE created_at >= ? AND created_at < date(?, '+1 day') ORDER BY created_at DESC LIMIT 100");
    $leadStatement->execute([$from, $to]);

    $periodStatement = $db->query("SELECT
        (SELECT COUNT(*) FROM visits WHERE occurred_at >= date('now')) AS today,
        (SELECT COUNT(*) FROM visits WHERE occurred_at >= date('now','-6 days')) AS week,
        (SELECT COUNT(*) FROM visits WHERE occurred_at >= date('now','start of month')) AS month")->fetch();

    $serviceStatement = $db->prepare("SELECT service AS name, COUNT(*) AS count FROM leads
        WHERE created_at >= ? AND created_at < date(?, '+1 day') GROUP BY service ORDER BY count DESC LIMIT 5");
    $serviceStatement->execute([$from, $to]);

    return [
        'summary' => [
            'total_visitors' => (int) $summaryData['total_visitors'],
            'unique_visitors' => (int) $summaryData['unique_visitors'],
            'total_leads' => (int) $summaryData['total_leads'],
            'successful_leads' => (int) $summaryData['successful_leads'],
            'conversion_rate' => round($conversion, 1),
        ],
        'periods' => array_map('intval', $periodStatement),
        'series' => array_map(function (array $row): array { return ['date' => $row['date'], 'count' => (int) $row['count']]; }, $seriesStatement->fetchAll()),
        'services' => $serviceStatement->fetchAll(),
        'leads' => $leadStatement->fetchAll(),
    ];
}

function visitorHash(): string {
    $salt = (string) getenv('ANALYTICS_HASH_SALT');
    if (strlen($salt) < 32) throw new HttpException('Analytics hash salt is not configured', 503);
    $currentDay = date('Y-m-d');
    $proxyAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    return hash('sha256', $currentDay . '|' . $proxyAddress . '|' . $userAgent . '|' . $salt);
}

function validDate(string $date): ?string {
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date ? $date : null;
}

function normalizePath(string $path): string {
    $path = parse_url($path, PHP_URL_PATH);
    return is_string($path) ? substr($path, 0, 500) : '/';
}

function jsonResponse(array $payload, int $status = 200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

class HttpException extends RuntimeException {}

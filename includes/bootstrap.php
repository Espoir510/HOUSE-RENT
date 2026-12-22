<?php
declare(strict_types=1);

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function db(): PDO
{
    static $connection;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $name = getenv('DB_NAME') ?: 'haven_key';
    $user = getenv('DB_USER') ?: 'root';
    $password = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '';
    $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4';

    $connection = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $connection;
}

function load_exchange_rate_snapshot(PDO $pdo): array
{
    $select = $pdo->prepare('SELECT rates_json, fetched_at, last_attempt_at FROM exchange_rate_cache WHERE base_currency = ?');
    $select->execute(['USD']);
    $cached = $select->fetch() ?: null;
    $rates = $cached && $cached['rates_json'] ? json_decode($cached['rates_json'], true) : [];
    if (!is_array($rates)) {
        error_log('Haven & Key exchange-rate cache contains invalid JSON.');
        $rates = [];
    }

    $fetchedAt = $cached['fetched_at'] ?? null;
    $lastAttempt = $cached['last_attempt_at'] ?? null;
    $fresh = $fetchedAt && strtotime($fetchedAt . ' UTC') >= time() - 36 * 3600;
    $retryAllowed = !$lastAttempt || strtotime($lastAttempt) < time() - 6 * 3600;
    if (!$fresh && $retryAllowed) {
        $pdo->prepare("INSERT IGNORE INTO exchange_rate_cache (base_currency) VALUES ('USD')")->execute();
        $pdo->prepare("UPDATE exchange_rate_cache SET last_attempt_at = NOW() WHERE base_currency = 'USD'")->execute();
        if (function_exists('curl_init')) {
            $request = curl_init('https://open.er-api.com/v6/latest/USD');
            curl_setopt_array($request, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'HavenAndKey/1.0 currency display',
            ]);
            $response = curl_exec($request);
            $httpStatus = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
            $requestError = curl_error($request);
            curl_close($request);
            $payload = is_string($response) ? json_decode($response, true) : null;
            if ($httpStatus === 200 && is_array($payload) && ($payload['result'] ?? '') === 'success' && ($payload['base_code'] ?? '') === 'USD' && is_array($payload['rates'] ?? null)) {
                $validRates = ['USD' => 1.0];
                foreach ($payload['rates'] as $code => $rate) {
                    if (preg_match('/^[A-Z]{3}$/', (string) $code) && is_numeric($rate) && (float) $rate > 0) {
                        $validRates[$code] = (float) $rate;
                    }
                }
                $updatedAt = isset($payload['time_last_update_unix']) ? gmdate('Y-m-d H:i:s', (int) $payload['time_last_update_unix']) : gmdate('Y-m-d H:i:s');
                $saveRates = $pdo->prepare('UPDATE exchange_rate_cache SET rates_json = ?, fetched_at = ? WHERE base_currency = ?');
                $saveRates->execute([json_encode($validRates, JSON_THROW_ON_ERROR), $updatedAt, 'USD']);
                $rates = $validRates;
                $fetchedAt = $updatedAt;
                $fresh = true;
            } else {
                error_log('Haven & Key exchange-rate refresh failed. HTTP ' . $httpStatus . ($requestError !== '' ? ': ' . $requestError : '.'));
            }
        } else {
            error_log('Haven & Key exchange-rate refresh unavailable because PHP cURL is not enabled.');
        }
    }

    return [
        'rates' => $rates,
        'fetched_at' => $fetchedAt,
        'available' => isset($rates['USD']) && count($rates) > 1,
        'stale' => !$fresh,
    ];
}

function exchange_rate_currency_codes(array $snapshot): array
{
    $codes = array_keys($snapshot['rates'] ?? []);
    $codes = array_merge($codes, ['KES', 'TZS', 'UGX', 'USD', 'EUR', 'GBP']);
    $codes = array_values(array_unique(array_filter($codes, function ($code) {
        return is_string($code) && preg_match('/^[A-Z]{3}$/', $code);
    })));
    sort($codes);
    return $codes;
}

function is_supported_currency(PDO $pdo, string $code): bool
{
    if (!preg_match('/^[A-Z]{3}$/', $code)) {
        return false;
    }
    $select = $pdo->prepare('SELECT rates_json FROM exchange_rate_cache WHERE base_currency = ?');
    $select->execute(['USD']);
    $rates = json_decode((string) $select->fetchColumn(), true);
    $codes = is_array($rates) ? array_keys($rates) : [];
    return in_array($code, array_merge($codes, ['KES', 'TZS', 'UGX', 'USD', 'EUR', 'GBP']), true);
}

function convert_currency(float $amount, string $from, string $to, array $snapshot): ?float
{
    if ($from === $to) {
        return round($amount, 2);
    }
    $fromRate = $snapshot['rates'][$from] ?? null;
    $toRate = $snapshot['rates'][$to] ?? null;
    if (!is_numeric($fromRate) || !is_numeric($toRate) || (float) $fromRate <= 0 || (float) $toRate <= 0) {
        return null;
    }
    return round($amount * (float) $toRate / (float) $fromRate, 2);
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page_url(string $page, array $params = []): string
{
    return '?' . http_build_query(array_merge(['page' => $page], $params));
}

function redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = (string) ($_POST['csrf_token'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page, and try again.');
    }
}

function flash(string $message, string $kind = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'kind' => $kind];
}

function take_flash(): ?array
{
    $message = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($message) ? $message : null;
}

function current_user(PDO $pdo): ?array
{
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id < 1) {
        return null;
    }
    $statement = $pdo->prepare("SELECT id, name, email, role, status FROM users WHERE id = ? AND status = 'active' AND password_hash IS NOT NULL");
    $statement->execute([$id]);
    $user = $statement->fetch();
    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

function require_roles(?array $user, array $roles): void
{
    if (!$user) {
        redirect(page_url('login'));
    }
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function store_upload(string $field, bool $required, bool $private, bool $imageOnly = false): ?array
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) {
            throw new InvalidArgumentException('Please choose the required document.');
        }
        return null;
    }

    return store_uploaded_file($_FILES[$field], $private, $imageOnly);
}

function store_uploads(string $field, bool $private, bool $imageOnly = false, int $maxFiles = 5): array
{
    if (empty($_FILES[$field])) {
        return [];
    }

    $files = $_FILES[$field];
    if (!isset($files['name'], $files['type'], $files['tmp_name'], $files['error'], $files['size']) || !is_array($files['name'])) {
        throw new InvalidArgumentException('The selected files could not be received.');
    }
    if (count($files['name']) > $maxFiles) {
        throw new InvalidArgumentException('Choose no more than ' . $maxFiles . ' images at a time.');
    }

    $uploads = [];
    try {
        foreach (array_keys($files['name']) as $index) {
            if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $uploads[] = store_uploaded_file([
                'name' => $files['name'][$index],
                'type' => $files['type'][$index],
                'tmp_name' => $files['tmp_name'][$index],
                'error' => $files['error'][$index],
                'size' => $files['size'][$index],
            ], $private, $imageOnly);
        }
    } catch (Throwable $exception) {
        foreach ($uploads as $upload) {
            discard_upload($upload);
        }
        throw $exception;
    }

    return $uploads;
}

function store_uploaded_file(array $file, bool $private, bool $imageOnly): array
{
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('The uploaded file could not be received.');
    }
    if ($file['size'] < 1 || $file['size'] > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Files must be no larger than 10 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extensions[$mime])) {
        throw new InvalidArgumentException('Upload a PDF, JPG, PNG, or WebP file.');
    }
    if ($imageOnly && !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new InvalidArgumentException('Upload a JPG, PNG, or WebP image.');
    }
    if (strpos($mime, 'image/') === 0 && @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('The uploaded image is invalid.');
    }

    $directory = dirname(__DIR__) . ($private ? '/storage/private' : '/uploads');
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('The upload directory could not be created.');
    }
    $filename = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('The uploaded file could not be saved.');
    }

    return [
        'path' => $private ? 'storage/private/' . $filename : 'uploads/' . $filename,
        'mime' => $mime,
        'size' => (int) $file['size'],
        'original_name' => basename((string) $file['name']),
    ];
}

function rental_custom_options(PDO $pdo, string $category): array
{
    $builtInOptions = [
        'property_type' => ['house', 'apartment', 'townhouse', 'studio', 'other'],
        'employment_status' => ['employed', 'self-employed', 'other income', 'other'],
        'income_source' => ['salary / wages', 'self-employment', 'business income', 'rental income', 'pension / retirement', 'investments', 'family support', 'government assistance', 'other'],
    ];
    if (!array_key_exists($category, $builtInOptions)) {
        throw new InvalidArgumentException('Choose a supported rental option category.');
    }

    $statement = $pdo->prepare('SELECT option_value FROM rental_custom_options WHERE category = ? ORDER BY option_value');
    $statement->execute([$category]);
    $values = $statement->fetchAll(PDO::FETCH_COLUMN);
    $builtIns = $builtInOptions[$category];

    return array_values(array_filter($values, function ($value) use ($builtIns) {
        return !in_array(strtolower(trim((string) $value)), $builtIns, true);
    }));
}

function save_rental_custom_option(PDO $pdo, string $category, string $value, ?int $userId = null): string
{
    $builtInOptions = [
        'property_type' => ['house', 'apartment', 'townhouse', 'studio', 'other'],
        'employment_status' => ['employed', 'self-employed', 'other income', 'other'],
        'income_source' => ['salary / wages', 'self-employment', 'business income', 'rental income', 'pension / retirement', 'investments', 'family support', 'government assistance', 'other'],
    ];
    if (!array_key_exists($category, $builtInOptions)) {
        throw new InvalidArgumentException('Choose a supported rental option category.');
    }
    $value = trim($value);
    $maxLength = $category === 'employment_status' ? 60 : 80;
    if ($value === '' || strlen($value) > $maxLength) {
        throw new InvalidArgumentException('Enter an option between 1 and ' . $maxLength . ' characters.');
    }

    $builtIns = $builtInOptions[$category];
    if (in_array(strtolower($value), $builtIns, true)) {
        return $value;
    }

    $statement = $pdo->prepare('INSERT IGNORE INTO rental_custom_options (category, option_value, created_by) VALUES (?, ?, ?)');
    $statement->execute([$category, $value, $userId]);
    $savedOption = $pdo->prepare('SELECT option_value FROM rental_custom_options WHERE category = ? AND option_value = ? LIMIT 1');
    $savedOption->execute([$category, $value]);
    return (string) ($savedOption->fetchColumn() ?: $value);
}

function discard_upload(?array $upload): void
{
    if (!$upload) {
        return;
    }

    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $upload['path']);
    if (is_file($path) && !unlink($path)) {
        error_log('Haven & Key could not remove an uploaded file after a failed save.');
    }
}

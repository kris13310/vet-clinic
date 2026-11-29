<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function auth_reply(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function auth_input(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}
function public_user(array $row): array {
    return [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['full_name'] ?? $row['name'] ?? ''),
        'full_name' => (string)($row['full_name'] ?? $row['name'] ?? ''),
        'username' => (string)($row['username'] ?? ''),
        'email' => (string)($row['email'] ?? ''),
        'role' => (string)($row['role'] ?? 'Pet Owner'),
        'status' => (string)($row['status'] ?? 'Active'),
        'auth_version' => (int)($row['auth_version'] ?? 1),
    ];
}
function auth_rate_limit(PDO $pdo, string $bucket, int $maxAttempts, int $windowSeconds): bool {
    // Expire abandoned IP/account buckets so this table cannot grow forever.
    $pdo->exec("DELETE FROM public.auth_rate_limits WHERE window_started_at < now() - interval '24 hours'");
    $sql = "INSERT INTO public.auth_rate_limits (bucket_key, window_started_at, attempts)
            VALUES (?, now(), 1)
            ON CONFLICT (bucket_key) DO UPDATE SET
              attempts = CASE WHEN public.auth_rate_limits.window_started_at <= now() - make_interval(secs => CAST(? AS integer))
                THEN 1 ELSE public.auth_rate_limits.attempts + 1 END,
              window_started_at = CASE WHEN public.auth_rate_limits.window_started_at <= now() - make_interval(secs => CAST(? AS integer))
                THEN now() ELSE public.auth_rate_limits.window_started_at END
            RETURNING attempts";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$bucket, $windowSeconds, $windowSeconds]);
    return (int)$stmt->fetchColumn() <= $maxAttempts;
}
function auth_client_ip(): string {
    // Vercel appends the connecting client address to X-Forwarded-For.
    // Use the final valid hop, not the first (which can be supplied by a client),
    // so callers cannot trivially rotate the IP-based registration/reset buckets.
    $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($forwarded !== '') {
        $chain = array_reverse(array_map('trim', explode(',', $forwarded)));
        foreach ($chain as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP)) return $candidate;
        }
    }
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : 'unknown';
}
$action = (string)($_GET['action'] ?? '');
if ($action === 'me') {
    $current = $_SESSION['account'] ?? null;
    if (!is_array($current) || empty($current['id'])) auth_reply(401, ['success'=>false, 'message'=>'You are not signed in.']);
    auth_reply(200, ['success'=>true, 'user'=>$current]);
}
if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time()-42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    auth_reply(200, ['success'=>true, 'message'=>'Signed out.']);
}
if (!in_array($action, ['register','login'], true)) auth_reply(400, ['success'=>false, 'message'=>'Unknown authentication action.']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') auth_reply(405, ['success'=>false, 'message'=>'Use POST for this action.']);
$data = auth_input();

try {
    $ipKey = hash('sha256', auth_client_ip());
    $username = trim((string)($data['username'] ?? ''));
    $password = (string)($data['password'] ?? '');
    if ($username === '' || $password === '') auth_reply(422, ['success'=>false, 'message'=>'Enter your username and password.']);
    if (strlen($password) > 72) auth_reply(422, ['success'=>false, 'message'=>'Password cannot exceed 72 bytes.']);
    if ($action === 'register') {
        if (!auth_rate_limit($pdo, 'register-ip:' . $ipKey, 10, 3600)) {
            auth_reply(429, ['success'=>false, 'message'=>'Too many registration attempts. Please try again in an hour.']);
        }
        $name = trim((string)($data['name'] ?? ''));
        $email = trim((string)($data['email'] ?? ''));
        if ($name === '' || $email === '') auth_reply(422, ['success'=>false, 'message'=>'Enter your full name and email.']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) auth_reply(422, ['success'=>false, 'message'=>'Enter a valid email address (up to 190 characters).']);
        if (mb_strlen($name) > 120 || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) auth_reply(422, ['success'=>false, 'message'=>'Use a username of 3-50 letters, numbers, dots, underscores, or hyphens.']);
        if (strlen($password) < 8 || strlen($password) > 72) auth_reply(422, ['success'=>false, 'message'=>'Password must be between 8 and 72 bytes.']);
        $check = $pdo->prepare('SELECT username, email FROM users WHERE LOWER(username) = LOWER(:username) OR LOWER(email) = LOWER(:email) LIMIT 1');
        $check->execute(['username'=>$username, 'email'=>$email]);
        $existing = $check->fetch();
        if ($existing) {
            if (strcasecmp((string)$existing['username'], $username) === 0) auth_reply(409, ['success'=>false, 'message'=>'That username is already taken.']);
            auth_reply(409, ['success'=>false, 'message'=>'An account with that email already exists.']);
        }
        // Public registrations are held inactive until an administrator approves them.
        // The existing Users screen lets an administrator activate Pet Owner accounts.
        $id = db_insert($pdo, "INSERT INTO users (full_name, username, email, password_hash, role, status) VALUES (:name, :username, :email, :hash, 'Pet Owner', 'Inactive')", ['name'=>$name, 'username'=>$username, 'email'=>$email, 'hash'=>password_hash($password, PASSWORD_DEFAULT)]);
        $row = ['id'=>$id, 'full_name'=>$name, 'username'=>$username, 'email'=>$email, 'role'=>'Pet Owner', 'status'=>'Inactive'];
        auth_reply(201, ['success'=>true, 'user'=>public_user($row), 'message'=>'Your account has been created and is waiting for administrator approval. You can sign in after the clinic activates it.']);
    }

    $loginKey = hash('sha256', strtolower($username));
    // Limit by account as well as IP+account, so rotating/spoofing forwarded IPs
    // cannot bypass the protection for one targeted username.
    if (!auth_rate_limit($pdo, 'login-account:' . $loginKey, 5, 900)
        || !auth_rate_limit($pdo, 'login:' . $ipKey . ':' . $loginKey, 5, 900)) {
        auth_reply(429, ['success'=>false, 'message'=>'Too many sign-in attempts. Please try again in 15 minutes.']);
    }
    $stmt = $pdo->prepare('SELECT id, full_name, username, email, password_hash, role, status, auth_version FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($password, (string)$row['password_hash'])) auth_reply(401, ['success'=>false, 'message'=>'Incorrect username or password.']);
    if (($row['status'] ?? 'Active') !== 'Active') auth_reply(403, ['success'=>false, 'message'=>'This account is inactive or awaiting administrator approval. Please contact the clinic administrator.']);
    // Successful authentication must not count toward the failed-login throttle.
    $pdo->prepare('DELETE FROM public.auth_rate_limits WHERE bucket_key IN (?, ?)')
        ->execute(['login-account:' . $loginKey, 'login:' . $ipKey . ':' . $loginKey]);
    session_regenerate_id(true);
    $_SESSION['account'] = public_user($row);
    // The session store retains inactive sessions for eight hours; persist the browser cookie for the same period only when requested.
    if (!empty($data['remember'])) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires' => time() + 28800,
            'path' => $cookie['path'] ?: '/',
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'] ?? 'Lax',
        ]);
    }
    auth_reply(200, ['success'=>true, 'user'=>$_SESSION['account']]);
} catch (Throwable $e) {
    error_log('Authentication endpoint error: '.$e->getMessage());
    auth_reply(500, ['success'=>false, 'message'=>'The server could not process your request. Check the Supabase connection settings in Vercel and that supabase/schema.sql was run.']);
}

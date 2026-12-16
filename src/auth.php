<?php
declare(strict_types=1);

const LOGIN_COOKIE = 'bookshelf_login';
const LOGIN_DAYS = 90;
const LOGIN_WINDOW_MINUTES = 15;
const LOGIN_MAX_PER_IP = 10;
const LOGIN_MAX_PER_USER = 50;
const PASSWORD_MIN = 12;

class LoginError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 401)
    {
        parent::__construct($message);
    }
}

function auth_set_cookie(string $token, int $expires): void
{
    setcookie(LOGIN_COOKIE, $token, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function auth_token_hash(): ?string
{
    $token = $_COOKIE[LOGIN_COOKIE] ?? null;
    return is_string($token) && $token !== '' ? hash('sha256', $token) : null;
}

/** ログイン中の利用者。していなければ null。使い続けている間は期限を延ばす */
function auth_user(PDO $db): ?array
{
    $hash = auth_token_hash();
    if ($hash === null) return null;
    $stmt = $db->prepare('SELECT u.id, u.username, s.expires_at < NOW() + INTERVAL ' . (LOGIN_DAYS - 1) . ' DAY AS renew
        FROM login_sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > NOW()');
    $stmt->execute([$hash]);
    $user = $stmt->fetch();
    if (!$user) return null;
    if ($user['renew']) {
        $db->prepare('UPDATE login_sessions SET expires_at = NOW() + INTERVAL ' . LOGIN_DAYS . ' DAY WHERE token_hash = ?')->execute([$hash]);
        auth_set_cookie($_COOKIE[LOGIN_COOKIE], time() + LOGIN_DAYS * 86400);
    }
    return ['id' => (int) $user['id'], 'username' => $user['username']];
}

function user_exists(PDO $db, int $id): bool
{
    $stmt = $db->prepare('SELECT 1 FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (bool) $stmt->fetchColumn();
}

function auth_check_limit(PDO $db, string $username, string $ip): void
{
    $stmt = $db->prepare('SELECT COALESCE(SUM(ip = ?), 0) AS by_ip, COALESCE(SUM(username = ?), 0) AS by_user
        FROM login_failures WHERE failed_at > NOW() - INTERVAL ' . LOGIN_WINDOW_MINUTES . ' MINUTE');
    $stmt->execute([$ip, $username]);
    $n = $stmt->fetch();
    if ($n['by_ip'] >= LOGIN_MAX_PER_IP || $n['by_user'] >= LOGIN_MAX_PER_USER) {
        throw new LoginError('ログインの失敗が続いたため、一時的に止めています。' . LOGIN_WINDOW_MINUTES . '分ほど待ってからお試しください', 429);
    }
}

function auth_record_failure(PDO $db, string $username, string $ip): void
{
    $db->prepare('INSERT INTO login_failures (username, ip) VALUES (?, ?)')->execute([$username, $ip]);
}

function auth_login(PDO $db, string $username, string $password, string $ip): array
{
    $username = mb_substr(trim($username), 0, 50);
    auth_check_limit($db, $username, $ip);
    $stmt = $db->prepare('SELECT id, username, password_hash FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    // 利用者がいなくても同じだけ時間をかけ、ユーザー名の有無を悟らせない
    $hash = $user ? $user['password_hash'] : password_hash('dummy', PASSWORD_DEFAULT);
    if (!password_verify($password, $hash) || !$user) {
        auth_record_failure($db, $username, $ip);
        throw new LoginError('ユーザー名かパスワードが違います');
    }
    $db->exec('DELETE FROM login_sessions WHERE expires_at < NOW()');
    $db->exec('DELETE FROM login_failures WHERE failed_at < NOW() - INTERVAL 1 DAY');
    $token = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO login_sessions (token_hash, user_id, expires_at) VALUES (?, ?, NOW() + INTERVAL ' . LOGIN_DAYS . ' DAY)')
        ->execute([hash('sha256', $token), $user['id']]);
    auth_set_cookie($token, time() + LOGIN_DAYS * 86400);
    return ['username' => $user['username']];
}

function auth_logout(PDO $db): array
{
    $db->prepare('DELETE FROM login_sessions WHERE token_hash = ?')->execute([auth_token_hash() ?? '']);
    auth_set_cookie('', 1);
    return ['ok' => true];
}

function auth_check_new_password(string $password): void
{
    if (mb_strlen($password) < PASSWORD_MIN) throw new InputError('新しいパスワードは' . PASSWORD_MIN . '文字以上にしてください');
    // bcrypt は73バイト目以降を無視する
    if (strlen($password) > 72) throw new InputError('新しいパスワードが長すぎます（半角72文字まで）');
}

/** パスワードを変え、この端末以外をログアウトさせる */
function auth_change_password(PDO $db, array $user, string $current, string $new, string $ip): array
{
    auth_check_limit($db, $user['username'], $ip);
    $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$user['id']]);
    if (!password_verify($current, (string) $stmt->fetchColumn())) {
        auth_record_failure($db, $user['username'], $ip);
        throw new InputError('今のパスワードが違います');
    }
    auth_check_new_password($new);
    $db->beginTransaction();
    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
    $db->prepare('DELETE FROM login_sessions WHERE user_id = ? AND token_hash <> ?')->execute([$user['id'], auth_token_hash() ?? '']);
    $db->commit();
    return ['ok' => true];
}

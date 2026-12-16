<?php
declare(strict_types=1);
ini_set('display_errors', '0');

// 本体（src/ など）の場所。public/ のままなら1つ上。
// public/ の中身だけを公開フォルダに置いた場合は、公開フォルダより上（Webから見えない場所）に my-bookshelf-app/ という名前で置く
$root = null;
for ($d = dirname(__DIR__), $i = 0; $i < 3 && $root === null; $i++, $d = dirname($d)) {
    foreach ([$d, "$d/my-bookshelf-app"] as $c) {
        if (is_file("$c/src/db.php")) { $root = $c; break; }
    }
}
if ($root === null) {
    http_response_code(500);
    exit('本体のフォルダ（my-bookshelf-app）が見つかりません');
}
require $root . '/src/db.php';
require $root . '/src/classify.php';
require $root . '/src/openbd.php';
require $root . '/src/books.php';
require $root . '/src/textnorm.php';
require $root . '/src/isbn_search.php';
require $root . '/src/book_edit.php';
require $root . '/src/shelves.php';
require $root . '/src/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $route = $_SERVER['REQUEST_METHOD'] . ' ' . (is_string($_GET['action'] ?? null) ? $_GET['action'] : '');
    $in = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // 他サイトのフォームからの送信（CSRF）を防ぐ。独自ヘッダーは同一サイトのJSからしか付けられない
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'bookshelf') respond(['error' => '不正なリクエストです'], 403);
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) throw new InputError('リクエストの形式が不正です');
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $str = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    if ($route === 'POST login') respond(auth_login(db(), $str('username'), $str('password'), $ip));

    // ここから下は、ログインしていないと使えない
    $user = auth_user(db()) ?? respond(['error' => 'ログインしてください', 'login' => true], 401);
    // 見るだけなら家族の本棚も指定できる。変更は、常にログイン中の本人の本だけ
    $owner = $user['id'];
    if (is_string($_GET['owner'] ?? null) && $_GET['owner'] !== '') {
        $owner = (int) $_GET['owner'];
        if (!user_exists(db(), $owner)) throw new InputError('このアカウントは見つかりません');
    }
    switch ($route) {
        case 'GET me':
            respond(['username' => $user['username']]);
        case 'POST logout':
            respond(auth_logout(db()));
        case 'POST password':
            respond(auth_change_password(db(), $user, $str('current'), $str('new'), $ip));
        case 'GET meta':
            respond(books_meta(db(), $owner, $user));
        case 'GET books':
            respond(books_list(db(), $owner, array_filter($_GET, 'is_string')));
        case 'GET book':
            respond(book_get(db(), (int) ($_GET['id'] ?? 0)));
        case 'GET ndl':
            respond(book_ndl_lookup(db(), $user['id'], is_string($_GET['isbn'] ?? null) ? $_GET['isbn'] : '', isset($_GET['quick'])));
        case 'GET candidates':
            $q = array_map(fn($k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '', ['word', 'title', 'author', 'series']);
            respond(book_isbn_candidates(db(), $user['id'], ...$q));
        case 'POST save':
            respond(book_save(db(), $user['id'], $in));
        case 'POST delete':
            respond(book_delete(db(), $user['id'], (int) ($in['id'] ?? 0)));
        case 'POST shelves':
            respond(shelves_save(db(), $user['id'], $in));
        case 'POST shelve':
            respond(shelve_by_isbn(db(), $user['id'], $str('isbn'), (int) ($in['shelf_id'] ?? 0), ($in['add'] ?? false) === true));
        case 'POST bulk':
            if (!is_array($in['ids'] ?? null)) throw new InputError('リクエストの形式が不正です');
            respond(books_bulk_update(db(), $user['id'], $in['ids'], (string) ($in['field'] ?? ''), (string) ($in['value'] ?? '')));
        default:
            respond(['error' => '見つかりません'], 404);
    }
} catch (InputError $e) {
    respond(['error' => $e->getMessage()], 400);
} catch (LoginError $e) {
    respond(['error' => $e->getMessage()], $e->status);
} catch (NdlUnavailable $e) {
    error_log($e->getMessage());
    respond(['error' => '国立国会図書館に接続できませんでした', 'ndl' => $e->reason, 'retry_after' => $e->retryAfter], 503);
} catch (Throwable $e) {
    error_log((string) $e);
    respond(['error' => $e instanceof PDOException && (int) $e->getCode() === 2002
        ? 'データベースに接続できません。MySQL（MariaDB）が起動しているか確認してください。'
        : 'サーバーでエラーが発生しました'], 500);
}

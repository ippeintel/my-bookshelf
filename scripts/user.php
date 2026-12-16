<?php
// アカウントの管理。パスワードは標準入力の1行目から読む（コマンド履歴に残さないため）
//   php scripts/user.php list
//   php scripts/user.php set ユーザー名 [本棚の名前…]  … 追加（本棚も作る）。すでにあればパスワードを変更
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/books.php';
require dirname(__DIR__) . '/src/auth.php';

[$command, $name] = [$argv[1] ?? '', trim($argv[2] ?? '')];
if ($command === 'list') {
    foreach (db()->query('SELECT username, created_at FROM users ORDER BY id') as $u) echo "{$u['username']}\t{$u['created_at']}\n";
} elseif ($command === 'set' && $name !== '' && mb_strlen($name) <= 50) {
    if (stream_isatty(STDIN)) fwrite(STDERR, 'パスワード（' . PASSWORD_MIN . "文字以上、画面に表示されます）: ");
    $password = rtrim((string) fgets(STDIN), "\r\n");
    try {
        auth_check_new_password($password);
    } catch (InputError $e) {
        exit($e->getMessage() . "\n");
    }
    db()->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)')
        ->execute([$name, password_hash($password, PASSWORD_DEFAULT)]);
    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$name]);
    $id = (int) $stmt->fetchColumn();
    if (!db()->query("SELECT COUNT(*) FROM shelves WHERE user_id = $id")->fetchColumn()) {
        $add = db()->prepare('INSERT INTO shelves (user_id, name, sort_order, is_digital) VALUES (?, ?, ?, ?)');
        foreach (array_slice($argv, 3) ?: ['本棚', 'Kindle', '（未設定）'] as $i => $shelf) {
            $add->execute([$id, $shelf, $shelf === '（未設定）' ? 9999 : ($i + 1) * 10, $shelf === 'Kindle' ? 1 : 0]);
        }
    }
    db()->prepare('DELETE s FROM login_sessions s JOIN users u ON u.id = s.user_id WHERE u.username = ?')->execute([$name]);
    echo "{$name} を設定しました\n";
} else {
    exit("使い方: php scripts/user.php list | set ユーザー名 [本棚の名前…]\n");
}

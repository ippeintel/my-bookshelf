<?php
// データベースを data/backup/ に書き出す。サーバーの Cron から毎日実行する。60日より古いものは消す
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/src/db.php';

const KEEP_DAYS = 60;
$c = app_config()['db'];
$dir = dirname(__DIR__) . '/data/backup';
if (!is_dir($dir)) mkdir($dir, 0700, true);
$file = $dir . '/daily_' . date('Ymd') . '.sql.gz';

// パスワードをコマンドラインに出さないため、一時ファイルで渡す
$cnf = tempnam(sys_get_temp_dir(), 'cnf');
chmod($cnf, 0600);
file_put_contents($cnf, "[client]\nhost={$c['host']}\nuser={$c['user']}\npassword=\"" . addcslashes($c['password'], '"\\') . "\"\n");
$cmd = ['mysqldump', "--defaults-extra-file=$cnf", '--default-character-set=utf8mb4', '--single-transaction', '--no-tablespaces'];
foreach (['login_sessions', 'login_failures'] as $t) $cmd[] = "--ignore-table={$c['name']}.$t";
$cmd[] = $c['name'];
$p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
$dump = $p ? stream_get_contents($pipes[1]) : '';
$code = $p ? proc_close($p) : 1;
unlink($cnf);

if ($code !== 0 || !str_contains(substr($dump, -200), 'Dump completed')) {
    fwrite(STDERR, "my本棚のバックアップに失敗しました（終了コード {$code}）\n");
    exit(1);
}
file_put_contents("$file.tmp", gzencode($dump, 9));
chmod("$file.tmp", 0600);
rename("$file.tmp", $file);
foreach (glob("$dir/daily_*.sql.gz") as $old) {
    if (filemtime($old) < time() - KEEP_DAYS * 86400) unlink($old);
}

<?php
/**
 * ブクログのエクスポートCSVを取り込む（CLI専用）
 *
 *   php scripts/import_booklog.php data/booklog_xxx.csv --user=ユーザー名 [--reset] [--dry-run]
 *
 *   --user     誰の蔵書として取り込むか
 *   --reset    その人の本・所有・読書記録を全削除してから取り込む（本棚と、ほかの人の本は残す）
 *   --dry-run  DBに書き込まず、集計結果だけ表示する
 *
 * 取り込みルール
 *   - 読書状況: 読み終わった→read / いま読んでる→reading / 積読・未設定→tsundoku
 *   - 読了日があれば reading_logs に日付で記録（時刻は捨てる）
 *   - タグ「所有していない/所持していない/図書館/PrimeReading/KindleUnlimited」→ 所有なし（読書記録のみ）
 *   - タグ「売却済み」→ 所有（status=sold、本棚なし）。「所有していない」より優先
 *   - タグ「Kindle」または ISBNなしの電子書籍 → 本棚「Kindle」
 *   - それ以外 → 本棚「（未設定）」
 *   - ISBNなし（雑誌以外）→ needs_paper_isbn=1（後で紙版に置き換える）
 *   - 所有状態を表すタグ（Kindle/所有していない/売却済み）はタグとしては残さない
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/classify.php';
require dirname(__DIR__) . '/src/textnorm.php';

$args   = array_slice($argv, 1);
$reset  = in_array('--reset', $args, true);
$dryRun = in_array('--dry-run', $args, true);
$name   = (string) preg_replace('/^--user=/', '', current(preg_grep('/^--user=/', $args)) ?: '');
$files  = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
if (count($files) !== 1 || !is_file($files[0]) || $name === '') {
    fwrite(STDERR, "使い方: php scripts/import_booklog.php <CSVファイル> --user=ユーザー名 [--reset] [--dry-run]\n");
    exit(1);
}

// ---- CSV読み込み（Shift_JIS / ヘッダーなし / 17列） ----
$raw = file_get_contents($files[0]);
if (!mb_check_encoding($raw, 'UTF-8')) {
    $raw = mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
}
$raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
$fh = fopen('php://memory', 'r+');
fwrite($fh, $raw);
rewind($fh);

$COLS = ['service_id', 'item_id', 'isbn13', 'category', 'rating', 'status', 'review', 'tags',
         'memo', 'registered_at', 'read_at', 'title', 'author', 'publisher', 'year', 'genre', 'pages'];
$rows = [];
$line = 0;
while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $line++;
    if ($r === [null]) continue;
    if (count($r) !== count($COLS)) {
        fwrite(STDERR, "{$line}件目: 列数が " . count($r) . " です（想定 " . count($COLS) . "）。中止します。\n");
        exit(1);
    }
    $rows[] = array_combine($COLS, array_map('trim', $r));
}

// ---- 変換ルール ----
const TAG_ALIASES = [
    'kindle'          => 'Kindle',
    'primereading'    => 'PrimeReading',
    'kindleunlimited' => 'KindleUnlimited',
    '所持していない'  => '所有していない',
];
const NOT_OWNED_TAGS  = ['所有していない', '図書館', 'PrimeReading', 'KindleUnlimited'];
const OWNERSHIP_TAGS  = ['Kindle', '所有していない', '売却済み'];   // 構造化するのでタグとしては残さない
const STATUS_MAP      = ['読み終わった' => 'read', 'いま読んでる' => 'reading', '積読' => 'tsundoku', '' => 'tsundoku'];

function normalize_tags(string $s): array
{
    $out = [];
    foreach (preg_split('/[,、\s]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) as $t) {
        $out[] = TAG_ALIASES[mb_strtolower($t)] ?? TAG_ALIASES[$t] ?? $t;
    }
    return array_values(array_unique($out));
}

function nullable(string $s): ?string { return $s === '' ? null : $s; }

function date_part(string $s): ?string
{
    return preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) ? $m[1] : null;
}

$plan  = [];
$stats = ['books' => 0, 'copies_owned' => 0, 'copies_sold' => 0, 'not_owned' => 0,
          'kindle' => 0, 'needs_paper_isbn' => 0, 'logs' => 0, 'unknown_status' => []];

foreach ($rows as $r) {
    if (!array_key_exists($r['status'], STATUS_MAP)) {
        $stats['unknown_status'][$r['status']] = true;
    }
    $tags     = normalize_tags($r['tags']);
    $isbn13   = preg_match('/^97[89]\d{10}$/', $r['isbn13']) ? $r['isbn13'] : null;
    $isEbook  = $r['genre'] === '電子書籍';
    $notOwned = (bool) array_intersect($tags, NOT_OWNED_TAGS);
    $sold     = in_array('売却済み', $tags, true);
    $isMag    = $r['genre'] === '雑誌' || $r['category'] === '雑誌';
    $kindle   = in_array('Kindle', $tags, true) || ($isEbook && $isbn13 === null);

    if ($sold)         { $copy = ['shelf' => null, 'status' => 'sold']; $stats['copies_sold']++; }
    elseif ($notOwned) { $copy = null; $stats['not_owned']++; }
    elseif ($kindle) { $copy = ['shelf' => 'Kindle', 'status' => 'owned']; $stats['copies_owned']++; $stats['kindle']++; }
    else             { $copy = ['shelf' => '（未設定）', 'status' => 'owned']; $stats['copies_owned']++; }

    $needsPaper = $isbn13 === null && !$isMag;
    if ($needsPaper) $stats['needs_paper_isbn']++;

    $finished = date_part($r['read_at']);
    if ($finished) $stats['logs']++;

    [$format, $genre] = classify_booklog_category(nullable($r['category']));
    [$title, $label] = split_title_label($r['title'], $r['publisher']);   // 「(新潮文庫)」などはレーベル欄へ
    $rating = (int) $r['rating'];
    $plan[] = [
        'book' => [
            'isbn13'           => $isbn13,
            'asin'             => nullable($r['item_id']),
            'title'            => $title,
            'series'           => $label,
            'author'           => nullable($r['author']),
            'publisher'        => nullable($r['publisher']),
            'published_year'   => ctype_digit($r['year']) ? (int) $r['year'] : null,
            'pages'            => ctype_digit($r['pages']) ? (int) $r['pages'] : null,
            'format'           => $format,
            'booklog_category' => nullable($r['category']),
            'reading_status'   => STATUS_MAP[$r['status']] ?? 'tsundoku',
            'rating'           => $rating >= 1 && $rating <= 5 ? $rating : null,
            'review'           => nullable($r['review']),
            'memo'             => nullable($r['memo']),
            'needs_paper_isbn' => $needsPaper ? 1 : 0,
            'source'           => 'booklog',
            'registered_at'    => nullable($r['registered_at']),
        ],
        'genre'    => $genre,
        'copy'     => $copy,
        'finished' => $finished,
        'tags'     => array_values(array_diff($tags, OWNERSHIP_TAGS)),
    ];
    $stats['books']++;
}

$stats['unknown_status'] = array_keys($stats['unknown_status']);
echo "取り込み予定:\n";
foreach ($stats as $k => $v) echo sprintf("  %-18s %s\n", $k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v);

if ($dryRun) { echo "（--dry-run のため書き込みません）\n"; exit(0); }

// ---- 書き込み ----
$pdo = db();
$st = $pdo->prepare('SELECT id FROM users WHERE username = ?');
$st->execute([$name]);
$userId = (int) $st->fetchColumn();
if (!$userId) { fwrite(STDERR, "アカウント「{$name}」がありません。\n"); exit(1); }
$existing = (int) $pdo->query("SELECT COUNT(*) FROM books WHERE user_id = $userId")->fetchColumn();
if ($existing > 0 && !$reset) {
    fwrite(STDERR, "books に既に {$existing} 件あります。入れ直す場合は --reset を付けてください。\n");
    exit(1);
}

$pdo->beginTransaction();
try {
    if ($reset) {
        $pdo->exec("DELETE FROM books WHERE user_id = $userId");   // 所有・読書記録・タグの紐づけは外部キーで一緒に消える
    }
    $shelfIds = $pdo->query("SELECT name, id FROM shelves WHERE user_id = $userId")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['Kindle', '（未設定）'] as $need) {
        if (!isset($shelfIds[$need])) throw new RuntimeException("本棚「{$need}」がありません。");
    }

    $genreIds = $pdo->query('SELECT name, id FROM genres')->fetchAll(PDO::FETCH_KEY_PAIR);

    $cols = array_merge(array_keys($plan[0]['book']), ['genre_id', 'user_id']);
    $insBook = $pdo->prepare(sprintf('INSERT INTO books (%s) VALUES (%s)',
        implode(',', $cols), implode(',', array_map(fn($c) => ":$c", $cols))));
    $insCopy = $pdo->prepare('INSERT INTO copies (book_id, shelf_id, status) VALUES (?, ?, ?)');
    $insLog  = $pdo->prepare('INSERT INTO reading_logs (book_id, finished_on) VALUES (?, ?)');
    $insTag  = $pdo->prepare('INSERT INTO tags (name) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
    $insBT   = $pdo->prepare('INSERT IGNORE INTO book_tags (book_id, tag_id) VALUES (?, ?)');

    foreach ($plan as $p) {
        $insBook->execute($p['book'] + ['genre_id' => $p['genre'] ? ($genreIds[$p['genre']] ?? null) : null, 'user_id' => $userId]);
        $bookId = (int) $pdo->lastInsertId();
        if ($p['copy']) {
            $insCopy->execute([$bookId, $p['copy']['shelf'] ? $shelfIds[$p['copy']['shelf']] : null, $p['copy']['status']]);
        }
        if ($p['finished']) $insLog->execute([$bookId, $p['finished']]);
        foreach ($p['tags'] as $t) {
            $insTag->execute([$t]);
            $insBT->execute([$bookId, (int) $pdo->lastInsertId()]);
        }
    }
    $pdo->commit();
    echo "取り込み完了: {$stats['books']} 冊\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "エラーのためロールバックしました: " . $e->getMessage() . "\n");
    exit(1);
}

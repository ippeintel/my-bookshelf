<?php
/**
 * 国立国会図書館サーチ（NDL）の情報で、登録済みの本の足りない項目を補う（CLI専用）。サーバーの Cron から毎晩実行する
 *
 *   php scripts/fill_from_ndl.php [--dry-run] [--limit=N]
 *
 *   --dry-run  DBに書き込まず、変更内容だけ表示する（NDLへの問い合わせとキャッシュ保存は行う）
 *   --limit=N  最大N冊まで（既定は40冊。残りは次の晩に回す）
 *
 * ルール
 *   - 対象は、NDLで未確認（ndl_checked_at が空）で、ISBNがある本
 *   - 空欄だけを埋める。画面で直した項目は上書きしない
 *   - ただし、この画面で登録した本の 著者・形態 が openBD の値のままなら、NDLの値に置き換える
 *     （openBD は共著者が1人だけのことが多いため）
 *   - タイトルは、openBD の値のままで後ろにシリーズ名と巻が付いているときだけ、それを外す（シリーズ欄に入るため）
 *   - NDLに無い本は、新刊でまだ載っていないことがあるので、登録から60日間は毎晩探し直す
 *   - NDLが混んでいて続けて失敗したら、その晩はやめる
 * 変更した内容は data/ndl_fill.log に残す。エラーのとき以外は何も表示しない（Cronのメールを減らすため。--dry-run では表示する）
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
date_default_timezone_set('Asia/Tokyo');
require dirname(__DIR__) . '/src/db.php';
require dirname(__DIR__) . '/src/classify.php';
require dirname(__DIR__) . '/src/openbd.php';

const NDL_INTERVAL_SEC = 15;
const MAX_FAILURES = 3;
const RETRY_DAYS = 60;
const LABELS = ['title' => 'タイトル', 'series_name' => 'シリーズ', 'series_no' => '巻', 'author' => '著者', 'publisher' => '出版社', 'published_year' => '出版年', 'pages' => 'ページ数',
                'series' => 'レーベル', 'format' => '形態', 'genre_id' => 'ジャンル'];

$dryRun = in_array('--dry-run', $argv, true);
$limit = 40;
foreach ($argv as $a) if (preg_match('/^--limit=(\d+)$/', $a, $m)) $limit = (int) $m[1];
$dataDir = dirname(__DIR__) . '/data';

$log = function (string $line) use ($dryRun, $dataDir): void {
    if ($dryRun) echo $line, "\n";
    else file_put_contents("$dataDir/ndl_fill.log", date('Y-m-d H:i:s ') . $line . "\n", FILE_APPEND | LOCK_EX);
};

$lock = fopen("$dataDir/ndl_fill.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;   // 前の実行がまだ動いている

$pdo = db();
$genreIds = $pdo->query('SELECT name, id FROM genres')->fetchAll(PDO::FETCH_KEY_PAIR);

/** 今の値と取得した値から、変える項目だけを返す。$openbd は、この画面で登録した本のときだけ渡す */
function ndl_changes(array $book, array $ndl, ?array $openbd, array $genreIds): array
{
    $format = format_from_ndl($ndl);
    $genre = $format === 'comic' ? '漫画' : genre_from_ndc($ndl['ndc']);
    $new = [
        'series_name' => $ndl['series_name'], 'series_no' => $ndl['series_no'],
        'author' => $ndl['author'], 'publisher' => $ndl['publisher'], 'published_year' => $ndl['year'], 'pages' => $ndl['pages'],
        'series' => $ndl['series'], 'format' => $format, 'genre_id' => $genre === null ? null : $genreIds[$genre],
    ];
    $replaceable = $openbd === null ? [] : ['author' => clean_author($openbd['author']), 'format' => $openbd['format']];
    $changes = [];
    // シリーズ名と巻は組で扱う。どちらかが入力済みなら触らない
    if ($book['series_name'] !== null || $book['series_no'] !== null) unset($new['series_name'], $new['series_no']);
    elseif ($new['series_name'] !== null && $openbd !== null && $book['title'] === clean_ndl_title($openbd['title'])) {
        $split = split_series_title($book['title'], [$new['series_name']]);
        if ($split) $changes['title'] = $split[0];
    }
    foreach ($new as $k => $v) {
        if ($v === null || (string) $v === (string) $book[$k]) continue;
        if ($book[$k] === null || (isset($replaceable[$k]) && $book[$k] === $replaceable[$k])) $changes[$k] = $v;
    }
    return $changes;
}

// NDLに無い本が毎晩先頭に来て、ほかの本が後回しになり続けないよう、順番は毎回変える
$books = $pdo->query("SELECT id, isbn13, title, source, registered_at > NOW() - INTERVAL " . RETRY_DAYS . " DAY AS is_new
                        FROM books WHERE isbn13 IS NOT NULL AND ndl_checked_at IS NULL ORDER BY RAND() LIMIT $limit")->fetchAll();
$count = ['補った' => 0, '変更なし' => 0, 'NDLに無い' => 0, '取得できず' => 0];
$failures = 0;
$asked = false;

foreach ($books as $b) {
    $isbn = $b['isbn13'];
    if (!is_file("$dataDir/cache/ndl/$isbn.xml")) {
        if ($asked) sleep(NDL_INTERVAL_SEC);   // NDLに負荷をかけないよう間隔をあける
        $asked = true;
    }
    try {
        $ndl = ndl_lookup_isbn($isbn, "$dataDir/cache/ndl", 3);
        $openbd = $b['source'] === 'manual' && $ndl !== null ? openbd_lookup($isbn) : null;
        $failures = 0;
    } catch (NdlUnavailable $e) {
        $count['取得できず']++;
        if (++$failures >= MAX_FAILURES) { $log("続けて{$failures}回失敗したので、今回はここまでにします: {$e->getMessage()}"); break; }
        continue;
    }
    if ($ndl === null) {
        $count['NDLに無い']++;
        if (!$b['is_new'] && !$dryRun) {
            $pdo->prepare('UPDATE books SET ndl_checked_at = NOW(), updated_at = updated_at WHERE id = ? AND isbn13 = ?')->execute([$b['id'], $isbn]);
        }
        continue;
    }

    // 問い合わせている間に画面で変更されることがあるので、今の値を読み直してから決める
    $pdo->beginTransaction();
    $st = $pdo->prepare('SELECT ' . implode(', ', array_keys(LABELS)) . ' FROM books WHERE id = ? AND isbn13 = ? FOR UPDATE');
    $st->execute([$b['id'], $isbn]);
    $now = $st->fetch();
    if ($now) {
        $changes = ndl_changes($now, $ndl, $openbd, $genreIds);
        $count[$changes ? '補った' : '変更なし']++;
        if (!$dryRun) {
            $set = implode('', array_map(fn($k) => "$k = :$k, ", array_keys($changes)));
            $pdo->prepare("UPDATE books SET {$set}ndc = :ndc, size_cm = :size_cm, ndl_checked_at = NOW() WHERE id = :id")
                ->execute($changes + ['ndc' => $ndl['ndc'], 'size_cm' => $ndl['size_cm'], 'id' => $b['id']]);
        }
    }
    $pdo->commit();
    if ($now && $changes) {
        $show = fn($k, $v) => match (true) {
            $v === null => '空欄', $k === 'format' => FORMATS[$v], $k === 'genre_id' => array_search($v, $genreIds), default => $v };
        $log("{$b['title']}（id {$b['id']}）: " . implode('、', array_map(
            fn($k) => LABELS[$k] . ' ' . $show($k, $now[$k]) . '→' . $show($k, $changes[$k]), array_keys($changes))));
    }
}
if ($books) $log('対象' . count($books) . '冊: ' . implode('、', array_map(fn($k, $n) => "$k $n", array_keys($count), $count)));

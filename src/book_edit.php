<?php
/** 1冊ごとの取得・保存・削除、NDLからの書誌取得 */
declare(strict_types=1);

/** 誰の本でも見られる（家族の本棚の閲覧用） */
function book_get(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT id, user_id, isbn13, asin, title, series_name, series_no, author, publisher, published_year, pages, series, format, genre_id,
                                reading_status, rating, review, memo, needs_paper_isbn, registered_at FROM books WHERE id = ?');
    $st->execute([$id]);
    $book = $st->fetch();
    if (!$book) throw new InputError('この本は見つかりません（削除された可能性があります）');

    $rows = function (string $sql) use ($pdo, $id): array {
        $st = $pdo->prepare($sql);
        $st->execute([$id]);
        return $st->fetchAll();
    };
    return [
        'book'   => $book,
        'search_word' => search_title($book['title']),
        'copies' => $rows('SELECT id, shelf_id, status FROM copies WHERE book_id = ? ORDER BY id'),
        'logs'   => $rows('SELECT id, started_on, finished_on FROM reading_logs WHERE book_id = ?
                            ORDER BY COALESCE(finished_on, started_on), id'),
        'tags'   => array_column($rows('SELECT t.name FROM tags t JOIN book_tags bt ON bt.tag_id = t.id
                                         WHERE bt.book_id = ? ORDER BY t.name'), 'name'),
    ];
}

/** 文字列項目。前後の空白を除き、空なら null。DBが黙って切り詰める設定でも欠けないよう長さを確認する */
function input_text(array $in, string $key, string $label, int $max): ?string
{
    $v = $in[$key] ?? '';
    if (!is_scalar($v)) throw new InputError("{$label}の形式が不正です");
    $v = trim(str_replace("\r\n", "\n", (string) $v));
    if (mb_strlen($v) > $max) throw new InputError("{$label}は{$max}文字以内にしてください");
    return $v === '' ? null : $v;
}

function input_int(array $in, string $key, string $label, int $min, int $max): ?int
{
    $v = input_text($in, $key, $label, 20);
    if ($v === null) return null;
    if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) throw new InputError("{$label}は{$min}〜{$max}の数字にしてください");
    return (int) $v;
}

function input_date(array $in, string $key, string $label): ?string
{
    $v = input_text($in, $key, $label, 20);
    if ($v === null) return null;
    if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        throw new InputError("{$label}の日付が正しくありません");
    }
    return $v;
}

/** 本・所有・読書記録をまとめて保存する。$user 自身の本だけが対象。copies と logs は送られた内容に置き換える（無くなった行は削除）。id が 0 なら新しく登録する */
function book_save(PDO $pdo, int $user, array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    $b = $in['book'] ?? null;
    if (!is_array($b) || !is_array($in['copies'] ?? null) || !is_array($in['logs'] ?? null)) {
        throw new InputError('リクエストの形式が不正です');
    }

    $isbnText = input_text($b, 'isbn13', 'ISBN', 30);
    $isbn = $isbnText === null ? null : parse_isbn($isbnText);
    if ($isbnText !== null && $isbn === null) throw new InputError('ISBNが正しくありません。数字を確認してください');

    $row = [
        'isbn13'         => $isbn,
        'title'          => input_text($b, 'title', 'タイトル', 500),
        'series_name'    => input_text($b, 'series_name', 'シリーズ', 255),
        'series_no'      => input_text($b, 'series_no', '巻', 20),
        'author'         => input_text($b, 'author', '著者', 500),
        'publisher'      => input_text($b, 'publisher', '出版社', 255),
        'published_year' => input_int($b, 'published_year', '出版年', 1000, 2999),
        'pages'          => input_int($b, 'pages', 'ページ数', 1, 99999),
        'series'         => input_text($b, 'series', 'レーベル', 255),
        'format'         => input_text($b, 'format', '形態', 20),
        'genre_id'       => input_int($b, 'genre_id', 'ジャンル', 1, PHP_INT_MAX),
        'reading_status' => input_text($b, 'reading_status', '読書状況', 20),
        'rating'         => input_int($b, 'rating', '評価', 1, 5),
        'review'         => input_text($b, 'review', 'レビュー', 15000),   // TEXT は 65,535 バイト（4バイト文字でも収まる長さ）
        'memo'           => input_text($b, 'memo', 'メモ', 15000),
    ];
    if ($row['title'] === null) throw new InputError('タイトルを入力してください');
    if ($row['format'] !== null && !isset(FORMATS[$row['format']])) throw new InputError('形態の値が不正です');
    if (!isset(READING_STATUSES[$row['reading_status'] ?? ''])) throw new InputError('読書状況の値が不正です');

    $shelfIds = $pdo->query("SELECT id FROM shelves WHERE user_id = $user")->fetchAll(PDO::FETCH_COLUMN);
    $copies = [];
    foreach ($in['copies'] as $c) {
        if (!is_array($c) || !isset(COPY_STATUSES[$c['status'] ?? ''])) throw new InputError('所有の値が不正です');
        $shelf = null;   // 手放した本は本棚なし
        if ($c['status'] === 'owned') {
            $shelf = (int) ($c['shelf_id'] ?? 0);
            if (!in_array($shelf, $shelfIds)) throw new InputError('本棚を選んでください');
        }
        $copies[] = ['id' => (int) ($c['id'] ?? 0), 'shelf_id' => $shelf, 'status' => $c['status']];
    }
    $logs = [];
    foreach ($in['logs'] as $l) {
        if (!is_array($l)) throw new InputError('読書記録の形式が不正です');
        $start = input_date($l, 'started_on', '読み始めた日');
        $end = input_date($l, 'finished_on', '読了日');
        if ($start === null && $end === null) throw new InputError('読書記録には日付を入れてください（不要な行は削除してください）');
        if ($start !== null && $end !== null && $start > $end) throw new InputError('読了日が、読み始めた日より前になっています');
        $logs[] = ['id' => (int) ($l['id'] ?? 0), 'started_on' => $start, 'finished_on' => $end];
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT isbn13 FROM books WHERE id = ? AND user_id = ? FOR UPDATE');
        $st->execute([$id, $user]);
        $old = $st->fetch();
        if ($id !== 0 && !$old) throw new InputError('この本は見つかりません（削除された可能性があります）');

        if ($isbn !== null) {
            $st = $pdo->prepare('SELECT title FROM books WHERE user_id = ? AND isbn13 = ? AND id <> ?');
            $st->execute([$user, $isbn, $id]);
            $dup = $st->fetchColumn();
            if ($dup !== false) throw new InputError("同じISBNの本がすでに登録されています: {$dup}");
        }
        if ($row['genre_id'] !== null) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM genres WHERE id = ?');
            $st->execute([$row['genre_id']]);
            if (!$st->fetchColumn()) throw new InputError('ジャンルの値が不正です');
        }

        if ($id === 0) {
            $pdo->prepare('INSERT INTO books (user_id, source, registered_at, ' . implode(', ', array_keys($row)) . ")
                VALUES (:user_id, 'manual', NOW(), :" . implode(', :', array_keys($row)) . ')')->execute($row + ['user_id' => $user]);
            $id = (int) $pdo->lastInsertId();
            $old = ['isbn13' => $isbn];
        }
        $set = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($row)));
        if ($isbn !== $old['isbn13']) {
            // 別の版になったので、NDLの確認をやり直せるようにする（scripts/fill_from_ndl.php の対象に戻す）
            $set .= ', ndc = NULL, size_cm = NULL, ndl_checked_at = NULL';
            if ($isbn !== null) $set .= ', needs_paper_isbn = 0';
        }
        $pdo->prepare("UPDATE books SET $set WHERE id = :id")->execute($row + ['id' => $id]);

        save_children($pdo, 'copies', $id, $copies, ['shelf_id', 'status']);
        save_children($pdo, 'reading_logs', $id, $logs, ['started_on', 'finished_on']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return book_get($pdo, $id);
}

/** 子テーブルの行を、送られた内容に合わせて追加・更新・削除する。画面に無い列（メモなど）は残す */
function save_children(PDO $pdo, string $table, int $bookId, array $items, array $cols): void
{
    $st = $pdo->prepare("SELECT id FROM $table WHERE book_id = ?");
    $st->execute([$bookId]);
    $existing = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $kept = [];
    foreach ($items as $it) {
        $values = array_map(fn($c) => $it[$c], $cols);
        if ($it['id']) {
            if (!in_array($it['id'], $existing, true) || in_array($it['id'], $kept, true)) {
                throw new InputError('ほかの画面で変更されています。開き直してください');
            }
            $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
            $pdo->prepare("UPDATE $table SET $set WHERE id = ?")->execute([...$values, $it['id']]);
            $kept[] = $it['id'];
        } else {
            $marks = implode(', ', array_fill(0, count($cols) + 1, '?'));
            $pdo->prepare("INSERT INTO $table (book_id, " . implode(', ', $cols) . ") VALUES ($marks)")->execute([$bookId, ...$values]);
        }
    }
    foreach (array_diff($existing, $kept) as $gone) {
        $pdo->prepare("DELETE FROM $table WHERE id = ?")->execute([$gone]);
    }
}

function book_delete(PDO $pdo, int $user, int $id): array
{
    $st = $pdo->prepare('DELETE FROM books WHERE id = ? AND user_id = ?');   // 所有・読書記録・タグの紐づけは外部キーで一緒に消える
    $st->execute([$id, $user]);
    if (!$st->rowCount()) throw new InputError('この本は見つかりません（削除された可能性があります）');
    return ['deleted' => $id];
}

/** このISBNの本を自分が登録済みならタイトル、ほかの人が登録していればその名前 */
function isbn_holders(PDO $pdo, int $user, string $isbn): array
{
    $st = $pdo->prepare('SELECT b.user_id, b.title, u.username FROM books b JOIN users u ON u.id = b.user_id WHERE b.isbn13 = ? ORDER BY u.id');
    $st->execute([$isbn]);
    $out = ['registered' => null, 'family' => []];
    foreach ($st as $r) {
        if ((int) $r['user_id'] === $user) $out['registered'] = $r['title'];
        else $out['family'][] = $r['username'];
    }
    return $out;
}

/** 紙の本のISBN候補。登録済みかどうかも付ける */
function book_isbn_candidates(PDO $pdo, int $user, string $word, string $title, string $author, string $series): array
{
    $word = trim(str_replace('"', '', $word));
    if (mb_strlen($word) < 2 || mb_strlen($word) > 200) throw new InputError('探す言葉を2文字以上で入力してください');
    $found = isbn_candidates($word, $title, $author, $series);
    return ['candidates' => array_map(fn($r) =>
        array_intersect_key($r, array_flip(['isbn13', 'title', 'author', 'publisher', 'year', 'series', 'format', 'size_cm']))
            + isbn_holders($pdo, $user, $r['isbn13']), $found)];
}

/**
 * ISBNから書誌を取得する。一度取得したNDLの情報が残っていればそれを使う。
 * $quick（登録・棚入れ）は、すぐ返る openBD を先に使い、無ければ NDL。足りない項目は scripts/fill_from_ndl.php が夜中に補う。
 * そうでなければ（編集画面）、情報の多い NDL を先に使い、無いか応答がなければ openBD。
 */
function book_ndl_lookup(PDO $pdo, int $user, string $text, bool $quick = false): array
{
    $isbn = parse_isbn($text);
    if ($isbn === null) throw new InputError('ISBNが正しくありません。数字を確認してください');
    $cacheDir = dirname(__DIR__) . '/data/cache/ndl';
    $file = ndl_record_file($isbn);
    $ndl = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if ($ndl !== null && !array_key_exists('series_name', $ndl)) $ndl = null;   // シリーズを読み取る前に保存した古い情報
    $source = 'ndl';
    if ($ndl === null) {
        $lookups = ['ndl' => fn() => ndl_lookup_isbn($isbn, $cacheDir, 1), 'openbd' => fn() => openbd_lookup($isbn)];
        if ($quick && !is_file("$cacheDir/$isbn.xml")) $lookups = array_reverse($lookups);
        $unavailable = null;
        foreach ($lookups as $source => $lookup) {
            try {
                $ndl = $lookup();
            } catch (NdlUnavailable $e) {
                error_log($e->getMessage());
                if ($source === 'ndl') $unavailable = $e;
            }
            if ($ndl !== null) break;
        }
        if ($ndl === null) throw $unavailable ?? new InputError('このISBNの本は見つかりませんでした');
    }
    $ndl['title'] = clean_ndl_title($ndl['title']);
    $ndl['author'] = clean_author($ndl['author']);   // 保存済みの古い候補にも効かせる
    if (($ndl['series_name'] ?? null) === null) {
        $names = $pdo->query('SELECT DISTINCT series_name FROM books WHERE series_name IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        $split = split_series_title((string) $ndl['title'], $names);
        if ($split) [$ndl['title'], $ndl['series_name'], $ndl['series_no']] = $split;
    }
    $genreName = genre_from_ndc($ndl['ndc']);
    $genre = null;
    if ($genreName !== null) {
        $st = $pdo->prepare('SELECT id FROM genres WHERE name = ?');
        $st->execute([$genreName]);
        $genre = $st->fetchColumn() ?: null;
    }
    $format = $source === 'openbd' ? $ndl['format'] : format_from_ndl($ndl);
    return ['isbn13' => $isbn, 'source' => $source] + isbn_holders($pdo, $user, $isbn) + ['fields' => [
        'title' => $ndl['title'], 'series_name' => $ndl['series_name'] ?? null, 'series_no' => $ndl['series_no'] ?? null, 'author' => $ndl['author'], 'publisher' => $ndl['publisher'],
        'published_year' => $ndl['year'], 'pages' => $ndl['pages'], 'series' => $ndl['series'],
        'format' => $format, 'genre_id' => $format === 'comic' ? ($pdo->query("SELECT id FROM genres WHERE name = '漫画'")->fetchColumn() ?: $genre) : $genre,
    ]];
}

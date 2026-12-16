<?php
/** 蔵書の一覧取得と一括変更 */
declare(strict_types=1);

const READING_STATUSES = ['tsundoku' => '積読', 'reading' => '読んでいる', 'read' => '既読'];
const COPY_STATUSES = ['owned' => '所有', 'sold' => '売却済み'];
const MAX_LIMIT = 1000;   // 一度に返す最大冊数

/** 入力エラー（HTTP 400 で返す） */
class InputError extends RuntimeException {}

/** 絞り込み条件 → [WHERE句, パラメータ]。$owner は誰の蔵書か */
function books_where(int $owner, array $f): array
{
    $where = ['b.user_id = ?'];
    $params = [$owner];

    // 検索語は空白区切りのAND。「石田 衣良」と「石田衣良」を同一視するため、空白を除いて比べる
    $words = preg_split('/[\s　]+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($words as $w) {
        $where[] = "REPLACE(REPLACE(CONCAT_WS('|', b.title, b.author, b.publisher, b.series, CONCAT(b.series_name, IFNULL(b.series_no, '')), b.isbn13), ' ', ''), '　', '') LIKE ?";
        $params[] = '%' . addcslashes($w, '\\%_') . '%';
    }

    $shelf = (string) ($f['shelf'] ?? '');
    if ($shelf === 'none') {
        $where[] = "NOT EXISTS (SELECT 1 FROM copies c WHERE c.book_id = b.id AND c.status = 'owned')";
    } elseif ($shelf !== '') {
        $where[] = "EXISTS (SELECT 1 FROM copies c WHERE c.book_id = b.id AND c.status = 'owned' AND c.shelf_id = ?)";
        $params[] = (int) $shelf;
    }

    foreach (['format' => 'b.format', 'genre' => 'b.genre_id', 'status' => 'b.reading_status'] as $key => $col) {
        $v = (string) ($f[$key] ?? '');
        if ($v === 'none') {
            $where[] = "$col IS NULL";
        } elseif ($v !== '') {
            $where[] = "$col = ?";
            $params[] = $v;
        }
    }
    if (($f['todo'] ?? '') === 'isbn') $where[] = 'b.needs_paper_isbn = 1';
    return ['WHERE ' . implode(' AND ', $where), $params];
}

/** 一覧。offset 冊目から limit 冊を返す。ids には絞り込みに合う全件のIDを返す（「全件を選択」用） */
function books_list(PDO $pdo, int $owner, array $f): array
{
    [$where, $params] = books_where($owner, $f);
    // 巻は「2, 10, 外伝」の順（数字でないものは後ろ）
    $volume = "b.series_no IS NULL, b.series_no NOT REGEXP '^[0-9]+$', CAST(b.series_no AS UNSIGNED), b.series_no";
    $order = match ((string) ($f['sort'] ?? '')) {
        'title'  => 'b.title, b.id',
        'author' => "b.author IS NULL, b.author, COALESCE(b.series_name, b.title), $volume, b.title, b.id",
        'series' => "b.series_name IS NULL, b.series_name, $volume, b.title, b.id",
        default  => 'b.registered_at DESC, b.id DESC',
    };

    $st = $pdo->prepare("SELECT b.id FROM books b $where ORDER BY $order");
    $st->execute($params);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

    $offset = max(0, (int) ($f['offset'] ?? 0));
    $limit = min(MAX_LIMIT, max(1, (int) ($f['limit'] ?? 50)));
    $pageIds = array_slice($ids, $offset, $limit);

    $books = [];
    if ($pageIds) {
        $in = implode(',', $pageIds);   // intval 済み
        $books = $pdo->query(
            "SELECT b.id, b.title, b.series_name, b.series_no, b.author, b.publisher, b.published_year, b.format, b.genre_id,
                    b.reading_status, b.cover_url, g.name AS genre,
                    (SELECT GROUP_CONCAT(s.name ORDER BY s.sort_order SEPARATOR '、')
                       FROM copies c JOIN shelves s ON s.id = c.shelf_id
                      WHERE c.book_id = b.id AND c.status = 'owned') AS shelves,
                    EXISTS (SELECT 1 FROM copies c WHERE c.book_id = b.id AND c.status = 'sold') AS sold
               FROM books b LEFT JOIN genres g ON g.id = b.genre_id
              WHERE b.id IN ($in) ORDER BY FIELD(b.id, $in)"
        )->fetchAll();
    }
    return ['books' => $books, 'ids' => $ids, 'total' => count($ids), 'offset' => $offset];
}

/** 絞り込みの選択肢と件数。$owner は誰の蔵書か、$user はログイン中の利用者 */
function books_meta(PDO $pdo, int $owner, array $user): array
{
    return [
        'owner'    => $owner,
        'me'       => $user['id'],
        'users'    => $pdo->query('SELECT id, username AS name FROM users ORDER BY id')->fetchAll(),
        'shelves' => $pdo->query(
            "SELECT s.id, s.name, s.is_digital, COUNT(DISTINCT c.book_id) AS n FROM shelves s
               LEFT JOIN copies c ON c.shelf_id = s.id AND c.status = 'owned'
              WHERE s.user_id = $owner
              GROUP BY s.id ORDER BY s.sort_order, s.id")->fetchAll(),
        'genres'   => $pdo->query('SELECT id, name FROM genres ORDER BY sort_order, id')->fetchAll(),
        'formats'  => FORMATS,
        'statuses' => READING_STATUSES,
        'copy_statuses' => COPY_STATUSES,
        'amazon_tag' => (string) (app_config()['amazon_tag'] ?? ''),
        'total'    => (int) $pdo->query('SELECT COUNT(*) FROM books WHERE user_id = ' . $owner)->fetchColumn(),
        'isbn_todo' => (int) $pdo->query('SELECT COUNT(*) FROM books WHERE needs_paper_isbn = 1 AND user_id = ' . $owner)->fetchColumn(),
    ];
}

/**
 * 選択した本の1項目をまとめて変更する。$user 自身の本だけが対象。
 * 本棚は、所有している現物がちょうど1冊の本だけ移す（所有なし・複数所有は対象外として件数を返す）。
 */
function books_bulk_update(PDO $pdo, int $user, array $ids, string $field, string $value): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) throw new InputError('本が選択されていません');
    $in = implode(',', $ids);

    $mine = (int) $pdo->query("SELECT COUNT(*) FROM books WHERE id IN ($in) AND user_id = $user")->fetchColumn();
    if ($mine !== count($ids)) throw new InputError('変更できない本が含まれています。画面を開き直してください');

    $exists = function (string $table, string $and = '') use ($pdo, $value): void {
        $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE id = ? $and");
        $st->execute([$value]);
        if (!$st->fetchColumn()) throw new InputError('指定された値が見つかりません');
    };

    $pdo->beginTransaction();
    try {
        $skipped = 0;
        switch ($field) {
            case 'shelf':
                $exists('shelves', "AND user_id = $user");
                $target = $pdo->query("SELECT book_id FROM copies WHERE status = 'owned' AND book_id IN ($in)
                                        GROUP BY book_id HAVING COUNT(*) = 1")->fetchAll(PDO::FETCH_COLUMN);
                $skipped = count($ids) - count($target);
                if ($target) {
                    $pdo->prepare("UPDATE copies SET shelf_id = ? WHERE status = 'owned' AND book_id IN (" . implode(',', $target) . ')')
                        ->execute([$value]);
                }
                $updated = count($target);
                break;
            case 'format':
            case 'genre':
            case 'status':
                if ($field === 'genre') $exists('genres');
                if ($field === 'format' && !isset(FORMATS[$value])) throw new InputError('形態の値が不正です');
                if ($field === 'status' && !isset(READING_STATUSES[$value])) throw new InputError('読書状況の値が不正です');
                $col = ['format' => 'format', 'genre' => 'genre_id', 'status' => 'reading_status'][$field];
                $updated = (int) $pdo->query("SELECT COUNT(*) FROM books WHERE id IN ($in)")->fetchColumn();
                $pdo->prepare("UPDATE books SET $col = ? WHERE id IN ($in)")->execute([$value]);
                break;
            default:
                throw new InputError('変更できない項目です');
        }
        $pdo->commit();
        return ['updated' => $updated, 'skipped' => $skipped];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

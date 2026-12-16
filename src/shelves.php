<?php
/** 本棚の追加・名前変更・並べ替え・削除と、バーコードでの棚入れ */
declare(strict_types=1);

const UNSET_SHELF = '（未設定）';   // 置き場所が決まっていない本の棚。名前の変更と削除はできず、常に最後に並ぶ
const SHELF_MAX = 50;

/**
 * 画面の内容をまとめて保存する。$user 自身の本棚だけが対象。
 * shelves: [{id, name}]（並び順どおり。id が 0 なら追加）、deleted: [{id, move_to}]（本がある棚は移動先が必要）
 */
function shelves_save(PDO $pdo, int $user, array $in): array
{
    if (!is_array($in['shelves'] ?? null) || !is_array($in['deleted'] ?? null)) throw new InputError('リクエストの形式が不正です');
    if (count($in['shelves']) > SHELF_MAX) throw new InputError('本棚は' . SHELF_MAX . '個までです');

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, name FROM shelves WHERE user_id = ? FOR UPDATE');
        $st->execute([$user]);
        $current = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $fixed = array_search(UNSET_SHELF, $current, true);

        $keep = $add = $names = [];
        foreach ($in['shelves'] as $order => $s) {
            if (!is_array($s)) throw new InputError('リクエストの形式が不正です');
            $id = (int) ($s['id'] ?? 0);
            $name = input_text($s, 'name', '本棚の名前', 50);
            if ($name === null) throw new InputError('本棚の名前を入力してください');
            $key = mb_strtolower(mb_convert_kana($name, 'asKV'));
            if ($name === UNSET_SHELF || isset($names[$key])) throw new InputError("「{$name}」という本棚がすでにあります");
            $names[$key] = true;
            if ($id === 0) $add[] = [$name, ((int) $order + 1) * 10];
            else $keep[$id] = [$name, ((int) $order + 1) * 10];
        }
        $delete = [];
        foreach ($in['deleted'] as $d) {
            if (!is_array($d)) throw new InputError('リクエストの形式が不正です');
            $delete[(int) ($d['id'] ?? 0)] = (int) ($d['move_to'] ?? 0);
        }

        // 今ある本棚が、残すか消すかのどちらか一方に、過不足なく入っていること
        $expected = array_diff(array_keys($current), [$fixed]);
        $given = [...array_keys($keep), ...array_keys($delete)];
        if (count($given) !== count($expected) || array_diff($expected, $given)) {
            throw new InputError('ほかの画面で本棚が変更されています。閉じて開き直してください');
        }

        foreach ($delete as $id => $to) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM copies WHERE shelf_id = ?');
            $st->execute([$id]);
            if ($st->fetchColumn()) {
                if (!isset($keep[$to]) && $to !== $fixed) throw new InputError("「{$current[$id]}」には本があります。移動先の本棚を選んでください");
                $pdo->prepare('UPDATE copies SET shelf_id = ? WHERE shelf_id = ?')->execute([$to, $id]);
            }
            $pdo->prepare('DELETE FROM shelves WHERE id = ?')->execute([$id]);
        }
        // 名前の入れ替え（A↔B）でも重複エラーにならないよう、いったん仮の名前にする
        $tmp = $pdo->prepare("UPDATE shelves SET name = CONCAT('#tmp#', id) WHERE id = ?");
        foreach ($keep as $id => [$name]) if ($name !== $current[$id]) $tmp->execute([$id]);
        $up = $pdo->prepare('UPDATE shelves SET name = ?, sort_order = ? WHERE id = ?');
        foreach ($keep as $id => [$name, $order]) $up->execute([$name, $order, $id]);
        $ins = $pdo->prepare('INSERT INTO shelves (user_id, name, sort_order, is_digital) VALUES (?, ?, ?, ?)');
        foreach ($add as [$name, $order]) $ins->execute([$user, $name, $order, stripos($name, 'kindle') !== false ? 1 : 0]);
        if ($fixed !== false) $pdo->prepare('UPDATE shelves SET sort_order = 9999 WHERE id = ?')->execute([$fixed]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        // 大文字・小文字など、DBの照合順序で同じとみなされる名前
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) throw new InputError('同じとみなされる名前の本棚があります。名前を変えてください');
        throw $e;
    }
    return ['ok' => true];
}

/**
 * 手元にある紙の本を、ISBNで指定して本棚に入れる。$user 自身の本だけが対象。
 * 迷うもの（未登録、所有なし、Kindleだけ、紙の本が複数）は変更せずに result で知らせる。
 * $add が真なら、所有していない本やKindleだけの本に、紙の本の所有を追加する。
 */
function shelve_by_isbn(PDO $pdo, int $user, string $text, int $shelfId, bool $add): array
{
    $isbn = parse_isbn($text);
    if ($isbn === null) throw new InputError('ISBNが正しくありません。数字を確認してください');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT name FROM shelves WHERE id = ? AND user_id = ?');
        $st->execute([$shelfId, $user]);
        if ($st->fetchColumn() === false) throw new InputError('本棚が見つかりません。画面を開き直してください');

        $st = $pdo->prepare('SELECT id, title FROM books WHERE user_id = ? AND isbn13 = ? FOR UPDATE');
        $st->execute([$user, $isbn]);
        $book = $st->fetch();
        if (!$book) {
            $pdo->rollBack();
            return ['result' => 'unknown', 'isbn13' => $isbn];
        }
        $st = $pdo->prepare("SELECT c.id, c.status, c.shelf_id, s.name, COALESCE(s.is_digital, 0) AS digital, (s.id IS NULL OR s.name = ?) AS unset
                               FROM copies c LEFT JOIN shelves s ON s.id = c.shelf_id WHERE c.book_id = ? ORDER BY c.id");
        $st->execute([UNSET_SHELF, $book['id']]);
        $copies = $st->fetchAll();
        $owned = array_filter($copies, fn($c) => $c['status'] === 'owned');
        $paper = array_values(array_filter($owned, fn($c) => !$c['digital']));
        $unset = array_values(array_filter($paper, fn($c) => $c['unset']));
        $move = count($paper) === 1 ? $paper[0] : ($unset[0] ?? null);

        $out = ['isbn13' => $isbn, 'title' => $book['title']];
        if (array_filter($paper, fn($c) => (int) $c['shelf_id'] === $shelfId)) {
            $out['result'] = 'already';
        } elseif ($move) {
            $pdo->prepare('UPDATE copies SET shelf_id = ? WHERE id = ?')->execute([$shelfId, $move['id']]);
            $out += ['result' => 'moved', 'from' => $move['unset'] ? null : $move['name']];
        } elseif ($paper) {
            $out += ['result' => 'multiple', 'shelves' => array_column($paper, 'name')];
        } elseif ($add) {
            $pdo->prepare("INSERT INTO copies (book_id, shelf_id, status) VALUES (?, ?, 'owned')")->execute([$book['id'], $shelfId]);
            $out['result'] = 'added';
        } else {
            $out['result'] = $owned ? 'digital' : ($copies ? 'sold' : 'unowned');
        }
        $pdo->commit();
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

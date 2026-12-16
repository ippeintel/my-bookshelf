<?php
/** タイトルと著者から、紙の本のISBN候補をNDLで探す */
declare(strict_types=1);

/** 検索に使うタイトル。レーベル名などの括弧と、副題を落とす */
function search_title(string $title): string
{
    $s = mb_convert_kana($title, 'asKV', 'UTF-8');
    do {
        $s = preg_replace('/[(\[【〔][^()\[\]【】〔〕]*[)\]】〕]/u', ' ', $s, -1, $n);
    } while ($n > 0);
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    // 「主題　副題」「主題: 副題」「主題～副題～」の主題だけにする。短くなりすぎるときは切らない
    $main = trim(preg_split('/\s*(?:[:~〜～―—]|--|──)\s*/u', $s, 2)[0]);
    if (mb_strlen($main) < 3) $main = $s;
    $words = explode(' ', $main);
    if (mb_strlen($words[0]) >= 6) $main = $words[0];
    return preg_replace('/^[\s、。!?！？]+|[\s、。!?！？]+$/u', '', $main);   // trim() は日本語の文字を壊す
}

function search_author(?string $author): ?string
{
    $first = preg_split('/[,、\/;]/u', (string) $author)[0];
    // カタカナの名前の空白は中黒に（NDLは「スティーブン・スローマン」の形）、それ以外の空白は詰める
    $first = preg_replace('/(?<=[ァ-ヶー])[\s　]+(?=[ァ-ヶー])/u', '・', trim($first));
    $first = preg_replace('/[\s　]+|[(（].*$/u', '', $first);
    return $first === '' ? null : $first;
}

/** 並べ替え用のキー。「第二部」と「第2部」をそろえる */
function volume_key(string $s): string
{
    $s = preg_replace_callback('/第([一二三四五六七八九])(?=[部巻章話])/u',
        fn($m) => '第' . (mb_strpos('一二三四五六七八九', $m[1]) + 1), $s);
    return title_key($s);
}

/** ndl_search の結果を保存しておき、2回目からは問い合わせない（0件だったときは1時間だけ有効） */
function ndl_search_cached(string $word, ?string $author, int $attempts): array
{
    $file = dirname(__DIR__) . '/data/cache/ndl_search/' . md5("$word|$author") . '.json';
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($cached) && ($cached || filemtime($file) > time() - 3600)) return $cached;
    $found = ndl_search($word, $author, 30, $attempts);
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
    file_put_contents($file, json_encode($found, JSON_UNESCAPED_UNICODE));
    return $found;
}

/** 候補として受け取った書誌の保存場所。選んだあとにNDLへ問い合わせ直さずに済ませる */
function ndl_record_file(string $isbn): string
{
    return dirname(__DIR__) . "/data/cache/ndl_record/{$isbn}.json";
}

/**
 * 候補を、元のタイトル・レーベルに近い順で返す。
 * 著者つきで見つからなければ、タイトルだけで探し直す。
 */
function isbn_candidates(string $word, string $title, ?string $author, ?string $series = null, int $attempts = 1): array
{
    $author = search_author($author);
    $found = $author !== null ? ndl_search_cached($word, $author, $attempts) : [];
    if (!$found) {
        if ($author !== null) sleep(1);
        $found = ndl_search_cached($word, null, $attempts);
    }

    $byIsbn = [];
    foreach ($found as $r) {
        $r['title'] = clean_ndl_title($r['title']);
        $r['author'] = clean_author($r['author']);   // 保存済みの古い検索結果にも効かせる
        // 同じISBNのレコードは、欠けた項目を補い合って1件にする
        $i = $r['isbn13'];
        if (!isset($byIsbn[$i])) { $byIsbn[$i] = $r; continue; }
        foreach ($r as $k => $v) $byIsbn[$i][$k] ??= $v;
    }

    foreach ($byIsbn as $i => $r) {
        $file = ndl_record_file((string) $i);
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
        file_put_contents($file, json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    preg_match_all('/[(（]([^()（）]+)[)）]/u', $title, $m);
    $labels = array_filter([...$m[1], (string) $series], fn($l) => mb_strlen($l) >= 3);
    $key = volume_key($title);
    $wordKey = volume_key($word);
    $akey = author_key((string) $author);
    $out = [];
    foreach ($byIsbn as $r) {
        $k = volume_key((string) $r['title']);
        $score = 0;
        if ($k !== '' && ($k === $key || $k === $wordKey)) $score += 4;
        elseif ($k !== '' && (str_starts_with($k, $key) || str_starts_with($key, $k))) $score += 3;
        elseif (str_starts_with($k, $wordKey)) $score += 2;
        if ($akey !== '' && str_contains(author_key((string) $r['author']), $akey)) $score += 3;
        foreach ($labels as $l) if ($r['series'] !== null && str_contains(author_key($r['series']), author_key($l))) { $score += 3; break; }
        $out[] = $r + ['score' => $score, 'format' => format_from_ndl($r)];
    }
    usort($out, fn($a, $b) => [$b['score'], $b['year']] <=> [$a['score'], $a['year']]);
    return array_slice($out, 0, 10);
}

<?php
/** openBD（ISBNから書誌を引く無料API）。速いが情報は少ないので、登録時にまず表示し、足りない分はあとでNDLで補う */
declare(strict_types=1);

/** 「三浦, 綾子, 1922-1999」→「三浦綾子」、「Sandel, Michael J」→「Michael J Sandel」 */
function openbd_name(string $s): string
{
    $parts = array_values(array_filter(array_map('trim', preg_split('/[,，／]/u', $s)),
        fn($p) => $p !== '' && !preg_match('/^\d{3,4}\??-?(\d{3,4})?\??$/', $p)));
    if (preg_match('/^[\x20-\x7E]+$/', implode('', $parts))) return implode(' ', array_reverse($parts));
    return preg_replace('/(?<![ァ-ヶー])[\s　]+|[\s　]+(?![ァ-ヶー])/u', '', implode('', $parts));
}

/** NDLの書誌と同じ形で返す。収録されていなければ null。取得できなければ例外 */
function openbd_lookup(string $isbn): ?array
{
    $json = json_decode(http_get_with_retry("https://api.openbd.jp/v1/get?isbn={$isbn}", 1), true);
    $r = is_array($json) ? ($json[0] ?? null) : null;
    $text = fn($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
    $title = $text($r['summary']['title'] ?? null);
    if ($title === null) return null;
    $volume = $text($r['summary']['volume'] ?? null);

    $detail = $r['onix']['DescriptiveDetail'] ?? [];
    $authors = $first = [];
    foreach ($detail['Contributor'] ?? [] as $c) {
        $name = openbd_name((string) ($c['PersonName']['content'] ?? ''));
        if ($name === '') continue;
        $first[] = $name;
        if (in_array('A01', (array) ($c['ContributorRole'] ?? []), true)) $authors[] = $name;
    }
    $pages = null;
    foreach ($detail['Extent'] ?? [] as $e) if (ctype_digit((string) ($e['ExtentValue'] ?? ''))) $pages = (int) $e['ExtentValue'] ?: null;

    $series = $text($r['summary']['series'] ?? null);
    $format = $series === null ? null : match (true) {
        (bool) preg_match('/コミック|comic/ui', $series) => 'comic',
        str_contains($series, '文庫') => 'bunko',
        str_contains($series, '新書') => 'shinsho',
        default => null,
    };
    // Cコード（日本図書コード）: 2桁目が発行形態、下2桁が内容
    $content = null;
    foreach ($detail['Subject'] ?? [] as $s) {
        if (($s['SubjectSchemeIdentifier'] ?? '') !== '78' || !preg_match('/^\d(\d)(\d\d)$/', (string) ($s['SubjectCode'] ?? ''), $m)) continue;
        $content ??= $m[2];
        $format ??= $m[2] === '79' ? 'comic' : ['0' => 'tankobon', '1' => 'bunko', '2' => 'shinsho'][$m[1]] ?? null;
    }
    // 「池袋ウエストゲートパーク : ２２」は作品のシリーズと巻。内容が文学・漫画以外と分かっていれば、叢書とみなしてレーベルのままにする
    $seriesName = $seriesNo = null;
    if ($series !== null && preg_match('/^(.+?)\s*[:：;；]\s*([0-9０-９]+)$/u', $series, $m) && !preg_match(LABEL_WORDS, $m[1])
        && ($content === null || $content === '79' || $content[0] === '9')) {
        [$seriesName, $seriesNo, $series] = [$m[1], (string) (int) mb_convert_kana($m[2], 'n', 'UTF-8'), null];
    }
    return [
        'isbn13'    => $isbn,
        // 巻数らしいときだけタイトルに付ける（「お-40-1」などの文庫の整理番号は付けない）
        'title'     => $title . ($volume !== null && preg_match('/^(上|中|下|前編|後編|第?\d{1,3}巻?)$/u', $volume) && $series === null ? " $volume" : ''),
        // 役割が分からない古いデータは訳者が混ざるので、先頭の1人だけにする
        'author'    => ($authors ? implode(', ', array_unique($authors)) : ($first[0] ?? null)),
        'publisher' => $text($r['summary']['publisher'] ?? null),
        'year'      => preg_match('/^(\d{4})/', (string) ($r['summary']['pubdate'] ?? ''), $m) ? (int) $m[1] : null,
        'pages'     => $pages,
        'series'    => $series,
        'series_name' => $seriesName,
        'series_no' => $seriesNo,
        'ndc'       => null,
        'format'    => $format,
    ];
}

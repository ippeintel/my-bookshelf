<?php
/**
 * 形態（format）とジャンル（genre）の判定ロジック
 *
 * - ブクログの旧カテゴリ → 形態・ジャンル
 * - 国立国会図書館サーチ（NDL）の書誌（NDC・シリーズ名・サイズ）→ 形態・ジャンル
 */
declare(strict_types=1);

const FORMATS = [
    'bunko'    => '文庫',
    'shinsho'  => '新書',
    'tankobon' => '単行本',
    'large'    => '大型本・ムック',
    'comic'    => 'コミック',
    'magazine' => '雑誌',
];

const GENRES = [
    '小説',
    'エッセイ・ノンフィクション',
    'ビジネス・自己啓発',
    '経済・社会',
    '技術・専門',
    '学習・資格',
    '趣味・実用',
    '漫画',
    'その他',
];

/** ブクログの旧カテゴリ → [format, genre]（分からない方は null） */
function classify_booklog_category(?string $category): array
{
    return match ($category) {
        '文庫（小説）'   => ['bunko', '小説'],
        '文庫（その他）' => ['bunko', null],
        '単行本'         => ['tankobon', null],
        '新書'           => ['shinsho', null],
        '専門書'         => [null, '技術・専門'],
        'テキスト'       => [null, '学習・資格'],
        '雑誌'           => ['magazine', null],
        default          => [null, null],
    };
}

/** NDC（例 "913.6"）→ ジャンル名。判定できなければ null */
function genre_from_ndc(?string $ndc): ?string
{
    if ($ndc === null || !preg_match('/^(\d)(\d)(\d)/', $ndc, $m)) return null;
    [, $a, $b, $c] = $m;
    $n3 = (int) "$a$b$c";

    if (str_starts_with($ndc, '726.1')) return '漫画';
    if ($a === '9') {                                  // 文学
        if ($c === '3') return '小説';                 // 913 日本小説, 933 英米小説 …
        if (in_array($c, ['4', '5', '6'], true)) return 'エッセイ・ノンフィクション'; // 随筆・日記紀行・ルポ
        return 'その他';
    }
    if ($n3 === 159) return 'ビジネス・自己啓発';      // 人生訓・教訓
    if (in_array($n3, [335, 336], true) || "$a$b" === '67') return 'ビジネス・自己啓発'; // 経営・商業
    if ($n3 === 289) return 'エッセイ・ノンフィクション'; // 伝記
    if ($n3 === 7 || $a === '4' || ($a === '5' && $b !== '9') || "$a$b" === '69') return '技術・専門';
    if ($a === '5' && $b === '9') return '趣味・実用'; // 家政・料理
    if ($a === '3' || "$a$b" === '68') return '経済・社会';
    if ($a === '8') return '学習・資格';               // 言語
    if ($a === '7' || "$a$b" === '29') return '趣味・実用'; // 芸術・スポーツ・娯楽、地理・旅行
    return 'その他';
}

/** NDLの書誌 → 形態。判定できなければ null */
function format_from_ndl(array $ndl): ?string
{
    $series = $ndl['series'] ?? '';
    $ndc    = $ndl['ndc'] ?? '';
    $cm     = $ndl['size_cm'] ?? null;

    if (($ndl['material'] ?? '') === '雑誌') return 'magazine';
    if (str_starts_with($ndc, '726.1') || preg_match('/コミック|ＫＣ|\bKC\b|Comics|COMICS/u', $series)) return 'comic';
    if (preg_match('/文庫/u', $series)) return 'bunko';
    if (preg_match('/新書|ブルーバックス|携書|プレミアシリーズ/u', $series)) return 'shinsho';
    if (preg_match('/ムック|MOOK/iu', $series)) return 'large';
    if ($cm === null) return null;
    if ($cm <= 16) return 'bunko';
    if ($cm <= 22) return 'tankobon';   // 18cm でも新書レーベルでなければ単行本とみなす
    return 'large';
}

/**
 * NDLサーチ SRU で ISBN を引き、必要な項目だけ返す。見つからなければ null。
 * $cacheDir を渡すと、見つかったレスポンスXMLをキャッシュする（再実行時に再取得しない）。
 * 画面から呼ぶときは $attempts = 1 にする（再試行の待ち時間が最大数分になるため）。
 */
function ndl_lookup_isbn(string $isbn, ?string $cacheDir = null, int $attempts = 4): ?array
{
    $cacheFile = $cacheDir ? rtrim($cacheDir, '/\\') . "/{$isbn}.xml" : null;
    $found = $cacheFile && is_file($cacheFile) ? ndl_parse((string) file_get_contents($cacheFile), $isbn) : null;
    if ($found === null) {
        $url = 'https://ndlsearch.ndl.go.jp/api/sru?' . http_build_query([
            'operation'      => 'searchRetrieve',
            'maximumRecords' => 5,
            'recordSchema'   => 'dcndl',
            'query'          => "isbn={$isbn}",
        ]);
        $xml = http_get_with_retry($url, $attempts);
        $found = ndl_parse($xml, $isbn);
        if ($cacheFile && $found !== null) {
            if (!is_dir(dirname($cacheFile))) mkdir(dirname($cacheFile), 0777, true);
            file_put_contents($cacheFile, $xml);
        }
    }
    return $found;
}

/** NDLに接続できなかった。reason は busy（アクセス過多）/ timeout（無応答）/ error */
class NdlUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}

/**
 * curl で GET。失敗時は間隔を空けて再試行する。
 * 429（アクセス過多）は Retry-After があればそれに従い、なければ60秒待つ。
 * NDLは普段1〜2秒で返すが、まれに無応答になる。長く待つより問い合わせ直すほうが早いので、短めに打ち切る。
 */
function http_get_with_retry(string $url, int $attempts = 4): string
{
    $lastError = '';
    $code = 0;
    $retryAfter = null;
    $timeout = $attempts === 1 ? 8 : 20;   // 1回だけの呼び出しは画面から（再試行は画面側で行う）
    for ($i = 1; $i <= $attempts; $i++) {
        $retryAfter = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => 'personal-bookshelf/1.0',
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
                if (preg_match('/^Retry-After:\s*(\d+)/i', $line, $m)) $retryAfter = (int) $m[1];
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $lastError = $body === false ? curl_error($ch) : "HTTP {$code}";
        if ($body !== false && $code === 200) return $body;
        if ($code >= 400 && $code < 500 && $code !== 429) break;   // 問い合わせ内容の誤りは再試行しても直らない
        if ($i < $attempts) sleep($code === 429 ? min($retryAfter ?? 60, 300) : 5 * $i);
    }
    $reason = $code === 429 ? 'busy' : ($body === false || $code >= 500 ? 'timeout' : 'error');
    throw new NdlUnavailable("取得に失敗しました（{$lastError}）: {$url}", $reason, $retryAfter);
}

/**
 * SRU レスポンスから最初のレコードを取り出す。無ければ null。
 * 上下巻やシリーズでは別の巻のレコードも混ざるので、$isbn だけが付いたもの → $isbn を含むもの → その他 の順に使う。
 * 欠けている項目（NDCなど）は、$isbn を含むほかのレコードで補う。
 */
function ndl_parse(string $xml, ?string $isbn = null): ?array
{
    $records = ndl_parse_records($xml);
    if (!$records) return null;
    if ($isbn !== null) {
        $rank = fn($r) => !in_array($isbn, $r['isbns'], true) ? 2 : (count($r['isbns']) > 1 ? 1 : 0);
        usort($records, fn($a, $b) => $rank($a) <=> $rank($b));   // 同順位は元の並びのまま
        $records = array_values(array_filter($records, fn($r) => $rank($r) < 2)) ?: [$records[0]];
        $records[0]['isbn13'] = $isbn;
    }
    $merged = $records[0];
    foreach (array_slice($records, 1) as $r) {
        foreach ($merged as $k => $v) if ($v === null && $r[$k] !== null) $merged[$k] = $r[$k];
    }
    return $merged;
}

/**
 * NDLサーチ SRU でタイトル（と著者）から検索する。紙の本（図書）だけを返す。
 * NDL は OR 検索ができないので、複数候補を比べたいときは呼び出し側で何度か呼ぶ。
 */
function ndl_search(string $title, ?string $author = null, int $max = 20, int $attempts = 4): array
{
    $esc = fn(string $s) => '"' . str_replace('"', '', $s) . '"';
    $q = 'title=' . $esc($title) . ($author ? ' AND creator=' . $esc($author) : '');
    $url = 'https://ndlsearch.ndl.go.jp/api/sru?' . http_build_query([
        'operation'      => 'searchRetrieve',
        'maximumRecords' => $max,
        'recordSchema'   => 'dcndl',
        'query'          => $q,
    ]);
    // 国内の紙の本（資料種別「図書」、ISBN 978-4）だけに絞る
    return array_values(array_filter(ndl_parse_records(http_get_with_retry($url, $attempts)),
        fn($r) => $r['isbn13'] !== null && str_starts_with($r['isbn13'], '9784') && $r['material'] === '図書'));
}

/** ISBN-10 / ハイフン付き ISBN-13 → ISBN-13（数字のみ）。不正なら null */
function to_isbn13(string $s): ?string
{
    $d = strtoupper(preg_replace('/[^0-9Xx]/', '', $s));
    if (preg_match('/^97[89]\d{10}$/', $d)) return $d;
    if (!preg_match('/^\d{9}[\dX]$/', $d)) return null;
    $core = '978' . substr($d, 0, 9);
    $sum = 0;
    foreach (str_split($core) as $i => $c) $sum += (int) $c * ($i % 2 ? 3 : 1);
    return $core . ((10 - $sum % 10) % 10);
}

/** 入力されたISBN（10桁・13桁、ハイフン可）を検査数字まで確かめて13桁にする。不正なら null */
function parse_isbn(string $s): ?string
{
    $d = strtoupper(preg_replace('/[\s\-‐－ー–—]/u', '', mb_convert_kana($s, 'as', 'UTF-8')));
    if (preg_match('/^\d{9}[\dX]$/', $d)) {
        $sum = 0;
        foreach (str_split($d) as $i => $c) $sum += ($c === 'X' ? 10 : (int) $c) * (10 - $i);
        return $sum % 11 === 0 ? to_isbn13($d) : null;
    }
    if (!preg_match('/^97[89]\d{10}$/', $d)) return null;
    $sum = 0;
    foreach (str_split($d) as $i => $c) $sum += (int) $c * ($i % 2 ? 3 : 1);
    return $sum % 10 === 0 ? $d : null;
}

/** SRU レスポンス（recordData は XML エスケープされた dcndl）から全レコードを取り出す */
function ndl_parse_records(string $xml): array
{
    preg_match_all('/<recordData>(.*?)<\/recordData>/s', $xml, $all);
    $out = [];
    foreach ($all[1] as $raw) $out[] = ndl_parse_record(html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    return $out;
}

/**
 * NDLの著者表記から「著」「[著]」などの役割を外して名前だけにする。
 * 「デイル・ドーテン著 ; 野津智子訳」のように役割が分かれているときは、著者だけを残す。
 * 何度かけても結果は同じ（保存済みの候補にもそのまま使える）。
 */
function clean_author(?string $s): ?string
{
    if ($s === null) return null;
    $role = '(?:共?著|編著|著訳|共?編|編訳|共?訳|監訳|監修|監|原作|原著|原案|作|文|絵|画|写真|イラスト|料理)';
    $roles = "$role(?:[・＋+]$role)*";
    $authorRole = '/著|作|文/u';

    $authors = $others = [];
    foreach (preg_split('/\s*[;；]\s*/u', $s, -1, PREG_SPLIT_NO_EMPTY) as $part) {
        $found = '';
        // [著] 〔著〕 ／〔著〕
        $part = preg_replace_callback("/[\\s　]*[／\/]?[\\[［〔（(]\\s*($roles)\\s*[\\]］〕）)]/u", function ($m) use (&$found) { $found .= $m[1]; return ''; }, $part);
        $part = preg_replace('/\[by\]/i', '', $part);
        $part = preg_replace('/[\[［〔]\s*(?:ほか|他)\s*[\]］〕]/u', ' ほか', $part);
        $part = trim(preg_replace('/[\[\]［］〔〕]/u', '', $part));
        // 「名前 著」。空白なしで続く場合は、名前の一部（遠藤周作 など）と紛れない役割だけ外す
        $part = preg_replace_callback("/(?:[\\s　]+$roles|(?:編著|著訳|編訳|監訳|監修|共著|共編|共訳|著|編|訳|監))$/u", function ($m) use (&$found) { $found .= $m[0]; return ''; }, $part);
        $part = trim(preg_replace('/[\s　]+/u', ' ', $part));
        if ($part === '') continue;
        if (preg_match($authorRole, $found)) $authors[] = $part; else $others[] = $part;
    }
    return implode(', ', array_unique($authors ?: $others)) ?: null;
}

/**
 * NDLの目録用の記号を普通の表記にする。
 *   「会社四季報業界地図. 2027年版」「学力喪失 : 認知科学による…」→ 記号を半角スペースに
 *   「サブマリン = Submarine」→ 外国語の並列タイトルを外す
 *   「地面師たち. [2]」→「地面師たち 2」、「日本人の英語 [正]」→「日本人の英語」
 * 何度かけても結果は同じ（保存済みの候補にもそのまま使える）。
 */
function clean_ndl_title(?string $s): ?string
{
    if ($s === null) return null;
    $t = preg_replace_callback('/ = (.+?)(?= : |\. |$)/u',
        fn($m) => preg_match('/[ぁ-んァ-ヶ一-龠]/u', $m[1]) ? ' ' . $m[1] : '', $s);
    $t = preg_replace('/\s*\[(?:正編?|1|第1[集巻部])\]/u', '', $t);          // 1冊目だと図書館が補った表示
    $t = preg_replace('/\[([^\[\]]+)\]/u', '$1', $t);
    $t = preg_replace('/\s+[:;]\s+/u', ' ', $t);
    // 略語（Dr. Mr. など）とイニシャル（J. K.）のドットは残す
    $t = preg_replace('/(?<!\b[A-Za-z])(?<!\b(?:Dr|Mr|Ms|St|No|vs|Jr))(?<!\b(?:Mrs|Vol))\.\s+/u', ' ', $t);
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    return $t === '' ? $s : $t;
}

/** これを含む名前は、作品のシリーズではなくレーベルとみなす */
const LABEL_WORDS = '/文庫|新書|選書|叢書|双書|全書|全集|コミック|ＫＣ|KC|COMICS|シリーズ|携書|ブックス|BOOKS|ノベルス|ライブラリ|コレクション|ムック|MOOK/iu';

/**
 * NDLの「シリーズタイトル」を [レーベル, 作品のシリーズ名, 巻] に分ける。
 *   「祥伝社文庫 ; な15-1」→ レーベルだけ
 *   「池袋ウエストゲートパーク ; 22」→ シリーズと巻
 *   「文春文庫 ; い47-21. 池袋ウエストゲートパーク ; 11」→ 全部
 * 学術書などの叢書（「ライブラリケースブック会計学 ; 6」）にも番号が付くので、作品のシリーズとみなすのは文学と漫画だけ。
 */
function ndl_split_series(array $titles, ?string $ndc): array
{
    $isWork = $ndc !== null && ($ndc[0] === '9' || str_starts_with($ndc, '726.1'));
    $label = $name = $no = null;
    foreach ($titles as $t) {
        if ($isWork && preg_match('/^(?:(.+)\.\s+)?([^;；]+?)\s*;\s*([0-9０-９]+)$/u', $t, $m) && !preg_match(LABEL_WORDS, $m[2])
            && ($m[1] === '' || preg_match(LABEL_WORDS, $m[1]))) {
            if ($name === null) [$name, $no] = [$m[2], (string) (int) mb_convert_kana($m[3], 'n', 'UTF-8')];
            $t = $m[1];
        }
        $t = trim(preg_replace('/\s*;.*$|[\s　]+：[\s　].*$/u', '', $t));
        if ($t !== '') $label ??= $t;
    }
    return [$label, $name, $no];
}

/**
 * タイトルの後ろにあるシリーズ名と巻を切り離す。
 *   「憎悪のパレード 池袋ウエストゲートパークXI」→ [憎悪のパレード, 池袋ウエストゲートパーク, 11]
 * $names は知っているシリーズ名。当てはまらなければ null
 */
function split_series_title(string $title, array $names): ?array
{
    foreach ($names as $name) {
        $q = implode('[\s　]*', array_map(fn($c) => preg_quote($c, '/'), preg_split('//u', preg_replace('/[\s　]/u', '', $name), -1, PREG_SPLIT_NO_EMPTY)));
        if (!preg_match("/^(.+?)[\\s　]*[（(]?{$q}[\\s　]*(\\d{1,3}|[０-９]{1,3}|[IVX]+|[Ⅰ-Ⅻ]|外伝|[^\\s　]{1,3}[篇編])[)）]?$/u", $title, $m)) continue;
        $no = strtr(mb_convert_kana($m[2], 'n', 'UTF-8'), array_combine(mb_str_split('ⅠⅡⅢⅣⅤⅥⅦⅧⅨⅩⅪⅫ'), ['I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII']));
        if (preg_match('/^[IVX]+$/', $no)) {
            $v = array_map(fn($c) => ['I' => 1, 'V' => 5, 'X' => 10][$c], str_split($no));
            $sum = 0;
            foreach ($v as $i => $n) $sum += $n < ($v[$i + 1] ?? 0) ? -$n : $n;
            $no = (string) $sum;
        }
        return [preg_replace('/[\s　]+$/u', '', $m[1]), $name, ctype_digit($no) ? (string) (int) $no : $no];
    }
    return null;
}

function ndl_parse_record(string $rec): array
{
    // dcndl 内の文字列はさらにエスケープされていることがある（&amp;amp; など）ので、もう一度デコードする
    $first = fn(string $re) => preg_match($re, $rec, $mm)
        ? trim(html_entity_decode($mm[1], ENT_QUOTES | ENT_XML1, 'UTF-8')) : null;

    preg_match_all('#<dcterms:identifier rdf:datatype="[^"]*/(?:SET)?ISBN">([^<]+)</dcterms:identifier>#', $rec, $ids);
    $isbns = array_values(array_unique(array_filter(array_map('to_isbn13', $ids[1]))));
    $author = $first('#<dc:creator>([^<]+)</dc:creator>#');
    $author = clean_author($author);

    // NDC は ndc10 を優先、なければ ndc9 / ndc8
    $ndc = $first('#class/ndc10/([0-9.]+)#') ?? $first('#class/ndc9/([0-9.]+)#') ?? $first('#class/ndc8/([0-9.]+)#');
    $extent = $first('#<dcterms:extent>(.*?)</dcterms:extent>#s');
    $size = ($extent && preg_match('/(\d+)\s*cm/', $extent, $mm)) ? (int) $mm[1] : null;
    preg_match_all('#<dcndl:seriesTitle>\s*<rdf:Description>\s*<rdf:value>(.*?)</rdf:value>#s', $rec, $mm);
    [$series, $seriesName, $seriesNo] = ndl_split_series(
        array_map(fn($s) => trim(html_entity_decode($s, ENT_QUOTES | ENT_XML1, 'UTF-8')), $mm[1]), $ndc);
    $material = $first('#<dcndl:materialType[^>]*rdfs:label="([^"]+)"#');

    $date = $first('#<dcterms:date>([^<]+)</dcterms:date>#');
    $year = ($date && preg_match('/(\d{4})/', $date, $mm)) ? (int) $mm[1] : null;

    return [
        'isbn13'    => $isbns[0] ?? null,
        'isbns'     => $isbns,
        'title'     => clean_ndl_title($first('#<dcterms:title>([^<]+)</dcterms:title>#')),
        'author'    => $author,
        'publisher' => $first('#<dcterms:publisher>\s*<foaf:Agent>\s*<foaf:name>([^<]+)</foaf:name>#'),
        'date'      => $date,
        'year'      => $year,
        'pages'     => ($extent && preg_match('/(\d+)p/', $extent, $mm)) ? (int) $mm[1] : null,
        'ndc'       => $ndc,
        'size_cm'   => $size,
        'series'    => $series,
        'series_name' => $seriesName,
        'series_no' => $seriesNo,
        'material'  => $material,
    ];
}

<?php
/** タイトル・著者名の比較用正規化 */
declare(strict_types=1);

/** タイトルを比較用に正規化。巻数以外の括弧（レーベル名など）は落とす */
function title_key(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8');              // 全角英数・記号→半角、半角カナ→全角
    $s = mb_strtolower($s);
    $s = preg_replace('/[(\[【〔]\s*(\d+)\s*[)\]】〕]/u', ' $1 ', $s);   // (1) のような巻数は残す
    do {                                                     // それ以外の括弧は内側から削除（入れ子対応）
        $s = preg_replace('/[(\[【〔][^()\[\]【】〔〕]*[)\]】〕]/u', '', $s, -1, $n);
    } while ($n > 0);
    $s = preg_replace('/\s\S*シリーズ/u', '', $s);          // 「娼年シリーズ」などの付記
    $s = preg_replace('/(文庫版|新装版|電子書籍版|kindle版|特装版)/u', '', $s);
    // 日本語に続くローマ数字の巻数（池袋ウエストゲートパークXVIII）→ 数字
    $s = preg_replace_callback('/(?<=[^\x00-\x7f])\s*(x{0,3}(?:ix|iv|v?i{0,3}))(?![a-z])/u', function ($m) {
        if ($m[1] === '') return $m[0];
        $map = ['i' => 1, 'v' => 5, 'x' => 10];
        $n = 0; $chars = str_split($m[1]);
        foreach ($chars as $i => $c) {
            $v = $map[$c]; $next = isset($chars[$i + 1]) ? $map[$chars[$i + 1]] : 0;
            $n += $v < $next ? -$v : $v;
        }
        return (string) $n;
    }, $s);
    $s = preg_replace('/[\s\p{P}\p{S}]+/u', '', $s);        // 空白・記号を削除
    return $s;
}

function author_key(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8');
    return preg_replace('/[\s\p{P}\p{S}]+/u', '', $s);
}

/**
 * タイトルに付いたレーベル名の括弧「(新潮文庫)」「(PHP新書)」などを外す。
 * 巻数「(上)」「(18)」、副題、「〔新版〕」のような版の表示は残す。
 * $names にはその本のレーベル・出版社・著者を渡す（それと同じ名前の括弧も外す）。
 * 戻り値は [外したあとのタイトル, 外したレーベル名（なければ null）]
 */
function split_title_label(string $title, ?string ...$names): array
{
    $known = array_filter(array_map(fn($n) => title_key((string) $n), $names), fn($k) => mb_strlen($k) >= 3);
    $label = null;
    $out = preg_replace_callback('/[\s　]*[(（]((?:[^()（）]|[(（][^()（）]*[)）])*)[)）]/u', function ($m) use ($known, &$label) {
        $text = trim($m[1]);
        $key = title_key($text);
        $isLabel = preg_match('/文庫|新書|双書|携書|ブルーバックス|プレミアシリーズ|アルマ|テキストブックス|mook|ムック/iu', $text) || $text === '単行本';
        foreach ($known as $k) {
            if (mb_strlen($key) >= 3 && (str_starts_with($key, $k) || str_contains($k, $key))) $isLabel = true;
        }
        if (!$isLabel) return $m[0];
        if ($label === null && $text !== '単行本') {
            // 「岩波文庫 青158-1」「集英社文庫(日本)」「中公文庫版」→ レーベル名だけにする
            $label = preg_match('/^(.*?(?:文庫|新書)(?:NF|SF|JA)?)/u', $text, $mm) ? $mm[1] : $text;
        }
        return '';
    }, $title);
    $out = trim(preg_replace('/^[\s　]+|[\s　]+$/u', '', $out));
    return $out === '' ? [$title, null] : [$out, $label];
}

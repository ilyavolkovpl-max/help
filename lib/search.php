<?php
declare(strict_types=1);

/**
 * Lightweight Russian search helpers without external dependencies.
 * The JS implementation in public/assets/app.js mirrors this stemmer.
 */

function searchLower(string $value): string
{
    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value, 'UTF-8');
    } else {
        $value = strtr($value, [
            'А' => 'а', 'Б' => 'б', 'В' => 'в', 'Г' => 'г', 'Д' => 'д', 'Е' => 'е', 'Ё' => 'ё', 'Ж' => 'ж',
            'З' => 'з', 'И' => 'и', 'Й' => 'й', 'К' => 'к', 'Л' => 'л', 'М' => 'м', 'Н' => 'н', 'О' => 'о',
            'П' => 'п', 'Р' => 'р', 'С' => 'с', 'Т' => 'т', 'У' => 'у', 'Ф' => 'ф', 'Х' => 'х', 'Ц' => 'ц',
            'Ч' => 'ч', 'Ш' => 'ш', 'Щ' => 'щ', 'Ъ' => 'ъ', 'Ы' => 'ы', 'Ь' => 'ь', 'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я',
            'A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd', 'E' => 'e', 'F' => 'f', 'G' => 'g', 'H' => 'h',
            'I' => 'i', 'J' => 'j', 'K' => 'k', 'L' => 'l', 'M' => 'm', 'N' => 'n', 'O' => 'o', 'P' => 'p',
            'Q' => 'q', 'R' => 'r', 'S' => 's', 'T' => 't', 'U' => 'u', 'V' => 'v', 'W' => 'w', 'X' => 'x',
            'Y' => 'y', 'Z' => 'z',
        ]);
    }
    return preg_replace('/ё/u', 'е', $value) ?? $value;
}

function searchLength(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }
    return (int) preg_match_all('/./us', $value, $matches);
}

function searchSubstr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, $start, $length, 'UTF-8');
    }
    if (preg_match_all('/./us', $value, $matches) === false) {
        return '';
    }
    $chars = $matches[0];
    $slice = $length === null ? array_slice($chars, $start) : array_slice($chars, $start, $length);
    return implode('', $slice);
}

function ruStem(string $word): string
{
    $word = searchLower(trim($word));
    if ($word === '' || preg_match('/^[a-z0-9]+$/', $word) === 1) {
        return $word;
    }
    $wordLength = searchLength($word);
    if ($wordLength < 4) {
        return $word;
    }
    $perfective = ['ироваться', 'ировать', 'ываться', 'ывать', 'оваться', 'овать', 'еваться', 'евать', 'аться', 'яться', 'иться', 'еться', 'ться'];
    foreach ($perfective as $suffix) {
        $suffixLength = searchLength($suffix);
        if (str_ends_with($word, $suffix) && $wordLength - $suffixLength >= 3) {
            return searchSubstr($word, 0, $wordLength - $suffixLength);
        }
    }
    $suffixes = [
        'иями', 'ями', 'ами', 'ией', 'иям', 'ием', 'иях', 'ев', 'ов', 'ие', 'ье', 'еи', 'ии', 'ей', 'ой', 'ий', 'ый', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие',
        'ую', 'юю', 'ах', 'ях', 'ом', 'ем', 'ам', 'ям', 'у', 'ю', 'а', 'я', 'о', 'е', 'ы', 'и', 'ь',
    ];
    foreach ($suffixes as $suffix) {
        $suffixLength = searchLength($suffix);
        if (str_ends_with($word, $suffix) && $wordLength - $suffixLength >= 3) {
            return searchSubstr($word, 0, $wordLength - $suffixLength);
        }
    }
    return $word;
}

function searchStems(string $text): array
{
    $text = searchLower($text);
    preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);
    $stems = [];
    foreach ($matches[0] ?? [] as $word) {
        $length = searchLength($word);
        if ($length < 2) {
            continue;
        }
        $stem = ruStem($word);
        if ($stem !== '') {
            $stems[$stem] = true;
        }
    }
    return array_keys($stems);
}

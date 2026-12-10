<?php

namespace App\Support;

/** Rewrite response effects without reserializing Livewire's signed server memo. */
class SubmissionResponse
{
    public static function encode($original, array $data)
    {
        if (json_decode($original, true) === $data) return $original;
        $memo = self::memo($original);
        $marker = '__signed_memo_' . bin2hex(random_bytes(16));
        if ($memo !== null) $data['serverMemo'] = $marker;
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        return $memo === null ? $encoded : str_replace(json_encode($marker), $memo, $encoded);
    }

    private static function memo($json)
    {
        $i = self::whitespace($json, 0);
        if (($json[$i] ?? '') !== '{') return null;
        $i++;
        while ($i < strlen($json)) {
            $i = self::whitespace($json, $i);
            if (($json[$i] ?? '') !== '"') return null;
            $end = self::stringEnd($json, $i);
            $key = json_decode(substr($json, $i, $end - $i), true);
            $i = self::whitespace($json, $end);
            if (($json[$i] ?? '') !== ':') return null;
            $start = self::whitespace($json, $i + 1);
            $end = self::valueEnd($json, $start);
            if ($key === 'serverMemo') return substr($json, $start, $end - $start);
            $i = self::whitespace($json, $end);
            if (($json[$i] ?? '') !== ',') return null;
            $i++;
        }
        return null;
    }

    private static function whitespace($json, $i)
    {
        while (isset($json[$i]) && strpos(" \t\r\n", $json[$i]) !== false) $i++;
        return $i;
    }

    private static function stringEnd($json, $i)
    {
        for ($i++; $i < strlen($json); $i++) {
            if ($json[$i] === '\\') { $i++; continue; }
            if ($json[$i] === '"') return $i + 1;
        }
        throw new \UnexpectedValueException('Invalid response JSON string.');
    }

    private static function valueEnd($json, $i)
    {
        if (($json[$i] ?? '') === '"') return self::stringEnd($json, $i);
        if (strpos('{[', $json[$i] ?? ' ') !== false) {
            $depth = 0;
            for (; $i < strlen($json); $i++) {
                if ($json[$i] === '"') { $i = self::stringEnd($json, $i) - 1; continue; }
                if ($json[$i] === '{' || $json[$i] === '[') $depth++;
                if ($json[$i] === '}' || $json[$i] === ']') {
                    if (--$depth === 0) return $i + 1;
                }
            }
            throw new \UnexpectedValueException('Invalid response JSON value.');
        }
        while (isset($json[$i]) && strpos(",}]", $json[$i]) === false) $i++;
        return $i;
    }
}

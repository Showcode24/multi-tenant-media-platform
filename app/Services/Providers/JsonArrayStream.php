<?php

namespace App\Services\Providers;

/**
 * Yields each object element of a (possibly very large) top-level JSON array read from a stream, one at
 * a time, so a provider catalogue of 100k+ entries is never decoded in one piece.
 */
final class JsonArrayStream
{
    /**
     * @param  resource  $fh
     * @return \Generator<int, array>
     */
    public static function objects($fh, int $chunkSize = 65536): \Generator
    {
        $buffer = '';
        $opened = false;
        while (! feof($fh)) {
            $chunk = fread($fh, $chunkSize);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
            if (! $opened) {
                $buffer = ltrim($buffer);
                if ($buffer === '') {
                    continue;
                }
                if ($buffer[0] !== '[') {
                    return; // not an array (e.g. an error object from the provider): no entries
                }
                $buffer = substr($buffer, 1);
                $opened = true;
            }
            foreach (self::takeCompleteObjects($buffer) as $decoded) {
                yield $decoded;
            }
        }
    }

    /**
     * Remove every complete object at the front of $buffer and return them decoded; $buffer keeps the
     * unfinished remainder (which always starts between two elements).
     */
    public static function takeCompleteObjects(string &$buffer): array
    {
        $out = [];
        $len = strlen($buffer);
        $pos = 0;
        while (($start = strpos($buffer, '{', $pos)) !== false) {
            $depth = 0;
            $inString = false;
            $end = null;
            for ($i = $start; $i < $len; $i++) {
                if ($inString) {
                    $run = strcspn($buffer, "\"\\", $i);
                    $i += $run;
                    if ($i >= $len) {
                        break;
                    }
                    if ($buffer[$i] === '\\') {
                        $i++; // skip the escaped character
                    } else {
                        $inString = false;
                    }

                    continue;
                }
                $run = strcspn($buffer, '"{}[]', $i);
                $i += $run;
                if ($i >= $len) {
                    break;
                }
                $c = $buffer[$i];
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === '{' || $c === '[') {
                    $depth++;
                } elseif (--$depth === 0) {
                    $end = $i;
                    break;
                }
            }
            if ($end === null) {
                break; // incomplete: wait for more data
            }
            $decoded = json_decode(substr($buffer, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
            $pos = $end + 1;
        }
        if ($pos > 0) {
            $buffer = (string) substr($buffer, $pos);
        }

        return $out;
    }
}

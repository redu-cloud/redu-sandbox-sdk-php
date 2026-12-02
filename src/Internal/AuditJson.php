<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

/**
 * The JSON of an audit log's answer (GET /v1/sandboxes/{id}/audit), read here rather than by json_decode() because
 * each record is hashed as the sandbox service wrote it: every value keeps the bytes it spans, a whole number of any
 * size keeps its digits, 12.0 stays a float, an empty object stays an object, and a string holding a lone surrogate
 * (which a program in the sandbox can put in a record it reports, and which json_decode() refuses) is read rather
 * than refused. Strict JSON otherwise: no NaN, no trailing comma, no comment.
 *
 * A node is an array: 't' (object, array, string, number, true, false or null), 'from' and 'to' (the bytes it spans)
 * and 'v': an object's [key, node] pairs in their order, an array's nodes, a string's characters as UTF-8 (a lone
 * surrogate as its own three bytes), a number's text.
 *
 * @internal
 */
final class AuditJson
{
    /** The deepest nesting read: the sandbox service's own JSON (Python's) cannot write a record nested near this deep. */
    public const MAX_DEPTH = 1000;

    /** How Python's json.dumps (ensure_ascii) writes the characters it does not write as they are. */
    private const SHORT = [0x22 => '\\"', 0x5C => '\\\\', 0x08 => '\\b', 0x0C => '\\f', 0x0A => '\\n', 0x0D => '\\r', 0x09 => '\\t'];
    private const ESCAPES = ['"' => '"', '\\' => '\\', '/' => '/', 'b' => "\x08", 'f' => "\x0C", 'n' => "\n", 'r' => "\r", 't' => "\t"];

    private static ?string $plain = null;
    private int $pos = 0;

    private function __construct(#[\SensitiveParameter] private readonly string $s)
    {
    }

    /**
     * The node of a whole JSON text (one value, with white space around it).
     *
     * @return array{t: string, from: int, to: int, v: mixed}
     *
     * @throws \UnexpectedValueException when the text is not JSON this reader takes
     */
    public static function parse(#[\SensitiveParameter] string $text): array
    {
        $r = new self($text);
        $node = $r->value(0);
        $r->space();
        if ($r->pos !== \strlen($text)) {
            throw self::invalid('text after the JSON value, at byte ' . $r->pos);
        }
        return $node;
    }

    /**
     * A node as PHP values, as json_decode(..., true) gives them: an object as an array of its fields (a key given
     * twice keeps its last value, as Python's json does), a list, a string, an int, or a float for a number with a
     * fraction or an exponent and for a whole number past PHP_INT_MAX; true, false or null.
     */
    public static function native(array $n): mixed
    {
        switch ($n['t']) {
            case 'object':
                $o = [];
                foreach ($n['v'] as [$k, $v]) {
                    $o[$k] = self::native($v);
                }
                return $o;
            case 'array':
                return array_map([self::class, 'native'], $n['v']);
            case 'string':
                return $n['v'];
            case 'number':
                $t = $n['v'];
                if ($t === '-0') {
                    return 0;
                }
                if (strpbrk($t, '.eE') === false && (string) (int) $t === $t) {
                    return (int) $t;
                }
                return (float) $t;
            case 'true':
                return true;
            case 'false':
                return false;
            default:
                return null;
        }
    }

    /**
     * The text the chain hashes: the value as Python's json.dumps(value, sort_keys=True, separators=(",", ":")) writes
     * it, leaving out the object's own key $without (keys sorted by code point at every level, no white space, ASCII
     * only, floats as Python writes them).
     */
    public static function canonical(array $n, ?string $without = null): string
    {
        switch ($n['t']) {
            case 'object':
                $fields = [];
                foreach ($n['v'] as [$k, $v]) {
                    if ($k !== $without) {
                        // prefixed, so that a key such as "12" stays a string key and sorts as one
                        $fields['k' . $k] = $v;
                    }
                }
                ksort($fields, SORT_STRING);
                $parts = [];
                foreach ($fields as $k => $v) {
                    $parts[] = self::quote(substr((string) $k, 1)) . ':' . self::canonical($v);
                }
                return '{' . implode(',', $parts) . '}';
            case 'array':
                return '[' . implode(',', array_map(static fn (array $v): string => self::canonical($v), $n['v'])) . ']';
            case 'string':
                return self::quote($n['v']);
            case 'number':
                return self::number($n['v']);
            default:
                return $n['t'];
        }
    }

    /**
     * A JSON number as Python writes the value json.loads reads from it: a whole number's digits (0 for -0), or the
     * float's repr (Infinity past the largest float).
     */
    public static function number(string $text): string
    {
        if (strpbrk($text, '.eE') === false) {
            return $text === '-0' ? '0' : $text;
        }
        return self::pythonFloat((float) $text);
    }

    /**
     * Python's repr of a float: its shortest digits that read back as the same float, in fixed notation from 1e-4 up
     * to below 1e16 (with ".0" for a whole number), in exponent notation (1e+16, 2.5e-07) outside.
     */
    public static function pythonFloat(float $f): string
    {
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        if ($f == 0.0) {
            return fdiv(1.0, $f) < 0 ? '-0.0' : '0.0';
        }
        [$digits, $point] = self::shortest(abs($f));
        $n = \strlen($digits);
        if ($point <= -4 || $point > 16) {
            $exp = $point - 1;
            $t = ($n === 1 ? $digits : $digits[0] . '.' . substr($digits, 1)) . 'e' . ($exp < 0 ? '-' : '+') . sprintf('%02d', abs($exp));
        } elseif ($point <= 0) {
            $t = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= $n) {
            $t = $digits . str_repeat('0', $point - $n) . '.0';
        } else {
            $t = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        return $f < 0 ? '-' . $t : $t;
    }

    /**
     * The shortest digits of a positive float that read back as it, and where its point goes (the value is 0.DIGITS
     * times 10 to the point), as Python's repr finds them: the fewest digits, and of those the nearest. At each
     * length the nearest decimal is tried (sprintf's %e rounds correctly), and, when it falls below the float, the
     * next one up, which a power of two's narrower gap below can make the only one that reads back.
     *
     * @return array{0: string, 1: int}
     */
    private static function shortest(float $f): array
    {
        for ($p = 1; $p <= 17; $p++) {
            [$d, $e] = self::decimal(sprintf('%.' . ($p - 1) . 'e', $f));
            $near = (float) ($d . 'e' . ($e - $p + 1));
            if ($near === $f) {
                return self::trimmed($d, $e);
            }
            if ($near < $f) {
                [$u, $ue] = self::up($d, $e);
                if ((float) ($u . 'e' . ($ue - $p + 1)) === $f) {
                    return self::trimmed($u, $ue);
                }
            }
        }
        [$d, $e] = self::decimal(sprintf('%.16e', $f));
        return self::trimmed($d, $e);
    }

    /**
     * The digits of "d.ddde+x" and the power of ten of its first digit.
     *
     * @return array{0: string, 1: int}
     */
    private static function decimal(string $s): array
    {
        [$m, $e] = explode('e', strtolower($s));
        return [str_replace('.', '', $m), (int) $e];
    }

    /**
     * The decimal one unit up in its last digit (999 is 1000, one power of ten up, kept at its length).
     *
     * @return array{0: string, 1: int}
     */
    private static function up(string $d, int $e): array
    {
        $i = \strlen($d) - 1;
        while ($i >= 0 && $d[$i] === '9') {
            $d[$i] = '0';
            $i--;
        }
        if ($i < 0) {
            return ['1' . substr($d, 1), $e + 1];
        }
        $d[$i] = (string) ((int) $d[$i] + 1);
        return [$d, $e];
    }

    /** @return array{0: string, 1: int} */
    private static function trimmed(string $d, int $e): array
    {
        $t = rtrim($d, '0');
        return [$t === '' ? '0' : $t, $e + 1];
    }

    /**
     * A string as Python's json.dumps writes it with ensure_ascii: \" \\ \b \f \n \r \t, space to ~ as they are, every
     * other character as \uXXXX in lowercase hex (two of them, a surrogate pair, past U+FFFF).
     */
    private static function quote(string $s): string
    {
        self::$plain ??= implode('', array_map('chr', array_diff(range(0x20, 0x7E), [0x22, 0x5C])));
        $out = '"';
        $n = \strlen($s);
        $i = 0;
        while ($i < $n) {
            $run = strspn($s, self::$plain, $i);
            if ($run > 0) {
                $out .= substr($s, $i, $run);
                $i += $run;
                continue;
            }
            $c = \ord($s[$i]);
            if ($c < 0x80) {
                $cp = $c;
                $i++;
            } elseif ($c >= 0xF0) {
                $cp = (($c & 0x07) << 18) | ((\ord($s[$i + 1]) & 0x3F) << 12) | ((\ord($s[$i + 2]) & 0x3F) << 6) | (\ord($s[$i + 3]) & 0x3F);
                $i += 4;
            } elseif ($c >= 0xE0) {
                $cp = (($c & 0x0F) << 12) | ((\ord($s[$i + 1]) & 0x3F) << 6) | (\ord($s[$i + 2]) & 0x3F);
                $i += 3;
            } else {
                $cp = (($c & 0x1F) << 6) | (\ord($s[$i + 1]) & 0x3F);
                $i += 2;
            }
            if (isset(self::SHORT[$cp])) {
                $out .= self::SHORT[$cp];
            } elseif ($cp > 0xFFFF) {
                $v = $cp - 0x10000;
                $out .= sprintf('\\u%04x\\u%04x', 0xD800 + ($v >> 10), 0xDC00 + ($v & 0x3FF));
            } else {
                $out .= sprintf('\\u%04x', $cp);
            }
        }
        return $out . '"';
    }

    private static function invalid(string $why): \UnexpectedValueException
    {
        return new \UnexpectedValueException('not a JSON text: ' . $why);
    }

    private function space(): void
    {
        $this->pos += strspn($this->s, " \t\n\r", $this->pos);
    }

    /** @return array{t: string, from: int, to: int, v: mixed} */
    private function value(int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw self::invalid('nested deeper than ' . self::MAX_DEPTH);
        }
        $this->space();
        $from = $this->pos;
        switch ($this->s[$this->pos] ?? '') {
            case '{':
                return $this->object($from, $depth);
            case '[':
                return $this->list($from, $depth);
            case '"':
                $v = $this->string();
                return ['t' => 'string', 'from' => $from, 'to' => $this->pos, 'v' => $v];
            case 't':
                return $this->word('true', $from);
            case 'f':
                return $this->word('false', $from);
            case 'n':
                return $this->word('null', $from);
        }
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?/', $this->s, $m, 0, $this->pos) !== 1 || $m[0] === '') {
            throw self::invalid('no JSON value at byte ' . $this->pos);
        }
        $this->pos += \strlen($m[0]);
        return ['t' => 'number', 'from' => $from, 'to' => $this->pos, 'v' => $m[0]];
    }

    /** @return array{t: string, from: int, to: int, v: mixed} */
    private function object(int $from, int $depth): array
    {
        $this->pos++;
        $pairs = [];
        $this->space();
        if (($this->s[$this->pos] ?? '') === '}') {
            $this->pos++;
            return ['t' => 'object', 'from' => $from, 'to' => $this->pos, 'v' => $pairs];
        }
        while (true) {
            $this->space();
            if (($this->s[$this->pos] ?? '') !== '"') {
                throw self::invalid('an object key must be a string, at byte ' . $this->pos);
            }
            $key = $this->string();
            $this->space();
            if (($this->s[$this->pos] ?? '') !== ':') {
                throw self::invalid('expected : at byte ' . $this->pos);
            }
            $this->pos++;
            $pairs[] = [$key, $this->value($depth + 1)];
            $this->space();
            $c = $this->s[$this->pos] ?? '';
            $this->pos++;
            if ($c === '}') {
                return ['t' => 'object', 'from' => $from, 'to' => $this->pos, 'v' => $pairs];
            }
            if ($c !== ',') {
                throw self::invalid('expected , or } at byte ' . ($this->pos - 1));
            }
        }
    }

    /** @return array{t: string, from: int, to: int, v: mixed} */
    private function list(int $from, int $depth): array
    {
        $this->pos++;
        $items = [];
        $this->space();
        if (($this->s[$this->pos] ?? '') === ']') {
            $this->pos++;
            return ['t' => 'array', 'from' => $from, 'to' => $this->pos, 'v' => $items];
        }
        while (true) {
            $items[] = $this->value($depth + 1);
            $this->space();
            $c = $this->s[$this->pos] ?? '';
            $this->pos++;
            if ($c === ']') {
                return ['t' => 'array', 'from' => $from, 'to' => $this->pos, 'v' => $items];
            }
            if ($c !== ',') {
                throw self::invalid('expected , or ] at byte ' . ($this->pos - 1));
            }
        }
    }

    /** @return array{t: string, from: int, to: int, v: mixed} */
    private function word(string $w, int $from): array
    {
        if (substr($this->s, $this->pos, \strlen($w)) !== $w) {
            throw self::invalid('no JSON value at byte ' . $this->pos);
        }
        $this->pos += \strlen($w);
        return ['t' => $w, 'from' => $from, 'to' => $this->pos, 'v' => null];
    }

    /**
     * A string's characters as UTF-8, its escapes read as Python's json reads them: a \u escape of a high surrogate
     * followed by one of a low surrogate is one character; any other surrogate stays a character of its own.
     */
    private function string(): string
    {
        $out = '';
        $this->pos++;
        while (true) {
            // a run of plain ASCII
            if (preg_match('/\G[\x20\x21\x23-\x5B\x5D-\x7F]+/', $this->s, $m, 0, $this->pos) === 1) {
                $out .= $m[0];
                $this->pos += \strlen($m[0]);
            }
            $c = $this->s[$this->pos] ?? null;
            if ($c === null) {
                throw self::invalid('a string that does not end');
            }
            if ($c === '"') {
                $this->pos++;
                return $out;
            }
            if ($c === '\\') {
                $out .= $this->escape();
                continue;
            }
            if (\ord($c) < 0x20) {
                throw self::invalid('a control character in a string, at byte ' . $this->pos);
            }
            // characters written as UTF-8 in the text itself: checked (no overlong form, no surrogate)
            preg_match('/\G[\x80-\xFF]+/', $this->s, $m, 0, $this->pos);
            if (preg_match('//u', $m[0]) !== 1) {
                throw self::invalid('text that is not UTF-8, at byte ' . $this->pos);
            }
            $out .= $m[0];
            $this->pos += \strlen($m[0]);
        }
    }

    private function escape(): string
    {
        $e = $this->s[$this->pos + 1] ?? '';
        if (isset(self::ESCAPES[$e])) {
            $this->pos += 2;
            return self::ESCAPES[$e];
        }
        if ($e !== 'u') {
            throw self::invalid('a bad escape at byte ' . $this->pos);
        }
        $cp = $this->hex4($this->pos + 2);
        $this->pos += 6;
        if ($cp >= 0xD800 && $cp <= 0xDBFF && substr($this->s, $this->pos, 2) === '\\u') {
            $low = $this->hex4($this->pos + 2);
            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                $cp = 0x10000 + (($cp - 0xD800) << 10) + ($low - 0xDC00);
                $this->pos += 6;
            }
        }
        return self::utf8($cp);
    }

    private function hex4(int $at): int
    {
        $h = substr($this->s, $at, 4);
        if (preg_match('/^[0-9a-fA-F]{4}$/D', $h) !== 1) {
            throw self::invalid('a bad \\u escape at byte ' . ($at - 2));
        }
        return (int) hexdec($h);
    }

    /** A code point as UTF-8 (a surrogate as its own three bytes). */
    private static function utf8(int $cp): string
    {
        if ($cp < 0x80) {
            return \chr($cp);
        }
        if ($cp < 0x800) {
            return \chr(0xC0 | ($cp >> 6)) . \chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return \chr(0xE0 | ($cp >> 12)) . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
        }
        return \chr(0xF0 | ($cp >> 18)) . \chr(0x80 | (($cp >> 12) & 0x3F)) . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
    }
}

<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Splits GDL source into statements of tokens.
 *
 * - `!` starts a comment (outside strings)
 * - a line ending in `,` or `\` continues on the next line
 * - `:` separates statements; `"name":` / `100:` at the start of a line is a label
 */
final class Lexer
{
    private const array TWO_CHAR_OPS = ['**', '<=', '>=', '<>'];
    private const string ONE_CHAR_OPS = '+-*/^%=#<>&|@()[]{},:.';

    /**
     * @return list<array{line: int, label: string|null, tokens: list<Token>}>
     */
    public function statements(string $source): array
    {
        $out = [];
        foreach ($this->logicalLines($source) as [$line, $text, $lineMap]) {
            $tokens = $this->tokenize($text, $lineMap);
            if ($tokens === []) {
                continue;
            }

            $label = null;
            if (count($tokens) >= 2 && ($tokens[0]->type === Token::STR || $tokens[0]->type === Token::NUM) && $tokens[1]->isOp(':')) {
                $label = self::labelKey($tokens[0]->value);
                $tokens = array_slice($tokens, 2);
                $out[] = ['line' => $line, 'label' => $label, 'tokens' => []];
            }

            $current = [];
            $depth = 0;
            foreach ($tokens as $tok) {
                if ($tok->isOp('(') || $tok->isOp('[') || $tok->isOp('{')) {
                    $depth++;
                } elseif ($tok->isOp(')') || $tok->isOp(']') || $tok->isOp('}')) {
                    $depth--;
                }
                if ($depth === 0 && $tok->isOp(':')) {
                    if ($current !== []) {
                        $out[] = ['line' => $current[0]->line, 'label' => null, 'tokens' => $current];
                    }
                    $current = [];
                    continue;
                }
                $current[] = $tok;
            }
            if ($current !== []) {
                $out[] = ['line' => $current[0]->line, 'label' => null, 'tokens' => $current];
            }
        }

        return $out;
    }

    /**
     * Value of a number literal as Archicad reads it — not the nearest double: the decimals are summed
     * digit by digit (digit × f, f = 0.1, then f / 10 per place), added to the integer part, and an
     * exponent is applied by repeated × 0.1 (negative) or × 10. So 0.3 is 0.30000000000000004 and
     * 0.1 + 0.2 = 0.3 in GDL. Measured with the AC 27 interpreter (LP_XMLConverter -checkall): 161
     * literals, 80 of them predicted before measuring (reference/BEFUNDE.md).
     */
    public static function number(string $lit): float
    {
        $s = strtoupper($lit);
        $e = 0;
        if (($p = strpos($s, 'E')) !== false) {
            $e = (int) substr($s, $p + 1);
            $s = substr($s, 0, $p);
        }
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $sum = 0.0;
        $f = 0.1;
        foreach (str_split($frac) as $d) {
            if ($d !== '') {
                $sum += (int) $d * $f;
                $f /= 10;
            }
        }
        $v = ($int === '' ? 0.0 : (float) $int) + $sum;
        for ($i = 0; $i < abs($e); $i++) {
            $v = $e < 0 ? $v * 0.1 : $v * 10;
        }

        return $v;
    }

    /** Labels: strings are case-sensitive, numbers are normalised ("100" == 100.0). */
    public static function labelKey(string|float $value): string
    {
        return is_float($value) ? 'n:' . (string) (int) round($value) : 's:' . $value;
    }

    /**
     * @return list<array{0: int, 1: string, 2: list<array{0: int, 1: int}>}> start line, text, offset→line map
     */
    private function logicalLines(string $source): array
    {
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        if (str_starts_with($source, "\u{FEFF}")) {
            $source = substr($source, 3);
        }
        // non-breaking spaces occur in real scripts and count as white space
        $source = str_replace("\u{00A0}", ' ', $source);
        $physical = explode("\n", $source);

        $out = [];
        $text = '';
        $map = [];
        $start = 0;
        $quote = null; // open string delimiter carried over a "\" continuation
        foreach ($physical as $i => $raw) {
            $lineNo = $i + 1;
            $inString = $quote !== null;
            $code = $this->stripComment($raw, $quote);
            $code = $quote === null ? rtrim($code) : $code;
            if ($text === '') {
                $start = $lineNo;
            } elseif (!$inString && trim($code) === '') {
                continue; // empty / comment line inside a continuation
            }
            $map[] = [strlen($text), $lineNo];
            if ($quote !== null) {
                // line ends inside a string: only a trailing "\" continues it
                $trimmed = rtrim($code);
                if (str_ends_with($trimmed, '\\')) {
                    $text .= substr($trimmed, 0, -1);
                    continue;
                }
                // unterminated: Archicad closes the string at the line end and drops trailing white space
                // (measured with the AC 27 compiler: "XY␣␣ ⏎ → "XY", reference/BEFUNDE.md)
                $code = rtrim($code) . $quote;
                $quote = null;
            }
            if (str_ends_with($code, '\\')) {
                $text .= substr($code, 0, -1) . ' ';
                continue;
            }
            $text .= $code;
            if (str_ends_with($code, ',')) {
                $text .= ' ';
                continue;
            }
            if (trim($text) !== '') {
                $out[] = [$start, $text, $map];
            }
            $text = '';
            $map = [];
        }
        if (trim($text) !== '') {
            $out[] = [$start, $text, $map];
        }

        return $out;
    }

    /**
     * Removes a "!" comment outside strings. $quote is the open string delimiter
     * at the start of the line (continued string) and is updated for the line end.
     */
    private function stripComment(string $line, ?string &$quote): string
    {
        $len = strlen($line);
        for ($k = 0; $k < $len; $k++) {
            $q = self::quoteAt($line, $k);
            if ($quote !== null) {
                if ($q === $quote) {
                    $quote = null;
                    $k += strlen($q) - 1;
                }
            } elseif ($q !== null && !self::isUnitMark($line, $k)) {
                $quote = $q;
                $k += strlen($q) - 1;
            } elseif ($line[$k] === '!') {
                return substr($line, 0, $k);
            }
        }

        return $line;
    }

    /** String delimiters: " ' ` ´ (GDL accepts all four). */
    private static function quoteAt(string $s, int $k): ?string
    {
        $ch = $s[$k];
        if ($ch === '"' || $ch === "'" || $ch === '`') {
            return $ch;
        }
        if ($ch === "\xC2" && ($s[$k + 1] ?? '') === "\xB4") {
            return "\u{00B4}";
        }

        return null;
    }

    /** 12' (feet) and 4" (inches): a quote directly after a digit is a unit mark. */
    private static function isUnitMark(string $s, int $k): bool
    {
        return ($s[$k] === "'" || $s[$k] === '"') && $k > 0 && ctype_digit($s[$k - 1]);
    }

    /**
     * @param list<array{0: int, 1: int}> $lineMap
     * @return list<Token>
     */
    private function tokenize(string $text, array $lineMap): array
    {
        $tokens = [];
        $n = strlen($text);
        $k = 0;
        while ($k < $n) {
            $ch = $text[$k];
            $line = self::lineAt($lineMap, $k);

            if ($ch === ' ' || $ch === "\t") {
                $k++;
                continue;
            }
            $q = self::quoteAt($text, $k);
            if ($q !== null) {
                $end = strpos($text, $q, $k + strlen($q));
                if ($end === false) {
                    throw new GdlError('Zeichenkette nicht geschlossen', $line);
                }
                $from = $k + strlen($q);
                $tokens[] = new Token(Token::STR, substr($text, $from, $end - $from), $line);
                $k = $end + strlen($q);
                continue;
            }
            if (ctype_digit($ch) || ($ch === '.' && $k + 1 < $n && ctype_digit($text[$k + 1]))) {
                // number, optionally imperial: 12'  4"  5' 4"  (feet/inches → metres)
                if (preg_match('/\G(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/', $text, $m, 0, $k) !== 1) {
                    throw new GdlError('Ungültige Zahl', $line);
                }
                $value = self::number($m[0]);
                $k += strlen($m[0]);
                // fractional inches as in Graphisoft's scripts: 1/2"  8 1/2"  0'-3 5/32" (b-1/2" is b minus half an
                // inch; feet and inches joined by "-" as Archicad writes them, %ffi: 1'-0")
                if (ctype_digit($m[0]) && preg_match('/\G(?:\/(\d+)| (\d+)\/(\d+))"/', $text, $mf, 0, $k) === 1) {
                    $value = ($mf[1] ?? '') !== '' ? $value / max(1, (int) $mf[1]) : $value + (int) $mf[2] / max(1, (int) $mf[3]);
                    $tokens[] = new Token(Token::NUM, $value * 0.0254, $line);
                    $k += strlen($mf[0]);
                    continue;
                }
                if (($text[$k] ?? '') === "'") {
                    $value *= 0.3048;
                    $k++;
                    if (preg_match('/\G(?:-|\s*)(?:(\d+) (\d+)\/(\d+)|(\d+)\/(\d+)|(\d+\.?\d*|\.\d+))"/', $text, $mi, 0, $k) === 1) {
                        $inches = ($mi[1] ?? '') !== '' ? (int) $mi[1] + (int) $mi[2] / max(1, (int) $mi[3])
                            : (($mi[4] ?? '') !== '' ? (int) $mi[4] / max(1, (int) $mi[5]) : self::number($mi[6]));
                        $value += $inches * 0.0254;
                        $k += strlen($mi[0]);
                    }
                } elseif (($text[$k] ?? '') === '"') {
                    $value *= 0.0254;
                    $k++;
                }
                $tokens[] = new Token(Token::NUM, $value, $line);
                continue;
            }
            if (preg_match('/\G[A-Za-z_~][A-Za-z0-9_~]*/', $text, $m, 0, $k) === 1) {
                $tokens[] = new Token(Token::ID, $m[0], $line);
                $k += strlen($m[0]);
                continue;
            }
            $two = substr($text, $k, 2);
            if (in_array($two, self::TWO_CHAR_OPS, true)) {
                $tokens[] = new Token(Token::OP, $two, $line);
                $k += 2;
                continue;
            }
            if (str_contains(self::ONE_CHAR_OPS, $ch)) {
                $tokens[] = new Token(Token::OP, $ch, $line);
                $k++;
                continue;
            }
            if (ord($ch) >= 0x80) {
                throw new GdlError('Unerwartetes Zeichen außerhalb einer Zeichenkette', $line);
            }
            throw new GdlError("Unerwartetes Zeichen '$ch'", $line);
        }

        return $tokens;
    }

    /** @param list<array{0: int, 1: int}> $map */
    private static function lineAt(array $map, int $offset): int
    {
        $line = $map[0][1] ?? 0;
        foreach ($map as [$start, $l]) {
            if ($start > $offset) {
                break;
            }
            $line = $l;
        }

        return $line;
    }
}

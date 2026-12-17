<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Built-in GDL functions. Trigonometry in degrees.
 * Rounding/formatting semantics follow reference/BEFUNDE.md (Archicad 27).
 */
final class Functions
{
    /** Number of leading input arguments per output-variable function (rest are outputs). */
    private const array REQUEST_INPUTS = ['REQUEST' => 2, 'APPLICATION_QUERY' => 2];

    /**
     * Requests whose inputs do not depend on the {n} suffix (inputs after the name). Reference 28 writes
     * REQUEST("PROFILE_COMPONENTS" …) and REQUEST{4}("PROFILE_COMPONENT_INFO", profile, component, field …);
     * Stair objects use {2} and {3} for them and works in Archicad.
     */
    private const array FIXED_REQUEST_INPUTS = ['PROFILE_COMPONENTS' => 1, 'PROFILE_DEFAULT_GEOMETRY' => 1,
        'PROFILE_DEFAULT_BOUNDINGBOX' => 1, 'PROFILE_COMPONENT_INFO' => 3];

    public function __construct(private readonly Interpreter $rt, private readonly Locale $locale)
    {
    }

    public function call(array $n, int $line): mixed
    {
        $name = $n['name'];
        $nodes = $n['args'];

        switch ($name) {
            case 'REQUEST':
            case 'APPLICATION_QUERY':
                return $this->request($name, $n['suffix'], $nodes, $line);
            case 'REQ':
                return $this->req($nodes, $line);
            case 'STR':
                if (($n['suffix'] ?? null) === 2) {
                    // STR{2}(format, value [, interval]): the interval string goes to the third argument
                    $a2 = $this->rt->evalArgs(array_slice($nodes, 0, 2), $line);
                    [$text, $interval] = StrFormat::format($this->s($a2[0] ?? '', $line), $this->num($a2[1] ?? 0.0, $line), $this->locale, $line);
                    if (isset($nodes[2])) {
                        $this->rt->store($nodes[2], $interval, $line);
                    }
                    return $text;
                }
                break;
            case 'VARDIM1':
            case 'VARDIM2':
                return $this->vardim($name, $nodes, $line);
            case 'IND':
                return $this->ind($nodes, $line);
            case 'GET':
            case 'USE':
                $count = (int) round($this->num($this->rt->evalNode($nodes[0] ?? ['k' => 'num', 'v' => 1.0], $line), $line));
                $vals = $this->rt->takeBuffer($count, $name === 'GET', $line);
                return $vals[0] ?? 0.0;
            case 'OPEN':
                $a = $this->rt->evalArgs($nodes, $line);
                return $this->rt->openChannel((string) ($a[0] ?? ''), (string) ($a[1] ?? ''), (string) ($a[2] ?? ''), $line);
            case 'INPUT':
                // INPUT(channel, record, field, var1 …): TEXT add-on, files of the library (Interpreter::inputChannel)
                $a = array_map(fn ($node) => $this->rt->evalNode($node, $line), array_slice($nodes, 0, 3));
                $outs = array_slice($nodes, 3);
                [$ret, $values] = $this->rt->inputChannel((int) round($this->num($a[0] ?? 0.0, $line)), $a[1] ?? 1.0, $a[2] ?? 1.0, count($outs), $line);
                foreach ($outs as $i => $node) {
                    if (array_key_exists($i, $values)) {
                        $this->rt->store($node, $values[$i], $line);
                    }
                }
                return $ret;
            case 'SPLIT':
                return $this->split($nodes, $line);
            case 'HASKEY':
                return Values::bool($this->rt->hasPath($nodes[0] ?? throw new GdlError('HASKEY: Parameter fehlt', $line), $line));
            case 'REMOVEKEY':
                $this->rt->removePath($nodes[0] ?? throw new GdlError('REMOVEKEY: Parameter fehlt', $line), $line);
                return 1.0;
            case 'PARVALUE_DESCRIPTION':
                $a = $this->rt->evalArgs($nodes, $line);
                return $this->rt->parvalueDescription($this->s($a[0] ?? '', $line), $line);
            case 'ADDGROUP':
            case 'SUBGROUP':
            case 'ISECTGROUP':
                $a = $this->rt->evalArgs($nodes, $line);
                return $this->rt->groupOp(['ADDGROUP' => 'add', 'SUBGROUP' => 'sub', 'ISECTGROUP' => 'isect'][$name], $this->s($a[0] ?? '', $line), $this->s($a[1] ?? '', $line), $line);
            case 'INITADDONSCOPE':
                $a = $this->rt->evalArgs(array_slice($nodes, 0, 1), $line);
                return $this->rt->polyOps($line)->init($this->s($a[0] ?? '', $line));
            case 'CALLFUNCTION':
                // CALLFUNCTION (channel, operation, name, outputs…): outputs are written like REQUEST answers
                $a = $this->rt->evalArgs(array_slice($nodes, 0, 3), $line);
                [$count, $outs] = $this->rt->polyOps($line)->call((int) round($this->num($a[0] ?? 0.0, $line)), $this->s($a[1] ?? '', $line), $this->s($a[2] ?? '', $line));
                foreach ($outs as $i => $value) {
                    if (isset($nodes[3 + $i])) {
                        $this->rt->store($nodes[3 + $i], $value, $line);
                    }
                }
                return $count;
            case 'SWEEPGROUP':
                // SWEEPGROUP{n} (group, x, y, z [, edgeColor, materialId, materialColor, method, status])
                $a = $this->rt->evalArgs($nodes, $line);
                return $this->rt->sweepGroup($this->s($a[0] ?? '', $line), [$this->num($a[1] ?? 0.0, $line), $this->num($a[2] ?? 0.0, $line), $this->num($a[3] ?? 0.0, $line)],
                    (int) ($n['suffix'] ?? 1), ($n['suffix'] ?? 1) >= 3 ? (int) round($this->num($a[7] ?? 0.0, $line)) : 0, $line);
            case 'LIBRARYGLOBAL':
                // LIBRARYGLOBAL(object, parameter, value): 1 and value filled if available, else 0
                $a = $this->rt->evalArgs(array_slice($nodes, 0, 2), $line);
                $object = $this->s($a[0] ?? '', $line);
                $param = $this->s($a[1] ?? '', $line);
                $value = $this->rt->libraryGlobal === null ? null : ($this->rt->libraryGlobal)($object, $param);
                if ($value === null || !isset($nodes[2])) {
                    $this->rt->warnOnce("lg:$object:$param", $line, "LIBRARYGLOBAL(\"$object\", \"$param\") nicht verfügbar – liefert 0");
                    return 0.0;
                }
                $this->rt->store($nodes[2], $value, $line);
                return 1.0;
        }

        $a = $this->rt->evalArgs($nodes, $line);
        $x = fn (int $i = 0): float => $this->num($a[$i] ?? throw new GdlError("$name: Parameter fehlt", $line), $line);

        switch ($name) {
            case 'SIN': return sin(deg2rad($x()));
            case 'COS': return cos(deg2rad($x()));
            case 'TAN': return tan(deg2rad($x()));
            case 'ASN':
                $v = $x();
                if ($v < -1 || $v > 1) {
                    throw new GdlError('ASN: Argument außerhalb [-1, 1]', $line);
                }
                return rad2deg(asin($v));
            case 'ACS':
                $v = $x();
                if ($v < -1 || $v > 1) {
                    throw new GdlError('ACS: Argument außerhalb [-1, 1]', $line);
                }
                return rad2deg(acos($v));
            case 'ATN': return rad2deg(atan($x()));
            case 'SQR':
                $v = $x();
                if ($v < 0) {
                    throw new GdlError('SQR: negatives Argument', $line);
                }
                return sqrt($v);
            case 'ABS': return abs($x());
            case 'INT': return floor($x());
            case 'FRA': $v = $x(); return $v - floor($v);
            case 'CEIL': return ceil($x());
            // measured: ROUND_INT(-2.5) = -3 → half away from zero (PHP round default)
            case 'ROUND_INT': return round($x());
            case 'SGN': $v = $x(); return $v > 0 ? 1.0 : ($v < 0 ? -1.0 : 0.0);
            case 'EXP': return exp($x());
            case 'LOG':
                $v = $x();
                if ($v <= 0) {
                    throw new GdlError('LOG: Argument muss positiv sein', $line);
                }
                return log($v);
            case 'LGT':
                $v = $x();
                if ($v <= 0) {
                    throw new GdlError('LGT: Argument muss positiv sein', $line);
                }
                return log10($v);
            case 'MIN':
            case 'MAX':
                if ($a === []) {
                    throw new GdlError("$name: Parameter fehlt", $line);
                }
                $nums = array_map(fn ($v) => $this->num($v, $line), $a);
                return $name === 'MIN' ? min($nums) : max($nums);
            case 'RND': return mt_rand() / mt_getrandmax() * $x();
            case 'BITTEST': return Values::bool(((int) $x(0) >> (int) $x(1) & 1) === 1);
            case 'BITSET':
                $v = (int) $x(0);
                $bit = (int) $x(1);
                $on = count($a) < 3 || Values::truthy($a[2]);
                return (float) ($on ? $v | (1 << $bit) : $v & ~(1 << $bit));
            case 'NOT': return Values::bool(!Values::truthy($a[0] ?? 0.0));
            case 'STR': return $this->str($a, $line);
            case 'STRLEN': return (float) mb_strlen($this->s($a[0] ?? '', $line));
            case 'STRSTR':
                $hay = $this->s($a[0] ?? '', $line);
                $needle = $this->s($a[1] ?? '', $line);
                $ci = isset($a[2]) && Values::truthy($a[2]);
                if ($needle === '') {
                    return 0.0;
                }
                $p = $ci ? mb_stripos($hay, $needle) : mb_strpos($hay, $needle);
                return $p === false ? 0.0 : (float) ($p + 1);
            case 'STRSUB':
                $s = $this->s($a[0] ?? '', $line);
                $start = max(1, (int) $x(1));
                $len = max(0, (int) $x(2));
                return mb_substr($s, $start - 1, $len);
            case 'STRTOUPPER': return mb_strtoupper($this->s($a[0] ?? '', $line));
            // localized string _("…") (Archicad 25+): the translation of the package's dictionary, else the text
            case '_':
                $text = $this->s($a[0] ?? '', $line);
                return $this->rt->texts[$text] ?? $text;
            case 'STRTOLOWER': return mb_strtolower($this->s($a[0] ?? '', $line));
            case 'VARTYPE': return is_string($a[0] ?? null) ? 2.0 : 1.0;
            case 'NTR': return (float) $this->rt->transformDepth();
            case 'STW':
                $this->rt->warnOnce('fn:STW', $line, 'STW (Textbreite) wird geschätzt');
                return mb_strlen($this->s($a[0] ?? '', $line)) * 0.6;
        }

        $this->rt->warnOnce('fn:' . $name, $line, "Funktion $name wird noch nicht unterstützt – liefert 0");

        return 0.0;
    }

    private function str(array $a, int $line): string
    {
        if (count($a) >= 3) {
            return Values::strFormat($this->num($a[0], $line), $this->num($a[1], $line), $this->num($a[2], $line), $this->locale, $line);
        }
        if (count($a) === 2) {
            // STR(format, value): format as text (selfGDL STR, 2nd form)
            if (!is_string($a[0])) {
                throw new GdlError('STR: Format muss eine Zeichenkette sein (Zahl gefunden)', $line);
            }
            return StrFormat::format($a[0], $this->num($a[1], $line), $this->locale, $line)[0];
        }
        throw new GdlError('STR: falsche Anzahl Parameter', $line);
    }

    private function request(string $name, ?int $suffix, array $nodes, int $line): float
    {
        $inputCount = self::REQUEST_INPUTS[$name];
        $what = $this->rt->evalNode($nodes[0] ?? throw new GdlError("$name: Name fehlt", $line), $line);
        $fixed = self::FIXED_REQUEST_INPUTS[strtoupper(is_string($what) ? $what : '')] ?? null;
        if ($name === 'REQUEST' && $fixed !== null) {
            $inputCount = 1 + $fixed;
            $suffix = null;
        }
        $inputs = [];
        for ($i = 1; $i < $inputCount && $i < count($nodes); $i++) {
            $inputs[] = $this->rt->evalNode($nodes[$i], $line);
        }
        // REQUEST{2}/{3} carry extra input arguments
        if ($suffix !== null && $suffix > 1) {
            for ($i = $inputCount; $i < $inputCount + $suffix - 1 && $i < count($nodes); $i++) {
                $inputs[] = $this->rt->evalNode($nodes[$i], $line);
            }
            $inputCount += $suffix - 1;
        }
        $outNodes = array_slice($nodes, $inputCount);

        $key = strtoupper(is_string($what) ? $what : (string) $what);
        if ($name === 'APPLICATION_QUERY' && $key === 'PARAMETER_SCRIPT' && strtoupper((string) ($inputs[0] ?? '')) === 'FIRSTOCCASION_IN_PROGRESS') {
            if (isset($outNodes[0])) {
                $this->rt->store($outNodes[0], Values::bool($this->rt->firstOccasion), $line);
            }
            return 1.0;
        }
        if ($key === 'NAME_OF_MAIN' || $key === 'NAME_OF_MACRO') {
            // selfGDL: NAME_OF_MAIN = calling main object ("" if not run as a macro), NAME_OF_MACRO = this object
            if (isset($outNodes[0])) {
                $this->rt->store($outNodes[0], $key === 'NAME_OF_MAIN' ? $this->rt->mainName : $this->rt->objectName, $line);
            }
            return 1.0;
        }
        if ($key === 'ID_OF_MAIN') {
            // selfGDL: the element ID of the placed (main) object, same as GLOB_ID (context: "") — GS WallContourDivider
            // compares it with a string
            if (isset($outNodes[0])) {
                $id = $this->rt->evalNode(['k' => 'var', 'name' => 'GLOB_ID', 'idx' => []], $line);
                $this->rt->store($outNodes[0], is_string($id) ? $id : '', $line);
            }
            return 1.0;
        }
        if ($key === 'ASSOCLP_NAME') {
            // name of the element a label is associated with — the viewer shows labels on their own
            if (isset($outNodes[0])) {
                $this->rt->store($outNodes[0], '', $line);
            }
            return 1.0;
        }
        if ($key === 'ANCESTRY_INFO') {
            // 0: this library part (name, guid) and its parents (name, guid …); parent names stay empty
            // when the templates are not loaded (Reference). 1: replaced library part — none here.
            if ((int) ($inputs[0] ?? 0) !== 0) {
                return 0.0;
            }
            $values = [$this->rt->objectName, ''];
            foreach ($this->rt->ancestry as $guid) {
                array_push($values, '', $guid);
            }
            $last = count($outNodes) - 1;
            foreach ($outNodes as $i => $node) {
                if ($i === $last && count($values) > count($outNodes) && $node['idx'] === [] && $this->rt->arrayInfo($node['name']) !== null) {
                    $this->rt->store($node, array_slice($values, $i), $line);
                    break;
                }
                if (array_key_exists($i, $values)) {
                    $this->rt->store($node, $values[$i], $line);
                }
            }
            return (float) count($values);
        }
        if ($key === 'HEIGHT_OF_STYLE') {
            // selfGDL: height of a DEFINE STYLE style in mm, optionally descent and line gap; return value = number of
            // values passed (AC 27 compiler: 3 for three variables), 0 for an unknown style.
            // ASSUMPTION: descent and line gap 0 — the compiler has no fonts (0, 0, 0); to be measured in Archicad
            $style = $this->rt->result()->styles[strtoupper((string) ($inputs[0] ?? ''))] ?? null;
            if ($style === null) {
                return 0.0;
            }
            $values = [(float) $style['size'], 0.0, 0.0];
            foreach (array_slice($outNodes, 0, 3) as $i => $node) {
                $this->rt->store($node, $values[$i], $line);
            }
            return (float) min(3, count($outNodes));
        }
        if ($key === 'TEXTBLOCK_INFO') {
            $size = $this->rt->textblockInfo((string) ($inputs[0] ?? ''));
            if ($size === null) {
                return 0.0;
            }
            foreach (array_slice($outNodes, 0, 2) as $i => $node) {
                $this->rt->store($node, round($size[$i], 6), $line);
            }
            return 2.0;
        }
        $answer = $this->rt->requests()?->request($key, $inputs, count($outNodes));
        if ($answer === null) {
            $this->rt->warnOnce('req:' . $key, $line, "$name(\"$what\") wird noch nicht unterstützt – liefert 0");
            return 0.0;
        }
        [$ret, $outs] = $answer;
        $last = count($outNodes) - 1;
        foreach ($outNodes as $i => $node) {
            // more values than variables: the last one takes the rest if it is an array
            // (selfGDL STORY_INFO: DIM geINFO[] … REQUEST("STORY_INFO", "", nr, geINFO))
            if ($i === $last && count($outs) > count($outNodes) && $node['k'] === 'var' && $node['idx'] === []
                && $this->rt->arrayInfo($node['name']) !== null) {
                $this->rt->store($node, array_slice($outs, $i), $line);
                continue;
            }
            if (array_key_exists($i, $outs)) {
                $this->rt->store($node, $outs[$i], $line);
            }
        }

        return (float) $ret;
    }

    /** REQ("name") — returns the single value directly. */
    private function req(array $nodes, int $line): mixed
    {
        $what = $this->rt->evalNode($nodes[0] ?? throw new GdlError('REQ: Name fehlt', $line), $line);
        $key = strtoupper((string) $what);
        $answer = $this->rt->requests()?->request($key, [], 1);
        if ($answer === null || !isset($answer[1][0]) || is_array($answer[1][0])) {
            $this->rt->warnOnce('req:' . $key, $line, "REQ(\"$what\") wird noch nicht unterstützt – liefert 0");
            return 0.0;
        }

        return $answer[1][0];
    }

    private function vardim(string $name, array $nodes, int $line): float
    {
        $node = $nodes[0] ?? throw new GdlError("$name: Parameter fehlt", $line);
        if ($node['k'] !== 'var') {
            throw new GdlError("$name: Arrayname erwartet", $line);
        }
        // array inside a dictionary: VARDIM1(d.list) — the elements in between count, as written on the fly
        // (Reference VARDIM2, example 4: d.array[1], [2], [4] → 4 elements); Graphisoft macros of Archicad 28+
        if (isset($node['path'])) {
            $v = $this->rt->evalNode($node, $line);
            if (!is_array($v) || Values::isDict($v)) {
                throw new GdlError("$name: " . $node['name'] . ' … ist kein Array', $line);
            }
            $high = fn (array $list): int => $list === [] ? 0 : max(0, ...array_map('intval', array_keys($list)));
            if ($name === 'VARDIM1') {
                return (float) $high($v);
            }
            $n2 = 0;
            foreach ($v as $row) {
                if (is_array($row) && !Values::isDict($row)) {
                    $n2 = max($n2, $high($row));
                }
            }

            return (float) $n2;
        }
        $info = $this->rt->arrayInfo($node['name']);
        if ($info === null) {
            throw new GdlError("$name: {$node['name']} ist kein Array", $line);
        }

        return (float) ($name === 'VARDIM1' ? $info['n1'] : $info['n2']);
    }

    /** IND(MATERIAL|FILL|LINE_TYPE|BUILDING_MATERIAL|PROFILE|TEXTURE|STYLE, name) */
    private function ind(array $nodes, int $line): float
    {
        $kind = ($nodes[0]['k'] ?? '') === 'var' ? $nodes[0]['name'] : '?';
        $value = $this->rt->evalNode($nodes[1] ?? throw new GdlError('IND: Name fehlt', $line), $line);
        if (is_float($value)) {
            return $value;
        }
        // inline definitions first (negative indices), then the project attributes
        $idx = InlineAttributes::index($this->rt->result()->defined, $kind, (string) $value) ?? $this->rt->attributes()?->indexOf($kind, (string) $value);
        if ($idx === null) {
            $this->rt->warnOnce('ind:' . $kind . ':' . $value, $line, "IND($kind, \"$value\"): Attribut nicht vorhanden – liefert 0");
            return 0.0;
        }

        return (float) $idx;
    }

    /** SPLIT(string, format, var1, …): %n numbers, %s words; returns the count of filled variables. */
    private function split(array $nodes, int $line): float
    {
        $str = $this->s($this->rt->evalNode($nodes[0] ?? throw new GdlError('SPLIT: Parameter fehlt', $line), $line), $line);
        $fmt = $this->s($this->rt->evalNode($nodes[1] ?? throw new GdlError('SPLIT: Format fehlt', $line), $line), $line);
        $parts = preg_split('/(%[ns])/', $fmt, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $regex = '';
        $kinds = [];
        foreach ($parts as $p) {
            if ($p === '%n') {
                $regex .= '\s*([-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?)';
                $kinds[] = 'n';
            } elseif ($p === '%s') {
                $regex .= '\s*(\S+)';
                $kinds[] = 's';
            } else {
                $regex .= preg_quote(trim($p), '/') === '' ? '\s*' : '\s*' . preg_quote(trim($p), '/');
            }
        }
        if (preg_match('/^' . $regex . '/u', $str, $m) !== 1) {
            return 0.0;
        }
        $count = 0;
        foreach ($kinds as $i => $k) {
            $node = $nodes[$i + 2] ?? null;
            if ($node === null || !isset($m[$i + 1])) {
                break;
            }
            $this->rt->store($node, $k === 'n' ? (float) $m[$i + 1] : $m[$i + 1], $line);
            $count++;
        }

        return (float) $count;
    }

    private function num(mixed $v, int $line): float
    {
        return Values::num($v, $line);
    }

    private function s(mixed $v, int $line): string
    {
        return Values::str($v, $line);
    }
}

<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Lays out a TEXTBLOCK (paragraphs of text runs) for RICHTEXT2 and REQUEST("TEXTBLOCK_INFO")
 * with the advance widths of Arial (resources/font-metrics.json; other fonts are measured as Arial).
 *
 * Units (Reference TEXTBLOCK): fixed_height = 1 → lengths and style sizes in paper millimetres,
 * 0 → metres in model space. The layout works in model metres: unit = scale / 1000 or 1.
 * Line pitch = character size × line_spacing (selfGDL PARAGRAPH: 1 = lines directly on top of
 * each other); default tab every 12.7 mm.
 */
final class TextLayout
{
    private static ?array $metrics = null;

    /**
     * @param array{width: float, anchor: int, angle: float, widthFactor: float, charSpace: float, fixed: bool,
     *   paragraphs: list<array{align: int, first: float, left: float, right: float, spacing: float, tabs: list<float>,
     *   runs: list<array{text: string, style: string, pen: mixed}>}>} $block
     * @param array<string, array{font: string, size: float, anchor: int, face: int}> $styles
     * @return array{width: float, height: float, unit: float,
     *   pieces: list<array{x: float, y: float, text: string, size: float, font: string, face: int, pen: mixed}>}
     *   positions in model metres, origin = top-left corner of the block, y downwards
     */
    public static function layout(array $block, array $styles, float $scale): array
    {
        $unit = $block['fixed'] ? $scale / 1000 : 1.0;
        $limit = $block['width'] > 0 ? $block['width'] * $unit : INF;
        $wf = $block['widthFactor'] > 0 ? $block['widthFactor'] : 1.0;
        $cs = $block['charSpace'] > 0 ? $block['charSpace'] : 1.0;
        $lines = []; // each: [pieces, width, pitch, align, left, avail, last]
        foreach ($block['paragraphs'] as $p) {
            $left = $p['left'] * $unit;
            $avail = $limit - $p['right'] * $unit;
            $tabs = array_map(fn ($t) => $t * $unit, array_values(array_filter($p['tabs'], fn ($t) => $t > 0)));
            // words with their style: split at spaces (kept with the word), tabs and line breaks
            $tokens = [];
            foreach ($p['runs'] as $run) {
                $st = $styles[strtoupper($run['style'])] ?? ['font' => 'Arial', 'size' => 2.5, 'face' => 0];
                $size = $st['size'] * $unit;
                foreach (preg_split('/(\\\\n|\n|\\\\t|\t| )/u', $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                    $tokens[] = ['text' => $part, 'size' => $size, 'font' => $st['font'], 'face' => $st['face'], 'pen' => $run['pen']];
                }
            }
            $x = $left + $p['first'] * $unit;
            $line = [];
            $pitch = 0.0;
            $flush = function (bool $last) use (&$lines, &$line, &$x, &$pitch, $left, $avail, $p, $block, $styles, $unit): void {
                // trailing spaces do not count
                while ($line !== [] && $line[count($line) - 1]['text'] === ' ') {
                    array_pop($line);
                }
                $end = $line === [] ? $left : $line[count($line) - 1]['x'] + $line[count($line) - 1]['w'];
                if ($pitch == 0.0) {
                    $st = $styles[strtoupper($p['runs'][0]['style'] ?? '')] ?? ['size' => 2.5];
                    $pitch = $st['size'] * $unit;
                }
                $lines[] = ['pieces' => $line, 'end' => $end, 'pitch' => $pitch * ($p['spacing'] > 0 ? $p['spacing'] : 1.0),
                    'align' => $p['align'], 'left' => $left, 'avail' => $avail, 'last' => $last];
                $line = [];
                $x = $left;
                $pitch = 0.0;
            };
            foreach ($tokens as $t) {
                if ($t['text'] === "\n" || $t['text'] === '\\n') {
                    $flush(true);
                    continue;
                }
                if ($t['text'] === "\t" || $t['text'] === '\\t') {
                    $next = null;
                    foreach ($tabs as $tab) {
                        if ($tab > $x + 1e-9) {
                            $next = $tab;
                            break;
                        }
                    }
                    $step = 12.7 * $scale / 1000;
                    $x = $next ?? (floor($x / $step + 1e-9) + 1) * $step;
                    continue;
                }
                $w = self::width($t['text'], ($t['face'] & 1) === 1) * $t['size'] * $wf * $cs;
                if ($t['text'] !== ' ' && $line !== [] && $x + $w > $avail + 1e-9) {
                    $flush(false); // word wrap
                }
                if ($t['text'] === ' ' && $line === []) {
                    continue; // no leading space after a wrap
                }
                $line[] = $t + ['x' => $x, 'w' => $w];
                $x += $w;
                $pitch = max($pitch, $t['size']);
            }
            $flush(true);
        }

        $blockWidth = is_finite($limit) ? $limit : max(0.0, ...array_map(fn ($l) => $l['end'], $lines ?: [['end' => 0.0]]));
        $pieces = [];
        $y = 0.0;
        foreach ($lines as $l) {
            $shift = 0.0;
            $gap = 0.0;
            $right = is_finite($l['avail']) ? $l['avail'] : $blockWidth;
            $free = $right - $l['end'];
            if ($l['align'] === 2) {
                $shift = $free / 2;
            } elseif ($l['align'] === 3) {
                $shift = $free;
            } elseif ($l['align'] === 4 && !$l['last']) {
                $spaces = count(array_filter($l['pieces'], fn ($q) => $q['text'] === ' '));
                $gap = $spaces > 0 ? $free / $spaces : 0.0;
            }
            $extra = 0.0;
            $cur = null; // words of the same format in a row become one piece
            foreach ($l['pieces'] as $q) {
                if ($q['text'] === ' ' && $gap > 0) {
                    $extra += $gap;
                    $cur = null;
                    continue;
                }
                $x = $q['x'] + $shift + $extra;
                $same = $cur !== null && $pieces[$cur]['size'] === $q['size'] && $pieces[$cur]['font'] === $q['font']
                    && $pieces[$cur]['face'] === $q['face'] && $pieces[$cur]['pen'] === $q['pen'];
                if ($same) {
                    $pieces[$cur]['text'] .= $q['text'];
                    continue;
                }
                $pieces[] = ['x' => $x, 'y' => $y, 'text' => $q['text'], 'size' => $q['size'], 'font' => $q['font'], 'face' => $q['face'], 'pen' => $q['pen']];
                $cur = count($pieces) - 1;
            }
            $y += $l['pitch'];
        }

        return ['width' => $blockWidth, 'height' => $y, 'unit' => $unit, 'pieces' => $pieces];
    }

    /** Advance width of a string in units of the font size. */
    public static function width(string $text, bool $bold = false): float
    {
        self::$metrics ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/resources/font-metrics.json'), true) ?: [];
        $m = self::$metrics[$bold ? 'bold' : 'regular'] ?? [];
        $w = 0.0;
        foreach (mb_str_split($text) as $ch) {
            $w += $m[$ch] ?? ($m['_default'] ?? 0.55);
        }

        return $w;
    }
}

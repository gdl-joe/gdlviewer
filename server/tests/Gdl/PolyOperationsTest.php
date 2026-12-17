<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/**
 * PolyOperations add-on against Archicad 27 (reference run 10, 2026-10-09): the measuring script runs in the
 * interpreter, every case is compared with Archicad's answers. A contour may start at another vertex — the
 * start vertex of boolean results is not reproduced (reference/BEFUNDE.md); everything else must match.
 */
final class PolyOperationsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../reference';

    public function testMatchesArchicad(): void
    {
        $script = (string) file_get_contents(self::ROOT . '/archicad/GDLWeb-Referenz-POLY-2D-Script.gdl');
        $result = (new Engine())->run('', $script, '2d', ParameterSet::empty());
        self::assertNull($result->error, json_encode($result->error, JSON_UNESCAPED_UNICODE));
        $expected = self::cases((string) file_get_contents(self::ROOT . '/expected/archicad_ref_lauf10_poly_2026-10-09.txt'));
        $actual = self::cases((string) reset($result->files));
        self::assertCount(49, $expected);
        $diff = [];
        foreach ($expected as $id => $want) {
            $got = $actual[$id] ?? ['<fehlt>'];
            if ($got !== $want) {
                $diff[] = "$id\n  Archicad: " . implode("\n            ", $want) . "\n  PHP:      " . implode("\n            ", $got);
            }
        }
        self::assertSame([], $diff, "Abweichungen:\n" . implode("\n", $diff));
    }

    /** @return array<string, list<string>> per case: canonical lines (contours rotated to their smallest vertex) */
    private static function cases(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', ltrim($text, "\u{FEFF}")) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $c = array_map(fn ($v) => self::value(trim($v)), explode("\t", $line));
            $rows[$c[0]][] = $c;
        }
        $out = [];
        foreach ($rows as $id => $lines) {
            $canon = [];
            $poly = null;
            $flush = function () use (&$poly, &$canon): void {
                if ($poly === null) {
                    return;
                }
                $starts = [0];
                foreach (array_slice($poly['c'], 1) as $i => $end) {
                    $starts[] = (int) $end - ($i + 1);
                }
                $starts[] = count($poly['v']);
                $contours = [];
                for ($k = 0; $k + 1 < count($starts); $k++) {
                    $ring = [];
                    for ($j = $starts[$k]; $j < $starts[$k + 1]; $j++) {
                        $ring[] = implode(' ', $poly['v'][$j]) . ' e' . ($poly['e'][$j] ?? '?');
                    }
                    if ($ring !== []) {
                        $min = array_keys($ring, min($ring))[0];
                        $ring = array_merge(array_slice($ring, $min), array_slice($ring, 0, $min));
                    }
                    $contours[] = '[' . implode(' | ', $ring) . ']';
                }
                $canon[] = $poly['head'] . ' ' . implode(' ', $contours);
                $poly = null;
            };
            foreach ($lines as $c) {
                $what = $c[1] ?? '';
                if ($what === 'polygon name / n vertex values' || $what === 'polyline name / n vertices') {
                    $flush();
                    $poly = ['head' => $c[2] . ' ' . $c[3], 'v' => [], 'c' => [0], 'e' => []];
                } elseif ($poly !== null && $what === 'v') {
                    $poly['v'][] = array_slice($c, 2);
                } elseif ($poly !== null && $what === 'c') {
                    $poly['c'] = $poly['c'] === [0] && $c[2] === '0' ? [0] : [...$poly['c'], $c[2]];
                } elseif ($poly !== null && $what === 'e') {
                    $poly['e'][] = $c[2];
                } elseif ($poly !== null && in_array($what, ['n contour ends', 'n edge infos', 'polyline n edge infos'], true)) {
                    $poly['head'] .= " $what=" . $c[2];
                } else {
                    $flush();
                    $canon[] = implode("\t", array_slice($c, 1));
                }
            }
            $flush();
            $out[$id] = $canon;
        }

        return $out;
    }

    /** Numbers (also with decimal comma) rounded to 6 decimals, texts unchanged. */
    private static function value(string $v): string
    {
        $n = str_replace(',', '.', $v);
        if (is_numeric($n)) {
            $r = round((float) $n, 6);
            return rtrim(rtrim(sprintf('%.6f', $r == 0 ? 0.0 : $r), '0'), '.');
        }

        return $v;
    }
}

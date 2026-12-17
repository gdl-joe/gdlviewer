<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * The drawn 2D symbol of a library part (Archicad's "2D Symbol" window): what FRAGMENT2 inserts, and what
 * Archicad shows when the part has no 2D script (Handbook 2.13). Source: the <Drawing> section of the
 * library-part XML (libpart2xml, 05_library_xml) or binaries/fragment2.xml of an HSF folder (<Fragment2>);
 * stored next to the scripts as 2D-Symbol.xml.
 *
 * Elements: Hatch (contours, arcs as ArcAngle on a vertex), Line, Arc (circle, arc, ellipse), Hotspot, RichText.
 * Order: "DrawQueue" sorts by DrawIndex (stable), "Natural" keeps the order of the file — ASSUMPTION.
 * Arc "Reflected" = drawn clockwise from BegAng to EndAng — ASSUMPTION (a label object: the arc closes the
 * label outline only this way).
 */
final class Symbol2D
{
    public const string FILE = '2D-Symbol.xml';

    /** @var array<string, list<array<string, mixed>>> parsed files (per request) */
    private static array $cache = [];

    /**
     * The drawing of a library-part XML or of an HSF fragment2.xml as a stand-alone document; null if there is none
     * or it holds no element.
     */
    public static function extract(string $text): ?string
    {
        if (preg_match('#<(Drawing|Fragment2)\b[^>]*>.*?</\1>#s', $text, $m) !== 1) {
            return null;
        }
        if (preg_match('#<(Hatch|Line|PolyLine|Arc|Hotspot|RichText|Text|Spline)>#', $m[0]) !== 1) {
            return null;
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $m[0] . "\n";
    }

    /**
     * Elements of a stored drawing (Symbol2D::FILE) or of a library-part XML, in drawing order.
     *
     * @return list<array<string, mixed>> type line|arc|hatch|hotspot|text, layer (fragment 1–16) and the geometry
     */
    public static function load(string $file): array
    {
        if (isset(self::$cache[$file])) {
            return self::$cache[$file];
        }
        $xml = is_file($file) ? simplexml_load_file($file, options: LIBXML_NOCDATA | LIBXML_NONET) : false;
        // a whole library-part XML (live preview: 05_library_xml next to 02_source): its <Drawing> section
        if ($xml !== false && $xml->getName() === 'Symbol') {
            $xml = isset($xml->Drawing) ? $xml->Drawing : false;
        }
        if ($xml === false) {
            return self::$cache[$file] = [];
        }
        $items = [];
        $n = 0;
        foreach ($xml->children() as $el) {
            $item = self::element($el);
            if ($item !== null) {
                $item['layer'] = (int) ($el->Layer ?? 1);
                $item['order'] = [(int) ($el->DrawIndex ?? 0), $n++];
                $items[] = $item;
            }
        }
        if ((string) ($xml['Ordering'] ?? 'DrawQueue') !== 'Natural') {
            usort($items, fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        }

        return self::$cache[$file] = $items;
    }

    /** @return array<string, mixed>|null */
    private static function element(\SimpleXMLElement $el): ?array
    {
        $f = fn (string $k): float => (float) ($el->{$k} ?? 0);
        $pen = (int) ($el->Pen ?? 1);
        switch ($el->getName()) {
            case 'Line':
                return ['type' => 'line', 'pen' => $pen, 'lineType' => (int) ($el->Pattern ?? 1),
                    'a' => [$f('BegX'), $f('BegY')], 'b' => [$f('EndX'), $f('EndY')]];
            case 'Arc':
                $whole = strtolower((string) $el->Whole) === 'true';
                $begin = rad2deg($f('BegAng'));
                $end = rad2deg($f('EndAng'));
                if (strtolower((string) $el->Reflected) === 'true') {
                    [$begin, $end] = [$end, $begin];
                }

                return ['type' => 'arc', 'pen' => $pen, 'lineType' => (int) ($el->Pattern ?? 1), 'centre' => [$f('origX'), $f('origY')],
                    'radius' => $f('Radius'), 'whole' => $whole, 'from' => $whole ? 0.0 : $begin, 'to' => $whole ? 360.0 : $end,
                    // ellipse: Ratio = minor / major axis, Ang = direction of the major axis
                    'ratio' => strtolower((string) $el->Elliptic) === 'true' ? ($f('Ratio') ?: 1.0) : 1.0, 'angle' => rad2deg($f('Ang'))];
            case 'Hatch':
                $contours = [];
                foreach ($el->Polygons->Contour ?? [] as $c) {
                    $pts = [];
                    foreach ($c->V as $v) {
                        $pts[] = [(float) $v->X, (float) $v->Y, isset($v->ArcAngle) ? (float) $v->ArcAngle : 0.0];
                    }
                    if (count($pts) >= 3) {
                        $contours[] = self::flatten($pts);
                    }
                }

                return $contours === [] ? null : ['type' => 'hatch', 'contours' => $contours,
                    'fill' => (int) ($el->FillPat ?? 0), 'fillPen' => (int) ($el->FillPen ?? 1), 'backgroundPen' => (int) ($el->FillBkgPen ?? 0),
                    'pen' => (int) ($el->ContPen ?? 1), 'lineType' => (int) ($el->ContLType ?? 1), 'outline' => strtolower((string) $el->ContVis) !== 'false'];
            case 'Hotspot':
                return ['type' => 'hotspot', 'at' => [$f('CoordX'), $f('CoordY')]];
            case 'RichText':
            case 'Text':
                $lines = [];
                foreach ($el->xpath('.//L') ?: [] as $l) {
                    $lines[] = trim((string) $l, '"');
                }
                $style = $el->xpath('.//TStyle')[0] ?? null;

                return $lines === [] ? null : ['type' => 'text', 'at' => [$f('LocX'), $f('LocY')], 'angle' => rad2deg($f('Ang')),
                    'text' => implode(' ', $lines), 'size' => (float) ($style?->Size ?? 2.5), 'pen' => (int) ($style?->PenInd ?? 1),
                    'anchor' => (int) ($el->Anchor ?? 1), 'font' => (string) ($el->xpath('.//FontName')[0] ?? 'Arial')];
        }

        return null; // pictures, splines …: not drawn
    }

    /**
     * Contour points with ArcAngle (central angle in radians of the arc from this vertex to the next, sign =
     * direction) as a polygon of straight edges; the contour closes from the last vertex back to the first.
     *
     * @param list<array{0: float, 1: float, 2: float}> $pts
     * @return list<array{0: float, 1: float}>
     */
    private static function flatten(array $pts): array
    {
        $out = [];
        $count = count($pts);
        for ($i = 0; $i < $count; $i++) {
            [$x0, $y0, $angle] = $pts[$i];
            [$x1, $y1] = $pts[($i + 1) % $count];
            $out[] = [$x0, $y0];
            if (abs($angle) < 1e-9) {
                continue;
            }
            // centre of the arc: on the perpendicular bisector of the chord, chord / (2 tan(angle / 2)) away
            $mx = ($x0 + $x1) / 2;
            $my = ($y0 + $y1) / 2;
            $dx = $x1 - $x0;
            $dy = $y1 - $y0;
            $h = sqrt($dx * $dx + $dy * $dy) / 2 / tan($angle / 2);
            $cx = $mx - $dy / sqrt($dx * $dx + $dy * $dy) * $h;
            $cy = $my + $dx / sqrt($dx * $dx + $dy * $dy) * $h;
            $r = hypot($x0 - $cx, $y0 - $cy);
            $start = atan2($y0 - $cy, $x0 - $cx);
            $steps = max(2, (int) ceil(abs($angle) / (2 * M_PI) * 36));
            for ($s = 1; $s < $steps; $s++) {
                $t = $start + $angle * $s / $steps;
                $out[] = [$cx + $r * cos($t), $cy + $r * sin($t)];
            }
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace GdlWeb\Attributes;

use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Converts an Archicad attribute-manager XML export (AC 27) into the compact
 * attribute table used by the interpreter and the viewer.
 *
 * Colours are stored as 0…1 floats, transparency in percent (0…100).
 */
final class AttributeImporter
{
    /** XML section type names of the German Archicad export. */
    private const array SECTIONS = [
        'materials' => ['Oberflächen', 'Material'],
        'buildingMaterials' => ['Baustoffe', 'BuildingMaterial'],
        'pens' => ['Stifte', 'PenTable'],
        'fills' => ['Schraffuren', 'Fill'],
        'lineTypes' => ['Linien', 'LineType'],
        'profiles' => ['Profile', 'Profile'],
    ];

    /** @return array<string, mixed> */
    public static function fromXml(string $xml, string $activePenTable): array
    {
        $prev = libxml_use_internal_errors(true);
        $root = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$root instanceof SimpleXMLElement) {
            throw new InvalidArgumentException('Attribut-XML ist nicht lesbar');
        }

        $sections = [];
        foreach ($root->RegisteredAttributes->Attributes ?? [] as $a) {
            $sections[(string) $a['Type']] = $a;
        }
        $get = fn (string $key) => $sections[self::SECTIONS[$key][0]] ?? null;

        $table = [
            'source' => 'Archicad Attribut-Export',
            'materials' => [],
            'buildingMaterials' => [],
            'penTables' => [],
            'activePenTable' => $activePenTable,
            'fills' => [],
            'lineTypes' => [],
            'profiles' => [],
        ];

        foreach ($get('materials')?->Material ?? [] as $m) {
            $ia = $m->ImageAttributes;
            $names = $m->Name;
            $table['materials'][(int) $m['Idx']] = [
                'name' => (string) $m['Name'],
                'color' => self::rgb16($ia->SurfaceColor),
                'transparency' => (float) $ia->Transparency,
                'ambient' => (float) $ia->AmbientReflection,
                'diffuse' => (float) $ia->DiffuseReflection,
                'specular' => (float) $ia->SpecularReflection,
                'shine' => (float) $ia->Shine,
                'texture' => count($names) > 1 && trim((string) $names[1]) !== '' ? [
                    'name' => trim((string) $names[1]),
                    'size' => [(float) $m->XSize, (float) $m->YSize],
                    'rotation' => (float) $m->RotationAngle,
                ] : null,
            ];
        }

        foreach ($get('buildingMaterials')?->BuildingMaterial ?? [] as $b) {
            $table['buildingMaterials'][(int) $b['Idx']] = [
                'name' => (string) $b['Name'],
                'id' => (string) $b->ID,
                'cutFill' => (int) $b->CutFill,
                'cutFillPen' => (int) $b->CutFillPen,
                'cutFillBackgroundPen' => (int) $b->CutFillBackgroundPen,
                'surface' => (int) $b->CutMaterial,
                'priority' => (int) $b->ConnPriority,
            ];
        }

        foreach ($get('pens')?->PenTable ?? [] as $t) {
            $pens = [];
            foreach ($t->Pens->Pen ?? [] as $p) {
                $pens[(int) $p->Index] = ['color' => self::rgb16($p->RGBColor), 'width' => (float) $p->Width];
            }
            $table['penTables'][(string) $t['Name']] = $pens;
        }
        if (!isset($table['penTables'][$activePenTable])) {
            throw new InvalidArgumentException("Stiftsatz \"$activePenTable\" nicht im Export");
        }

        foreach ($get('fills')?->Fill ?? [] as $f) {
            $table['fills'][(int) $f['Idx']] = [
                'name' => (string) $f['Name'],
                'type' => (string) $f->FillType,
                // 8×8 bitmap that Archicad uses for the small fill swatches in dialogs
                'pattern' => strtoupper(trim((string) $f->Pattern)),
            ];
        }
        foreach ($get('lineTypes')?->LineType ?? [] as $l) {
            $table['lineTypes'][(int) $l['Idx']] = [
                'name' => (string) $l['Name'],
                'kind' => (string) $l->LineType,
                'period' => (float) $l->LinePeriod,
                'height' => (float) $l->LineHeight,
                'items' => self::lineItems($l),
            ];
        }
        foreach ($get('profiles')?->Profile ?? [] as $p) {
            $table['profiles'][(int) $p['Idx']] = ['name' => (string) $p['Name'], 'components' => self::profileComponents($p)];
        }

        return $table;
    }

    /**
     * Profile components (hatches of the first ProfileVectorImage — the export holds two, mostly the same shape in
     * another order; ASSUMPTION: the first is the default geometry). Contours: [x, y, arc] per node, arc = angle (rad,
     * counter-clockwise positive) of the edge to the next node; the closing node is not repeated. The Coords list is
     * 1-based (entry 0 is a placeholder), Ends holds the last node of every contour (0 first).
     * Component type (0 core, 1 finish, 2 other) is not in the export → 1 for all: Archicad 27 returns 1 for both
     * components of "Holz Handlauf" (run 8); other profiles not measured.
     *
     * @return list<array<string, mixed>>
     */
    private static function profileComponents(SimpleXMLElement $p): array
    {
        $out = [];
        foreach ($p->ProfileVectorImage[0]->VectorImageData->Objects->hatchObjectsTable->hatchObjectsEntry ?? [] as $h) {
            $coords = [];
            foreach ($h->Coords->Vertex ?? [] as $v) {
                $coords[] = [(float) $v->X, (float) $v->Y];
            }
            $arcs = [];
            foreach ($h->Arcs->Arc ?? [] as $a) {
                $arcs[(int) $a->begIndex] = (float) $a->arcAngle;
            }
            $ends = [];
            foreach ($h->Ends->EndIndex ?? [] as $e) {
                $ends[] = (int) $e;
            }
            $contours = [];
            for ($k = 1; $k < count($ends); $k++) {
                $ring = [];
                // the last node of a contour repeats its first one
                for ($i = $ends[$k - 1] + 1; $i < $ends[$k]; $i++) {
                    if (isset($coords[$i])) {
                        $ring[] = [round($coords[$i][0], 9), round($coords[$i][1], 9), $arcs[$i] ?? 0.0];
                    }
                }
                if (count($ring) >= 3) {
                    $contours[] = $ring;
                }
            }
            if ($contours === []) {
                continue;
            }
            $pens = [];
            foreach ($h->ExtendedPen ?? [] as $pen) {
                $pens[] = (int) $pen->PenAtttributeIndex;
            }
            $out[] = [
                'type' => 1,
                'bmat' => (int) $h->BuildMatIdx,
                'surface' => (int) $h->SurfaceIndex,
                'fill' => (int) $h->FillIdx,
                'fillPen' => $pens[0] ?? 1,
                'pen' => $pens[1] ?? $pens[0] ?? 1,
                'showOutline' => strtolower((string) $h->ContourVisible) === 'true' ? 1 : 0,
                'lineType' => (int) $h->ContourLineType,
                'contours' => $contours,
            ];
        }

        return $out;
    }

    /**
     * Line type items in paper millimetres along the period:
     * dash [b, l] · dot [x, y] · seg [x1, y1, x2, y2] · arc [x, y, r, a0, a1] (rad) · circle [x, y, r] · sep [x]
     *
     * @return list<array<string, mixed>>
     */
    private static function lineItems(SimpleXMLElement $l): array
    {
        $out = [];
        foreach ($l->LineItemsData->LineItem ?? [] as $it) {
            $kids = [];
            foreach ($it->children() as $c) {
                $kids[] = $c;
            }
            $xy = fn (SimpleXMLElement $c): array => [(float) $c->X, (float) $c->Y];
            switch ((string) $it->ItemType) {
                case 'CenterLineItemType':
                    // one item holds every dash of the period as Begin/Length pairs (Strichzweipunktlinie: 0/4, 4.5/0.25,
                    // 5.25/0.25; Achse: 0/2, 3/0 — length 0 is a dot); only the first was read before 2026-10-10
                    $b = null;
                    foreach ($kids as $c) {
                        if ($c->getName() === 'CenterLineBegin') {
                            $b = (float) $c;
                        } elseif ($c->getName() === 'CenterLineLength' && $b !== null) {
                            $out[] = ['t' => 'dash', 'b' => $b, 'l' => (float) $c];
                            $b = null;
                        }
                    }
                    break;
                case 'CenterDotItemType':
                    foreach ($it->CenterDotItem as $d) {
                        $out[] = ['t' => 'dot', 'x' => (float) $d, 'y' => 0.0];
                    }
                    break;
                case 'DotItemType':
                    foreach ($it->DotItemPosition as $d) {
                        [$x, $y] = $xy($d);
                        $out[] = ['t' => 'dot', 'x' => $x, 'y' => $y];
                    }
                    break;
                case 'LineItemType':
                    $p = null;
                    foreach ($kids as $c) {
                        if ($c->getName() === 'LineItemPosition') {
                            $p = $xy($c);
                        } elseif ($c->getName() === 'LineItemEndCoord' && $p !== null) {
                            [$x, $y] = $xy($c);
                            $out[] = ['t' => 'seg', 'p' => [$p[0], $p[1], $x, $y]];
                        }
                    }
                    break;
                case 'ParallelItemType':
                    $p = null;
                    foreach ($kids as $c) {
                        if ($c->getName() === 'ParallelItemPosition') {
                            $p = $xy($c);
                        } elseif ($c->getName() === 'ParallelItemLength' && $p !== null) {
                            $out[] = ['t' => 'seg', 'p' => [$p[0], $p[1], $p[0] + (float) $c, $p[1]]];
                        }
                    }
                    break;
                case 'ArcItemType':
                    $cur = [];
                    foreach ($kids as $c) {
                        match ($c->getName()) {
                            'ArcItemPosition' => $cur = ['c' => $xy($c)],
                            'ArcItemRadius' => $cur['r'] = (float) $c,
                            'ArcItemBeginAngle' => $cur['a0'] = (float) $c,
                            'ArcItemEndAngle' => $cur['a1'] = (float) $c,
                            default => null,
                        };
                        if (isset($cur['c'], $cur['r'], $cur['a0'], $cur['a1'])) {
                            $out[] = ['t' => 'arc', 'p' => [$cur['c'][0], $cur['c'][1], $cur['r'], $cur['a0'], $cur['a1']]];
                            $cur = [];
                        }
                    }
                    break;
                case 'CircItemType':
                    $c0 = null;
                    foreach ($kids as $c) {
                        if ($c->getName() === 'CircleItemPosition') {
                            $c0 = $xy($c);
                        } elseif ($c->getName() === 'CircleItemRadius' && $c0 !== null) {
                            $out[] = ['t' => 'circle', 'p' => [$c0[0], $c0[1], (float) $c]];
                        }
                    }
                    break;
                case 'SeparatorItemType':
                    foreach ($it->SeparatorItem as $s) {
                        $out[] = ['t' => 'sep', 'x' => (float) $s];
                    }
                    break;
            }
        }

        return $out;
    }

    /** Archicad stores 16-bit channels (0…65535). */
    private static function rgb16(?SimpleXMLElement $c): array
    {
        if ($c === null) {
            return [0.0, 0.0, 0.0];
        }

        return [
            round((int) $c->Red / 65535, 4),
            round((int) $c->Green / 65535, 4),
            round((int) $c->Blue / 65535, 4),
        ];
    }
}

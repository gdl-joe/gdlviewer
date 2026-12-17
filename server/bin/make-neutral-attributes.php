<?php

declare(strict_types=1);

/**
 * Writes resources/attributes-neutral.json: the attribute table the viewer uses when no table of your own lies in
 * storage/attributes. Everything is calculated from the index number here; nothing comes from Archicad or from a
 * template of it. Objects get distinct colours, pens, fills and line types, but not the ones they have in Archicad.
 * The only names taken over are the building materials of resources/wall-presets.json (the viewer's own wall types).
 *
 * Usage: php bin/make-neutral-attributes.php
 */

const COUNT = 255;
const LINE_TYPES = 64;

/** HSL (hue in degrees, saturation and lightness 0 … 1) to RGB 0 … 1. */
function rgb(float $h, float $s, float $l): array
{
    $c = (1 - abs(2 * $l - 1)) * $s;
    $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
    $m = $l - $c / 2;
    [$r, $g, $b] = match ((int) floor($h / 60) % 6) {
        0 => [$c, $x, 0.0],
        1 => [$x, $c, 0.0],
        2 => [0.0, $c, $x],
        3 => [0.0, $x, $c],
        4 => [$x, 0.0, $c],
        default => [$c, 0.0, $x],
    };

    return [round($r + $m, 4), round($g + $m, 4), round($b + $m, 4)];
}

/** Golden angle: neighbouring index numbers get clearly different hues. */
function hue(int $i): float
{
    return fmod($i * 137.508, 360.0);
}

function material(string $name, array $color, float $transparency = 0.0, float $specular = 0.0, float $shine = 0.0, float $diffuse = 70.0): array
{
    return ['name' => $name, 'color' => $color, 'transparency' => $transparency, 'ambient' => 70.0, 'diffuse' => $diffuse,
        'specular' => $specular, 'shine' => $shine, 'texture' => null];
}

// ---- surfaces: a few general ones with plain names, the others by number in muted colours
$materials = [
    1 => material('Weiß', [0.92, 0.92, 0.9]),
    2 => material('Grau', [0.6, 0.6, 0.6]),
    3 => material('Schwarz', [0.1, 0.1, 0.11]),
    4 => material('Glas', [0.72, 0.84, 0.86], 75.0, 80.0, 6000.0, 30.0),
    5 => material('Metall', [0.7, 0.71, 0.73], 0.0, 90.0, 6000.0, 30.0),
    6 => material('Holz', [0.65, 0.47, 0.3]),
    7 => material('Beton', [0.67, 0.67, 0.64]),
    8 => material('Ziegel', [0.65, 0.33, 0.25]),
    9 => material('Putz', [0.86, 0.84, 0.79]),
    10 => material('Wasser', [0.32, 0.55, 0.68], 50.0, 80.0, 6000.0, 40.0),
];
for ($i = count($materials) + 1; $i <= COUNT; $i++) {
    $materials[$i] = material("Material $i", rgb(hue($i), 0.3 + 0.12 * ($i % 3), 0.45 + 0.07 * ($i % 4)));
}

// ---- pens: 1 … 20 black to dark grey, then dark colours that stay readable on white
$widths = [0.13, 0.18, 0.25, 0.35, 0.5];
$pens = [];
for ($i = 1; $i <= COUNT; $i++) {
    $grey = round((($i - 1) % 5) * 0.1, 4);
    $pens[$i] = ['color' => $i <= 20 ? [$grey, $grey, $grey] : rgb(hue($i), 0.6, 0.36), 'width' => $widths[($i - 1) % 5]];
}

// ---- fills: 8 × 8 bitmaps (one hex pair per row) from simple rules
$bitmap = function (callable $on): string {
    $hex = '';
    for ($y = 0; $y < 8; $y++) {
        $byte = 0;
        for ($x = 0; $x < 8; $x++) {
            $byte = ($byte << 1) | ($on($x, $y) ? 1 : 0);
        }
        $hex .= sprintf('%02X', $byte);
    }

    return $hex;
};
$patterns = [
    fn (int $x, int $y) => ($x + $y) % 8 === 0,
    fn (int $x, int $y) => ($x - $y + 8) % 8 === 0,
    fn (int $x, int $y) => ($x + $y) % 4 === 0,
    fn (int $x, int $y) => $y % 4 === 0,
    fn (int $x, int $y) => $x % 4 === 0,
    fn (int $x, int $y) => $x % 4 === 0 || $y % 4 === 0,
    fn (int $x, int $y) => ($x + $y) % 8 === 0 || ($x - $y + 8) % 8 === 0,
    fn (int $x, int $y) => $x % 4 === 0 && $y % 4 === 0,
    fn (int $x, int $y) => $y % 4 === 0 || ($x % 8 === ($y < 4 ? 0 : 4)),
];
$fills = [
    1 => ['name' => 'Voll', 'type' => 'SolidFill', 'pattern' => 'FFFFFFFFFFFFFFFF'],
    2 => ['name' => 'Leer', 'type' => 'EmptyFill', 'pattern' => '0000000000000000'],
];
for ($i = 3; $i <= COUNT; $i++) {
    $fills[$i] = ['name' => "Schraffur $i", 'type' => 'VectorFill', 'pattern' => $bitmap($patterns[$i % count($patterns)])];
}

// ---- line types: solid, then dashes that lengthen and shorten with the number
$lineTypes = [1 => ['name' => 'Durchgehend', 'kind' => 'SolidLine', 'period' => 0.0, 'height' => 0.0, 'items' => []]];
for ($i = 2; $i <= LINE_TYPES; $i++) {
    $dash = 1.0 + ($i % 6) * 0.75;
    $gap = 0.5 + ($i % 3) * 0.5;
    $items = [['t' => 'dash', 'b' => 0.0, 'l' => $dash]];
    if ($i % 4 === 0) {
        $items[] = ['t' => 'dash', 'b' => $dash + $gap, 'l' => 0.25];
    }
    $period = $dash + $gap + ($i % 4 === 0 ? 0.25 + $gap : 0.0);
    $lineTypes[$i] = ['name' => "Linie $i", 'kind' => 'DashedLine', 'period' => $period, 'height' => 0.0, 'items' => $items];
}

// ---- building materials: the viewer's wall types find theirs by name
$presets = json_decode((string) file_get_contents(__DIR__ . '/../resources/wall-presets.json'), true);
$names = [];
foreach ($presets['presets'] as $preset) {
    foreach ($preset['layers'] as $layer) {
        $names[$layer['bm']] = true;
    }
}
$names = array_keys($names);
sort($names);
$buildingMaterials = [];
foreach ($names as $k => $name) {
    $i = $k + 1;
    $buildingMaterials[$i] = ['name' => $name, 'id' => sprintf('neutral-%03d', $i), 'cutFill' => 3 + $k, 'cutFillPen' => 1,
        'cutFillBackgroundPen' => 0, 'surface' => 11 + $k, 'priority' => $i];
}

$table = [
    'source' => 'calculated by bin/make-neutral-attributes.php, no Archicad data',
    'materials' => $materials,
    'buildingMaterials' => $buildingMaterials,
    'penTables' => ['Neutral' => $pens],
    'activePenTable' => 'Neutral',
    'fills' => $fills,
    'lineTypes' => $lineTypes,
    'profiles' => (object) [],
];
$file = __DIR__ . '/../resources/attributes-neutral.json';
file_put_contents($file, json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
printf("%s: %d Oberflächen, %d Baustoffe, %d Stifte, %d Schraffuren, %d Linientypen\n", basename($file), count($materials),
    count($buildingMaterials), count($pens), count($fills), count($lineTypes));

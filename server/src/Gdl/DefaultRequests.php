<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Minimal REQUEST answers without Archicad. Unknown requests return null
 * (→ warning + 0). Attribute-based requests (materials, profiles …) follow in Etappe 4.
 */
final class DefaultRequests implements RequestHandler
{
    /** @var array<string, string>|null unit/dimension formats (resources/units.json) */
    private static ?array $units = null;

    /** @var array<string, mixed>|null stories and reference levels (resources/project.json) */
    private static ?array $project = null;

    public function request(string $name, array $inputs, int $outputCount): ?array
    {
        // "LINEAR_DIMENSION", "CALC_LENGTH_UNIT" …: format strings for STR (selfGDL REQUEST pages);
        // the answer depends on the project settings in Archicad → configurable
        self::$units ??= json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/resources/units.json'), true) ?: [];
        if (isset(self::$units[$name]) && is_string(self::$units[$name]) && !str_starts_with($name, '_')) {
            return [1.0, [self::$units[$name]]];
        }

        // stories and reference levels of the (imagined) project: resources/project.json
        self::$project ??= json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/resources/project.json'), true) ?: [];
        $stories = self::$project['stories'] ?? [];
        $home = (int) (self::$project['homeStory'] ?? 0);
        $story = fn (int $i) => array_values(array_filter($stories, fn ($s) => (int) $s['index'] === $i))[0] ?? null;
        switch ($name) {
            case 'HOME_STORY':
            case 'STORY':
                // index and name of the story the object is placed on (shown on)
                $s = $story($home);
                return $s === null ? null : [2.0, [(float) $home, (string) $s['name']]];
            case 'STORY_INFO':
                // one story (numeric input) or all stories (string input): count, then index, name, elevation, height …
                $list = is_string($inputs[0] ?? '') ? $stories : array_filter([$story((int) $inputs[0])]);
                $out = [(float) count($list)];
                foreach ($list as $s) {
                    array_push($out, (float) $s['index'], (string) $s['name'], (float) $s['elevation'], (float) $s['height']);
                }
                return [(float) (4 * count($list)), $out];
            case 'ZONE_CATEGORY':
                // name and code of the zone category (zone stamps); the viewer has no zone → project.json
                $z = self::$project['zone'] ?? [];
                return [2.0, [(string) ($z['categoryName'] ?? ''), (string) ($z['categoryCode'] ?? '')]];
            case 'REFERENCE_LEVEL_DATA':
                $out = [];
                foreach (self::$project['referenceLevels'] ?? [] as $r) {
                    array_push($out, (string) $r['name'], (float) $r['height']);
                }
                return [(float) count(self::$project['referenceLevels'] ?? []), $out];
        }

        return match ($name) {
            // ASSUMPTION: exact program name string not measured yet (Etappe 4)
            'NAME_OF_PROGRAM' => [1.0, ['ARCHICAD']],
            // measured with the AC 27 compiler (-checkall, 2026-10-19): 2.701; selfGDL lists 2.500 for AC 25
            'GDL_VERSION' => [1.0, [2.701]],
            // selfGDL: 1 = Archicad (measured 1 in AC 27) — the viewer answers like Archicad, objects behave alike
            'PROGRAM' => [1.0, [1.0]],
            // the viewer's floor plan is never rotated (AC 27 compiler: 1, 0)
            'VIEW_ROTANGLE' => [1.0, [0.0]],
            // no zone around the object, no associated element (selfGDL: 0 when none is found; AC 27 compiler: 0)
            'ZONE_RELATIONS', 'ASSOCLP_PARVALUE', 'ASSOCLP_PARVALUE_WITH_DESCRIPTION' => [0.0, []],
            // fonts of the browser: the viewer draws texts in the object's font, Arial as fallback
            'FONTNAMES_LIST' => [(float) count(self::FONTS), self::FONTS],
            // selfGDL DATETIME: system clock in the format of the DateTime add-on (OPEN "DateTime");
            // ASSUMPTION: return value 1 (the compiler has no add-on: -1), not measured in Archicad
            'DATETIME' => [1.0, [self::dateTime((string) ($inputs[0] ?? '%c'))]],
            default => null,
        };
    }

    /** Fonts on every Mac and Windows computer (FONTNAMES_LIST). */
    private const array FONTS = ['Arial', 'Arial Narrow', 'Courier New', 'Georgia', 'Helvetica', 'Tahoma', 'Times New Roman',
        'Trebuchet MS', 'Verdana'];

    /** Format codes of the DateTime add-on (selfGDL OPEN "DateTime"), German system settings. */
    private static function dateTime(string $format, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
        $days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
        $months = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        $day = $days[(int) $now->format('w')];
        $month = $months[(int) $now->format('n') - 1];
        $map = [
            '%x' => $now->format('d.m.Y'), '%X' => $now->format('H:i:s'), '%c' => $now->format('d.m.Y H:i:s'),
            '%A' => $day, '%a' => mb_substr($day, 0, 2), '%B' => $month, '%b' => mb_substr($month, 0, 3),
            '%d' => $now->format('d'), '%m' => $now->format('m'), '%Y' => $now->format('Y'), '%y' => $now->format('y'),
            '%H' => $now->format('H'), '%I' => $now->format('h'), '%M' => $now->format('i'), '%P' => '',
            '%S' => $now->format('s'), '%j' => sprintf('%03d', (int) $now->format('z') + 1),
            '%U' => sprintf('%02d', (int) floor(((int) $now->format('z') + 7 - (int) $now->format('w')) / 7)),
            '%W' => sprintf('%02d', (int) floor(((int) $now->format('z') + 7 - ((int) $now->format('w') + 6) % 7) / 7)),
            '%%' => '%',
        ];

        return strtr($format, $map);
    }
}

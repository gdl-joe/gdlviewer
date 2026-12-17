<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Ui;

use GdlWeb\Gdl\PictureRef;
use GdlWeb\Gdl\RunResult;
use GdlWeb\Gdl\Values;

/**
 * Builds the settings dialog model from the recorded UI_* elements of an Interface-script run
 * (selfGDL interface_script pages). Coordinates are Archicad pixels.
 *
 * Elements before the first UI_PAGE belong to every page (page 0).
 */
final class DialogBuilder
{
    /** Variants {n} that are implemented (the {2} forms take a parameter reference as name). */
    private const array VARIANTS = [
        'UI_INFIELD' => [2, 3, 4], 'UI_CUSTOM_POPUP_INFIELD' => [2], 'UI_LISTITEM' => [2], 'UI_RADIOBUTTON' => [2],
        'UI_PICT_RADIOBUTTON' => [2], 'UI_TEXTSTYLE_INFIELD' => [2], 'UI_COLORPICKER' => [2], 'UI_SLIDER' => [2],
        'UI_CUSTOM_POPUP_LISTITEM' => [2], 'UI_PICT_PUSHCHECKBUTTON' => [2],
    ];

    /** @return array<string, mixed> */
    public static function fromResult(RunResult $result): array
    {
        // UI_DIALOG without size: 480 × 266 (measured in Archicad 27; a door library draws up to x = 481)
        $dialog = ['title' => '', 'width' => 480, 'height' => 266, 'currentPage' => 1, 'pages' => [], 'elements' => []];
        $page = 0;
        $style = ['size' => 0, 'face' => 0];
        $lists = [];      // fieldID → element index
        $listItems = [];

        $unsupported = [];
        $unsupportedAt = []; // command → first script line
        foreach ($result->elements as $e) {
            if (!str_starts_with($e['cmd'], 'UI_')) {
                continue; // drawing commands of the master script
            }
            $suffix = $e['suffix'] ?? null;
            if (!empty($e['unknown']) || ($suffix !== null && !in_array($suffix, self::VARIANTS[$e['cmd']] ?? [], true))) {
                $key = $e['cmd'] . ($suffix !== null ? '{' . $suffix . '}' : '');
                $unsupported[$key] = ($unsupported[$key] ?? 0) + 1;
                $unsupportedAt[$key] ??= ['script' => (string) ($e['script'] ?? ''), 'line' => (int) ($e['line'] ?? 0)];
                continue;
            }
            $a = $e['args'];
            $n = fn (int $i, float $d = 0.0): float => is_float($a[$i] ?? null) ? $a[$i] : $d;
            $s = fn (int $i): string => is_string($a[$i] ?? null) ? $a[$i] : (is_float($a[$i] ?? null) ? Values::outputNumber($a[$i]) : '');
            $base = ['page' => $page];
            $pic = fn (mixed $ref): mixed => PictureRef::qualify($ref, (string) ($e['script'] ?? ''));
            if (isset($e['tooltip']) && is_string($e['tooltip'])) {
                $base['tooltip'] = $e['tooltip'];
            }

            switch ($e['cmd']) {
                case 'UI_DIALOG':
                    $dialog['title'] = $s(0);
                    if (isset($a[1], $a[2])) {
                        $dialog['width'] = (int) $n(1, 480);
                        $dialog['height'] = (int) $n(2, 266);
                    }
                    break;
                case 'UI_CURRENT_PAGE':
                    $dialog['currentPage'] = (int) $n(0, 1);
                    if (isset($e['ref']) && $e['ref']['idx'] === []) {
                        $dialog['pageParam'] = (string) $e['ref']['name'];
                    }
                    break;
                case 'UI_PAGE':
                    $page = (int) $n(0, 1);
                    $dialog['pages'][$page] = [
                        'parent' => isset($a[1]) ? (int) $n(1, -1) : -1,
                        'title' => $s(2),
                        'image' => $pic($a[3] ?? ''),
                    ];
                    break;
                case 'UI_STYLE':
                    $style = ['size' => (int) $n(0), 'face' => (int) $n(1)];
                    break;
                case 'UI_OUTFIELD':
                    $dialog['elements'][] = $base + [
                        'type' => 'out', 'text' => $s(0),
                        'x' => $n(1), 'y' => $n(2), 'w' => $n(3), 'h' => $n(4),
                        'align' => (int) $n(5), 'style' => $style,
                    ];
                    break;
                case 'UI_INFIELD':
                    $dialog['elements'][] = $base + self::infield($e, $style);
                    break;
                case 'UI_TEXTSTYLE_INFIELD':
                    // name, faceCodeMask, x, y, buttonWidth, buttonHeight [, buttonOffsetX] (GDL Reference)
                    $dialog['elements'][] = $base + [
                        'type' => 'textstyle', 'param' => $e['ref'] ?? ['name' => $s(0), 'idx' => []], 'mask' => (int) $n(1),
                        'x' => $n(2), 'y' => $n(3), 'w' => $n(4), 'h' => $n(5), 'gap' => isset($a[6]) ? $n(6) : null,
                    ];
                    break;
                case 'UI_RADIOBUTTON':
                    $dialog['elements'][] = $base + [
                        'type' => 'radio', 'param' => $e['ref'] ?? ['name' => $s(0), 'idx' => []], 'value' => $a[1] ?? 0.0, 'text' => $s(2),
                        'x' => $n(3), 'y' => $n(4), 'w' => $n(5), 'h' => $n(6), 'style' => $style,
                    ];
                    break;
                case 'UI_PICT':
                    $dialog['elements'][] = $base + [
                        'type' => 'pict', 'picture' => $pic($a[0] ?? ''),
                        'x' => $n(1), 'y' => $n(2), 'w' => $n(3), 'h' => $n(4), 'mask' => (int) $n(5),
                    ];
                    break;
                case 'UI_SEPARATOR':
                    $dialog['elements'][] = $base + ['type' => 'sep', 'x1' => $n(0), 'y1' => $n(1), 'x2' => $n(2), 'y2' => $n(3)];
                    break;
                case 'UI_GROUPBOX':
                    $dialog['elements'][] = $base + ['type' => 'group', 'text' => $s(0), 'x' => $n(1), 'y' => $n(2), 'w' => $n(3), 'h' => $n(4)];
                    break;
                case 'UI_PICT_BUTTON':
                    // type, text (not shown), picture, x, y, w, h [, id [, url]]
                    $dialog['elements'][] = $base + [
                        'type' => 'button', 'kind' => $s(0), 'text' => '', 'picture' => $pic($a[2] ?? ''),
                        'x' => $n(3), 'y' => $n(4), 'w' => $n(5), 'h' => $n(6),
                        'id' => isset($a[7]) ? $n(7) : null,
                        'url' => $s(0) === 'UI_LINK' ? $s(8) : null,
                        'style' => $style,
                    ];
                    break;
                case 'UI_PICT_RADIOBUTTON':
                    // name, value, text (if no picture), picture, x, y, w, h
                    $dialog['elements'][] = $base + [
                        'type' => 'radio', 'param' => $e['ref'] ?? ['name' => $s(0), 'idx' => []], 'value' => $a[1] ?? 0.0, 'text' => $s(2),
                        'picture' => $pic($a[3] ?? ''), 'x' => $n(4), 'y' => $n(5), 'w' => $n(6), 'h' => $n(7), 'style' => $style,
                    ];
                    break;
                case 'UI_LISTFIELD':
                    // fieldID, x, y, w, h [, iconFlag [, description header [, value header]]]
                    $lists[(int) $n(0)] = count($dialog['elements']);
                    $dialog['elements'][] = $base + [
                        'type' => 'list', 'x' => $n(1), 'y' => $n(2), 'w' => $n(3), 'h' => $n(4),
                        'icons' => (int) $n(5) === 1, 'headers' => [$s(6), $s(7)], 'items' => [],
                    ];
                    break;
                case 'UI_LISTITEM':
                    // itemID, fieldID, parameter (name or reference with {2}) [, child [, picture [, description]]]
                    $listItems[] = [
                        'id' => (int) $n(0), 'field' => (int) $n(1),
                        'param' => $e['ref'] ?? ['name' => strtoupper($s(2)), 'idx' => []],
                        'child' => (int) $n(3) === 1, 'picture' => $pic($a[4] ?? ''), 'text' => $s(5),
                    ];
                    break;
                case 'UI_CUSTOM_POPUP_INFIELD':
                    $dialog['elements'][] = $base + self::customPopup($e);
                    break;
                case 'UI_CUSTOM_POPUP_LISTITEM':
                    // itemID, fieldID, name, childFlag, image, paramDesc, storeHiddenId, treeDepth, groupingMethod,
                    // selectedValDescription, values …: a list row whose value is chosen in a custom popup
                    $popup = self::customPopup(['args' => array_merge([$a[2] ?? ''], [0.0, 0.0, 0.0, 0.0], array_slice($a, 6))] + $e);
                    $listItems[] = [
                        'id' => (int) $n(0), 'field' => (int) $n(1), 'param' => $popup['param'],
                        'child' => (int) $n(3) === 1, 'picture' => $pic($a[4] ?? ''), 'text' => $s(5),
                        'popup' => ['grouping' => $popup['grouping'], 'shown' => $popup['shown'], 'options' => $popup['options']],
                    ];
                    break;
                case 'UI_COLORPICKER':
                    // red, green, blue parameter (names; {2}: references), x, y [, width [, height]] — 35 × 20 by
                    // default (selfGDL); writes the three values 0 … 1
                    $dialog['elements'][] = $base + [
                        'type' => 'color',
                        'params' => array_map(fn (int $k) => $e['refs'][$k] ?? ['name' => strtoupper($s($k)), 'idx' => []], [0, 1, 2]),
                        'x' => $n(3), 'y' => $n(4), 'w' => isset($a[5]) ? $n(5) : 35.0, 'h' => isset($a[6]) ? $n(6) : 20.0,
                    ];
                    break;
                case 'UI_SLIDER':
                    // name, x, y, width, height [, nSegments [, sliderStyle]]: horizontal if wider than high
                    $dialog['elements'][] = $base + [
                        'type' => 'slider', 'param' => $e['ref'] ?? ['name' => strtoupper($s(0)), 'idx' => []],
                        'x' => $n(1), 'y' => $n(2), 'w' => $n(3), 'h' => $n(4), 'segments' => (int) $n(5), 'style' => (int) $n(6),
                    ];
                    break;
                case 'UI_PICT_PUSHCHECKBUTTON':
                    // name (Boolean), text (without picture), picture, frameFlag, x, y, width, height: an on/off button
                    $dialog['elements'][] = $base + [
                        'type' => 'pushcheck', 'param' => $e['ref'] ?? ['name' => strtoupper($s(0)), 'idx' => []], 'text' => $s(1),
                        'picture' => $pic($a[2] ?? ''), 'frame' => (int) $n(3) === 1,
                        'x' => $n(4), 'y' => $n(5), 'w' => $n(6), 'h' => $n(7), 'style' => $style,
                    ];
                    break;
                default:
                    $unsupported[$e['cmd']] = ($unsupported[$e['cmd']] ?? 0) + 1;
                    $unsupportedAt[$e['cmd']] ??= ['script' => (string) ($e['script'] ?? ''), 'line' => (int) ($e['line'] ?? 0)];
                case 'UI_BUTTON':
                    $dialog['elements'][] = $base + [
                        'type' => 'button', 'kind' => $s(0), 'text' => $s(1),
                        'x' => $n(2), 'y' => $n(3), 'w' => $n(4), 'h' => $n(5),
                        'id' => isset($a[6]) ? $n(6) : null,
                        'url' => $s(0) === 'UI_LINK' ? $s(7) : null,
                        'style' => $style,
                    ];
                    break;
            }
        }
        // list items may come before or after their list (Reference UI_LISTFIELD); empty lists are not shown
        foreach ($listItems as $it) {
            if (isset($lists[$it['field']])) {
                $dialog['elements'][$lists[$it['field']]]['items'][] = $it;
            }
        }
        foreach ($lists as $i) {
            usort($dialog['elements'][$i]['items'], fn ($x, $y) => $x['id'] <=> $y['id']);
        }
        $dialog['elements'] = array_values(array_filter($dialog['elements'], fn ($el) => $el['type'] !== 'list' || $el['items'] !== []));
        $dialog = self::atLeastArea($dialog);
        $dialog['unsupported'] = $unsupported;
        $dialog['unsupportedAt'] = $unsupportedAt;
        if ($dialog['pages'] === []) {
            $dialog['pages'][1] = ['parent' => -1, 'title' => '', 'image' => ''];
        }

        return $dialog;
    }

    /**
     * Smallest area of the object settings in Archicad (measured by the owner in Archicad 30, 2026-12-17: 480 × 266).
     * A smaller UI_DIALOG size (444 × 296 of the AC 30 drawing stamp, 310 × 266 of old objects) shows at least this
     * big — Graphisoft's own drawing stamp places its text style buttons up to x = 455. A larger size stays.
     */
    private const int MIN_WIDTH = 480;
    private const int MIN_HEIGHT = 266;

    /**
     * @param array<string, mixed> $dialog
     * @return array<string, mixed>
     */
    private static function atLeastArea(array $dialog): array
    {
        $dialog['width'] = max((int) $dialog['width'], self::MIN_WIDTH);
        $dialog['height'] = max((int) $dialog['height'], self::MIN_HEIGHT);

        return $dialog;
    }

    /**
     * UI_CUSTOM_POPUP_INFIELD[{2}] name, x, y, w, h, storeHiddenId, treeDepth, groupingMethod,
     * selectedValDescription, values … (values may be whole arrays). selfGDL: storeHiddenId = 1 →
     * each entry is a hidden id (stored in the parameter) followed by treeDepth levels (groups …, value);
     * storeHiddenId = 0 → the shown value is stored. groupingMethod 2 joins groups of the same name.
     */
    private static function customPopup(array $e): array
    {
        $a = $e['args'];
        $num = fn (int $i): float => is_float($a[$i] ?? null) ? $a[$i] : 0.0;
        $hidden = (int) $num(5) === 1;
        $depth = max(0, min(3, (int) $num(6)));
        $values = [];
        $rest = array_slice($a, 9);
        array_walk_recursive($rest, function ($v) use (&$values) {
            $values[] = $v;
        });
        $levels = max(1, $depth);
        $size = $levels + ($hidden ? 1 : 0);
        $options = [];
        for ($i = 0; $i + $size - 1 < count($values); $i += $size) {
            $tuple = array_slice($values, $i, $size);
            $path = array_map(fn ($v) => is_string($v) ? $v : Values::outputNumber((float) $v), array_slice($tuple, $hidden ? 1 : 0));
            $options[] = ['value' => $hidden ? $tuple[0] : $tuple[count($tuple) - 1], 'path' => $path];
        }

        return [
            'type' => 'popup',
            'param' => $e['ref'] ?? ['name' => strtoupper((string) ($a[0] ?? '')), 'idx' => []],
            'x' => $num(1), 'y' => $num(2), 'w' => $num(3), 'h' => $num(4),
            'grouping' => (int) $num(7), 'shown' => is_string($a[8] ?? null) ? $a[8] : '',
            'options' => $options,
        ];
    }

    /**
     * UI_INFIELD "name", x, y, w, h [, method, picture, images, rows, cellX, cellY, imgX, imgY, expr1, text1, …]
     * UI_INFIELD{3} name, …, expr1, text1, value1, …   (items may also be given as whole arrays)
     */
    private static function infield(array $e, array $style): array
    {
        $a = $e['args'];
        $num = fn (int $i): float => is_float($a[$i] ?? null) ? $a[$i] : 0.0;
        $param = $e['ref'] ?? ['name' => strtoupper((string) ($a[0] ?? '')), 'idx' => []];
        $out = [
            'type' => 'in',
            'variant' => (int) ($e['suffix'] ?? 1),
            'param' => $param,
            'x' => $num(1), 'y' => $num(2), 'w' => $num(3), 'h' => $num(4),
            'style' => $style,
        ];
        if (count($a) > 5) {
            $out['method'] = (int) $num(5);
            $pic = fn (mixed $ref): mixed => PictureRef::qualify($ref, (string) ($e['script'] ?? ''));
            $out['picture'] = $pic($a[6] ?? '');
            $out['strip'] = [max(1, (int) $num(7)), max(1, (int) $num(8))]; // images in the picture, rows
            $out['cell'] = [$num(9), $num(10)];
            $out['image'] = [$num(11), $num(12)];
            // without a common picture the items name their own pictures (file or embedded index)
            $own = $out['picture'] === '' || $out['picture'] === null;
            $stride = ($e['suffix'] ?? 1) >= 3 ? 3 : 2;
            $rest = array_slice($a, 13);
            $items = [];
            if ($rest !== [] && is_array($rest[0])) {
                // whole arrays: pictures, texts[, values]
                $pics = array_values($rest[0]);
                $texts = array_values(is_array($rest[1] ?? null) ? $rest[1] : []);
                $vals = array_values(is_array($rest[2] ?? null) ? $rest[2] : []);
                foreach ($pics as $i => $p) {
                    $items[] = ['picture' => $own ? $pic($p) : $p, 'text' => (string) ($texts[$i] ?? ''), 'value' => $vals[$i] ?? null];
                }
            } else {
                for ($i = 0; $i + $stride - 1 < count($rest); $i += $stride) {
                    if ($rest[$i] === 'CUSTOM') {
                        continue;
                    }
                    // item picture = cell number in the infield's picture strip, or its own picture
                    $items[] = ['picture' => $own ? $pic($rest[$i]) : $rest[$i], 'text' => (string) $rest[$i + 1], 'value' => $stride === 3 ? $rest[$i + 2] : null];
                }
            }
            $out['items'] = $items;
        }

        return $out;
    }
}

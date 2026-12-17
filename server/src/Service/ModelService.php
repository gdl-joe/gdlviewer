<?php

declare(strict_types=1);

namespace GdlWeb\Service;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Matrix;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\Ui\DialogBuilder;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Storage\ObjectStore;

/**
 * One call for the viewer: parameter script (dialog model) + 3D script with the
 * corrected values → scene. No GDL source, no line numbers of protected scripts.
 */
final class ModelService
{
    /**
     * Door subtype in the ancestry (after the common window/door GUID F6AE9687…) — read from the
     * imported door objects, not from a documentation; windows carry 4ABD0A6E….
     */
    public const string DOOR_GUID = '11E85B84-8DD1-491B-A2FE-337454A91545';

    /** @param bool $detailedErrors line numbers and warnings — only for the local live preview of own sources */
    public function __construct(private readonly ObjectStore $store, private readonly Engine $engine = new Engine(), private readonly bool $detailedErrors = false)
    {
    }

    /** CALL resolves in the object's library (see ObjectStore::macros()). */
    private function useLibraryOf(string $id): void
    {
        $this->engine->useMacros($this->store->macros($id));
        $this->engine->objectName = (string) ($this->store->meta($id)['gsm'] ?? $this->store->meta($id)['name'] ?? '');
        $this->engine->ancestry = array_values(array_map('strval', $this->store->meta($id)['ancestry'] ?? []));
        $this->engine->texts = $this->store->texts($id)['script'];
    }

    /**
     * Door or window: a piece of the (imagined) wall around it, as Archicad shows it placed in a wall.
     * The wall comes from resources/opening-wall.gdl in the opening's system (context: skins, building
     * materials, WIDO_SILL). The hole: the object's WALLHOLE / WALLNICHE bodies — they replace the
     * automatic opening (Reference WALLHOLE; for WALLNICHE as the Graphisoft macro WallholeCut uses it),
     * else the nominal rectangle A × B plus ac_*_oversize, endless across the wall. The hole cuts only
     * the wall; in the reveal each skin shows its own surface. Wall bodies carry "wall" (switchable in the viewer).
     *
     * @param array<string, mixed> $scene
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function openingWall(array $scene, ParameterSet $params, array $current, array $wallSystem, array $origin): array
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/opening-wall.gdl');
        // the wall in its own system: it does not turn with a mirrored or rotated opening
        $wallRun = $this->engine->run('', $src, '3d', $params, $current, origin: $wallSystem);
        if ($wallRun->error !== null) {
            return $scene; // no wall rather than a broken scene
        }
        $wall = Scene3D::fromResult($wallRun, $this->engine->attributes);
        $bodies = $wall['bodies'];
        if ($bodies === []) {
            return $scene;
        }
        $holes = $scene['wallCuts'] ?? [];
        if ($holes === []) {
            $num = fn (string $name): float => is_numeric($current[$name] ?? null) ? (float) $current[$name] : 0.0;
            $x0 = -$num('A') / 2 - $num('ac_left_oversize');
            $x1 = $num('A') / 2 + $num('ac_right_oversize');
            $y0 = -$num('ac_lower_oversize');
            $y1 = $num('B') + $num('ac_upper_oversize');
            $holes[] = ['t' => 'loft', 'kind' => 'prism', 'contours' => [[[$x0, $y0], [$x1, $y0], [$x1, $y1], [$x0, $y1]]],
                'dir' => [0.0, 0.0, 1.0], 's0' => null, 's1' => null, 'm' => $origin];
        }
        // the reveal shows each skin's own surface: cut faces take the material of the body they cut ('*')
        $first = count($scene['cuts']);
        foreach ($holes as $h) {
            $scene['cuts'][] = ['mat' => '*'] + $h;
        }
        foreach ($bodies as $body) {
            unset($body['src']); // the viewer's own wall script, not the object's
            // a hole end exactly in a face of this skin (WALLNICHE at the outer face with reveal depth 0) leaves a
            // film there in the browser's boolean cut: for this skin the end reaches a little beyond its face
            $refs = [];
            foreach ($holes as $i => $h) {
                $clear = self::clearOfFaces($h, $body);
                if ($clear === null) {
                    $refs[] = $first + $i;
                } else {
                    $refs[] = count($scene['cuts']);
                    $scene['cuts'][] = ['mat' => '*'] + $clear;
                }
            }
            $scene['bodies'][] = ['cuts' => [...($body['cuts'] ?? []), ...$refs], 'wall' => true] + $body;
        }
        $scene['materials'] += $wall['materials'];

        return $scene;
    }

    /** How far a hole end goes beyond a skin face it would lie in (m), see clearOfFaces(). */
    private const float FACE_CLEARANCE = 0.001;

    /**
     * A prism hole (WALLHOLE / WALLNICHE) whose end plane lies in a face of a wall skin (box) and which reaches into
     * that skin from there: the same hole with that end FACE_CLEARANCE beyond the face — coplanar faces leave a film in
     * the browser's boolean cut. Null when nothing is to change (other kinds, endless ends, ends inside or outside).
     *
     * @param array<string, mixed> $cut
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private static function clearOfFaces(array $cut, array $body): ?array
    {
        if (($cut['kind'] ?? '') !== 'prism' || ($body['t'] ?? '') !== 'box' || ($cut['s0'] === null && $cut['s1'] === null)) {
            return null;
        }
        $b = $body['m'] ?? Matrix::identity();
        $c = $cut['m'] ?? Matrix::identity();
        $len = fn (array $v): float => sqrt($v[0] ** 2 + $v[1] ** 2 + $v[2] ** 2);
        $dot = fn (array $u, array $v): float => $u[0] * $v[0] + $u[1] * $v[1] + $u[2] * $v[2];
        // the skin's thickness axis and the plane of the hole's outline (its local z axis) must be parallel
        $axis = [$b[2], $b[6], $b[10]];
        $scale = $len($axis);
        $cz = [$c[2], $c[6], $c[10]];
        if ($scale < 1e-12 || $len($cz) < 1e-12) {
            return null;
        }
        $nz = [$axis[0] / $scale, $axis[1] / $scale, $axis[2] / $scale];
        if (abs(abs($dot($cz, $nz)) / $len($cz) - 1) > 1e-9) {
            return null;
        }
        // positions along the axis: skin faces, and the hole's end planes as a function of s
        $o = $dot([$b[3], $b[7], $b[11]], $nz);
        $thick = (float) ($body['size'][2] ?? 0) * $scale;
        $lo = min($o, $o + $thick);
        $hi = max($o, $o + $thick);
        $d = $cut['dir'];
        $dl = $len($d);
        if ($dl < 1e-12) {
            return null;
        }
        $n = [$d[0] / $dl, $d[1] / $dl, $d[2] / $dl];
        $at0 = $dot([$c[3], $c[7], $c[11]], $nz);
        $k = $dot([$c[0] * $n[0] + $c[1] * $n[1] + $c[2] * $n[2], $c[4] * $n[0] + $c[5] * $n[1] + $c[6] * $n[2],
            $c[8] * $n[0] + $c[9] * $n[1] + $c[10] * $n[2]], $nz);
        if (abs($k) < 1e-9) {
            return null;
        }
        $pos = fn (?float $s, float $endless): float => $s === null ? $endless : $at0 + $k * $s;
        $changed = false;
        foreach (['s0' => 's1', 's1' => 's0'] as $end => $other) {
            if ($cut[$end] === null) {
                continue;
            }
            $p = $pos((float) $cut[$end], 0.0);
            // the other end: endless towards -s for s0 = null, towards +s for s1 = null
            $q = $pos($cut[$other] === null ? null : (float) $cut[$other], ($other === 's0' ? -1 : 1) * ($k > 0 ? 1e9 : -1e9));
            foreach ([$lo, $hi] as $face) {
                if (abs($p - $face) > 1e-6) {
                    continue;
                }
                $inwards = $face === $lo ? $q > $lo + 1e-6 : $q < $hi - 1e-6;
                if ($inwards) {
                    $target = $face === $lo ? $lo - self::FACE_CLEARANCE : $hi + self::FACE_CLEARANCE;
                    $cut[$end] = (float) $cut[$end] + ($target - $p) / $k;
                    $changed = true;
                }
                break;
            }
        }

        return $changed ? $cut : null;
    }

    /** Highest sill height the viewer accepts (m). */
    public const float MAX_ELEVATION = 10.0;

    /** Deepest reveal depth the viewer accepts (m). */
    public const float MAX_SILL = 2.0;

    /**
     * sill: reveal depth chosen in the viewer (WIDO_SILL, Archicad's opening setting), null = the object's AC_wido_sill.
     *
     * @return array{mirrored: bool, rotated: bool, flipped: bool, elevation: float, sill: ?float}
     */
    public static function placement(array $place): array
    {
        $on = fn (string $k): bool => in_array($place[$k] ?? false, [true, 1, '1'], true);
        $elevation = is_numeric($place['elevation'] ?? null) ? round(max(0.0, min(self::MAX_ELEVATION, (float) $place['elevation'])), 4) : 0.0;
        $sill = is_numeric($place['sill'] ?? null) ? round(max(0.0, min(self::MAX_SILL, (float) $place['sill'])), 4) : null;

        return ['mirrored' => $on('mirrored'), 'rotated' => $on('rotated'), 'flipped' => $on('flipped'), 'elevation' => $elevation, 'sill' => $sill];
    }

    /** Position of a door/window as Archicad reports it: globals and their legacy short names (context.gdl). */
    private static function placeGdl(array $place): string
    {
        $out = '';
        if ($place['mirrored']) {
            $out .= "\nSYMB_MIRRORED = 1\nV~ = SYMB_MIRRORED";
        }
        if ($place['rotated']) {
            $out .= "\nSYMB_ROTANGLE = 180\nW~ = SYMB_ROTANGLE";
        }
        if ($place['flipped']) {
            $out .= "\nWIDO_REVEAL_SIDE = 1\nE~ = WIDO_REVEAL_SIDE";
        }
        if ($place['elevation'] > 0) {
            // sill height = elevation of the opening's origin above the story (LibDev guide: GLOB_ELEVATION = 0
            // for a window "without any parapet height"); story at 0, no subfloor
            $h = rtrim(rtrim(sprintf('%.4F', $place['elevation']), '0'), '.');
            $out .= "\nGLOB_ELEVATION = $h\nJ_ = GLOB_ELEVATION\nSYMB_POS_Z = $h\nZ~ = SYMB_POS_Z"
                . "\nWIDO_SILL_HEIGHT = $h\nWIDO_RSIDE_SILL_HEIGHT = $h\nWIDO_OPRSIDE_SILL_HEIGHT = $h";
        }

        return $out === '' ? '' : $out . "\n";
    }

    /**
     * Sill depth of a door/window: Archicad reads the object's AC_wido_sill and places the opening with
     * it, so WIDO_SILL (and the legacy short name K_) follow the parameter. A fixed number, not
     * "WIDO_SILL = AC_wido_sill": macros would read their own AC_wido_sill (default 0) instead.
     * A value "WIDO_SILL" among the request values sets it directly (GDL probe: --set WIDO_SILL=0.12),
     * also for objects without AC_wido_sill — otherwise the outer zone of a reveal is not testable.
     *
     * @param array<string, mixed> $values parameter values by name (any case), missing ones from the defaults
     */
    private static function sillGdl(ParameterSet $params, array $values, mixed $override = null): string
    {
        $def = $params->get('AC_wido_sill');
        $value = $def['value'] ?? null;
        foreach ($values as $name => $v) {
            if (strtoupper((string) $name) === 'AC_WIDO_SILL' && $def !== null) {
                $value = $v;
            }
        }
        if (is_numeric($override)) {
            $value = $override;
        }
        if (!is_numeric($value)) {
            return '';
        }
        $num = rtrim(rtrim(sprintf('%.6F', (float) $value), '0'), '.');

        return "\nWIDO_SILL = $num\nK_ = WIDO_SILL\n";
    }

    /**
     * Bodies without their source (script, line), also inside group operands.
     *
     * @param list<array<string, mixed>> $bodies
     * @return list<array<string, mixed>>
     */
    private static function withoutSources(array $bodies): array
    {
        return array_map(function (array $b): array {
            unset($b['src']);
            foreach (['a', 'b'] as $k) {
                if (isset($b[$k]) && is_array($b[$k])) {
                    $b[$k] = self::withoutSources($b[$k]);
                }
            }
            return $b;
        }, $bodies);
    }

    /**
     * Door or window in the floor plan: the wall piece around it (resources/opening-wall-2d.gdl, skins
     * from the context). The browser cuts it: default opening A (+ ac_left/right_oversize) across the
     * whole wall, plus the object's WALLHOLE2 polygons, minus its WALLBLOCK2 polygons — WALLHOLE2 adds to
     * the default opening (a window object: rounded reveal between y = 0 and WIDO_SILL, wider than A).
     *
     * @param array<string, mixed> $current
     * @return array<string, mixed>|null x0/x1 ends, top/bottom faces, skins (fill, y range, end face line), face lines, hole
     */
    private function openingWall2d(ParameterSet $params, array $current, bool $turned = false, bool $customOpening = false): ?array
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/opening-wall-2d.gdl');
        $run = $this->engine->run('', $src, '2d', $params, $current);
        if ($run->error !== null) {
            return null;
        }
        $items = Scene2D::fromResult($run, $this->engine->attributes, 50.0)['items'];
        $skins = [];
        $faces = [];
        $ends = [];
        foreach ($items as $it) {
            $ys = array_column($it['pts'], 1);
            $xs = array_column($it['pts'], 0);
            if (isset($it['fill'])) {
                $skins[] = ['top' => max($ys), 'bottom' => min($ys), 'fill' => $it['fill']];
            } elseif (count($it['pts']) === 2 && abs($xs[0] - $xs[1]) < 1e-9) {
                $ends[] = ['y' => ($ys[0] + $ys[1]) / 2, 'stroke' => $it['stroke']];
            } elseif (count($it['pts']) === 2) {
                $faces[] = $it;
            }
        }
        if ($skins === []) {
            return null;
        }
        foreach ($skins as &$skin) {
            foreach ($ends as $end) {
                if ($end['y'] <= $skin['top'] + 1e-9 && $end['y'] >= $skin['bottom'] - 1e-9) {
                    $skin['end'] = $end['stroke'];
                }
            }
        }
        unset($skin);
        $num = fn (string $name): float => is_numeric($current[$name] ?? null) ? (float) $current[$name] : 0.0;
        $xs = array_merge(...array_map(fn ($f) => array_column($f['pts'], 0), $faces));

        return [
            'x0' => min($xs), 'x1' => max($xs),
            'top' => max(array_column($skins, 'top')), 'bottom' => min(array_column($skins, 'bottom')),
            'skins' => $skins, 'faces' => $faces,
            // default opening: endless across the wall (1 cm beyond the faces) — none when the 2D script has WALLHOLE2
            // mirrored/rotated opening ($turned: its x axis against the wall's): left and right change sides
            'hole' => $customOpening ? null : ($turned
                ? [-$num('A') / 2 - $num('ac_right_oversize'), $num('A') / 2 + $num('ac_left_oversize')]
                : [-$num('A') / 2 - $num('ac_left_oversize'), $num('A') / 2 + $num('ac_right_oversize')]),
        ];
    }

    /** A statement of the command anywhere in the script (also in branches that do not run; not in comments or strings). */
    private static function containsCommand(string $source, string $command): bool
    {
        try {
            $program = (new \GdlWeb\Gdl\Parser())->parse($source);
        } catch (\Throwable) {
            return false;
        }
        $found = false;
        $walk = function (mixed $node) use (&$walk, &$found, $command): void {
            if ($found || !is_array($node)) {
                return;
            }
            if (($node['t'] ?? null) === 'cmd' && ($node['name'] ?? null) === $command) {
                $found = true;
                return;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($program->stmts);

        return $found;
    }

    /**
     * @param list<string> $views which outputs to compute: '3d', '2d', 'ui'
     * @return array<string, mixed>
     */
    /**
     * @param array{mirrored?: bool, rotated?: bool, flipped?: bool, elevation?: float, sill?: ?float} $place position of a door/window
     *     in the wall (SYMB_MIRRORED, SYMB_ROTANGLE 180, WIDO_REVEAL_SIDE, sill height)
     */
    public function build(string $id, array $values = [], string $changed = '', float $button = 0.0, mixed $newValue = null, array $views = ['3d', 'ui'], string $wall = '',
        array $place = []): array
    {
        $this->useLibraryOf($id);
        $meta = $this->store->meta($id) ?? [];
        $opening = (bool) ($meta['wallOpening'] ?? false);
        $place = $opening ? self::placement($place) : self::placement([]);
        // wall build-up chosen in the viewer (doors/windows): replaces the wall globals of the context
        // for every run — the parameter script of a frame reads WALL_THICKNESS too
        $wall = WallPresets::find($wall) !== null ? $wall : '';
        $wallGdl = $wall !== '' ? WallPresets::contextGdl($wall, $this->engine->attributes) : '';
        $params = ParameterSet::fromXml($this->store->parametersXml($id));
        // the parameter script sees the sill depth of the incoming values, the other scripts the corrected one
        $sill = null; // WIDO_SILL given directly (not a parameter: the parameter list ignores it)
        foreach ($values as $name => $v) {
            if (strtoupper((string) $name) === 'WIDO_SILL') {
                $sill = $v;
            }
        }
        // the reveal depth of the menu "Lage" wins over both
        $sill = $place['sill'] ?? $sill;
        $this->engine->contextExtra = $wallGdl . self::placeGdl($place) . self::sillGdl($params, $values, $sill);
        $paramPayload = (new ParameterService($this->store, $this->engine, $this->detailedErrors))->evaluate($id, $values, $changed, $button, $newValue);

        $current = [];
        foreach ($paramPayload['parameters'] as $p) {
            if ($p['value'] !== null) {
                $current[$p['name']] = $p['value'];
            }
        }
        $sillGdl = self::sillGdl($params, $current, $sill);
        $this->engine->contextExtra = $wallGdl . self::placeGdl($place) . $sillGdl;
        // reveal depth in effect (menu "Lage" shows it when nothing is chosen there): AC_wido_sill, else the context's 0
        $sillUsed = preg_match('/WIDO_SILL = ([-0-9.]+)/', $sillGdl, $sm) === 1 ? (float) $sm[1] : 0.0;
        // Archicad turns and mirrors the opening, the wall stays (reference run 6): the object's own system
        // relative to the wall's — 3D: x along the wall, y up, z into the wall; 2D: y = -z
        $sx = ($place['mirrored'] xor $place['rotated']) ? -1.0 : 1.0;
        $sz = $place['rotated'] ? -1.0 : 1.0;
        $place2d = ($sx < 0 || $sz < 0) ? Matrix::scale($sx, $sz, 1.0) : null;
        // sill height: the opening (and the wall with it) stands that high above the floor
        $lift = Matrix::multiply(Matrix::translate(0.0, 0.0, $place['elevation']), Matrix::rotX(90));
        $wallSystem = $opening ? $lift : null;
        $objectSystem = $opening ? Matrix::multiply($lift, Matrix::scale($sx, 1.0, $sz)) : null;
        // PROJECT2 projects the object in its own height (the browser cuts it at the plan's cut plane)
        $projectSystem = $opening ? Matrix::multiply(Matrix::rotX(90), Matrix::scale($sx, 1.0, $sz)) : null;
        $master = $this->store->script($id, 'master');
        // open sources: script (also of a macro) and line; closed objects: only the script type
        $publicError = fn (?array $e, string $script) => $e === null ? null : ($this->detailedErrors
            ? ['script' => (string) ($e['script'] ?? '') ?: $script, 'message' => $e['message'], 'line' => $e['line'] ?? null]
            : ['script' => $script, 'message' => $e['message']]);

        $scene = null;
        if (in_array('3d', $views, true)) {
            // doors/windows are drawn in the wall's system (z out of the wall): stand them upright
            $result = $this->engine->run($master, $this->store->script($id, '3d'), '3d', $params, $current, origin: $objectSystem);
            $scene = Scene3D::fromResult($result, $this->engine->attributes);
            if ($opening) {
                $scene = $this->openingWall($scene, $params, $current, $wallSystem, $objectSystem);
            }
            unset($scene['wallCuts']);
            // script and line of each body only where the sources are not protected (like messages)
            if (!$this->detailedErrors) {
                $scene['bodies'] = self::withoutSources($scene['bodies']);
            }
            $scene['ok'] = $result->ok();
            $scene['error'] = $publicError($result->error, '3d');
            $scene['ms'] = $result->ms;
        }

        $plan = null;
        if (in_array('2d', $views, true)) {
            $r2 = $this->engine->run($master, $this->store->script($id, '2d'), '2d', $params, $current, origin: $place2d);
            // drawing scale for text heights: GLOB_SCALE of the context (resources/context.gdl: 1:50)
            $plan = Scene2D::fromResult($r2, $this->engine->attributes, 50.0);
            if (!$this->detailedErrors) {
                $plan['items'] = array_map(function (array $it): array {
                    unset($it['src']);
                    return $it;
                }, $plan['items']);
            }
            $plan['ok'] = $r2->ok();
            $plan['error'] = $publicError($r2->error, '2d');
            $plan['ms'] = $r2->ms;
            if ($opening) {
                // Archicad 27 (run 9): a 2D script that contains WALLHOLE2 — executed or not — gets no automatic
                // opening in the floor plan; the opening is then only the object's WALLHOLE2 polygons
                $custom = self::containsCommand($master . "\n" . $this->store->script($id, '2d'), 'WALLHOLE2');
                $plan['wall'] = $this->openingWall2d($params, $current, $sx < 0, $custom);
            }
            if ($plan['projections'] !== []) {
                // PROJECT2: the 3D script (with master) runs again for the floor plan — GLOB_CONTEXT 2
                // (selfGDL PROJECT2); GLOB_VIEW_TYPE 2 = floor plan (ASSUMPTION, not measured). The
                // browser turns this model into the projected lines; the viewer's wall is not part of it.
                // PROJECT2{3} … PARAMETERS: one model per distinct set of values (Graphisoft pattern: the 3D
                // script cuts itself at gs_cutplane_height, gs_2D_projection_type selects the part)
                $plan['projectionScenes'] = [];
                $sceneOf = [];
                foreach ($plan['projections'] as $i => $p) {
                    $key = json_encode($p['params'] ?? []);
                    if (!isset($sceneOf[$key])) {
                        // the values of PARAMETERS replace the current ones (names in any case)
                        $values3d = array_filter($current, fn ($k) => !isset(($p['params'] ?? [])[strtoupper((string) $k)]), ARRAY_FILTER_USE_KEY) + ($p['params'] ?? []);
                        $r3 = $this->engine->run($master, $this->store->script($id, '3d'), '3d', $params, $values3d,
                            globals: ['GLOB_CONTEXT' => 2.0, 'GLOB_VIEW_TYPE' => 2.0], origin: $projectSystem);
                        $model = Scene3D::fromResult($r3, $this->engine->attributes);
                        $sceneOf[$key] = count($plan['projectionScenes']);
                        $plan['projectionScenes'][] = ['bodies' => $this->detailedErrors ? $model['bodies'] : self::withoutSources($model['bodies']), 'cuts' => $model['cuts'], 'materials' => $model['materials'],
                            // PROJECT2{3} status 16 / 32, {4} statusParts: 3D hotspots as static 2D hotspots
                            'hotspots' => array_values(array_map(fn ($h) => $h['p'], array_filter($model['hotspots'], fn ($h) => !($h['hidden'] ?? false))))];
                        if ($r3->error !== null) {
                            $plan['projectionError'] ??= $publicError($r3->error, '3d');
                        }
                    }
                    $plan['projections'][$i]['scene'] = $sceneOf[$key];
                    unset($plan['projections'][$i]['params']);
                }
            }
        }

        // settings dialog from the Interface script (same corrected values)
        $ui = null;
        $uiScript = $this->store->script($id, 'ui');
        if (in_array('ui', $views, true) && trim($uiScript) !== '') {
            $uiResult = $this->engine->run($this->store->script($id, 'master'), $uiScript, 'ui', $params, $current);
            $ui = DialogBuilder::fromResult($uiResult);
            $ui['ok'] = $uiResult->ok();
            $ui['error'] = $publicError($uiResult->error, 'ui');
        }

        // files written via the TEXT add-on (OUTPUT): offered for download in the viewer, never saved unasked
        $files = $paramPayload['files'] ?? [];
        foreach ([$result ?? null, $r2 ?? null, $uiResult ?? null] as $r) {
            foreach ($r?->files ?? [] as $name => $content) {
                $files[$name] = $content;
            }
        }
        $paramPayload['files'] = self::publicFiles($files);

        // messages with script and line (only where the sources are not protected)
        if ($this->detailedErrors) {
            $m = $paramPayload['messages'] ?? ['warnings' => [], 'prints' => []];
            foreach ([$result ?? null, $r2 ?? null, $uiResult ?? null] as $r) {
                array_push($m['warnings'], ...($r?->warnings ?? []));
                array_push($m['prints'], ...($r?->prints ?? []));
            }
            // the master runs before every script: the same warning comes several times
            $seen = [];
            $m['warnings'] = array_values(array_filter($m['warnings'], function (array $w) use (&$seen): bool {
                $key = $w['script'] . '|' . $w['line'] . '|' . $w['message'];
                return !isset($seen[$key]) && ($seen[$key] = true);
            }));
            $paramPayload['messages'] = $m;
        }

        $out = $paramPayload + ['scene' => $scene, 'plan' => $plan, 'ui' => $ui];
        // object info for the viewer's info area: subtype (doors/windows) and the scripts with content —
        // no paths, no sources
        $door = ($meta['door'] ?? null) ?? in_array(self::DOOR_GUID, $meta['ancestry'] ?? [], true);
        $out['object'] = [
            'subtype' => $opening ? ($door ? 'Tür' : 'Fenster') : null,
            'scripts' => array_values(array_filter(['master', '2d', '3d', 'parameter', 'ui', 'properties'],
                fn (string $t): bool => trim($this->store->script($id, $t)) !== '')),
        ];
        if ($opening) {
            // the favourites to choose from; the first one is what context.gdl sets
            $choices = WallPresets::choices();
            $out['walls'] = ['choices' => $choices, 'current' => $wall !== '' ? $wall : ($choices[0]['id'] ?? '')];
            $out['place'] = $place + ['sillUsed' => $sillUsed];
        }

        return $out;
    }

    /** File name without path (the script may write to "Macintosh HD:Users:…" with FULLPATH); size-limited. */
    /** Extensions a file of the text add-on may keep: plain text only. */
    public const array TEXT_EXTENSIONS = ['txt', 'csv', 'tsv', 'dat', 'log', 'xml', 'json'];

    /**
     * Name offered for download: no folders (the object's path is meaningless in a browser), no hidden
     * names, no characters a file system could misread, and a text extension — the old GDL WebControl
     * wrote files unasked wherever the object said, e.g. a .command or .bat into an autostart folder.
     * Anything that is not plain text gets ".txt" appended ("start.command" → "start.command.txt").
     */
    public static function safeFileName(string $name): string
    {
        $parts = preg_split('#[:/\\\\]#', $name) ?: [];
        $base = trim((string) end($parts));
        $base = (string) preg_replace('/[^\p{L}\p{N} ._()\[\]-]/u', '_', $base);
        $base = ltrim($base, '. ');
        $base = mb_substr($base, 0, 100);
        if ($base === '' || trim($base, '._ -') === '') {
            $base = 'ausgabe';
        }
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));

        return in_array($ext, self::TEXT_EXTENSIONS, true) ? $base : $base . '.txt';
    }

    private static function publicFiles(array $files): array
    {
        $out = [];
        $total = 0;
        foreach ($files as $name => $content) {
            $base = self::safeFileName((string) $name);
            $content = (string) $content;
            $truncated = strlen($content) > 2_000_000 || $total + strlen($content) > 5_000_000;
            if ($truncated) {
                $content = substr($content, 0, max(0, min(2_000_000, 5_000_000 - $total)));
            }
            $total += strlen($content);
            $out[] = ['name' => $base, 'size' => strlen($content), 'content' => $content, 'truncated' => $truncated];
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace GdlWeb\Dev;

use GdlWeb\Service\ModelService;
use GdlWeb\Service\ParameterService;
use GdlWeb\Storage\ObjectStore;

/**
 * Release check: runs an object through the values a user can set — every visible, unlocked parameter alone through
 * its VALUES list, range limits and edge cases (0, negative, large), then random combinations — and collects every
 * error (parameter, 3D, floor plan, dialog) with the values that cause it, plus warnings the default values do not
 * have and slow calculations. Like Archicad's input field, a typed value first goes through the VALUES restriction.
 *
 * Only what the PHP interpreter computes: CSG and display problems of the browser are not covered (gdl-probe.mjs).
 */
final class ReleaseCheck
{
    private const array NUMERIC = ['Length', 'RealNum', 'Integer', 'Angle'];

    /** Attribute types: the default and index 1 (choosing attributes rarely breaks scripts, every index would be slow). */
    private const array ATTRIBUTE = ['Material', 'PenColor', 'FillPattern', 'LineType', 'BuildingMaterial', 'Profile', 'LightSwitch', 'ColorRGB', 'Intensity'];

    /** @var array<string, array{where: list<string>, script: string, line: int, message: string, count: int, example: array<string, mixed>}> */
    private array $problems = [];

    /** @var array<string, array{script: string, line: int, message: string, count: int, example: array<string, mixed>}> */
    private array $warnings = [];

    /** @var list<array{values: array<string, mixed>, ms: float}> */
    private array $slow = [];

    /** @var array<string, true> warnings of the default values (not reported again) */
    private array $baseline = [];

    private int $cases = 0;

    /** one service for all cases: the engine keeps the parsed scripts */
    private ?ModelService $service = null;

    /** @param \Closure(int, int): void|null $progress done, total */
    public function __construct(
        private readonly ObjectStore $store,
        private readonly string $id,
        private readonly ?\Closure $progress = null,
        private readonly float $slowMs = 5000.0,
    ) {
    }

    /**
     * @param int $combinations random combinations of 2–5 parameters
     * @param bool $all also hidden and locked parameters
     * @return array<string, mixed> report
     */
    public function run(int $combinations = 50, bool $all = false, int $seed = 1): array
    {
        $t0 = microtime(true);
        $rows = (new ParameterService($this->store, detailedErrors: true))->evaluate($this->id)['parameters'];
        $defaults = $this->evaluate([], '', null);
        foreach ($defaults['warnings'] as $w) {
            $this->baseline[self::key($w)] = true;
        }
        $defaultErrors = $defaults['errors'];

        $params = [];
        foreach ($rows as $r) {
            if ($r['value'] === null || isset($r['dims']) || (!$all && ($r['hidden'] || $r['locked']))) {
                continue;
            }
            $candidates = $this->candidates($r);
            if ($candidates !== []) {
                $params[$r['name']] = $candidates;
            }
        }
        $total = array_sum(array_map('count', $params)) + $combinations;
        $done = 0;

        // every parameter alone: typed in the field, the parameter script sees its name
        foreach ($params as $name => $values) {
            foreach ($values as $v) {
                $this->record($this->evaluate([$name => $v], $name, $v), [$name => $v]);
                $this->tick(++$done, $total);
            }
        }
        // random combinations: several parameters at once (like a configuration link)
        mt_srand($seed);
        $names = array_keys($params);
        for ($i = 0; $i < $combinations && count($names) > 1; $i++) {
            $pick = [];
            foreach ((array) array_rand(array_flip($names), min(count($names), mt_rand(2, 5))) as $n) {
                $pick[$n] = $params[$n][mt_rand(0, count($params[$n]) - 1)];
            }
            $this->record($this->evaluate($pick, implode(',', array_keys($pick)), null), $pick);
            $this->tick(++$done, $total);
        }

        $sort = fn (array $a, array $b): int => $b['count'] <=> $a['count'];
        $problems = array_values($this->problems);
        $warnings = array_values($this->warnings);
        usort($problems, $sort);
        usort($warnings, $sort);
        usort($this->slow, fn ($a, $b) => $b['ms'] <=> $a['ms']);

        return [
            'object' => $this->id,
            'parameters' => count($params),
            'cases' => $this->cases,
            'seconds' => round(microtime(true) - $t0, 1),
            'defaultErrors' => $defaultErrors,
            'problems' => $problems,
            'newWarnings' => $warnings,
            'slow' => array_slice($this->slow, 0, 10),
        ];
    }

    /**
     * Values worth trying for one parameter.
     *
     * @param array<string, mixed> $r row of the parameter list
     * @return list<float|string>
     */
    private function candidates(array $r): array
    {
        $type = (string) $r['type'];
        $default = $r['value'];
        $opt = $r['options'] ?? null;
        $out = [];
        if ($type === 'Boolean') {
            return [(float) !$default];
        }
        if ($opt !== null && $opt['values'] !== []) {
            $list = array_values(array_filter($opt['values'], fn ($v) => $v !== $default));
            // long lists: start, end and a spread in between
            if (count($list) > 12) {
                $step = (count($list) - 1) / 11;
                $list = array_map(fn ($i) => $list[(int) round($i * $step)], range(0, 11));
            }
            $out = $list;
        }
        if (in_array($type, self::NUMERIC, true)) {
            foreach ($opt['ranges'] ?? [] as $range) {
                $eps = $type === 'Integer' ? 1.0 : 0.001;
                if ($range['lo'] !== null) {
                    $out[] = $range['loIncl'] ? $range['lo'] : $range['lo'] + $eps;
                    $out[] = $range['lo'] - $eps; // outside: Archicad corrects it
                }
                if ($range['hi'] !== null) {
                    $out[] = $range['hiIncl'] ? $range['hi'] : $range['hi'] - $eps;
                    $out[] = $range['hi'] + $eps;
                }
            }
            if ($opt === null || $opt['custom'] || ($opt['values'] === [] && $opt['ranges'] === [])) {
                $d = (float) $default;
                $edge = match ($type) {
                    'Angle' => [0.0, 90.0, 180.0, 270.0, 359.9, -45.0],
                    'Integer' => [0.0, 1.0, -1.0, $d + 1, 100.0],
                    default => [0.0, -abs($d ?: 1.0), $d * 2, $d === 0.0 ? 10.0 : $d * 10, 0.001],
                };
                $out = [...$out, ...$edge];
            }
        } elseif (in_array($type, self::ATTRIBUTE, true)) {
            $out[] = 1.0;
        } elseif ($type === 'String' && ($opt === null || $opt['custom'])) {
            $out[] = '';
        }
        // unique, without the default value
        $seen = [];
        $unique = [];
        foreach ($out as $v) {
            $k = is_float($v) || is_int($v) ? (string) round((float) $v, 6) : 's:' . $v;
            if (!isset($seen[$k]) && $v !== $default && !(is_numeric($v) && is_numeric($default) && abs((float) $v - (float) $default) < 1e-9)) {
                $seen[$k] = true;
                $unique[] = is_int($v) ? (float) $v : $v;
            }
        }

        return $unique;
    }

    /**
     * One calculation; errors and warnings of all scripts.
     *
     * @param array<string, mixed> $values
     * @return array{errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, ms: float}
     */
    private function evaluate(array $values, string $changed, mixed $typed): array
    {
        $t = microtime(true);
        try {
            // a typed single value goes through the VALUES restriction first (newValue), like the input field
            $this->service ??= new ModelService($this->store, detailedErrors: true);
            $m = $this->service->build(
                $this->id, $typed === null ? $values : [], $changed, 0.0, $typed, ['3d', '2d', 'ui'],
            );
        } catch (\Throwable $e) {
            return ['errors' => [['where' => 'Viewer', 'script' => '', 'line' => 0, 'message' => get_class($e) . ': ' . $e->getMessage()]], 'warnings' => [], 'ms' => (microtime(true) - $t) * 1000];
        }
        $errors = [];
        foreach (['Parameter' => $m['error'] ?? null, '3D' => $m['scene']['error'] ?? null, 'Grundriss' => $m['plan']['error'] ?? null, 'Dialog' => $m['ui']['error'] ?? null] as $where => $e) {
            if ($e !== null) {
                $errors[] = ['where' => $where, 'script' => (string) ($e['script'] ?? ''), 'line' => (int) ($e['line'] ?? 0), 'message' => (string) ($e['message'] ?? '')];
            }
        }

        return ['errors' => $errors, 'warnings' => $m['messages']['warnings'] ?? [], 'ms' => (microtime(true) - $t) * 1000];
    }

    /** @param array{errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, ms: float} $r */
    private function record(array $r, array $values): void
    {
        $this->cases++;
        // one error of the master script shows in every script it precedes: one problem, all places listed
        $seen = [];
        foreach ($r['errors'] as $e) {
            $k = self::key($e);
            $this->problems[$k] ??= ['where' => [], 'script' => $e['script'], 'line' => $e['line'], 'message' => $e['message'], 'count' => 0, 'example' => $values];
            if (!in_array($e['where'], $this->problems[$k]['where'], true)) {
                $this->problems[$k]['where'][] = $e['where'];
            }
            if (!isset($seen[$k])) {
                $this->problems[$k]['count']++;
                $seen[$k] = true;
            }
        }
        foreach ($r['warnings'] as $w) {
            $k = self::key($w);
            if (isset($this->baseline[$k])) {
                continue;
            }
            $this->warnings[$k] ??= ['script' => (string) ($w['script'] ?? ''), 'line' => (int) ($w['line'] ?? 0), 'message' => (string) ($w['message'] ?? ''), 'count' => 0, 'example' => $values];
            $this->warnings[$k]['count']++;
        }
        if ($r['ms'] > $this->slowMs) {
            $this->slow[] = ['values' => $values, 'ms' => round($r['ms'])];
        }
    }

    private static function key(array $m): string
    {
        // numbers in the message vary with the values (indices, sizes): group by script, line and wording
        return ($m['script'] ?? '') . ':' . ($m['line'] ?? 0) . ':' . preg_replace('/-?\d+(\.\d+)?/', '#', (string) ($m['message'] ?? ''));
    }

    private function tick(int $done, int $total): void
    {
        if ($this->progress !== null) {
            ($this->progress)($done, $total);
        }
    }
}

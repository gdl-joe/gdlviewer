<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Runs the parameter script like the Archicad settings dialog does:
 * master + parameter script, apply PARAMETERS write-backs and VALUES corrections,
 * repeat until nothing changes (APPLICATION_QUERY … firstoccasion_in_progress = 0
 * from the second run on).
 */
final class ParameterRunner
{
    private const int MAX_ROUNDS = 10;

    private const array INTEGER_TYPES = ['Integer', 'Boolean', 'Material', 'PenColor', 'FillPattern', 'LineType', 'BuildingMaterial', 'Profile'];

    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * @param array<string, mixed> $values current values (any case) — the object's stored state
     * @param string $changed name of the parameter the user just changed ('' = none)
     * @param float $buttonId GLOB_UI_BUTTON_ID of a pressed UI_FUNCTION button (0 = none)
     * @param mixed $newValue the user's input for $changed; null = already contained in $values
     */
    public function run(
        string $master,
        string $script,
        ParameterSet $params,
        array $values = [],
        string $changed = '',
        float $buttonId = 0.0,
        mixed $newValue = null,
    ): ParameterState {
        $current = [];
        foreach ($params->definitions() as $def) {
            if ($def['value'] !== null) {
                $current[strtoupper($def['name'])] = $def['value'];
            }
        }
        foreach ($values as $k => $v) {
            $current[strtoupper($k)] = $v;
        }
        $types = [];
        foreach ($params->definitions() as $def) {
            $types[strtoupper($def['name'])] = $def['type'];
        }

        $state = new ParameterState();
        // several names (free hotspot with two lengths, comma-separated): the parameter script sees each one in its own
        // run, in the order of the parameter list — AC 27 reports both even if only one value changed (reference run 12)
        $names = $changed === '' ? [] : array_map('strtoupper', explode(',', $changed));
        $order = array_flip(array_keys($types));
        usort($names, fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        $changedUpper = count($names) === 1 ? $names[0] : '';
        $result = null;

        // Like the Archicad input field: the user's value is checked against the VALUES
        // restriction of the current state BEFORE the scripts see it (otherwise e.g. 150
        // steps would overflow the arrays of a stair object before RANGE[1, 99] applies).
        if ($changed !== '' && $newValue !== null && array_key_exists($changedUpper, $current)) {
            $pre = $this->engine->run($master, $script, 'parameter', $params, $current, ['GLOB_MODPAR_NAME' => ''], true);
            $def = $pre->values[$changedUpper] ?? null;
            $current[$changedUpper] = $def === null ? $newValue : Restriction::correct(
                $def,
                $newValue,
                true,
                in_array($types[$changedUpper] ?? '', self::INTEGER_TYPES, true),
            );
        }
        // files written via the TEXT add-on in any round: a script that writes and then resets its trigger
        // (e.g. lvout → PARAMETERS lvout = 0) writes only in the first round
        $files = [];
        for ($round = 1; $round <= self::MAX_ROUNDS + max(0, count($names) - 1); $round++) {
            $modpar = $round <= count($names) ? $this->nameOf($params, $names[$round - 1]) : '';
            $result = $this->engine->run($master, $script, 'parameter', $params, $current, [
                'GLOB_MODPAR_NAME' => $modpar,
                'GLOB_UI_BUTTON_ID' => $round === 1 ? $buttonId : 0.0,
            ], $round === 1);
            $state->rounds = $round;
            $files = $result->files + $files; // a later round writing the same file wins
            if (!$result->ok()) {
                break;
            }

            $next = $current;
            foreach ($result->paramChanges as $name => $value) {
                if (array_key_exists($name, $next)) {
                    $next[$name] = $value;
                } else {
                    $state->warnings[] = ['script' => 'parameter', 'line' => 0, 'message' => "PARAMETERS: unbekannter Parameter $name ignoriert"];
                }
            }
            foreach ($result->values as $name => $def) {
                if (!array_key_exists($name, $next)) {
                    continue;
                }
                $next[$name] = Restriction::correct(
                    $def,
                    $next[$name],
                    $round <= count($names) && in_array($name, $names, true),
                    in_array($types[$name] ?? '', self::INTEGER_TYPES, true),
                );
            }
            if ($next == $current && $round >= count($names)) {
                break;
            }
            $current = $next;
        }

        $state->values = $current;
        if ($result !== null) {
            $result->files = $files;
        }
        $state->result = $result;
        if ($result !== null && $result->ok() && $state->rounds === self::MAX_ROUNDS + max(0, count($names) - 1)) {
            $state->warnings[] = ['script' => 'parameter', 'line' => 0, 'message' => 'Parameter-Skript nach ' . self::MAX_ROUNDS . ' Durchläufen nicht stabil'];
        }

        return $state;
    }

    /** GLOB_MODPAR_NAME as written in the parameter list (the request may use another case). */
    private function nameOf(ParameterSet $params, string $upper): string
    {
        return (string) ($params->get($upper)['name'] ?? $upper);
    }
}

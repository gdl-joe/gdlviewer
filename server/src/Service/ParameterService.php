<?php

declare(strict_types=1);

namespace GdlWeb\Service;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterRunner;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Storage\ObjectStore;

/**
 * Parameter model for the settings dialog (old WebControl: GetParameter /
 * GetParameterSpecification / SetParameter). Contains values and metadata only — never GDL source.
 */
final class ParameterService
{
    private const array NUMERIC_TYPES = ['Length', 'Angle', 'RealNum', 'Integer', 'Boolean', 'Material', 'PenColor', 'FillPattern', 'LineType', 'BuildingMaterial', 'Profile'];

    /** @param bool $detailedErrors line numbers in errors — only for the local live preview of own sources */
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
     * @param array<string, mixed> $values current values from the client (unknown names are ignored)
     * @return array<string, mixed>
     */
    public function evaluate(string $id, array $values = [], string $changed = '', float $button = 0.0, mixed $newValue = null): array
    {
        $this->useLibraryOf($id);
        $params = ParameterSet::fromXml($this->store->parametersXml($id));
        $clean = $this->sanitize($params, $values);
        // one name, or several at once (free hotspot: "p_a,p_b"; ParameterRunner orders them) — only known ones
        $known = array_values(array_filter(explode(',', $changed), fn (string $n): bool => $n !== '' && $params->get($n) !== null));
        $changed = implode(',', $known);
        if (count($known) !== 1) {
            $newValue = null;
        }
        if ($newValue !== null) {
            $newValue = $this->sanitize($params, [$changed => $newValue])[$params->get($changed)['name']] ?? null;
        }

        $state = (new ParameterRunner($this->engine))->run(
            $this->store->script($id, 'master'),
            $this->store->script($id, 'parameter'),
            $params,
            $clean,
            $changed,
            $button,
            $newValue,
        );

        $rows = [];
        // packages of Archicad 28+: descriptions in the language of the viewer (ObjectTexts)
        $descriptions = $this->store->texts($id)['params'];
        foreach ($params->definitions() as $def) {
            $upper = strtoupper($def['name']);
            $row = [
                'name' => $def['name'],
                'type' => $def['type'],
                'description' => $descriptions[$def['description']] ?? $def['description'],
                'value' => $state->values[$upper] ?? null,
                'child' => in_array('ParFlg_Child', $def['flags'], true),
                'bold' => in_array('ParFlg_BoldName', $def['flags'], true),
                'hidden' => in_array('ParFlg_Hidden', $def['flags'], true) || $state->isHidden($def['name']),
                'locked' => $state->isLocked($def['name']),
            ];
            if ($def['dims'] !== null) {
                $row['dims'] = $def['dims'];
            }
            $r = $state->restriction($def['name']);
            if ($r !== null) {
                $row['options'] = [
                    'values' => $r['values'],
                    'descriptions' => $r['two'] ? $r['descriptions'] : null,
                    'ranges' => $r['ranges'],
                    'custom' => $r['custom'],
                ];
            }
            $rows[] = $row;
        }

        $result = $state->result;

        return [
            'ok' => $result !== null && $result->ok(),
            'error' => $result?->error === null ? null : $this->publicError($result->error),
            'rounds' => $state->rounds,
            'parameters' => $rows,
            'warnings' => count($state->warnings) + count($result?->warnings ?? []),
            'files' => $result?->files ?? [],
        ] + ($this->detailedErrors ? ['messages' => [
            'warnings' => array_merge($state->warnings, $result?->warnings ?? []),
            'prints' => $result?->prints ?? [],
        ]] : []);
    }

    /** Accept only known parameters and coerce to the declared type. */
    private function sanitize(ParameterSet $params, array $values): array
    {
        $out = [];
        foreach ($values as $name => $value) {
            $def = $params->get((string) $name);
            if ($def === null || $def['value'] === null) {
                continue;
            }
            $numeric = in_array($def['type'], self::NUMERIC_TYPES, true);
            $cast = fn ($v) => $numeric ? (float) $v : (string) $v;
            if ($def['dims'] !== null) {
                if (!is_array($value)) {
                    continue;
                }
                $out[$def['name']] = array_map(fn ($v) => is_array($v) ? array_map($cast, $v) : $cast($v), $value);
            } elseif (is_scalar($value)) {
                $out[$def['name']] = $cast($value);
            }
        }

        return $out;
    }

    /** Error for the public API: message and script type, but no line number into protected code. */
    private function publicError(array $error): array
    {
        return ['script' => $error['script'], 'message' => $error['message']] + ($this->detailedErrors ? ['line' => $error['line']] : []);
    }
}

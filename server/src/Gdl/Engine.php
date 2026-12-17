<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use GdlWeb\Attributes\AttributeRequests;
use GdlWeb\Attributes\AttributeTable;

/**
 * Runs one script of an object the way Archicad does: context → master → script,
 * all in one variable scope, with the object's parameter values preset.
 */
final class Engine
{
    /** GLOB_SCRIPT_TYPE per GDL Reference: 1 properties, 2 2D, 3 3D, 4 UI, 5 parameter. */
    public const array SCRIPT_TYPES = ['properties' => 1, '2d' => 2, '3d' => 3, 'ui' => 4, 'parameter' => 5];

    /**
     * GLOB_CONTEXT per script — ASSUMPTION, not yet measured in Archicad:
     * 2 floor plan, 3 3D view, 5 settings dialog. Verify in Etappe 4.
     */
    private const array CONTEXTS = ['properties' => 0, '2d' => 2, '3d' => 3, 'ui' => 5, 'parameter' => 0];

    /** Own attribute table (project template, see bin/import-attributes.php): wins over the one that comes with the viewer. */
    public const string DEFAULT_ATTRIBUTES = __DIR__ . '/../../storage/attributes/ac27-standard.json';
    /** Archicad 27 standard attributes, with Graphisoft's permission part of the viewer (textures: public/textures). */
    public const string ARCHICAD_ATTRIBUTES = __DIR__ . '/../../resources/attributes-ac27.json';
    /** Calculated by bin/make-neutral-attributes.php: fallback when neither table is there. */
    public const string NEUTRAL_ATTRIBUTES = __DIR__ . '/../../resources/attributes-neutral.json';

    private readonly Parser $parser;

    public readonly AttributeTable $attributes;

    private readonly ?RequestHandler $requests;

    /** @var array<string, Program> parse cache by content hash */
    private array $cache = [];

    /** @var array<string, Program> context + master + script, ready to run */
    private array $programs = [];

    /** Nesting limit for CALL (a macro calling itself would never end). */
    private const int MACRO_DEPTH_LIMIT = 16;

    /** Library parts reachable by CALL (the object's library, see ObjectStore::macros()). */
    private MacroLibrary $macros;

    public function __construct(
        private readonly Locale $locale = new Locale(),
        ?RequestHandler $requests = null,
        private readonly ?string $contextFile = __DIR__ . '/../../resources/context.gdl',
        ?AttributeTable $attributes = null,
    ) {
        $this->parser = new Parser();
        $this->attributes = $attributes ?? match (true) {
            is_file(self::DEFAULT_ATTRIBUTES) => AttributeTable::load(self::DEFAULT_ATTRIBUTES),
            is_file(self::ARCHICAD_ATTRIBUTES) => AttributeTable::load(self::ARCHICAD_ATTRIBUTES),
            is_file(self::NEUTRAL_ATTRIBUTES) => AttributeTable::load(self::NEUTRAL_ATTRIBUTES),
            default => AttributeTable::empty(),
        };
        $this->requests = $requests ?? new AttributeRequests($this->attributes, new DefaultRequests());
        $this->macros = MacroLibrary::empty();
    }

    public function useMacros(MacroLibrary $macros): void
    {
        $this->macros = $macros;
    }

    /**
     * @param array<string, float|string|array> $overrides parameter values (name → value)
     * @param list<float>|null $origin start transformation (e.g. doors/windows: wall system → upright)
     */
    /** Library part name of the object being run (REQUEST "NAME_OF_MACRO" / "NAME_OF_MAIN" in its macros). */
    public string $objectName = '';

    /** @var list<string> parent GUIDs of the object being run (meta "ancestry") */
    public array $ancestry = [];

    /** @var array<string, string> translations of _("…") (Storage\ObjectTexts, packages of Archicad 28+) */
    public array $texts = [];

    public function run(
        string $master,
        string $script,
        string $scriptType,
        ParameterSet $params,
        array $overrides = [],
        array $globals = [],
        bool $firstOccasion = true,
        ?array $origin = null,
    ): RunResult {
        $t0 = microtime(true);
        $result = new RunResult();
        // no 2D script: Archicad shows the drawn 2D symbol (Handbook 2.13); a script with comments only is a 2D script,
        // the symbol then appears only through FRAGMENT2 (confirmed in Archicad, 2026-10-10)
        if ($scriptType === '2d' && trim($script) === '' && $this->macros->symbol($this->objectName) !== []) {
            $script = 'FRAGMENT2 ALL, 0';
        }

        try {
            $program = $this->program($master, $script, $scriptType, '');
        } catch (GdlError $e) {
            $result->error = ['script' => $e->script, 'line' => $e->gdlLine, 'message' => $e->getMessage()];
            $result->ms = round((microtime(true) - $t0) * 1000, 1);
            return $result;
        }

        $globals = array_change_key_case($globals, CASE_UPPER) + [
            'GLOB_SCRIPT_TYPE' => (float) (self::SCRIPT_TYPES[$scriptType] ?? 0),
            'GLOB_CONTEXT' => (float) (self::CONTEXTS[$scriptType] ?? 0),
            'GLOB_MODPAR_NAME' => '',
            // Reference: 2 floor plan, 3 3D (4 section, 5 elevation …); dialog and parameter script are
            // assumed to be opened from the floor plan
            'GLOB_VIEW_TYPE' => $scriptType === '3d' ? 3.0 : 2.0,
            'GLOB_UI_BUTTON_ID' => 0.0,
        ];
        $rt = $this->interpreter($result, $params, $overrides, $globals, $scriptType, $firstOccasion);
        if ($origin !== null) {
            $rt->setBaseTransformation($origin);
        }
        $rt->run($program);

        $result->ms = round((microtime(true) - $t0) * 1000, 1);

        return $result;
    }

    /**
     * GDL that runs right after resources/context.gdl, in every script and macro — e.g. the wall
     * build-up chosen in the viewer (Service\WallPresets). Empty: the context alone.
     */
    public string $contextExtra = '';

    /** context → master → script as one program; $prefix names a macro in error messages. */
    private function program(string $master, string $script, string $scriptType, string $prefix): Program
    {
        $key = md5("$prefix|$scriptType|" . md5($master) . md5($script) . md5($this->contextExtra));
        if (isset($this->programs[$key])) {
            return $this->programs[$key];
        }
        $program = $this->parse($script, $prefix . $scriptType);
        if (trim($master) !== '') {
            $program = Program::concat($this->parse($master, $prefix . 'master'), $program);
        }
        if (trim($this->contextExtra) !== '') {
            $program = Program::concat($this->parse($this->contextExtra, 'context'), $program);
        }
        if ($this->contextFile !== null && is_file($this->contextFile)) {
            $program = Program::concat($this->parse((string) file_get_contents($this->contextFile), 'context'), $program);
        }

        return $this->programs[$key] = $program;
    }

    private function interpreter(RunResult $result, ParameterSet $params, array $overrides, array $globals, string $scriptType, bool $firstOccasion): Interpreter
    {
        $rt = new Interpreter($result, $this->locale, $this->requests, $this->attributes);
        $rt->objectName = $this->objectName;
        $rt->ancestry = $this->ancestry;
        $rt->texts = $this->texts;
        [$scalars, $arrays] = $this->parameterValues($params, $overrides);
        $rt->setVariables($scalars + $globals);
        $rt->setArrays($arrays);
        $rt->firstOccasion = $firstOccasion;
        $rt->paramNames = array_map(fn (array $d): string => strtoupper($d['name']), array_filter($params->definitions(), fn (array $d): bool => $d['value'] !== null));
        $rt->scriptType = $scriptType;
        $rt->globals = $globals;
        $rt->macroCall = $this->callMacro(...);
        $rt->libraryGlobal = $this->libraryGlobal(...);
        $rt->libraryText = $this->macros->text(...);
        // the script names the part that runs it: "Makro <name>: 2d" in a macro, else the object itself
        $rt->symbol = fn (string $script): array => $this->macros->symbol(
            preg_match('/^Makro (.+): \w+$/', $script, $m) === 1 ? (string) ($this->macros->find($m[1])['name'] ?? $m[1]) : $this->objectName);

        return $rt;
    }

    /** Answers for library global objects outside the imported libraries (resources/libraryglobals.json). */
    public const string LIBRARY_GLOBALS = __DIR__ . '/../../resources/libraryglobals.json';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $globalsTable = null;

    /**
     * LIBRARYGLOBAL: first the table (Graphisoft globals with chosen values), then the default value
     * of the parameter in the library global object itself if it is part of the library
     * (= its setting as long as nobody changed the Model View Options).
     */
    private function libraryGlobal(string $object, string $parameter): mixed
    {
        if ($this->globalsTable === null) {
            $raw = is_file(self::LIBRARY_GLOBALS) ? json_decode((string) file_get_contents(self::LIBRARY_GLOBALS), true) : [];
            $this->globalsTable = [];
            foreach (is_array($raw) ? $raw : [] as $obj => $params) {
                if (is_array($params)) {
                    $this->globalsTable[mb_strtolower((string) $obj)] = array_change_key_case($params, CASE_LOWER);
                }
            }
        }
        $v = $this->globalsTable[mb_strtolower($object)][mb_strtolower($parameter)] ?? null;
        if ($v !== null) {
            return is_string($v) ? $v : (float) $v;
        }
        $hit = $this->macros->find($object);
        $def = $hit === null ? null : $this->macros->parameters($hit['name'])->get($parameter);

        return $def['value'] ?? null;
    }

    /**
     * CALL: runs master + same-type script of the macro in its own variable and attribute
     * environment, starting in the caller's coordinate system (selfGDL CALL). Everything it
     * draws, writes or restricts goes into the caller's result.
     *
     * @param array<string, mixed> $all caller's parameters for PARAMETERS ALL (upper-case)
     * @param array<string, mixed> $named explicit name = value pairs (upper-case)
     * @param list<mixed>|null $ordered values in parameter-list order (null entry = DEFAULT)
     * @param list<float>|null $letters old form: A, B, C …
     * @return list<mixed>|null values of the macro's END v1, v2 …
     */
    private function callMacro(Interpreter $caller, string $name, array $all, array $named, ?array $ordered, ?array $letters, int $line): ?array
    {
        $hit = $this->macros->find($name);
        if ($hit === null) {
            $caller->warnOnce('macro:' . mb_strtolower($name), $line, "Makro \"$name\" nicht gefunden – übersprungen");
            return null;
        }
        if (!$hit['exact']) {
            $caller->warnOnce('macrocase:' . $name, $line, "Makro \"$name\" nur ohne Groß-/Kleinschreibung gefunden ({$hit['name']})");
        }
        if ($caller->macroDepth >= self::MACRO_DEPTH_LIMIT) {
            throw new GdlError('Makroaufrufe zu tief verschachtelt (' . self::MACRO_DEPTH_LIMIT . ')', $line);
        }
        $macro = $hit['name'];
        $params = $this->macros->parameters($macro);
        $defs = array_values(array_filter($params->definitions(), fn (array $d): bool => $d['value'] !== null));
        $known = array_flip(array_map(fn (array $d): string => strtoupper($d['name']), $defs));

        $overrides = [];
        if ($ordered !== null) {
            // ASSUMPTION: Title/Separator entries do not count as list positions — to be measured
            foreach ($ordered as $i => $v) {
                if ($v !== null && isset($defs[$i])) {
                    $overrides[strtoupper($defs[$i]['name'])] = $v;
                }
            }
        }
        if ($letters !== null) {
            foreach ($letters as $i => $v) {
                $letter = chr(65 + $i);
                if ($i < 26 && isset($known[$letter])) {
                    $overrides[$letter] = $v;
                } else {
                    $caller->warnOnce("macroletter:$macro:$i", $line, "Makro $macro: kein Parameter " . ($i < 26 ? $letter : '#' . ($i + 1)) . ' – Wert übersprungen');
                }
            }
        }
        // PARAMETERS ALL: only names the macro knows; explicit values override them
        $overrides = array_intersect_key($all, $known) + $overrides;
        foreach ($named as $k => $v) {
            if (isset($known[$k])) {
                $overrides[$k] = $v;
            } else {
                // GDL Reference: an error in Archicad — kept as a warning here (not measured)
                $caller->warnOnce("macroparam:$macro:$k", $line, "Makro $macro hat keinen Parameter $k");
            }
        }

        $program = $this->program($this->macros->script($macro, 'master'), $this->macros->script($macro, $caller->scriptType), $caller->scriptType, "Makro $macro: ");
        $rt = $this->interpreter($caller->result(), $params, $overrides, $caller->globals, $caller->scriptType, $caller->firstOccasion);
        $rt->macroDepth = $caller->macroDepth + 1;
        $rt->objectName = $macro;
        $rt->mainName = $caller->mainName !== '' ? $caller->mainName : $caller->objectName;
        $rt->setBaseTransformation($caller->transformation());
        $rt->runNested($program);

        return $rt->returned;
    }

    public function parse(string $source, string $scriptName): Program
    {
        $key = md5($scriptName . "\0" . $source);
        try {
            return $this->cache[$key] ??= $this->parser->parse($source, $scriptName);
        } catch (GdlError $e) {
            throw $e->script === '' ? $e->withScript($scriptName) : $e;
        }
    }

    /**
     * @return array{0: array<string, float|string>, 1: array<string, array{dims: array{0: int, 1: int}, data: array}>}
     */
    private function parameterValues(ParameterSet $params, array $overrides): array
    {
        $over = [];
        foreach ($overrides as $k => $v) {
            $over[strtoupper($k)] = $v;
        }
        $scalars = [];
        $arrays = [];
        foreach ($params->definitions() as $def) {
            if ($def['value'] === null) {
                continue;
            }
            $name = strtoupper($def['name']);
            $value = $over[$name] ?? $def['value'];
            if ($def['dims'] !== null) {
                // a passed array keeps its own size (measured, AC 27 compiler 2026-10-09: macro parameter declared
                // [1][2], CALL … pnts = x with x[3][2] → VARDIM1 3, VARDIM2 2 — GS reveal points through WallholeCut)
                $dims = $def['dims'];
                if (isset($over[$name]) && is_array($value) && $value !== [] && !Values::isDict($value)) {
                    $keys = array_filter(array_keys($value), 'is_int');
                    $inner = array_filter($value, 'is_array');
                    $n2 = 0;
                    foreach ($inner as $row) {
                        $n2 = max($n2, ...array_map('intval', array_keys($row) ?: [0]));
                    }
                    $dims = [$keys === [] ? $dims[0] : max($keys), $inner === [] ? 0 : $n2];
                }
                $arrays[$name] = ['dims' => $dims, 'data' => is_array($value) ? $value : $def['value']];
            } else {
                // a dictionary parameter keeps its value (also when sent back by the browser)
                $scalars[$name] = is_array($value) && !Values::isDict($value) ? $def['value'] : $value;
            }
        }

        return [$scalars, $arrays];
    }
}

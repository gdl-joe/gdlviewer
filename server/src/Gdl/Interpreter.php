<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use GdlWeb\Attributes\AttributeTable;

/**
 * Executes a Program. One instance per run.
 *
 * Semantics follow the Archicad 27 measurements in reference/BEFUNDE.md.
 */
final class Interpreter
{
    // generated geometry (Flexi-Tree, 2026-11-08: 93 633 bodies) needs far more than 5 M steps / 200 000 elements
    private const int OPS_LIMIT = 100_000_000;
    private const int ELEMENT_LIMIT = 5_000_000;
    private const int CALL_DEPTH_LIMIT = 1000;

    private const array TRANSFORMS = ['ADD', 'ADDX', 'ADDY', 'ADDZ', 'ROT', 'ROTX', 'ROTY', 'ROTZ', 'MUL', 'MULX', 'MULY', 'MULZ', 'ADD2', 'ROT2', 'MUL2', 'XFORM'];

    private const array ATTRIBUTE_COMMANDS = [
        'PEN' => 'pen', 'MATERIAL' => 'material', 'BUILDING_MATERIAL' => 'buildingMaterial', 'FILL' => 'fill',
        'LINE_TYPE' => 'lineType', 'LINE_PROPERTY' => 'lineProperty', 'RESOL' => 'resol', 'TOLER' => 'toler',
        'RADIUS' => 'radius', 'STYLE' => 'style', 'SHADOW' => 'shadow', 'MODEL' => 'model', 'DRAWINDEX' => 'drawIndex',
        // cut fill of following 3D elements: section window only (PROJECT2{3} up to AC 19, Reference 28)
        'SECT_FILL' => 'sectFill', 'SECT_ATTRS' => 'sectAttrs',
    ];

    /** Commands without effect in the viewer (light sources show only in renderings). */
    private const array NO_EFFECT = ['LIGHT', 'FILE_DEPENDENCE'];

    /** Recognised but not implemented yet → one warning per command. */
    private const array PENDING = [
        'DEFINE' => 'unbekannte Attributart', 'SET' => '—', 'STRING' => 'später', 'BREAKPOINT' => '—',
    ];

    private ?PolyOps\PolyOperations $polyOps = null;
    private int $polyLine = 0;

    /** @var array<string, mixed> scalars and dictionaries */
    private array $vars = [];

    /** @var array<string, array{fixed: ?array, data: array, n1: int, n2: int}> */
    private array $arrays = [];

    private array $stmts = [];
    private array $labels = [];
    private int $pc = 0;
    private ?int $nextPc = null;
    private bool $halted = false;
    /** @var list<int> */
    private array $callStack = [];
    /** @var list<array{for: int, var: string, end: float, step: float}> */
    private array $loops = [];

    /** @var list<array> transformation stack (each entry: matrix before the push) */
    private array $xstack = [];
    /** Current transformation, 3×4 row-major affine matrix. */
    private array $m = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];

    private array $attrs = ['pen' => 1.0, 'material' => 0.0, 'buildingMaterial' => 0.0, 'fill' => 0.0, 'lineType' => 1.0, 'resol' => 36.0];

    /** @var list<float|string> PUT/GET buffer */
    private array $buffer = [];

    /** @var array<int, array{name: string, sep: string, lines: list<string>}> */
    private array $channels = [];
    private int $nextChannel = 1;

    /** @var array<string, true> */
    private array $warned = [];

    /** PARAGRAPH being collected (until ENDPARAGRAPH), finished paragraphs and TEXTBLOCKs by upper-case name */
    private ?array $paragraph = null;
    private array $paragraphs = [];
    private array $textblocks = [];

    private string $script = '';

    private ?Functions $functions = null;

    /** Origin of DEL TOP: identity for an object, the caller's transformation for a macro. */
    private array $baseM = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];

    /**
     * CALL handler (set by Engine):
     * fn(Interpreter $caller, string $name, array $all, array $named, ?array $ordered, ?array $letters, int $line): ?list<mixed>
     */
    public ?\Closure $macroCall = null;

    /** LIBRARYGLOBAL answer (set by Engine): fn(string $object, string $parameter): mixed|null */
    public ?\Closure $libraryGlobal = null;

    /** Text file of the object's library by name (MacroLibrary::text) for OPEN("TEXT", …, "MODE=RO, LIBRARY"). */
    public ?\Closure $libraryText = null;

    /** Drawn 2D symbol of the library part that runs a script (set by Engine): fn(string $script): list<array> (Symbol2D) */
    public ?\Closure $symbol = null;

    /** @var list<string> upper-case names of this library part's parameters (for CALL … PARAMETERS ALL) */
    public array $paramNames = [];

    /** Run settings handed down to macros (script type, globals, nesting depth). */
    public string $scriptType = '';
    /** @var array<string, mixed> */
    public array $globals = [];
    public int $macroDepth = 0;

    /** Name of this library part, and of the main object when run as a macro ('' otherwise). */
    public string $objectName = '';
    public string $mainName = '';
    /** @var list<string> parent GUIDs of the library part (REQUEST "ANCESTRY_INFO") */
    public array $ancestry = [];

    /** @var array<string, string> translations of _("…") (Engine::$texts) */
    public array $texts = [];

    /** @var list<mixed>|null values of END v1, v2 … (returned to the caller of a macro) */
    public ?array $returned = null;

    /**
     * GROUP "name" … ENDGROUP (solid element operations): elements are collected instead of
     * output; m0 = transformation at GROUP. PLACEGROUP applies the transformations made since.
     *
     * @var array<string, array{m0: list<float>, el: list<array<string, mixed>>}>
     */
    private array $groups = [];
    private ?string $capture = null;
    /** @var list<array{0: ?string, 1: array, 2: array}> open GROUPs: [outer capture, matrix, stack] */
    private array $groupStack = [];
    private int $groupOps = 0;

    public function __construct(
        private readonly RunResult $result,
        private readonly Locale $locale = new Locale(),
        private readonly ?RequestHandler $requests = null,
        private readonly ?AttributeTable $attributes = null,
    ) {
    }

    public function attributes(): ?AttributeTable
    {
        return $this->attributes;
    }

    /** @param array<string, float|string> $vars initial scalar variables (upper-case names) */
    public function setVariables(array $vars): void
    {
        foreach ($vars as $k => $v) {
            $this->vars[strtoupper($k)] = $v;
        }
    }

    /** @param array<string, array{dims: array{0: int, 1: int}, data: array}> $arrays */
    public function setArrays(array $arrays): void
    {
        foreach ($arrays as $name => $a) {
            [$d1, $d2] = $a['dims'];
            // parameter arrays grow on write (a shower object writes past the declared size and runs in Archicad)
            $this->arrays[strtoupper($name)] = [
                'fixed' => null,
                'data' => $a['data'],
                'n1' => $d1,
                'n2' => $d2,
            ];
        }
    }

    public function run(Program $program): void
    {
        try {
            $this->loop($program);
        } catch (GdlError $e) {
            $this->result->error = ['script' => $e->script ?: $this->script, 'line' => $e->gdlLine, 'message' => $e->getMessage()];
        } finally {
            $this->flushFiles();
        }
    }

    /** Macro run: errors go up to the caller (an error in a macro is an error of the object). */
    public function runNested(Program $program): void
    {
        try {
            $this->loop($program);
        } catch (GdlError $e) {
            throw $e->script === '' ? $e->withScript($this->script) : $e;
        } finally {
            $this->flushFiles();
        }
    }

    private function loop(Program $program): void
    {
        $this->stmts = $program->stmts;
        $this->labels = $program->labels;
        $this->pc = 0;
        $count = count($this->stmts);
        while ($this->pc < $count && !$this->halted) {
            if (++$this->result->ops > self::OPS_LIMIT) {
                throw new GdlError('Ausführungslimit erreicht – mögliche Endlosschleife', $this->stmts[$this->pc]['line']);
            }
            $st = $this->stmts[$this->pc];
            $this->script = $st['script'];
            $this->nextPc = null;
            $this->exec($st);
            $this->pc = $this->nextPc ?? $this->pc + 1;
        }
    }

    public function result(): RunResult
    {
        return $this->result;
    }

    /** @return list<float> current transformation (3×4 row-major) */
    public function transformation(): array
    {
        return $this->m;
    }

    /** A macro starts in the caller's coordinate system; DEL TOP returns there. */
    public function setBaseTransformation(array $m): void
    {
        $this->m = $m;
        $this->baseM = $m;
    }

    // ------------------------------------------------------------------ statements

    private function exec(array $st): void
    {
        $line = $st['line'];
        switch ($st['t']) {
            case 'label':
            case 'endif':
                return;
            case 'assign':
                $this->assign($st['target'], $st['value'], $line);
                return;
            case 'ifblock':
                if (!Values::truthy($this->evaluate($st['cond'], $line))) {
                    $this->nextPc = isset($st['else']) ? $st['else'] + 1 : $st['end'] + 1;
                }
                return;
            case 'else':
                $this->nextPc = $st['end'] + 1;
                return;
            case 'if':
                $branch = Values::truthy($this->evaluate($st['cond'], $line)) ? $st['then'] : $st['elseBranch'];
                if ($branch !== null) {
                    $branch['script'] = $st['script'];
                    $this->exec($branch);
                }
                return;
            case 'for':
                $this->execFor($st, $line);
                return;
            case 'next':
                $this->execNext($st, $line);
                return;
            case 'while':
                if (!Values::truthy($this->evaluate($st['cond'], $line))) {
                    $this->nextPc = $st['end'] + 1;
                }
                return;
            case 'endwhile':
                $this->nextPc = $st['while'];
                return;
            case 'do':
            case 'repeat':
                return;
            case 'dowhile':
                if (Values::truthy($this->evaluate($st['cond'], $line))) {
                    $this->nextPc = $st['do'] + 1;
                }
                return;
            case 'until':
                if (!Values::truthy($this->evaluate($st['cond'], $line))) {
                    $this->nextPc = $st['repeat'] + 1;
                }
                return;
            case 'goto':
                $this->nextPc = $this->label($this->evaluate($st['target'], $line), $line);
                return;
            case 'gosub':
                if (count($this->callStack) >= self::CALL_DEPTH_LIMIT) {
                    throw new GdlError('GOSUB-Verschachtelung zu tief', $line);
                }
                $target = $this->label($this->evaluate($st['target'], $line), $line);
                $this->callStack[] = $this->pc + 1;
                $this->nextPc = $target;
                return;
            case 'return':
                if ($this->callStack === []) {
                    throw new GdlError('RETURN ohne GOSUB', $line);
                }
                $this->nextPc = array_pop($this->callStack);
                return;
            case 'end':
                if (($st['values'] ?? []) !== []) {
                    $this->returned = $this->returnValues($st['values'], $line);
                }
                $this->halted = true;
                return;
            case 'call':
                $this->callMacro($st, $line);
                return;
            case 'dict':
                foreach ($st['names'] as $name) {
                    $this->vars[$name] = Values::newDict();
                }
                return;
            case 'dim':
                foreach ($st['arrays'] as $a) {
                    $this->dim($a['name'], $a['dims'], $line);
                }
                return;
            case 'parameters':
                // selfGDL: PARAMETERS writes to the parameter list only — the running
                // script keeps the old value ("C = 2.5 : PARAMETERS C = C" idiom).
                foreach ($st['assigns'] as $as) {
                    $this->parameterWrite($as['target'], $as['value'], $line);
                }
                return;
            case 'values':
                $this->values($st, $line);
                return;
            case 'defstyle':
                $name = $this->evaluate($st['name'], $line);
                $a = $this->evalArgs($st['args'], $line);
                $two = $st['suffix'] === 2;
                $this->result->styles[strtoupper((string) $name)] = [
                    'font' => is_string($a[0] ?? null) ? $a[0] : 'Arial',
                    'size' => (float) ($a[1] ?? 2.5),
                    'anchor' => $two ? 1 : (int) ($a[2] ?? 1),
                    'face' => (int) ($two ? ($a[2] ?? 0) : ($a[3] ?? 0)),
                ];
                return;
            case 'define':
                // DEFINE MATERIAL/TEXTURE/FILL…/LINE_TYPE…: an inline attribute with a negative index
                $params = [];
                foreach ($st['params'] as $as) {
                    $params[strtoupper((string) ($as['target']['name'] ?? ''))] = $this->evaluate($as['value'], $line);
                }
                $based = $st['basedOn'] !== null ? (string) $this->evaluate($st['basedOn'], $line) : null;
                $args = $this->evalArgs($st['args'], $line);
                if ($st['kind'] === 'TEXTURE' && isset($args[0])) {
                    // a picture index addresses the picture of the library part that runs the script
                    $args[0] = PictureRef::qualify($args[0], $this->script);
                }
                InlineAttributes::define($this->result->defined, $st['kind'], (string) $this->evaluate($st['name'], $line), $args, $params, $based, $this->attributes);
                return;
            case 'lock':
            case 'hide':
                $this->lockOrHide($st, $line);
                return;
            case 'cmd':
                $this->command($st, $line);
                return;
        }
        throw new GdlError('Interner Fehler: unbekannte Anweisung ' . $st['t'], $line);
    }

    // ------------------------------------------------------------------ macros

    private function callMacro(array $st, int $line): void
    {
        $name = Values::str($this->evaluate($st['name'], $line), $line);
        // PARAMETERS ALL: the caller's parameters with their current values; explicit values win
        // ASSUMPTION (GDL Reference vs. GDL Handbook footnote): current values, not list values
        $all = [];
        if ($st['all']) {
            foreach ($this->paramNames as $p) {
                if (isset($this->arrays[$p])) {
                    $all[$p] = $this->arrays[$p]['data'];
                } elseif (array_key_exists($p, $this->vars)) {
                    $all[$p] = $this->vars[$p];
                }
            }
        }
        $named = [];
        foreach ($st['named'] as $a) {
            $named[$a['name']] = $this->argumentValue($a['value'], $line);
        }
        // PARAMETERS v1, DEFAULT, … (values without names, old selfGDL form): AC 27 stops with
        // "Missing parameter name(s)" (measured with LP_XMLConverter -checkall, 2026-10-08)
        if ($st['ordered'] !== null) {
            throw new GdlError('Fehlende Parameternamen: PARAMETERS braucht name = wert', $line);
        }
        $ordered = null;
        $letters = $st['letters'] === null ? null : array_map(fn ($n) => Values::num($this->evaluate($n, $line), $line), $st['letters']);

        if ($this->macroCall === null) {
            $this->warnOnce('macro:' . mb_strtolower($name), $line, "Makro \"$name\" nicht verfügbar – übersprungen");
            $returned = null;
        } else {
            $returned = ($this->macroCall)($this, $name, $all, $named, $ordered, $letters, $line);
        }
        if ($st['returned'] !== []) {
            $this->assignReturned($st['returned'], $returned ?? [], $line);
        }
    }

    /** Value of a CALL argument: whole arrays are passed as arrays. */
    private function argumentValue(array $node, int $line): mixed
    {
        if ($node['k'] === 'var' && $node['idx'] === [] && !isset($node['path']) && isset($this->arrays[$node['name']])) {
            return $this->arrays[$node['name']]['data'];
        }

        return $this->evaluate($node, $line);
    }

    /** END v1, v2 …: arrays are returned element by element, row by row (selfGDL END). */
    private function returnValues(array $nodes, int $line): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $v = $this->argumentValue($n, $line);
            if (is_array($v) && !Values::isDict($v)) {
                array_push($out, ...$this->flatten(self::sortedRows($v)));
            } else {
                $out[] = $v;
            }
        }

        return $out;
    }

    private static function sortedRows(array $data): array
    {
        ksort($data);
        foreach ($data as &$row) {
            if (is_array($row) && !Values::isDict($row)) {
                ksort($row);
            }
        }

        return $data;
    }

    /**
     * RETURNED_PARAMETERS r1, r2 …: values in order; a dynamic array takes all remaining
     * values; surplus variables become 0 (GDL Reference CALL).
     */
    private function assignReturned(array $targets, array $values, int $line): void
    {
        $i = 0;
        foreach ($targets as $t) {
            $arr = ($t['idx'] === [] && !isset($t['path'])) ? ($this->arrays[$t['name']] ?? null) : null;
            if ($arr !== null && $arr['fixed'] === null) {
                $rest = array_slice($values, $i);
                // measured (AC 27 compiler, 2026-10-09): nothing returned → the array stays as it was
                // (a door library sets "noPages" before the CALL); values returned → they replace it
                if ($rest === []) {
                    return;
                }
                $this->arrays[$t['name']]['data'] = [];
                $this->arrays[$t['name']]['n1'] = 0;
                $this->arrays[$t['name']]['n2'] = 0;
                $rank2 = ($arr['rank'] ?? 1) === 2;
                foreach ($rest as $k => $v) {
                    $this->setElement($t['name'], $rank2 ? [1, $k + 1] : [$k + 1], $v, $line);
                }
                return;
            }
            if ($arr !== null) {
                // fixed array: as many values as it holds, row by row (measured, AC 27 compiler 2026-10-09:
                // t[3] ← 1, 2, 3 then the next target; m[2][2] ← 11, 12, 21, 22) — GS RevealGeometry → iRevealPointsIdx[20]
                $n1 = (int) ($arr['fixed'][0] ?? 0);
                $n2 = (int) ($arr['fixed'][1] ?? 0);
                for ($r = 1; $r <= $n1; $r++) {
                    for ($c = 1; $c <= max(1, $n2); $c++) {
                        if (!array_key_exists($i, $values)) {
                            continue 3;
                        }
                        $this->setElement($t['name'], $n2 > 0 ? [$r, $c] : [$r], $values[$i++], $line);
                    }
                }
                continue;
            }
            $v = $values[$i++] ?? 0.0;
            if (isset($t['path'])) {
                $this->writePath($t, $v, $line);
            } elseif (is_array($v) && Values::isDict($v) && $t['idx'] === []) {
                $this->vars[$t['name']] = $v; // dictionary returned as a whole
            } elseif (is_array($v) && Values::isDict($v)) {
                $this->setElement($t['name'], $this->indices($t['idx'], $line), $v, $line);
            } else {
                $this->store($t, $v, $line);
            }
        }
    }

    private function execFor(array $st, int $line): void
    {
        $start = Values::num($this->evaluate($st['start'], $line), $line);
        $end = Values::num($this->evaluate($st['endv'], $line), $line);
        $step = $st['step'] === null ? 1.0 : Values::num($this->evaluate($st['step'], $line), $line);
        if ($step == 0.0) {
            throw new GdlError('FOR: STEP darf nicht 0 sein', $line);
        }
        $this->vars[$st['var']] = $start;
        // drop a stale frame of the same loop (re-entry via GOTO)
        $this->loops = array_values(array_filter($this->loops, fn ($f) => $f['for'] !== $this->pc));
        if (($step > 0 && $start > $end) || ($step < 0 && $start < $end)) {
            $this->nextPc = $st['next'] + 1;
            return;
        }
        $this->loops[] = ['for' => $this->pc, 'var' => $st['var'], 'end' => $end, 'step' => $step];
    }

    private function execNext(array $st, int $line): void
    {
        while ($this->loops !== [] && end($this->loops)['for'] !== $st['for']) {
            array_pop($this->loops);
        }
        if ($this->loops === []) {
            $this->warnOnce('next:' . $st['for'], $line, 'NEXT ohne aktives FOR – ignoriert');
            return;
        }
        $f = end($this->loops);
        $v = Values::num($this->vars[$f['var']] ?? 0.0, $line) + $f['step'];
        $this->vars[$f['var']] = $v;
        if (($f['step'] > 0 && $v <= $f['end']) || ($f['step'] < 0 && $v >= $f['end'])) {
            $this->nextPc = $f['for'] + 1;
        } else {
            array_pop($this->loops);
        }
    }

    private function label(float|string $target, int $line): int
    {
        $key = Lexer::labelKey($target);
        if (!isset($this->labels[$key])) {
            throw new GdlError('Sprungmarke ' . (is_string($target) ? "\"$target\"" : (string) $target) . ' nicht gefunden', $line);
        }

        return $this->labels[$key];
    }

    // ------------------------------------------------------------------ variables & arrays

    private function assign(array $target, array $valueNode, int $line): void
    {
        $name = $target['name'];
        $wholeArray = $valueNode['k'] === 'var' && $valueNode['idx'] === [] && !isset($valueNode['path']) && isset($this->arrays[$valueNode['name']]);
        // a whole array into a dictionary: d.list = b (Graphisoft macros of Archicad 28+, Objects_MVOSettings) — as a
        // list from index 1, elements never written are 0 as when read from the array
        if ($wholeArray && isset($target['path'])) {
            $this->writePath($target, self::arrayAsList($this->arrays[$valueNode['name']]), $line);
            return;
        }
        // whole-array copy: a = b
        if ($target['idx'] === [] && $wholeArray) {
            $src = $this->arrays[$valueNode['name']];
            $dst = $this->arrays[$name] ?? null;
            // measured (AC 27 compiler run, 2026-10-09): a dynamic target takes contents and size but stays
            // dynamic and may grow again (selfGDL tip "ecken = setDIM2" for PolyOperations); a fixed target
            // of another size is an error
            if ($dst !== null && $dst['fixed'] === null) {
                $src['fixed'] = null;
                $src['rank'] = $dst['rank'] ?? ($src['rank'] ?? 1);
                $this->arrays[$name] = $src;
                return;
            }
            if ($dst !== null && [$dst['n1'], $dst['n2']] !== [$src['n1'], $src['n2']]) {
                throw new GdlError("Inkompatible Array-Dimensionen: $name = {$valueNode['name']}", $line);
            }
            $this->arrays[$name] = $src;
            return;
        }
        $value = $this->evaluate($valueNode, $line);
        if (isset($target['path'])) {
            $this->writePath($target, $value, $line);
            return;
        }
        if ($target['idx'] === []) {
            if (isset($this->arrays[$name])) {
                throw new GdlError("Array $name ohne Index verwendet", $line);
            }
            $this->vars[$name] = $value;
            return;
        }
        $idx = [];
        foreach ($target['idx'] as $n) {
            $idx[] = (int) round(Values::num($this->evaluate($n, $line), $line));
        }
        $this->setElement($name, $idx, $value, $line);
    }

    /**
     * Contents of an array as a dictionary keeps them: [1 => …, 2 => …], rows as such lists again.
     *
     * @param array{n1: int, n2: int, rank?: int, data: array} $a
     * @return array<int, mixed>
     */
    private static function arrayAsList(array $a): array
    {
        $out = [];
        for ($i = 1; $i <= $a['n1']; $i++) {
            if (($a['rank'] ?? 1) > 1 || is_array($a['data'][$i] ?? null)) {
                $row = [];
                for ($j = 1; $j <= $a['n2']; $j++) {
                    $row[$j] = $a['data'][$i][$j] ?? 0.0;
                }
                $out[$i] = $row;
            } else {
                $out[$i] = $a['data'][$i] ?? 0.0;
            }
        }

        return $out;
    }

    private function dim(string $name, array $dimNodes, int $line): void
    {
        $fixed = [];
        $dynamic = false;
        foreach ($dimNodes as $node) {
            if ($node === null) {
                $dynamic = true;
            } else {
                $fixed[] = (int) round(Values::num($this->evaluate($node, $line), $line));
            }
        }
        $this->arrays[$name] = [
            'fixed' => $dynamic ? null : $fixed,
            'rank' => count($dimNodes),
            'data' => [],
            'n1' => $dynamic ? 0 : ($fixed[0] ?? 0),
            'n2' => $dynamic ? 0 : ($fixed[1] ?? 0),
        ];
    }

    private function setElement(string $name, array $idx, mixed $value, int $line): void
    {
        if (!isset($this->arrays[$name])) {
            throw new GdlError("$name ist kein Array (DIM fehlt)", $line);
        }
        $a = &$this->arrays[$name];
        $this->checkIndex($name, $a, $idx, $line, true);
        if (count($idx) === 1) {
            $a['data'][$idx[0]] = $value;
        } else {
            $a['data'][$idx[0]][$idx[1]] = $value;
        }
        if ($a['fixed'] === null) {
            $a['n1'] = max($a['n1'], $idx[0]);
            if (count($idx) > 1) {
                $a['n2'] = max($a['n2'], $idx[1]);
            }
        }
    }

    private function getElement(string $name, array $idx, int $line): mixed
    {
        if (!isset($this->arrays[$name])) {
            // GDL allows indexing a string variable? Not in Archicad 27 → error.
            throw new GdlError("$name ist kein Array", $line);
        }
        $a = $this->arrays[$name];
        $this->checkIndex($name, $a, $idx, $line, false);
        if ($a['fixed'] === null && ($idx[0] > $a['n1'] || (count($idx) > 1 && $idx[1] > $a['n2']))) {
            $this->warnOnce('arr-range:' . $name, $line, "Array-Index größer als die Array-Dimension: {$name}[" . implode('][', $idx) . ']');
            return 0.0;
        }
        $v = count($idx) === 1 ? ($a['data'][$idx[0]] ?? null) : ($a['data'][$idx[0]][$idx[1]] ?? null);
        if ($v === null || (is_array($v) && !Values::isDict($v))) {
            $this->warnOnce('uninit-arr:' . $name, $line, "Nicht initialisiertes Array-Element {$name}[" . implode('][', $idx) . ']');
            return 0.0;
        }

        return $v;
    }

    private function checkIndex(string $name, array $a, array $idx, int $line, bool $write): void
    {
        foreach ($idx as $i) {
            if ($i < 1) {
                throw new GdlError("Array-Index außerhalb des Bereichs: {$name}[$i]", $line);
            }
        }
        if ($a['fixed'] !== null) {
            foreach ($idx as $k => $i) {
                $limit = $a['fixed'][$k] ?? null;
                if ($limit !== null && $limit > 0 && $i > $limit) {
                    throw new GdlError("Array-Index außerhalb des Bereichs: {$name}[" . implode('][', $idx) . ']', $line);
                }
            }
        }
        // dynamic arrays: reading past the size is only a warning, the value is uninitialised (measured
        // with the AC 27 compiler: "Index value greater than array dimension" as warning); fixed DIM → error
        // (see readElement)
    }

    private function parameterWrite(array $target, array $valueNode, int $line): void
    {
        $name = $target['name'];
        if ($target['idx'] === [] && $valueNode['k'] === 'var' && $valueNode['idx'] === [] && isset($this->arrays[$valueNode['name']])) {
            $this->result->paramChanges[$name] = $this->arrays[$valueNode['name']]['data'];
            return;
        }
        $value = $this->evaluate($valueNode, $line);
        if ($target['idx'] === []) {
            $this->result->paramChanges[$name] = $value;
            return;
        }
        // single array element: start from the pending or current array
        $data = $this->result->paramChanges[$name] ?? ($this->arrays[$name]['data'] ?? []);
        $idx = $this->indices($target['idx'], $line);
        if (count($idx) === 1) {
            $data[$idx[0]] = $value;
        } else {
            $data[$idx[0]][$idx[1]] = $value;
        }
        $this->result->paramChanges[$name] = $data;
    }

    private function values(array $st, int $line): void
    {
        $name = strtoupper(Values::str($this->evaluate($st['name'], $line), $line));
        $def = ['two' => $st['two'], 'values' => [], 'descriptions' => [], 'ranges' => [], 'custom' => false];
        $plain = [];
        foreach ($st['items'] as $item) {
            switch ($item['kind']) {
                case 'custom':
                    $def['custom'] = true;
                    break;
                case 'mask':
                    $def['mask'] = $this->evaluate($item['expr'], $line);
                    break;
                case 'range':
                    $num = fn (?array $n) => $n === null ? null : Values::num($this->evaluate($n, $line), $line);
                    $def['ranges'][] = [
                        'lo' => $num($item['lo']), 'loIncl' => $item['loIncl'],
                        'hi' => $num($item['hi']), 'hiIncl' => $item['hiIncl'],
                        'stepStart' => $num($item['stepStart']), 'step' => $num($item['step']),
                    ];
                    break;
                default:
                    $node = $item['expr'];
                    // a whole array contributes all its elements (VALUES "x" arr / VALUES{2} "x" vals, texts)
                    if ($node['k'] === 'var' && $node['idx'] === [] && !isset($node['path']) && isset($this->arrays[$node['name']])) {
                        $plain[] = array_values($this->arrays[$node['name']]['data']);
                    } elseif ($node['k'] === 'call' && ($node['name'] === 'GET' || $node['name'] === 'USE')) {
                        // VALUES "x" GET(NSP): all n values of the buffer, as in a command's arguments
                        $plain[] = $this->evalArgs([$node], $line);
                    } else {
                        $plain[] = $this->evaluate($node, $line);
                    }
            }
        }
        if ($st['two']) {
            if (count($plain) === 2 && is_array($plain[0]) && is_array($plain[1])) {
                $def['values'] = $plain[0];
                $def['descriptions'] = array_slice($plain[1], 0, count($plain[0]));
            } else {
                $flat = $this->flatten($plain);
                for ($i = 0; $i + 1 < count($flat); $i += 2) {
                    $def['values'][] = $flat[$i];
                    $def['descriptions'][] = (string) $flat[$i + 1];
                }
            }
        } else {
            $def['values'] = $this->flatten($plain);
        }
        $this->result->values[$name] = $def;
    }

    private function lockOrHide(array $st, int $line): void
    {
        $names = array_map(
            fn ($v) => strtoupper(Values::str($v, $line)),
            $this->flatten($this->evalArgs($st['names'], $line)),
        );
        if ($st['t'] === 'lock') {
            if ($st['all']) {
                $this->result->lockAllExcept = $names;
            } else {
                foreach ($names as $n) {
                    $this->result->locked[$n] = true;
                }
            }
        } elseif ($st['all']) {
            $this->result->hideAllExcept = $names;
        } else {
            foreach ($names as $n) {
                $this->result->hidden[$n] = true;
            }
        }
    }

    private function flatten(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (is_array($v) && !Values::isDict($v)) {
                array_push($out, ...$this->flatten(array_values($v)));
            } else {
                $out[] = $v;
            }
        }

        return $out;
    }

    /** PARVALUE_DESCRIPTION("name"): VALUES{2} text of the parameter's current value. */
    public function parvalueDescription(string $name, int $line): string
    {
        $upper = strtoupper($name);
        $def = $this->result->values[$upper] ?? null;
        if ($def === null || !$def['two']) {
            return '';
        }
        $current = $this->vars[$upper] ?? null;
        foreach ($def['values'] as $i => $v) {
            if ($current !== null && !is_array($current) && Values::compare($v, $current, '=', $line) === 1.0) {
                return $def['descriptions'][$i] ?? '';
            }
        }

        return '';
    }

    /** APPLICATION_QUERY("parameter_script", "firstoccasion_in_progress"): set by the runner. */
    public bool $firstOccasion = true;

    /** @return list<int> */
    private function indices(array $nodes, int $line): array
    {
        $idx = [];
        foreach ($nodes as $i) {
            $idx[] = (int) round(Values::num($this->evaluate($i, $line), $line));
        }

        return $idx;
    }

    /** Follow .key[idx] segments of a dictionary path. */
    private function readPath(mixed $v, array $path, string $base, int $line): mixed
    {
        $where = $base;
        foreach ($path as $seg) {
            if (!Values::isDict($v)) {
                throw new GdlError("$where ist kein Dictionary", $line);
            }
            $where .= '.' . $seg['key'];
            if (!array_key_exists($seg['key'], $v)) {
                throw new GdlError("Schlüssel $where existiert nicht", $line);
            }
            $v = $v[$seg['key']];
            foreach ($this->indices($seg['idx'], $line) as $i) {
                if (!is_array($v) || Values::isDict($v) || !array_key_exists($i, $v)) {
                    throw new GdlError("$where" . "[$i] existiert nicht", $line);
                }
                $v = $v[$i];
                $where .= "[$i]";
            }
        }

        return $v;
    }

    /** Assign to a.b[i].c — intermediate dictionaries and lists are created on demand. */
    private function writePath(array $target, mixed $value, int $line): void
    {
        $name = $target['name'];
        if ($target['idx'] === []) {
            if (!isset($this->vars[$name]) || !Values::isDict($this->vars[$name])) {
                $this->vars[$name] = Values::newDict();
            }
            $ref = &$this->vars[$name];
        } else {
            $idx = $this->indices($target['idx'], $line);
            if (!isset($this->arrays[$name])) {
                throw new GdlError("$name ist kein Array", $line);
            }
            $this->checkIndex($name, $this->arrays[$name], $idx, $line, true);
            $ref = &$this->arrays[$name]['data'];
            foreach ($idx as $i) {
                $ref = &$ref[$i];
            }
            if (!Values::isDict($ref)) {
                $ref = Values::newDict();
            }
        }
        $last = count($target['path']) - 1;
        foreach ($target['path'] as $k => $seg) {
            if (!Values::isDict($ref)) {
                $ref = Values::newDict();
            }
            $ref = &$ref[$seg['key']];
            $idx = $this->indices($seg['idx'], $line);
            foreach ($idx as $i) {
                if (!is_array($ref) || Values::isDict($ref)) {
                    $ref = [];
                }
                $ref = &$ref[$i];
            }
            if ($k < $last && !Values::isDict($ref)) {
                $ref = Values::newDict();
            }
        }
        $ref = $value;
        unset($ref);
    }

    /** HASKEY(a.b.c) */
    public function hasPath(array $node, int $line): bool
    {
        if ($node['k'] !== 'var' || !isset($node['path'])) {
            throw new GdlError('HASKEY: Dictionary-Pfad erwartet', $line);
        }
        try {
            $this->evaluate($node, $line);
            return true;
        } catch (GdlError) {
            return false;
        }
    }

    /** REMOVEKEY(a.b.c) */
    public function removePath(array $node, int $line): void
    {
        if ($node['k'] !== 'var' || !isset($node['path']) || $node['idx'] !== []) {
            throw new GdlError('REMOVEKEY: Dictionary-Pfad erwartet', $line);
        }
        $path = $node['path'];
        $lastSeg = array_pop($path);
        if (!isset($this->vars[$node['name']])) {
            return;
        }
        $ref = &$this->vars[$node['name']];
        foreach ($path as $seg) {
            if (!Values::isDict($ref) || !array_key_exists($seg['key'], $ref)) {
                return;
            }
            $ref = &$ref[$seg['key']];
            foreach ($this->indices($seg['idx'], $line) as $i) {
                $ref = &$ref[$i];
            }
        }
        if (Values::isDict($ref) && $lastSeg['idx'] === []) {
            unset($ref[$lastSeg['key']]);
        }
        unset($ref);
    }

    private function getVar(string $name, int $line): mixed
    {
        if (array_key_exists($name, $this->vars)) {
            return $this->vars[$name];
        }
        if (isset($this->arrays[$name])) {
            throw new GdlError("Array $name ohne Index verwendet", $line);
        }
        switch ($name) {
            case 'PI':
                return M_PI;
            // button kinds of UI_BUTTON / UI_PICT_BUTTON
            case 'UI_PREV':
            case 'UI_NEXT':
            case 'UI_FUNCTION':
            case 'UI_LINK':
                return $name;
            case 'NSP':
                return (float) count($this->buffer);
        }
        $this->warnOnce('uninit:' . $name, $line, "Nicht initialisierte Variable $name");

        return 0.0;
    }

    // ------------------------------------------------------------------ expressions

    private function evaluate(array $n, int $line): mixed
    {
        switch ($n['k']) {
            case 'num':
            case 'str':
                return $n['v'];
            case 'var':
                if ($n['idx'] === []) {
                    $v = $this->getVar($n['name'], $line);
                } else {
                    $v = $this->getElement($n['name'], $this->indices($n['idx'], $line), $line);
                }
                return isset($n['path']) ? $this->readPath($v, $n['path'], $n['name'], $line) : $v;
            case 'un':
                $a = $this->evaluate($n['a'], $line);
                return $n['op'] === '-' ? -Values::num($a, $line) : Values::bool(!Values::truthy($a));
            case 'bin':
                return $this->binary($n, $line);
            case 'call':
                return ($this->functions ??= new Functions($this, $this->locale))->call($n, $line);
        }
        throw new GdlError('Interner Fehler: unbekannter Ausdruck', $line);
    }

    private function binary(array $n, int $line): mixed
    {
        $op = $n['op'];
        $a = $this->evaluate($n['a'], $line);
        // AND / OR evaluate both sides (GDL has no short-circuit evaluation)
        $b = $this->evaluate($n['b'], $line);
        switch ($op) {
            case '+':
                if (is_string($a) || is_string($b)) {
                    return Values::str($a, $line) . Values::str($b, $line);
                }
                return $a + $b;
            case '-':
                return Values::num($a, $line) - Values::num($b, $line);
            case '*':
                return Values::num($a, $line) * Values::num($b, $line);
            case '/':
                $d = Values::num($b, $line);
                if ($d == 0.0) {
                    throw new GdlError('Division durch Null', $line);
                }
                return Values::num($a, $line) / $d;
            case '%':
                $d = Values::num($b, $line);
                if ($d == 0.0) {
                    throw new GdlError('Division durch Null (MOD)', $line);
                }
                return fmod(Values::num($a, $line), $d);
            case '^':
                return Values::num($a, $line) ** Values::num($b, $line);
            case 'AND':
                return Values::bool(Values::truthy($a) && Values::truthy($b));
            case 'OR':
                return Values::bool(Values::truthy($a) || Values::truthy($b));
            case 'EXOR':
                return Values::bool(Values::truthy($a) !== Values::truthy($b));
            default:
                return Values::compare($a, $b, $op, $line);
        }
    }

    // ------------------------------------------------------------------ API for Functions

    /** Evaluate an argument list, expanding GET(n) / USE(n) into n values. */
    /** @return list<float|string|array> */
    public function evalArgs(array $nodes, int $line): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node['k'] === 'call' && ($node['name'] === 'GET' || $node['name'] === 'USE')) {
                $count = (int) round(Values::num($this->evaluate($node['args'][0] ?? ['k' => 'num', 'v' => 0.0], $line), $line));
                array_push($out, ...$this->takeBuffer($count, $node['name'] === 'GET', $line));
                continue;
            }
            // a whole array as argument (e.g. picture/value lists of UI_INFIELD{3})
            if ($node['k'] === 'var' && $node['idx'] === [] && isset($this->arrays[$node['name']]) && !array_key_exists($node['name'], $this->vars)) {
                $out[] = $this->arrays[$node['name']]['data'];
                continue;
            }
            $out[] = $this->evaluate($node, $line);
        }

        return $out;
    }

    public function evalNode(array $node, int $line): mixed
    {
        return $this->evaluate($node, $line);
    }

    /** @return list<float|string> */
    public function takeBuffer(int $count, bool $remove, int $line): array
    {
        if ($count > count($this->buffer)) {
            throw new GdlError("GET/USE: nur " . count($this->buffer) . " Werte im Puffer, $count angefordert", $line);
        }
        $values = array_slice($this->buffer, 0, $count);
        if ($remove) {
            $this->buffer = array_slice($this->buffer, $count);
        }

        return $values;
    }

    /** Write a value into a variable or array element node (REQUEST/INPUT/SPLIT outputs). */
    public function store(array $node, mixed $value, int $line): void
    {
        if ($node['k'] !== 'var') {
            throw new GdlError('Variable als Rückgabeparameter erwartet', $line);
        }
        if (is_array($value)) {
            // dynamic array output (e.g. REQUEST returning a list)
            $this->arrays[$node['name']] = ['fixed' => null, 'data' => [], 'n1' => 0, 'n2' => 0];
            foreach (array_values($value) as $i => $v) {
                $this->setElement($node['name'], [$i + 1], $v, $line);
            }
            return;
        }
        if ($node['idx'] === []) {
            $this->vars[$node['name']] = $value;
            return;
        }
        $idx = [];
        foreach ($node['idx'] as $i) {
            $idx[] = (int) round(Values::num($this->evaluate($i, $line), $line));
        }
        $this->setElement($node['name'], $idx, $value, $line);
    }

    /** @return array{fixed: ?array, data: array, n1: int, n2: int}|null */
    public function arrayInfo(string $name): ?array
    {
        return $this->arrays[$name] ?? null;
    }

    public function transformDepth(): int
    {
        return count($this->xstack);
    }

    /** PolyOperations add-on (INITADDONSCOPE / PREPAREFUNCTION / CALLFUNCTION / CLOSEADDONSCOPE). */
    public function polyOps(int $line): PolyOps\PolyOperations
    {
        $this->polyLine = $line;

        return $this->polyOps ??= new PolyOps\PolyOperations(fn (string $key, string $message) => $this->warnOnce('polyops:' . $key, $this->polyLine, $message));
    }

    public function requests(): ?RequestHandler
    {
        return $this->requests;
    }

    public function openChannel(string $addon, string $name, string $params, int $line): float
    {
        $addon = strtoupper($addon);
        if ($addon !== 'TEXT' && $addon !== 'DATA') {
            $this->warnOnce('open:' . $addon, $line, "OPEN: Add-On \"$addon\" wird nicht unterstützt");
            return 0.0;
        }
        $mode = preg_match('/MODE\s*=\s*(\w+)/i', $params, $m) === 1 ? strtoupper($m[1]) : 'RO';
        $sep = "\t";
        if (preg_match("/SEPARATOR\s*=\s*'([^']*)'/i", $params, $m) === 1) {
            $sep = $m[1] === '\\t' ? "\t" : $m[1];
        }
        if ($mode === 'RO') {
            // reading only from the object's library (selfGDL TEXT OPEN: LIBRARY = "the file must be in the loaded
            // library"); the Archicad data folder, FULLPATH and DIALOG would be files of the server — never
            $text = $addon === 'TEXT' && preg_match('/\bLIBRARY\b/i', $params) === 1 && $this->libraryText !== null ? ($this->libraryText)($name) : null;
            if ($text === null) {
                $this->warnOnce('open-ro:' . $name, $line, preg_match('/\bLIBRARY\b/i', $params) === 1
                    ? "OPEN: \"$name\" ist nicht in der Bibliothek" : "OPEN: Lesen von \"$name\" wird nur aus der Bibliothek unterstützt (LIBRARY)");
                return 0.0;
            }
            $rows = preg_split('/\r\n|\n|\r/', (string) preg_replace('/^\x{FEFF}/u', '', $text)) ?: [];
            while ($rows !== [] && trim((string) end($rows)) === '') {
                array_pop($rows);
            }
            $ch = $this->nextChannel++;
            $this->channels[$ch] = ['name' => $name, 'sep' => $sep, 'lines' => [], 'read' => $rows];

            return (float) $ch;
        }
        $ch = $this->nextChannel++;
        $this->channels[$ch] = ['name' => $name, 'sep' => $sep, 'lines' => []];

        return (float) $ch;
    }

    public function warnOnce(string $key, int $line, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }
        $this->warned[$key] = true;
        $this->result->warnings[] = ['script' => $this->script, 'line' => $line, 'message' => $message];
    }

    // ------------------------------------------------------------------ commands

    private function command(array $st, int $line): void
    {
        $name = $st['name'];

        if (in_array($name, self::NO_EFFECT, true)) {
            return;
        }
        if ($st['args'] === null) {
            $why = self::PENDING[$name] ?? null;
            $this->warnOnce('cmd:' . $name, $line, $why !== null
                ? "Befehl $name wird noch nicht unterstützt ($why) – ignoriert"
                : "Unbekannter oder noch nicht unterstützter Befehl $name – ignoriert");
            if ($why === null) {
                // passed on so that the view it belongs to lists it as "Befehl unbekannt" (3D, floor plan, dialog)
                $this->result->elements[] = ['cmd' => $name, 'suffix' => $st['suffix'], 'unknown' => true, 'args' => [],
                    'm' => $this->m, 'attrs' => $this->attrs, 'script' => $this->script, 'line' => $line];
            }
            return;
        }

        if ($name === 'DEL') {
            $this->del($st, $line);
            return;
        }
        if (in_array($name, ['GROUP', 'ENDGROUP', 'PLACEGROUP', 'KILLGROUP'], true)) {
            $this->groupCommand($name, $this->evalArgs($st['args'], $line), $line);
            return;
        }
        if (in_array($name, self::TRANSFORMS, true)) {
            $this->transform($name, $this->evalArgs($st['args'], $line), $line);
            return;
        }
        if ($name === 'FRAGMENT2') {
            $this->fragment($st['args'], $line);
            return;
        }

        // UI_INFIELD{2|3|4} name, …: the first argument is a parameter REFERENCE (e.g. arr[2]),
        // not its value (selfGDL UI_INFIELD{2}/{3}: "name, Parametername")
        $ref = null;
        $argNodes = $st['args'];
        // same for UI_CUSTOM_POPUP_INFIELD{2} name, … and UI_LISTITEM{2} itemID, fieldID, name, …
        $refAt = ['UI_INFIELD' => 0, 'UI_CUSTOM_POPUP_INFIELD' => 0, 'UI_LISTITEM' => 2, 'UI_RADIOBUTTON' => 0,
            'UI_PICT_RADIOBUTTON' => 0, 'UI_TEXTSTYLE_INFIELD' => 0, 'UI_SLIDER' => 0, 'UI_PICT_PUSHCHECKBUTTON' => 0,
            'UI_CUSTOM_POPUP_LISTITEM' => 2][$name] ?? null;
        if ($refAt !== null && ($st['suffix'] ?? 0) >= 2 && ($argNodes[$refAt]['k'] ?? '') === 'var' && !isset($argNodes[$refAt]['path'])) {
            $ref = ['name' => $argNodes[$refAt]['name'], 'idx' => $this->indices($argNodes[$refAt]['idx'], $line)];
            $argNodes[$refAt] = ['k' => 'str', 'v' => $argNodes[$refAt]['name']];
        }
        // UI_COLORPICKER{2} red, green, blue, …: three parameter references (selfGDL: array elements unquoted)
        $refs = null;
        if ($name === 'UI_COLORPICKER' && ($st['suffix'] ?? 0) >= 2) {
            for ($k = 0; $k < 3; $k++) {
                if (($argNodes[$k]['k'] ?? '') === 'var' && !isset($argNodes[$k]['path'])) {
                    $refs[$k] = ['name' => $argNodes[$k]['name'], 'idx' => $this->indices($argNodes[$k]['idx'], $line)];
                    $argNodes[$k] = ['k' => 'str', 'v' => $argNodes[$k]['name']];
                }
            }
        }
        // HOTSPOT x,y,z,unID,paramReference… / HOTSPOT2 x,y,unID,paramReference…: the parameter it edits
        // … and UI_CURRENT_PAGE param: the parameter that holds the page (the viewer sets it when paging, like Archicad)
        $refPos = ['HOTSPOT' => 4, 'HOTSPOT2' => 3, 'UI_CURRENT_PAGE' => 0][$name] ?? null;
        if ($refPos !== null && ($argNodes[$refPos]['k'] ?? '') === 'var' && !isset($argNodes[$refPos]['path'])) {
            $ref = ['name' => $argNodes[$refPos]['name'], 'idx' => $this->indices($argNodes[$refPos]['idx'], $line)];
        }
        // SHADOW ON/OFF/AUTO, MODEL WIRE/SURFACE/SOLID: keywords, not variables
        if ($name === 'SHADOW' || $name === 'MODEL') {
            foreach ($argNodes as $i => $node) {
                if (($node['k'] ?? '') === 'var' && ($node['idx'] ?? []) === [] && !isset($node['path'])
                    && in_array($node['name'], ['ON', 'OFF', 'AUTO', 'WIRE', 'SURFACE', 'SOLID'], true)) {
                    $argNodes[$i] = ['k' => 'str', 'v' => $node['name']];
                }
            }
        }
        $args = $this->evalArgs($argNodes, $line);

        if (isset(self::ATTRIBUTE_COMMANDS[$name])) {
            $this->attrs[self::ATTRIBUTE_COMMANDS[$name]] = $args[0] ?? 0.0;
            // the surface comes from whichever of MATERIAL / BUILDING_MATERIAL was set last
            // (selfGDL: "alle nach diesem Befehl erzeugten Formen" — for both commands)
            if ($name === 'MATERIAL' || $name === 'BUILDING_MATERIAL') {
                $this->attrs['surfaceFromBm'] = $name === 'BUILDING_MATERIAL';
            }
            if ($name === 'PEN' && is_float($args[0] ?? null) && $args[0] < 1) {
                // Archicad runs objects with PEN 0 (seen in a block object) → warn only
                $this->warnOnce('pen0', $line, 'PEN ' . Values::outputNumber($args[0]) . ' (< 1)');
            }
            return;
        }

        switch ($name) {
            case 'PARAGRAPH':
                // name, alignment, first-line indent, left, right, line spacing [, tabs …]
                $this->paragraph = [
                    'name' => strtoupper((string) ($args[0] ?? '')),
                    'align' => (int) ($args[1] ?? 1), 'first' => (float) ($args[2] ?? 0), 'left' => (float) ($args[3] ?? 0),
                    'right' => (float) ($args[4] ?? 0), 'spacing' => (float) ($args[5] ?? 1),
                    'tabs' => array_map('floatval', array_filter(array_slice($args, 6), 'is_float')), 'runs' => [],
                ];
                return;
            case 'PARAGRAPH_TEXT':
                // text pieces are joined without space, each with the current pen and style
                if ($this->paragraph !== null) {
                    foreach ($args as $v) {
                        $this->paragraph['runs'][] = ['text' => is_string($v) ? $v : Values::outputNumber((float) $v),
                            'style' => (string) ($this->attrs['style'] ?? ''), 'pen' => $this->attrs['pen'] ?? 1.0];
                    }
                }
                return;
            case 'ENDPARAGRAPH':
                if ($this->paragraph !== null) {
                    $this->paragraphs[$this->paragraph['name']] = $this->paragraph;
                    $this->paragraph = null;
                }
                return;
            case 'TEXTBLOCK':
                // name, width, anchor, angle, width factor, charspace factor, fixed_height, paragraph names or strings …
                $this->textblocks[strtoupper((string) ($args[0] ?? ''))] = [
                    'width' => (float) ($args[1] ?? 0), 'anchor' => (int) ($args[2] ?? 1), 'angle' => (float) ($args[3] ?? 0),
                    'widthFactor' => (float) ($args[4] ?? 1), 'charSpace' => (float) ($args[5] ?? 1), 'fixed' => (int) ($args[6] ?? 1) === 1,
                    'paragraphs' => array_map(fn ($v) => $this->paragraphs[strtoupper((string) $v)] ?? [
                        'align' => 1, 'first' => 0.0, 'left' => 0.0, 'right' => 0.0, 'spacing' => 1.0, 'tabs' => [],
                        'runs' => [['text' => is_string($v) ? $v : Values::outputNumber((float) $v), 'style' => (string) ($this->attrs['style'] ?? ''), 'pen' => $this->attrs['pen'] ?? 1.0]],
                    ], array_slice($args, 7)),
                ];
                return;
            case 'PRINT':
                $this->result->prints[] = ['script' => $this->script, 'line' => $line, 'text' => implode(' ', array_map(
                    fn ($v) => is_string($v) ? $v : Values::outputNumber($v),
                    $args,
                ))];
                return;
            case 'PUT':
                array_push($this->buffer, ...$args);
                return;
            case 'OUTPUT':
                $this->output($args, $line);
                return;
            case 'CLOSE':
                return; // channels are flushed at the end of the run
            case 'PREPAREFUNCTION':
                $this->polyOps($line)->prepare($args);
                return;
            case 'CLOSEADDONSCOPE':
                $this->polyOps($line)->close((int) round((float) ($args[0] ?? 0)));
                return;
        }

        if (count($this->result->elements) >= self::ELEMENT_LIMIT) {
            throw new GdlError('Zu viele Elemente (Limit ' . self::ELEMENT_LIMIT . ')', $line);
        }
        Arity::check($name, $st['suffix'], $args, $line);
        if ($name === 'PROJECT2' && ($st['suffix'] ?? null) === 4) {
            // AC 27 stops the 2D script when the cut heights fall: "Cutplane heights are not given in ascending order"
            // (measured with LP_XMLConverter -checkall, 2026-10-10, reference run 12)
            $k = (int) round((float) ($args[4] ?? 0));
            for ($i = 1; $i < $k; $i++) {
                if ((float) ($args[5 + $i] ?? 0) < (float) ($args[4 + $i] ?? 0)) {
                    throw new GdlError('Schnitthöhen von PROJECT2{4} nicht aufsteigend angegeben', $line);
                }
            }
        }
        $element = [
            'cmd' => $name,
            'suffix' => $st['suffix'],
            'args' => $args,
            'm' => $this->m,
            'attrs' => $this->attrs,
            'script' => $this->script,
            'line' => $line,
        ];
        if ($ref !== null) {
            $element['ref'] = $ref;
        }
        if ($refs !== null) {
            $element['refs'] = $refs;
        }
        if ($name === 'RICHTEXT2' || $name === 'RICHTEXT') {
            $element['block'] = $this->textblocks[strtoupper((string) ($args[$name === 'RICHTEXT2' ? 2 : 3] ?? ''))] ?? null;
        }
        if (isset($st['tooltip'])) {
            $element['tooltip'] = $this->evaluate($st['tooltip'], $line);
        }
        if (isset($st['params']) && $name === 'PROJECT2') {
            // PROJECT2{3} … PARAMETERS a = 1, …: the 3D script runs for this projection with these values
            // (selfGDL PROJECT2{3}); evaluated here, in the 2D script
            $element['params'] = [];
            foreach ($st['params'] as $as) {
                $element['params'][strtoupper((string) ($as['target']['name'] ?? ''))] = $this->evaluate($as['value'], $line);
            }
        }
        if ($this->capture !== null) {
            $this->groups[$this->capture]['el'][] = $element; // inside GROUP … ENDGROUP: kept for PLACEGROUP
        } else {
            $this->result->elements[] = $element;
        }
    }

    /**
     * FRAGMENT2 index | ALL, use_current_attributes_flag: the elements of the drawn 2D symbol on that layer (1–16) or on
     * all layers, with the current transformation (Reference 28, selfGDL FRAGMENT2). Flag 0: pen, line type and fill as
     * drawn; 1: the current settings of the script. Inserted as the 2D commands they correspond to, so the floor plan
     * draws them like written ones.
     */
    private function fragment(array $argNodes, int $line): void
    {
        $first = $argNodes[0] ?? null;
        $layer = ($first['k'] ?? '') === 'var' && strtoupper((string) ($first['name'] ?? '')) === 'ALL' && ($first['idx'] ?? []) === []
            ? null : (int) round(Values::num($this->evaluate($first ?? ['k' => 'num', 'v' => 0.0], $line), $line));
        $current = isset($argNodes[1]) && Values::num($this->evaluate($argNodes[1], $line), $line) != 0.0;
        $items = $this->symbol !== null ? ($this->symbol)($this->script) : [];
        $m = $this->m;
        foreach ($items as $it) {
            if ($layer !== null && $it['layer'] !== $layer) {
                continue;
            }
            $attrs = $this->attrs;
            if (!$current) {
                $attrs['pen'] = (float) ($it['pen'] ?? 1);
                $attrs['lineType'] = (float) ($it['lineType'] ?? 1);
                if ($it['type'] === 'hatch') {
                    $attrs['fill'] = (float) $it['fill'];
                }
            }
            $el = fn (string $cmd, array $args, array $extra = []): array => ['cmd' => $cmd, 'suffix' => null, 'args' => $args, 'm' => $m,
                'attrs' => $attrs, 'script' => $this->script, 'line' => $line] + $extra;
            switch ($it['type']) {
                case 'line':
                    $this->addElement($el('LINE2', [$it['a'][0], $it['a'][1], $it['b'][0], $it['b'][1]]), $line);
                    break;
                case 'arc':
                    if (abs($it['ratio'] - 1.0) < 1e-9) {
                        $this->addElement($el($it['whole'] ? 'CIRCLE2' : 'ARC2', $it['whole']
                            ? [$it['centre'][0], $it['centre'][1], $it['radius']]
                            : [$it['centre'][0], $it['centre'][1], $it['radius'], $it['from'], $it['to']]), $line);
                        break;
                    }
                    // ellipse (arc): as an open polyline, major axis along "angle"
                    $span = $it['whole'] ? 360.0 : fmod(fmod($it['to'] - $it['from'], 360.0) + 360.0, 360.0);
                    $pts = [];
                    for ($k = 0; $k <= 72; $k++) {
                        $t = deg2rad($it['from'] + $span * $k / 72);
                        $ex = $it['radius'] * cos($t);
                        $ey = $it['radius'] * $it['ratio'] * sin($t);
                        $rot = deg2rad($it['angle']);
                        array_push($pts, $it['centre'][0] + $ex * cos($rot) - $ey * sin($rot), $it['centre'][1] + $ex * sin($rot) + $ey * cos($rot), 1.0);
                    }
                    $this->addElement($el('POLY2_B', [73, $it['whole'] ? 5 : 1, 0.0, 0.0, ...$pts]), $line);
                    break;
                case 'hatch':
                    $pts = [];
                    $count = 0;
                    foreach ($it['contours'] as $contour) {
                        foreach ($contour as $p) {
                            array_push($pts, $p[0], $p[1], 1.0);
                            $count++;
                        }
                        array_push($pts, $contour[0][0], $contour[0][1], -1.0); // end of contour
                        $count++;
                    }
                    $fillPen = $current ? (float) ($this->attrs['pen'] ?? 1) : (float) $it['fillPen'];
                    $background = $current ? 0.0 : (float) $it['backgroundPen'];
                    $this->addElement($el('POLY2_B', [$count, ($it['outline'] ? 1 : 0) + 2 + 4, $fillPen, $background, ...$pts]), $line);
                    break;
                case 'hotspot':
                    $this->addElement($el('HOTSPOT2', [$it['at'][0], $it['at'][1]]), $line);
                    break;
                case 'text':
                    // a style of its own: font, size (mm) and anchor as drawn
                    $style = '@FRAGMENT2 ' . md5($it['font'] . '|' . $it['size'] . '|' . $it['anchor']);
                    $this->result->styles[strtoupper($style)] = ['font' => $it['font'], 'size' => $it['size'], 'anchor' => $it['anchor'], 'face' => 0];
                    $text = $el('TEXT2', [0.0, 0.0, $it['text']]);
                    $text['attrs']['style'] = $style;
                    if (!$current) {
                        $text['attrs']['pen'] = (float) $it['pen'];
                    }
                    $text['m'] = Matrix::multiply($m, Matrix::multiply(Matrix::translate($it['at'][0], $it['at'][1], 0.0), Matrix::rotZ($it['angle'])));
                    $this->addElement($text, $line);
                    break;
            }
        }
    }

    /** A drawing element made by the interpreter itself (FRAGMENT2): kept like a written one, inside groups too. */
    private function addElement(array $element, int $line): void
    {
        if (count($this->result->elements) >= self::ELEMENT_LIMIT) {
            throw new GdlError('Zu viele Elemente (Limit ' . self::ELEMENT_LIMIT . ')', $line);
        }
        if ($this->capture !== null) {
            $this->groups[$this->capture]['el'][] = $element;
        } else {
            $this->result->elements[] = $element;
        }
    }

    /** REQUEST("TEXTBLOCK_INFO", name, width, height): size in the units of the block (mm or m). */
    public function textblockInfo(string $name): ?array
    {
        $block = $this->textblocks[strtoupper($name)] ?? null;
        if ($block === null) {
            return null;
        }
        $scale = (float) ($this->vars['GLOB_SCALE'] ?? 50.0) ?: 50.0;
        $l = Geometry\TextLayout::layout($block, $this->result->styles, $scale);

        return [$l['width'] / $l['unit'], $l['height'] / $l['unit']];
    }

    // ------------------------------------------------------------------ groups (solid element operations)

    private function groupCommand(string $name, array $args, int $line): void
    {
        $g = Values::str($args[0] ?? '', $line);
        switch ($name) {
            case 'GROUP':
                // a GROUP inside a GROUP definition: Archicad 27 accepts it without warning
                // (seen in a shaft object) — the inner group is defined on its own (GDL Handbook 12.4 is outdated here)
                $this->groupStack[] = [$this->capture, $this->m, $this->xstack];
                $this->groups[$g] = ['m0' => $this->m, 'el' => []];
                $this->capture = $g;
                return;
            case 'ENDGROUP':
                // the coordinate system is back to its state before GROUP (selfGDL GROUP)
                if ($this->groupStack !== []) {
                    [$this->capture, $this->m, $this->xstack] = array_pop($this->groupStack);
                }
                return;
            case 'KILLGROUP':
                unset($this->groups[$g]);
                return;
            case 'PLACEGROUP':
                if (!isset($this->groups[$g])) {
                    $this->warnOnce("placegroup:$g", $line, "PLACEGROUP: Gruppe \"$g\" nicht definiert");
                    return;
                }
                // transformations made between definition and placement act on the group
                $t = Matrix::multiply($this->m, Matrix::invert($this->groups[$g]['m0']));
                foreach ($this->groups[$g]['el'] as $el) {
                    $el['m'] = Matrix::multiply($t, $el['m']);
                    if ($this->capture !== null) {
                        $this->groups[$this->capture]['el'][] = $el;
                    } else {
                        $this->result->elements[] = $el;
                    }
                }
                return;
        }
    }

    /**
     * SWEEPGROUP: new group = the group swept along a vector (evaluated in the viewer). Measured (Lauf 11): without
     * {2} a transformation before the call acts twice on the vector (ROTZ 30 → 60°), with {2} once — the vector
     * is taken in the current coordinate system and the result placed like any group. method 1 ({3}+): flat end.
     */
    public function sweepGroup(string $g, array $v, int $suffix, int $method, int $line): string
    {
        if (!isset($this->groups[$g])) {
            $this->warnOnce("groupop:$g", $line, "Gruppe \"$g\" nicht definiert");
        }
        if ($suffix < 2) {
            $v = [$this->m[0] * $v[0] + $this->m[1] * $v[1] + $this->m[2] * $v[2], $this->m[4] * $v[0] + $this->m[5] * $v[1] + $this->m[6] * $v[2],
                $this->m[8] * $v[0] + $this->m[9] * $v[1] + $this->m[10] * $v[2]];
        }
        $local = array_map(function (array $el) use ($g): array {
            $el['m'] = Matrix::multiply(Matrix::invert($this->groups[$g]['m0']), $el['m']);
            return $el;
        }, $this->groups[$g]['el'] ?? []);
        $name = "\x01group" . (++$this->groupOps);
        $identity = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
        $this->groups[$name] = ['m0' => $identity, 'el' => [[
            'cmd' => 'CSGOP', 'suffix' => null, 'args' => ['sweep'], 'a' => $local, 'b' => [], 'v' => $v, 'method' => $method,
            'm' => $identity, 'attrs' => $this->attrs, 'script' => $this->script, 'line' => $line,
        ]]];

        return $name;
    }

    /** ADDGROUP / SUBGROUP / ISECTGROUP: new group holding the operation (evaluated in the viewer). */
    public function groupOp(string $op, string $g1, string $g2, int $line): string
    {
        foreach ([$g1, $g2] as $g) {
            if (!isset($this->groups[$g])) {
                $this->warnOnce("groupop:$g", $line, "Gruppe \"$g\" nicht definiert");
            }
        }
        $local = fn (string $g): array => array_map(function (array $el) use ($g): array {
            $el['m'] = Matrix::multiply(Matrix::invert($this->groups[$g]['m0']), $el['m']);
            return $el;
        }, $this->groups[$g]['el'] ?? []);
        $name = "\x01group" . (++$this->groupOps);
        $identity = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
        $this->groups[$name] = ['m0' => $identity, 'el' => [[
            'cmd' => 'CSGOP', 'suffix' => null, 'args' => [$op], 'a' => $local($g1), 'b' => $local($g2),
            'm' => $identity, 'attrs' => $this->attrs, 'script' => $this->script, 'line' => $line,
        ]]];

        return $name;
    }

    private function output(array $args, int $line): void
    {
        $ch = (int) round(Values::num($args[0] ?? 0.0, $line));
        if (!isset($this->channels[$ch])) {
            throw new GdlError("OUTPUT: Kanal $ch ist nicht geöffnet", $line);
        }
        $values = array_slice($args, 3);
        $this->channels[$ch]['lines'][] = implode($this->channels[$ch]['sep'], array_map(
            fn ($v) => is_string($v) ? $v : Values::outputNumber($v),
            $values,
        ));
    }

    /**
     * INPUT(channel, record, field, var …) of the TEXT add-on: values of line `record` from column `field` on;
     * numbers become numbers. Returns the number of values read, -1 behind the end of the file (Reference INPUT);
     * missing values are 0 (selfGDL).
     *
     * @return array{0: float, 1: list<float|string>}
     */
    public function inputChannel(int $ch, mixed $record, mixed $field, int $count, int $line): array
    {
        $rows = $this->channels[$ch]['read'] ?? null;
        if ($rows === null) {
            // e.g. the DateTime add-on (OPEN returned 0): as before, nothing is read
            $this->warnOnce('input:' . $ch, $line, "INPUT: Kanal $ch ist nicht zum Lesen geöffnet – liefert 0");
            return [0.0, []];
        }
        $r = (int) round(Values::num($record, $line));
        if ($r < 1 || $r > count($rows)) {
            return [-1.0, []];
        }
        $cells = explode($this->channels[$ch]['sep'] === '' ? "\t" : $this->channels[$ch]['sep'], $rows[$r - 1]);
        $from = max(1, (int) round(Values::num($field, $line))) - 1;
        $values = [];
        $read = 0;
        for ($k = 0; $k < $count; $k++) {
            $cell = $cells[$from + $k] ?? null;
            if ($cell === null || trim($cell) === '') {
                $values[] = 0.0;
                continue;
            }
            $read++;
            $t = trim($cell);
            $values[] = is_numeric($t) ? (float) $t : $t;
        }

        return [(float) $read, $values];
    }

    private function flushFiles(): void
    {
        foreach ($this->channels as $c) {
            if (isset($c['read'])) {
                continue; // opened for reading: no file to write
            }
            $content = "\u{FEFF}";
            foreach ($c['lines'] as $l) {
                $content .= $l . "\n";
            }
            $this->result->files[$c['name']] = $content;
        }
    }

    private function del(array $st, int $line): void
    {
        if (!empty($st['top'])) {
            $this->xstack = [];
            $this->m = $this->baseM;
            return;
        }
        $args = $this->evalArgs($st['args'], $line);
        $n = (int) round(Values::num($args[0] ?? 1.0, $line));
        if ($n > count($this->xstack)) {
            throw new GdlError("DEL $n: nur " . count($this->xstack) . ' Transformationen vorhanden', $line);
        }
        for ($i = 0; $i < $n; $i++) {
            $this->m = array_pop($this->xstack);
        }
    }

    private function transform(string $name, array $a, int $line): void
    {
        $f = fn (int $i): float => Values::num($a[$i] ?? throw new GdlError("$name: zu wenige Parameter", $line), $line);
        $t = match ($name) {
            'ADD' => Matrix::translate($f(0), $f(1), $f(2)),
            'ADDX' => Matrix::translate($f(0), 0, 0),
            'ADDY' => Matrix::translate(0, $f(0), 0),
            'ADDZ' => Matrix::translate(0, 0, $f(0)),
            'ADD2' => Matrix::translate($f(0), $f(1), 0),
            'MUL' => Matrix::scale($f(0), $f(1), $f(2)),
            'MULX' => Matrix::scale($f(0), 1, 1),
            'MULY' => Matrix::scale(1, $f(0), 1),
            'MULZ' => Matrix::scale(1, 1, $f(0)),
            'MUL2' => Matrix::scale($f(0), $f(1), 1),
            'ROTX' => Matrix::rotX($f(0)),
            'ROTY' => Matrix::rotY($f(0)),
            'ROTZ', 'ROT2' => Matrix::rotZ($f(0)),
            'ROT' => Matrix::rotAxis($f(0), $f(1), $f(2), $f(3)),
            // XFORM: complete 3×4 matrix, row by row (x' = a0·x + a1·y + a2·z + a3 …), one stack entry
            'XFORM' => array_map($f, range(0, 11)),
        };
        $this->xstack[] = $this->m;
        $this->m = Matrix::multiply($this->m, $t);
    }
}

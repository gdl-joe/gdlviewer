<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Builds a Program from GDL source.
 *
 * Expression nodes are arrays: ['k' => kind, …]
 *   num: v · str: v · var: name, idx (list of nodes) · un: op, a · bin: op, a, b
 *   call: name, suffix, args
 *
 * Operator precedence (GDL Handbook 4.3, verified against Archicad 27, see reference/BEFUNDE.md):
 *   ^ ** (left-assoc!) > unary - + > * / % MOD > + - > = # <> < > <= >= > AND & > OR | > EXOR @
 */
final class Parser
{
    /** Commands whose argument list is a plain comma-separated expression list. */
    private const array EXPR_LIST_COMMANDS = [
        'PRINT', 'PUT', 'OUTPUT', 'CLOSE',
        'ADD', 'ADDX', 'ADDY', 'ADDZ', 'ROT', 'ROTX', 'ROTY', 'ROTZ', 'MUL', 'MULX', 'MULY', 'MULZ', 'DEL',
        'ADD2', 'ROT2', 'MUL2', 'XFORM',
        'PEN', 'RESOL', 'TOLER', 'RADIUS', 'LINE_TYPE', 'LINE_PROPERTY', 'FILL', 'MATERIAL', 'BUILDING_MATERIAL', 'STYLE',
        'BLOCK', 'BRICK', 'CYLIND', 'CONE', 'SPHERE', 'ELLIPS', 'PRISM', 'PRISM_', 'CPRISM_', 'BPRISM_', 'SPRISM_', 'FPRISM_', 'HPRISM_',
        'SLAB', 'SLAB_', 'CSLAB_', 'EXTRUDE', 'REVOLVE', 'TUBE', 'TUBEA', 'SWEEP', 'RULED', 'RULED_', 'MESH', 'ELBOW', 'ARMC', 'ARME',
        'BEAM', 'MASS', 'COONS',
        'BODY', 'BASE', 'VERT', 'TEVE', 'VECT', 'EDGE', 'PGON', 'PIPG', 'COOR', 'NOTE', 'LIN_', 'RECT', 'POLY', 'POLY_', 'CIRCLE', 'ARC', 'PLANE', 'PLANE_',
        'HOTSPOT', 'HOTLINE', 'HOTARC', 'CUTPLANE', 'CUTPOLY', 'CUTPOLYA', 'CUTSHAPE', 'CUTFORM', 'CUTEND', 'WALLHOLE', 'WALLNICHE',
        'LINE2', 'RECT2', 'POLY2', 'POLY2_', 'POLY2_A', 'POLY2_B', 'CIRCLE2', 'ARC2', 'SPLINE2', 'SPLINE2A',
        'HOTSPOT2', 'HOTLINE2', 'HOTARC2', 'PROJECT2', 'TEXT', 'TEXT2', 'RICHTEXT2', 'PICTURE', 'PICTURE2', 'BINARY', 'FRAGMENT2', 'DRAWINDEX',
        'WALLHOLE2', 'WALLBLOCK2', 'WALLLINE2', 'WALLARC2', 'SECT_FILL', 'SECT_ATTRS', 'SHADOW', 'MODEL',
        'UI_DIALOG', 'UI_PAGE', 'UI_CURRENT_PAGE', 'UI_OUTFIELD', 'UI_PICT', 'UI_SEPARATOR', 'UI_STYLE', 'UI_BUTTON', 'UI_GROUPBOX',
        'UI_LISTITEM', 'UI_INFIELD', 'UI_RADIOBUTTON', 'UI_TEXTSTYLE_INFIELD', 'UI_LISTFIELD', 'UI_CUSTOM_POPUP_INFIELD',
        'UI_PICT_BUTTON', 'UI_PICT_RADIOBUTTON', 'UI_COLORPICKER', 'UI_SLIDER', 'UI_CUSTOM_POPUP_LISTITEM', 'UI_PICT_PUSHCHECKBUTTON',
        'GROUP', 'ENDGROUP', 'PLACEGROUP', 'KILLGROUP', 'WALLLINE2', 'WALLARC2', 'PYRAMID',
        'PREPAREFUNCTION', 'CLOSEADDONSCOPE',
        'EXTRUDEDSHELL', 'REVOLVEDSHELL', 'REVOLVEDSHELLANGULAR',
    ];

    private const array CMP_OPS = ['=', '#', '<>', '<', '>', '<=', '>='];

    /** Between PARAGRAPH and ENDPARAGRAPH every line that is no attribute command is text. */
    private bool $inParagraph = false;

    /** @var list<Token> */
    private array $toks = [];
    private int $pos = 0;
    private int $line = 0;

    public function __construct(private readonly Lexer $lexer = new Lexer())
    {
    }

    public function parse(string $source, string $script = ''): Program
    {
        $stmts = [];
        $labels = [];
        $this->inParagraph = false;
        $depth = 0;     // open IF blocks
        $closeAt = [];  // depths at which an "ELSE IF … THEN" block also closes its outer IF
        foreach ($this->lexer->statements($source) as $raw) {
            if ($raw['label'] !== null) {
                $labels[$raw['label']] ??= count($stmts);
                $stmts[] = ['t' => 'label', 'line' => $raw['line'], 'script' => $script];
                continue;
            }
            // "UI_TOOLTIP text" on its own line belongs to the UI command before it
            if ($raw['tokens'][0]->isWord('UI_TOOLTIP') && $stmts !== [] && ($stmts[count($stmts) - 1]['t'] ?? '') === 'cmd') {
                $this->reset($raw['tokens'], $raw['line']);
                $this->pos = 1;
                $stmts[count($stmts) - 1]['tooltip'] = $this->expr();
                $this->expectEnd();
                continue;
            }
            $st = $this->statement($raw['tokens'], $raw['line']);
            $st['script'] = $script;
            if ($st['t'] === 'cmd' && ($st['name'] === 'PARAGRAPH' || $st['name'] === 'ENDPARAGRAPH')) {
                $this->inParagraph = $st['name'] === 'PARAGRAPH';
            }
            // "ELSE statement" on one line closes the IF block without ENDIF (selfGDL IF…THEN…ELSE…ENDIF);
            // if that statement opens a block itself (ELSE IF … THEN), the IF closes with its ENDIF
            if ($st['t'] === 'else' && isset($st['inline'])) {
                $inner = $st['inline'] + ['script' => $script];
                unset($st['inline']);
                $stmts[] = $st;
                $stmts[] = $inner;
                if ($inner['t'] === 'ifblock') {
                    $closeAt[] = ++$depth;
                } else {
                    $stmts[] = ['t' => 'endif', 'line' => $raw['line'], 'script' => $script];
                    $depth--;
                }
                continue;
            }
            $stmts[] = $st;
            if ($st['t'] === 'ifblock') {
                $depth++;
            } elseif ($st['t'] === 'endif') {
                if ($closeAt !== [] && end($closeAt) === $depth) {
                    array_pop($closeAt);
                    $stmts[] = ['t' => 'endif', 'line' => $raw['line'], 'script' => $script];
                    $depth--;
                }
                $depth--;
            }
        }
        $this->resolveBlocks($stmts, $script);
        $this->checkDefineNames($stmts, $script);

        return new Program($stmts, $labels);
    }

    /**
     * Two DEFINE statements of one kind with the same literal name are a compile error in Archicad, even in
     * branches that exclude each other and regardless of case; running one statement twice (loop, subroutine)
     * and the same name for different kinds are allowed (measured, run 7a).
     */
    private function checkDefineNames(array $nodes, string $script): void
    {
        $seen = [];
        $walk = function (array $node) use (&$walk, &$seen, $script): void {
            if (($node['t'] ?? null) === 'define' && ($node['name']['k'] ?? null) === 'str') {
                $key = $node['kind'] . "\0" . mb_strtolower((string) $node['name']['v']);
                if (isset($seen[$key])) {
                    throw new GdlError("DEFINE {$node['kind']} \"{$node['name']['v']}\": Name schon in Zeile {$seen[$key]} definiert", (int) ($node['line'] ?? 0), $script);
                }
                $seen[$key] = (int) ($node['line'] ?? 0);
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($nodes);
    }

    /** Parse one expression (used by tests and by commands with own syntax). */
    public function expression(array $tokens, int $line = 0): array
    {
        $this->reset($tokens, $line);
        $node = $this->expr();
        $this->expectEnd();

        return $node;
    }

    // ------------------------------------------------------------------ statements

    /** @param list<Token> $tokens */
    private function statement(array $tokens, int $line): array
    {
        $this->reset($tokens, $line);
        $t0 = $tokens[0];
        $base = ['line' => $line];

        // text line inside PARAGRAPH … ENDPARAGRAPH: strings, but also variables and expressions
        // ("note1", ""+STR(…)); attribute commands (PEN, [SET] STYLE, [SET] MATERIAL) stay commands
        $attributeWord = $t0->type === Token::ID && in_array($t0->upper, ['PEN', 'STYLE', 'SET', 'MATERIAL', 'ENDPARAGRAPH'], true);
        if ($t0->type === Token::STR || ($this->inParagraph && !$attributeWord && !$this->isAssignment())) {
            $this->pos = 0;
            $args = $this->exprList();
            $this->expectEnd();
            return $base + ['t' => 'cmd', 'name' => 'PARAGRAPH_TEXT', 'suffix' => null, 'args' => $args];
        }
        if ($t0->type !== Token::ID) {
            throw new GdlError('Anweisung erwartet', $line);
        }

        // LET name = expr: the old keyword in front of an assignment (selfGDL LET)
        if ($t0->upper === 'LET' && count($tokens) > 2 && $tokens[1]->type === Token::ID) {
            return $this->statement(array_slice($tokens, 1), $line);
        }

        // Assignment: name [idx]… = expr
        if ($this->isAssignment()) {
            return $base + $this->assignment();
        }

        $word = $t0->upper;
        $this->pos = 1;

        switch ($word) {
            case 'IF':
                return $base + $this->ifStatement();
            case 'ELSE':
                if (!$this->atEnd()) {
                    // ELSE statement (same line): see parse()
                    return $base + ['t' => 'else', 'inline' => $this->statement(array_slice($tokens, 1), $line)];
                }
                return $base + ['t' => 'else'];
            case 'ENDIF':
                return $base + ['t' => 'endif'];
            case 'FOR':
                return $base + $this->forStatement();
            case 'NEXT':
                return $base + ['t' => 'next'];
            case 'WHILE':
                $last = $tokens[count($tokens) - 1];
                if ($last->isWord('DO')) {
                    $cond = $this->expressionUntil(count($tokens) - 1);
                    return $base + ['t' => 'while', 'cond' => $cond];
                }
                return $base + ['t' => 'dowhile', 'cond' => $this->restExpression()];
            case 'ENDWHILE':
                return $base + ['t' => 'endwhile'];
            case 'DO':
                $this->expectEnd();
                return $base + ['t' => 'do'];
            case 'REPEAT':
                $this->expectEnd();
                return $base + ['t' => 'repeat'];
            case 'UNTIL':
                return $base + ['t' => 'until', 'cond' => $this->restExpression()];
            case 'GOTO':
                return $base + ['t' => 'goto', 'target' => $this->restExpression()];
            case 'GOSUB':
                return $base + ['t' => 'gosub', 'target' => $this->restExpression()];
            case 'RETURN':
                return $base + ['t' => 'return'];
            case 'END':
            case 'EXIT':
                // END v1, v2 …: values returned to the caller's RETURNED_PARAMETERS (macros)
                $values = $this->atEnd() ? [] : $this->exprList();
                $this->expectEnd();
                return $base + ['t' => 'end', 'values' => $values];
            case 'CALL':
                return $base + $this->callStatement();
            case 'DIM':
                return $base + $this->dimStatement();
            case 'DICT':
                $names = [];
                do {
                    $tok = $this->next();
                    if ($tok === null || $tok->type !== Token::ID) {
                        throw new GdlError('DICT: Name erwartet', $this->line);
                    }
                    $names[] = $tok->upper;
                } while ($this->acceptOp(','));
                $this->expectEnd();
                return $base + ['t' => 'dict', 'names' => $names];
            case 'PARAMETERS':
                return $base + ['t' => 'parameters', 'assigns' => $this->assignmentList()];
            case 'VALUES':
                return $base + $this->valuesStatement();
            case 'LOCK':
            case 'HIDEPARAMETER':
                $all = $this->acceptWord('ALL');
                $names = $this->atEnd() ? [] : $this->exprList();
                $this->expectEnd();
                return $base + ['t' => $word === 'LOCK' ? 'lock' : 'hide', 'all' => $all, 'names' => $names];
            case 'DEFINE':
                if (isset($tokens[1]) && $tokens[1]->isWord('STYLE')) {
                    // DEFINE STYLE[{2}] name font, size, anchor, face   ({2}: name font, size, face)
                    $this->pos = 2;
                    $suffix = null;
                    if ($this->acceptOp('{')) {
                        $suffix = (int) $this->number();
                        $this->expectOp('}');
                    }
                    $name = $this->peek()?->type === Token::STR ? $this->primary() : $this->expr();
                    $this->acceptOp(',');
                    $args = $this->atEnd() ? [] : $this->exprList();
                    $this->expectEnd();
                    return $base + ['t' => 'defstyle', 'suffix' => $suffix, 'name' => $name, 'args' => $args];
                }
                if (isset($tokens[1]) && $tokens[1]->type === Token::ID && in_array($tokens[1]->upper, self::DEFINE_KINDS, true)) {
                    return $base + $this->defineStatement($tokens[1]->upper);
                }
                break;
            case 'SET':
                // SET STYLE|MATERIAL|FILL|LINE_TYPE|BUILDING_MATERIAL expr
                $kind = $tokens[1] ?? null;
                if ($kind !== null && $kind->type === Token::ID && in_array($kind->upper, ['STYLE', 'MATERIAL', 'FILL', 'LINE_TYPE', 'BUILDING_MATERIAL'], true)) {
                    $this->pos = 2;
                    $args = $this->exprList();
                    $this->expectEnd();
                    return $base + ['t' => 'cmd', 'name' => $kind->upper, 'suffix' => null, 'args' => $args];
                }
                break;
            case 'PARAGRAPH':
            case 'TEXTBLOCK':
                // PARAGRAPH name alignment, indents …, line_spacing [, tabs]   TEXTBLOCK name width, anchor, …, texts
                // (no comma after the name; the name may be an expression: "tb_" + STR(i, 1, 0) width, …)
                $name = $this->expr();
                $this->acceptOp(',');
                $args = $this->atEnd() ? [] : $this->exprList();
                $this->expectEnd();
                return $base + ['t' => 'cmd', 'name' => $word, 'suffix' => null, 'args' => array_merge([$name], $args)];
            case 'ENDPARAGRAPH':
                $this->expectEnd();
                return $base + ['t' => 'cmd', 'name' => 'ENDPARAGRAPH', 'suffix' => null, 'args' => []];
            case 'DEL':
                if (isset($tokens[1]) && $tokens[1]->isWord('TOP')) {
                    return $base + ['t' => 'cmd', 'name' => 'DEL', 'suffix' => null, 'args' => [], 'top' => true];
                }
                break;
        }

        return $base + $this->command($word);
    }

    private function isAssignment(): bool
    {
        $i = 1;
        $n = count($this->toks);
        while ($i < $n && ($this->toks[$i]->isOp('[') || $this->toks[$i]->isOp('.'))) {
            if ($this->toks[$i]->isOp('.')) {
                $i += 2; // . member
                continue;
            }
            $depth = 0;
            for (; $i < $n; $i++) {
                if ($this->toks[$i]->isOp('[')) {
                    $depth++;
                } elseif ($this->toks[$i]->isOp(']')) {
                    $depth--;
                    if ($depth === 0) {
                        $i++;
                        break;
                    }
                }
            }
        }

        return $i < $n && $this->toks[$i]->isOp('=');
    }

    private function assignment(): array
    {
        $target = $this->lvalue();
        $this->expectOp('=');
        $value = $this->expr();
        $this->expectEnd();

        return ['t' => 'assign', 'target' => $target, 'value' => $value];
    }

    /** name = expr, name[i] = expr, … (PARAMETERS) */
    /** Attribute definitions besides DEFINE STYLE (Reference 28 "Inline Attribute Definition"). */
    private const array DEFINE_KINDS = ['MATERIAL', 'TEXTURE', 'FILL', 'FILLA', 'SYMBOL_FILL', 'EMPTY_FILL', 'SOLID_FILL', 'LINEAR_GRADIENT_FILL',
        'RADIAL_GRADIENT_FILL', 'TRANSLUCENT_FILL', 'IMAGE_FILL', 'LINE_TYPE', 'SYMBOL_LINE'];

    /**
     * DEFINE kind name [,] values …, with the keywords inside: [,] FILLTYPES_MASK mask, · BASED_ON orig_name ·
     * PARAMETERS n1 = v1, … (BASED_ON, SYMBOL_FILL, SYMBOL_LINE) · [,] ADDITIONAL_DATA n1 = v1, … (read, not used).
     */
    private function defineStatement(string $kind): array
    {
        $this->pos = 2;
        $node = ['t' => 'define', 'kind' => $kind, 'name' => $this->peek()?->type === Token::STR ? $this->primary() : $this->expr(),
            'args' => [], 'mask' => null, 'basedOn' => null, 'params' => []];
        $this->acceptOp(',');
        $named = function (): array {
            $out = [];
            while (!$this->atEnd() && !($this->peek()?->isWord('ADDITIONAL_DATA') ?? false)) {
                $target = $this->lvalue();
                $this->expectOp('=');
                $out[] = ['target' => $target, 'value' => $this->expr()];
                if (!$this->acceptOp(',')) {
                    break;
                }
            }

            return $out;
        };
        while (!$this->atEnd()) {
            if ($this->acceptWord('FILLTYPES_MASK')) {
                $node['mask'] = $this->expr();
            } elseif ($this->acceptWord('BASED_ON')) {
                $node['basedOn'] = $this->expr();
            } elseif ($this->acceptWord('PARAMETERS')) {
                $node['params'] = $named();
                continue;
            } elseif ($this->acceptWord('ADDITIONAL_DATA')) {
                $named();
                continue;
            } else {
                $node['args'][] = $this->expr();
            }
            // the comma is optional before the keywords and after the image name of IMAGE_FILL
            $this->acceptOp(',');
        }

        return $node;
    }

    private function assignmentList(): array
    {
        $out = [];
        if ($this->atEnd()) {
            return $out;
        }
        do {
            $target = $this->lvalue();
            $this->expectOp('=');
            $out[] = ['target' => $target, 'value' => $this->expr()];
        } while ($this->acceptOp(','));
        $this->expectEnd();

        return $out;
    }

    /**
     * CALL name [,] PARAMETERS [ALL] [n1 = v1, …] [[,] RETURNED_PARAMETERS r1, …]
     * CALL name [,] PARAMETERS v1 | DEFAULT, …          (values in parameter-list order)
     * CALL name [,] v1, v2 …                             (old form: A, B, C …; empty = 0)
     */
    private function callStatement(): array
    {
        $node = ['t' => 'call', 'name' => $this->primary(), 'all' => false, 'named' => [], 'ordered' => null, 'letters' => null, 'returned' => []];
        $this->acceptOp(',');
        $atReturned = fn (): bool => $this->peek()?->isWord('RETURNED_PARAMETERS') ?? false;
        if ($this->acceptWord('PARAMETERS')) {
            $node['all'] = $this->acceptWord('ALL');
            // "PARAMETERS ALL, a = 1, …": AC 27 compiles a comma after ALL (door library; -checkall 2026-10-09)
            if ($node['all'] && $this->peek()?->isOp(',') && ($this->toks[$this->pos + 1] ?? null)?->type === Token::ID
                && ($this->toks[$this->pos + 2] ?? null)?->isOp('=')) {
                $this->pos++;
            }
            if ($this->peek()?->isOp(',') && ($this->toks[$this->pos + 1] ?? null)?->isWord('RETURNED_PARAMETERS')) {
                $this->pos++;
            }
            $named = $this->peek()?->type === Token::ID && ($this->toks[$this->pos + 1] ?? null)?->isOp('=');
            if ($named) {
                do {
                    if ($atReturned()) {
                        break;
                    }
                    $name = $this->next();
                    if ($name === null || $name->type !== Token::ID) {
                        throw new GdlError('CALL: Parametername erwartet', $this->line);
                    }
                    $this->expectOp('=');
                    $node['named'][] = ['name' => $name->upper, 'value' => $this->expr()];
                } while ($this->acceptOp(','));
            } elseif (!$this->atEnd() && !$atReturned()) {
                $node['ordered'] = [];
                do {
                    if ($atReturned()) {
                        break;
                    }
                    $node['ordered'][] = $this->acceptWord('DEFAULT') ? null : $this->expr();
                } while ($this->acceptOp(','));
            }
        } elseif (!$this->atEnd() && !$atReturned()) {
            $node['letters'] = [];
            do {
                if ($atReturned()) {
                    break;
                }
                $p = $this->peek();
                $node['letters'][] = ($p === null || $p->isOp(',')) ? ['k' => 'num', 'v' => 0.0] : $this->expr();
            } while ($this->acceptOp(','));
        }
        if ($this->acceptWord('RETURNED_PARAMETERS')) {
            do {
                $node['returned'][] = $this->lvalue();
            } while ($this->acceptOp(','));
        }
        $this->expectEnd();

        return $node;
    }

    private function lvalue(): array
    {
        $tok = $this->next();
        if ($tok === null || $tok->type !== Token::ID) {
            throw new GdlError('Variablenname erwartet', $this->line);
        }
        return $this->varTail($tok);
    }

    /** name[idx]… followed by optional dictionary members .key[idx]… */
    private function varTail(Token $tok): array
    {
        $idx = [];
        while ($this->acceptOp('[')) {
            $idx[] = $this->expr();
            $this->expectOp(']');
        }
        $node = ['k' => 'var', 'name' => $tok->upper, 'idx' => $idx];
        $path = [];
        while ($this->acceptOp('.')) {
            $key = $this->next();
            if ($key === null || $key->type !== Token::ID) {
                throw new GdlError('Schlüsselname nach "." erwartet', $this->line);
            }
            $kidx = [];
            while ($this->acceptOp('[')) {
                $kidx[] = $this->expr();
                $this->expectOp(']');
            }
            // dictionary keys ignore case (measured with the AC 27 compiler, reference/BEFUNDE.md)
            $path[] = ['key' => $key->upper, 'idx' => $kidx];
        }
        if ($path !== []) {
            $node['path'] = $path;
        }

        return $node;
    }

    private function ifStatement(): array
    {
        $thenAt = $this->findWord('THEN', 1);
        if ($thenAt < 0) {
            // GDL also accepts "IF cond GOTO label" and "IF cond GOSUB label"
            $gotoAt = $this->findWord('GOTO', 1);
            if ($gotoAt < 0) {
                $gotoAt = $this->findWord('GOSUB', 1);
            }
            if ($gotoAt < 0) {
                throw new GdlError('THEN fehlt nach IF', $this->line);
            }
            $cond = $this->expressionUntil($gotoAt);
            return ['t' => 'if', 'cond' => $cond, 'then' => $this->subStatement(array_slice($this->toks, $gotoAt)), 'elseBranch' => null];
        }
        $cond = $this->expressionUntil($thenAt);
        $after = array_slice($this->toks, $thenAt + 1);
        if ($after === []) {
            return ['t' => 'ifblock', 'cond' => $cond];
        }

        $elseAt = -1;
        foreach ($after as $i => $tok) {
            if ($tok->isWord('ELSE')) {
                $elseAt = $i;
                break;
            }
        }
        $thenToks = $elseAt < 0 ? $after : array_slice($after, 0, $elseAt);
        $elseToks = $elseAt < 0 ? [] : array_slice($after, $elseAt + 1);

        return [
            't' => 'if',
            'cond' => $cond,
            'then' => $this->subStatement($thenToks),
            'elseBranch' => $elseToks === [] ? null : $this->subStatement($elseToks),
        ];
    }

    /** Branch of a one-line IF: a statement, or a bare label (implicit GOTO). */
    private function subStatement(array $tokens): array
    {
        $line = $this->line;
        if (count($tokens) === 1 && ($tokens[0]->type === Token::NUM || $tokens[0]->type === Token::STR)) {
            return ['t' => 'goto', 'target' => ['k' => $tokens[0]->type === Token::NUM ? 'num' : 'str', 'v' => $tokens[0]->value], 'line' => $line];
        }
        $saved = [$this->toks, $this->pos];
        $st = $this->statement($tokens, $line);
        [$this->toks, $this->pos] = $saved;
        $st['line'] = $line;

        return $st;
    }

    private function forStatement(): array
    {
        $var = $this->next();
        if ($var === null || $var->type !== Token::ID) {
            throw new GdlError('FOR: Variable erwartet', $this->line);
        }
        $this->expectOp('=');
        $toAt = $this->findWord('TO', $this->pos);
        if ($toAt < 0) {
            throw new GdlError('FOR: TO fehlt', $this->line);
        }
        $start = $this->expressionUntil($toAt);
        $this->pos = $toAt + 1;
        $stepAt = $this->findWord('STEP', $this->pos);
        $end = $this->expressionUntil($stepAt < 0 ? count($this->toks) : $stepAt);
        $step = null;
        if ($stepAt >= 0) {
            $this->pos = $stepAt + 1;
            $step = $this->restExpression();
        }

        return ['t' => 'for', 'var' => $var->upper, 'start' => $start, 'endv' => $end, 'step' => $step];
    }

    private function dimStatement(): array
    {
        $arrays = [];
        do {
            $tok = $this->next();
            if ($tok === null || $tok->type !== Token::ID) {
                throw new GdlError('DIM: Arrayname erwartet', $this->line);
            }
            $dims = [];
            while ($this->acceptOp('[')) {
                $dims[] = $this->acceptOp(']') ? null : $this->exprThen(']');
            }
            $arrays[] = ['name' => $tok->upper, 'dims' => $dims];
        } while ($this->acceptOp(','));
        $this->expectEnd();

        return ['t' => 'dim', 'arrays' => $arrays];
    }

    /**
     * VALUES[{2}] "name" [,] item, item, …
     * item: expression | RANGE (|[ [lo], [hi] )|] [STEP start, step] | CUSTOM | FILLTYPES_MASK m | PROFILETYPES_MASK m
     */
    private function valuesStatement(): array
    {
        $two = false;
        if ($this->acceptOp('{')) {
            $two = (int) $this->number() === 2;
            $this->expectOp('}');
        }
        // The name is a single string; a following "-87" is the first value, not a subtraction
        // (VALUES{2} "int_ang_abzweig"  -87, "-87°", … in a pipe object). Only "+" continues the name.
        $t1 = $this->toks[$this->pos + 1] ?? null;
        $name = ($this->peek()?->type === Token::STR && !($t1 !== null && $t1->isOp('+'))) ? $this->primary() : $this->expr();
        $this->acceptOp(',');
        $items = [];
        while (!$this->atEnd()) {
            if ($this->acceptWord('RANGE')) {
                $open = $this->next();
                if ($open === null || !($open->isOp('(') || $open->isOp('['))) {
                    throw new GdlError("RANGE: '(' oder '[' erwartet", $this->line);
                }
                $lo = $this->peek()?->isOp(',') ? null : $this->expr();
                $this->expectOp(',');
                $p = $this->peek();
                $hi = ($p !== null && ($p->isOp(')') || $p->isOp(']'))) ? null : $this->expr();
                $close = $this->next();
                if ($close === null || !($close->isOp(')') || $close->isOp(']'))) {
                    throw new GdlError("RANGE: ')' oder ']' erwartet", $this->line);
                }
                $item = ['kind' => 'range', 'lo' => $lo, 'loIncl' => $open->isOp('['), 'hi' => $hi, 'hiIncl' => $close->isOp(']'), 'stepStart' => null, 'step' => null];
                if ($this->acceptWord('STEP')) {
                    $item['stepStart'] = $this->expr();
                    $this->expectOp(',');
                    $item['step'] = $this->expr();
                }
                $items[] = $item;
            } elseif ($this->acceptWord('CUSTOM')) {
                $items[] = ['kind' => 'custom'];
            } elseif ($this->acceptWord('FILLTYPES_MASK') || $this->acceptWord('PROFILETYPES_MASK')) {
                $items[] = ['kind' => 'mask', 'expr' => $this->expr()];
            } else {
                $items[] = ['kind' => 'expr', 'expr' => $this->expr()];
            }
            if (!$this->acceptOp(',')) {
                break;
            }
        }
        $this->expectEnd();

        return ['t' => 'values', 'two' => $two, 'name' => $name, 'items' => $items];
    }

    private function exprThen(string $close): array
    {
        $e = $this->expr();
        $this->expectOp($close);

        return $e;
    }

    /** Generic command: NAME[{n}] args… */
    private function command(string $word): array
    {
        $suffix = null;
        if ($this->acceptOp('{')) {
            $suffix = (int) $this->number();
            $this->expectOp('}');
        }
        $restStart = $this->pos;
        $rest = array_slice($this->toks, $restStart);

        if (in_array($word, self::EXPR_LIST_COMMANDS, true)) {
            $args = [];
            if (!$this->atEnd() && !$this->atClause()) {
                $args[] = $this->expr();
                while ($this->acceptOp(',')) {
                    if ($this->atClause()) {
                        break; // "…, 8, PARAMETERS a = 1" / "…, url UI_TOOLTIP 'x'"
                    }
                    $args[] = $this->expr();
                }
            }
            $node = ['t' => 'cmd', 'name' => $word, 'suffix' => $suffix, 'args' => $args];
            // trailing keyword clauses
            while (!$this->atEnd()) {
                if ($this->acceptWord('PARAMETERS')) {
                    $node['params'] = $this->assignmentList();
                } elseif ($this->acceptWord('UI_TOOLTIP')) {
                    $node['tooltip'] = $this->expr();
                } else {
                    $this->expectEnd();
                }
            }
            return $node;
        }

        // Commands with own syntax (VALUES, LOCK, CALL, DEFINE, SET, GROUP …) keep their raw
        // tokens; the interpreter parses them on demand or reports them as unsupported.
        return ['t' => 'cmd', 'name' => $word, 'suffix' => $suffix, 'args' => null, 'raw' => $rest];
    }

    /** Resolve IF/ELSE/ENDIF, FOR/NEXT, WHILE/ENDWHILE, DO/WHILE, REPEAT/UNTIL jump targets. */
    private function resolveBlocks(array &$stmts, string $script): void
    {
        $stack = [];
        foreach ($stmts as $i => $st) {
            switch ($st['t']) {
                case 'ifblock':
                    $stack[] = ['IF', $i];
                    break;
                case 'else':
                    $top = end($stack);
                    if ($top === false || $top[0] !== 'IF') {
                        throw new GdlError('ELSE ohne zugehöriges IF', $st['line'], $script);
                    }
                    $stmts[$top[1]]['else'] = $i;
                    break;
                case 'endif':
                    $top = array_pop($stack);
                    if ($top === null || $top[0] !== 'IF') {
                        throw new GdlError('ENDIF ohne zugehöriges IF', $st['line'], $script);
                    }
                    $stmts[$top[1]]['end'] = $i;
                    if (isset($stmts[$top[1]]['else'])) {
                        $stmts[$stmts[$top[1]]['else']]['end'] = $i;
                    }
                    break;
                case 'for':
                    $stack[] = ['FOR', $i];
                    break;
                case 'next':
                    $top = array_pop($stack);
                    if ($top === null || $top[0] !== 'FOR') {
                        throw new GdlError('NEXT ohne zugehöriges FOR', $st['line'], $script);
                    }
                    $stmts[$top[1]]['next'] = $i;
                    $stmts[$i]['for'] = $top[1];
                    break;
                case 'while':
                    $stack[] = ['WHILE', $i];
                    break;
                case 'endwhile':
                    $top = array_pop($stack);
                    if ($top === null || $top[0] !== 'WHILE') {
                        throw new GdlError('ENDWHILE ohne zugehöriges WHILE', $st['line'], $script);
                    }
                    $stmts[$top[1]]['end'] = $i;
                    $stmts[$i]['while'] = $top[1];
                    break;
                case 'do':
                    $stack[] = ['DO', $i];
                    break;
                case 'dowhile':
                    $top = array_pop($stack);
                    if ($top === null || $top[0] !== 'DO') {
                        throw new GdlError('WHILE ohne DO bzw. ohne abschließendes DO', $st['line'], $script);
                    }
                    $stmts[$i]['do'] = $top[1];
                    break;
                case 'repeat':
                    $stack[] = ['REPEAT', $i];
                    break;
                case 'until':
                    $top = array_pop($stack);
                    if ($top === null || $top[0] !== 'REPEAT') {
                        throw new GdlError('UNTIL ohne REPEAT', $st['line'], $script);
                    }
                    $stmts[$i]['repeat'] = $top[1];
                    break;
            }
        }
        if ($stack !== []) {
            [$kind, $idx] = end($stack);
            $missing = ['IF' => 'ENDIF', 'FOR' => 'NEXT', 'WHILE' => 'ENDWHILE', 'DO' => 'WHILE', 'REPEAT' => 'UNTIL'][$kind];
            throw new GdlError("$missing fehlt (Block beginnt hier)", $stmts[$idx]['line'], $script);
        }
    }

    // ------------------------------------------------------------------ expressions

    /** @return list<array> */
    public function exprList(): array
    {
        $out = [$this->expr()];
        while ($this->acceptOp(',')) {
            $out[] = $this->expr();
        }

        return $out;
    }

    private function expr(): array
    {
        return $this->exor();
    }

    private function exor(): array
    {
        $a = $this->orExpr();
        while ($this->acceptWord('EXOR') || $this->acceptOp('@')) {
            $a = ['k' => 'bin', 'op' => 'EXOR', 'a' => $a, 'b' => $this->orExpr()];
        }

        return $a;
    }

    private function orExpr(): array
    {
        $a = $this->andExpr();
        while ($this->acceptWord('OR') || $this->acceptOp('|')) {
            $a = ['k' => 'bin', 'op' => 'OR', 'a' => $a, 'b' => $this->andExpr()];
        }

        return $a;
    }

    private function andExpr(): array
    {
        $a = $this->cmp();
        while ($this->acceptWord('AND') || $this->acceptOp('&')) {
            $a = ['k' => 'bin', 'op' => 'AND', 'a' => $a, 'b' => $this->cmp()];
        }

        return $a;
    }

    private function cmp(): array
    {
        $a = $this->add();
        while (($t = $this->peek()) !== null && $t->type === Token::OP && in_array($t->value, self::CMP_OPS, true)) {
            $this->pos++;
            $op = $t->value === '<>' ? '#' : (string) $t->value;
            $a = ['k' => 'bin', 'op' => $op, 'a' => $a, 'b' => $this->add()];
        }

        return $a;
    }

    private function add(): array
    {
        $a = $this->mul();
        while (($t = $this->peek()) !== null && ($t->isOp('+') || $t->isOp('-'))) {
            $this->pos++;
            $a = ['k' => 'bin', 'op' => (string) $t->value, 'a' => $a, 'b' => $this->mul()];
        }

        return $a;
    }

    private function mul(): array
    {
        $a = $this->unary();
        while (($t = $this->peek()) !== null && ($t->isOp('*') || $t->isOp('/') || $t->isOp('%') || $t->isWord('MOD'))) {
            $this->pos++;
            $op = $t->isWord('MOD') ? '%' : (string) $t->value;
            $a = ['k' => 'bin', 'op' => $op, 'a' => $a, 'b' => $this->unary()];
        }

        return $a;
    }

    private function unary(): array
    {
        if ($this->acceptOp('-')) {
            return ['k' => 'un', 'op' => '-', 'a' => $this->unary()];
        }
        if ($this->acceptOp('+')) {
            return $this->unary();
        }
        if ($this->acceptWord('NOT')) {
            return ['k' => 'un', 'op' => 'NOT', 'a' => $this->unary()];
        }

        return $this->power();
    }

    /** Left-associative: 2^3^2 = 64 (Archicad 27). */
    private function power(): array
    {
        $a = $this->primary();
        while (($t = $this->peek()) !== null && ($t->isOp('^') || $t->isOp('**'))) {
            $this->pos++;
            $a = ['k' => 'bin', 'op' => '^', 'a' => $a, 'b' => $this->powerOperand()];
        }

        return $a;
    }

    private function powerOperand(): array
    {
        if ($this->acceptOp('-')) {
            return ['k' => 'un', 'op' => '-', 'a' => $this->powerOperand()];
        }
        if ($this->acceptOp('+')) {
            return $this->powerOperand();
        }

        return $this->primary();
    }

    private function primary(): array
    {
        $t = $this->next();
        if ($t === null) {
            throw new GdlError('Ausdruck erwartet', $this->line);
        }
        if ($t->type === Token::NUM) {
            return ['k' => 'num', 'v' => $t->value];
        }
        if ($t->type === Token::STR) {
            return ['k' => 'str', 'v' => $t->value];
        }
        if ($t->isOp('(')) {
            $e = $this->expr();
            $this->expectOp(')');
            return $e;
        }
        if ($t->type === Token::ID) {
            $suffix = null;
            $p = $this->peek();
            if ($p !== null && $p->isOp('{') && $this->isSuffixFollowedByCall()) {
                $this->pos++;
                $suffix = (int) $this->number();
                $this->expectOp('}');
            }
            if ($this->acceptOp('(')) {
                $args = [];
                if (!$this->acceptOp(')')) {
                    $args = $this->exprList();
                    $this->expectOp(')');
                }
                return ['k' => 'call', 'name' => $t->upper, 'suffix' => $suffix, 'args' => $args, 'line' => $this->line];
            }
            return $this->varTail($t);
        }

        throw new GdlError("Unerwartetes Zeichen '{$t->value}' im Ausdruck", $this->line);
    }

    /** NAME{n}( … ) — distinguishes REQUEST{2}(…) from other uses of braces. */
    private function isSuffixFollowedByCall(): bool
    {
        $t1 = $this->toks[$this->pos + 1] ?? null;
        $t2 = $this->toks[$this->pos + 2] ?? null;
        $t3 = $this->toks[$this->pos + 3] ?? null;

        return $t1 !== null && $t1->type === Token::NUM && $t2 !== null && $t2->isOp('}') && $t3 !== null && $t3->isOp('(');
    }

    // ------------------------------------------------------------------ token helpers

    /** Keyword that starts a trailing clause of a command. */
    private function atClause(): bool
    {
        $t = $this->peek();

        return $t !== null && ($t->isWord('PARAMETERS') || $t->isWord('UI_TOOLTIP'));
    }

    private function reset(array $tokens, int $line): void
    {
        $this->toks = $tokens;
        $this->pos = 0;
        $this->line = $line;
    }

    private function peek(): ?Token
    {
        return $this->toks[$this->pos] ?? null;
    }

    private function next(): ?Token
    {
        return $this->toks[$this->pos++] ?? null;
    }

    private function atEnd(): bool
    {
        return $this->pos >= count($this->toks);
    }

    private function acceptOp(string $op): bool
    {
        $t = $this->peek();
        if ($t !== null && $t->isOp($op)) {
            $this->pos++;
            return true;
        }

        return false;
    }

    private function acceptWord(string $word): bool
    {
        $t = $this->peek();
        if ($t !== null && $t->isWord($word)) {
            $this->pos++;
            return true;
        }

        return false;
    }

    private function expectOp(string $op): void
    {
        if (!$this->acceptOp($op)) {
            throw new GdlError("'$op' erwartet", $this->line);
        }
    }

    private function expectEnd(): void
    {
        if (!$this->atEnd()) {
            $t = $this->peek();
            throw new GdlError("Unerwartetes '{$t->value}' am Ende der Anweisung", $this->line);
        }
    }

    private function number(): float
    {
        $t = $this->next();
        if ($t === null || $t->type !== Token::NUM) {
            throw new GdlError('Zahl erwartet', $this->line);
        }

        return (float) $t->value;
    }

    private function findWord(string $word, int $from): int
    {
        $depth = 0;
        for ($i = $from, $n = count($this->toks); $i < $n; $i++) {
            $t = $this->toks[$i];
            if ($t->isOp('(') || $t->isOp('[')) {
                $depth++;
            } elseif ($t->isOp(')') || $t->isOp(']')) {
                $depth--;
            } elseif ($depth === 0 && $t->isWord($word)) {
                return $i;
            }
        }

        return -1;
    }

    /** Parse an expression from the current position up to (excluding) token index $end. */
    private function expressionUntil(int $end): array
    {
        $saved = $this->toks;
        $this->toks = array_slice($saved, 0, $end);
        $e = $this->expr();
        $this->expectEnd();
        $this->toks = $saved;
        $this->pos = $end;

        return $e;
    }

    private function restExpression(): array
    {
        $e = $this->expr();
        $this->expectEnd();

        return $e;
    }
}

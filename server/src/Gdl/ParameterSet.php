<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Reads an Archicad Parameters.xml (LP_XMLConverter format) into parameter definitions.
 *
 * Each definition: name, type, description, flags (list), value (scalar or array),
 * dims ([d1, d2] for arrays, null for scalars).
 */
final class ParameterSet
{
    /** Parameter types that carry no value. */
    private const array NO_VALUE_TYPES = ['Title', 'Separator'];

    private const array STRING_TYPES = ['String'];

    /** @param list<array{name: string, type: string, description: string, flags: list<string>, value: mixed, dims: ?array}> $defs */
    private function __construct(private readonly array $defs)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public static function fromXml(string $xml): self
    {
        $prev = libxml_use_internal_errors(true);
        $root = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$root instanceof SimpleXMLElement) {
            throw new InvalidArgumentException('Parameters.xml ist kein gültiges XML');
        }
        $params = $root->Parameters ?? null;
        if ($params === null) {
            throw new InvalidArgumentException('Parameters.xml: Abschnitt <Parameters> fehlt');
        }

        $defs = [];
        foreach ($params->children() as $node) {
            $type = $node->getName();
            $name = (string) $node['Name'];
            if ($name === '') {
                continue;
            }
            $flags = [];
            foreach ($node->Flags->children() ?? [] as $flag) {
                $flags[] = $flag->getName();
            }
            $def = [
                'name' => $name,
                'type' => $type,
                'description' => self::unquote((string) $node->Description),
                'flags' => $flags,
                'value' => null,
                'dims' => null,
            ];
            if ($type === 'Dictionary') {
                // keys as stored by Archicad (upper case; dictionary keys ignore case)
                $def['value'] = self::dictionary($node->Value);
            } elseif (!in_array($type, self::NO_VALUE_TYPES, true)) {
                if (isset($node->ArrayValues)) {
                    $av = $node->ArrayValues;
                    $d1 = (int) $av['FirstDimension'];
                    $d2 = (int) $av['SecondDimension'];
                    $data = [];
                    foreach ($av->AVal as $aval) {
                        $row = (int) $aval['Row'];
                        $v = self::scalar($type, (string) $aval);
                        if ($d2 > 0) {
                            $data[$row][(int) $aval['Column']] = $v;
                        } else {
                            $data[$row] = $v;
                        }
                    }
                    $def['value'] = $data;
                    $def['dims'] = [$d1, $d2];
                } else {
                    $def['value'] = self::scalar($type, (string) $node->Value);
                }
            }
            $defs[] = $def;
        }

        return new self($defs);
    }

    /** @return list<array{name: string, type: string, description: string, flags: list<string>, value: mixed, dims: ?array}> */
    public function definitions(): array
    {
        return $this->defs;
    }

    public function get(string $name): ?array
    {
        $upper = strtoupper($name);
        foreach ($this->defs as $def) {
            if (strtoupper($def['name']) === $upper) {
                return $def;
            }
        }

        return null;
    }

    /** <Value> of a Dictionary parameter: <String Name="KEY">, numbers, nested <Dictionary> and <Array>. */
    private static function dictionary(?SimpleXMLElement $value): array
    {
        $dict = Values::newDict();
        foreach ($value?->children() ?? [] as $child) {
            $key = strtoupper((string) $child['Name']);
            if ($key === '') {
                continue;
            }
            $dict[$key] = self::dictionaryValue($child);
        }

        return $dict;
    }

    /**
     * One value inside a Dictionary parameter. An <Array Name="segment"> holds its elements with Index="1" … — as a
     * list from index 1, the way the interpreter keeps arrays in dictionaries (Graphisoft furniture macros of
     * Archicad 28+: <Array Name="segment"><Dictionary Index="1">…).
     */
    private static function dictionaryValue(SimpleXMLElement $node): mixed
    {
        switch ($node->getName()) {
            case 'Dictionary':
                return self::dictionary($node);
            case 'Array':
                $list = [];
                $next = 1;
                foreach ($node->children() as $element) {
                    $i = isset($element['Index']) ? (int) $element['Index'] : $next;
                    $list[$i] = self::dictionaryValue($element);
                    $next = $i + 1;
                }
                ksort($list);

                return $list;
            case 'String':
                return self::unquote((string) $node);
            default:
                return self::scalar($node->getName(), (string) $node);
        }
    }

    private static function scalar(string $type, string $raw): float|string
    {
        if (in_array($type, self::STRING_TYPES, true)) {
            return self::unquote($raw);
        }
        $raw = trim($raw);

        return $raw === '' ? 0.0 : (float) $raw;
    }

    /** CDATA strings are stored with surrounding double quotes: ["text"]. */
    private static function unquote(string $s): string
    {
        $s = trim($s);
        if (strlen($s) >= 2 && $s[0] === '"' && str_ends_with($s, '"')) {
            return substr($s, 1, -1);
        }

        return $s;
    }
}

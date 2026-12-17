<?php

declare(strict_types=1);

/**
 * What the viewer supports, as JSON (commands, functions, variants, partial and no-effect notes) —
 * read by 04_documentation/Handbuch/befehle_anhang.py for the appendix of the manual.
 *
 * Usage: php bin/command-support.php > support.json
 */

use GdlWeb\Dev\CommandSupport;

require __DIR__ . '/../vendor/autoload.php';

$s = CommandSupport::read(dirname(__DIR__) . '/src');
echo json_encode([
    'commands' => array_keys($s['commands']),
    'functions' => array_keys($s['functions']),
    'pending' => $s['pending'],
    'variants' => $s['variants'],
    'partial' => CommandSupport::PARTIAL,
    'noEffect' => CommandSupport::NO_EFFECT,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

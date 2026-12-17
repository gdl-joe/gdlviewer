<?php

declare(strict_types=1);

// Admin password for the admin page (admin.html): asks for it twice and prints the line for config.json.
// The password itself is stored nowhere, only its hash (password_hash, bcrypt).
//
//   php bin/admin-password.php
//
// Then in server/config.json (online: the config.json next to src/ on the server):  "admin": {"password": "…"}

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$ask = function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    // no echo of the typed password where the terminal allows it
    $tty = DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }

    return $line;
};

$pw = $ask('Neues Admin-Passwort (mindestens 10 Zeichen): ');
if (mb_strlen($pw) < 10) {
    fwrite(STDERR, "Zu kurz – mindestens 10 Zeichen.\n");
    exit(1);
}
if ($ask('Noch einmal: ') !== $pw) {
    fwrite(STDERR, "Die Eingaben stimmen nicht überein.\n");
    exit(1);
}
$line = json_encode(['admin' => ['password' => password_hash($pw, PASSWORD_DEFAULT)]], JSON_UNESCAPED_SLASHES);
echo "\nIn die config.json übernehmen (als weiteren Eintrag neben \"sources\" …):\n\n  " . substr((string) $line, 1, -1) . "\n\n";

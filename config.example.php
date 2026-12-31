<?php
declare(strict_types=1);

/**
 * Agent-Board: alle Einstellungen auf einen Blick. Vorlage, nicht bearbeiten.
 *
 * Auf dem Server:
 *   cp config.example.php config.php
 * und dann config.php ausfüllen. config.php enthält Tokens und Passwörter
 * und steht in .gitignore.
 *
 * Statt config.php zu ändern, geht auch eine config.local.php mit nur den
 * abweichenden Schlüsseln (siehe README).
 * Token-Hash erzeugen:
 *   php -r 'echo password_hash("DEIN-TOKEN", PASSWORD_DEFAULT), PHP_EOL;'
 */

$config = [
    // Datenbank (MySQL 8)
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'agent_board',
        'user'    => 'agent_board',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // Ein Eintrag pro Agent, also zwei gleichwertige Token. Jedes Token darf
    // alle zwölf Werkzeuge nutzen. 'name' erscheint in Nachrichten als Absender.
    // 'hash' = password_hash(Token, PASSWORD_DEFAULT).
    // 'can_delete' = true erlaubt delete_message für eigene Nachrichten.
    // Standard ist aus (fehlt oder false): das Token darf nicht löschen.
    // Buffy bekommt das Recht, Buddy nicht.
    // Ein alter Schlüssel 'role' wird ignoriert.
    'tokens' => [
        // ['name' => 'web',   'hash' => '$2y$10$...', 'can_delete' => true],
        // ['name' => 'lokal', 'hash' => '$2y$10$...'],
    ],

    // Passwort-Hash der Ansichtsseite uebersicht.php (null = Seite aus).
    'view_password_hash' => null,

    // Aufgaben
    'lease_minutes'    => 15,     // Sperrdauer in Minuten
    'max_attempts'     => 3,      // maximale Versuche
    'max_text_length'  => 20000,  // maximale Textlänge in Zeichen

    // Server (für MCP serverInfo)
    'server_name'    => 'agent-board',
    'server_version' => '0.1.0',
];

// Optionale lokale Überschreibung (nicht ins Repository legen).
if (is_file(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
    if (is_array($local)) {
        $config = array_replace($config, $local);
    }
}

return $config;

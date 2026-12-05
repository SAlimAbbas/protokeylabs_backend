<?php

$files = [
    dirname(__DIR__) . '/.env.example',
    dirname(__DIR__, 2) . '/frontend/.env.example',
];

$violations = [];
foreach ($files as $path) {
    if (!is_file($path)) {
        continue;
    }
    $lines = preg_split('/\r?\n/', (string) file_get_contents($path));
    foreach ($lines as $idx => $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (preg_match('/^([A-Z0-9_]*_(?:KEY|SECRET|TOKEN))\s*=\s*(.*)$/', $trimmed, $matches)) {
            $value = trim($matches[2], " \t\r\n\"'");
            if ($value !== '') {
                $violations[] = basename(dirname($path)) . '/.env.example:' . ($idx + 1) . ' non-empty ' . $matches[1];
            }
        }
    }
}

if (!empty($violations)) {
    fwrite(STDERR, "Forbidden non-empty secret/key placeholders found:\n  " . implode("\n  ", $violations) . "\n");
    exit(1);
}

echo "check-env-example: all *_KEY, *_SECRET, *_TOKEN entries in .env.example files are empty.\n";

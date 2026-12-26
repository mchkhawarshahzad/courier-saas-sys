<?php

return [
    // A disk of config/filesystems.php. Copies on the same server do not survive the loss of that server.
    'disk' => env('BACKUP_DISK', 'backups'),

    // A long random text. With it, database copies are encrypted before they leave the server.
    // Keep it somewhere else than the copies: without it nobody can read them.
    'password' => env('BACKUP_PASSWORD'),

    // Copy the files of companies too. Switch off only if the bucket keeps versions by itself.
    'files' => (bool) env('BACKUP_FILES', true),

    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
    'keep_weeks' => (int) env('BACKUP_KEEP_WEEKS', 8),

    // A backup older than this counts as missing.
    'max_age_hours' => 26,

    // An empty database that the weekly trial restores into. It is created and dropped by the check.
    'check_database' => env('BACKUP_CHECK_DATABASE'),
];

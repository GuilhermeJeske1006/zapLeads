<?php

/** Consistent SQLite backup, including WAL. Invoke with source and a NEW destination path. */
if ($argc !== 3 || ! is_file($argv[1]) || file_exists($argv[2])) {
    fwrite(STDERR, "Usage: php scripts/backup-sqlite.php existing.sqlite new-backup.sqlite\n");
    exit(2);
}
try {
    $source = new SQLite3($argv[1], SQLITE3_OPEN_READONLY);
    $source->busyTimeout(10000);
    if (! is_resource($exclusive = @fopen($argv[2], 'x'))) {
        throw new RuntimeException('Destination unavailable');
    }
    fclose($exclusive);
    chmod($argv[2], 0600);
    $target = new SQLite3($argv[2]);
    if (! $source->backup($target) || $target->querySingle('PRAGMA integrity_check') !== 'ok') {
        throw new RuntimeException('Backup integrity check failed');
    }
    $target->close();
    $source->close();
    fwrite(STDOUT, "SQLite backup verified.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'SQLite backup failed: '.$e->getMessage()."\n");
    exit(1);
}

<?php

/**
 * Copies every row of a Laravel SQLite database into a Postgres database
 * whose schema was already created by `php artisan migrate`.
 *
 *   php deploy/oci/sqlite-to-pgsql.php database/database.sqlite \
 *       "pgsql:host=127.0.0.1;port=5544;dbname=zapleads" zapleads secret
 *
 * The target tables are emptied first (except `migrations`). The user must be
 * able to set session_replication_role (owner/superuser) so foreign keys do
 * not depend on the copy order. Booleans are cast, sequences are moved past
 * the highest id, and row counts are compared at the end.
 */

[$self, $sqlitePath, $dsn, $user, $pass] = array_pad($argv, 5, null);
if (! $sqlitePath || ! $dsn) {
    fwrite(STDERR, "usage: php {$self} <sqlite file> <pgsql dsn> <user> <password>\n");
    exit(2);
}

$src = new PDO('sqlite:'.$sqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dst = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$srcTables = $src->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
$dstTables = $dst->query("select table_name from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE'")
    ->fetchAll(PDO::FETCH_COLUMN);

$skip = ['migrations'];
$tables = array_values(array_diff(array_intersect($srcTables, $dstTables), $skip));
sort($tables);

foreach (array_diff($srcTables, $dstTables, $skip) as $t) {
    echo "! only in sqlite (not copied): {$t}\n";
}

$dst->beginTransaction();
$dst->exec('SET session_replication_role = replica');
$dst->exec('TRUNCATE '.implode(', ', array_map(fn ($t) => '"'.$t.'"', $tables)).' RESTART IDENTITY CASCADE');

$colTypes = $dst->prepare("select column_name, data_type from information_schema.columns where table_schema = 'public' and table_name = ?");
$failures = 0;

foreach ($tables as $table) {
    $colTypes->execute([$table]);
    $types = $colTypes->fetchAll(PDO::FETCH_KEY_PAIR);

    $srcCols = array_column($src->query('pragma table_info("'.$table.'")')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $cols = array_values(array_intersect($srcCols, array_keys($types)));
    $dropped = array_diff($srcCols, $cols);
    if ($dropped) {
        echo "! {$table}: columns not in pgsql, skipped: ".implode(', ', $dropped)."\n";
    }

    $quoted = implode(', ', array_map(fn ($c) => '"'.$c.'"', $cols));
    $rows = $src->query("select {$quoted} from \"{$table}\"");
    $batch = [];
    $count = 0;

    $flush = function () use (&$batch, $dst, $table, $quoted, $cols) {
        if (! $batch) {
            return;
        }
        $one = '('.implode(', ', array_fill(0, count($cols), '?')).')';
        $stmt = $dst->prepare("insert into \"{$table}\" ({$quoted}) values ".implode(', ', array_fill(0, count($batch), $one)));
        $stmt->execute(array_merge(...$batch));
        $batch = [];
    };

    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $values = [];
        foreach ($cols as $c) {
            $v = $row[$c];
            if ($v !== null && $types[$c] === 'boolean') {
                $v = in_array(strtolower((string) $v), ['1', 'true', 't', 'yes'], true) ? 'true' : 'false';
            } elseif ($v === '' && in_array($types[$c], ['json', 'jsonb', 'integer', 'bigint', 'numeric', 'double precision', 'timestamp without time zone', 'date'], true)) {
                $v = null;
            }
            $values[] = $v;
        }
        $batch[] = $values;
        $count++;
        if (count($batch) >= max(1, intdiv(30000, max(1, count($cols))))) {
            $flush();
        }
    }
    $flush();

    $after = (int) $dst->query("select count(*) from \"{$table}\"")->fetchColumn();
    $ok = $after === $count;
    $failures += $ok ? 0 : 1;
    if ($count > 0 || ! $ok) {
        printf("%s %-40s %7d -> %7d\n", $ok ? '✓' : '✗', $table, $count, $after);
    }
}

$seqs = $dst->query("select table_name, column_name from information_schema.columns
    where table_schema = 'public' and column_default like 'nextval(%'")->fetchAll(PDO::FETCH_NUM);
foreach ($seqs as [$t, $c]) {
    $dst->query("select setval(pg_get_serial_sequence('\"{$t}\"', '{$c}'), coalesce((select max(\"{$c}\") from \"{$t}\"), 0) + 1, false)");
}

$dst->exec('SET session_replication_role = DEFAULT');

if ($failures) {
    $dst->rollBack();
    fwrite(STDERR, "{$failures} table(s) did not match; nothing committed\n");
    exit(1);
}
$dst->commit();
echo 'copied '.count($tables)." tables, sequences reset\n";

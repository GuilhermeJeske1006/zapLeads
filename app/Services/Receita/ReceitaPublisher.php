<?php

namespace App\Services\Receita;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copies the local "atual" to another Postgres (the deployed app's), for hosts that can't run the
 * import themselves. As in ReceitaImporter, everything goes into a schema of its own and replaces
 * the destination's "atual" only at the end, so the app there keeps reading while it loads.
 */
class ReceitaPublisher
{
    private const ORIGEM = 'receita';
    private const DESTINO = 'receita_destino';

    /** The load the destination holds: the last one that finished there. */
    public function published(): ?object
    {
        return $this->destino()->getSchemaBuilder()->hasTable('receita_imports')
            ? $this->destino()->table('receita_imports')->where('status', 'done')->orderByDesc('id')->first()
            : null;
    }

    /** Extensions, tables and the import log, with the same migrations as a local copy. */
    public function prepare(): void
    {
        if ($this->same()) {
            throw new RuntimeException('RECEITA_PUBLISH_URL points to the local copy itself.');
        }

        if ($this->destino()->getSchemaBuilder()->hasTable('receita_imports')) {
            return;
        }

        // The migrations name the "receita" connection: point it at the destination while they run.
        $local = config('database.connections.' . self::ORIGEM);
        config(['database.connections.' . self::ORIGEM => config('database.connections.' . self::DESTINO)]);
        DB::purge(self::ORIGEM);

        try {
            if (Artisan::call('migrate', ['--database' => self::ORIGEM, '--path' => 'database/migrations/receita', '--force' => true]) !== 0) {
                throw new RuntimeException('Preparing the destination failed: ' . trim(Artisan::output()));
            }
        } finally {
            config(['database.connections.' . self::ORIGEM => $local]);
            DB::purge(self::ORIGEM);
        }
    }

    /**
     * @param  object  $carga  the local load being published (ReceitaImporter::current())
     * @param  (Closure(string $etapa): void)|null  $progress
     * @return array<string, int> rows copied per table
     */
    public function publish(object $carga, ?Closure $progress = null): array
    {
        $schema = new ReceitaSchema(self::DESTINO);
        $alvo = ReceitaSchema::forMonth($carga->mes);
        $pasta = storage_path('app/receita/publicar-' . bin2hex(random_bytes(4)));
        $linhas = [];

        $registro = $this->destino()->table('receita_imports')->insertGetId([
            'mes' => $carga->mes, 'schema' => $alvo, 'ufs' => $carga->ufs, 'status' => 'running', 'started_at' => now(),
        ]);

        try {
            if (!is_dir($pasta) && !mkdir($pasta, 0700, true)) {
                throw new RuntimeException("Cannot create {$pasta}");
            }

            $schema->drop($alvo); // left over by a run that died
            $schema->create($alvo);
            $this->destino()->statement('SET statement_timeout TO 0');

            foreach (ReceitaSchema::tables() as $tabela) {
                $progress?->__invoke($tabela);
                $linhas[$tabela] = $this->copy($tabela, $alvo, "{$pasta}/{$tabela}");
            }

            // A local import that swapped "atual" halfway would leave tables of two months.
            $agora = DB::connection(self::ORIGEM)->table('receita_imports')->where('status', 'done')->max('id');
            if ((int) $agora !== (int) $carga->id) {
                throw new RuntimeException('The local copy changed during the upload: run it again.');
            }

            $progress?->__invoke('indices');
            $schema->createIndexes($alvo);
            $progress?->__invoke('troca');
            $schema->swap($alvo);
        } catch (\Throwable $e) {
            try {
                $schema->drop($alvo);
                $this->finish($registro, 'failed', $linhas, $e->getMessage());
            } catch (\Throwable) {
                // The connection is likely gone: the original error is the one to report.
            }
            throw $e;
        } finally {
            array_map('unlink', glob("{$pasta}/*") ?: []);
            @rmdir($pasta);
        }

        $this->finish($registro, 'done', $linhas);

        return $linhas;
    }

    /** One table through a file (COPY text format both ways), checked by its row count. */
    private function copy(string $tabela, string $alvo, string $arquivo): int
    {
        $origem = ReceitaSchema::ATUAL . ".{$tabela}";
        $destino = "{$alvo}.{$tabela}";

        $saida = DB::connection(self::ORIGEM)->getPdo();
        // PDO::pgsqlCopy* is deprecated from PHP 8.5; Pdo\Pgsql has the new names.
        $copiou = method_exists($saida, 'copyToFile') ? $saida->copyToFile($origem, $arquivo) : $saida->pgsqlCopyToFile($origem, $arquivo);

        $entrada = $this->destino()->getPdo();
        $colou = $copiou && (method_exists($entrada, 'copyFromFile') ? $entrada->copyFromFile($destino, $arquivo) : $entrada->pgsqlCopyFromFile($destino, $arquivo));

        if (!$colou) {
            throw new RuntimeException("COPY of {$tabela} failed.");
        }
        unlink($arquivo);

        $esperado = DB::connection(self::ORIGEM)->table($origem)->count();
        $total = $this->destino()->table($destino)->count();
        if ($total !== $esperado) {
            throw new RuntimeException("{$tabela}: {$total} rows at the destination, {$esperado} here.");
        }

        return $total;
    }

    private function same(): bool
    {
        $onde = fn (string $conexao) => (array) DB::connection($conexao)
            ->selectOne('select current_database() as banco, inet_server_addr() as endereco, inet_server_port() as porta');

        return $onde(self::ORIGEM) === $onde(self::DESTINO);
    }

    private function finish(int $id, string $status, array $linhas, ?string $erro = null): void
    {
        $this->destino()->table('receita_imports')->where('id', $id)->update([
            'status'      => $status,
            'resumo'      => json_encode(['linhas' => $linhas]),
            'erro'        => $erro !== null ? mb_substr($erro, 0, 2000) : null,
            'finished_at' => now(),
        ]);
    }

    private function destino(): Connection
    {
        return DB::connection(self::DESTINO);
    }
}

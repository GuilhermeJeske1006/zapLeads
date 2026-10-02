<?php

namespace App\Services\Receita;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;

/**
 * Monthly zips of the CNPJ open data. The official server is slow and drops connections, so a
 * download resumes from what is already on disk (Range) and is only accepted at the published size.
 * The URL comes from our config, never from a user, so it doesn't go through SafeHttp.
 */
class ReceitaDownloader
{
    private const CHUNK = 1024 * 1024;

    private const ATTEMPTS = 3;

    private readonly string $baseUrl;

    private readonly string $dir;

    /** $baseUrl: a template with {mes} (AAAA-MM), or a mirror's folder for one month. */
    public function __construct(?string $baseUrl = null, ?string $dir = null)
    {
        $this->baseUrl = $baseUrl ?: config('services.receita.base_url');
        $this->dir = $dir ?: config('services.receita.download_path');
    }

    public function url(string $mes, string $file): string
    {
        return rtrim(str_replace('{mes}', $mes, $this->baseUrl), '/') . '/' . $file;
    }

    public function path(string $mes, string $file): string
    {
        return "{$this->dir}/{$mes}/{$file}";
    }

    /**
     * The local zip, downloaded first when it isn't on disk yet.
     *
     * @param  Closure(int $bytes, int $total): void|null  $progress
     *
     * @throws ReceitaDownloadException
     */
    public function fetch(string $mes, string $file, ?Closure $progress = null): string
    {
        $path = $this->path($mes, $file);
        if (is_file($path)) {
            return $path;
        }

        File::ensureDirectoryExists(dirname($path));
        $url = $this->url($mes, $file);
        $size = $this->remoteSize($url);

        for ($attempt = 1; ; $attempt++) {
            try {
                $this->download($url, "{$path}.part", $size, $progress);
                break;
            } catch (\RuntimeException|ConnectionException $e) {
                // A connection dropped midway through the body surfaces as a RuntimeException.
                if ($attempt >= self::ATTEMPTS) {
                    throw $e instanceof ReceitaDownloadException ? $e : new ReceitaDownloadException("{$file}: {$e->getMessage()}", previous: $e);
                }
                Sleep::for($attempt * 10)->seconds();
            }
        }

        rename("{$path}.part", $path);

        return $path;
    }

    /** The newest month published: this one, or the previous while this one isn't out yet (around the 12th). */
    public function latestMonth(?Carbon $now = null): string
    {
        $now ??= now();

        foreach ([$now, $now->copy()->subMonthNoOverflow()] as $date) {
            $mes = $date->format('Y-m');
            try {
                $this->remoteSize($this->url($mes, 'Municipios.zip'));
                return $mes;
            } catch (ReceitaDownloadException $e) {
                if (!$e->missing) {
                    throw $e;
                }
            }
        }

        throw new ReceitaDownloadException("Nenhuma base publicada em {$now->format('Y-m')} nem no mês anterior");
    }

    private function remoteSize(string $url): int
    {
        try {
            $response = Http::connectTimeout(30)->timeout(60)->retry(self::ATTEMPTS, 5000, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->head($url);
        } catch (ConnectionException $e) {
            throw new ReceitaDownloadException("Sem resposta de {$url}: {$e->getMessage()}", previous: $e);
        }

        if ($response->status() === 404) {
            throw ReceitaDownloadException::missing($url);
        }

        $size = (int) $response->header('Content-Length');
        if (!$response->successful() || $size <= 0) {
            throw new ReceitaDownloadException("HEAD {$url}: HTTP {$response->status()}, Content-Length " . ($response->header('Content-Length') ?: 'ausente'));
        }

        return $size;
    }

    /** Continues $part from where it stopped; on a short read it stays on disk for the next attempt. */
    private function download(string $url, string $part, int $size, ?Closure $progress): void
    {
        clearstatcache(true, $part);
        $offset = is_file($part) ? filesize($part) : 0;
        if ($offset > $size) {
            $offset = 0;
        }

        if ($offset < $size) {
            $response = Http::withOptions(['stream' => true, 'read_timeout' => 120])
                ->connectTimeout(30)
                ->timeout(0)
                ->withHeaders($offset > 0 ? ['Range' => "bytes={$offset}-"] : [])
                ->get($url);

            // 200 to a Range request: the server sent the whole file again.
            $append = $offset > 0 && $response->status() === 206;
            if (!$append && $response->status() !== 200) {
                throw new ReceitaDownloadException("GET {$url}: HTTP {$response->status()}");
            }

            $this->write($response->toPsrResponse()->getBody(), $part, $append ? $offset : 0, $size, $progress);
        }

        clearstatcache(true, $part);
        $written = filesize($part);
        if ($written !== $size) {
            if ($written > $size) {
                unlink($part);
            }
            throw new ReceitaDownloadException(basename($url) . ": {$written} de {$size} bytes");
        }
    }

    private function write(StreamInterface $body, string $part, int $offset, int $size, ?Closure $progress): void
    {
        $out = fopen($part, $offset > 0 ? 'ab' : 'wb');

        try {
            $bytes = $offset;
            while (!$body->eof()) {
                $chunk = $body->read(self::CHUNK);
                if ($chunk === '') {
                    continue;
                }
                fwrite($out, $chunk);
                $bytes += strlen($chunk);
                $progress?->__invoke($bytes, $size);
            }
        } finally {
            fclose($out);
        }
    }
}

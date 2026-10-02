<?php

namespace Tests\Feature\Receita;

use App\Services\Receita\ReceitaDownloader;
use App\Services\Receita\ReceitaDownloadException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ReceitaDownloaderTest extends TestCase
{
    private const URL = 'https://receita.test/2026-09/Municipios.zip';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Http::preventStrayRequests();
        $this->dir = sys_get_temp_dir() . '/receita-download-' . uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** HEAD answers $size; GET answers $get($request). */
    private function fakeServer(int $size, \Closure $get): void
    {
        Http::fake([self::URL => fn (Request $request) => $request->method() === 'HEAD'
            ? Http::response('', 200, ['Content-Length' => (string) $size])
            : $get($request)]);
    }

    private function downloader(): ReceitaDownloader
    {
        return new ReceitaDownloader(dir: $this->dir);
    }

    public function test_downloads_the_file_at_the_published_size(): void
    {
        $this->fakeServer(10, fn () => Http::response('0123456789'));

        $path = $this->downloader()->fetch('2026-09', 'Municipios.zip');

        $this->assertSame("{$this->dir}/2026-09/Municipios.zip", $path);
        $this->assertSame('0123456789', file_get_contents($path));
        $this->assertFileDoesNotExist("{$path}.part");
    }

    public function test_resumes_a_partial_download(): void
    {
        File::ensureDirectoryExists("{$this->dir}/2026-09");
        file_put_contents("{$this->dir}/2026-09/Municipios.zip.part", '01234');
        $this->fakeServer(10, fn (Request $request) => $request->header('Range') === ['bytes=5-']
            ? Http::response('56789', 206)
            : Http::response('wrong', 500));

        $path = $this->downloader()->fetch('2026-09', 'Municipios.zip');

        $this->assertSame('0123456789', file_get_contents($path));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->header('Range') === ['bytes=5-']);
    }

    public function test_starts_over_when_the_server_ignores_the_range(): void
    {
        File::ensureDirectoryExists("{$this->dir}/2026-09");
        file_put_contents("{$this->dir}/2026-09/Municipios.zip.part", 'xxxxx');
        $this->fakeServer(10, fn () => Http::response('0123456789', 200));

        $path = $this->downloader()->fetch('2026-09', 'Municipios.zip');

        $this->assertSame('0123456789', file_get_contents($path));
    }

    public function test_fails_when_the_size_never_matches(): void
    {
        $this->fakeServer(10, fn () => Http::response('01234567', 200));

        try {
            $this->downloader()->fetch('2026-09', 'Municipios.zip');
            $this->fail('A short file was accepted');
        } catch (ReceitaDownloadException $e) {
            $this->assertStringContainsString('8 of 10 bytes', $e->getMessage());
        }

        $this->assertFileDoesNotExist("{$this->dir}/2026-09/Municipios.zip");
        Http::assertSentCount(4); // HEAD + 3 attempts
    }

    public function test_a_file_already_on_disk_is_not_downloaded_again(): void
    {
        File::ensureDirectoryExists("{$this->dir}/2026-09");
        file_put_contents("{$this->dir}/2026-09/Municipios.zip", 'local');
        Http::fake();

        $this->assertSame('local', file_get_contents($this->downloader()->fetch('2026-09', 'Municipios.zip')));
        Http::assertNothingSent();
    }

    public function test_latest_month_falls_back_to_the_previous_one(): void
    {
        Http::fake([
            'receita.test/2026-10/*' => Http::response('', 404),
            'receita.test/2026-09/*' => Http::response('', 200, ['Content-Length' => '43443']),
        ]);

        $this->assertSame('2026-09', $this->downloader()->latestMonth(Carbon::parse('2026-10-02')));
    }

    public function test_a_mirror_folder_without_month_placeholder(): void
    {
        $downloader = new ReceitaDownloader('https://mirror.test/arquivos/2026-09-14/', $this->dir);

        $this->assertSame('https://mirror.test/arquivos/2026-09-14/Socios0.zip', $downloader->url('2026-09', 'Socios0.zip'));
    }
}

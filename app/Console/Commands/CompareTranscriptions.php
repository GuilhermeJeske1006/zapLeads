<?php

namespace App\Console\Commands;

use App\Services\Transcription\AudioTranscriber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/** Runs the same voice notes through every provider that has a key, to choose one by ear. Billed. */
class CompareTranscriptions extends Command
{
    protected $signature = 'transcription:compare {arquivos* : audio files, e.g. voice notes exported from WhatsApp} {--language=pt}';

    protected $description = 'Transcribes audio files with each configured provider, side by side';

    public function handle(AudioTranscriber $transcriber): int
    {
        $providers = array_values(array_filter(
            array_keys(config('transcription.providers')),
            fn (string $provider) => $transcriber->isConfigured($provider),
        ));

        if ($providers === []) {
            $this->error('No provider has a key: set OPENAI_API_KEY and/or GROQ_API_KEY.');

            return self::FAILURE;
        }

        foreach ($this->argument('arquivos') as $path) {
            if (!File::isFile($path)) {
                $this->warn("{$path}: not found");
                continue;
            }

            $this->newLine();
            $this->info(basename($path));
            $mime = File::mimeType($path) ?: 'audio/ogg';

            foreach ($providers as $provider) {
                $start = microtime(true);
                try {
                    $text = $transcriber->transcribe(File::get($path), $mime, 0, $this->option('language'), $provider);
                } catch (\Throwable $e) {
                    $text = 'ERRO: ' . $e->getMessage();
                }
                $this->line(sprintf('  %-7s (%.1fs) %s', $provider, microtime(true) - $start, $text));
            }
        }

        return self::SUCCESS;
    }
}

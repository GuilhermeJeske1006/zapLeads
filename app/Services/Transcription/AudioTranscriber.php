<?php

namespace App\Services\Transcription;

use App\Services\Costs\UsageMeter;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Turns a voice note into text through the configured provider (config/transcription.php). The audio
 * is only passed on: nothing is written to disk.
 */
class AudioTranscriber
{
    /** WhatsApp sends Opus in OGG; the providers pick the decoder by the file's extension. */
    private const EXTENSIONS = [
        'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/opus' => 'ogg', 'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'm4a', 'audio/wav' => 'wav', 'audio/webm' => 'webm',
    ];

    public function __construct(
        private readonly UsageMeter $meter,
    ) {}

    /**
     * The length of an Ogg/Opus file (WhatsApp's voice notes), from the position of its last page,
     * counted at 48 kHz; 0 when it is something else.
     */
    public static function oggSeconds(string $audio): int
    {
        $page = strrpos($audio, 'OggS');
        if (!str_starts_with($audio, 'OggS') || !str_contains($audio, 'OpusHead') || strlen($audio) < $page + 14) {
            return 0;
        }

        return (int) ceil(max(0, unpack('P', substr($audio, $page + 6, 8))[1]) / 48000);
    }

    public function isConfigured(?string $provider = null): bool
    {
        return (string) ($this->settings($provider)['key'] ?? '') !== '';
    }

    /**
     * What was said, trimmed; '' when nothing could be understood.
     *
     * @param string  $audio    raw bytes
     * @param int     $seconds  the note's length, for the cost (0 when unknown)
     * @param ?string $language ISO 639-1, a hint that improves accuracy
     * @throws RuntimeException|\Illuminate\Http\Client\ConnectionException when the provider can't answer
     */
    public function transcribe(string $audio, string $mimeType, int $seconds = 0, ?string $language = null, ?string $provider = null): string
    {
        $provider ??= (string) config('transcription.provider');
        $settings = $this->settings($provider);

        if (!$this->isConfigured($provider)) {
            throw new RuntimeException("Transcription provider [{$provider}] has no key.");
        }

        $mime = strtolower(trim(explode(';', $mimeType)[0]));
        $name = 'audio.' . (self::EXTENSIONS[$mime] ?? 'ogg');

        $response = Http::withToken($settings['key'])
            ->timeout(30)
            ->retry(2, 1000, throw: false)
            ->attach('file', $audio, $name)
            ->post("{$settings['base_url']}/audio/transcriptions", array_filter([
                'model'           => $settings['model'],
                'language'        => $language,
                'response_format' => 'json',
            ]));

        if (!$response->successful()) {
            throw new RuntimeException("Transcription failed: HTTP {$response->status()} " . mb_substr($response->body(), 0, 300));
        }

        $this->meter->transcription($provider, $settings['model'], $seconds);

        return trim((string) $response->json('text'));
    }

    /** @return array{base_url?: string, key?: ?string, model?: string} */
    private function settings(?string $provider): array
    {
        $provider ??= (string) config('transcription.provider');

        return (array) config("transcription.providers.{$provider}");
    }
}

<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Convierte una nota de voz en texto con un proveedor compatible con OpenAI.
 * Por defecto usa Groq (tiene plan gratuito) y las variables propias de transcription.
 */
class AudioTranscriber
{
    private const MAX_BYTES = 25 * 1024 * 1024;

    public function enabled(): bool
    {
        $provider = strtolower(trim((string) config('services.transcription.provider', '')));

        return $provider !== ''
            && $provider !== 'none'
            && filled(config('services.transcription.api_key'))
            && filled(config('services.transcription.base_url'));
    }

    public function transcribe(string $bytes, string $filename, string $mime): ?string
    {
        if (! $this->enabled() || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $url = rtrim((string) config('services.transcription.base_url'), '/').'/audio/transcriptions';
        $timeout = max(5, (int) config('services.transcription.timeout', 30));

        try {
            $response = Http::withToken((string) config('services.transcription.api_key'))
                ->acceptJson()
                ->timeout($timeout)
                ->attach('file', $bytes, $filename, ['Content-Type' => $mime])
                ->post($url, array_filter([
                    'model' => (string) config('services.transcription.model'),
                    'language' => (string) config('services.transcription.language', 'es'),
                    'response_format' => 'json',
                    'temperature' => 0,
                    'prompt' => (string) config('services.transcription.prompt'),
                ], fn ($value) => $value !== ''));
        } catch (Throwable $e) {
            Log::warning('Transcripción de audio sin respuesta', ['error' => class_basename($e)]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Transcripción de audio rechazada', ['status' => $response->status()]);

            return null;
        }

        $text = $response->json('text');
        if (! is_string($text)) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return $text !== '' ? $text : null;
    }
}

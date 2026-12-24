<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cliente para modelos compatibles con OpenAI (chat y visión).
 *
 * Se usa como apoyo conversacional del bot y para entender fotos. Si no hay
 * llave configurada o el proveedor falla, devuelve null y el bot sigue con sus
 * reglas y respuestas propias.
 */
class WhatsAppAi
{
    private const MAX_IMAGE_BYTES = 15 * 1024 * 1024;

    public function enabled(): bool
    {
        $provider = strtolower(trim((string) config('services.ai.provider', '')));

        return $provider !== ''
            && $provider !== 'none'
            && filled(config('services.ai.api_key'))
            && filled(config('services.ai.base_url'));
    }

    public function describeImage(string $bytes, string $mime, ?string $caption = null): ?string
    {
        if (! $this->enabled() || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $mime = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $mime : 'image/jpeg';

        $prompt = 'Eres el asesor visual de una barbería en Colombia. Mira la foto y descríbela en español, '
            .'en 2 o 3 frases, pensando en si el cliente pide ese estilo de corte: tipo de corte, degradado, '
            .'largo, barba, color o forma del cabello. Si hay una persona, describe solo el cabello y el estilo, '
            .'sin identificarla ni suponer datos personales. Si la foto no es de cabello o de barbería, dilo con naturalidad.';

        if (filled($caption)) {
            $prompt .= ' El cliente acompañó la foto con este mensaje: '.trim((string) $caption);
        }

        $content = [
            ['type' => 'text', 'text' => $prompt],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)]],
        ];

        return $this->request(
            [['role' => 'user', 'content' => $content]],
            (string) config('services.ai.vision_model', 'qwen/qwen3.8-27b'),
            260,
            0.2,
        );
    }

    public function chat(array $messages, ?string $model = null, int $maxTokens = 320, float $temperature = 0.6): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->request(
            $messages,
            $model ?: (string) config('services.ai.model', 'openai/gpt-oss-20b'),
            $maxTokens,
            $temperature,
        );
    }

    private function request(array $messages, string $model, int $maxTokens, float $temperature): ?string
    {
        $url = rtrim((string) config('services.ai.base_url'), '/').'/chat/completions';
        $timeout = max(5, (int) config('services.ai.timeout', 20));

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $temperature,
            'max_completion_tokens' => max(16, $maxTokens),
        ];

        if (str_contains($model, 'gpt-oss') && str_contains($url, 'api.groq.com')) {
            $payload['reasoning_effort'] = 'low';
        }

        try {
            $response = Http::withToken((string) config('services.ai.api_key'))
                ->acceptJson()
                ->timeout($timeout)
                ->post($url, $payload);
        } catch (Throwable $e) {
            Log::warning('WhatsApp IA sin respuesta', ['error' => class_basename($e)]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('WhatsApp IA rechazada', ['status' => $response->status()]);

            return null;
        }

        $text = $response->json('choices.0.message.content');
        if (! is_string($text)) {
            return null;
        }

        $text = trim((string) preg_replace('/[ \t]+/u', ' ', strip_tags($text)));
        $text = trim(str_replace(['**', '__', '`'], ['*', '', ''], $text));

        if ($text === '') {
            return null;
        }

        return Str::limit($text, 1200, '…');
    }
}

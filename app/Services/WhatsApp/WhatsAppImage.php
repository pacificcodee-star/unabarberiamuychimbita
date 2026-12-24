<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Descarga la foto entrante desde Evolution API, la guarda en el disco privado
 * para mostrarla en el panel y obtiene una descripción interna para el bot.
 */
class WhatsAppImage
{
    /** MIME recibidos por WhatsApp → extensión y MIME canónico para servir al navegador. */
    private const IMAGE_TYPES = [
        'image/jpeg' => ['jpg', 'image/jpeg'],
        'image/jpg' => ['jpg', 'image/jpeg'],
        'image/pjpeg' => ['jpg', 'image/jpeg'],
        'image/png' => ['png', 'image/png'],
        'image/webp' => ['webp', 'image/webp'],
        'image/gif' => ['gif', 'image/gif'],
    ];

    private const MAX_BYTES = 15 * 1024 * 1024;

    public function __construct(
        private readonly EvolutionClient $evolution,
        private readonly WhatsAppAi $ai,
    ) {}

    /**
     * Deja la foto disponible en el panel y su descripción como contexto interno del bot.
     * Nunca lanza: si la descarga o el análisis fallan, el bot responde con su texto propio.
     */
    public function process(WhatsAppMessage $message): void
    {
        if ($message->type !== 'image' || $message->direction !== WhatsAppMessage::DIRECTION_IN) {
            return;
        }

        $bytes = $this->imageBytes($message);

        if ($bytes === null || blank($message->media_path) || filled($message->media_context)) {
            return;
        }

        try {
            $description = $this->ai->describeImage($bytes, $message->imageMime(), $message->body);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo analizar la foto', [
                'message' => $message->id,
                'error' => class_basename($e),
            ]);
            $description = null;
        }

        if ($description === null || trim($description) === '') {
            return;
        }

        // La descripción es solo contexto interno: no se guarda en el cuerpo ni se muestra en el chat.
        $message->forceFill(['media_context' => Str::limit(trim($description), 2000, '…')])->save();
        app(WhatsAppLive::class)->changed((int) $message->conversation_id);
    }

    private function imageBytes(WhatsAppMessage $message): ?string
    {
        $disk = Storage::disk('local');

        if ($message->hasStoredImage() && $disk->exists((string) $message->media_path)) {
            $stored = $disk->get((string) $message->media_path);

            return is_string($stored) ? $stored : null;
        }

        try {
            $raw = is_array($message->raw) ? $message->raw : [];
            $media = $raw !== [] ? $this->evolution->fetchMedia($raw) : null;

            if (! is_array($media)) {
                return null;
            }

            $encoded = $media['base64'] ?? null;
            if (! is_string($encoded) || trim($encoded) === '') {
                return null;
            }

            if (str_starts_with($encoded, 'data:')) {
                $comma = strpos($encoded, ',');
                if ($comma === false) {
                    return null;
                }
                $encoded = substr($encoded, $comma + 1);
            }

            if (strlen($encoded) > (int) ceil(self::MAX_BYTES * 4 / 3) + 1024) {
                Log::warning('WhatsApp: foto demasiado grande', ['message' => $message->id]);

                return null;
            }

            $bytes = base64_decode((string) preg_replace('/\s+/', '', $encoded), true);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                return null;
            }

            [$extension, $mime] = $this->resolveType($media, $raw);
            $path = sprintf(
                'whatsapp/image/%d/%d-%s.%s',
                $message->conversation_id,
                $message->id,
                Str::lower(Str::random(10)),
                $extension,
            );

            if (! $disk->put($path, $bytes)) {
                Log::warning('WhatsApp: no se pudo guardar la foto', ['message' => $message->id]);

                return null;
            }

            $message->forceFill(['media_path' => $path, 'media_mime' => $mime])->save();
            $this->refreshPreview($message, filled($message->body) ? (string) $message->body : '📷 Foto');
            app(WhatsAppLive::class)->changed((int) $message->conversation_id);

            return $bytes;
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo descargar la foto', [
                'message' => $message->id,
                'error' => class_basename($e),
            ]);

            return null;
        }
    }

    /** @return array{0: string, 1: string} */
    private function resolveType(array $media, array $raw): array
    {
        $candidates = [
            $media['mimetype'] ?? null,
            $media['mimeType'] ?? null,
            data_get($raw, 'message.imageMessage.mimetype'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $normalized = strtolower(trim(explode(';', $candidate)[0]));
            if (isset(self::IMAGE_TYPES[$normalized])) {
                return self::IMAGE_TYPES[$normalized];
            }
        }

        // WhatsApp normalmente reenvía las fotos como JPEG.
        return self::IMAGE_TYPES['image/jpeg'];
    }

    private function refreshPreview(WhatsAppMessage $message, string $preview): void
    {
        $conversation = $message->conversation;

        if (! $conversation) {
            return;
        }

        if ((int) $conversation->messages()->max('id') === (int) $message->id) {
            $conversation->forceFill(['last_message_preview' => Str::limit($preview, 250, '')])->save();
        }
    }
}

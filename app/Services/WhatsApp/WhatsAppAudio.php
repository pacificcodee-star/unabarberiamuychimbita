<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Descarga la nota de voz entrante desde Evolution API, la guarda en el disco
 * privado (compartido por web y queue) y la transcribe para que el bot pueda actuar.
 */
class WhatsAppAudio
{
    /** MIME recibidos por WhatsApp → extensión y MIME canónico para servir al navegador. */
    private const AUDIO_TYPES = [
        'audio/ogg' => ['ogg', 'audio/ogg'],
        'audio/opus' => ['ogg', 'audio/ogg'],
        'application/ogg' => ['ogg', 'audio/ogg'],
        'audio/mpeg' => ['mp3', 'audio/mpeg'],
        'audio/mp3' => ['mp3', 'audio/mpeg'],
        'audio/mp4' => ['m4a', 'audio/mp4'],
        'audio/m4a' => ['m4a', 'audio/mp4'],
        'audio/x-m4a' => ['m4a', 'audio/mp4'],
        'audio/aac' => ['aac', 'audio/aac'],
        'audio/amr' => ['amr', 'audio/amr'],
        'audio/webm' => ['webm', 'audio/webm'],
        'audio/wav' => ['wav', 'audio/wav'],
        'audio/x-wav' => ['wav', 'audio/wav'],
        'audio/flac' => ['flac', 'audio/flac'],
        'audio/x-flac' => ['flac', 'audio/flac'],
    ];

    private const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private readonly EvolutionClient $evolution,
        private readonly AudioTranscriber $transcriber,
    ) {}

    /**
     * Deja el audio disponible en el panel y la transcripción como contexto interno del bot.
     * Nunca lanza: un fallo de descarga o transcripción lo maneja el bot con un aviso.
     */
    public function process(WhatsAppMessage $message): ?string
    {
        if ($message->type !== 'audio' || $message->direction !== WhatsAppMessage::DIRECTION_IN) {
            return null;
        }

        if (filled($message->media_context)) {
            return (string) $message->media_context;
        }

        $bytes = $this->audioBytes($message);

        if ($bytes === null || blank($message->media_path)) {
            return null;
        }

        try {
            $transcript = $this->transcriber->transcribe(
                $bytes,
                basename((string) $message->media_path),
                $message->audioMime(),
            );
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo transcribir la nota de voz', [
                'message' => $message->id,
                'error' => class_basename($e),
            ]);
            $transcript = null;
        }

        if ($transcript === null || trim($transcript) === '') {
            return null;
        }

        // El texto escuchado es solo contexto interno: el cliente no lo ve en el chat ni en el panel.
        $context = Str::limit(trim($transcript), 5000, '…');
        $message->forceFill(['media_context' => $context])->save();
        app(WhatsAppLive::class)->changed((int) $message->conversation_id);

        return $context;
    }

    private function audioBytes(WhatsAppMessage $message): ?string
    {
        $disk = Storage::disk('local');

        if ($message->hasStoredAudio() && $disk->exists((string) $message->media_path)) {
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
                Log::warning('WhatsApp: nota de voz demasiado grande', ['message' => $message->id]);

                return null;
            }

            $bytes = base64_decode((string) preg_replace('/\s+/', '', $encoded), true);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                return null;
            }

            [$extension, $mime] = $this->resolveType($media, $raw);
            $path = sprintf(
                'whatsapp/audio/%d/%d-%s.%s',
                $message->conversation_id,
                $message->id,
                Str::lower(Str::random(10)),
                $extension,
            );

            if (! $disk->put($path, $bytes)) {
                Log::warning('WhatsApp: no se pudo guardar la nota de voz', ['message' => $message->id]);

                return null;
            }

            $message->forceFill(['media_path' => $path, 'media_mime' => $mime])->save();
            $this->refreshPreview($message, '🎙️ Nota de voz');
            app(WhatsAppLive::class)->changed((int) $message->conversation_id);

            return $bytes;
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo descargar la nota de voz', [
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
            data_get($raw, 'message.audioMessage.mimetype'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $normalized = strtolower(trim(explode(';', $candidate)[0]));
            if (isset(self::AUDIO_TYPES[$normalized])) {
                return self::AUDIO_TYPES[$normalized];
            }
        }

        // WhatsApp PTT estándar: OGG con Opus.
        return self::AUDIO_TYPES['audio/ogg'];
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

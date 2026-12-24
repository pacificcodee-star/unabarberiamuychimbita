<?php

namespace App\Models;

use App\Services\WhatsApp\WhatsAppLive;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensaje individual de una conversación de WhatsApp. */
class WhatsAppMessage extends Model
{
    /** Laravel pluralizaría "WhatsAppMessage" como whats_app_messages. */
    protected $table = 'whatsapp_messages';

    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    /** Estados que manda WhatsApp vía evento messages.update. */
    public const STATUSES = [
        'sent' => 'Enviado',
        'delivered' => 'Entregado',
        'read' => 'Leído',
        'failed' => 'Fallido',
    ];

    protected $fillable = [
        'conversation_id',
        'direction',
        'type',
        'body',
        'media_path',
        'media_mime',
        'media_context',
        'evolution_id',
        'status',
        'sender_name',
        'raw',
    ];

    protected function casts(): array
    {
        return [
            'raw' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn (self $message) => app(WhatsAppLive::class)->changed($message->conversation_id));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversation::class, 'conversation_id');
    }

    public function isIncoming(): bool
    {
        return $this->direction === self::DIRECTION_IN;
    }

    public function hasStoredAudio(): bool
    {
        return $this->type === 'audio'
            && is_string($this->media_path)
            && preg_match('#\Awhatsapp/audio/\d+/\d+-[a-z0-9]{10}\.(ogg|mp3|m4a|aac|amr|webm|wav|flac)\z#', $this->media_path) === 1;
    }

    public function hasStoredImage(): bool
    {
        return $this->type === 'image'
            && is_string($this->media_path)
            && preg_match('#\Awhatsapp/image/\d+/\d+-[a-z0-9]{10}\.(jpg|jpeg|png|webp|gif)\z#', $this->media_path) === 1;
    }

    public function imageUrl(): ?string
    {
        return $this->hasStoredImage()
            ? route('whatsapp.chat.image', ['conversation' => $this->conversation_id, 'message' => $this->id], false)
            : null;
    }

    public function imageMime(): string
    {
        $mime = strtolower(trim(explode(';', (string) $this->media_mime)[0]));

        return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $mime : 'image/jpeg';
    }

    public function audioUrl(): ?string
    {
        return $this->hasStoredAudio()
            ? route('whatsapp.chat.audio', ['conversation' => $this->conversation_id, 'message' => $this->id], false)
            : null;
    }

    public function audioMime(): string
    {
        $mime = strtolower(trim(explode(';', (string) $this->media_mime)[0]));

        return str_starts_with($mime, 'audio/') ? $mime : 'audio/ogg';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ($this->status ? ucfirst($this->status) : '—');
    }
}

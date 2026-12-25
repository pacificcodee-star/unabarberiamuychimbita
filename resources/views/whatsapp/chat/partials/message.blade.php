{{-- Un globo del chat dentro del iPhone. Separador de día cuando cambia la fecha ($previousDay). --}}
@php
    $incoming = $message->direction === \App\Models\WhatsAppMessage::DIRECTION_IN;
    $day = $message->created_at?->format('d/m/Y');
    $ticks = ['read' => 'is-read', 'delivered' => 'is-delivered', 'sent' => 'is-sent', 'failed' => 'is-failed'][$message->status] ?? 'is-sent';
@endphp
@if(($previousDay ?? null) !== $day && $day)
    <div class="ios-day" data-day="{{ $day }}"><span>{{ $message->created_at->isToday() ? 'Hoy' : ($message->created_at->isYesterday() ? 'Ayer' : $message->created_at->locale('es')->translatedFormat('j \d\e F')) }}</span></div>
@endif
<div class="ios-row {{ $incoming ? 'is-in' : 'is-out' }}" data-chat-message="{{ $message->id }}" data-updated-at="{{ $message->updated_at?->toIso8601String() }}" data-signature="{{ $message->type }}|{{ $message->audioUrl() }}|{{ $message->imageUrl() }}">
    <div class="ios-bubble{{ $message->type === 'audio' && $message->audioUrl() ? ' has-audio' : '' }}">
        @if($message->type === 'audio')
            @if($message->audioUrl())
                <div class="wa-audio ios-audio" data-wa-audio data-seed="{{ $message->id }}">
                    <audio class="wa-audio-el" preload="metadata" src="{{ $message->audioUrl() }}"></audio>
                    <span class="wa-audio-side">
                        <span class="wa-audio-avatar" aria-hidden="true"><i class="bi bi-person-fill"></i><span class="wa-audio-mic"><i class="bi bi-mic-fill"></i></span></span>
                        <button type="button" class="wa-audio-speed" aria-label="Cambiar velocidad de reproducción">1x</button>
                    </span>
                    <button type="button" class="wa-audio-toggle" aria-label="Reproducir nota de voz"><i class="bi bi-play-fill" aria-hidden="true"></i></button>
                    <div class="wa-audio-main">
                        <div class="wa-audio-wave" role="slider" tabindex="0" aria-label="Posición de la nota de voz" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                            <span class="wa-audio-bars" aria-hidden="true"></span>
                            <span class="wa-audio-bars is-progress" aria-hidden="true"></span>
                            <span class="wa-audio-thumb" aria-hidden="true"></span>
                        </div>
                        <span class="wa-audio-time">--:--</span>
                    </div>
                </div>
            @else
                <em class="ios-text ios-media">[nota de voz]</em>
            @endif
        @elseif($message->type === 'image')
            @if($message->imageUrl())
                <a class="ios-image-link" href="{{ $message->imageUrl() }}" target="_blank" rel="noopener noreferrer" aria-label="Abrir foto del cliente">
                    <img class="ios-image" src="{{ $message->imageUrl() }}" alt="Foto enviada por el cliente" loading="lazy">
                </a>
            @else
                <em class="ios-text ios-media">[foto]</em>
            @endif
            @if(filled($message->body))
                <span class="ios-text ios-caption">{{ $message->body }}</span>
            @endif
        @elseif($message->type === 'text' && filled($message->body))
            <span class="ios-text">{{ $message->body }}</span>
        @else
            <em class="ios-text ios-media">[{{ $message->type === 'text' ? 'sin texto' : $message->type }}]</em>
        @endif
        <span class="ios-meta">
            {{ $message->created_at?->format('H:i') }}
            @unless($incoming)
                <span class="ios-ticks {{ $ticks }}" title="{{ $message->statusLabel() }}" aria-label="{{ $message->statusLabel() }}">
                    @if($message->status === 'failed')<i class="bi bi-exclamation-circle-fill"></i>@elseif(in_array($message->status, ['read', 'delivered'], true))<i class="bi bi-check2-all"></i>@else<i class="bi bi-check2"></i>@endif
                </span>
            @endunless
        </span>
    </div>
</div>

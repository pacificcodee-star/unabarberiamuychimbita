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
                <audio class="ios-audio" controls preload="metadata" aria-label="Nota de voz" src="{{ $message->audioUrl() }}"></audio>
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

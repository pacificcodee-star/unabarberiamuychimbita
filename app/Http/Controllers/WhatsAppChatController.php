<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\WhatsappBotService;
use App\Services\WhatsApp\WhatsAppInbox;
use App\Services\WhatsApp\WhatsAppLive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Chat de WhatsApp del panel: bandeja de conversaciones y envío manual del equipo.
 * El bot automático queda pausable por conversación desde esta misma pantalla.
 */
class WhatsAppChatController extends Controller
{
    public function __construct(private readonly WhatsAppInbox $inbox) {}

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $digits = preg_replace('/\D+/', '', $search);
        $username = mb_strtolower(ltrim($search, '@'), 'UTF-8');

        $conversations = WhatsAppConversation::query()
            ->with('lastMessage')
            ->when($search !== '', function ($query) use ($search, $digits, $username) {
                $query->where(function ($q) use ($search, $digits, $username) {
                    $q->where('client_name', 'like', "%{$search}%");
                    if ($digits !== '') {
                        $q->orWhere('phone', 'like', "%{$digits}%");
                    }
                    if ($username !== '') {
                        $q->orWhereRaw('LOWER(username) LIKE ?', ['%'.$username.'%']);
                    }
                });
            })
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->paginate(20)
            ->withQueryString();

        return view('whatsapp.chat.index', [
            'conversations' => $conversations,
            'search' => $search,
            'unreadTotal' => WhatsAppConversation::unreadTotal(),
        ]);
    }

    public function show(Request $request, string $conversation)
    {
        $chat = ctype_digit($conversation) ? WhatsAppConversation::query()->find($conversation) : null;

        if (! $chat) {
            abort_if($request->expectsJson(), 404);

            return redirect()->route('whatsapp.chat.index');
        }

        $chat->load(['messages' => fn ($query) => $query->latest('id')->limit(200)])->load('lastMessage');
        $chat->markAsRead();

        return view('whatsapp.chat.show', [
            'conversation' => $chat,
            'messages' => $chat->messages->sortBy('id')->values(),
        ]);
    }

    /** Refresco del hilo sin recargar la página (JSON). */
    public function messages(WhatsAppConversation $conversation, Request $request): JsonResponse
    {
        $after = (int) $request->query('after', 0);

        $messages = $conversation->messages()
            ->where('id', '>', $after)
            ->orderBy('id')
            ->get();

        // Un audio o una foto llegan primero vacíos y se completan en segundo plano (descarga/análisis).
        // Se reenvían los recientes que ya tienen archivo para que el hilo muestre el reproductor o la foto.
        $updated = $after > 0
            ? $conversation->messages()
                ->where('id', '<=', $after)
                ->whereIn('type', ['audio', 'image'])
                ->whereNotNull('media_path')
                ->where('updated_at', '>=', now()->subMinutes(30))
                ->orderByDesc('updated_at')
                ->limit(50)
                ->get()
                ->sortBy('id')
                ->values()
            : collect();

        if ($after > 0) {
            $conversation->markAsRead();
        }

        $conversation->refresh();
        $receipts = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)
            ->latest('id')->limit(30)->get(['id', 'status']);

        return response()->json([
            'messages' => $messages->map(fn (WhatsAppMessage $message) => $this->presentMessage($message)),
            'updated' => $updated->map(fn (WhatsAppMessage $message) => $this->presentMessage($message)),
            'unread' => $conversation->unread_count,
            'receipts' => $receipts->map(fn (WhatsAppMessage $message) => [
                'id' => $message->id, 'status' => $message->statusLabel(), 'status_key' => $message->status,
            ]),
            'bot_active' => $conversation->bot_active,
            'advisor_wait_until' => $conversation->advisor_wait_until?->toIso8601String(),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Devuelve la nota de voz guardada en el disco privado (soporta saltos/seek del reproductor). */
    public function audio(WhatsAppConversation $conversation, WhatsAppMessage $message)
    {
        abort_unless((int) $message->conversation_id === (int) $conversation->id, 404);
        abort_unless($message->type === 'audio' && $message->hasStoredAudio(), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists((string) $message->media_path), 404);

        return response()->file($disk->path((string) $message->media_path), [
            'Content-Type' => $message->audioMime(),
            'Content-Disposition' => 'inline; filename="'.basename((string) $message->media_path).'"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Devuelve la foto guardada en el disco privado para verla en el panel. */
    public function image(WhatsAppConversation $conversation, WhatsAppMessage $message)
    {
        abort_unless((int) $message->conversation_id === (int) $conversation->id, 404);
        abort_unless($message->type === 'image' && $message->hasStoredImage(), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists((string) $message->media_path), 404);

        return response()->file($disk->path((string) $message->media_path), [
            'Content-Type' => $message->imageMime(),
            'Content-Disposition' => 'inline; filename="'.basename((string) $message->media_path).'"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function presentMessage(WhatsAppMessage $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'body' => $message->body,
            'type' => $message->type,
            'status' => $message->statusLabel(),
            'sender_name' => $message->sender_name,
            'created_at' => $message->created_at?->format('d/m/Y H:i'),
            'updated_at' => $message->updated_at?->toIso8601String(),
            'audio_url' => $message->audioUrl(),
            'image_url' => $message->imageUrl(),
            'status_key' => $message->status,
            'time' => $message->created_at?->format('H:i'),
            'day' => $message->created_at?->format('d/m/Y'),
        ];
    }

    public function authorizeLive(Request $request, WhatsAppConversation $conversation, WhatsAppLive $live): JsonResponse
    {
        abort_unless(config('reverb.chat_enabled'), 404);
        abort_unless($request->user()->active, 403);

        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D'],
            'channel_name' => ['required', 'string', Rule::in([WhatsAppLive::channel($conversation->id)])],
        ]);

        return response()->json($live->authorize($conversation->id, $validated['socket_id']))
            ->header('Cache-Control', 'private, no-store');
    }

    /** Envía un mensaje del equipo (izquierda → derecha en el hilo). */
    public function send(Request $request, WhatsAppConversation $conversation): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], [
            'body.required' => 'Escribe un mensaje antes de enviarlo.',
            'body.max' => 'El mensaje no puede pasar de 2000 caracteres.',
        ]);

        $sentAt = now();
        $sent = $this->inbox->send($conversation, trim($validated['body']), sender: $request->user()->name ?: 'Equipo');
        if ($sent) {
            $conversation->advisorReplied($sentAt);
        }

        $message = $sent
            ? 'Mensaje enviado.'
            : 'No se pudo enviar. Revisa la conexión de WhatsApp (menú WhatsApp) y que Evolution API esté en línea.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $sent ? 200 : 502);
        }

        return back()->with($sent ? 'success' : 'error', $message);
    }

    /**
     * Elimina el chat de la bandeja del panel con todos sus mensajes.
     * No borra nada del teléfono ni de WhatsApp: si el cliente vuelve a escribir, aparece como chat nuevo.
     */
    public function destroy(WhatsAppConversation $conversation, WhatsappBotService $bot): RedirectResponse
    {
        $name = $conversation->contactLabel();

        $bot->forgetConversation($conversation->botIdentity());
        $conversation->delete(); // los mensajes se borran en cascada

        return redirect()
            ->route('whatsapp.chat.index')
            ->with('success', 'Chat con '.$name.' eliminado de la bandeja.');
    }

    /** Pausa o reanuda el bot automático para este chat (útil cuando responde el equipo). */
    public function toggleBot(WhatsAppConversation $conversation): RedirectResponse
    {
        $conversation->update(['bot_active' => ! $conversation->bot_active, 'advisor_wait_until' => null]);

        return back()->with(
            'success',
            $conversation->bot_active
                ? 'Bot automático activado para este chat.'
                : 'Bot automático pausado para este chat: ahora responde el equipo.'
        );
    }
}

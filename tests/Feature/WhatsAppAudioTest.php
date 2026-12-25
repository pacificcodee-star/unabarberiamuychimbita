<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Notas de voz de WhatsApp: se descargan desde Evolution, se guardan en el disco
 * privado, se reproducen en el panel y su transcripción alimenta al bot existente.
 */
class WhatsAppAudioTest extends TestCase
{
    use RefreshDatabase;

    private const APIKEY = 'audio-secret-123';

    private const AUDIO_BYTES = "OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00\x01\x02\x03\x04";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-18 10:00:00')); // miércoles, en horario

        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.webhook_secret' => self::APIKEY,
            'services.evolution.instance' => 'barberia',
            'services.evolution.bot_enabled' => true,
            'services.evolution.reply_delay_seconds' => 0,
            'services.evolution.send_gap_ms' => 0,
            'services.transcription.provider' => 'groq',
            'services.transcription.api_key' => 'groq-test-key',
            'services.transcription.base_url' => 'https://groq.test/openai/v1',
            'services.transcription.model' => 'whisper-large-v3-turbo',
            'services.transcription.language' => 'es',
            'services.transcription.timeout' => 10,
            'services.transcription.prompt' => '',
        ]);

        Storage::fake('local');
        Service::create(['name' => 'Corte', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
    }

    public function test_nota_de_voz_se_descarga_transcribe_y_el_bot_inicia_la_cita(): void
    {
        $this->fakeApis('Hola, quiero agendar una cita para mañana');

        $this->enviarAudio('AUD-AGENDA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-AGENDA')->firstOrFail();
        $conversation = $message->conversation;

        $this->assertSame('audio', $message->type);
        $this->assertNull($message->body);
        $this->assertSame('Hola, quiero agendar una cita para mañana', $message->media_context);
        $this->assertStringStartsWith('whatsapp/audio/'.$conversation->id.'/'.$message->id.'-', $message->media_path);
        $this->assertSame('audio/ogg', $message->media_mime);
        $this->assertTrue(Storage::disk('local')->exists($message->media_path));
        $this->assertSame(self::AUDIO_BYTES, Storage::disk('local')->get($message->media_path));

        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.test/chat/getBase64FromMediaMessage/barberia'
            && $request->method() === 'POST'
            && $request['convertToMp4'] === false
            && ($request['message']['key']['id'] ?? null) === 'AUD-AGENDA'
            && $request->hasHeader('apikey', 'global-key'));

        Http::assertSent(fn ($request) => $request->url() === 'https://groq.test/openai/v1/audio/transcriptions'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer groq-test-key'));

        $flow = Cache::get('wa.bot.flow.'.$conversation->botIdentity());
        $this->assertSame('book_name', $flow['step'] ?? null);
        $this->assertSame('cita', $flow['data']['mode'] ?? null);

        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('nombre y apellido', (string) $reply->body);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/barberia')
            && $request['number'] === '573001234567'
            && str_contains((string) $request['text'], 'Vamos a agendar tu cita'));
    }

    public function test_audio_continua_un_flujo_abierto_con_el_texto_escuchado(): void
    {
        $jid = '573001234567@s.whatsapp.net';
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'book_name',
            'data' => ['mode' => 'cita'],
            'history' => [['step' => 'menu', 'data' => []]],
        ], now()->addMinutes(30));
        $this->fakeApis('Ana Gómez');

        $this->enviarAudio('AUD-NOMBRE', $jid)->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-NOMBRE')->firstOrFail();
        $this->assertNull($message->body);
        $this->assertSame('Ana Gómez', $message->media_context);
        $this->assertSame('book_service', Cache::get('wa.bot.flow.573001234567')['step'] ?? null);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/barberia')
            && str_contains((string) $request['text'], 'servicio'));
    }

    public function test_audio_se_escucha_en_el_panel_y_aparece_en_el_refresco_del_hilo(): void
    {
        $this->fakeApis('Quiero un turno');
        $this->enviarAudio('AUD-PANEL')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-PANEL')->firstOrFail();
        $conversation = $message->conversation;
        $url = route('whatsapp.chat.audio', ['conversation' => $conversation, 'message' => $message], false);
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);

        $this->actingAs($admin)->get(route('whatsapp.chat.show', $conversation))
            ->assertOk()
            ->assertSee('ios-audio', false)
            ->assertSee('ios-bubble has-audio', false)
            ->assertSee('data-wa-audio', false)
            ->assertSee('wa-audio-avatar', false)
            ->assertSee('wa-audio-wave', false)
            ->assertSee('wa-audio-speed', false)
            ->assertSee($url, false)
            ->assertDontSee('Quiero un turno');

        $response = $this->actingAs($admin)->get($url);
        $response->assertOk()->assertHeader('Content-Type', 'audio/ogg');
        $this->assertSame(self::AUDIO_BYTES, $response->streamedContent());

        $range = $this->actingAs($admin)->get($url, ['Range' => 'bytes=0-3']);
        $range->assertStatus(206);
        $this->assertSame(substr(self::AUDIO_BYTES, 0, 4), $range->streamedContent());

        $this->actingAs($admin)->getJson(route('whatsapp.chat.messages', [
            'conversation' => $conversation,
            'after' => 0,
        ]))->assertOk()
            ->assertJsonPath('messages.0.id', $message->id)
            ->assertJsonPath('messages.0.audio_url', $url)
            ->assertJsonPath('messages.0.body', null)
            ->assertJsonMissingPath('messages.0.media_context');

        $lastId = (int) $conversation->messages()->max('id');
        $this->actingAs($admin)->getJson(route('whatsapp.chat.messages', [
            'conversation' => $conversation,
            'after' => $lastId,
        ]))->assertOk()
            ->assertJsonCount(0, 'messages')
            ->assertJsonPath('updated.0.id', $message->id)
            ->assertJsonPath('updated.0.audio_url', $url)
            ->assertJsonPath('updated.0.body', null)
            ->assertJsonMissingPath('updated.0.media_context');
    }

    public function test_audio_solo_lo_puede_escuchar_personal_autenticado_de_su_conversacion(): void
    {
        $this->fakeApis('Hola');
        $this->enviarAudio('AUD-PRIVADO')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-PRIVADO')->firstOrFail();
        $conversation = $message->conversation;
        $other = WhatsAppConversation::query()->create([
            'phone' => '573001111222',
            'jid' => '573001111222@s.whatsapp.net',
        ]);
        $url = route('whatsapp.chat.audio', ['conversation' => $conversation, 'message' => $message], false);

        $this->get($url)->assertRedirect(); // sin sesión no se sirve

        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->actingAs($admin)->get(route('whatsapp.chat.audio', [
            'conversation' => $other,
            'message' => $message,
        ]))->assertNotFound();
    }

    public function test_si_falla_la_transcripcion_guarda_el_audio_y_pide_texto_sin_perder_el_flujo(): void
    {
        $this->fakeApis('', transcriptionStatus: 500);
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'book_name',
            'data' => ['mode' => 'cita'],
            'history' => [],
        ], now()->addMinutes(30));

        $this->enviarAudio('AUD-ERROR-TEXTO')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-ERROR-TEXTO')->firstOrFail();
        $this->assertNull($message->body);
        $this->assertTrue($message->hasStoredAudio());
        $this->assertTrue(Storage::disk('local')->exists($message->media_path));

        $reply = $message->conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('No pude escuchar bien tu nota de voz', (string) $reply->body);
        $this->assertSame('book_name', Cache::get('wa.bot.flow.573001234567')['step'] ?? null);
    }

    public function test_si_falla_la_descarga_pide_texto_y_no_rompe_la_conversacion(): void
    {
        $this->fakeApis('No importa', mediaStatus: 500);

        $this->enviarAudio('AUD-ERROR-MEDIA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-ERROR-MEDIA')->firstOrFail();
        $this->assertNull($message->body);
        $this->assertNull($message->media_path);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/audio/transcriptions'));

        $reply = $message->conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('No pude escuchar bien tu nota de voz', (string) $reply->body);
    }

    public function test_sin_llave_de_transcripcion_guarda_el_audio_para_escucharlo_y_pide_texto(): void
    {
        config(['services.transcription.api_key' => '']);
        $this->fakeApis('Texto que no debe pedirse');

        $this->enviarAudio('AUD-SIN-LLAVE')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-SIN-LLAVE')->firstOrFail();
        $this->assertNull($message->body);
        $this->assertTrue($message->hasStoredAudio());
        $this->assertTrue(Storage::disk('local')->exists($message->media_path));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/audio/transcriptions'));

        $reply = $message->conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('No pude escuchar bien tu nota de voz', (string) $reply->body);
    }

    public function test_con_el_bot_en_pausa_guarda_y_transcribe_para_el_equipo_sin_responder(): void
    {
        WhatsAppConversation::query()->create([
            'phone' => '573001234567',
            'jid' => '573001234567@s.whatsapp.net',
            'bot_active' => false,
        ]);
        $this->fakeApis('Quiero agendar una cita');

        $this->enviarAudio('AUD-PAUSA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'AUD-PAUSA')->firstOrFail();
        $this->assertNull($message->body);
        $this->assertSame('Quiero agendar una cita', $message->media_context);
        $this->assertTrue($message->hasStoredAudio());
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUT)->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));
    }

    public function test_audio_con_pedido_claro_inicia_reserva_aunque_haya_una_cancelacion_abierta(): void
    {
        $combo = Service::create(['name' => 'Combo completo', 'price' => 35000, 'duration_minutes' => 45, 'active' => true]);
        $ronal = User::factory()->create(['name' => 'Ronal Preciado', 'role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        Cache::put('wa.bot.flow.573001234567', [
            'step' => 'cancel_name',
            'data' => ['kind' => 'any', 'tries' => 0],
            'history' => [['step' => 'cancel', 'data' => []]],
        ], now()->addMinutes(30));
        $this->fakeApis('Quiero sacar un turno con el barbero Ronald Preciado con el servicio Combo Completo.');

        $this->enviarAudio('AUD-CANCEL-ABIERTA')->assertOk();

        $conversation = WhatsAppMessage::query()->where('evolution_id', 'AUD-CANCEL-ABIERTA')->firstOrFail()->conversation;
        $flow = Cache::get('wa.bot.flow.'.$conversation->botIdentity());
        $this->assertSame('book_name', $flow['step'] ?? null);
        $this->assertSame('turno', $flow['data']['mode'] ?? null);
        $this->assertSame($combo->id, $flow['data']['preferred_service_id'] ?? null);
        $this->assertSame($ronal->id, $flow['data']['preferred_barber_id'] ?? null);

        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('vamos a tomar tu turno', (string) $reply->body);

        $this->postJson('/webhook/evolution', [
            'event' => 'messages.upsert',
            'instance' => 'barberia',
            'apikey' => self::APIKEY,
            'data' => [
                'key' => ['remoteJid' => '573001234567@s.whatsapp.net', 'fromMe' => false, 'id' => 'TXT-CANCEL-ABIERTA'],
                'pushName' => 'Ana',
                'message' => ['conversation' => 'Andres moreno'],
                'messageTimestamp' => now()->getTimestamp(),
            ],
        ])->assertOk();

        $flow = Cache::get('wa.bot.flow.'.$conversation->botIdentity());
        $this->assertSame('book_confirm', $flow['step'] ?? null);
        $this->assertSame('Andres moreno', $flow['data']['client_name'] ?? null);

        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Revisa tu solicitud de turno', (string) $reply->body);
        $this->assertStringContainsString('*Combo completo*', (string) $reply->body);
        $this->assertStringContainsString('*Ronal Preciado*', (string) $reply->body);
        $this->assertStringNotContainsString('No encontré', (string) $reply->body);
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    private function fakeApis(string $transcript, int $mediaStatus = 200, int $transcriptionStatus = 200): void
    {
        Http::swap(new Factory);
        Http::fake([
            'https://evolution.test/chat/getBase64FromMediaMessage/*' => $mediaStatus === 200
                ? Http::response(['base64' => base64_encode(self::AUDIO_BYTES), 'mimetype' => 'audio/ogg; codecs=opus'])
                : Http::response(['error' => 'media no disponible'], $mediaStatus),
            'https://groq.test/openai/v1/audio/transcriptions' => $transcriptionStatus === 200
                ? Http::response(['text' => $transcript])
                : Http::response(['error' => 'transcripción falló'], $transcriptionStatus),
            'https://evolution.test/message/sendText/*' => function () {
                static $n = 0;
                $n++;

                return Http::response([
                    'key' => ['id' => 'OUT-'.$n.'-'.bin2hex(random_bytes(4)), 'remoteJid' => '573001234567@s.whatsapp.net', 'fromMe' => true],
                ]);
            },
            'https://evolution.test/*' => Http::response(['created' => true]),
        ]);
    }

    private function enviarAudio(string $id, string $jid = '573001234567@s.whatsapp.net')
    {
        return $this->postJson('/webhook/evolution', [
            'event' => 'messages.upsert',
            'instance' => 'barberia',
            'apikey' => self::APIKEY,
            'data' => [
                'key' => ['remoteJid' => $jid, 'fromMe' => false, 'id' => $id],
                'pushName' => 'Ana',
                'messageType' => 'audioMessage',
                'message' => [
                    'audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'ptt' => true, 'seconds' => 4],
                ],
                'messageTimestamp' => now()->getTimestamp(),
            ],
        ]);
    }
}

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
 * Fotos entrantes y conversación natural: la foto se guarda en privado para el panel,
 * la IA (opcional) ayuda a entenderla y el bot responde como una persona del equipo.
 */
class WhatsAppImageTest extends TestCase
{
    use RefreshDatabase;

    private const APIKEY = 'image-secret-123';

    private const IMAGE_BYTES = "\xFF\xD8\xFF\xE0\x00\x10JFIFfoto-de-prueba";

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
            'services.ai.provider' => 'groq',
            'services.ai.api_key' => 'ai-test-key',
            'services.ai.base_url' => 'https://ai.test/openai/v1',
            'services.ai.model' => 'openai/gpt-oss-20b',
            'services.ai.vision_model' => 'qwen/qwen3.8-27b',
            'services.ai.timeout' => 10,
            'services.ai.history' => 8,
        ]);

        Storage::fake('local');
        Service::create(['name' => 'Corte', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
    }

    public function test_foto_con_leyenda_se_guarda_y_responde_natural_con_ia(): void
    {
        $this->fakeApis('Se ve un corte degradado bajo con barba corta.');

        $this->enviarFoto('IMG-ESTILO', 'Así me gustaría el corte')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-ESTILO')->firstOrFail();
        $conversation = $message->conversation;

        $this->assertSame('image', $message->type);
        $this->assertSame('Así me gustaría el corte', $message->body);
        $this->assertSame('Se ve un corte degradado bajo con barba corta.', $message->media_context);
        $this->assertStringStartsWith('whatsapp/image/'.$conversation->id.'/'.$message->id.'-', $message->media_path);
        $this->assertSame('image/jpeg', $message->media_mime);
        $this->assertTrue(Storage::disk('local')->exists($message->media_path));
        $this->assertSame(self::IMAGE_BYTES, Storage::disk('local')->get($message->media_path));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/getBase64FromMediaMessage/barberia')
            && $request->method() === 'POST'
            && ($request['message']['key']['id'] ?? null) === 'IMG-ESTILO'
            && $request->hasHeader('apikey', 'global-key'));

        Http::assertSent(fn ($request) => $request->url() === 'https://ai.test/openai/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer ai-test-key')
            && $request['model'] === 'qwen/qwen3.8-27b'
            && str_starts_with((string) data_get($request->data(), 'messages.0.content.1.image_url.url'), 'data:image/jpeg;base64,'));

        $this->assertSame('style_reply', Cache::get('wa.bot.flow.'.$conversation->botIdentity())['step'] ?? null);

        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Claro que sí', (string) $reply->body);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/barberia')
            && $request['number'] === '573001234567');
    }

    public function test_foto_sin_ia_responde_como_persona_y_el_si_inicia_la_reserva(): void
    {
        config(['services.ai.api_key' => null]);
        $this->fakeApis();

        $this->enviarFoto('IMG-SIN-IA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-SIN-IA')->firstOrFail();
        $conversation = $message->conversation;

        $this->assertSame('image', $message->type);
        $this->assertNull($message->body);
        $this->assertNull($message->media_context);
        $this->assertTrue($message->hasStoredImage());
        $this->assertSame('style_reply', Cache::get('wa.bot.flow.'.$conversation->botIdentity())['step'] ?? null);

        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('ese estilo de corte sí lo podemos hacer', (string) $reply->body);
        $this->assertStringContainsString('agendarlo', (string) $reply->body);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));

        $this->enviarTexto('sí')->assertOk();

        $flow = Cache::get('wa.bot.flow.'.$conversation->botIdentity());
        $this->assertSame('book_name', $flow['step'] ?? null);

        $next = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('nombre y apellido', (string) $next->body);
    }

    public function test_si_la_ia_falla_guarda_la_foto_y_responde_con_texto_humano(): void
    {
        $this->fakeApis('', aiStatus: 500);

        $this->enviarFoto('IMG-IA-FALLA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-IA-FALLA')->firstOrFail();
        $this->assertSame('image', $message->type);
        $this->assertNull($message->media_context);
        $this->assertTrue($message->hasStoredImage());
        $this->assertTrue(Storage::disk('local')->exists($message->media_path));

        $reply = $message->conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('ese estilo de corte sí lo podemos hacer', (string) $reply->body);
    }

    public function test_si_falla_la_descarga_de_la_foto_no_rompe_la_conversacion(): void
    {
        $this->fakeApis('No se debe pedir', mediaStatus: 500);

        $this->enviarFoto('IMG-MEDIA-FALLA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-MEDIA-FALLA')->firstOrFail();
        $this->assertSame('image', $message->type);
        $this->assertNull($message->media_path);
        $this->assertNull($message->media_context);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));

        $reply = $message->conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('ese estilo de corte sí lo podemos hacer', (string) $reply->body);
    }

    public function test_foto_se_ve_en_el_panel_y_en_el_refresco_sin_exponer_el_contexto(): void
    {
        $this->fakeApis('Descripción privada del corte para el bot');

        $this->enviarFoto('IMG-PANEL', 'Quiero este')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-PANEL')->firstOrFail();
        $conversation = $message->conversation;
        $url = route('whatsapp.chat.image', ['conversation' => $conversation, 'message' => $message], false);
        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);

        $this->actingAs($admin)->get(route('whatsapp.chat.show', $conversation))
            ->assertOk()
            ->assertSee('ios-image', false)
            ->assertSee($url, false)
            ->assertSee('Quiero este')
            ->assertDontSee('Descripción privada del corte para el bot');

        $response = $this->actingAs($admin)->get($url);
        $response->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(self::IMAGE_BYTES, $response->streamedContent());

        $this->actingAs($admin)->getJson(route('whatsapp.chat.messages', [
            'conversation' => $conversation,
            'after' => 0,
        ]))->assertOk()
            ->assertJsonPath('messages.0.id', $message->id)
            ->assertJsonPath('messages.0.image_url', $url)
            ->assertJsonPath('messages.0.body', 'Quiero este')
            ->assertJsonMissingPath('messages.0.media_context');

        $lastId = (int) $conversation->messages()->max('id');
        $this->actingAs($admin)->getJson(route('whatsapp.chat.messages', [
            'conversation' => $conversation,
            'after' => $lastId,
        ]))->assertOk()
            ->assertJsonCount(0, 'messages')
            ->assertJsonPath('updated.0.id', $message->id)
            ->assertJsonPath('updated.0.image_url', $url)
            ->assertJsonMissingPath('updated.0.media_context');
    }

    public function test_foto_solo_la_puede_ver_personal_autenticado_de_su_conversacion(): void
    {
        config(['services.ai.api_key' => null]);
        $this->fakeApis();

        $this->enviarFoto('IMG-PRIVADA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-PRIVADA')->firstOrFail();
        $conversation = $message->conversation;
        $other = WhatsAppConversation::query()->create([
            'phone' => '573001111222',
            'jid' => '573001111222@s.whatsapp.net',
        ]);
        $url = route('whatsapp.chat.image', ['conversation' => $conversation, 'message' => $message], false);

        $this->get($url)->assertRedirect();

        $admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->actingAs($admin)->get(route('whatsapp.chat.image', [
            'conversation' => $other,
            'message' => $message,
        ]))->assertNotFound();
    }

    public function test_con_el_bot_en_pausa_guarda_la_foto_y_no_responde(): void
    {
        WhatsAppConversation::query()->create([
            'phone' => '573001234567',
            'jid' => '573001234567@s.whatsapp.net',
            'bot_active' => false,
        ]);
        $this->fakeApis('Un fade con lineas marcadas.');

        $this->enviarFoto('IMG-PAUSA')->assertOk();

        $message = WhatsAppMessage::query()->where('evolution_id', 'IMG-PAUSA')->firstOrFail();
        $this->assertTrue($message->hasStoredImage());
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUT)->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));
    }

    public function test_pregunta_general_se_responde_con_ia_y_usa_datos_reales_del_negocio(): void
    {
        $this->fakeApis(chatReply: '¡Hola! Para el cabello graso te recomiendo lavarlo con frecuencia y usar poco producto. ¿Te gustaría agendar un corte o un arreglo de barba?');

        $this->enviarTexto('¿Qué me recomiendas para el cuidado del cabello graso?')->assertOk();

        $conversation = WhatsAppConversation::query()->where('phone', '573001234567')->firstOrFail();
        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('cabello graso', (string) $reply->body);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://ai.test/openai/v1/chat/completions') {
                return false;
            }

            $body = $request->data();
            $system = (string) data_get($body, 'messages.0.content', '');
            $last = (string) data_get($body, 'messages.'.(count($body['messages'] ?? []) - 1).'.content', '');

            return ($body['model'] ?? null) === 'openai/gpt-oss-20b'
                && str_contains($system, 'Corte')
                && str_contains($system, '20.000')
                && str_contains($system, 'https://unabarberiamuychimbita.tech/reservar')
                && str_contains($system, 'podemos hacer ese corte con un diseño muy similar')
                && str_contains($last, 'cabello graso');
        });

        // La conversación sigue: si el cliente acepta la invitación de la IA, arranca la reserva.
        $this->assertSame('chat_open', Cache::get('wa.bot.flow.'.$conversation->botIdentity())['step'] ?? null);

        $this->enviarTexto('sí', 'TXT-2')->assertOk();

        $this->assertSame('book_name', Cache::get('wa.bot.flow.'.$conversation->botIdentity())['step'] ?? null);
        $next = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('nombre y apellido', (string) $next->body);
    }

    public function test_la_ia_recibe_el_contexto_de_la_foto_y_de_la_charla_anterior(): void
    {
        $this->fakeApis(
            'Se ve un corte con degradado alto y barba perfilada.',
            chatReply: '¡Claro que sí! Ese estilo se adapta muy bien a lo que buscas. ¿Te gustaría agendarlo?',
        );

        $this->enviarFoto('IMG-CONTEXTO', 'Me gusta este estilo')->assertOk();
        $this->enviarTexto('¿Me recomiendas ese estilo para mi tipo de cara?', 'TXT-CONTEXTO')->assertOk();

        $aiRequests = Http::recorded(fn ($request) => $request->url() === 'https://ai.test/openai/v1/chat/completions')
            ->map(fn (array $pair) => $pair[0]);
        $chat = $aiRequests->last(fn ($request) => str_contains((string) data_get($request->data(), 'messages.'.(count($request->data()['messages'] ?? []) - 1).'.content'), 'tipo de cara'));

        $this->assertNotNull($chat);
        $messages = $chat->data()['messages'] ?? [];
        $this->assertSame('user', $messages[1]['role'] ?? null);
        $this->assertStringContainsString('[Foto del cliente]', (string) ($messages[1]['content'] ?? ''));
        $this->assertStringContainsString('degradado alto', (string) ($messages[1]['content'] ?? ''));
        $this->assertSame('assistant', $messages[2]['role'] ?? null);
        $this->assertStringContainsString('¿Te gustaría agendarlo?', (string) ($messages[2]['content'] ?? ''));
        $this->assertStringContainsString('tipo de cara', (string) end($messages)['content']);
    }

    public function test_los_enlaces_de_la_ia_siempre_usan_el_dominio_oficial(): void
    {
        $this->fakeApis(chatReply: 'Puedes reservar aquí: http://localhost:8000/reservar o en www.unabarberiamuychimbita.tech/reservar. También en http://unabarberiamuychimbita.tech/servicios y https://google.com/maps.');

        $this->enviarTexto('¿Qué me recomiendas para el cuidado del cabello graso?')->assertOk();

        $conversation = WhatsAppConversation::query()->where('phone', '573001234567')->firstOrFail();
        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $body = (string) $reply->body;

        $this->assertStringContainsString('https://unabarberiamuychimbita.tech/reservar', $body);
        $this->assertStringContainsString('https://unabarberiamuychimbita.tech/servicios', $body);
        $this->assertStringNotContainsString('localhost', $body);
        $this->assertStringNotContainsString('www.unabarberiamuychimbita.tech', $body);
        $this->assertStringNotContainsString('http://unabarberiamuychimbita.tech', $body);
        $this->assertStringContainsString('https://google.com/maps', $body);
    }

    public function test_si_la_ia_responde_mal_el_bot_sigue_con_el_menu(): void
    {
        $this->fakeApis('', aiStatus: 500);

        $this->enviarTexto('¿Qué me recomiendas para el cuidado del cabello graso?')->assertOk();

        $conversation = WhatsAppConversation::query()->where('phone', '573001234567')->firstOrFail();
        $reply = $conversation->messages()->where('direction', WhatsAppMessage::DIRECTION_OUT)->latest('id')->firstOrFail();
        $this->assertStringContainsString('1️⃣', (string) $reply->body);
    }

    public function test_las_acciones_conocidas_no_las_intercepta_la_ia(): void
    {
        $this->fakeApis('No se debe usar');

        $this->enviarTexto('Quiero una cita')->assertOk();

        $conversation = WhatsAppConversation::query()->where('phone', '573001234567')->firstOrFail();
        $this->assertSame('book_name', Cache::get('wa.bot.flow.'.$conversation->botIdentity())['step'] ?? null);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    private function fakeApis(
        string $description = 'Un corte degradado.',
        int $mediaStatus = 200,
        int $aiStatus = 200,
        ?string $chatReply = null,
    ): void {
        $chatReply ??= '¡Claro que sí! Ese estilo te quedaría muy bien. ¿Te gustaría agendarlo?';

        Http::swap(new Factory);
        Http::fake([
            'https://evolution.test/chat/getBase64FromMediaMessage/*' => $mediaStatus === 200
                ? Http::response(['base64' => base64_encode(self::IMAGE_BYTES), 'mimetype' => 'image/jpeg'])
                : Http::response(['error' => 'foto no disponible'], $mediaStatus),
            'https://ai.test/openai/v1/chat/completions' => function ($request) use ($description, $aiStatus, $chatReply) {
                if ($aiStatus !== 200) {
                    return Http::response(['error' => 'ia no disponible'], $aiStatus);
                }

                $hasImage = str_contains((string) json_encode($request->data()), 'image_url');

                return Http::response([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => $hasImage ? $description : $chatReply]]],
                ]);
            },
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

    private function enviarFoto(string $id, ?string $caption = null, string $jid = '573001234567@s.whatsapp.net')
    {
        $image = ['mimetype' => 'image/jpeg'];

        if ($caption !== null) {
            $image['caption'] = $caption;
        }

        return $this->postJson('/webhook/evolution', [
            'event' => 'messages.upsert',
            'instance' => 'barberia',
            'apikey' => self::APIKEY,
            'data' => [
                'key' => ['remoteJid' => $jid, 'fromMe' => false, 'id' => $id],
                'pushName' => 'Ana',
                'messageType' => 'imageMessage',
                'message' => ['imageMessage' => $image],
                'messageTimestamp' => now()->getTimestamp(),
            ],
        ]);
    }

    private function enviarTexto(string $text, string $id = 'TXT-1', string $jid = '573001234567@s.whatsapp.net')
    {
        return $this->postJson('/webhook/evolution', [
            'event' => 'messages.upsert',
            'instance' => 'barberia',
            'apikey' => self::APIKEY,
            'data' => [
                'key' => ['remoteJid' => $jid, 'fromMe' => false, 'id' => $id],
                'pushName' => 'Ana',
                'messageType' => 'conversation',
                'message' => ['conversation' => $text],
                'messageTimestamp' => now()->getTimestamp(),
            ],
        ]);
    }
}

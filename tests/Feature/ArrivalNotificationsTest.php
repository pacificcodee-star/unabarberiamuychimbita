<?php

namespace Tests\Feature;

use App\Models\ClientNotification;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\ClientNotifier;
use App\Services\TurnQueueService;
use App\Services\TurnService;
use App\Services\WhatsApp\WhatsappBotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Avisos automáticos de llegada por WhatsApp (dos por turno):
 *  1. turn_arrival: hora estimada de llegada cuando el cliente debe empezar a acercarse.
 *  2. turn_arrival_reminder: exactamente 15 minutos antes de esa hora de llegada.
 *
 * Ninguna prueba envía mensajes reales: Evolution API está simulado con Http::fake y los teléfonos
 * usados son números de prueba.
 */
class ArrivalNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $barber;

    private Service $service;

    /** @var \Closure */
    private $evolutionResponse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00')); // miércoles, barbería abierta
        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.instance' => 'barberia',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.bot_enabled' => true,
            'services.evolution.send_gap_ms' => 0,
        ]);
        $this->evolutionResponse = fn () => Http::response(['key' => ['id' => 'X']]);
        Http::fake(['evolution.test/*' => function ($request, $options) {
            return ($this->evolutionResponse)($request, $options);
        }]);

        $this->admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->barber = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        $this->service = Service::create(['name' => 'Combo completo', 'price' => 30000, 'duration_minutes' => 30, 'active' => true]);
    }

    /** Turno #1 ya en curso (atendiendo desde las 10:10 → termina 10:40) con la llegada verificada. */
    private function turnoEnAtencion(): Turn
    {
        $first = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Primero',
            'service_id' => $this->service->id,
        ]);
        $this->travelTo(Carbon::parse('2026-11-18 10:10:00'));

        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        return $first->fresh();
    }

    /**
     * Deja un turno atendiéndose (10:10 → 10:40) y un segundo turno en espera de Andrés.
     * La hora estimada de llegada de Andrés queda fija: 10:50 (llamado 10:40 + margen de 10 min).
     *
     * @return array{0: Turn, 1: Turn}
     */
    private function atencionYAndresEnEspera(): array
    {
        $first = $this->turnoEnAtencion();

        $turn = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Andrés Prueba',
            'client_phone' => '300 000 0000',
            'service_id' => $this->service->id,
            'whatsapp_consent' => true,
        ]);

        return [$first, $turn->fresh()];
    }

    private function arrivalRow(Turn $turn, string $type): ?ClientNotification
    {
        return $turn->clientNotifications()->where('type', $type)->where('channel', 'whatsapp')->first();
    }

    /** @return string[] textos de mensajes enviados a Evolution que contienen $needle */
    private function whatsappTextsContaining(string $needle, ?string $number = null): array
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), '/message/sendText/')
                && ($number === null || (string) ($request['number'] ?? '') === $number)
                && str_contains((string) ($request['text'] ?? ''), $needle))
            ->map(fn ($request) => (string) $request['text'])
            ->values()
            ->all();
    }

    // Prueba A: turno nuevo → el primer aviso queda programado con la hora estimada de llegada.
    public function test_a_un_turno_nuevo_se_le_programa_el_aviso_de_hora_estimada_de_llegada(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();

        $arrival = app(TurnQueueService::class)->estimates($this->barber->id)[$turn->id]['start_at'];
        $this->assertSame('10:50', $arrival->format('H:i'));

        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertNotNull($notice);
        $this->assertSame('turn:'.$turn->id.':turn_arrival:whatsapp', $notice->dedupe_key);
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame($arrival->copy()->subMinutes(30)->timestamp, $notice->scheduled_for->timestamp);
        $this->assertTrue($notice->scheduled_for->lt($arrival));
        $this->assertStringContainsString('Hola, Andrés. ¡Tenemos buenas noticias!', $notice->body);
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 10:50 a. m.', $notice->body);
        $this->assertStringContainsString('Te recomendamos acercarte a la barbería', $notice->body);
        $this->assertNotEmpty($this->whatsappTextsContaining('🕒 Hora aproximada: 10:50 a. m.', '573000000000'));
    }

    // Prueba B: el recordatorio queda exactamente 15 minutos antes de la hora de llegada (no del inicio imaginado).
    public function test_b_el_recordatorio_queda_programado_exactamente_15_minutos_antes_de_la_llegada(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();

        $arrival = app(TurnQueueService::class)->estimates($this->barber->id)[$turn->id]['start_at'];
        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $reminder = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER);

        $this->assertNotNull($reminder);
        $this->assertSame(ClientNotification::PENDING, $reminder->status);
        $this->assertSame(900, (int) $reminder->scheduled_for->diffInSeconds($arrival)); // 15 minutos exactos
        $this->assertSame($arrival->copy()->subMinutes(15)->timestamp, $reminder->scheduled_for->timestamp);
        $this->assertSame($arrival->copy()->subMinutes(30)->timestamp, $notice->scheduled_for->timestamp);
        $this->assertTrue($reminder->scheduled_for->gt($notice->scheduled_for));
        $this->assertStringContainsString('¡Hola, Andrés! Te recordamos que faltan 15 minutos para tu hora recomendada de llegada', $reminder->body);
    }

    // Prueba C: al pasar el tiempo, el programador envía los dos avisos por WhatsApp con los textos correctos.
    public function test_c_al_pasar_el_tiempo_se_envian_los_dos_avisos_por_whatsapp(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful(); // programa ambos avisos

        $this->travelTo(Carbon::parse('2026-11-18 10:19:00'));
        $this->artisan('barberia:tick');
        $this->assertSame([], $this->whatsappTextsContaining('Tu hora estimada de llegada', '573000000000'));

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick');
        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame(ClientNotification::SENT, $notice->status);
        $this->assertSame('2026-11-18 10:20', $notice->sent_at->format('Y-m-d H:i'));
        $this->assertSame(ClientNotification::PENDING, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER)->status);
        $noticeTexts = $this->whatsappTextsContaining('Tu hora estimada de llegada', '573000000000');
        $this->assertCount(1, $noticeTexts);
        $this->assertStringContainsString('Hola, Andrés. ¡Tenemos buenas noticias!', $noticeTexts[0]);
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 10:50 a. m.', $noticeTexts[0]);
        $this->assertStringContainsString('¡Te esperamos para renovar tu estilo!', $noticeTexts[0]);

        $this->travelTo(Carbon::parse('2026-11-18 10:34:00'));
        $this->artisan('barberia:tick');
        $this->assertSame([], $this->whatsappTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', '573000000000'));

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick');
        $reminder = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER);
        $this->assertSame(ClientNotification::SENT, $reminder->status);
        $this->assertSame('2026-11-18 10:35', $reminder->sent_at->format('Y-m-d H:i'));
        $reminderTexts = $this->whatsappTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', '573000000000');
        $this->assertCount(1, $reminderTexts);
        $this->assertStringContainsString('¡Hola, Andrés!', $reminderTexts[0]);
        $this->assertStringContainsString('Puedes comenzar a acercarte', $reminderTexts[0]);
        $this->assertStringContainsString('¡Te esperamos para renovar tu estilo!', $reminderTexts[0]);
    }

    // Prueba D: turno cancelado → avisos pendientes anulados y nada enviado después.
    public function test_d_un_turno_cancelado_no_recibe_los_avisos_de_llegada(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(2, $turn->clientNotifications()->whereIn('type', ClientNotifier::ARRIVAL_TYPES)->where('status', ClientNotification::PENDING)->count());

        $this->post(route('track.cancel', ['type' => 'turno', 'token' => $turn->public_token]))->assertRedirect();

        $this->assertSame('cancelado', $turn->fresh()->status);
        $this->assertSame(0, $turn->clientNotifications()->whereIn('type', ClientNotifier::ARRIVAL_TYPES)->whereIn('status', [ClientNotification::PENDING, ClientNotification::SENDING])->count());

        $this->travelTo(Carbon::parse('2026-11-18 10:40:00'));
        $this->artisan('barberia:tick');
        $this->assertSame([], $this->whatsappTextsContaining('Tu hora estimada de llegada', '573000000000'));
        $this->assertSame([], $this->whatsappTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', '573000000000'));
    }

    // Prueba E: si la cola cambia (se cancela un turno adelante), los avisos pendientes se actualizan.
    public function test_e_si_la_fila_se_mueve_se_actualizan_los_avisos_pendientes(): void
    {
        [, $segundo] = $this->atencionYAndresEnEspera();
        $tercero = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Carlos Tercero',
            'client_phone' => '310 111 2222',
            'service_id' => $this->service->id,
            'whatsapp_consent' => true,
        ]);
        $queue = app(TurnQueueService::class);
        $this->artisan('barberia:tick')->assertSuccessful();

        $before = $queue->estimates($this->barber->id)[$tercero->id]['start_at'];
        $this->assertSame('11:30', $before->format('H:i'));
        $this->assertSame($before->copy()->subMinutes(30)->timestamp, $this->arrivalRow($tercero, ClientNotifier::ARRIVAL_NOTICE)->scheduled_for->timestamp);
        $this->assertSame($before->copy()->subMinutes(15)->timestamp, $this->arrivalRow($tercero, ClientNotifier::ARRIVAL_REMINDER)->scheduled_for->timestamp);

        $this->post(route('track.cancel', ['type' => 'turno', 'token' => $segundo->public_token]))->assertRedirect();
        $this->artisan('barberia:tick')->assertSuccessful();

        $after = $queue->estimates($this->barber->id)[$tercero->id]['start_at'];
        $this->assertSame('10:50', $after->format('H:i'));
        $notice = $this->arrivalRow($tercero, ClientNotifier::ARRIVAL_NOTICE);
        $reminder = $this->arrivalRow($tercero, ClientNotifier::ARRIVAL_REMINDER);
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame(ClientNotification::PENDING, $reminder->status);
        $this->assertSame($after->copy()->subMinutes(30)->timestamp, $notice->scheduled_for->timestamp);
        $this->assertSame($after->copy()->subMinutes(15)->timestamp, $reminder->scheduled_for->timestamp);
        $this->assertSame(900, (int) $reminder->scheduled_for->diffInSeconds($after));
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 10:50 a. m.', $notice->body);
        $this->assertSame(1, $tercero->clientNotifications()->where('type', ClientNotifier::ARRIVAL_NOTICE)->count());
        $this->assertSame(1, $tercero->clientNotifications()->where('type', ClientNotifier::ARRIVAL_REMINDER)->count());
    }

    // Prueba F: Evolution API caída temporalmente → reintentos controlados hasta entregar.
    public function test_f_si_evolution_falla_el_aviso_se_reintenta_sin_duplicarse(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();

        $calls = 0;
        $this->evolutionResponse = function () use (&$calls) {
            return ++$calls <= 2 ? Http::response('error', 500) : Http::response(['key' => ['id' => 'OK']]);
        };

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick');
        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame(1, $notice->attempts);
        $this->assertNotNull($notice->last_error);

        $this->travelTo(Carbon::parse('2026-11-18 10:21:00'));
        $this->artisan('barberia:tick');
        $notice->refresh();
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame(2, $notice->attempts);

        $this->travelTo(Carbon::parse('2026-11-18 10:22:00'));
        $this->artisan('barberia:tick');
        $notice->refresh();
        $this->assertSame(ClientNotification::SENT, $notice->status);
        $this->assertSame(2, $notice->attempts);
        $this->assertNotNull($notice->sent_at);
        $attemptsSent = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/message/sendText/')
                && str_contains((string) ($pair[0]['text'] ?? ''), 'Tu hora estimada de llegada'))
            ->map(fn ($pair) => $pair[1]->status())
            ->values()
            ->all();
        $this->assertSame([500, 500, 200], $attemptsSent);
    }

    // Prueba G: varias ejecuciones del programador no duplican mensajes ni filas.
    public function test_g_no_se_envian_mensajes_duplicados_por_multiples_ejecuciones(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick');
        $this->artisan('barberia:tick');
        $this->artisan('barberia:tick');

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick');
        $this->artisan('barberia:tick');

        $this->travelTo(Carbon::parse('2026-11-18 10:39:00'));
        $this->artisan('barberia:tick');

        $this->assertCount(1, $this->whatsappTextsContaining('Tu hora estimada de llegada', '573000000000'));
        $this->assertCount(1, $this->whatsappTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', '573000000000'));
        $this->assertSame(1, $turn->clientNotifications()->where('type', ClientNotifier::ARRIVAL_NOTICE)->count());
        $this->assertSame(1, $turn->clientNotifications()->where('type', ClientNotifier::ARRIVAL_REMINDER)->count());
    }

    // Prueba H: tras "reiniciar" (olvidar instancias en memoria) la automatización sigue funcionando con el estado en BD.
    public function test_h_tras_un_reinicio_la_automatizacion_sigue_funcionando(): void
    {
        [, $turn] = $this->atencionYAndresEnEspera();
        $this->artisan('barberia:tick')->assertSuccessful();

        // Reinicio 1: antes del primer aviso.
        $this->app->forgetInstance(ClientNotifier::class);
        $this->app->forgetInstance(TurnQueueService::class);
        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick');
        $this->assertSame(ClientNotification::SENT, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE)->status);
        $this->assertSame(ClientNotification::PENDING, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER)->status);

        // Reinicio 2: entre el primer aviso y el recordatorio.
        $this->app->forgetInstance(ClientNotifier::class);
        $this->app->forgetInstance(TurnQueueService::class);
        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick');

        $this->assertSame(ClientNotification::SENT, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE)->status);
        $this->assertSame(ClientNotification::SENT, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER)->status);
        $this->assertCount(1, $this->whatsappTextsContaining('Tu hora estimada de llegada', '573000000000'));
        $this->assertCount(1, $this->whatsappTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', '573000000000'));
    }

    // Prueba I: turnos creados por la web y por WhatsApp usan exactamente el mismo mecanismo y la misma cola.
    public function test_i_turnos_de_la_web_y_de_whatsapp_usan_el_mismo_mecanismo_de_avisos(): void
    {
        Sleep::fake(); // el bot espera ~3 s antes de responder; no hace falta esperar en la prueba
        $this->turnoEnAtencion();

        $this->post(route('public.booking.turn'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Web',
            'client_phone' => '310 123 4567',
            'payment_method' => 'efectivo',
        ])->assertRedirect(route('my-services.index'));
        $web = Turn::where('client_name', 'Cliente Web')->firstOrFail();
        $this->assertTrue($web->whatsapp_consent);

        $n = 0;
        $escribir = function (string $text) use (&$n): void {
            $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => [
                'key' => ['remoteJid' => '573001234567@s.whatsapp.net', 'fromMe' => false, 'id' => 'T'.(++$n)],
                'pushName' => 'Ana',
                'message' => ['conversation' => $text],
                'messageTimestamp' => now()->getTimestamp(),
            ]])->assertOk();
        };
        $escribir(WhatsappBotService::TURN_REQUEST);
        $escribir('Andrés Bot');
        $escribir('1'); // servicio
        $escribir('1'); // barbero
        $escribir('sí'); // confirmar

        $bot = Turn::where('client_name', 'Andrés Bot')->firstOrFail();
        $this->assertSame('+573001234567', $bot->client_phone);
        $this->assertTrue($bot->whatsapp_consent);
        $this->assertSame('esperando', $web->fresh()->status);
        $this->assertSame('esperando', $bot->fresh()->status);

        app(TurnQueueService::class)->remindUpcoming();

        $estimates = app(TurnQueueService::class)->estimates($this->barber->id);
        $this->assertSame('10:50', $estimates[$web->id]['start_at']->format('H:i'));
        $this->assertSame('11:30', $estimates[$bot->id]['start_at']->format('H:i'));

        foreach ([$web, $bot] as $turn) {
            $arrival = $estimates[$turn->id]['start_at'];
            $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
            $reminder = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER);
            $this->assertNotNull($notice);
            $this->assertNotNull($reminder);
            $this->assertSame(ClientNotification::PENDING, $notice->status);
            $this->assertSame(ClientNotification::PENDING, $reminder->status);
            $this->assertSame('turn:'.$turn->id.':turn_arrival:whatsapp', $notice->dedupe_key);
            $this->assertSame('turn:'.$turn->id.':turn_arrival_reminder:whatsapp', $reminder->dedupe_key);
            $this->assertSame($arrival->copy()->subMinutes(30)->timestamp, $notice->scheduled_for->timestamp);
            $this->assertSame($arrival->copy()->subMinutes(15)->timestamp, $reminder->scheduled_for->timestamp);
            $this->assertStringContainsString($arrival->format('g:i').' a. m.', $notice->body);
        }
    }

    public function test_la_hora_aproximada_de_confirmacion_usa_la_duracion_real_de_cada_servicio(): void
    {
        $long = Service::create(['name' => 'Largo', 'price' => 50000, 'duration_minutes' => 50, 'active' => true]);
        $short = Service::create(['name' => 'Medio', 'price' => 30000, 'duration_minutes' => 20, 'active' => true]);
        $tiny = Service::create(['name' => 'Corto', 'price' => 15000, 'duration_minutes' => 15, 'active' => true]);
        $turns = app(TurnService::class);

        $first = $turns->createFor($this->barber, [
            'client_name' => 'Primero',
            'service_id' => $long->id,
            'client_phone' => '300 111 1111',
        ], notify: false, advanceQueue: false);
        $first->update(['status' => 'atendiendo', 'started_at' => now()]);

        $turns->createFor($this->barber, [
            'client_name' => 'Segundo',
            'service_id' => $short->id,
            'client_phone' => '300 222 2222',
        ], notify: false, advanceQueue: false);

        $turns->createFor($this->barber, [
            'client_name' => 'Tercero',
            'service_id' => $tiny->id,
            'client_phone' => '300 333 3333',
            'whatsapp_consent' => true,
        ]);

        // 10:00 + 50 min del primero + 10 de margen + 20 del segundo + 10 de margen = 11:30.
        $confirmacion = $this->whatsappTextsContaining('quedó registrado correctamente', '573003333333');
        $this->assertCount(1, $confirmacion);
        $this->assertStringContainsString('🕒 Hora aproximada: 11:30 a. m.', $confirmacion[0]);
    }

    public function test_la_hora_aproximada_se_recalcula_cuando_un_servicio_termina_antes(): void
    {
        $long = Service::create(['name' => 'Largo', 'price' => 50000, 'duration_minutes' => 60, 'active' => true]);
        $medium = Service::create(['name' => 'Medio', 'price' => 30000, 'duration_minutes' => 30, 'active' => true]);
        $short = Service::create(['name' => 'Corto', 'price' => 15000, 'duration_minutes' => 15, 'active' => true]);
        $turns = app(TurnService::class);

        $first = $turns->createFor($this->barber, [
            'client_name' => 'Primero',
            'service_id' => $long->id,
            'client_phone' => '300 111 1111',
        ], notify: false, advanceQueue: false);
        $first->update(['status' => 'atendiendo', 'started_at' => now()]);

        $second = $turns->createFor($this->barber, [
            'client_name' => 'Segundo',
            'service_id' => $medium->id,
            'client_phone' => '300 222 2222',
        ], notify: false, advanceQueue: false);

        $third = $turns->createFor($this->barber, [
            'client_name' => 'Tercero',
            'service_id' => $short->id,
            'client_phone' => '300 333 3333',
            'whatsapp_consent' => true,
        ]);

        $confirmacion = $this->whatsappTextsContaining('quedó registrado correctamente', '573003333333');
        $this->assertStringContainsString('🕒 Hora aproximada: 11:50 a. m.', $confirmacion[0]);

        // El servicio de 60 min termina realmente a los 15 min.
        $beforeFinish = count(Http::recorded());
        $this->travelTo(Carbon::parse('2026-11-18 10:15:00'));
        $this->actingAs($this->admin)->patch(route('turns.status', $first), [
            'status' => 'atendido',
            'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame('atendido', $first->fresh()->status);
        $this->assertSame('10:15', $first->fresh()->finished_at->format('H:i'));
        $this->assertSame('llamado', $second->fresh()->status);

        // 10:15 + 10 de margen + 30 del segundo + 10 de margen = 11:05: el tercero ya recibe su "eres el siguiente".
        $nexts = Http::recorded()->slice($beforeFinish)
            ->map(fn ($pair) => (string) ($pair[0]['text'] ?? ''))
            ->filter(fn (string $text) => str_contains($text, 'Eres el siguiente en ser atendido'))
            ->values();
        $this->assertCount(1, $nexts);
        $this->assertStringContainsString('*Hora aproximada:* 11:05 a. m.', $nexts[0]);

        $this->travelTo(Carbon::parse('2026-11-18 10:25:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $second), ['decision' => 'presente'])->assertOk();

        // Al confirmar la llegada del segundo, la hora sigue siendo 11:05 y el aviso no se repite.
        $afterConfirm = Http::recorded()->slice($beforeFinish)
            ->map(fn ($pair) => (string) ($pair[0]['text'] ?? ''))
            ->filter(fn (string $text) => str_contains($text, 'Eres el siguiente en ser atendido'))
            ->values();
        $this->assertCount(1, $afterConfirm);

        $this->artisan('barberia:tick')->assertSuccessful();

        $arrival = app(TurnQueueService::class)->estimates($this->barber->id)[$third->id]['start_at'];
        $this->assertSame('11:05', $arrival->format('H:i'));
        $notice = $this->arrivalRow($third->fresh(), ClientNotifier::ARRIVAL_NOTICE);
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 11:05 a. m.', $notice->body);
    }
}

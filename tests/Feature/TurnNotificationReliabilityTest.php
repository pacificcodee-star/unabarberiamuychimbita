<?php

namespace Tests\Feature;

use App\Models\ClientNotification;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\ClientNotifier;
use App\Services\TurnService;
use App\Services\WhatsApp\WhatsappBotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Calendario completo de avisos de un turno:
 * confirmación con hora aproximada, "eres el siguiente", aviso de llegada, recordatorio,
 * llamado con 10 minutos de margen y recálculo inmediato cuando el servicio termina antes.
 */
class TurnNotificationReliabilityTest extends TestCase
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
        $this->travelTo(Carbon::parse('2026-11-18 13:50:00')); // miércoles, barbería abierta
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

    /** @return string[] textos de mensajes entregados con éxito que contienen $needle */
    private function whatsappSentContaining(string $needle, ?string $number = null): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => $pair[1]->successful()
                && str_contains($pair[0]->url(), '/message/sendText/')
                && ($number === null || (string) ($pair[0]['number'] ?? '') === $number)
                && str_contains((string) ($pair[0]['text'] ?? ''), $needle))
            ->map(fn ($pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    private function row(Turn $turn, string $type): ?ClientNotification
    {
        return $turn->clientNotifications()->where('type', $type)->where('channel', 'whatsapp')->first();
    }

    /** Crea un turno #1 a las 13:50 y lo deja en atención desde las 14:00 (termina 14:30). */
    private function primeroEnAtencionDesdeLas14(): Turn
    {
        $first = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente 14',
            'service_id' => $this->service->id,
        ], notify: false);

        $this->travelTo(Carbon::parse('2026-11-18 14:00:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        return $first->fresh();
    }

    public function test_el_primero_con_el_barbero_libre_recibe_hora_aproximada_y_10_minutos_para_llegar(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 09:00:00'));

        $this->post(route('public.booking.turn'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Primero de la fila',
            'client_phone' => '300 999 8888',
            'payment_method' => 'efectivo',
        ])->assertRedirect(route('my-services.index'));

        $first = Turn::where('client_name', 'Primero de la fila')->firstOrFail();
        $this->assertSame('llamado', $first->status);

        $confirmacion = $this->whatsappSentContaining('quedó registrado correctamente', '573009998888');
        $this->assertCount(1, $confirmacion);
        $this->assertStringContainsString('🕒 Hora aproximada: 9:10 a. m.', $confirmacion[0]);

        $llamado = $this->whatsappSentContaining('¡Llegó tu turno!', '573009998888');
        $this->assertCount(1, $llamado);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $llamado[0]);
        $this->assertStringContainsString('*Hora límite:* 9:10 a. m.', $llamado[0]);

        // El panel debe mostrar la misma hora que recibió el cliente, y separar la hora de registro.
        $panel = $this->actingAs($this->admin)->get(route('turns.index'))->assertOk();
        $panel->assertSee('09:10 AM')->assertSee('Hora aproximada')->assertSee('09:00 AM');
    }

    public function test_dar_turno_con_telefono_y_barbero_libre_envia_confirmacion_y_llamado_espaciados(): void
    {
        Sleep::fake();
        Cache::flush();
        config(['services.evolution.send_gap_ms' => 1200]);
        $this->travelTo(Carbon::parse('2026-11-18 09:00:00'));

        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Panel Libre',
            'client_phone' => '300 123 4567',
        ])->assertRedirect();

        $turn = Turn::where('client_name', 'Cliente Panel Libre')->firstOrFail();
        $this->assertSame('llamado', $turn->status);

        $messages = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[1]->successful()
                && str_contains($pair[0]->url(), '/message/sendText/')
                && (string) ($pair[0]['number'] ?? '') === '573001234567')
            ->map(fn ($pair) => (string) $pair[0]['text'])
            ->values();

        $this->assertCount(2, $messages);
        $this->assertStringContainsString('quedó registrado correctamente', $messages[0]);
        $this->assertStringContainsString('¡Llegó tu turno!', $messages[1]);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $messages[1]);
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds >= 1.0 && $duration->totalSeconds <= 1.2);
    }

    public function test_llamar_siguiente_reintenta_el_aviso_si_el_primer_envio_fallo(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 09:00:00'));
        $this->evolutionResponse = function ($request) {
            if (str_contains((string) ($request['text'] ?? ''), '¡Llegó tu turno!')) {
                return Http::response('error', 500);
            }

            return Http::response(['key' => ['id' => 'OK']]);
        };

        $turn = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente Reintento',
            'client_phone' => '300 123 4567',
            'service_id' => $this->service->id,
        ], notify: false);

        $this->assertSame('llamado', $turn->fresh()->status);
        $notice = $this->row($turn, 'turn_called');
        $this->assertNotNull($notice);
        $this->assertSame(ClientNotification::PENDING, $notice->status);

        $this->evolutionResponse = fn () => Http::response(['key' => ['id' => 'OK']]);
        $this->actingAs($this->admin)->post(route('turns.call-next'), [
            'barber_id' => $this->barber->id,
        ])->assertSessionHas('success');

        $this->assertSame(ClientNotification::SENT, $notice->fresh()->status);
        $this->assertCount(1, $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567'));
        $this->assertSame('llamado', $turn->fresh()->status);
    }

    public function test_el_turno_15_recibe_su_hora_estimada_y_es_llamado_con_10_minutos_cuando_termina_el_14(): void
    {
        // Historial previo del día para que el siguiente turno sea el #015.
        $turns = app(TurnService::class);
        for ($i = 0; $i < 13; $i++) {
            $old = $turns->createFor($this->barber, [
                'client_name' => 'Historial '.($i + 1),
                'service_id' => $this->service->id,
            ], notify: false, advanceQueue: false);
            $old->update(['status' => 'cancelado', 'finished_at' => now()]);
        }

        $this->primeroEnAtencionDesdeLas14();

        // #015 lo registra el administrador con teléfono opcional (aquí sí lo escribe) y sin casilla de avisos.
        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Quince',
            'client_phone' => '300 123 4567',
        ])->assertRedirect();

        $quince = Turn::where('client_name', 'Cliente Quince')->firstOrFail();
        $this->assertSame(15, $quince->turn_number);
        $this->assertFalse($quince->whatsapp_consent);
        $this->assertSame('esperando', $quince->status);

        // Al registrarse ya se le avisa que su servicio inicia a las 2:40 p. m.
        $confirmacion = $this->whatsappSentContaining('quedó registrado correctamente', '573001234567');
        $this->assertCount(1, $confirmacion);
        $this->assertStringContainsString('🕒 Hora aproximada: 2:40 p. m.', $confirmacion[0]);

        $siguiente = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $siguiente);
        $this->assertStringContainsString('*Hora aproximada:* 2:40 p. m.', $siguiente[0]);

        $this->assertSame('14:10', $this->row($quince, ClientNotifier::ARRIVAL_NOTICE)->scheduled_for->format('H:i'));
        $this->assertSame('14:25', $this->row($quince, ClientNotifier::ARRIVAL_REMINDER)->scheduled_for->format('H:i'));

        // 2:10 p. m.: aviso de hora estimada de llegada.
        $this->travelTo(Carbon::parse('2026-11-18 14:10:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(ClientNotification::SENT, $this->row($quince, ClientNotifier::ARRIVAL_NOTICE)->status);
        $llegada = $this->whatsappSentContaining('Tu hora estimada de llegada es a las 2:40 p. m.', '573001234567');
        $this->assertCount(1, $llegada);

        // 2:25 p. m.: recordatorio de llegada y aviso "tu turno está próximo" (15 min antes de las 2:40).
        $this->travelTo(Carbon::parse('2026-11-18 14:25:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(ClientNotification::SENT, $this->row($quince, ClientNotifier::ARRIVAL_REMINDER)->status);
        $this->assertSame(ClientNotification::SENT, $this->row($quince, 'turn_reminder')->status);
        $this->assertCount(1, $this->whatsappSentContaining('faltan 15 minutos para tu hora recomendada de llegada', '573001234567'));
        $proximo = $this->whatsappSentContaining('Hora estimada de atención', '573001234567');
        $this->assertCount(1, $proximo);
        $this->assertStringContainsString('*Hora estimada de atención:* 2:40 p. m.', $proximo[0]);
        $this->assertStringContainsString('*Tiempo aproximado:* 15 minutos.', $proximo[0]);

        // 2:30 p. m.: termina el #014 y se llama al #015 con 10 minutos de margen (hasta las 2:40).
        $this->travelTo(Carbon::parse('2026-11-18 14:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame('atendido', Turn::where('turn_number', 14)->firstOrFail()->status);
        $this->assertSame('llamado', $quince->fresh()->status);
        $llamado = $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567');
        $this->assertCount(1, $llamado);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $llamado[0]);
        $this->assertStringContainsString('*Hora límite:* 2:40 p. m.', $llamado[0]);

        // Otra pasada del programador no repite ningún aviso.
        $this->travelTo(Carbon::parse('2026-11-18 14:31:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567'));
        $this->assertCount(1, $this->whatsappSentContaining('Hora estimada de atención', '573001234567'));
        $this->assertCount(1, $this->whatsappSentContaining('faltan 15 minutos para tu hora recomendada de llegada', '573001234567'));
    }

    public function test_el_siguiente_recibe_preparate_en_cuanto_hay_un_activo_y_luego_el_aviso_de_10_minutos(): void
    {
        $turns = app(TurnService::class);

        $first = $turns->createFor($this->barber, [
            'client_name' => 'Primero Llamado',
            'service_id' => $this->service->id,
        ], notify: false);

        $second = $turns->createFor($this->barber, [
            'client_name' => 'Siguiente Cliente',
            'service_id' => $this->service->id,
            'client_phone' => '300 123 4567',
        ]);

        $this->assertSame('llamado', $first->fresh()->status);
        $this->assertSame('esperando', $second->fresh()->status);

        // Con un turno activo (llamado), el siguiente ya recibe su único "¡Prepárate!".
        $preparateInicial = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $preparateInicial);
        $this->assertStringContainsString('*Hora aproximada:* 2:40 p. m.', $preparateInicial[0]);

        foreach (['13:51', '13:52', '13:53'] as $time) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$time.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
        }
        $this->assertCount(1, $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));

        // El administrador confirma la llegada del turno anterior: no se repite el "¡Prepárate!".
        $this->travelTo(Carbon::parse('2026-11-18 14:00:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        $this->assertCount(1, $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));

        // Las siguientes pasadas del programador no repiten el mensaje.
        foreach (['14:01', '14:02', '14:03'] as $time) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$time.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
        }
        $this->assertCount(1, $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));

        // Al terminar el servicio anterior quedan 10 minutos para el servicio del siguiente: se le avisa una vez.
        $this->travelTo(Carbon::parse('2026-11-18 14:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame('atendido', $first->fresh()->status);
        $this->assertSame('llamado', $second->fresh()->status);
        $llamado = $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567');
        $this->assertCount(1, $llamado);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $llamado[0]);
        $this->assertStringContainsString('*Hora límite:* 2:40 p. m.', $llamado[0]);

        $this->travelTo(Carbon::parse('2026-11-18 14:31:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567'));
        $this->assertCount(1, $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));
    }

    public function test_web_y_bot_reciben_el_llamado_y_el_recalculo_cuando_el_servicio_termina_antes(): void
    {
        Sleep::fake();
        $first = $this->primeroEnAtencionDesdeLas14();

        // Cliente de la página (sin casilla de avisos).
        $this->post(route('public.booking.turn'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Web',
            'client_phone' => '310 123 4567',
            'payment_method' => 'efectivo',
        ])->assertRedirect(route('my-services.index'));
        $web = Turn::where('client_name', 'Cliente Web')->firstOrFail();

        // Cliente del bot de WhatsApp.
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
        $escribir('1');
        $escribir('1');
        $escribir('sí');
        $bot = Turn::where('client_name', 'Andrés Bot')->firstOrFail();
        $this->assertSame('esperando', $bot->status);

        // Al registrarse cada uno recibe su hora aproximada inicial: web 2:40, bot 3:20.
        $webConfirm = $this->whatsappSentContaining('quedó registrado correctamente', '573101234567');
        $this->assertCount(1, $webConfirm);
        $this->assertStringContainsString('🕒 Hora aproximada: 2:40 p. m.', $webConfirm[0]);
        $botConfirm = $this->whatsappSentContaining('quedó registrado correctamente', '573001234567');
        $this->assertCount(1, $botConfirm);
        $this->assertStringContainsString('🕒 Hora aproximada: 3:20 p. m.', $botConfirm[0]);
        $this->assertSame([], $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));

        // El administrador finaliza el #001 antes de tiempo: el web pasa a llamado y el bot sigue esperando.
        $this->actingAs($this->admin)->patch(route('turns.status', $first), [
            'status' => 'atendido',
            'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame('atendido', $first->fresh()->status);
        $this->assertSame('llamado', $web->fresh()->status);
        $this->assertSame('esperando', $bot->fresh()->status);

        $llamadoWeb = $this->whatsappSentContaining('¡Llegó tu turno!', '573101234567');
        $this->assertCount(1, $llamadoWeb);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $llamadoWeb[0]);
        $this->assertStringContainsString('*Hora límite:* 2:10 p. m.', $llamadoWeb[0]);

        // Al terminar antes el servicio anterior, el bot recibe su "eres el siguiente" recalculado.
        $siguienteTrasFin = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $siguienteTrasFin);
        $this->assertStringContainsString('*Hora aproximada:* 2:50 p. m.', $siguienteTrasFin[0]);

        $avisoBot = $this->row($bot->fresh(), ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame('14:20', $avisoBot->scheduled_for->format('H:i'));
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 2:50 p. m.', $avisoBot->body);
        $this->assertSame('14:35', $this->row($bot->fresh(), ClientNotifier::ARRIVAL_REMINDER)->scheduled_for->format('H:i'));

        // 2:10 p. m.: el cliente web llegó; el bot recibe su único "eres el siguiente".
        $this->travelTo(Carbon::parse('2026-11-18 14:10:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $web), ['decision' => 'presente'])->assertOk();

        $siguienteBot = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $siguienteBot);
        $this->assertStringContainsString('*Hora aproximada:* 2:50 p. m.', $siguienteBot[0]);

        $this->travelTo(Carbon::parse('2026-11-18 14:20:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->whatsappSentContaining('Tu hora estimada de llegada es a las 2:50 p. m.', '573001234567'));
        $this->assertCount(1, $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567'));

        $this->travelTo(Carbon::parse('2026-11-18 14:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->whatsappSentContaining('faltan 15 minutos para tu hora recomendada de llegada', '573001234567'));
        $this->assertCount(1, $this->whatsappSentContaining('¿Deseas conservar tu turno?', '573001234567'));

        // 2:40 p. m.: termina el servicio web y el bot es llamado con 10 minutos (hasta las 2:50).
        $this->travelTo(Carbon::parse('2026-11-18 14:40:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame('atendido', $web->fresh()->status);
        $this->assertSame('llamado', $bot->fresh()->status);

        $llamadoBot = $this->whatsappSentContaining('¡Llegó tu turno!', '573001234567');
        $this->assertCount(1, $llamadoBot);
        $this->assertStringContainsString('*Tiempo para llegar:* 10 minutos', $llamadoBot[0]);
        $this->assertStringContainsString('*Hora límite:* 2:50 p. m.', $llamadoBot[0]);
    }

    public function test_si_el_turno_se_llama_antes_se_cancelan_los_avisos_pendientes_con_hora_vieja(): void
    {
        $first = $this->primeroEnAtencionDesdeLas14();
        $second = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente Dos',
            'service_id' => $this->service->id,
            'client_phone' => '300 222 3333',
        ], notify: false);
        $this->assertSame('esperando', $second->status);

        // 2:25 p. m.: Evolution está caído; los avisos de las 2:40 quedan pendientes de reintento.
        $this->travelTo(Carbon::parse('2026-11-18 14:25:00'));
        $this->evolutionResponse = fn () => Http::response('error', 500);
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(ClientNotification::PENDING, $this->row($second, 'turn_reminder')->status);
        $this->assertSame(ClientNotification::PENDING, $this->row($second, ClientNotifier::ARRIVAL_NOTICE)->status);
        $this->assertSame(ClientNotification::PENDING, $this->row($second, ClientNotifier::ARRIVAL_REMINDER)->status);

        // 2:26 p. m.: el administrador finaliza el #001 antes de tiempo. Los avisos viejos ya no deben salir.
        $this->travelTo(Carbon::parse('2026-11-18 14:26:00'));
        $this->evolutionResponse = fn () => Http::response(['key' => ['id' => 'X']]);
        $this->actingAs($this->admin)->patch(route('turns.status', $first), [
            'status' => 'atendido',
            'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame('llamado', $second->fresh()->status);
        $this->assertSame(ClientNotification::CANCELLED, $this->row($second, 'turn_reminder')->status);
        $this->assertSame(ClientNotification::CANCELLED, $this->row($second, ClientNotifier::ARRIVAL_NOTICE)->status);
        $this->assertSame(ClientNotification::CANCELLED, $this->row($second, ClientNotifier::ARRIVAL_REMINDER)->status);

        $llamado = $this->whatsappSentContaining('¡Llegó tu turno!', '573002223333');
        $this->assertCount(1, $llamado);
        $this->assertStringContainsString('*Hora límite:* 2:36 p. m.', $llamado[0]);

        $this->travelTo(Carbon::parse('2026-11-18 14:27:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame([], $this->whatsappSentContaining('Tu turno está próximo', '573002223333'));
        $this->assertSame([], $this->whatsappSentContaining('Tu hora estimada de llegada', '573002223333'));
        $this->assertCount(1, $this->whatsappSentContaining('¡Llegó tu turno!', '573002223333'));
    }

    public function test_un_aviso_operativo_sigue_reintentando_mas_de_tres_fallos_mientras_esta_vigente(): void
    {
        $this->primeroEnAtencionDesdeLas14();
        $second = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente Reintento',
            'service_id' => $this->service->id,
            'client_phone' => '300 555 6666',
        ], notify: false);
        $this->assertSame('esperando', $second->status);

        $calls = 0;
        $this->evolutionResponse = function () use (&$calls) {
            return ++$calls <= 4 ? Http::response('error', 500) : Http::response(['key' => ['id' => 'OK']]);
        };

        foreach (['14:10', '14:11', '14:12', '14:13'] as $index => $hour) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$hour.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
            $notice = $this->row($second, ClientNotifier::ARRIVAL_NOTICE);
            $this->assertSame(ClientNotification::PENDING, $notice->status);
            $this->assertSame($index + 1, $notice->attempts);
        }

        $this->travelTo(Carbon::parse('2026-11-18 14:14:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $notice = $this->row($second, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame(ClientNotification::SENT, $notice->status);
        $this->assertSame(4, $notice->attempts);
        $this->assertSame('14:14', $notice->sent_at->format('H:i'));
        $this->assertCount(1, $this->whatsappSentContaining('Tu hora estimada de llegada es a las 2:40 p. m.', '573005556666'));
    }

    public function test_si_la_fila_se_mueve_fuera_de_la_ventana_se_cancela_el_recordatorio_pendiente_con_hora_vieja(): void
    {
        $this->primeroEnAtencionDesdeLas14();
        app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente Dos',
            'service_id' => $this->service->id,
        ], notify: false);
        $third = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Cliente Tres',
            'service_id' => $this->service->id,
            'client_phone' => '300 333 4444',
        ], notify: false);

        // Recordatorio pendiente de una hora vieja (2:40); su hora real ahora es 3:20, fuera de la ventana de 15 min.
        $stale = ClientNotification::create([
            'notifiable_type' => $third->getMorphClass(),
            'notifiable_id' => $third->id,
            'type' => 'turn_reminder',
            'channel' => 'whatsapp',
            'title' => 'Tu turno está por comenzar',
            'body' => 'Tu turno está próximo. Hora estimada de atención: 2:40 p. m.',
            'url' => '/',
            'dedupe_key' => 'turn:'.$third->id.':turn_reminder:202611181440:whatsapp',
            'scheduled_for' => Carbon::parse('2026-11-18 14:25:00'),
            'expires_at' => Carbon::parse('2026-11-18 14:40:00'),
            'status' => ClientNotification::PENDING,
            'attempts' => 0,
        ]);

        $this->travelTo(Carbon::parse('2026-11-18 14:25:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame(ClientNotification::CANCELLED, $stale->fresh()->status);
        $this->assertSame([], $this->whatsappSentContaining('Hora estimada de atención: 2:40 p. m.', '573003334444'));
    }

    public function test_dar_turno_en_el_panel_acepta_telefono_opcional_y_lo_valida_si_se_escribe(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 14:00:00'));

        // Sin teléfono: el turno se crea igual y no hay avisos por WhatsApp.
        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Sin Telefono',
        ])->assertRedirect();

        $first = Turn::where('client_name', 'Sin Telefono')->firstOrFail();
        $this->assertSame('llamado', $first->status);
        $this->assertNull($first->client_phone);
        $this->assertSame(0, $first->clientNotifications()->where('channel', 'whatsapp')->count());

        // Teléfono con formato inválido: se rechaza con un mensaje claro en vez de guardar un número que nunca recibiría avisos.
        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Telefono Malo',
            'client_phone' => 'no-es-un-telefono',
        ])->assertSessionHasErrors('client_phone');
        $this->assertSame(1, Turn::count());

        // Con teléfono válido: la confirmación y el "eres el siguiente" llegan a ese número.
        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Con Telefono',
            'client_phone' => '300 123 4567',
        ])->assertRedirect();

        $second = Turn::where('client_name', 'Con Telefono')->firstOrFail();
        $this->assertSame('esperando', $second->status);
        $confirmacion = $this->whatsappSentContaining('quedó registrado correctamente', '573001234567');
        $this->assertCount(1, $confirmacion);
        $this->assertStringContainsString('🕒 Hora aproximada: 2:50 p. m.', $confirmacion[0]);
        $preparatePanel = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $preparatePanel);
        $this->assertStringContainsString('*Hora aproximada:* 2:50 p. m.', $preparatePanel[0]);

        // Al confirmar la llegada del #001 no se repite el "eres el siguiente".
        $this->travelTo(Carbon::parse('2026-11-18 14:10:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        $siguiente = $this->whatsappSentContaining('Eres el siguiente en ser atendido', '573001234567');
        $this->assertCount(1, $siguiente);
        $this->assertStringContainsString('*Hora aproximada:* 2:50 p. m.', $siguiente[0]);
    }
}

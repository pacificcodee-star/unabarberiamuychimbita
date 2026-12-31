<?php

namespace Tests\Feature;

use App\Models\ClientNotification;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\AttendanceAutomation;
use App\Services\ClientNotifier;
use App\Services\TurnQueueService;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Recordatorios automáticos de turnos por WhatsApp:
 *  - aviso de hora estimada de llegada 30 minutos antes del inicio estimado (turn_arrival);
 *  - recordatorio de llegada 15 minutos antes (turn_arrival_reminder);
 *  - recordatorio "tu turno está próximo" 15 minutos antes (turn_reminder).
 *
 * Evolution API está simulado con Http::fake y solo se usan teléfonos de prueba.
 * Cubre E-J del módulo de turnos y la protección ante citas/estados no válidos.
 */
class TurnReminderAutomationTest extends TestCase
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
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00')); // miércoles

        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'clave-prueba',
            'services.evolution.instance' => 'barberia',
            'services.evolution.send_gap_ms' => 0,
            'services.evolution.reply_delay_seconds' => 0,
        ]);

        $this->evolutionResponse = fn () => Http::response(['key' => ['id' => 'OK']]);
        Http::fake(['evolution.test/*' => function ($request, $options) {
            return ($this->evolutionResponse)($request, $options);
        }]);

        $this->admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->barber = User::factory()->create([
            'name' => 'Barbero Turnos',
            'role' => 'barbero',
            'attention_mode' => 'llegada',
            'active' => true,
        ]);
        $this->service = Service::create([
            'name' => 'Corte Turno',
            'price' => 25000,
            'duration_minutes' => 30,
            'active' => true,
        ]);
    }

    /** Deja un turno #1 en atención desde las 10:10 (termina 10:40). */
    private function firstInService(): Turn
    {
        $first = app(TurnService::class)->createFor($this->barber, [
            'client_name' => 'Primero Prueba',
            'service_id' => $this->service->id,
        ]);
        $this->travelTo(Carbon::parse('2026-11-18 10:10:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        return $first->fresh();
    }

    private function addWaiting(string $name, string $phone, bool $consent = true): Turn
    {
        $turn = app(TurnService::class)->createFor($this->barber, [
            'client_name' => $name,
            'client_phone' => $phone,
            'whatsapp_consent' => $consent,
            'service_id' => $this->service->id,
        ]);

        return $turn->fresh();
    }

    private function arrivalRow(Turn $turn, string $type): ?ClientNotification
    {
        return $turn->clientNotifications()->where('type', $type)->where('channel', 'whatsapp')->first();
    }

    private function reminderRow(Turn $turn): ?ClientNotification
    {
        return $turn->clientNotifications()->where('type', 'turn_reminder')->where('channel', 'whatsapp')->first();
    }

    /** @return string[] */
    private function sentTextsContaining(string $needle, ?string $number = null): array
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

    /** @return int[] */
    private function statusesContaining(string $needle, ?string $number = null): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/message/sendText/')
                && ($number === null || (string) ($pair[0]['number'] ?? '') === $number)
                && str_contains((string) ($pair[0]['text'] ?? ''), $needle))
            ->map(fn ($pair) => $pair[1]->status())
            ->values()
            ->all();
    }

    // E) Turno nuevo: aviso 30 minutos antes del inicio estimado, con hora de llegada y texto para acercarse.
    public function test_e_turno_nuevo_programa_aviso_30_minutos_antes_y_recordatorios(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Turno', '3000000201');
        $phone = '573000000201';

        $this->artisan('barberia:tick')->assertSuccessful();

        $estimate = app(TurnQueueService::class)->estimates($this->barber->id)[$turn->id]['start_at'];
        $this->assertSame('10:50', $estimate->format('H:i'));

        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $reminder = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER);
        $this->assertNotNull($notice);
        $this->assertNotNull($reminder);
        $this->assertSame('turn:'.$turn->id.':turn_arrival:whatsapp', $notice->dedupe_key);
        $this->assertSame('turn:'.$turn->id.':turn_arrival_reminder:whatsapp', $reminder->dedupe_key);
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame(ClientNotification::PENDING, $reminder->status);
        $this->assertSame('10:20', $notice->scheduled_for->format('H:i')); // 30 min antes de 10:50
        $this->assertSame('10:35', $reminder->scheduled_for->format('H:i')); // 15 min antes de 10:50
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 10:50 a. m.', $notice->body);
        $this->assertStringContainsString('Te recomendamos acercarte a la barbería', $notice->body);
        $this->assertSame([], $this->sentTextsContaining('Tu hora estimada de llegada', $phone));

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $notice->refresh();
        $this->assertSame(ClientNotification::SENT, $notice->status);
        $this->assertSame('10:20', $notice->sent_at->format('H:i'));
        $messages = $this->sentTextsContaining('Tu hora estimada de llegada es a las 10:50 a. m.', $phone);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Te recomendamos acercarte a la barbería', $messages[0]);
        $this->assertStringContainsString('¡Te esperamos para renovar tu estilo!', $messages[0]);

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $reminder->refresh();
        $this->assertSame(ClientNotification::SENT, $reminder->status);
        $this->assertSame('10:35', $reminder->sent_at->format('H:i'));
        $arrivalReminder = $this->sentTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', $phone);
        $this->assertCount(1, $arrivalReminder);
        $this->assertStringContainsString('Puedes comenzar a acercarte', $arrivalReminder[0]);

        $turnReminder = $this->reminderRow($turn);
        $this->assertNotNull($turnReminder);
        $this->assertSame(ClientNotification::SENT, $turnReminder->status);
        $this->assertSame('turn:'.$turn->id.':turn_reminder:whatsapp', $turnReminder->dedupe_key);
        $soon = $this->sentTextsContaining('Hora estimada de atención:* 10:50 a. m.', $phone);
        $this->assertCount(1, $soon);
        $this->assertStringContainsString('Tiempo aproximado:* 15 minutos.', $soon[0]);
    }

    // F) Cambio de hora estimada: los avisos pendientes se recalculan y no se duplican.
    public function test_f_cambio_de_hora_estimada_actualiza_los_avisos_pendientes(): void
    {
        $first = $this->firstInService();
        $second = $this->addWaiting('Segundo Prueba', '3000000202');
        $third = $this->addWaiting('Tercero Prueba', '3000000203');

        $queue = app(TurnQueueService::class);
        $this->assertSame('11:30', $queue->estimates($this->barber->id)[$third->id]['start_at']->format('H:i'));
        $this->assertSame('11:00', $this->arrivalRow($third, ClientNotifier::ARRIVAL_NOTICE)->scheduled_for->format('H:i'));
        $this->assertSame('11:15', $this->arrivalRow($third, ClientNotifier::ARRIVAL_REMINDER)->scheduled_for->format('H:i'));

        // El primero termina antes (10:21): el segundo pasa a llamado y el tercero sigue en espera con nueva hora.
        $this->travelTo(Carbon::parse('2026-11-18 10:21:00'));
        $this->actingAs($this->admin)->patch(route('turns.status', $first), [
            'status' => 'atendido',
            'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame('atendido', $first->fresh()->status);
        $this->assertSame('llamado', $second->fresh()->status);
        $this->assertSame('esperando', $third->fresh()->status);
        $this->assertSame('11:11', $queue->estimates($this->barber->id)[$third->id]['start_at']->format('H:i'));

        $notice = $this->arrivalRow($third, ClientNotifier::ARRIVAL_NOTICE);
        $reminder = $this->arrivalRow($third, ClientNotifier::ARRIVAL_REMINDER);
        $this->assertSame(ClientNotification::PENDING, $notice->status);
        $this->assertSame(ClientNotification::PENDING, $reminder->status);
        $this->assertSame('10:41', $notice->scheduled_for->format('H:i')); // 11:11 - 30
        $this->assertSame('10:56', $reminder->scheduled_for->format('H:i')); // 11:11 - 15
        $this->assertStringContainsString('Tu hora estimada de llegada es a las 11:11 a. m.', $notice->body);
        $this->assertStringContainsString('faltan 15 minutos para tu hora recomendada de llegada', $reminder->body);
        $this->assertStringContainsString('Puedes comenzar a acercarte', $reminder->body);
        $this->assertSame(1, $third->clientNotifications()->where('type', ClientNotifier::ARRIVAL_NOTICE)->count());
        $this->assertSame(1, $third->clientNotifications()->where('type', ClientNotifier::ARRIVAL_REMINDER)->count());
        $this->assertSame([], $this->sentTextsContaining('Tu hora estimada de llegada es a las 11:30 a. m.', '573000000203'));
        $this->assertSame([], $this->sentTextsContaining('Tu hora estimada de llegada es a las 10:50 a. m.', '573000000203'));
    }

    // F) Recordatorio pendiente cuando la fila se mueve: se cancela el aviso viejo y no se envía con la hora anterior.
    public function test_f_recordatorio_pendiente_se_cancela_sin_enviar_hora_vieja(): void
    {
        $first = $this->firstInService();
        $second = $this->addWaiting('Segundo Prueba', '3000000202');
        $phone = '573000000202';
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->evolutionResponse = function ($request) {
            return str_contains((string) ($request['text'] ?? ''), '¿Deseas conservar tu turno?')
                ? Http::response('error', 500)
                : Http::response(['key' => ['id' => 'OK']]);
        };

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $oldReminder = $this->reminderRow($second);
        $this->assertNotNull($oldReminder);
        $this->assertSame(ClientNotification::PENDING, $oldReminder->status);
        $this->assertGreaterThanOrEqual(1, $oldReminder->attempts);
        $this->assertSame('turn:'.$second->id.':turn_reminder:whatsapp', $oldReminder->dedupe_key);

        // A las 10:36 el primero termina antes: el segundo es llamado y el recordatorio pendiente ya no aplica.
        $this->evolutionResponse = fn () => Http::response(['key' => ['id' => 'OK']]);
        $this->travelTo(Carbon::parse('2026-11-18 10:36:00'));
        $this->actingAs($this->admin)->patch(route('turns.status', $first), [
            'status' => 'atendido',
            'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $this->assertSame('llamado', $second->fresh()->status);
        $oldReminder->refresh();
        $this->assertSame(ClientNotification::CANCELLED, $oldReminder->status);
        $this->assertCount(1, $this->sentTextsContaining('¡Llegó tu turno!', $phone));

        $this->travelTo(Carbon::parse('2026-11-18 10:37:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame([], $this->sentTextsContaining('Hora estimada de atención:* 10:50 a. m.', $phone));
    }

    // G) Turno cancelado: se invalidan los avisos pendientes y no sale nada después.
    public function test_g_turno_cancelado_no_recibe_recordatorios(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Cancela', '3000000204');
        $phone = '573000000204';
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertNotNull($this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE));
        $this->post(route('track.cancel', ['type' => 'turno', 'token' => $turn->public_token]))->assertRedirect();

        $this->assertSame('cancelado', $turn->fresh()->status);
        $this->assertSame(0, $turn->clientNotifications()
            ->whereIn('type', array_merge(ClientNotifier::ARRIVAL_TYPES, ['turn_reminder']))
            ->whereIn('status', [ClientNotification::PENDING, ClientNotification::SENDING])
            ->count());

        foreach (['10:20', '10:35', '10:50'] as $hour) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$hour.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
        }

        $this->assertSame([], $this->sentTextsContaining('Tu hora estimada de llegada', $phone));
        $this->assertSame([], $this->sentTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', $phone));
        $this->assertSame([], $this->sentTextsContaining('¿Deseas conservar tu turno?', $phone));
    }

    // G) Turno finalizado antes de sus avisos: aunque queden filas pendientes, no se envían.
    public function test_g_turno_finalizado_no_envia_avisos_pendientes(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Finalizado', '3000000205');
        $phone = '573000000205';
        $this->artisan('barberia:tick')->assertSuccessful();

        app(ClientNotifier::class)->turnStartingSoon($turn->fresh(), Carbon::parse('2026-11-18 10:50:00'), 15);
        $this->assertSame(ClientNotification::PENDING, $this->reminderRow($turn)->status);
        $this->assertSame(ClientNotification::PENDING, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE)->status);

        // Se marca como finalizado sin pasar por los canceladores normales (simula una carrera).
        $turn->update(['status' => 'atendido', 'finished_at' => now()]);

        $this->travelTo(Carbon::parse('2026-11-18 10:11:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $reminder = $this->reminderRow($turn);
        $this->assertSame(ClientNotification::CANCELLED, $reminder->status);
        $this->assertStringContainsString('ya no está en espera', (string) $reminder->last_error);

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame(ClientNotification::CANCELLED, $notice->status);
        $this->assertStringContainsString('ya no está en espera', (string) $notice->last_error);

        $this->assertSame([], $this->sentTextsContaining('¿Deseas conservar tu turno?', $phone));
        $this->assertSame([], $this->sentTextsContaining('Tu hora estimada de llegada', $phone));
    }

    // H) Reinicio simulado del contenedor: los avisos siguen en base de datos y salen una sola vez.
    public function test_h_avisos_de_turno_persisten_tras_reinicio(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Reinicio', '3000000206');
        $phone = '573000000206';
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->app->forgetInstance(ClientNotifier::class);
        $this->app->forgetInstance(TurnQueueService::class);
        $this->app->forgetInstance(AttendanceAutomation::class);

        $this->travelTo(Carbon::parse('2026-11-18 10:20:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(ClientNotification::SENT, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE)->status);

        $this->app->forgetInstance(ClientNotifier::class);
        $this->app->forgetInstance(TurnQueueService::class);
        $this->app->forgetInstance(AttendanceAutomation::class);

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame(ClientNotification::SENT, $this->arrivalRow($turn, ClientNotifier::ARRIVAL_REMINDER)->status);
        $this->assertSame(ClientNotification::SENT, $this->reminderRow($turn)->status);
        $this->assertCount(1, $this->sentTextsContaining('Tu hora estimada de llegada es a las 10:50 a. m.', $phone));
        $this->assertCount(1, $this->sentTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', $phone));
        $this->assertCount(1, $this->sentTextsContaining('¿Deseas conservar tu turno?', $phone));
    }

    // I) Caída temporal de Evolution: los avisos operativos reintentan más de 3 veces y luego entregan.
    public function test_i_aviso_operativo_reintenta_cuando_evolution_falla_temporalmente(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Caida', '3000000207');
        $phone = '573000000207';
        $this->artisan('barberia:tick')->assertSuccessful();

        $calls = 0;
        $this->evolutionResponse = function ($request) use (&$calls) {
            if (str_contains((string) ($request['text'] ?? ''), 'Tu hora estimada de llegada')) {
                return ++$calls <= 4
                    ? Http::response('error', 500)
                    : Http::response(['key' => ['id' => 'OK']]);
            }

            return Http::response(['key' => ['id' => 'OK']]);
        };

        foreach (['10:20', '10:21', '10:22', '10:23'] as $index => $hour) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$hour.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
            $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
            $this->assertSame(ClientNotification::PENDING, $notice->status);
            $this->assertSame($index + 1, $notice->attempts);
        }

        $this->travelTo(Carbon::parse('2026-11-18 10:24:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $notice = $this->arrivalRow($turn, ClientNotifier::ARRIVAL_NOTICE);
        $this->assertSame(ClientNotification::SENT, $notice->status);
        $this->assertSame(4, $notice->attempts);
        $this->assertSame('10:24', $notice->sent_at->format('H:i'));
        $this->assertSame([500, 500, 500, 500, 200], $this->statusesContaining('Tu hora estimada de llegada', $phone));

        $this->travelTo(Carbon::parse('2026-11-18 10:25:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->sentTextsContaining('Tu hora estimada de llegada es a las 10:50 a. m.', $phone));
    }

    // J) Prevención de duplicados: varias ejecuciones del scheduler no repiten mensajes ni filas.
    public function test_j_prevencion_de_duplicados_en_avisos_de_turno(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Duplicados', '3000000208');
        $phone = '573000000208';
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        for ($i = 0; $i < 4; $i++) {
            $this->artisan('barberia:tick')->assertSuccessful();
        }

        $this->assertSame(1, $turn->clientNotifications()->where('type', ClientNotifier::ARRIVAL_NOTICE)->where('channel', 'whatsapp')->count());
        $this->assertSame(1, $turn->clientNotifications()->where('type', ClientNotifier::ARRIVAL_REMINDER)->where('channel', 'whatsapp')->count());
        $this->assertSame(1, $turn->clientNotifications()->where('type', 'turn_reminder')->where('channel', 'whatsapp')->count());
        $this->assertSame('turn:'.$turn->id.':turn_reminder:whatsapp', $this->reminderRow($turn)->dedupe_key);
        $this->assertCount(1, $this->sentTextsContaining('Tu hora estimada de llegada es a las 10:50 a. m.', $phone));
        $this->assertCount(1, $this->sentTextsContaining('faltan 15 minutos para tu hora recomendada de llegada', $phone));
        $this->assertCount(1, $this->sentTextsContaining('¿Deseas conservar tu turno?', $phone));
    }

    // J) Aviso viejo con la hora en la clave (versión anterior): se anula y no se duplica con la clave estable.
    public function test_j_aviso_legado_con_hora_en_clave_se_anula_sin_duplicar_envio(): void
    {
        $this->firstInService();
        $turn = $this->addWaiting('Cliente Legado', '3000000209');
        $phone = '573000000209';
        $this->artisan('barberia:tick')->assertSuccessful();

        $legacy = ClientNotification::create([
            'notifiable_type' => $turn->getMorphClass(),
            'notifiable_id' => $turn->id,
            'type' => 'turn_reminder',
            'channel' => 'whatsapp',
            'title' => 'Recordatorio viejo',
            'body' => 'Contenido legado que no debe enviarse.',
            'url' => '/',
            'dedupe_key' => 'turn:'.$turn->id.':turn_reminder:202611181050:whatsapp',
            'scheduled_for' => Carbon::parse('2026-11-18 10:35:00'),
            'expires_at' => Carbon::parse('2026-11-18 10:50:00'),
            'status' => ClientNotification::PENDING,
            'attempts' => 0,
        ]);

        $this->travelTo(Carbon::parse('2026-11-18 10:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame(ClientNotification::CANCELLED, $legacy->fresh()->status);
        $stable = ClientNotification::where('dedupe_key', 'turn:'.$turn->id.':turn_reminder:whatsapp')->first();
        $this->assertNotNull($stable);
        $this->assertSame(ClientNotification::SENT, $stable->status);
        $this->assertSame('turn:'.$turn->id.':turn_reminder:whatsapp', $stable->dedupe_key);
        $this->assertCount(1, $this->sentTextsContaining('¿Deseas conservar tu turno?', $phone));
        $this->assertSame([], $this->sentTextsContaining('Contenido legado que no debe enviarse', $phone));
    }
}

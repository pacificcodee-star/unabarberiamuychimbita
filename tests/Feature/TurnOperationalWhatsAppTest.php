<?php

namespace Tests\Feature;

use App\Models\ClientNotification;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\AttendanceAutomation;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Los turnos creados en el panel (o en la web sin casilla de avisos) no tienen
 * whatsapp_consent, pero sus avisos operativos (llamado, próximo, recordatorio y llegada)
 * sí deben salir al teléfono válido registrado.
 */
class TurnOperationalWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $barber;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));

        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.instance' => 'barberia',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.bot_enabled' => true,
            'services.evolution.send_gap_ms' => 0,
        ]);
        Http::fake(['evolution.test/*' => Http::response(['key' => ['id' => 'X']])]);

        $this->admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->barber = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        $this->service = Service::create(['name' => 'Corte', 'price' => 25000, 'duration_minutes' => 60, 'active' => true]);
    }

    /** @return string[] */
    private function whatsappTextsContaining(string $needle, string $number): array
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), '/message/sendText/')
                && (string) ($request['number'] ?? '') === $number
                && str_contains((string) ($request['text'] ?? ''), $needle))
            ->map(fn ($request) => (string) $request['text'])
            ->values()
            ->all();
    }

    public function test_un_turno_creado_en_el_panel_sin_autorizacion_recibe_el_llamado_por_whatsapp(): void
    {
        $response = $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Panel',
            'client_phone' => '300 123 4567',
        ]);

        $response->assertRedirect();
        $turn = Turn::firstOrFail();
        $this->assertFalse($turn->whatsapp_consent);
        $this->assertSame('llamado', $turn->status);

        $called = $turn->clientNotifications()->where('type', 'turn_called')->where('channel', 'whatsapp')->first();
        $this->assertNotNull($called);
        $this->assertSame(ClientNotification::SENT, $called->status);
        $this->assertCount(1, $this->whatsappTextsContaining('¡Llegó tu turno #001!', '573001234567'));
    }

    public function test_turno_creado_en_el_panel_sin_autorizacion_avisa_registro_una_sola_vez(): void
    {
        $first = app(TurnService::class)->createFor($this->barber, [
            'service_id' => $this->service->id,
            'client_name' => 'Primero',
        ], notify: false, advanceQueue: false);
        $first->update(['status' => 'atendiendo', 'started_at' => now()]);

        $turn = app(TurnService::class)->createFor($this->barber, [
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Panel',
            'client_phone' => '300 123 4567',
        ]);
        $this->assertFalse($turn->whatsapp_consent);

        $this->assertCount(1, $this->whatsappTextsContaining('quedó registrado correctamente', '573001234567'));
        $confirmed = $turn->clientNotifications()->where('type', 'turn_confirmed')->where('channel', 'whatsapp')->first();
        $this->assertNotNull($confirmed);
        $this->assertSame(ClientNotification::SENT, $confirmed->status);
    }

    public function test_cambiar_el_estado_a_llamado_desde_el_panel_envia_el_aviso_por_whatsapp(): void
    {
        config(['notificaciones.auto_queue' => false]);

        $turn = app(TurnService::class)->createFor($this->barber, [
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Panel',
            'client_phone' => '300 123 4567',
            'whatsapp_consent' => false,
        ], notify: false);
        $this->assertSame('esperando', $turn->status);

        $this->actingAs($this->admin)->patch(route('turns.status', $turn), ['status' => 'llamado'])->assertRedirect();

        $this->assertSame('llamado', $turn->fresh()->status);
        $called = $turn->clientNotifications()->where('type', 'turn_called')->where('channel', 'whatsapp')->first();
        $this->assertNotNull($called);
        $this->assertSame(ClientNotification::SENT, $called->status);
        $this->assertCount(1, $this->whatsappTextsContaining('¡Llegó tu turno #001!', '573001234567'));
    }

    public function test_el_recordatorio_de_turno_sin_autorizacion_se_envia_y_no_cancela_el_turno(): void
    {
        $first = app(TurnService::class)->createFor($this->barber, [
            'service_id' => $this->service->id,
            'client_name' => 'Primero',
        ]);
        $this->travelTo(Carbon::parse('2026-11-18 10:10:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        $turn = app(TurnService::class)->createFor($this->barber, [
            'service_id' => $this->service->id,
            'client_name' => 'Cliente Panel',
            'client_phone' => '300 123 4567',
            'whatsapp_consent' => false,
        ]);
        $this->assertSame('esperando', $turn->status);

        // Inicio estimado 11:20 (termina el primero a las 11:10 + 10 min de margen).
        $this->travelTo(Carbon::parse('2026-11-18 11:05:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $reminder = $turn->clientNotifications()->where('type', 'turn_reminder')->where('channel', 'whatsapp')->first();
        $this->assertNotNull($reminder);
        $this->assertSame(ClientNotification::SENT, $reminder->status);
        $this->assertCount(1, $this->whatsappTextsContaining('¿Deseas conservar tu turno?', '573001234567'));

        $this->travelTo(Carbon::parse('2026-11-18 11:22:00'));
        $result = app(AttendanceAutomation::class)->run();
        $this->assertSame(0, $result['cancelled']);
        $this->assertSame('esperando', $turn->fresh()->status);
    }
}

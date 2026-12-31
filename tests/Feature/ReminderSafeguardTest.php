<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\ConsentRecord;
use App\Models\Service;
use App\Models\StaffNotification;
use App\Models\Turn;
use App\Models\User;
use App\Services\ClientNotifier;
use App\Services\ReminderSafeguard;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Red de seguridad de avisos: si una cita o turno activo se queda sin canal o un aviso
 * relevante falla o vence, el equipo recibe una alerta una sola vez en la campana.
 */
class ReminderSafeguardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $barber;

    private Service $service;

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
        ]);
        Http::fake(['evolution.test/*' => Http::response(['key' => ['id' => 'OK']])]);

        $this->admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->barber = User::factory()->create([
            'name' => 'Barbero Prueba',
            'role' => 'barbero',
            'attention_mode' => 'citas',
            'active' => true,
        ]);
        $this->service = Service::create([
            'name' => 'Corte Prueba',
            'price' => 25000,
            'duration_minutes' => 30,
            'active' => true,
        ]);
    }

    private function appointment(Carbon $start, string $status = 'confirmada', string $phone = '3000000101', bool $consent = true, string $name = 'Cliente Prueba'): Appointment
    {
        return Appointment::create([
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => $name,
            'client_phone' => $phone,
            'whatsapp_consent' => $consent,
            'appointment_date' => $start->toDateString(),
            'appointment_time' => $start->format('H:i'),
            'status' => $status,
        ]);
    }

    private function notifyAppointment(Appointment $appointment): void
    {
        $notifier = app(ClientNotifier::class);
        $notifier->appointmentBooked($appointment->fresh()->load(['barber', 'service']));
        $notifier->flush();
    }

    private function alerts()
    {
        return StaffNotification::query()->where('type', ReminderSafeguard::ALERT_TYPE)->get();
    }

    private function turnBarber(): User
    {
        return User::factory()->create([
            'name' => 'Barbero Turnos',
            'role' => 'barbero',
            'attention_mode' => 'llegada',
            'active' => true,
        ]);
    }

    private function firstInService(User $barber): Turn
    {
        $first = app(TurnService::class)->createFor($barber, [
            'client_name' => 'Primero Prueba',
            'service_id' => $this->service->id,
        ]);
        $this->travelTo(Carbon::parse('2026-11-18 10:10:00'));
        $this->actingAs($this->admin)->patchJson(route('turns.attendance', $first), ['decision' => 'presente'])->assertOk();

        return $first->fresh();
    }

    public function test_cita_activa_sin_recordatorio_lo_reprograma_el_guardia(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));

        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame(1, $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->where('status', ClientNotification::PENDING)
            ->count());
        $this->assertCount(0, $this->alerts());
    }

    public function test_cita_sin_autorizacion_recibe_avisos_por_whatsapp_sin_alertas(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'), consent: false);
        $this->notifyAppointment($appointment);

        $booked = $appointment->clientNotifications()
            ->where('type', 'appt_booked')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($booked);
        $this->assertSame(ClientNotification::SENT, $booked->status);
        $this->assertSame(ClientNotification::PENDING, $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->value('status'));

        $this->travelTo(Carbon::parse('2026-11-18 11:00:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(0, $this->alerts());

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame(ClientNotification::SENT, $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->value('status'));
        $this->assertCount(0, $this->alerts());
    }

    public function test_cita_con_aviso_whatsapp_fallido_alerta_al_equipo_una_sola_vez(): void
    {
        config(['services.evolution.url' => null, 'services.evolution.apikey' => null]);

        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);

        $failed = $appointment->clientNotifications()
            ->where('type', 'appt_booked')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($failed);
        $this->assertSame(ClientNotification::FAILED, $failed->status);

        $this->artisan('barberia:tick')->assertSuccessful();

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $alert = $alerts->first();
        $this->assertStringContainsString('/appointments?aviso=cita-'.$appointment->id.'-aviso-', (string) $alert->url);
        $this->assertStringContainsString('falló', (string) $alert->body);
        $this->assertStringContainsString('WhatsApp Business no está configurado', (string) $alert->body);

        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->alerts());
    }

    public function test_cita_con_aviso_entregado_no_genera_alertas(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $this->assertSame(ClientNotification::SENT, $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->value('status'));
        $this->assertCount(0, $this->alerts());
    }

    public function test_fallo_de_whatsapp_se_alerta_aunque_el_push_haya_salido(): void
    {
        $barber = $this->turnBarber();
        $turn = app(TurnService::class)->createFor($barber, [
            'client_name' => 'Cliente Canales',
            'client_phone' => '3000000399',
            'whatsapp_consent' => true,
            'service_id' => $this->service->id,
        ], notify: false, advanceQueue: false);

        $base = $turn->notificationKey().':turn_called';
        foreach ([
            ['push', ClientNotification::SENT, null],
            ['whatsapp', ClientNotification::FAILED, 'WhatsApp Business no está configurado.'],
        ] as [$channel, $status, $error]) {
            ClientNotification::create([
                'notifiable_type' => $turn->getMorphClass(),
                'notifiable_id' => $turn->id,
                'type' => 'turn_called',
                'channel' => $channel,
                'title' => 'Llamado de turno',
                'body' => '¡Llegó tu turno!',
                'url' => '/',
                'dedupe_key' => $base.':'.$channel,
                'scheduled_for' => now(),
                'expires_at' => now()->addHour(),
                'status' => $status,
                'attempts' => 1,
                'last_error' => $error,
                'sent_at' => $status === ClientNotification::SENT ? now() : null,
            ]);
        }

        app(ClientNotifier::class)->scheduleTurnArrival($turn, now()->addMinutes(20));
        app(ReminderSafeguard::class)->run();

        $alert = $this->alerts()->first(fn ($item) => str_contains((string) $item->url, '/turns?aviso=turno-'.$turn->id.'-aviso-'));
        $this->assertNotNull($alert);
        $this->assertStringContainsString('WhatsApp', (string) $alert->body);
        $this->assertStringContainsString('falló', (string) $alert->body);
    }

    public function test_turno_con_contacto_manual_sin_push_alerta_al_equipo(): void
    {
        $barber = $this->turnBarber();
        $this->firstInService($barber);

        $turn = app(TurnService::class)->createFor($barber, [
            'client_name' => 'Cliente Manual',
            'client_phone' => '3000000301',
            'whatsapp_consent' => false,
            'service_id' => $this->service->id,
        ], notify: false);
        ConsentRecord::grant($turn, 'tratamiento_reserva', 'whatsapp_manual');

        $this->artisan('barberia:tick')->assertSuccessful();

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $alert = $alerts->first();
        $this->assertStringContainsString('/turns?aviso=turno-'.$turn->id.'-sin-canal', (string) $alert->url);
        $this->assertStringContainsString('teléfono escrito a mano', (string) $alert->body);

        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->alerts());
    }

    public function test_turno_con_telefono_invalido_alerta_al_equipo(): void
    {
        $barber = $this->turnBarber();
        $this->firstInService($barber);

        $turn = app(TurnService::class)->createFor($barber, [
            'client_name' => 'Cliente Sin Telefono',
            'client_phone' => 'no-valido',
            'whatsapp_consent' => true,
            'service_id' => $this->service->id,
        ], notify: false);

        $this->artisan('barberia:tick')->assertSuccessful();

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $alert = $alerts->first();
        $this->assertStringContainsString('/turns?aviso=turno-'.$turn->id.'-sin-canal', (string) $alert->url);
        $this->assertStringContainsString('El teléfono registrado no es válido', (string) $alert->body);
        $this->assertSame(ClientNotification::CANCELLED, $turn->clientNotifications()
            ->where('type', ClientNotifier::ARRIVAL_NOTICE)
            ->where('channel', 'whatsapp')
            ->value('status'));
    }
}

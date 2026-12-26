<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientBookingActions;
use App\Services\ClientNotifier;
use App\Services\TurnQueueService;
use App\Services\WhatsApp\BookingMessenger;
use App\Support\AttendanceConfirmation;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Recordatorios automáticos de citas por WhatsApp (30 minutos antes).
 *
 * Evolution API está simulado con Http::fake y solo se usan teléfonos de prueba.
 * Cubre A-J del módulo de citas: confirmada >30 min, confirmada <30 min, reprogramación,
 * cancelación, cita nueva pendiente, cita atendida, teléfono inválido, reinicio,
 * caída temporal de Evolution y prevención de duplicados.
 */
class AppointmentReminderAutomationTest extends TestCase
{
    use RefreshDatabase;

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

    private function reminderRow(Appointment $appointment): ?ClientNotification
    {
        return $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->first();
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

    // A) Cita confirmada con más de 30 minutos de anticipación: un recordatorio 30 minutos antes.
    public function test_a_cita_confirmada_con_mas_de_30_minutos_recibe_un_recordatorio_30_minutos_antes(): void
    {
        $start = Carbon::parse('2026-11-18 13:00:00');
        $appointment = $this->appointment($start);
        $this->notifyAppointment($appointment);

        $row = $this->reminderRow($appointment);
        $this->assertNotNull($row);
        $this->assertSame(ClientNotification::PENDING, $row->status);
        $this->assertSame('appointment:'.$appointment->id.':appt_reminder_30:'.$start->format('YmdHi').':whatsapp', $row->dedupe_key);
        $this->assertSame('12:30', $row->scheduled_for->format('H:i'));
        $this->assertSame('12:50', $row->expires_at->format('H:i'));
        $this->assertSame([], $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));

        $this->travelTo(Carbon::parse('2026-11-18 12:29:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame([], $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->artisan('barberia:tick')->assertSuccessful();

        $row->refresh();
        $this->assertSame(ClientNotification::SENT, $row->status);
        $this->assertSame('12:30', $row->sent_at->format('H:i'));
        $messages = $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('👤 *Cliente:* Cliente Prueba', $messages[0]);
        $this->assertStringContainsString('✂️ *Servicio:* Corte Prueba', $messages[0]);
        $this->assertStringContainsString('📅 *Fecha:* miércoles 18 de noviembre', $messages[0]);
        $this->assertStringContainsString('🕒 *Hora:* 1:00 p. m.', $messages[0]);
        $this->assertStringContainsString('Dirígete a la barbería 5 minutos antes', $messages[0]);
    }

    // B) Cita confirmada con menos de 30 minutos: la confirmación ya lleva los datos y recibe un segundo aviso 10 minutos antes.
    public function test_b_cita_confirmada_con_menos_de_30_minutos_recibe_recordatorio_de_respaldo_10_minutos_antes(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 10:20:00'));
        $this->notifyAppointment($appointment);

        $reminder = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_10')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($reminder);
        $this->assertSame(ClientNotification::PENDING, $reminder->status);
        $this->assertSame('10:10', $reminder->scheduled_for->format('H:i'));
        $this->assertSame(0, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->count());

        $messages = $this->sentTextsContaining('*Detalles de tu cita:*', '573000000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('quedó *confirmada*', $messages[0]);
        $this->assertStringContainsString('Dirígete a la barbería *5 minutos antes*', $messages[0]);
        $this->assertStringNotContainsString('Te enviaremos un recordatorio', $messages[0]);

        $this->travelTo(Carbon::parse('2026-11-18 10:05:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame([], $this->sentTextsContaining('En 10 minutos te esperamos', '573000000101'));

        $this->travelTo(Carbon::parse('2026-11-18 10:10:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->artisan('barberia:tick')->assertSuccessful();
        $reminder->refresh();
        $this->assertSame(ClientNotification::SENT, $reminder->status);
        $sent = $this->sentTextsContaining('En 10 minutos te esperamos', '573000000101');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('👤 *Cliente:* Cliente Prueba', $sent[0]);
        $this->assertStringContainsString('🕒 *Hora:* 10:20 a. m.', $sent[0]);
        $this->assertStringContainsString('Dirígete a la barbería 5 minutos antes', $sent[0]);
    }

    // B) Cita pendiente agendada a las 1:40 p. m. para las 2:00 p. m.: confirmación inmediata y segundo aviso 10 minutos antes.
    public function test_b_cita_pendiente_agendada_con_20_minutos_recibe_recordatorio_de_respaldo(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 13:40:00'));
        $appointment = $this->appointment(Carbon::parse('2026-11-18 14:00:00'), status: 'pendiente');
        $this->notifyAppointment($appointment);

        $this->assertCount(1, $this->sentTextsContaining('Por favor confirma tu cita', '573000000101'));

        $covered = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($covered);
        $this->assertSame(ClientNotification::SENT, $covered->status);
        $this->assertStringContainsString('Incluido en el mensaje', (string) $covered->last_error);

        $fallback = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_10')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($fallback);
        $this->assertSame(ClientNotification::PENDING, $fallback->status);
        $this->assertSame('13:50', $fallback->scheduled_for->format('H:i'));

        app(ClientBookingActions::class)->apply($appointment->fresh(), 'confirmar');

        $this->travelTo(Carbon::parse('2026-11-18 13:50:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $fallback->refresh();
        $this->assertSame(ClientNotification::SENT, $fallback->status);
        $reminders = $this->sentTextsContaining('En 10 minutos te esperamos', '573000000101');
        $this->assertCount(1, $reminders);
        $this->assertStringContainsString('🕒 *Hora:* 2:00 p. m.', $reminders[0]);

        $this->travelTo(Carbon::parse('2026-11-18 13:55:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame('confirmada', $appointment->fresh()->status);
    }

    // B) Cita agendada faltando 15 minutos: se confirma sola y recibe el segundo aviso 10 minutos antes.
    public function test_b_cita_agendada_con_15_minutos_se_confirma_sola_y_recibe_recordatorio_de_respaldo(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 10:15:00'), status: 'pendiente');
        $this->notifyAppointment($appointment);

        $this->assertSame('confirmada', $appointment->fresh()->status);
        $this->assertSame(0, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->count());
        $fallback = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_10')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($fallback);
        $this->assertSame(ClientNotification::PENDING, $fallback->status);
        $this->assertSame('10:05', $fallback->scheduled_for->format('H:i'));

        $messages = $this->sentTextsContaining('confirmada automáticamente', '573000000101');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('en 15 minutos', $messages[0]);
        $this->assertStringContainsString('Dirígete ya a la barbería', $messages[0]);
        $this->assertStringNotContainsString('recordatorio *30 minutos antes*', $messages[0]);

        $this->travelTo(Carbon::parse('2026-11-18 10:05:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $fallback->refresh();
        $this->assertSame(ClientNotification::SENT, $fallback->status);
        $this->assertCount(1, $this->sentTextsContaining('En 10 minutos te esperamos', '573000000101'));
    }

    // B) Cita agendada faltando 8 minutos: se confirma sola y recibe el segundo aviso 5 minutos antes.
    public function test_b_cita_agendada_con_8_minutos_recibe_recordatorio_de_respaldo_5_minutos_antes(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 13:52:00'));
        $appointment = $this->appointment(Carbon::parse('2026-11-18 14:00:00'), status: 'pendiente');
        $this->notifyAppointment($appointment);

        $this->assertSame('confirmada', $appointment->fresh()->status);
        $this->assertSame(0, $appointment->clientNotifications()->where('type', 'appt_reminder_10')->count());
        $fallback = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_5')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($fallback);
        $this->assertSame(ClientNotification::PENDING, $fallback->status);
        $this->assertSame('13:55', $fallback->scheduled_for->format('H:i'));

        $this->travelTo(Carbon::parse('2026-11-18 13:55:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $fallback->refresh();
        $this->assertSame(ClientNotification::SENT, $fallback->status);
        $reminders = $this->sentTextsContaining('En 5 minutos te esperamos', '573000000101');
        $this->assertCount(1, $reminders);
        $this->assertStringContainsString('Dirígete ya a la barbería', $reminders[0]);
        $this->assertStringContainsString('🕒 *Hora:* 2:00 p. m.', $reminders[0]);
    }

    // B) Cita reservada por el bot 20 minutos antes: el mensaje del chat es el primero y el respaldo de 10 minutos es el segundo.
    public function test_b_cita_reservada_por_el_bot_20_minutos_antes_programa_recordatorio_de_respaldo(): void
    {
        $this->travelTo(Carbon::parse('2026-11-18 13:40:00'));
        $appointment = $this->appointment(Carbon::parse('2026-11-18 14:00:00'));
        AttendanceConfirmation::mark($appointment);

        $notifier = app(ClientNotifier::class);
        $notifier->scheduleAppointmentReminders($appointment->fresh()->load(['barber', 'service']), justConfirmed: true);

        $this->assertSame(0, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->count());
        $fallback = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_10')
            ->where('channel', 'whatsapp')
            ->first();
        $this->assertNotNull($fallback);
        $this->assertSame(ClientNotification::PENDING, $fallback->status);
        $this->assertSame('13:50', $fallback->scheduled_for->format('H:i'));
    }

    // C) Cita reprogramada: se anula el recordatorio viejo y se programa el nuevo horario.
    public function test_c_cita_reprogramada_actualiza_el_recordatorio_y_el_mensaje(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 14:00:00'));
        $this->notifyAppointment($appointment);
        $old = $this->reminderRow($appointment);
        $this->assertNotNull($old);

        $before = ['status' => $appointment->status, 'starts_at' => $appointment->startsAt()];
        $notifier = app(ClientNotifier::class);
        $appointment->update(['appointment_time' => '15:00']);
        $notifier->appointmentChanged($appointment->fresh()->load(['barber', 'service']), $before);
        $notifier->flush();

        $old->refresh();
        $this->assertSame(ClientNotification::CANCELLED, $old->status);

        $fresh = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('channel', 'whatsapp')
            ->where('status', ClientNotification::PENDING)
            ->first();
        $this->assertNotNull($fresh);
        $this->assertNotSame($old->id, $fresh->id);
        $this->assertSame(ClientNotification::PENDING, $fresh->status);
        $this->assertSame('14:30', $fresh->scheduled_for->format('H:i'));
        $this->assertStringContainsString('202611181500', $fresh->dedupe_key);

        $rescheduled = $this->sentTextsContaining('Nuevos detalles', '573000000101');
        $this->assertCount(1, $rescheduled);
        $this->assertStringContainsString('🕒 *Hora:* 3:00 p. m.', $rescheduled[0]);
        $this->assertStringContainsString('Te enviaremos un recordatorio *30 minutos antes*.', $rescheduled[0]);

        $this->travelTo(Carbon::parse('2026-11-18 14:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $fresh->refresh();
        $this->assertSame(ClientNotification::SENT, $fresh->status);
        $reminders = $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101');
        $this->assertCount(1, $reminders);
        $this->assertStringContainsString('🕒 *Hora:* 3:00 p. m.', $reminders[0]);
        $oldHourReminders = array_values(array_filter(
            $this->sentTextsContaining('En 30 minutos te esperamos'),
            fn ($text) => str_contains($text, '2:00 p. m.')
        ));
        $this->assertSame([], $oldHourReminders);
    }

    // C) Reprogramada a menos de 30 minutos: no promete el recordatorio de 30 y programa el respaldo de 10.
    public function test_c_cita_reprogramada_a_menos_de_30_minutos_no_promete_recordatorio_de_30_y_programa_el_de_10(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 15:00:00'));
        $this->notifyAppointment($appointment);

        $before = ['status' => $appointment->status, 'starts_at' => $appointment->startsAt()];
        $notifier = app(ClientNotifier::class);
        $appointment->update(['appointment_time' => '10:20']);
        $notifier->appointmentChanged($appointment->fresh()->load(['barber', 'service']), $before);
        $notifier->flush();

        $this->assertSame(0, $appointment->clientNotifications()
            ->where('type', 'appt_reminder_30')
            ->where('status', ClientNotification::PENDING)
            ->count());
        $fallback = $appointment->clientNotifications()
            ->where('type', 'appt_reminder_10')
            ->where('channel', 'whatsapp')
            ->where('status', ClientNotification::PENDING)
            ->first();
        $this->assertNotNull($fallback);
        $this->assertSame('10:10', $fallback->scheduled_for->format('H:i'));

        $rescheduled = $this->sentTextsContaining('Nuevos detalles', '573000000101');
        $this->assertCount(1, $rescheduled);
        $this->assertStringContainsString('Dirígete a la barbería *5 minutos antes*', $rescheduled[0]);
        $this->assertStringNotContainsString('Te enviaremos un recordatorio', $rescheduled[0]);
        $this->assertSame([], $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
    }

    // D) Cita cancelada: se cancelan los avisos pendientes y no sale ningún recordatorio después.
    public function test_d_cita_cancelada_anula_el_recordatorio_y_no_envia_nada(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);
        $row = $this->reminderRow($appointment);
        $this->assertNotNull($row);

        $this->post(route('track.cancel', ['type' => 'cita', 'token' => $appointment->public_token]))
            ->assertSessionHas('track_success');

        $this->assertSame('cancelada', $appointment->fresh()->status);
        $row->refresh();
        $this->assertSame(ClientNotification::CANCELLED, $row->status);
        $this->assertSame(1, $appointment->clientNotifications()->where('type', 'appt_cancelled')->where('channel', 'whatsapp')->where('status', ClientNotification::SENT)->count());

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertSame([], $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
        $this->assertSame([], $this->sentTextsContaining('Tu cita está próxima', '573000000101'));
    }

    // E) Cita nueva pendiente: programa el recordatorio y lo conserva cuando el cliente confirma.
    public function test_e_cita_pendiente_nueva_programa_recordatorio_y_lo_conserva_al_confirmar(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'), status: 'pendiente');
        $this->notifyAppointment($appointment);

        $row = $this->reminderRow($appointment);
        $this->assertNotNull($row);
        $this->assertSame(ClientNotification::PENDING, $row->status);
        $this->assertSame('12:30', $row->scheduled_for->format('H:i'));
        $this->assertCount(1, $this->sentTextsContaining('Por favor confirma tu cita', '573000000101'));

        app(ClientBookingActions::class)->apply($appointment->fresh(), 'confirmar');

        $this->assertSame('confirmada', $appointment->fresh()->status);
        $this->assertSame(1, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->where('channel', 'whatsapp')->where('status', ClientNotification::PENDING)->count());
        $this->assertCount(1, $this->sentTextsContaining('quedó *confirmada*', '573000000101'));

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $row->refresh();
        $this->assertSame(ClientNotification::SENT, $row->status);
        $this->assertCount(1, $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
    }

    // F) Cita que ya quedó atendida antes de la hora del recordatorio: el envío se cancela al detectarlo.
    public function test_f_recordatorio_pendiente_de_cita_atendida_no_se_envia(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);
        $row = $this->reminderRow($appointment);
        $this->assertSame(ClientNotification::PENDING, $row->status);

        $appointment->update(['status' => 'atendida']);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $row->refresh();
        $this->assertSame(ClientNotification::CANCELLED, $row->status);
        $this->assertStringContainsString('ya no está activa', (string) $row->last_error);
        $this->assertSame([], $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
    }

    // G) Teléfono inválido con autorización: no se llama a Evolution y queda registrado el motivo.
    public function test_g_cita_con_telefono_invalido_no_envia_y_registra_motivo(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'), phone: 'no-valido');
        $this->notifyAppointment($appointment);
        $row = $this->reminderRow($appointment);
        $this->assertNotNull($row);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $row->refresh();
        $this->assertSame(ClientNotification::CANCELLED, $row->status);
        $this->assertSame('Sin teléfono válido.', $row->last_error);
        $sent = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/message/sendText/'))->count();
        $this->assertSame(0, $sent);
    }

    // G2) Cita sin casilla de autorización: recibe confirmación y recordatorio, sin duplicarse.
    public function test_cita_sin_autorizacion_recibe_confirmacion_y_recordatorio_sin_duplicarse(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'), status: 'pendiente', consent: false);

        $notifier = app(ClientNotifier::class);
        $notifier->appointmentBooked($appointment->fresh()->load(['barber', 'service']));
        $notifier->flush();
        app(BookingMessenger::class)->requestAppointmentConfirmation($appointment->fresh());

        $this->assertCount(1, $this->sentTextsContaining('Por favor confirma tu cita', '573000000101'));
        $this->assertSame(ClientNotification::SENT, $appointment->clientNotifications()
            ->where('type', 'appt_booked')->where('channel', 'whatsapp')->value('status'));
        $this->assertSame(ClientNotification::PENDING, $this->reminderRow($appointment)?->status);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
        $this->assertSame(ClientNotification::SENT, $this->reminderRow($appointment)?->status);
    }

    // H) Reinicio simulado del contenedor: el aviso pendiente sigue en base de datos y sale una sola vez.
    public function test_h_recordatorio_de_cita_persiste_tras_reinicio(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);
        $this->assertSame(ClientNotification::PENDING, $this->reminderRow($appointment)->status);

        $this->app->forgetInstance(ClientNotifier::class);
        $this->app->forgetInstance(TurnQueueService::class);
        $this->app->forgetInstance(\App\Services\AttendanceAutomation::class);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        $this->artisan('barberia:tick')->assertSuccessful();

        $row = $this->reminderRow($appointment);
        $this->assertSame(ClientNotification::SENT, $row->status);
        $this->assertCount(1, $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
    }

    // I) Caída temporal de Evolution: reintenta más de 3 veces mientras el recordatorio siga vigente y luego entrega.
    public function test_i_recordatorio_de_cita_reintenta_cuando_evolution_falla_temporalmente(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);
        $row = $this->reminderRow($appointment);

        $calls = 0;
        $this->evolutionResponse = function ($request) use (&$calls) {
            if (str_contains((string) ($request['text'] ?? ''), 'En 30 minutos te esperamos')) {
                return ++$calls <= 4
                    ? Http::response('error', 500)
                    : Http::response(['key' => ['id' => 'OK']]);
            }

            return Http::response(['key' => ['id' => 'OK']]);
        };

        foreach (['12:30', '12:31', '12:32', '12:33'] as $index => $hour) {
            $this->travelTo(Carbon::parse('2026-11-18 '.$hour.':00'));
            $this->artisan('barberia:tick')->assertSuccessful();
            $row->refresh();
            $this->assertSame(ClientNotification::PENDING, $row->status);
            $this->assertSame($index + 1, $row->attempts);
        }

        $this->travelTo(Carbon::parse('2026-11-18 12:34:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $row->refresh();
        $this->assertSame(ClientNotification::SENT, $row->status);
        $this->assertSame(4, $row->attempts);
        $this->assertSame('12:34', $row->sent_at->format('H:i'));
        $this->assertSame([500, 500, 500, 500, 200], $this->statusesContaining('En 30 minutos te esperamos', '573000000101'));

        $this->travelTo(Carbon::parse('2026-11-18 12:35:00'));
        $this->artisan('barberia:tick')->assertSuccessful();
        $this->assertCount(1, $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
    }

    // J) Prevención de duplicados: múltiples programaciones y ejecuciones del scheduler dejan un solo envío.
    public function test_j_prevencion_de_duplicados_en_recordatorios_de_cita(): void
    {
        $appointment = $this->appointment(Carbon::parse('2026-11-18 13:00:00'));
        $this->notifyAppointment($appointment);
        $notifier = app(ClientNotifier::class);

        $fresh = $appointment->fresh()->load(['barber', 'service']);
        $notifier->scheduleAppointmentReminders($fresh);
        $notifier->scheduleAppointmentReminders($fresh);

        $this->travelTo(Carbon::parse('2026-11-18 12:30:00'));
        for ($i = 0; $i < 5; $i++) {
            $this->artisan('barberia:tick')->assertSuccessful();
        }

        $this->assertSame(1, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->where('channel', 'whatsapp')->count());
        $this->assertSame(1, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->where('channel', 'push')->count());
        $this->assertCount(1, $this->sentTextsContaining('En 30 minutos te esperamos', '573000000101'));
        $this->assertSame(ClientNotification::SENT, $appointment->clientNotifications()->where('type', 'appt_reminder_30')->where('channel', 'whatsapp')->value('status'));
    }
}

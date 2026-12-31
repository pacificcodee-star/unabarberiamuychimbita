<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\ClientNotifier;
use App\Services\TurnService;
use App\Services\WhatsApp\WhatsAppInbox;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sincronización del chat del panel con el WhatsApp real: TODO lo que entra y sale queda
 * registrado (cliente, bot, equipo, notificaciones operativas), con su hora real, sin
 * duplicados, con estados de entrega y también con el bot pausado.
 */
class WhatsAppChatSyncTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-18'; // miércoles

    private const PHONE = '573001234567';

    private User $admin;

    private User $barber;

    private Service $service;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::DAY.' 10:00:00'));
        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.instance' => 'barberia',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.bot_enabled' => true,
            'services.evolution.send_gap_ms' => 0,
        ]);
        Http::fake(['evolution.test/*' => function () {
            return Http::response(['key' => ['id' => 'M'.(++$this->seq), 'remoteJid' => self::PHONE.'@s.whatsapp.net', 'fromMe' => true]]);
        }]);

        $this->admin = User::factory()->create(['role' => 'admin', 'active' => true]);
        $this->barber = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        $this->service = Service::create(['name' => 'Corte', 'price' => 25000, 'duration_minutes' => 30, 'active' => true]);
    }

    private function conversation(bool $botActive = true): WhatsAppConversation
    {
        return WhatsAppConversation::query()->create([
            'phone' => self::PHONE,
            'jid' => self::PHONE.'@s.whatsapp.net',
            'client_name' => 'Ana Gomez',
            'bot_active' => $botActive,
        ]);
    }

    private function upsert(string $text, string $id, ?int $timestamp = null, bool $fromMe = false): void
    {
        $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => [
            'key' => ['remoteJid' => self::PHONE.'@s.whatsapp.net', 'fromMe' => $fromMe, 'id' => $id],
            'pushName' => 'Ana', 'message' => ['conversation' => $text],
            'messageTimestamp' => $timestamp ?? now()->getTimestamp(),
        ]])->assertOk();
    }

    private function outMessages(): \Illuminate\Database\Eloquent\Collection
    {
        return WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUT)->orderBy('id')->get();
    }

    private function appointment(string $time = '11:00', string $status = 'confirmada'): Appointment
    {
        $barber = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $setting = SiteSetting::query()->firstOrNew([]);
        $data = (array) ($setting->data ?? []);
        $data['hours_wed'] = '8:00 a. m. - 8:00 p. m.';
        $setting->data = $data;
        $setting->save();

        return Appointment::reserveSlot([
            'barber_id' => $barber->id,
            'service_id' => $this->service->id,
            'service_price' => $this->service->price,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'appointment_date' => self::DAY,
            'appointment_time' => $time,
            'status' => $status,
        ]);
    }

    public function test_el_llamado_de_turno_queda_en_el_chat_aunque_el_bot_este_pausado(): void
    {
        $this->conversation(botActive: false);

        $this->actingAs($this->admin)->post(route('turns.store'), [
            'barber_id' => $this->barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '300 123 4567',
        ])->assertRedirect();

        $message = $this->outMessages()->first(fn ($m) => str_contains((string) $m->body, '¡Llegó tu turno!'));
        $this->assertNotNull($message, 'El llamado del turno debe quedar en el chat del panel.');
        $this->assertSame('sent', $message->status);
        $this->assertSame('Notificación automática', $message->sender_name);
        $this->assertNotNull($message->evolution_id);
    }

    public function test_la_confirmacion_y_el_recordatorio_de_cita_quedan_en_el_chat(): void
    {
        $this->conversation(botActive: false);
        $cita = $this->appointment('11:00');

        app(ClientNotifier::class)->appointmentBooked($cita);
        app(ClientNotifier::class)->flush();

        $this->travelTo(Carbon::parse(self::DAY.' 10:30:00'));
        app(ClientNotifier::class)->processDue();

        $bodies = $this->outMessages()->pluck('body')->map(fn ($b) => (string) $b)->all();
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('confirmada', $bodies[0]);
        $this->assertStringContainsString('En 30 minutos', $bodies[1]);
        foreach ($this->outMessages() as $message) {
            $this->assertSame('Notificación automática', $message->sender_name);
        }
    }

    public function test_cancelacion_reactivacion_y_reprogramacion_quedan_en_el_chat(): void
    {
        $this->conversation();
        $cita = $this->appointment('11:00');
        $notifier = app(ClientNotifier::class);

        $before = ['status' => $cita->status, 'starts_at' => $cita->startsAt()];
        $cita->update(['status' => 'cancelada']);
        $notifier->appointmentChanged($cita, $before);
        $notifier->flush();

        $before = ['status' => 'cancelada', 'starts_at' => $cita->startsAt()];
        Appointment::reserveSlot([
            'barber_id' => $cita->barber_id,
            'service_id' => $cita->service_id,
            'service_price' => $cita->service_price,
            'client_name' => $cita->client_name,
            'client_phone' => $cita->client_phone,
            'appointment_date' => self::DAY,
            'appointment_time' => '11:00',
            'status' => 'confirmada',
        ], $cita);
        $notifier->appointmentChanged($cita->refresh(), $before);
        $notifier->flush();

        $before = ['status' => 'confirmada', 'starts_at' => $cita->startsAt()];
        Appointment::reserveSlot([
            'barber_id' => $cita->barber_id,
            'service_id' => $cita->service_id,
            'service_price' => $cita->service_price,
            'client_name' => $cita->client_name,
            'client_phone' => $cita->client_phone,
            'appointment_date' => self::DAY,
            'appointment_time' => '12:00',
            'status' => 'confirmada',
        ], $cita);
        $notifier->appointmentChanged($cita->refresh(), $before);
        $notifier->flush();

        $bodies = $this->outMessages()->pluck('body')->map(fn ($b) => (string) $b)->implode("\n---\n");
        $this->assertStringContainsString('cancelada correctamente', $bodies);
        $this->assertStringContainsString('reactivada', $bodies);
        $this->assertStringContainsString('reprogramada', $bodies);
        $this->assertSame(3, $this->outMessages()->count());
    }

    public function test_un_mensaje_del_cliente_con_bot_pausado_se_registra_y_no_dispara_al_bot(): void
    {
        $conversation = $this->conversation(botActive: false);

        $this->upsert('Hola, ¿me pueden atender hoy?', 'IN1');

        $message = WhatsAppMessage::query()->where('evolution_id', 'IN1')->sole();
        $this->assertSame(WhatsAppMessage::DIRECTION_IN, $message->direction);
        $this->assertSame('Hola, ¿me pueden atender hoy?', $message->body);
        $this->assertSame('Ana', $message->sender_name);
        $this->assertSame(1, $conversation->refresh()->unread_count);
        $this->assertSame(0, $this->outMessages()->count(), 'Con el bot pausado no responde, pero el mensaje queda visible.');
    }

    public function test_el_chat_guarda_la_hora_real_de_whatsapp_y_no_la_del_procesamiento(): void
    {
        $this->conversation();
        $sentAt = now()->subMinutes(2);

        $this->upsert('Mensaje escrito hace dos minutos', 'IN2', $sentAt->getTimestamp());

        $message = WhatsAppMessage::query()->where('evolution_id', 'IN2')->sole();
        $this->assertSame($sentAt->format('Y-m-d H:i'), $message->created_at->format('Y-m-d H:i'));
    }

    public function test_un_webhook_repetido_no_duplica_el_mensaje(): void
    {
        $this->conversation();

        $this->upsert('Hola', 'IN3');
        $this->upsert('Hola', 'IN3');

        $this->assertSame(1, WhatsAppMessage::query()->where('evolution_id', 'IN3')->count());
    }

    public function test_los_estados_de_entrega_y_lectura_se_reflejan_en_el_chat(): void
    {
        $this->conversation();
        $this->assertTrue(app(WhatsAppInbox::class)->sendToPhone('3001234567', 'Aviso de prueba'));
        $message = $this->outMessages()->first();
        $this->assertSame('sent', $message->status);

        foreach (['DELIVERY_ACK' => 'delivered', 'READ' => 'read'] as $status => $expected) {
            $this->postJson('/webhook/evolution', ['event' => 'messages.update', 'apikey' => 'hook', 'data' => [
                'keyId' => $message->evolution_id, 'fromMe' => true, 'status' => $status,
            ]])->assertOk();
            $this->assertSame($expected, $message->refresh()->status);
        }
    }

    public function test_el_envio_manual_del_equipo_queda_registrado_con_su_nombre(): void
    {
        $conversation = $this->conversation(botActive: false);

        $this->actingAs($this->admin)->post(route('whatsapp.chat.send', $conversation), [
            'body' => 'Te escribimos del equipo, ya casi te atendemos.',
        ])->assertRedirect();

        $message = $this->outMessages()->sole();
        $this->assertSame('Te escribimos del equipo, ya casi te atendemos.', $message->body);
        $this->assertSame($this->admin->name, $message->sender_name);
    }

    public function test_el_recordatorio_de_fin_de_servicio_queda_en_el_chat(): void
    {
        $this->conversation();
        $cita = $this->appointment('10:30');
        $cita->forceFill(['attendance_status' => 'presente', 'started_at' => now()->subMinutes(20)])->save();

        $this->artisan('app:send-service-reminders')->assertSuccessful();

        $message = $this->outMessages()->first(fn ($m) => str_contains((string) $m->body, 'está por finalizar'));
        $this->assertNotNull($message, 'El recordatorio de fin de servicio debe quedar en el chat.');
        $this->assertSame('Notificación automática', $message->sender_name);
    }

    public function test_los_datos_de_pago_virtual_quedan_en_el_chat(): void
    {
        $this->conversation();
        $setting = SiteSetting::query()->firstOrNew([]);
        $data = (array) ($setting->data ?? []);
        $data['payment_nequi'] = 1;
        $data['account_nequi'] = '300 999 8877';
        $data['hours_wed'] = '8:00 a. m. - 8:00 p. m.';
        $setting->data = $data;
        $setting->save();
        $barber = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);

        $this->post(route('public.booking.appointment'), [
            'barber_id' => $barber->id,
            'service_id' => $this->service->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'payment_method' => 'nequi',
            'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '10:30',
        ])->assertRedirect();

        $message = $this->outMessages()->first(fn ($m) => str_contains((string) $m->body, 'Número/cuenta'));
        $this->assertNotNull($message, 'Los datos de pago enviados al cliente deben quedar en el chat.');
        $this->assertStringContainsString('300 999 8877', (string) $message->body);
    }

    public function test_el_historial_de_evolution_se_recupera_sin_duplicar_y_con_su_hora_real(): void
    {
        $conversation = $this->conversation();
        $yesterday = now()->subDay();
        app(WhatsAppInbox::class)->recordOutgoing($conversation, 'Aviso ya registrado', 'sent', 'H2');

        Http::swap(new Factory);
        Http::fake([
            'evolution.test/chat/findMessages/*' => Http::response(['messages' => ['records' => [
                ['key' => ['id' => 'H1', 'remoteJid' => $conversation->jid, 'fromMe' => false], 'message' => ['conversation' => 'Hola, quería saber precios'], 'messageTimestamp' => (string) $yesterday->getTimestamp(), 'pushName' => 'Ana'],
                ['key' => ['id' => 'H2', 'remoteJid' => $conversation->jid, 'fromMe' => true], 'message' => ['extendedTextMessage' => ['text' => 'Aviso ya registrado']], 'messageTimestamp' => (string) $yesterday->copy()->addMinute()->getTimestamp()],
                ['key' => ['id' => 'H3', 'remoteJid' => $conversation->jid, 'fromMe' => false], 'message' => ['reactionMessage' => ['text' => '👍']], 'messageTimestamp' => (string) $yesterday->getTimestamp()],
            ]]]),
            'evolution.test/*' => Http::response(['key' => ['id' => 'M99']]),
        ]);

        $this->artisan('app:whatsapp-backfill')->assertSuccessful();

        $this->assertSame(2, WhatsAppMessage::query()->count()); // H1 nuevo + H2 existente; la reacción no cuenta
        $recovered = WhatsAppMessage::query()->where('evolution_id', 'H1')->sole();
        $this->assertSame(WhatsAppMessage::DIRECTION_IN, $recovered->direction);
        $this->assertSame('Hola, quería saber precios', $recovered->body);
        $this->assertSame($yesterday->format('Y-m-d H:i'), $recovered->created_at->format('Y-m-d H:i'));
        $this->assertSame(0, $conversation->refresh()->unread_count, 'El historial recuperado no marca no leídos.');

        $this->artisan('app:whatsapp-backfill')->assertSuccessful();
        $this->assertSame(2, WhatsAppMessage::query()->count());
    }

    public function test_un_aviso_a_un_numero_sin_conversacion_crea_el_chat_y_queda_registrado(): void
    {
        $this->assertTrue(app(WhatsAppInbox::class)->sendToPhone('300 123 4567', 'Tu turno se acerca', 'Ana Gomez'));

        $conversation = WhatsAppConversation::query()->where('phone', self::PHONE)->sole();
        $this->assertSame('Ana Gomez', $conversation->client_name);
        $message = $this->outMessages()->sole();
        $this->assertSame('Tu turno se acerca', $message->body);
        $this->assertSame('Notificación automática', $message->sender_name);
    }
}
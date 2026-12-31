<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\AvailabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Aprovechamiento de huecos entre citas: aunque la agenda esté casi llena, todo espacio
 * libre compatible con la duración del servicio se ofrece y se puede reservar, en la web
 * y en el bot, con la misma regla central (AvailabilityService). Lo que no cabe, no se ofrece
 * y tampoco se confirma aunque el cliente lo insista.
 */
class GapFillingAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-18'; // miércoles

    private User $barber;

    private Service $service30;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::DAY.' 08:00:00'));
        $this->setHours('8:00 a. m. - 6:00 p. m.');
        $this->barber = User::factory()->create(['name' => 'Miguel Preciado', 'role' => 'barbero', 'active' => true, 'attention_mode' => 'citas']);
        $this->service30 = $this->service(30);
        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.instance' => 'barberia',
            'services.evolution.bot_enabled' => true,
        ]);
        Http::fake(['evolution.test/*' => Http::response(['created' => true])]);
    }

    private function setHours(string $hours): void
    {
        $day = strtolower(Carbon::parse(self::DAY)->format('D'));
        $setting = SiteSetting::query()->firstOrNew([]);
        $data = (array) ($setting->data ?? []);
        $data['hours_'.$day] = $hours;
        $setting->data = $data;
        $setting->save();
    }

    private function service(int $minutes): Service
    {
        return Service::create(['name' => 'Corte '.$minutes, 'price' => 20000, 'duration_minutes' => $minutes, 'active' => true]);
    }

    private function book(string $time, ?Service $service = null): Appointment
    {
        $service ??= $this->service30;

        return Appointment::reserveSlot([
            'barber_id' => $this->barber->id,
            'service_id' => $service->id,
            'service_price' => $service->price,
            'client_name' => 'Cliente '.$time,
            'client_phone' => '3001234567',
            'appointment_date' => self::DAY,
            'appointment_time' => $time,
            'status' => 'confirmada',
        ]);
    }

    /** Agenda casi llena: solo queda el hueco de 2:00 a 2:30 p. m. */
    private function fillAgenda(): void
    {
        foreach (['08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:00', '13:30'] as $time) {
            $this->book($time);
        }
        foreach (['14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30'] as $time) {
            $this->book($time);
        }
    }

    private function starts(?Service $service = null): array
    {
        return array_column(app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $service ?? $this->service30), 'start');
    }

    private function escribir(string $text): string
    {
        $before = count(Http::recorded());
        $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => [
            'key' => ['remoteJid' => '573001234567@s.whatsapp.net', 'fromMe' => false, 'id' => 'T'.(++$this->n)],
            'pushName' => 'Ana', 'message' => ['conversation' => $text], 'messageTimestamp' => now()->getTimestamp(),
        ]])->assertOk();

        return (string) (Http::recorded()->slice($before)->last()[0]['text'] ?? '');
    }

    public function test_la_web_ofrece_el_hueco_a_servicios_que_caben_y_lo_niega_al_que_se_pasa(): void
    {
        $this->fillAgenda();

        foreach ([15, 20, 25, 30] as $minutes) {
            $service = $this->service($minutes);
            $payload = $this->getJson(route('public.booking.slots', [
                'barber_id' => $this->barber->id, 'service_id' => $service->id, 'date' => self::DAY,
            ]))->assertOk()->json();

            $this->assertContains('14:00', $payload['times'], "El servicio de {$minutes} min debe caber en el hueco de 30.");
            $this->assertArrayNotHasKey('next', $payload, 'Con hueco compatible no se anuncia agenda llena.');
            $slot = collect($payload['slots'])->firstWhere('start', '14:00');
            $this->assertSame(Carbon::parse('14:00')->addMinutes($minutes)->format('H:i'), $slot['end']);
        }

        $service35 = $this->service(35);
        $payload = $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->barber->id, 'service_id' => $service35->id, 'date' => self::DAY,
        ]))->assertOk()->json();
        $this->assertSame([], $payload['times']);
        $this->assertArrayHasKey('next', $payload);
    }

    public function test_el_bot_agenda_en_el_hueco_con_la_duracion_real_del_servicio(): void
    {
        $this->fillAgenda();
        $service20 = $this->service(20);
        $this->service(35);

        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('1'); // Corte 20
        $fechas = $this->escribir('1'); // Miguel Preciado → lista de fechas
        $this->assertStringContainsString('Selecciona la fecha', $fechas);
        $this->assertStringContainsString('Hoy', $fechas);
        $horas = $this->escribir('1'); // hoy: el hueco de 2:00 le cabe
        $this->assertStringContainsString('2:00 p. m.', $horas);
        $this->assertStringNotContainsString('No encontré fechas', $horas);
        $this->escribir('1'); // 2:00 p. m.
        $reply = $this->escribir('sí');

        $this->assertStringContainsString('confirmada', $reply);
        $cita = Appointment::where('client_name', 'Ana Gomez')->sole();
        $this->assertSame(self::DAY, $cita->appointment_date->toDateString());
        $this->assertSame('14:00', $cita->startsAt()->format('H:i'));
        $this->assertSame($service20->id, $cita->service_id);
    }

    public function test_el_bot_no_ofrece_el_hueco_a_un_servicio_que_no_cabe(): void
    {
        $this->fillAgenda();
        $this->service(20);
        $service35 = $this->service(35);

        $this->assertSame([], app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $service35));

        $this->escribir('hola');
        $this->escribir('1');
        $this->escribir('Ana Gomez');
        $this->escribir('3'); // Corte 35
        $fechas = $this->escribir('1'); // Miguel Preciado → hoy no aparece: el hueco no le cabe
        $this->assertStringContainsString('Selecciona la fecha', $fechas);
        $this->assertStringNotContainsString('Hoy', $fechas);
        $this->escribir('1'); // primera fecha disponible (mañana)
        $this->escribir('1'); // primer horario
        $this->escribir('sí');

        $cita = Appointment::where('client_name', 'Ana Gomez')->sole();
        $this->assertNotSame(self::DAY, $cita->appointment_date->toDateString());
        $this->assertDatabaseMissing('appointments', ['appointment_date' => self::DAY, 'appointment_time' => '14:00:00']);
    }

    public function test_la_web_revalida_en_confirmacion_y_rechaza_la_hora_que_ya_no_cabe(): void
    {
        $this->fillAgenda();
        $service15 = $this->service(15);

        $payload = $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->barber->id, 'service_id' => $service15->id, 'date' => self::DAY,
        ]))->assertOk()->json();
        $this->assertContains('14:00', $payload['times']);

        // Otro canal toma el hueco primero: la lista del cliente quedó vieja.
        $this->book('14:00', $this->service(20));

        $this->postJson(route('public.booking.appointment'), [
            'barber_id' => $this->barber->id,
            'service_id' => $service15->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'payment_method' => 'efectivo',
            'appointment_date' => self::DAY,
            'appointment_time' => '14:00',
        ])->assertStatus(422)->assertJsonValidationErrors(['appointment_time']);

        $this->assertDatabaseMissing('appointments', ['client_name' => 'Ana Gomez']);
    }

    public function test_un_servicio_mas_largo_que_el_hueco_no_se_confirma_ni_forzando_la_hora(): void
    {
        $this->fillAgenda();
        $service35 = $this->service(35);

        $this->postJson(route('public.booking.appointment'), [
            'barber_id' => $this->barber->id,
            'service_id' => $service35->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'payment_method' => 'efectivo',
            'appointment_date' => self::DAY,
            'appointment_time' => '14:00',
        ])->assertStatus(422)->assertJsonValidationErrors(['appointment_time']);

        $this->assertSame(19, Appointment::count());
    }

    public function test_el_hueco_se_recalcula_al_reservar_cancelar_y_reprogramar(): void
    {
        $this->fillAgenda();
        $service20 = $this->service(20);
        $service10 = $this->service(10);

        $cita = $this->book('14:00', $service20);
        $this->assertSame([], $this->starts($service20));
        $this->assertContains('14:20', $this->starts($service10)); // sobran 10 min del hueco

        $cita->update(['status' => 'cancelada']);
        $this->assertContains('14:00', $this->starts($this->service30)); // el hueco completo revive

        $cita = $this->book('14:00', $service20);
        Appointment::reserveSlot([
            'barber_id' => $this->barber->id,
            'service_id' => $service20->id,
            'service_price' => $service20->price,
            'client_name' => $cita->client_name,
            'client_phone' => $cita->client_phone,
            'appointment_date' => self::DAY,
            'appointment_time' => '14:10',
            'status' => 'confirmada',
        ], $cita);

        $this->assertContains('14:00', $this->starts($service10)); // queda 14:00–14:10
        $this->assertSame([], $this->starts($service20));
    }

    public function test_un_bloqueo_parte_el_hueco_y_solo_cabe_lo_que_queda_a_cada_lado(): void
    {
        $this->fillAgenda();
        $this->barber->unavailabilities()->create(['date' => self::DAY, 'start_time' => '14:10', 'end_time' => '14:20']);
        $service10 = $this->service(10);
        $service15 = $this->service(15);

        $this->assertSame([], $this->starts($service15));
        $slots10 = $this->starts($service10);
        $this->assertContains('14:00', $slots10);
        $this->assertContains('14:20', $slots10);
        $this->assertNotContains('14:10', $slots10);
    }
}
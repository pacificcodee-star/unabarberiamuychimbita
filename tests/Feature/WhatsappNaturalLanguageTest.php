<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Turn;
use App\Models\User;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Clientes que escriben como en WhatsApp real: corto, sin tildes, con errores,
 * sin números y pidiendo "lo más pronto" o "lo más desocupado".
 */
class WhatsappNaturalLanguageTest extends TestCase
{
    use RefreshDatabase;

    private Service $corte;

    private Service $combo;

    private User $andres;

    private User $beto;

    private User $carlos;

    private User $diego;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-18 10:00:00')); // miércoles, en horario
        config([
            'services.whatsapp.driver' => 'evolution',
            'services.evolution.url' => 'https://evolution.test',
            'services.evolution.apikey' => 'global-key',
            'services.evolution.webhook_secret' => 'hook',
            'services.evolution.instance' => 'barberia',
            'services.evolution.bot_enabled' => true,
            'services.evolution.reply_delay_seconds' => 0,
            'services.evolution.send_gap_ms' => 0,
        ]);
        Http::fake(['evolution.test/*' => Http::response(['created' => true])]);

        $this->corte = Service::create(['name' => 'Corte', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
        $this->combo = Service::create(['name' => 'Corte + Barba', 'price' => 30000, 'duration_minutes' => 45, 'active' => true]);
        Service::create(['name' => 'Barba', 'price' => 12000, 'duration_minutes' => 20, 'active' => true]);

        $this->andres = User::factory()->create(['name' => 'Andres Cita', 'role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $this->beto = User::factory()->create(['name' => 'Beto Cita', 'role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $this->carlos = User::factory()->create(['name' => 'Carlos Turno', 'role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        $this->diego = User::factory()->create(['name' => 'Diego Turno', 'role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
    }

    private function escribir(string $text, string $jid = '573001234567@s.whatsapp.net'): string
    {
        $before = count(Http::recorded());
        $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => [
            'key' => ['remoteJid' => $jid, 'fromMe' => false, 'id' => 'NL'.(++$this->n)],
            'pushName' => 'Ana', 'message' => ['conversation' => $text], 'messageTimestamp' => now()->getTimestamp(),
        ]])->assertOk();

        return (string) (Http::recorded()->slice($before)->last()[0]['text'] ?? '');
    }

    /** @return array{0: string, 1: string}|null */
    private function primerHorarioLibre(User $barber, Service $service): ?array
    {
        for ($i = 0; $i < 14; $i++) {
            $date = now()->addDays($i)->toDateString();
            $slots = Appointment::availableTimes($barber, $date, service: $service->id);
            if ($slots !== []) {
                return [$date, (string) $slots[0]];
            }
        }

        return null;
    }

    private function ocuparPrimerHorario(User $barber, Service $service): array
    {
        [$date, $time] = $this->primerHorarioLibre($barber, $service);
        Appointment::create([
            'barber_id' => $barber->id,
            'service_id' => $service->id,
            'client_name' => 'Cliente Ocupado',
            'client_phone' => '3000000000',
            'appointment_date' => $date,
            'appointment_time' => $time,
            'status' => 'confirmada',
        ]);

        return [$date, $time];
    }

    public function test_agendar_cita_mas_reciente_elige_al_barbero_con_la_hora_mas_proxima(): void
    {
        $this->ocuparPrimerHorario($this->andres, $this->corte);
        $libreBeto = $this->primerHorarioLibre($this->beto, $this->corte);
        $this->assertNotNull($libreBeto);

        $this->assertStringContainsString('nombre y apellido', $this->escribir('agendar cita mas reciente'));
        $this->assertStringContainsString('*Corte*', $this->escribir('Ana Gomez'));

        $confirmacion = $this->escribir('corte');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Beto Cita*', $confirmacion);
        $this->assertStringContainsString('Elegí la opción más próxima disponible.', $confirmacion);

        $this->escribir('1️⃣');

        $cita = Appointment::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame($this->beto->id, (int) $cita->barber_id);
        $this->assertSame($this->corte->id, (int) $cita->service_id);
        $this->assertSame($libreBeto[0], $cita->appointment_date->toDateString());
        $this->assertStringStartsWith($libreBeto[1], (string) $cita->appointment_time);
    }

    public function test_turno_mas_rapido_elige_al_barbero_con_la_fila_mas_corta(): void
    {
        app(TurnService::class)->createFor($this->carlos, [
            'service_id' => $this->corte->id,
            'client_name' => 'Primero en la fila',
            'client_phone' => '3009990000',
        ], notify: false, advanceQueue: false);

        $this->assertStringContainsString('nombre y apellido', $this->escribir('turno más rapido'));
        $this->escribir('Ana Gomez');

        $confirmacion = $this->escribir('corte');
        $this->assertStringContainsString('Revisa tu solicitud de turno', $confirmacion);
        $this->assertStringContainsString('*Diego Turno*', $confirmacion);
        $this->assertStringNotContainsString('*Carlos Turno*', $confirmacion);

        $this->escribir('1️⃣');

        $turno = Turn::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame($this->diego->id, (int) $turno->barber_id);
        $this->assertContains($turno->status, ['esperando', 'llamado']);
        $this->assertSame(2, Turn::count());
    }

    public function test_texto_corto_con_errores_elige_servicio_barbero_fecha_y_hora_sin_numeros(): void
    {
        [$fecha, $hora] = $this->primerHorarioLibre($this->andres, $this->corte);
        $this->assertNotNull($fecha);

        $this->assertStringContainsString('nombre y apellido', $this->escribir('ola kiero un korte cn andres'));

        $fechas = $this->escribir('Ana Gomez');
        $this->assertStringContainsString('Selecciona la fecha', $fechas);

        $confirmacion = $this->escribir('mañana a las 3');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Andres Cita*', $confirmacion);
        $this->assertStringContainsString('*Corte*', $confirmacion);
        $this->assertStringContainsString('3:00 p. m.', $confirmacion);

        $this->escribir('1️⃣');

        $cita = Appointment::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame($this->andres->id, (int) $cita->barber_id);
        $this->assertSame($this->corte->id, (int) $cita->service_id);
        $this->assertSame(now()->addDay()->toDateString(), $cita->appointment_date->toDateString());
        $this->assertStringStartsWith('15:00', (string) $cita->appointment_time);
        $this->assertNotSame($fecha, $cita->appointment_date->toDateString());
        $this->assertNotSame('', $hora);
    }

    public function test_nombra_servicio_compuesto_y_pide_lo_antes_posible(): void
    {
        $this->escribir('kiero korte y barba lo antes posible');

        $confirmacion = $this->escribir('Ana Gomez');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Corte + Barba*', $confirmacion);
        $this->assertStringContainsString('Elegí la opción más próxima disponible.', $confirmacion);
        $this->assertStringNotContainsString('*Barba*', str_replace('*Corte + Barba*', '', $confirmacion));
    }

    public function test_en_la_confirmacion_entiende_mejor_no_y_no_agenda(): void
    {
        $this->escribir('agendar cita lo mas rapido');
        $this->escribir('Luis Perez');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $this->escribir('corte'));

        $respuesta = $this->escribir('mejor no');

        $this->assertStringContainsString('no se agendó ninguna reserva', $respuesta);
        $this->assertSame(0, Appointment::withoutGlobalScopes()->count());
    }

    public function test_agendar_mi_cita_sigue_iniciando_una_reserva_nueva(): void
    {
        $this->assertStringContainsString('nombre y apellido', $this->escribir('quiero agendar mi cita'));
    }

    public function test_pide_la_disponibilidad_mas_desocupada_de_un_barbero(): void
    {
        $libre = $this->primerHorarioLibre($this->andres, $this->corte);
        $this->assertNotNull($libre);

        $this->escribir('cita con andres en el tiempo mas desocupado que tenga');
        $this->escribir('Ana Gomez');

        $confirmacion = $this->escribir('corte');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Andres Cita*', $confirmacion);
        $this->assertStringContainsString('Elegí la opción más próxima disponible.', $confirmacion);

        $this->escribir('1️⃣');
        $cita = Appointment::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame($this->andres->id, (int) $cita->barber_id);
        $this->assertSame($libre[0], $cita->appointment_date->toDateString());
        $this->assertStringStartsWith($libre[1], (string) $cita->appointment_time);
    }

    public function test_manana_en_la_tarde_es_el_dia_siguiente_y_toma_un_horario_de_la_tarde(): void
    {
        $this->escribir('ola kiero un korte cn andres');
        $this->escribir('Ana Gomez');

        $confirmacion = $this->escribir('mañana en la tarde');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Andres Cita*', $confirmacion);

        $this->escribir('1️⃣');
        $cita = Appointment::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame(now()->addDay()->toDateString(), $cita->appointment_date->toDateString());
        $this->assertGreaterThanOrEqual(12, (int) substr((string) $cita->appointment_time, 0, 2));
    }

    public function test_en_la_manana_es_hoy_y_toma_un_horario_de_la_manana(): void
    {
        $this->escribir('ola kiero un korte cn andres');
        $this->escribir('Ana Gomez');

        $confirmacion = $this->escribir('en la mañana');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('*Andres Cita*', $confirmacion);

        $this->escribir('1️⃣');
        $cita = Appointment::where('client_name', 'Ana Gomez')->firstOrFail();
        $this->assertSame(now()->toDateString(), $cita->appointment_date->toDateString());
        $this->assertLessThan(12, (int) substr((string) $cita->appointment_time, 0, 2));
    }

    private function prepararAgenda(): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 11:51:00'));
        SiteSetting::create(['data' => ['hours_thu' => '15:00 - 17:30', 'hours_fri' => '08:00 - 14:30']]);
        $this->andres->update(['name' => 'Jeider Prueba']);
        config(['services.ai.provider' => 'groq', 'services.ai.base_url' => 'https://ai.test', 'services.ai.api_key' => 'test']);
        Http::fake(['ai.test/*' => Http::response(['choices' => [['message' => [
            'content' => 'Tu cita está confirmada para el jueves a las 4:00 p.m.',
        ]]]])]);
    }

    private function ocupar(string $hora, string $estado): Appointment
    {
        return Appointment::reserveSlot([
            'client_name' => 'Otro cliente', 'appointment_date' => '2026-12-31', 'appointment_time' => $hora,
            'barber_id' => $this->andres->id, 'service_id' => $this->corte->id, 'status' => $estado,
        ]);
    }

    public function test_numero_y_barbero_en_un_mensaje_con_agenda_llena_y_cambio_de_ano(): void
    {
        $this->prepararAgenda();
        for ($i = 1; $i <= 7; $i++) {
            Service::create(['name' => 'Extra '.$i, 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
        }
        Service::create(['name' => 'Servicio infantil', 'price' => 20000, 'duration_minutes' => 30, 'active' => true]);
        foreach (['15:00', '15:30', '16:00', '16:30', '17:00'] as $hora) {
            $this->ocupar($hora, 'pendiente');
        }
        $this->escribir('Hola');
        $this->escribir('1');
        $this->assertStringContainsString('1️⃣1️⃣ *Servicio infantil*', $this->escribir('Ana Gomez'));
        $this->assertStringContainsString('Selecciona la fecha', $this->escribir('11 con Jaider'));
        $reply = $this->escribir('Para mañana');
        $this->assertStringContainsString('no tiene horarios disponibles', $reply);
        $this->assertStringContainsString('1 de enero', $reply);
        foreach ([$reply, $this->escribir('A las 4'), $this->escribir('Ok'), $this->escribir('Sí')] as $message) {
            $this->assertStringNotContainsString('4:00', $message);
            $this->assertStringNotContainsString('confirmada', $message);
        }
        $this->assertDatabaseCount('appointments', 5);
        $this->assertStringContainsString('8:00 a. m.', $this->escribir('El 1 de enero'));
        $this->assertStringContainsString('Revisa los detalles', $this->escribir('A las 9 am'));
        $this->escribir('sí');
        $this->assertDatabaseHas('appointments', ['client_name' => 'Ana Gomez', 'barber_id' => $this->andres->id, 'status' => 'confirmada']);
        $this->assertSame('2027-01-01 09:00', Appointment::where('client_name', 'Ana Gomez')->sole()->startsAt()->format('Y-m-d H:i'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));
    }

    public function test_la_hora_exacta_se_revalida_con_la_web_y_no_se_cambia_por_otra(): void
    {
        $this->prepararAgenda();
        $this->escribir('cita con Jeider');
        $this->escribir('Ana Gomez');
        $this->escribir('corte');
        $this->assertStringContainsString('4:00 p. m.', $this->escribir('Para mañana'));
        $this->post(route('public.booking.appointment'), [
            'barber_id' => $this->andres->id, 'service_id' => $this->corte->id, 'client_name' => 'Otro cliente',
            'client_phone' => '300 000 0001', 'payment_method' => 'efectivo',
            'appointment_date' => '2026-12-31', 'appointment_time' => '16:00',
        ])->assertSessionHasNoErrors()->assertRedirect(route('my-services.index'));
        $otra = Appointment::where('status', 'pendiente')->sole();
        $web = $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->andres->id, 'service_id' => $this->corte->id, 'date' => '2026-12-31',
        ]))->assertOk()->json('times');
        foreach (['A las 4', '¿Disponible a las 4 pm?', 'Para mañana a las cuatro de la tarde'] as $text) {
            $reply = $this->escribir($text);
            $this->assertStringContainsString('horarios disponibles', $reply);
            $this->assertStringNotContainsString('4:00 p. m. –', $reply);
            $this->assertNotContains('16:00', Cache::get('wa.bot.flow.573001234567')['data']['slots']);
            $this->assertSame($web, Cache::get('wa.bot.flow.573001234567')['data']['slots']);
        }
        $otra->update(['status' => 'cancelada']);
        $confirmacion = $this->escribir('A las 4');
        $this->assertStringContainsString('Revisa los detalles de tu reserva', $confirmacion);
        $this->assertStringContainsString('4:00 p. m.', $confirmacion);
        $this->ocupar('16:00', 'confirmada');
        $this->assertStringContainsString('ya no se encuentra disponible', $this->escribir('Sí'));
        $this->assertDatabaseMissing('appointments', ['client_name' => 'Ana Gomez']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));
    }

    public function test_un_servicio_no_ofrecido_y_una_respuesta_ambigua_no_delegan_la_agenda(): void
    {
        $this->prepararAgenda();
        $this->andres->offeredServices()->sync([$this->combo->id]);
        $this->beto->update(['active' => false]);
        $this->escribir('agendar cita');
        $menu = $this->escribir('Ana Gomez');
        $this->assertStringContainsString('1️⃣ *Corte + Barba*', $menu);
        $this->assertStringNotContainsString('1️⃣ *Corte*', $menu);
        $this->assertStringNotContainsString('3️⃣ *Barba*', $menu);
        $this->assertStringContainsString('No hemos podido identificar', $this->escribir('2 con Jaider'));
        foreach (['Para mañana', 'A las 4', 'Ok', 'Sí', 'me quedo con esa'] as $text) {
            $reply = $this->escribir($text);
            $this->assertStringNotContainsString('confirmada', $reply);
            $this->assertStringNotContainsString('4:00', $reply);
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_un_mensaje_general_ajeno_al_menu_no_llama_ia_y_responde_el_menu(): void
    {
        $this->prepararAgenda();
        $reply = $this->escribir('¿Qué me recomiendas para el cabello graso?');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ai.test'));
        $this->assertStringContainsString('1️⃣', $reply);
        $this->assertStringNotContainsString('confirmada', $reply);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_una_confirmacion_vencida_no_se_guarda_aunque_nadie_haya_tomado_la_hora(): void
    {
        $this->prepararAgenda();
        $this->escribir('cita con Jeider');
        $this->escribir('Ana Gomez');
        $this->escribir('Corte');
        $this->assertStringContainsString('4:00 p. m.', $this->escribir('hoy a las 4 pm'));
        $this->travelTo(Carbon::parse('2026-12-30 16:02:00'));
        $this->assertStringContainsString('ya no se encuentra disponible', $this->escribir('sí'));
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_el_boton_de_reintentar_no_repite_una_confirmacion_ocupada(): void
    {
        $this->prepararAgenda();
        $this->escribir('cita con Jeider');
        $this->escribir('Ana Gomez');
        $this->escribir('Corte');
        $this->assertStringContainsString('4:00 p. m.', $this->escribir('mañana a las 4 pm'));
        $this->escribir('999');
        $this->ocupar('16:00', 'pendiente');
        $reply = $this->escribir('1');
        $this->assertStringContainsString('ya no se encuentra disponible', $reply);
        $this->assertStringNotContainsString('4:00', $reply);
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_dos_chats_confirman_la_misma_hora_y_solo_uno_recibe_la_reserva(): void
    {
        $this->prepararAgenda();
        $second = '573001234568@s.whatsapp.net';
        foreach (['573001234567@s.whatsapp.net', $second] as $jid) {
            $this->escribir('cita con Jeider', $jid);
            $this->escribir('Ana Gomez', $jid);
            $this->escribir('Corte', $jid);
            $this->assertStringContainsString('4:00 p. m.', $this->escribir('31 de diciembre a las 4 pm', $jid));
        }
        $this->escribir('Sí');
        $this->assertStringContainsString('ya no se encuentra disponible', $this->escribir('Sí', $second));
        $this->assertSame('2026-12-31 16:00', Appointment::sole()->startsAt()->format('Y-m-d H:i'));
        $this->assertSame('confirmada', Appointment::sole()->status);
        $this->assertNotContains('16:00', $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->andres->id, 'service_id' => $this->corte->id, 'date' => '2026-12-31',
        ]))->assertOk()->json('times'));
    }

    public function test_el_bot_y_la_web_aprovechan_una_media_hora_exacta_solo_si_cabe_el_servicio(): void
    {
        $this->prepararAgenda();
        $this->ocupar('15:00', 'pendiente');
        $this->ocupar('16:00', 'confirmada');
        $this->ocupar('16:30', 'confirmada');
        $this->ocupar('17:00', 'pendiente');

        $web = fn (Service $service) => $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->andres->id, 'service_id' => $service->id, 'date' => '2026-12-31',
        ]))->assertOk()->json('times');
        $this->assertSame([], $web($this->combo));
        $this->assertSame(['15:30'], $web($this->corte));

        $this->escribir('cita con Jeider');
        $this->escribir('Ana Gomez');
        $this->escribir('corte');
        $this->assertStringContainsString('3:30 p. m.', $this->escribir('Para mañana'));
        $this->assertSame(['15:30'], Cache::get('wa.bot.flow.573001234567')['data']['slots']);
        $this->assertStringContainsString('Revisa los detalles', $this->escribir('3:30 pm'));
        $this->escribir('sí');
        $this->assertDatabaseHas('appointments', ['client_name' => 'Ana Gomez', 'status' => 'confirmada']);
        $this->assertSame([], $web($this->corte));
    }

    public function test_el_turno_mas_rapido_considera_pausas_y_revalida_al_confirmar(): void
    {
        $this->carlos->unavailabilities()->create(['weekday' => 3, 'start_time' => '10:25', 'end_time' => '12:00']);
        app(TurnService::class)->createFor($this->diego, [
            'service_id' => $this->corte->id, 'client_name' => 'Primero',
        ], notify: false, advanceQueue: false);

        $this->escribir('turno más rápido');
        $this->escribir('Ana Gomez');
        $this->assertStringContainsString('*Diego Turno*', $this->escribir('corte'));
        $this->diego->unavailabilities()->create(['date' => today()]);
        $this->escribir('sí');
        $this->assertDatabaseCount('turns', 1);
    }

    public function test_la_consulta_general_separa_duraciones_y_nunca_anuncia_fila_libre_durante_un_bloqueo(): void
    {
        $this->beto->update(['active' => false]);
        $this->diego->update(['active' => false]);
        $this->andres->offeredServices()->sync([$this->corte->id, $this->combo->id]);
        $this->andres->unavailabilities()->create(['date' => today(), 'start_time' => '10:30', 'end_time' => '23:59']);
        $this->carlos->unavailabilities()->create(['date' => today()]);
        $this->escribir('barberos');
        $text = $this->escribir('2');
        $this->assertStringContainsString('Corte (30 min) — Hoy', $text);
        $this->assertStringContainsString('10:00 a. m. – 10:30 a. m.', $text);
        $this->assertStringContainsString('Corte + Barba (45 min) — Mañana', $text);
        $this->assertStringContainsString('sin turno disponible ahora', $text);
        $this->assertStringNotContainsString('fila libre', $text);
    }
}

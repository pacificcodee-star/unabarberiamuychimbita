<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\TurnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}

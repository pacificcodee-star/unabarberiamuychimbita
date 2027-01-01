<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\PriceAdjustment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Turn;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\Pricing\PriceEngine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gestión de precios: incrementos y descuentos temporales sobre el precio base, con
 * vigencia programada, reversión automática, conflictos, auditoría, coherencia entre
 * web / panel / bot / base de datos y protección de las reservas ya confirmadas.
 */
class PriceAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-18'; // miércoles

    private const PHONE = '573001234567';

    private User $admin;

    private User $barberCitas;

    private User $barberLlegada;

    private Service $corte;

    private Service $barba;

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
        $this->barberCitas = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'citas', 'active' => true]);
        $this->barberLlegada = User::factory()->create(['role' => 'barbero', 'attention_mode' => 'llegada', 'active' => true]);
        $this->corte = Service::create(['name' => 'Corte', 'price' => 25000, 'duration_minutes' => 30, 'active' => true]);
        $this->barba = Service::create(['name' => 'Barba', 'price' => 15000, 'duration_minutes' => 20, 'active' => true]);

        $setting = SiteSetting::query()->firstOrNew([]);
        $data = (array) ($setting->data ?? []);
        $data['hours_wed'] = '8:00 a. m. - 8:00 p. m.';
        $data['hours_thu'] = '8:00 a. m. - 8:00 p. m.';
        $setting->data = $data;
        $setting->save();
    }

    private function adjustment(array $overrides = []): PriceAdjustment
    {
        $adjustment = PriceAdjustment::create(array_merge([
            'name' => 'Promo Aniversario',
            'type' => 'descuento',
            'percentage' => 10,
            'reason' => 'Aniversario de la barbería',
            'scope' => 'todos',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
            'announcement_title' => '¡Semana de aniversario!',
            'announce_web' => true,
            'announce_whatsapp' => true,
            'active' => true,
            'created_by' => $this->admin->id,
        ], $overrides));

        if (($overrides['scope'] ?? 'todos') === 'seleccionados') {
            $adjustment->services()->sync($overrides['service_ids'] ?? [$this->corte->id]);
        }

        return $adjustment;
    }

    private function engine(): PriceEngine
    {
        return app(PriceEngine::class);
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

    private function upsert(string $text, string $id): void
    {
        $this->postJson('/webhook/evolution', ['event' => 'messages.upsert', 'apikey' => 'hook', 'data' => [
            'key' => ['remoteJid' => self::PHONE.'@s.whatsapp.net', 'fromMe' => false, 'id' => $id],
            'pushName' => 'Ana', 'message' => ['conversation' => $text],
            'messageTimestamp' => now()->getTimestamp(),
        ]])->assertOk();
    }

    private function outBodies(): array
    {
        return WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUT)
            ->orderBy('id')->pluck('body')->map(fn ($b) => (string) $b)->all();
    }

    private function citaPayload(array $extra = []): array
    {
        return array_merge([
            'barber_id' => $this->barberCitas->id,
            'service_id' => $this->corte->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'payment_method' => 'efectivo',
            'appointment_date' => self::DAY,
            'appointment_time' => '11:00',
        ], $extra);
    }

    private function turnoPayload(array $extra = []): array
    {
        return array_merge([
            'barber_id' => $this->barberLlegada->id,
            'service_id' => $this->corte->id,
            'client_name' => 'Ana Gomez',
            'client_phone' => '3001234567',
            'payment_method' => 'efectivo',
        ], $extra);
    }

    private function storePayload(array $extra = []): array
    {
        return array_merge([
            'name' => 'Promo Aniversario',
            'type' => 'descuento',
            'percentage' => 10,
            'scope' => 'todos',
            'starts_at' => now()->subHour()->format('Y-m-d\TH:i'),
            'ends_at' => now()->addDay()->format('Y-m-d\TH:i'),
            'announce_web' => '1',
            'announce_whatsapp' => '1',
            'active' => '1',
        ], $extra);
    }

    public function test_incrementos_del_10_20_y_30_por_ciento_se_calculan_sobre_el_precio_base(): void
    {
        foreach ([10 => 27500.0, 20 => 30000.0, 30 => 32500.0] as $percent => $expected) {
            PriceAdjustment::query()->delete();
            $this->adjustment(['type' => 'incremento', 'percentage' => $percent]);

            $pricing = $this->engine()->priceFor($this->corte);
            $this->assertSame($expected, $pricing['final'], "Incremento del {$percent} %");
            $this->assertSame(25000.0, $pricing['base']);
            $this->assertSame(25000.0, (float) $this->corte->fresh()->price, 'El precio base en la base de datos queda intacto.');
        }
    }

    public function test_el_descuento_se_aplica_sobre_el_base_y_no_se_acumula(): void
    {
        $this->adjustment(['percentage' => 10]);

        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final']);

        // Decorar dos veces (dos listas distintas en la misma petición) no acumula el descuento.
        $services = Service::query()->get();
        $this->engine()->decorate($services);
        $this->engine()->decorate($services);
        $this->assertSame(22500.0, (float) $services->firstWhere('name', 'Corte')->price);
        $this->assertSame(25000.0, (float) $this->corte->fresh()->price);
    }

    public function test_un_ajuste_selectivo_solo_afecta_los_servicios_elegidos(): void
    {
        $this->adjustment(['scope' => 'seleccionados', 'service_ids' => [$this->corte->id]]);

        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final']);
        $this->assertSame(15000.0, $this->engine()->priceFor($this->barba)['final']);
    }

    public function test_un_ajuste_programado_se_activa_solo_durante_su_vigencia(): void
    {
        $this->adjustment([
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(4),
        ]);

        $this->assertSame(25000.0, $this->engine()->priceFor($this->corte)['final'], 'Antes del inicio no se aplica.');

        $this->travelTo(now()->addHours(3));
        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final'], 'Dentro de la vigencia se aplica solo.');
    }

    public function test_el_precio_regresa_solo_al_vencer_la_vigencia(): void
    {
        $adjustment = $this->adjustment(['ends_at' => now()->addHour()]);
        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final']);

        $this->travelTo(now()->addHours(2));

        $this->assertSame(25000.0, $this->engine()->priceFor($this->corte)['final'], 'Al vencer, el precio vuelve sin intervención del admin.');
        $this->assertTrue((bool) $adjustment->fresh()->active, 'El ajuste no se desactiva ni se borra: solo vence.');
    }

    public function test_la_desactivacion_manual_regresa_los_precios_y_queda_auditada(): void
    {
        $adjustment = $this->adjustment();

        $this->actingAs($this->admin)->patch(route('prices.toggle', $adjustment))->assertRedirect();

        $this->assertFalse((bool) $adjustment->fresh()->active);
        $this->assertSame(25000.0, $this->engine()->priceFor($this->corte)['final']);
        $log = $adjustment->logs()->first();
        $this->assertSame('desactivar', $log->action);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    public function test_la_finalizacion_anticipada_cierra_la_vigencia_de_inmediato(): void
    {
        $adjustment = $this->adjustment();

        $this->actingAs($this->admin)->post(route('prices.end', $adjustment))->assertRedirect();

        $this->assertSame(25000.0, $this->engine()->priceFor($this->corte)['final']);
        $this->assertTrue($adjustment->fresh()->ends_at->lte(now()));
        $this->assertSame('finalizar', $adjustment->logs()->first()->action);
    }

    public function test_duplicar_crea_un_borrador_desactivado_con_los_mismos_servicios(): void
    {
        $adjustment = $this->adjustment(['scope' => 'seleccionados', 'service_ids' => [$this->corte->id]]);

        $this->actingAs($this->admin)->post(route('prices.duplicate', $adjustment))->assertRedirect();

        $copy = PriceAdjustment::query()->where('name', 'Copia de Promo Aniversario')->firstOrFail();
        $this->assertFalse((bool) $copy->active);
        $this->assertSame([$this->corte->id], $copy->services->pluck('id')->all());
        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final'], 'La copia desactivada no altera precios.');
    }

    public function test_el_admin_puede_eliminar_un_ajuste_y_los_precios_vuelven_al_base(): void
    {
        $adjustment = $this->adjustment();
        $this->assertSame(22500.0, $this->engine()->priceFor($this->corte)['final']);
        $this->actingAs($this->admin)->get(route('prices.index'))
            ->assertOk()
            ->assertSee(route('prices.destroy', $adjustment), false)
            ->assertSee('bi-trash', false);

        $this->actingAs($this->admin)->delete(route('prices.destroy', $adjustment))
            ->assertRedirect(route('prices.index'));

        $this->assertSame(0, PriceAdjustment::query()->count());
        $this->assertSame(25000.0, $this->engine()->priceFor($this->corte)['final'], 'Al eliminar, el precio vuelve al base.');
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement', null);
    }

    public function test_dos_ajustes_activos_no_pueden_cruzar_el_mismo_servicio_en_el_mismo_intervalo(): void
    {
        $this->adjustment(['scope' => 'seleccionados', 'service_ids' => [$this->corte->id]]);

        // Otro ajuste sobre el mismo servicio en fechas cruzadas: rechazado.
        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload([
            'scope' => 'seleccionados',
            'service_ids' => [$this->corte->id],
        ]))->assertSessionHasErrors('starts_at');

        // Uno sobre "todos" también choca con el selectivo.
        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload())
            ->assertSessionHasErrors('starts_at');

        // Sobre un servicio distinto sí se permite.
        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload([
            'name' => 'Promo Barba',
            'scope' => 'seleccionados',
            'service_ids' => [$this->barba->id],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, PriceAdjustment::query()->count());
    }

    public function test_el_backend_valida_porcentajes_fechas_y_servicios(): void
    {
        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload(['percentage' => 150]))
            ->assertSessionHasErrors('percentage');

        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload([
            'ends_at' => now()->subDays(2)->format('Y-m-d\TH:i'),
        ]))->assertSessionHasErrors('ends_at');

        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload(['scope' => 'seleccionados']))
            ->assertSessionHasErrors('service_ids');

        $this->assertSame(0, PriceAdjustment::query()->count());
    }

    public function test_solo_los_administradores_pueden_gestionar_ajustes(): void
    {
        $adjustment = $this->adjustment();

        $this->get(route('prices.index'))->assertRedirect(); // sin sesión: al login
        $this->actingAs($this->barberCitas)->get(route('prices.index'))->assertForbidden();
        $this->actingAs($this->barberCitas)->post(route('prices.store'), $this->storePayload())->assertForbidden();
        $this->actingAs($this->barberCitas)->patch(route('prices.toggle', $adjustment))->assertForbidden();
        $this->actingAs($this->barberCitas)->post(route('prices.end', $adjustment))->assertForbidden();
        $this->actingAs($this->barberCitas)->delete(route('prices.destroy', $adjustment))->assertForbidden();
    }

    public function test_la_auditoria_guarda_usuario_fechas_y_valores_anteriores_y_nuevos(): void
    {
        $this->actingAs($this->admin)->post(route('prices.store'), $this->storePayload())->assertSessionHasNoErrors();
        $adjustment = PriceAdjustment::query()->firstOrFail();
        $this->assertSame($this->admin->id, $adjustment->created_by);

        $this->actingAs($this->admin)->put(route('prices.update', $adjustment), $this->storePayload(['percentage' => 20]))
            ->assertSessionHasNoErrors();

        $actions = $adjustment->logs()->reorder('id')->get();
        $this->assertSame(['crear', 'editar'], $actions->pluck('action')->all());
        $edit = $actions->last();
        $this->assertSame($this->admin->id, $edit->user_id);
        $this->assertSame('10.00', $edit->changes['old']['percentage']);
        $this->assertSame('20.00', $edit->changes['new']['percentage']);
        $this->assertNotNull($edit->created_at);
    }

    public function test_las_reservas_anteriores_conservan_su_precio_y_las_futuras_toman_el_de_su_fecha(): void
    {
        // Cita de hoy registrada antes de que exista el ajuste.
        $this->post(route('public.booking.appointment'), $this->citaPayload())->assertRedirect();
        $before = Appointment::query()->firstOrFail();
        $this->assertSame('25000.00', $before->service_price);
        $this->assertNull($before->price_adjustment_id);

        // El ajuste empieza mañana: las citas de mañana se cobran con descuento; las de hoy no.
        $adjustment = $this->adjustment([
            'starts_at' => now()->addDay()->startOfDay(),
            'ends_at' => now()->addDays(3),
        ]);

        $this->post(route('public.booking.appointment'), $this->citaPayload([
            'appointment_date' => now()->addDay()->toDateString(),
            'client_phone' => '3009998877',
        ]))->assertRedirect();

        $future = Appointment::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('22500.00', $future->service_price);
        $this->assertSame('25000.00', $future->price_base);
        $this->assertSame('-10.00', $future->price_percentage);
        $this->assertSame($adjustment->id, $future->price_adjustment_id);

        // La cita anterior no se modifica retroactivamente.
        $this->assertSame('25000.00', $before->fresh()->service_price);
        $this->assertNull($before->fresh()->price_adjustment_id);
    }

    public function test_el_turno_congela_el_precio_del_momento_del_registro(): void
    {
        $this->post(route('public.booking.turn'), $this->turnoPayload())->assertRedirect();
        $first = Turn::query()->firstOrFail();
        $this->assertSame('25000.00', $first->service_price);

        $adjustment = $this->adjustment();

        $this->post(route('public.booking.turn'), $this->turnoPayload([
            'client_name' => 'Bruno Diaz', 'client_phone' => '3009998877',
        ]))->assertRedirect();

        $second = Turn::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('22500.00', $second->service_price);
        $this->assertSame('25000.00', $second->price_base);
        $this->assertSame($adjustment->id, $second->price_adjustment_id);
        $this->assertSame('25000.00', $first->fresh()->service_price, 'El turno anterior conserva su precio.');
    }

    public function test_el_precio_es_coherente_entre_web_panel_bot_y_base_de_datos(): void
    {
        $this->adjustment(['type' => 'incremento', 'percentage' => 20]);

        $this->get('/servicios')->assertOk()->assertSee('$30.000', false);
        $this->get('/reservar')->assertOk()->assertSee('$30.000', false);
        $this->actingAs($this->admin)->get(route('services.index'))->assertOk()->assertSee('$30.000', false);

        // Bot: catálogo de servicios con el mismo precio.
        $this->conversation();
        $this->upsert('hola', 'P1');
        $this->upsert('3', 'P2');
        $catalog = collect($this->outBodies())->first(fn ($body) => str_contains($body, 'catálogo'));
        $this->assertNotNull($catalog);
        $this->assertStringContainsString('$30.000', $catalog);

        $this->assertSame(25000.0, (float) $this->corte->fresh()->price, 'La base de datos conserva el precio base.');
    }

    public function test_el_endpoint_del_anuncio_web_solo_muestra_ajustes_vigentes_y_habilitados(): void
    {
        $this->getJson('/anuncio-precios')->assertOk()->assertJsonPath('announcement', null);

        $adjustment = $this->adjustment();
        $this->getJson('/anuncio-precios')->assertOk()
            ->assertJsonPath('announcement.id', $adjustment->id)
            ->assertJsonPath('announcement.type', 'descuento')
            ->assertJsonPath('announcement.title', '¡Semana de aniversario!');

        $adjustment->update(['announce_web' => false]);
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement', null);

        $adjustment->update(['announce_web' => true, 'active' => false]);
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement', null);

        $adjustment->update(['active' => true, 'starts_at' => now()->addDay()]);
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement', null);

        $adjustment->update(['starts_at' => now()->subHour(), 'ends_at' => now()->subMinute()]);
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement', null);
    }

    public function test_el_anuncio_de_whatsapp_va_en_la_bienvenida_y_no_se_repite(): void
    {
        $this->adjustment();
        $this->conversation();

        $this->upsert('hola', 'A1');
        $bodies = $this->outBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('📢 *¡Semana de aniversario!*', $bodies[0]);
        $this->assertStringContainsString('🏷️ *Ajuste del 10%*', $bodies[0]);
        $this->assertStringNotContainsString('Descuento', $bodies[0]);
        $this->assertStringNotContainsString('Incremento', $bodies[0]);
        $this->assertStringContainsString('📝 *Motivo:* Aniversario de la barbería', $bodies[0]);
        $this->assertStringContainsString('💈 *Servicios:* Todos los servicios', $bodies[0]);
        $this->assertStringContainsString('🟢 *Apertura:* 18/11/2026 09:00 AM', $bodies[0]);
        $this->assertStringContainsString('🔴 *Cierre:* 19/11/2026 10:00 AM', $bodies[0]);

        // Segundo mensaje: el menú responde normal, sin repetir el anuncio.
        $this->upsert('hola', 'A2');
        $bodies = $this->outBodies();
        $this->assertCount(2, $bodies);
        $this->assertStringNotContainsString('¡Semana de aniversario!', $bodies[1]);
    }

    public function test_con_el_bot_pausado_no_se_envia_el_anuncio_ni_respuesta(): void
    {
        $this->adjustment();
        $this->conversation(botActive: false);

        $this->upsert('hola', 'B1');

        $this->assertSame([], $this->outBodies(), 'El bot pausado no responde ni anuncia: no interrumpe la atención humana.');
    }

    public function test_el_anuncio_de_whatsapp_se_puede_apagar_de_forma_independiente(): void
    {
        $this->adjustment(['announce_whatsapp' => false]);
        $this->conversation();

        $this->upsert('hola', 'C1');

        $bodies = $this->outBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringNotContainsString('¡Semana de aniversario!', $bodies[0]);
        // El anuncio web sigue activo aunque el de WhatsApp esté apagado.
        $this->getJson('/anuncio-precios')->assertJsonPath('announcement.type', 'descuento');
    }

    public function test_si_el_precio_cambia_durante_la_reserva_web_se_exige_confirmacion(): void
    {
        // El cliente vio $25.000 en el formulario, pero el ajuste ya está vigente.
        $this->adjustment();

        $this->post(route('public.booking.appointment'), $this->citaPayload(['expected_price' => 25000]))
            ->assertSessionHasErrors('price_confirmed');
        $this->assertSame(0, Appointment::query()->count(), 'Sin aceptar el nuevo precio no se crea la cita.');

        $this->post(route('public.booking.appointment'), $this->citaPayload([
            'expected_price' => 25000, 'price_confirmed' => '1',
        ]))->assertRedirect();

        $appointment = Appointment::query()->firstOrFail();
        $this->assertSame('22500.00', $appointment->service_price);
        $this->assertSame('25000.00', $appointment->price_base);
    }

    public function test_si_el_precio_cambia_durante_la_reserva_del_bot_se_pide_reconfirmar(): void
    {
        $adjustment = $this->adjustment();
        $this->conversation();
        $jid = self::PHONE.'@s.whatsapp.net';

        // El cliente alcanzó a ver el resumen con $25.000 antes de que se activara el ajuste.
        Cache::put('wa.bot.flow.'.$jid, [
            'step' => 'book_confirm',
            'data' => [
                'mode' => 'cita', 'client_name' => 'Ana Gomez',
                'service_id' => $this->corte->id, 'barber_id' => $this->barberCitas->id,
                'date' => self::DAY, 'time' => '11:00', 'shown_price' => 25000,
            ],
            'history' => [],
        ], now()->addMinutes(30));

        $this->upsert('1', 'D1');
        $bodies = $this->outBodies();
        $this->assertStringContainsString('cambió a *$22.500*', end($bodies));
        $this->assertSame(0, Appointment::query()->count(), 'El bot no crea la cita sin reconfirmar el nuevo precio.');

        $this->upsert('1', 'D2');
        $appointment = Appointment::query()->firstOrFail();
        $this->assertSame('22500.00', $appointment->service_price);
        $this->assertSame('25000.00', $appointment->price_base);
        $this->assertSame('-10.00', $appointment->price_percentage);
        $this->assertSame($adjustment->id, $appointment->price_adjustment_id);
    }

    public function test_la_vista_previa_y_el_historial_se_pueden_consultar(): void
    {
        $adjustment = $this->adjustment(['percentage' => 20]);
        $adjustment->log('crear', $this->admin, ['new' => ['percentage' => '20.00']]);

        $this->actingAs($this->admin)->get(route('prices.preview', $adjustment))
            ->assertOk()->assertSee('$25.000', false)->assertSee('$20.000', false);

        $this->actingAs($this->admin)->get(route('prices.logs', $adjustment))
            ->assertOk()->assertSee('Crear', false)->assertSee($this->admin->name, false);
    }
}
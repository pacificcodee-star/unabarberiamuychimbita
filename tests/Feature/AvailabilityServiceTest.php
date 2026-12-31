<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Turn;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\TurnQueueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-19'; // jueves

    private User $barber;

    private Service $service30;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-18 08:00:00'));
        $this->setHours(self::DAY, '8:00 a. m. - 6:00 p. m.');
        $this->barber = User::factory()->create(['role' => 'barbero', 'active' => true, 'attention_mode' => 'citas']);
        $this->service30 = $this->service(30, 'Corte 30');
    }

    private function setHours(string $date, string $hours): void
    {
        $day = strtolower(Carbon::parse($date)->format('D'));
        $setting = SiteSetting::query()->firstOrNew([]);
        $data = (array) ($setting->data ?? []);
        $data['hours_'.$day] = $hours;
        $setting->data = $data;
        $setting->save();
    }

    private function service(int $minutes, string $name = 'Servicio'): Service
    {
        return Service::create([
            'name' => $name.' '.$minutes,
            'price' => 20000,
            'duration_minutes' => $minutes,
            'active' => true,
        ]);
    }

    private function attributes(string $time, ?Service $service = null, array $extra = []): array
    {
        $service ??= $this->service30;

        return array_merge([
            'barber_id' => $this->barber->id,
            'service_id' => $service->id,
            'service_price' => $service->price,
            'client_name' => 'Cliente '.$time,
            'client_phone' => '3001234567',
            'appointment_date' => self::DAY,
            'appointment_time' => $time,
            'status' => 'pendiente',
        ], $extra);
    }

    private function book(string $time, ?Service $service = null, string $status = 'pendiente'): Appointment
    {
        return Appointment::reserveSlot($this->attributes($time, $service, ['status' => $status]));
    }

    private function starts(): array
    {
        $slots = app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $this->service30);

        return array_column($slots, 'start');
    }

    public function test_exact_gap_is_offered_and_gap_shorter_than_service_is_excluded(): void
    {
        $this->book('09:00');
        $this->book('10:00');

        $slots = collect(app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $this->service30))->keyBy('start');
        $this->assertArrayHasKey('09:30', $slots->all()); // hueco exacto de 30 min entre 09:30 y 10:00
        $this->assertSame('10:00', $slots['09:30']['end']);
        $this->assertSame('9:30 a. m. – 10:00 a. m.', $slots['09:30']['label']);
        $this->assertArrayNotHasKey('09:00', $slots->all());

        $service45 = $this->service(45, 'Corte 45');
        $longSlots = collect(app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $service45))->keyBy('start');
        $this->assertArrayNotHasKey('09:30', $longSlots->all()); // 09:30–10:15 se cruza con las 10:00
        $this->assertArrayNotHasKey('08:30', $longSlots->all()); // 08:30–09:15 se cruza con las 09:00
        $this->assertArrayHasKey('10:30', $longSlots->all()); // 10:30–11:15 cabe completa después de las 10:00
        $this->assertSame('11:15', $longSlots['10:30']['end']);
    }

    public function test_service_must_end_by_closing_and_exact_closing_fit_is_allowed(): void
    {
        $this->setHours(self::DAY, '8:00 a. m. - 10:00 a. m.');
        $long = $this->service(90, 'Corte largo');
        $availability = app(AvailabilityService::class);

        $starts = array_column($availability->availableSlots($this->barber, self::DAY, $long), 'start');
        $this->assertContains('08:30', $starts); // 08:30 + 90 min = 10:00, justo al cierre
        $this->assertNotContains('09:00', $starts);

        $problem = $availability->problem($this->barber, self::DAY, '09:00', 90);
        $this->assertStringContainsString('después del cierre', (string) $problem);

        try {
            $this->book('09:00', $long);
            $this->fail('El servicio no debe reservarse si termina después del cierre.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('después del cierre', $exception->errors()['appointment_time'][0]);
        }

        $appointment = $this->book('08:30', $long);
        $this->assertSame('08:30', $appointment->startsAt()->format('H:i'));
        $this->assertSame('10:00', $appointment->startsAt()->copy()->addMinutes(90)->format('H:i'));
    }

    public function test_closed_day_is_empty_and_next_available_suggests_the_next_open_date(): void
    {
        $this->setHours(self::DAY, 'Cerrado');
        $this->setHours('2026-11-20', '9:00 a. m. - 11:00 a. m.');
        $availability = app(AvailabilityService::class);

        $this->assertSame([], $availability->availableSlots($this->barber, self::DAY, $this->service30));
        $this->assertStringContainsString('cerrada', (string) $availability->problem($this->barber, self::DAY, '10:00', 30));

        try {
            $this->book('10:00');
            $this->fail('Un día cerrado no debe aceptar reservas.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('cerrada', $exception->errors()['appointment_time'][0]);
        }

        $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->barber->id,
            'date' => self::DAY,
            'service_id' => $this->service30->id,
        ]))->assertOk()
            ->assertJsonPath('times', [])
            ->assertJsonPath('slots', [])
            ->assertJsonPath('next.date', '2026-11-20')
            ->assertJsonPath('next.date_label', 'Viernes 20 de noviembre')
            ->assertJsonPath('next.start', '09:00')
            ->assertJsonPath('next.end', '09:30')
            ->assertJsonPath('next.label', '9:00 a. m. – 9:30 a. m.');
    }

    public function test_public_slots_return_start_end_and_full_labels(): void
    {
        $this->getJson(route('public.booking.slots', [
            'barber_id' => $this->barber->id,
            'date' => self::DAY,
            'service_id' => $this->service30->id,
        ]))->assertOk()
            ->assertJsonPath('times.0', '08:00')
            ->assertJsonPath('slots.0.start', '08:00')
            ->assertJsonPath('slots.0.end', '08:30')
            ->assertJsonPath('slots.0.start_label', '8:00 a. m.')
            ->assertJsonPath('slots.0.end_label', '8:30 a. m.')
            ->assertJsonPath('slots.0.label', '8:00 a. m. – 8:30 a. m.')
            ->assertJsonMissingPath('next');
    }

    public function test_cancelled_appointment_frees_slot_and_second_booking_is_rejected(): void
    {
        $this->book('10:00', status: 'cancelada');
        $this->assertContains('10:00', $this->starts());

        $first = Appointment::reserveSlot($this->attributes('10:00'));
        $this->assertSame('10:00', $first->startsAt()->format('H:i'));

        try {
            Appointment::reserveSlot($this->attributes('10:00'), null, Appointment::SLOT_TAKEN_MESSAGE, true);
            $this->fail('La segunda reserva de la misma hora debe rechazarse.');
        } catch (ValidationException $exception) {
            $this->assertSame([Appointment::SLOT_TAKEN_MESSAGE], $exception->errors()['appointment_time']);
        }

        $this->assertSame(2, Appointment::count()); // la cancelada y la nueva
        $this->assertSame(1, Appointment::where('status', '!=', 'cancelada')->count());
        $starts = $this->starts();
        $this->assertNotContains('10:00', $starts);
        $this->assertContains('10:30', $starts); // hueco exacto al terminar la cita nueva
        $this->assertContains('11:00', $starts);
    }

    public function test_open_turns_block_availability_and_finished_or_cancelled_turns_do_not(): void
    {
        $this->travelTo(Carbon::parse(self::DAY.' 10:00:00'));
        $turn = Turn::create([
            'barber_id' => $this->barber->id,
            'service_id' => $this->service30->id,
            'client_name' => 'Turno',
            'turn_date' => self::DAY,
            'turn_number' => 1,
            'status' => 'esperando',
            'called_at' => now(),
        ]);

        $ranges = app(TurnQueueService::class)->occupiedRanges($this->barber->id, self::DAY);
        $this->assertCount(1, $ranges);
        $this->assertSame('10:00', $ranges[0][0]->format('H:i'));
        $this->assertSame('10:40', $ranges[0][1]->format('H:i')); // espera 10 min + servicio 30 min

        $starts = $this->starts();
        $this->assertNotContains('10:00', $starts);
        $this->assertNotContains('10:30', $starts);
        $this->assertContains('10:40', $starts); // hueco exacto al terminar el turno

        $turn->update(['status' => 'atendiendo', 'started_at' => Carbon::parse(self::DAY.' 10:00:00')]);
        $starts = $this->starts();
        $this->assertNotContains('10:00', $starts);
        $this->assertContains('10:30', $starts); // termina justo a las 10:30

        $turn->update(['status' => 'atendido', 'finished_at' => now()]);
        $this->assertContains('10:00', $this->starts());

        $turn->update(['status' => 'cancelado']);
        $this->assertContains('10:00', $this->starts());
    }

    public function test_future_open_turn_blocks_the_day_conservatively(): void
    {
        Turn::create([
            'barber_id' => $this->barber->id,
            'service_id' => $this->service30->id,
            'client_name' => 'Turno futuro',
            'turn_date' => self::DAY,
            'turn_number' => 1,
            'status' => 'esperando',
        ]);

        $this->assertSame([], $this->starts());
    }

    public function test_past_times_are_not_offered_and_exact_future_turn_end_is_offered(): void
    {
        $service45 = $this->service(45, 'Corte 45');
        $this->book('09:30', $service45);
        $this->travelTo(Carbon::parse(self::DAY.' 10:10:00'));

        $slots = collect(app(AvailabilityService::class)->availableSlots($this->barber, self::DAY, $this->service30))->keyBy('start');
        $this->assertArrayNotHasKey('08:00', $slots->all());
        $this->assertArrayNotHasKey('09:30', $slots->all());
        $this->assertArrayNotHasKey('10:00', $slots->all());
        $this->assertArrayHasKey('10:15', $slots->all()); // fin exacto de la cita 09:30–10:15
        $this->assertSame('10:45', $slots['10:15']['end']);
        $this->assertArrayHasKey('10:30', $slots->all());
        $this->assertSame('America/Bogota', config('app.timezone'));
    }

    public function test_inactive_or_not_offered_services_have_no_available_slots(): void
    {
        $notOffered = $this->service(30, 'No ofrecido');
        $offered = $this->service(30, 'Ofrecido');
        $this->barber->offeredServices()->attach($offered->id);
        $availability = app(AvailabilityService::class);

        $this->assertSame([], $availability->availableSlots($this->barber, self::DAY, $notOffered));

        $offered->update(['active' => false]);
        $this->assertSame([], $availability->availableSlots($this->barber, self::DAY, $offered));
    }

    public function test_a_waiting_turn_is_projected_after_an_appointment_and_a_break_on_every_channel(): void
    {
        $appointment = $this->book('10:20');
        $this->barber->unavailabilities()->create(['weekday' => 4, 'start_time' => '10:50', 'end_time' => '11:03']);
        $this->travelTo(Carbon::parse(self::DAY.' 10:00:17'));
        $turn = Turn::create([
            'barber_id' => $this->barber->id, 'service_id' => $this->service30->id,
            'client_name' => 'Turno', 'turn_date' => self::DAY, 'turn_number' => 1, 'status' => 'esperando',
        ]);
        $queue = app(TurnQueueService::class);
        $this->assertSame('11:13', $queue->estimatedArrivalAt($turn)?->format('H:i'));
        $this->assertSame('11:43', $this->starts()[0]);
        $appointment->update(['status' => 'cancelada']);
        $this->assertSame('10:10:17', $queue->estimatedArrivalAt($turn)?->format('H:i:s'));
        $this->assertSame('11:03', $this->starts()[0]);
        $this->barber->unavailabilities()->delete();
        $this->assertSame('10:41', $this->starts()[0]);
        Appointment::reserveSlot($this->attributes('10:41'), requireListedSlot: true);
    }

    public function test_the_remaining_gap_today_can_fit_a_service_before_the_next_grid_time(): void
    {
        $this->book('10:47');
        $this->travelTo(Carbon::parse(self::DAY.' 10:16:14'));
        $this->assertSame('10:17', $this->starts()[0]);
        $this->travel(1)->minute();
        $this->assertSame('11:17', $this->starts()[0]);
    }
}

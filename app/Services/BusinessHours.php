<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\TurnSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Única regla de disponibilidad de la barbería, para citas y turnos (web, PWA, panel y bot).
 *
 * - El horario de cada día (apertura y cierre) sale del panel "Configuración del negocio" y se lee
 *   de la base de datos en cada consulta: si el admin lo cambia, la siguiente consulta ya lo usa,
 *   también en los procesos largos (cola de trabajos del bot, programador).
 * - Un día cerrado no tiene disponibilidad.
 * - La cita completa (horario, duración, bloqueos, citas y turnos) se valida en AvailabilityService.
 * - Una cita empieza a la hora de apertura o después y termina a más tardar a la hora de cierre.
 * - Los intervalos son semiabiertos: si una cita termina a las 9:30, la siguiente puede empezar a las 9:30.
 * - Un turno por orden de llegada se acepta solo si, con la fila actual, el servicio termina
 *   a más tardar a la hora de cierre.
 */
class BusinessHours
{
    /** Datos del negocio leídos de la base de datos ahora mismo (sin copias guardadas). */
    public function settings(): array
    {
        return SiteSetting::freshData();
    }

    /**
     * Apertura y cierre de ese día. Null si ese día la barbería está cerrada.
     *
     * @return array{opening: Carbon, closing: Carbon}|null
     */
    public function window(CarbonInterface|string $day, ?array $settings = null): ?array
    {
        $settings ??= $this->settings();
        $day = Carbon::parse($day instanceof CarbonInterface ? $day->format('Y-m-d') : $day)->startOfDay();

        if (SiteSetting::isClosedOn($day, $settings)) {
            return null;
        }

        $closing = TurnSchedule::closingTime($day, $settings);
        $opening = TurnSchedule::openingTime($day, $settings);
        if ($closing === null || $opening === null || $closing <= $opening) {
            return null;
        }

        return ['opening' => $this->at($day, $opening), 'closing' => $this->at($day, $closing)];
    }

    /** Primera apertura y último cierre de la semana mostrada (para dibujar la grilla del calendario del panel). */
    public function weekBounds(CarbonInterface|string|null $weekStart = null, ?array $settings = null): ?array
    {
        $settings ??= $this->settings();
        $monday = $weekStart === null
            ? today()->startOfWeek()
            : Carbon::parse($weekStart instanceof CarbonInterface ? $weekStart->format('Y-m-d') : $weekStart)->startOfWeek();
        $opening = $closing = null;

        for ($i = 0; $i < 7; $i++) {
            $window = $this->window($monday->copy()->addDays($i), $settings);
            if ($window) {
                $open = $window['opening']->format('H:i');
                $close = $window['closing']->format('H:i');
                $opening = $opening === null || $open < $opening ? $open : $opening;
                $closing = $closing === null || $close > $closing ? $close : $closing;
            }
        }

        return $opening === null ? null : ['opening' => $opening, 'closing' => $closing];
    }

    /** Duración (minutos) de un servicio; si no la tiene, la duración por defecto. */
    public function serviceMinutes(Service|int|null $service): int
    {
        if (is_int($service)) {
            $service = Service::find($service);
        }
        $minutes = (int) $service?->duration_minutes;

        return $minutes > 0 ? $minutes : $this->defaultMinutes();
    }

    public function defaultMinutes(): int
    {
        return max(1, (int) config('notificaciones.default_service_minutes', 30));
    }

    /** Cada cuántos minutos se ofrecen horas de cita a partir de la apertura. */
    public function slotStepMinutes(): int
    {
        return max(1, (int) config('notificaciones.appointment_slot_minutes', 30));
    }

    /**
     * Horas libres (HH:MM) para una cita de $minutes minutos con ese barbero ese día.
     * La regla completa vive en AvailabilityService; esta se conserva por compatibilidad.
     */
    public function appointmentSlots(User $barber, string $date, ?int $minutes = null, ?int $ignoreAppointmentId = null): array
    {
        $slots = app(AvailabilityService::class)->slots($barber, $date, $minutes, $ignoreAppointmentId);

        return array_column($slots, 'start');
    }

    /**
     * Motivo por el que no se puede agendar esa cita, o null si se puede.
     * Lo usa la reserva dentro de la transacción (con la fila del barbero bloqueada).
     */
    public function appointmentProblem(User $barber, string $date, string $time, int $minutes, ?int $ignoreAppointmentId = null, string $takenMessage = Appointment::SLOT_TAKEN_MESSAGE): ?string
    {
        return app(AvailabilityService::class)->problem($barber, $date, $time, $minutes, $ignoreAppointmentId, $takenMessage);
    }

    /**
     * Estado de la recepción de turnos ahora (abierta, antes de abrir, terminada o día cerrado),
     * con el horario leído de la base de datos. El último momento para pedir turno es el que deja
     * terminar el servicio más corto antes del cierre (margen de llegada + duración).
     */
    public function turnState(?CarbonInterface $now = null): array
    {
        return TurnSchedule::forNow($now, $this->settings(), $this->turnLeadMinutes());
    }

    /**
     * ¿Cabe hoy un turno nuevo de ese servicio con ese barbero? Se calcula con la fila real:
     * se le llamaría cuando el barbero quede libre, tiene el margen de llegada y luego dura el servicio.
     * El turno se acepta solo si termina a más tardar a la hora de cierre.
     *
     * @return array{ok: bool, message: string, ends_at: ?Carbon, closing: ?Carbon}
     */
    public function turnFit(User $barber, Service|int|null $service, ?CarbonInterface $now = null): array
    {
        $now = $now === null ? now() : Carbon::instance($now);
        $state = $this->turnState($now);
        if (! $state['open']) {
            return ['ok' => false, 'message' => $state['message'], 'ends_at' => null, 'closing' => $state['closing']];
        }

        $queue = app(TurnQueueService::class);
        $minutes = $queue->graceMinutes() + $this->serviceMinutes($service);
        $callAt = $queue->freeAt($barber->id, $minutes, $now);
        $endsAt = $callAt->copy()->addMinutes($minutes);
        $closing = $state['closing'];

        if (! $callAt->isSameDay($now) || $callAt->gte($closing)) {
            return [
                'ok' => false, 'ends_at' => null, 'closing' => $closing,
                'message' => 'Con la fila y los bloqueos de hoy, '.$barber->name.' ya no tiene espacio para este servicio. Puedes elegir otro profesional o agendar una cita.',
            ];
        }
        if ($endsAt->gt($closing)) {
            return [
                'ok' => false,
                'message' => 'Con los turnos que ya están en fila, su servicio terminaría hacia las '.TurnSchedule::timeLabel($endsAt)
                    .', después del cierre a las '.TurnSchedule::timeLabel($closing).'. Hoy ya no alcanzamos a atender este servicio con '
                    .$barber->name.'. Puede elegir un servicio más corto, otro barbero o agendar una cita para otro día.',
                'ends_at' => $endsAt,
                'closing' => $closing,
            ];
        }

        return ['ok' => true, 'message' => $state['message'], 'ends_at' => $endsAt, 'closing' => $closing];
    }

    /** Margen de llegada + duración del servicio activo más corto: lo mínimo que necesita un turno. */
    public function turnLeadMinutes(): int
    {
        $shortest = (int) Service::query()->active()->where('duration_minutes', '>', 0)->min('duration_minutes');

        return app(TurnQueueService::class)->graceMinutes() + ($shortest > 0 ? $shortest : $this->defaultMinutes());
    }

    /** ¿Se cruzan los intervalos semiabiertos [s1, e1) y [s2, e2)? Tocarse en el extremo no es cruzarse. */
    public static function overlaps(CarbonInterface $s1, CarbonInterface $e1, CarbonInterface $s2, CarbonInterface $e2): bool
    {
        return AvailabilityService::overlaps($s1, $e1, $s2, $e2);
    }

    /**
     * Citas no canceladas y bloqueos del barbero ordenados por inicio.
     * Se leen una vez por cálculo, tanto para la agenda como para la fila.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public function occupiedRanges(User $barber, string $date, ?int $ignoreAppointmentId = null): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $ranges = [];
        foreach ($barber->unavailabilitiesOn($date) as $block) {
            if ($block->isAllDay()) {
                return [[$day, $day->copy()->addDay()]];
            }
            $ranges[] = [$this->at($day, $block->start_time), $this->at($day, $block->end_time)];
        }
        $ranges = array_merge($ranges, $this->busyRanges($barber->id, $date, $ignoreAppointmentId));
        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);

        return $ranges;
    }

    /** Primer inicio que permite trabajar sin interrumpir un servicio durante un bloqueo. */
    public function nextFreeStart(Carbon $from, int $minutes, array $ranges): Carbon
    {
        $start = $from->copy();
        foreach ($ranges as [$busyStart, $busyEnd]) {
            if ($start->copy()->addMinutes($minutes)->lte($busyStart)) {
                break;
            }
            if ($start->lt($busyEnd)) {
                $start = $busyEnd->copy();
            }
        }

        return $start;
    }

    /**
     * Inicio y fin de las citas vigentes del barbero ese día. Si ya fue atendida, el fin es el
     * momento real persistido; si sigue abierta, se usa la duración prevista del servicio.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function busyRanges(int $barberId, string $date, ?int $ignoreAppointmentId): array
    {
        return Appointment::query()
            ->with(['service', 'completionEvent'])
            ->where('barber_id', $barberId)
            ->whereDate('appointment_date', $date)
            ->where('status', '!=', 'cancelada')
            ->when($ignoreAppointmentId, fn ($query) => $query->whereKeyNot($ignoreAppointmentId))
            ->orderBy('appointment_time')
            ->get()
            ->map(fn (Appointment $appointment) => [$appointment->startsAt(), $appointment->occupiedUntil()])
            ->all();
    }

    private function at(CarbonInterface $day, string $time): Carbon
    {
        return Carbon::parse($day->format('Y-m-d').' '.$time);
    }
}

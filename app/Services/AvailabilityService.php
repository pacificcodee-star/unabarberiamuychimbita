<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\User;
use App\Support\TurnSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Disponibilidad única de citas (web, panel y bot).
 *
 * - La duración sale del servicio activo que el barbero ofrece.
 * - El horario del día se lee en cada consulta de site_settings.
 * - Ocupan la agenda las citas no canceladas, los bloqueos del barbero y los turnos abiertos.
 * - Los intervalos son semiabiertos [inicio, fin): si una cita termina a las 9:30,
 *   otra puede empezar exactamente a las 9:30 y el servicio puede terminar justo al cierre.
 * - Nunca se ofrecen horas anteriores al momento actual.
 */
class AvailabilityService
{
    public const HORIZON_DAYS = 30;

    public function __construct(private BusinessHours $hours, private TurnQueueService $turns) {}

    /** @return array{start:string,end:string,start_label:string,end_label:string,label:string} */
    private function slotData(Carbon $start, Carbon $end): array
    {
        $startLabel = TurnSchedule::timeLabel($start);
        $endLabel = TurnSchedule::timeLabel($end);

        return [
            'start' => $start->format('H:i'),
            'end' => $end->format('H:i'),
            'start_label' => $startLabel,
            'end_label' => $endLabel,
            'label' => $startLabel.' – '.$endLabel,
        ];
    }

    /**
     * Horas libres para un servicio con ese barbero ese día, con inicio y fin.
     *
     * @return list<array{start:string,end:string,start_label:string,end_label:string,label:string}>
     */
    public function slots(User $barber, string $date, ?int $minutes = null, ?int $ignoreAppointmentId = null): array
    {
        $minutes = max(1, $minutes ?? $this->hours->defaultMinutes());

        return $this->slotsByDuration($barber, $date, [$minutes], $ignoreAppointmentId)[$minutes] ?? [];
    }

    /** La consulta general del bot lee la agenda una vez por día para todas las duraciones. */
    public function slotsByDuration(User $barber, string $date, array $durations, ?int $ignoreAppointmentId = null): array
    {
        if ($date === '' || ! $barber->active || $barber->attention_mode !== 'citas') {
            return [];
        }

        $day = Carbon::parse($date)->startOfDay();
        $date = $day->toDateString();
        $window = $this->hours->window($day);
        if ($day->lt(today()) || $window === null) {
            return [];
        }

        $busy = $this->busyRanges($barber, $date, $ignoreAppointmentId);
        $result = [];
        $now = now();
        foreach (array_unique($durations) as $minutes) {
            $result[$minutes] = $this->daySlots($window, $busy, max(1, (int) $minutes), $now);
        }

        return $result;
    }

    private function daySlots(array $window, array $busy, int $minutes, Carbon $now): array
    {
        $latestStart = $window['closing']->copy()->subMinutes($minutes);
        $candidates = [];
        for ($slot = $window['opening']->copy(); $slot->lte($latestStart); $slot->addMinutes($this->hours->slotStepMinutes())) {
            $candidates[$slot->format('H:i')] = $slot->copy();
        }
        // Aprovecha el hueco exacto que queda al terminar cada cita, bloqueo o turno.
        foreach ($busy as [, $end]) {
            // Las horas se comunican en minutos. Un turno que acaba a las
            // 10:40:23 no permite reservar las 10:40.
            $end = $end->copy()->ceilMinute();
            if ($end->gte($window['opening']) && $end->lte($latestStart)) {
                $candidates[$end->format('H:i')] = $end->copy();
            }
        }
        ksort($candidates);

        $slots = [];
        foreach ($candidates as $start) {
            $end = $start->copy()->addMinutes($minutes);
            if ($start->lt($now) || $this->overlapsAny($start, $end, $busy)) {
                continue;
            }
            $slots[] = $this->slotData($start, $end);
        }

        // El hueco ya empezó, pero la siguiente hora de la grilla puede llegar tarde.
        if ($now->gte($window['opening']) && $now->lte($latestStart)) {
            $first = $now->copy()->ceilMinute();
            $end = $first->copy()->addMinutes($minutes);
            $limit = $window['closing'];
            foreach ($busy as [$from, $to]) {
                if ($from->gte($first) && $from->lt($limit)) {
                    $limit = $from;
                }
            }
            if ($end->lte($limit) && ! $this->overlapsAny($first, $end, $busy)
                && ($slots === [] || $slots[0]['start'] >= $limit->format('H:i'))) {
                array_unshift($slots, $this->slotData($first, $end));
            }
        }

        return $slots;
    }

    /**
     * Igual que slots(), validando que el servicio esté activo y ofrecido por el barbero.
     *
     * @return list<array{start:string,end:string,start_label:string,end_label:string,label:string}>
     */
    public function availableSlots(User $barber, string $date, Service|int|string|null $service = null, ?int $ignoreAppointmentId = null): array
    {
        if ($service !== null && $service !== '') {
            $service = $service instanceof Service ? $service : Service::active()->find((int) $service);
            if (! $service?->active || ! $barber->offersService($service->id)) {
                return [];
            }
        }

        return $this->slots($barber, $date, $this->hours->serviceMinutes($service ?: null), $ignoreAppointmentId);
    }

    /**
     * Motivo por el que no se puede agendar esa cita, o null si se puede.
     * Lo usa la reserva dentro de la transacción (con la fila del barbero bloqueada).
     */
    public function problem(User $barber, string $date, string $time, int $minutes, ?int $ignoreAppointmentId = null, string $takenMessage = Appointment::SLOT_TAKEN_MESSAGE): ?string
    {
        $day = Carbon::parse($date)->startOfDay();
        $window = $this->hours->window($day);
        if ($window === null) {
            return 'Ese día la barbería está cerrada. Elige otra fecha.';
        }

        $start = $this->at($day, substr($time, 0, 5));
        $end = $start->copy()->addMinutes(max(1, $minutes));
        $hours = TurnSchedule::timeLabel($window['opening']).' a '.TurnSchedule::timeLabel($window['closing']);

        if ($start->lt(now())) {
            return 'Esa hora ya pasó. Elige otra hora.';
        }
        if ($start->lt($window['opening']) || $start->gte($window['closing'])) {
            return "Esa hora está fuera del horario de atención de ese día ({$hours}). Elige otra hora.";
        }
        if ($end->gt($window['closing'])) {
            return 'El servicio terminaría a las '.TurnSchedule::timeLabel($end).', después del cierre ('
                .TurnSchedule::timeLabel($window['closing']).'). Elige una hora más temprana.';
        }
        if ($this->overlapsAny($start, $end, $this->busyRanges($barber, $day->toDateString(), $ignoreAppointmentId))) {
            return $takenMessage;
        }

        return null;
    }

    /**
     * Primera fecha libre posterior a $afterDate dentro del horizonte de reserva (30 días).
     *
     * @return array{date:string,date_label:string,start:string,end:string,label:string}|null
     */
    public function nextAvailable(User $barber, Service|int|string|null $service, string $afterDate, ?int $ignoreAppointmentId = null): ?array
    {
        $day = Carbon::parse($afterDate)->startOfDay()->addDay();
        $last = today()->addDays(self::HORIZON_DAYS - 1);

        for (; $day->lte($last); $day->addDay()) {
            $slots = $this->availableSlots($barber, $day->toDateString(), $service, $ignoreAppointmentId);
            if ($slots !== []) {
                $label = $day->copy()->locale('es')->translatedFormat('l j \d\e F');

                return [
                    'date' => $day->toDateString(),
                    'date_label' => ucfirst($label),
                    'start' => $slots[0]['start'],
                    'end' => $slots[0]['end'],
                    'label' => $slots[0]['label'],
                ];
            }
        }

        return null;
    }

    /** ¿Se cruzan los intervalos semiabiertos [s1, e1) y [s2, e2)? Tocarse en el extremo no es cruzarse. */
    public static function overlaps(CarbonInterface $s1, CarbonInterface $e1, CarbonInterface $s2, CarbonInterface $e2): bool
    {
        return $s1->lt($e2) && $s2->lt($e1);
    }

    /** @param list<array{0: Carbon, 1: Carbon}> $busy */
    private function overlapsAny(Carbon $start, Carbon $end, array $busy): bool
    {
        foreach ($busy as [$busyStart, $busyEnd]) {
            if (self::overlaps($start, $end, $busyStart, $busyEnd)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Citas, bloqueos semanales o puntuales y turnos de la misma agenda.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function busyRanges(User $barber, string $date, ?int $ignoreAppointmentId): array
    {
        $fixed = $this->hours->occupiedRanges($barber, $date, $ignoreAppointmentId);

        return array_merge($fixed, $this->turns->occupiedRanges($barber->id, $date, $fixed));
    }

    private function at(CarbonInterface $day, string $time): Carbon
    {
        return Carbon::parse($day->format('Y-m-d').' '.$time);
    }
}

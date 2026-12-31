<?php

namespace App\Services;

use App\Models\ClientNotification;
use App\Models\StaffNotification;
use App\Models\Turn;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fila automática de turnos. Cada barbero tiene su propia fila independiente.
 *
 * Ciclo de un turno:  esperando -> llamado -> [verificación del administrador] -> atendiendo -> atendido
 *   - llamado:    se le avisó al cliente que puede pasar y corre el margen de llegada.
 *   - atendiendo: el administrador verificó "Llegó" y empieza a contar la duración real del servicio.
 *   - atendido:   al cumplirse la duración se cierra, se registra el ingreso y se llama al siguiente.
 *
 * "No llegó" cancela el turno llamado sin ingreso y permite avanzar la cola. No hay temporizadores
 * en memoria: las horas guardadas en called_at y started_at permiten reanudar la fila tras un reinicio.
 */
class TurnQueueService
{
    public const OPEN = ['esperando', 'llamado', 'atendiendo'];

    public function __construct(private ClientNotifier $notifier, private AttendedServiceRecorder $recorder)
    {
    }

    public function graceMinutes(): int
    {
        return max(0, (int) config('notificaciones.turn_grace_minutes', 10));
    }

    public function durationMinutes(Turn $turn): int
    {
        $minutes = (int) ($turn->service?->duration_minutes ?: 0);

        return $minutes > 0 ? $minutes : max(1, (int) config('notificaciones.default_service_minutes', 30));
    }

    public function expectedStart(Turn $turn): Carbon
    {
        return ($turn->called_at ?? $turn->updated_at ?? now())->copy()->addMinutes($this->graceMinutes());
    }

    /**
     * Cierra los turnos que quedaron abiertos en jornadas anteriores.
     *
     * La cola del día solo ve la fecha de hoy, pero además se marca el estado de cierre para que el
     * historial y la página del cliente reflejen que la jornada terminó. Se llama desde el programador
     * y también en el primer acceso del día, así funciona aunque el servidor estuviera apagado a medianoche.
     */
    public function closePreviousDays(?Carbon $today = null): int
    {
        $today = ($today ?? now())->toDateString();
        $closed = 0;

        $dates = DB::table('turns')
            ->whereDate('turn_date', '<', $today)
            ->whereIn('status', self::OPEN)
            ->distinct()
            ->pluck('turn_date');

        foreach ($dates as $date) {
            $day = Carbon::parse($date);
            $closed += DB::table('turns')
                ->whereDate('turn_date', $day->toDateString())
                ->whereIn('status', self::OPEN)
                ->update([
                    'status' => 'cancelado',
                    'finished_at' => $day->copy()->endOfDay(),
                    'updated_at' => now(),
                ]);
        }

        return $closed;
    }

    /** Avanza la fila de todos los barberos que tienen turnos abiertos hoy. Lo ejecuta el programador cada minuto. */
    public function advanceAll(): void
    {
        $this->closePreviousDays();

        Turn::query()
            ->whereDate('turn_date', now()->toDateString())
            ->whereIn('status', self::OPEN)
            ->distinct()
            ->pluck('barber_id')
            ->each(fn ($barberId) => $this->advance((int) $barberId));
    }

    /**
     * Revisa la fila de un barbero y hace lo que corresponda según la hora: iniciar el servicio del cliente llamado,
     * finalizar el servicio que ya cumplió su tiempo, llamar al siguiente y avisar al que sigue.
     * Es seguro llamarlo muchas veces: bloquea la fila del barbero y los avisos no se duplican.
     */
    public function advance(int $barberId, ?Turn $cancel = null): void
    {
        $auto = (bool) config('notificaciones.auto_queue', true);

        $events = DB::transaction(function () use ($barberId, $auto, $cancel) {
            $barber = User::whereKey($barberId)->lockForUpdate()->first();
            if (! $barber) {
                return [];
            }

            if ($cancel) {
                $turn = Turn::whereKey($cancel->id)->where('barber_id', $barberId)->lockForUpdate()->firstOrFail();
                if (! in_array('cancelar', ClientBookingActions::actions($turn), true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Este turno ya no se puede cancelar.']);
                }
                $turn->update(['status' => 'cancelado', 'finished_at' => now()]);
                $this->notifier->turnCancelled($turn);
            }

            $now = now();
            $turns = $this->openTurns($barberId);
            $active = $turns->first(fn (Turn $t) => in_array($t->status, ['llamado', 'atendiendo'], true));
            $finishedPrevious = false;

            if ($auto && $active && $active->status === 'llamado' && $active->attendance_status === 'presente') {
                $active->update(['status' => 'atendiendo', 'started_at' => $active->started_at ?: $now]);
            }

            if ($auto && $active && $active->status === 'atendiendo' && ($active->attendance_status === 'presente' || $active->attendance_status === null)) {
                $startedAt = $active->started_at ?: $active->called_at ?: $active->updated_at;
                if ($now->gte($startedAt->copy()->addMinutes($this->durationMinutes($active)))) {
                    $active->update(['status' => 'atendido', 'finished_at' => $now]);
                    $this->recorder->sync($active, $active->payment_method);
                    $finished = $active;
                    $active = null;
                    $finishedPrevious = true;
                }
            }

            $waiting = $turns->filter(fn (Turn $t) => $t->status === 'esperando')->values();
            $events = isset($finished) ? [['finished', $finished, false]] : [];

            if ($auto && ! $active && $waiting->isNotEmpty() && $this->canCallNow($barber, $waiting->first(), $now)) {
                $next = $waiting->shift();
                $next->update([
                    'status' => 'llamado',
                    'called_at' => $now,
                    'attendance_status' => null,
                    'attendance_verified_at' => null,
                    'attendance_verified_by' => null,
                    'attendance_prompted_at' => null,
                    'started_at' => null,
                    'finished_at' => null,
                ]);
                $events[] = ['called', $next, $finishedPrevious];
                $active = $next;
            }

            if ($active && $waiting->isNotEmpty()) {
                $next = $waiting->first();
                if (! $this->hasTurnNextNotice($next)) {
                    $events[] = ['next', $next, false];
                }
            }

            return $events;
        });

        $this->dispatch($barberId, $events, true);
    }

    /** Botón "Llamar siguiente" del panel: sigue disponible, pero ya no es obligatorio. */
    public function callNextManually(User $barber): array
    {
        $result = DB::transaction(function () use ($barber) {
            $barber = User::whereKey($barber->id)->lockForUpdate()->firstOrFail();
            $turns = $this->openTurns($barber->id);

            if ($called = $turns->firstWhere('status', 'llamado')) {
                return [
                    'ok' => false,
                    'message' => "El turno #{$called->turn_number} ya está llamado.",
                    'events' => [],
                    'retry_turn_id' => $called->id,
                ];
            }

            $events = [];
            $active = $turns->firstWhere('status', 'atendiendo');
            if ($active) {
                if ($active->attendance_status !== 'presente' && $active->attendance_status !== null) {
                    return ['ok' => false, 'message' => 'El servicio no puede avanzar sin verificar la llegada del cliente.', 'events' => []];
                }

                $startedAt = $active->started_at ?: $active->called_at ?: now();
                if (now()->lt($startedAt->copy()->addMinutes($this->durationMinutes($active)))) {
                    return ['ok' => false, 'message' => 'El servicio actual todavía está en curso. La cola avanzará al cumplirse su duración.', 'events' => []];
                }

                $active->update(['status' => 'atendido', 'finished_at' => now()]);
                $this->recorder->sync($active, $active->payment_method);
                $events[] = ['finished', $active, false];
            }

            $next = $turns->firstWhere('status', 'esperando');
            if (! $next) {
                return ['ok' => $events !== [], 'message' => $events !== [] ? 'Servicio finalizado. No hay más turnos esperando.' : "No hay turnos esperando para {$barber->name}.", 'events' => $events];
            }

            if (! $this->canCallNow($barber, $next, now())) {
                return ['ok' => false, 'message' => 'El turno no cabe en el horario disponible del barbero en este momento.', 'events' => $events];
            }

            $next->update([
                'status' => 'llamado',
                'called_at' => now(),
                'attendance_status' => null,
                'attendance_verified_at' => null,
                'attendance_verified_by' => null,
                'attendance_prompted_at' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);
            $events[] = ['called', $next, $events !== []];
            if ($after = $turns->first(fn (Turn $t) => $t->id !== $next->id && $t->status === 'esperando')) {
                if (! $this->hasTurnNextNotice($after)) {
                    $events[] = ['next', $after, false];
                }
            }

            return ['ok' => true, 'message' => "Llamando al turno #{$next->turn_number} de {$next->client_name}. Ya se le avisó.", 'events' => $events];
        });

        if (! empty($result['retry_turn_id'])) {
            $called = Turn::with(['barber', 'service'])->find($result['retry_turn_id']);
            if (! $called) {
                return ['ok' => false, 'message' => 'El turno llamado ya no existe. Actualiza la página.'];
            }

            return $this->notifier->retryTurnCalled($called);
        }

        $this->dispatch($barber->id, $result['events']);

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /** En el momento del llamado se vuelven a comprobar apertura, pausas y cierre. */
    public function canCallNow(User $barber, Turn $turn, Carbon $now, bool $withGrace = true): bool
    {
        if (! $barber->active || $barber->attention_mode !== 'llegada' || ! $turn->turn_date?->isSameDay($now)) {
            return false;
        }
        $hours = app(BusinessHours::class);
        $window = $hours->window($now);
        $minutes = $this->durationMinutes($turn) + ($withGrace ? $this->graceMinutes() : 0);
        if (! $window || $now->lt($window['opening']) || $now->copy()->addMinutes($minutes)->gt($window['closing'])) {
            return false;
        }

        $busy = $hours->occupiedRanges($barber, $now->toDateString());

        return $hours->nextFreeStart($now, $minutes, $busy)->eq($now);
    }

    /**
     * Posición y horas estimadas de cada turno en espera de un barbero.
     *
     * @return array<int, array{ahead:int, call_at:Carbon, start_at:Carbon, end_at:Carbon}>  indexado por id de turno
     */
    public function estimates(int $barberId): array
    {
        return $this->walkQueue($barberId)[0];
    }

    /** Primer llamado posible al final de la fila, dejando espacio para llegada y servicio. */
    public function freeAt(int $barberId, int $minutes = 1, ?Carbon $now = null): Carbon
    {
        return $this->walkQueue($barberId, $minutes, $now)[1];
    }

    /** Hora aproximada de llegada del turno según la fila actual, o null si ya no está esperando hoy. */
    public function estimatedArrivalAt(Turn $turn): ?Carbon
    {
        if ($turn->status !== 'esperando' || ! $turn->turn_date?->isToday()) {
            return null;
        }

        return $this->estimates((int) $turn->barber_id)[$turn->id]['start_at'] ?? null;
    }

    /** @return array{0: array<int, array{ahead:int, call_at:Carbon, start_at:Carbon, end_at:Carbon}>, 1: Carbon, 2: list<array{0: Carbon, 1: Carbon}>} */
    private function walkQueue(int $barberId, int $minutes = 1, ?Carbon $now = null, ?array $fixed = null): array
    {
        $now ??= now();
        $hours = app(BusinessHours::class);
        $window = $hours->window($now);
        $barber = User::find($barberId);
        if (! $window || ! $barber?->active) {
            return [[], $now->copy()->addDay()->startOfDay(), []];
        }
        $busy = $fixed ?? $hours->occupiedRanges($barber, $now->toDateString());
        $ranges = [];
        $grace = $this->graceMinutes();
        $cursor = $now->lt($window['opening']) ? $window['opening']->copy() : $now->copy();
        $ahead = 0;
        $estimates = [];

        // Primero consumir el trabajo en curso. Una reactivación puede dejar en espera
        // un número anterior al del cliente que ya está en la silla.
        [$active, $waiting] = $this->openTurns($barberId, $now)->partition(fn (Turn $turn) => $turn->status !== 'esperando');
        foreach ($active as $turn) {
            $duration = $this->durationMinutes($turn);
            if ($turn->status === 'atendiendo') {
                $end = ($turn->started_at ?: $turn->called_at ?: $now)->copy()->addMinutes($duration);
            } else {
                $start = $this->expectedStart($turn)->max($cursor);
                $end = $hours->nextFreeStart($start, $duration, $busy)->addMinutes($duration);
            }
            if ($end->gt($now)) {
                $ranges[] = [$now->copy(), $end];
            }
            $cursor = $cursor->max($end);
            $ahead++;
        }
        foreach ($waiting as $turn) {
            $duration = $this->durationMinutes($turn);
            $callAt = $hours->nextFreeStart($cursor, $grace + $duration, $busy);
            $startAt = $callAt->copy()->addMinutes($grace);
            $endAt = $startAt->copy()->addMinutes($duration);
            if ($endAt->gt($window['closing'])) {
                // No saltar al siguiente ni anunciar una hora de atención fuera de jornada.
                return [$estimates, $endAt, $ranges];
            }
            $ranges[] = [$callAt, $endAt];
            $estimates[$turn->id] = ['ahead' => $ahead, 'call_at' => $callAt, 'start_at' => $startAt, 'end_at' => $endAt];
            $cursor = $endAt;
            $ahead++;
        }

        return [$estimates, $hours->nextFreeStart($cursor, $minutes, $busy), $ranges];
    }

    /**
     * Avisa a los clientes cuyo turno empieza dentro de la ventana (15 minutos por defecto) y, siempre,
     * programa/actualiza sus dos avisos de llegada (hora estimada de llegada y recordatorio 15 min antes).
     * Se recalcula en cada pasada, así que si la fila se mueve los avisos pendientes se actualizan.
     */
    public function remindUpcoming(?int $windowMinutes = null, ?int $barberId = null): int
    {
        $windowMinutes = $windowMinutes ?? (int) config('notificaciones.turn_reminder_minutes', 15);
        $now = now();
        $sent = 0;

        $barberIds = Turn::query()
            ->where('status', 'esperando')
            ->whereDate('turn_date', $now->toDateString())
            ->when($barberId, fn ($query) => $query->where('barber_id', $barberId))
            ->distinct()
            ->pluck('barber_id');

        foreach ($barberIds as $barberId) {
            $estimates = $this->estimates((int) $barberId);
            foreach ($this->openTurns((int) $barberId)->where('status', 'esperando') as $turn) {
                $estimate = $estimates[$turn->id] ?? null;
                if (! $estimate) {
                    $this->notifier->cancelPending($turn, [...ClientNotifier::ARRIVAL_TYPES, 'turn_reminder', 'turn_next']);
                    continue;
                }

                // Hora estimada de llegada = inicio estimado (llamado + margen de llegada), la misma que usa la fila.
                $this->notifier->scheduleTurnArrival($turn, $estimate['start_at']);

                $minutes = (int) floor($now->diffInMinutes($estimate['start_at'], false));

                if ($minutes < 1 || $minutes > $windowMinutes) {
                    // La fila se movió fuera de la ventana: el aviso pendiente con la hora vieja ya no aplica.
                    $this->notifier->cancelPending($turn, ['turn_reminder']);
                    continue;
                }

                $this->notifier->turnStartingSoon($turn, $estimate['start_at'], $minutes);
                $sent++;
            }
        }

        return $sent;
    }

    private function hasTurnNextNotice(Turn $turn): bool
    {
        return ClientNotification::query()
            ->where('notifiable_type', $turn->getMorphClass())
            ->where('notifiable_id', $turn->getKey())
            ->where('type', 'turn_next')
            ->whereIn('status', [
                ClientNotification::PENDING,
                ClientNotification::SENDING,
                ClientNotification::SENT,
            ])
            ->exists();
    }

    /**
     * Intervalos que ocupan los turnos abiertos del barbero en una fecha.
     * Hoy se calcula con la misma fila que usa la cola (margen de llegada + duración);
     * en otra fecha abierta se reserva el día completo por seguridad, porque el turno no tiene hora.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public function occupiedRanges(int $barberId, string $date, ?array $fixed = null): array
    {
        $day = Carbon::parse($date)->startOfDay();
        if (! $day->isToday()) {
            $open = Turn::where('barber_id', $barberId)->whereDate('turn_date', $date)
                ->whereIn('status', self::OPEN)->exists();

            return $open ? [[$day, $day->copy()->addDay()]] : [];
        }

        // La agenda y las estimaciones de la fila usan la misma proyección, incluso
        // si el barbero cambió de modalidad y todavía hay turnos abiertos.
        return $this->walkQueue($barberId, fixed: $fixed)[2];
    }

    private function openTurns(int $barberId, ?Carbon $at = null)
    {
        return Turn::query()
            ->with(['service', 'barber'])
            ->where('barber_id', $barberId)
            ->whereDate('turn_date', ($at ?? now())->toDateString())
            ->whereIn('status', self::OPEN)
            ->orderBy('turn_number')
            ->get();
    }

    /** Guarda y envía los avisos fuera de la transacción (no se hacen llamadas de red con la fila bloqueada). */
    private function dispatch(int $barberId, array $events, bool $automatic = false): void
    {
        if ($events !== []) {
            $estimates = $this->estimates($barberId);
            $url = route('turns.index', [], false);
            foreach ($events as [$kind, $turn, $afterPrevious]) {
                if ($kind === 'finished') {
                    // Al cliente: gracias por la visita. Al equipo: el turno se cerró solo al cumplirse su tiempo.
                    $this->notifier->serviceThanks($turn);
                    StaffNotification::record('turn_finished', "Turno #{$turn->turn_number} finalizado automáticamente", "{$turn->client_name}: llegada verificada y tiempo del servicio cumplido".($turn->sale_id ? '. Se registró el ingreso.' : '.'), $url, $barberId);
                } elseif ($kind === 'called') {
                    $this->notifier->turnCalled($turn, $afterPrevious);
                    if ($automatic) {
                        StaffNotification::record('turn_called', "Turno #{$turn->turn_number} llamado: {$turn->client_name}", 'Se le avisó que puede pasar. Tiene '.$this->graceMinutes().' minutos para llegar.', $url, $barberId);
                    }
                } elseif (isset($estimates[$turn->id])) {
                    $this->notifier->turnNext($turn, $estimates[$turn->id]['start_at']);
                }
            }

            // Si la fila se movió (finalizó antes un servicio, se canceló un turno, etc.), las horas
            // estimadas y los avisos pendientes de los que siguen en espera se recalculan de inmediato.
            $this->remindUpcoming(null, $barberId);
        }

        $this->notifier->flush();
    }
}

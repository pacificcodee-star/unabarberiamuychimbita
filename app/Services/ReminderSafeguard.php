<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\StaffNotification;
use App\Models\Turn;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Red de seguridad de avisos automáticos (citas y turnos).
 *
 * Se ejecuta en barberia:tick después de procesar la cola y:
 *  - reprograma recordatorios de citas activas que se hayan quedado sin programar;
 *  - avisa al equipo una sola vez si un cliente no tiene ningún canal para recibir avisos;
 *  - avisa al equipo una sola vez si un aviso relevante terminó fallido o vencido.
 */
class ReminderSafeguard
{
    public const ALERT_TYPE = 'reminder_attention';

    private const APPOINTMENT_TYPES = [
        'appt_booked',
        'appt_pending',
        'appt_confirmed',
        'appt_rescheduled',
        'appt_reactivated',
        ...ClientNotifier::REMINDER_TYPES,
    ];

    private const TURN_TYPES = [
        'turn_confirmed',
        'turn_called',
        'turn_next',
        'turn_reminder',
        ...ClientNotifier::ARRIVAL_TYPES,
    ];

    private const RECENT_NOTICE_TYPES = [
        'appt_booked',
        'appt_pending',
        'appt_confirmed',
        'appt_rescheduled',
        'appt_reactivated',
    ];

    public function __construct(private ClientNotifier $notifier) {}

    /** Revisa citas y turnos activos. Devuelve cuántas alertas nuevas dejó para el equipo. */
    public function run(): int
    {
        $now = now();
        $alerts = 0;

        $alerts += $this->auditAppointments($now);
        $alerts += $this->auditTurns($now);

        return $alerts;
    }

    private function auditAppointments(Carbon $now): int
    {
        $alerts = 0;
        $window = max(1, (int) config('notificaciones.unreachable_alert_minutes', 120));

        $appointments = Appointment::query()
            ->with(['barber', 'service'])
            ->withCount('pushSubscriptions')
            ->whereIn('status', ['pendiente', 'confirmada'])
            ->whereDate('appointment_date', '>=', $now->toDateString())
            ->whereDate('appointment_date', '<=', $now->copy()->addDays(30)->toDateString())
            ->orderBy('appointment_date')
            ->orderBy('appointment_time')
            ->get();

        foreach ($appointments as $appointment) {
            try {
                $start = $appointment->startsAt();
                if ($start->lte($now)) {
                    continue;
                }

                $alerts += $this->ensureAppointmentReminder($appointment, $now);
                $alerts += $this->failedNotifications(
                    $appointment,
                    self::APPOINTMENT_TYPES,
                    $start->format('YmdHi'),
                    'cita',
                    '/appointments'
                );

                if ($start->lte($now->copy()->addMinutes($window))) {
                    $alerts += $this->unreachable($appointment, 'cita', '/appointments');
                }
            } catch (Throwable $e) {
                Log::warning('guardia_avisos.cita_fallida', ['cita' => $appointment->id, 'error' => class_basename($e)]);
            }
        }

        return $alerts;
    }

    private function auditTurns(Carbon $now): int
    {
        $alerts = 0;

        $turns = Turn::query()
            ->with('barber')
            ->withCount('pushSubscriptions')
            ->whereDate('turn_date', $now->toDateString())
            ->whereIn('status', ['esperando', 'llamado'])
            ->orderBy('turn_number')
            ->get();

        foreach ($turns as $turn) {
            try {
                if ($turn->status === 'esperando' && ! $this->hasArrivalRows($turn)) {
                    $alerts += $this->alertOnce(
                        'turno-'.$turn->id.'-sin-aviso-llegada',
                        '/turns',
                        'Turno sin aviso de llegada: '.$this->subjectHeadline($turn),
                        $this->subjectSummary($turn).'. No tiene avisos de llegada programados. El sistema volverá a intentar programarlos en el siguiente minuto.',
                        $turn->barber_id ?: null
                    ) ? 1 : 0;
                }

                $alerts += $this->failedNotifications($turn, self::TURN_TYPES, null, 'turno', '/turns');
                $alerts += $this->unreachable($turn, 'turno', '/turns');
            } catch (Throwable $e) {
                Log::warning('guardia_avisos.turno_fallido', ['turno' => $turn->id, 'error' => class_basename($e)]);
            }
        }

        return $alerts;
    }

    private function ensureAppointmentReminder(Appointment $appointment, Carbon $now): int
    {
        $start = $appointment->startsAt();
        $stamp = $start->format('YmdHi');

        if ($this->hasCurrentReminder($appointment, $stamp)) {
            return 0;
        }

        if ($start->gt($now->copy()->addMinutes(5))) {
            $this->notifier->scheduleAppointmentReminders($appointment->fresh()->load(['barber', 'service']));

            if ($this->hasCurrentReminder($appointment, $stamp)) {
                return 0;
            }
        }

        if ($this->recentlyChangedAppointment($appointment, $now)) {
            return 0;
        }

        return $this->alertOnce(
            'cita-'.$appointment->id.'-sin-recordatorio',
            '/appointments',
            'Cita sin recordatorio programado: '.$this->subjectHeadline($appointment),
            $this->subjectSummary($appointment).'. No tiene un recordatorio programado y el mensaje de confirmación no es reciente. Revisa el teléfono o contacta al cliente.',
            $appointment->barber_id ?: null
        ) ? 1 : 0;
    }

    private function hasCurrentReminder(Appointment $appointment, string $stamp): bool
    {
        return $appointment->clientNotifications()
            ->whereIn('type', ClientNotifier::REMINDER_TYPES)
            ->where('dedupe_key', 'like', '%:'.$stamp.':%')
            ->exists();
    }

    private function recentlyChangedAppointment(Appointment $appointment, Carbon $now): bool
    {
        $since = $now->copy()->subMinutes(15);

        if ($appointment->created_at && $appointment->created_at->gte($since)) {
            return true;
        }
        if ($appointment->updated_at && $appointment->updated_at->gte($since)) {
            return true;
        }

        return $appointment->clientNotifications()
            ->whereIn('type', self::RECENT_NOTICE_TYPES)
            ->where('status', ClientNotification::SENT)
            ->where('created_at', '>=', $since)
            ->exists();
    }

    private function hasArrivalRows(Turn $turn): bool
    {
        return $turn->clientNotifications()
            ->whereIn('type', ClientNotifier::ARRIVAL_TYPES)
            ->exists();
    }

    private function unreachable(Appointment|Turn $subject, string $kind, string $path): int
    {
        $reason = $this->notifier->whatsAppBlockReason($subject);
        if ($reason === null) {
            return 0;
        }

        $pushAvailable = ($subject->push_subscriptions_count ?? 0) > 0;
        $label = $subject instanceof Appointment ? 'Cita' : 'Turno';
        $body = $this->subjectSummary($subject).'. WhatsApp no puede enviar el aviso: '.$reason
            .($pushAvailable
                ? ' El cliente tiene notificaciones push activas, pero no recibirá este aviso por WhatsApp.'
                : ' Tampoco tiene notificaciones push activas, así que no recibirá avisos automáticos.')
            .' Contacta al cliente o corrige el contacto/consentimiento.';

        return $this->alertOnce(
            $kind.'-'.$subject->id.'-sin-canal',
            $path,
            $label.' sin canal de aviso: '.$this->subjectHeadline($subject),
            $body,
            $subject->barber_id ?: null
        ) ? 1 : 0;
    }

    /** Avisos que terminaron fallidos o vencidos sin que otro canal haya entregado el mismo mensaje. */
    private function failedNotifications(Appointment|Turn $subject, array $types, ?string $stamp, string $kind, string $path): int
    {
        $rows = $subject->clientNotifications()
            ->whereIn('type', $types)
            ->orderBy('id')
            ->get();

        if ($stamp !== null) {
            $rows = $rows->filter(function (ClientNotification $notification) use ($stamp) {
                return ! in_array($notification->type, ClientNotifier::REMINDER_TYPES, true)
                    || str_contains((string) $notification->dedupe_key, ':'.$stamp.':');
            });
        }

        $realSent = $rows->filter(function (ClientNotification $notification) {
            return $notification->status === ClientNotification::SENT
                && ! str_starts_with((string) $notification->last_error, 'Incluido en el mensaje');
        });
        // Un envío exitoso por push no significa que WhatsApp haya entregado el llamado (y viceversa).
        // La recuperación se evalúa por canal para no ocultar fallos de WhatsApp detrás de un push exitoso.
        $lastSuccessfulByChannel = $realSent->groupBy('channel')
            ->map(fn ($channelRows) => (int) $channelRows->max('id'));
        $sentChannels = $realSent->mapWithKeys(fn (ClientNotification $n) => [
            $this->baseKey($n).':'.$n->channel => true,
        ]);

        $groups = $rows
            ->filter(function (ClientNotification $notification) use ($lastSuccessfulByChannel, $sentChannels) {
                if (! in_array($notification->status, [ClientNotification::FAILED, ClientNotification::EXPIRED], true)) {
                    return false;
                }
                if ($notification->channel === 'push' && $notification->status === ClientNotification::EXPIRED) {
                    // Un push sin dispositivos suscritos vence solo; si además no hay WhatsApp, lo cubre la alerta de canal.
                    return false;
                }

                $lastSuccessfulId = (int) ($lastSuccessfulByChannel[$notification->channel] ?? 0);
                $channelKey = $this->baseKey($notification).':'.$notification->channel;

                return $notification->id > $lastSuccessfulId
                    && ! isset($sentChannels[$channelKey]);
            })
            ->groupBy(fn (ClientNotification $notification) => $this->baseKey($notification));

        $alerts = 0;
        foreach ($groups as $base => $group) {
            $first = $group->first();
            $failed = $group->contains(fn (ClientNotification $n) => $n->status === ClientNotification::FAILED);
            $channels = $group->pluck('channel')->unique()
                ->map(fn ($channel) => $channel === 'whatsapp' ? 'WhatsApp' : 'push')
                ->implode(' y ');
            $error = trim((string) $group->pluck('last_error')->filter()->first());

            $body = $this->subjectSummary($subject).'. El aviso «'.$this->notificationLabel($first->type).'» por '.$channels
                .' '.($failed ? 'falló' : 'venció sin enviarse').'.'
                .($error !== '' ? ' Detalle: '.$error : '');

            $alerts += $this->alertOnce(
                $kind.'-'.$subject->id.'-aviso-'.substr(sha1((string) $base), 0, 10),
                $path,
                'Aviso no entregado: '.$this->subjectHeadline($subject),
                $body,
                $subject->barber_id ?: null
            ) ? 1 : 0;
        }

        return $alerts;
    }

    private function baseKey(ClientNotification $notification): string
    {
        return (string) preg_replace('/:(push|whatsapp)$/', '', (string) $notification->dedupe_key);
    }

    private function alertOnce(string $marker, string $path, string $title, string $body, ?int $barberId): bool
    {
        $url = $path.'?aviso='.$marker;

        if (StaffNotification::query()->where('type', self::ALERT_TYPE)->where('url', $url)->exists()) {
            return false;
        }

        StaffNotification::record(self::ALERT_TYPE, $title, $body, $url, $barberId);

        return true;
    }

    private function notificationLabel(string $type): string
    {
        return match (true) {
            str_starts_with($type, 'appt_reminder_') => 'Recordatorio de cita',
            $type === 'appt_booked' => 'Confirmación de cita',
            $type === 'appt_pending' => 'Solicitud de confirmación de cita',
            $type === 'appt_confirmed' => 'Confirmación de cita',
            $type === 'appt_rescheduled' => 'Reprogramación de cita',
            $type === 'appt_reactivated' => 'Reactivación de cita',
            $type === 'turn_confirmed' => 'Confirmación de turno',
            $type === 'turn_called' => 'Llamado de turno',
            $type === 'turn_next' => 'Aviso de turno siguiente',
            $type === 'turn_reminder' => 'Recordatorio de turno',
            $type === ClientNotifier::ARRIVAL_NOTICE => 'Aviso de llegada',
            $type === ClientNotifier::ARRIVAL_REMINDER => 'Recordatorio de llegada',
            default => $type,
        };
    }

    private function subjectHeadline(Appointment|Turn $subject): string
    {
        if ($subject instanceof Appointment) {
            return trim((string) $subject->client_name).' · '.$subject->startsAt()->format('g:i a');
        }

        return 'Turno #'.str_pad((string) $subject->turn_number, 3, '0', STR_PAD_LEFT)
            .' · '.trim((string) $subject->client_name);
    }

    private function subjectSummary(Appointment|Turn $subject): string
    {
        if ($subject instanceof Appointment) {
            $start = $subject->startsAt();

            return 'Cita de '.trim((string) $subject->client_name)
                .' el '.$start->copy()->locale('es')->translatedFormat('j \d\e F')
                .' a las '.$start->format('g:i a')
                .($subject->barber?->name ? ' con '.$subject->barber->name : '');
        }

        return 'Turno #'.str_pad((string) $subject->turn_number, 3, '0', STR_PAD_LEFT)
            .' de '.trim((string) $subject->client_name)
            .($subject->barber?->name ? ' con '.$subject->barber->name : '');
    }
}

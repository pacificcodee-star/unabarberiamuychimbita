<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\StaffNotification;
use App\Support\AttendanceConfirmation;
use App\Support\ReservationStatusHistory;
use Illuminate\Support\Facades\DB;

/**
 * Reglas automáticas de asistencia (corre cada minuto con barberia:tick):
 *
 *  1. Recordatorio enviado por WhatsApp y el cliente NO confirmó en 15 minutos
 *     → la cita se cancela y se le avisa por WhatsApp. Los turnos por llegada no se anulan
 *       por falta de respuesta a un recordatorio: se cancelan solo con la acción "No llegó".
 *  2. Al llegar la hora de un servicio abierto → se pide al administrador verificar la llegada.
 *  3. Cita con llegada verificada → al cumplirse la duración real queda "atendida", se registra
 *     el ingreso y se le envía el mensaje de gracias. Los turnos se cierran en TurnQueueService.
 *
 * Las citas agendadas faltando menos de 15 minutos se confirman solas (ClientNotifier::appointmentBooked).
 * Solo cuenta lo de hoy en adelante: nada de días anteriores se toca.
 */
class AttendanceAutomation
{
    public function __construct(
        private ClientNotifier $notifier,
        private TurnQueueService $queue,
        private AttendedServiceRecorder $recorder,
        private AttendanceVerificationService $verification,
    ) {
    }

    public function confirmMinutes(): int
    {
        return max(1, (int) config('notificaciones.confirm_window_minutes', 15));
    }

    /** @return array{cancelled:int, attended:int, prompted:int} */
    public function run(): array
    {
        $prompted = $this->verification->promptDue();
        $cancelled = $this->cancelUnconfirmed();
        $attended = $this->finishVerifiedAppointments();
        $this->notifier->flush();

        return ['cancelled' => $cancelled, 'attended' => $attended, 'prompted' => $prompted];
    }

    /** Regla 1: recordatorio de WhatsApp enviado hace 15 minutos o más y sin confirmación → cancelar. */
    public function cancelUnconfirmed(): int
    {
        $limit = now()->subMinutes($this->confirmMinutes());
        $count = 0;

        $reminders = ClientNotification::query()
            ->where('channel', 'whatsapp')
            ->where('status', ClientNotification::SENT)
            ->whereIn('type', ClientNotifier::REMINDER_TYPES)
            ->whereNotNull('sent_at')
            ->where('sent_at', '<=', $limit)
            ->where('sent_at', '>=', now()->subDay())
            ->orderBy('sent_at')
            ->get(['notifiable_type', 'notifiable_id', 'type'])
            ->unique(fn ($n) => $n->notifiable_type.':'.$n->notifiable_id);

        foreach ($reminders as $reminder) {
            $appointment = Appointment::with(['barber', 'service'])->find($reminder->notifiable_id);
            $count += $appointment && $this->cancelAppointment($appointment) ? 1 : 0;
        }

        return $count;
    }

    private function cancelAppointment(Appointment $appointment): bool
    {
        $updated = DB::transaction(function () use ($appointment) {
            $current = Appointment::whereKey($appointment->id)->lockForUpdate()->first();
            if (! $current || ! in_array($current->status, ['pendiente', 'confirmada'], true)
                || AttendanceConfirmation::confirmed($current)
                || $current->attendance_status !== null
                || $current->appointment_date->toDateString() < now()->toDateString()
                || $current->startsAt()->lte(now())) {
                return false;
            }
            return $current->update(['status' => 'cancelada']);
        });

        if (! $updated) {
            return false;
        }

        $appointment->refresh();
        $this->notifier->cancelledWithoutConfirmation($appointment, $this->confirmMinutes());

        StaffNotification::record(
            'client_cancelled',
            'Cita cancelada: el cliente no confirmó',
            ($appointment->client_name ?: $appointment->client_phone).' · '.$appointment->startsAt()->format('d/m h:i A')
                .'. No respondió el recordatorio en '.$this->confirmMinutes().' minutos.',
            route('appointments.index', ['date' => $appointment->appointment_date?->toDateString()], false),
            $appointment->barber_id,
        );

        return true;
    }

    /** Cita con llegada verificada cuyo tiempo real de servicio terminó → atendida + ingreso + gracias. */
    public function finishVerifiedAppointments(): int
    {
        $count = 0;

        $appointments = Appointment::query()
            ->with(['barber', 'service'])
            ->where('status', 'confirmada')
            ->where('attendance_status', 'presente')
            ->whereNotNull('started_at')
            ->whereDate('appointment_date', now()->toDateString())
            ->get();

        foreach ($appointments as $appointment) {
            $endsAt = $appointment->started_at->copy()->addMinutes($appointment->durationMinutes());

            if (now()->lt($endsAt)) {
                continue;
            }

            $done = DB::transaction(function () use ($appointment) {
                $current = Appointment::query()->lockForUpdate()->find($appointment->id);
                if (! $current || $current->status !== 'confirmada'
                    || $current->attendance_status !== 'presente'
                    || ! $current->started_at
                    || now()->lt($current->started_at->copy()->addMinutes($current->durationMinutes()))) {
                    return false;
                }

                $current->update(['status' => 'atendida', 'updated_at' => now()]);
                ReservationStatusHistory::record($current, 'confirmada');
                $this->recorder->sync($current, $current->payment_method);
                app(\App\Services\Surveys\SurveyService::class)->statusChanged($current, 'confirmada');

                return true;
            });

            if (! $done) {
                continue;
            }

            $appointment->refresh();
            $this->notifier->serviceThanks($appointment);

            StaffNotification::record(
                'appointment_finished',
                'Cita finalizada automáticamente: '.($appointment->client_name ?: $appointment->client_phone),
                'Llegada verificada y tiempo real del servicio cumplido'.($appointment->sale_id ? '. Se registró el ingreso.' : '.'),
                route('appointments.index', ['date' => $appointment->appointment_date?->toDateString()], false),
                $appointment->barber_id,
            );

            $count++;
        }

        return $count;
    }
}

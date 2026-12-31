<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\StaffNotification;
use App\Support\ReservationStatusHistory;
use Illuminate\Support\Facades\DB;

/**
 * Reglas automáticas de asistencia (corre cada minuto con barberia:tick):
 *
 *  1. Al llegar la hora de un servicio abierto → se pide al administrador verificar la llegada.
 *  2. Cita con llegada verificada → al cumplirse la duración real queda "atendida", se registra
 *     el ingreso y se le envía el mensaje de gracias. Los turnos se cierran en TurnQueueService.
 *
 * Ningún servicio se cancela solo por no responder un recordatorio: la cancelación por
 * ausencia la decide el equipo al verificar la llegada ("No llegó").
 * Las citas agendadas faltando menos de 15 minutos se confirman solas (ClientNotifier::appointmentBooked).
 * Solo cuenta lo de hoy en adelante: nada de días anteriores se toca.
 */
class AttendanceAutomation
{
    public function __construct(
        private ClientNotifier $notifier,
        private AttendedServiceRecorder $recorder,
        private AttendanceVerificationService $verification,
    ) {
    }

    /** @return array{cancelled:int, attended:int, prompted:int} */
    public function run(): array
    {
        $prompted = $this->verification->promptDue();
        $attended = $this->finishVerifiedAppointments();
        $this->notifier->flush();

        return ['cancelled' => 0, 'attended' => $attended, 'prompted' => $prompted];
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

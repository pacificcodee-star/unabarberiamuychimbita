<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\ClientNotification;
use App\Models\ConsentRecord;
use App\Models\SiteSetting;
use App\Models\Turn;
use App\Support\AppointmentMessages;
use App\Support\AttendanceConfirmation;
use App\Support\KeycapNumber;
use App\Support\SiteUrl;
use App\Support\TurnMessages;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Avisos a clientes (push + WhatsApp) asociados a un turno o a una cita, nunca a una cuenta.
 *
 * - queue*(): guarda el aviso en la tabla client_notifications (una fila por canal). No envía nada todavía,
 *   para no hacer llamadas de red dentro de transacciones de base de datos.
 * - flush(): envía de inmediato lo que se guardó en esta petición.
 * - processDue(): lo ejecuta el programador cada minuto; envía recordatorios cuya hora ya llegó y reintenta fallos.
 *
 * La columna única dedupe_key garantiza que un mismo aviso no se envíe dos veces.
 */
class ClientNotifier
{
    public const REMINDER_TYPES = ['appt_reminder_60', 'appt_reminder_15', 'appt_reminder_0', 'appt_reminder_30', 'appt_reminder_10', 'appt_reminder_5'];

    /** Avisos por WhatsApp que piden una respuesta del cliente (confirmar, cancelar…). */
    public const ANSWERABLE_TYPES = ['appt_booked', 'appt_pending', 'appt_reactivated', 'appt_rescheduled', 'turn_confirmed', 'turn_reminder', ...self::REMINDER_TYPES];

    /** Avisos de llegada del turno: hora estimada de llegada y recordatorio 15 minutos antes. */
    public const ARRIVAL_NOTICE = 'turn_arrival';
    public const ARRIVAL_REMINDER = 'turn_arrival_reminder';
    public const ARRIVAL_TYPES = [self::ARRIVAL_NOTICE, self::ARRIVAL_REMINDER];

    /**
     * Avisos operativos del turno en curso: se envían al teléfono válido aunque no se haya
     * marcado la casilla de avisos (turnos creados en el panel o en la web sin autorización).
     */
    public const OPERATIONAL_TURN_TYPES = ['turn_called', 'turn_next', 'turn_reminder', ...self::ARRIVAL_TYPES];

    /** @var int[] ids guardados en esta petición, pendientes de enviar con flush() */
    private array $queued = [];

    public function __construct(private PushSender $push, private WhatsAppService $whatsApp)
    {
    }

    // ---------------------------------------------------------------------------------------------
    // Turnos
    // ---------------------------------------------------------------------------------------------

    public function turnConfirmed(Turn $turn): void
    {
        $this->queue(
            $turn,
            'turn_confirmed',
            'Turno '.$this->number($turn).' confirmado',
            TurnMessages::confirmed($turn),
            ttlMinutes: (int) config('notificaciones.ttl_minutes.confirmation', 120),
        );
    }

    public function turnNext(Turn $turn, ?Carbon $estimatedArrival = null): void
    {
        $when = $estimatedArrival ? ' Hora aproximada: '.$this->time($estimatedArrival) : '';
        $stamp = $estimatedArrival ? $estimatedArrival->format('YmdHi') : '';

        // Si la hora estimada cambia, el aviso anterior pendiente se anula para no enviar una hora vieja.
        if ($stamp !== '') {
            $prefix = $turn->notificationKey().':turn_next:';
            ClientNotification::query()
                ->where('notifiable_type', $turn->getMorphClass())
                ->where('notifiable_id', $turn->getKey())
                ->where('type', 'turn_next')
                ->where('status', ClientNotification::PENDING)
                ->where('dedupe_key', 'not like', $prefix.$stamp.'%')
                ->update(['status' => ClientNotification::CANCELLED, 'updated_at' => now()]);
        }

        $this->queue(
            $turn,
            'turn_next',
            '¡Prepárate! Eres el siguiente',
            '¡Prepárate! Tu turno '.$this->number($turn).$this->withBarberAndService($turn).' está próximo. Eres el siguiente en ser atendido.'.$when,
            ttlMinutes: (int) config('notificaciones.ttl_minutes.turn_next', 30),
            stamp: $stamp,
        );
    }

    public function turnCalled(Turn $turn, bool $afterPreviousClient = true): void
    {
        $barber = $turn->barber?->name ?: 'El barbero';
        $grace = (int) config('notificaciones.turn_grace_minutes', 10);
        $reason = $afterPreviousClient ? "{$barber} ha terminado con el cliente anterior." : "{$barber} está disponible.";
        $deadline = ($turn->called_at ? $turn->called_at->copy() : now())->addMinutes($grace);
        $deadlineText = $grace > 0
            ? " Tienes {$grace} minutos para llegar (hasta las ".$this->time($deadline).")."
            : '';

        // El turno ya fue llamado: los avisos previos pendientes ya no aplican (el llamado los reemplaza).
        $this->cancelPending($turn, array_merge(self::ARRIVAL_TYPES, ['turn_reminder', 'turn_next']));

        $this->queue(
            $turn,
            'turn_called',
            '¡Llegó tu turno '.$this->number($turn).'!',
            "¡Llegó tu turno ".$this->number($turn)."! {$reason} Ya puedes acercarte para recibir tu servicio.".$deadlineText,
            ttlMinutes: (int) config('notificaciones.ttl_minutes.turn_called', 15),
        );
    }

    /**
     * Reintenta el aviso de llamado cuando el turno ya está en estado "llamado" pero WhatsApp no
     * confirmó el envío anterior. No repite mensajes que ya figuran como enviados y respeta
     * teléfono, baja explícita y contactos manuales no verificados.
     *
     * @return array{ok:bool,message:string}
     */
    public function retryTurnCalled(Turn $turn): array
    {
        $turn->loadMissing(['barber', 'service']);

        if ($reason = $this->whatsAppBlockReason($turn)) {
            return ['ok' => false, 'message' => 'No se puede enviar el llamado por WhatsApp: '.$reason];
        }

        if (! $this->whatsApp->isConfigured()) {
            return ['ok' => false, 'message' => 'WhatsApp no está configurado o no responde. Revisa la conexión de Evolution API.'];
        }

        $notification = $turn->clientNotifications()
            ->where('type', 'turn_called')
            ->where('channel', 'whatsapp')
            ->latest('id')
            ->first();

        if (! $notification) {
            $this->turnCalled($turn, false);
            $this->flush();
            $notification = $turn->clientNotifications()
                ->where('type', 'turn_called')
                ->where('channel', 'whatsapp')
                ->latest('id')
                ->first();
        } elseif ($notification->status === ClientNotification::SENT) {
            return ['ok' => false, 'message' => 'El turno #'.$turn->turn_number.' ya fue llamado y el aviso figura como enviado. Verifica la llegada del cliente.'];
        } elseif ($notification->status === ClientNotification::SENDING) {
            return ['ok' => false, 'message' => 'El aviso del turno #'.$turn->turn_number.' todavía está en proceso de envío.'];
        } else {
            $notification->update([
                'status' => ClientNotification::PENDING,
                'scheduled_for' => now(),
                'expires_at' => now()->addMinutes((int) config('notificaciones.ttl_minutes.turn_called', 15)),
                'attempts' => 0,
                'last_error' => null,
                'sent_at' => null,
            ]);
            $this->queued[] = $notification->id;
            $this->flush();
        }

        $notification?->refresh();

        if ($notification?->status === ClientNotification::SENT) {
            return ['ok' => true, 'message' => 'Se envió el llamado de nuevo al cliente del turno #'.$turn->turn_number.'.'];
        }

        return ['ok' => false, 'message' => 'WhatsApp no confirmó el envío del llamado del turno #'.$turn->turn_number.'. El aviso quedó pendiente para reintento automático.'];
    }

    /** Aviso 15 minutos antes del inicio estimado del turno (se recalcula si la fila se mueve). */
    public function turnStartingSoon(Turn $turn, Carbon $startAt, int $minutesBefore): void
    {
        $base = $turn->notificationKey().':turn_reminder';
        $stableKeys = [$base.':whatsapp', $base.':push'];

        // Un solo recordatorio por turno: los avisos viejos con la hora en la clave se anulan y
        // el pendiente se actualiza en su sitio si la fila se mueve.
        ClientNotification::query()
            ->where('notifiable_type', $turn->getMorphClass())
            ->where('notifiable_id', $turn->getKey())
            ->where('type', 'turn_reminder')
            ->where('status', ClientNotification::PENDING)
            ->whereNotIn('dedupe_key', $stableKeys)
            ->update(['status' => ClientNotification::CANCELLED, 'updated_at' => now()]);

        $existingPending = ClientNotification::query()
            ->whereIn('dedupe_key', $stableKeys)
            ->where('status', ClientNotification::PENDING)
            ->orderBy('scheduled_for')
            ->first();
        $at = $existingPending?->scheduled_for?->copy() ?? now();

        $body = '¡Hola'.($this->firstName($turn->client_name) !== '' ? ', '.$this->firstName($turn->client_name) : '')."!\n\n"
            .'Tu turno está próximo. Queremos que estés preparado para recibir tu servicio en '.$this->brand().'.'."\n\n"
            .'💈 *Turno:* '.$this->number($turn)."\n"
            .($turn->service ? '✂️ *Servicio:* '.$turn->service->name."\n" : '')
            .($turn->barber ? '💈 *Barbero:* '.$turn->barber->name."\n" : '')
            .'🕒 *Hora estimada de atención:* '.$this->time($startAt)."\n"
            .'⏳ *Tiempo aproximado:* '.max(1, $minutesBefore).' minutos.'."\n\n"
            .'Por favor mantente atento a tu WhatsApp. Este es un aviso previo; espera nuestro mensaje de llamado para acercarte.'."\n\n"
            .'¿Deseas conservar tu turno?'."\n\n"
            .KeycapNumber::format(1).' ✅ Sí, confirmaré mi asistencia.'."\n"
            .KeycapNumber::format(2).' ❌ Cancelar mi turno.'."\n"
            .KeycapNumber::format(3).' 💬 Necesito más información.';

        $this->queue($turn, 'turn_reminder', 'Tu turno está por comenzar', $body, $at, ttlMinutes: 15, refreshPending: true);
    }

    /** El cliente confirmó que desea recibir su turno y ya puede acercarse a la barbería. */
    public function turnArrivalConfirmed(Turn $turn): void
    {
        $this->queue(
            $turn,
            'turn_confirmed',
            'Turno '.$this->number($turn).' confirmado',
            '¡Excelente! Hemos registrado tu confirmación. Tu turno '.$this->number($turn).' continúa activo y ya puedes acercarte a nuestra barbería para recibir tu servicio.',
            ttlMinutes: (int) config('notificaciones.ttl_minutes.confirmation', 120),
            stamp: 'arrival',
        );
    }

    /**
     * Programa (o actualiza) los dos avisos automáticos de llegada del turno:
     *  1. turn_arrival: hora estimada de llegada, cuando el cliente debe empezar a acercarse.
     *  2. turn_arrival_reminder: exactamente N minutos (15 por defecto) antes de esa hora de llegada.
     *
     * Se llama en cada pasada del programador con la hora de llegada recalculada por TurnQueueService:
     * si la fila se mueve, los avisos pendientes se reprograman; lo ya enviado no se repite.
     */
    public function scheduleTurnArrival(Turn $turn, Carbon $arrivalAt): void
    {
        $now = now()->copy();
        $reminderMinutes = max(1, (int) config('notificaciones.turn_arrival_reminder_minutes', 15));
        $leadMinutes = max($reminderMinutes + 1, (int) config('notificaciones.turn_arrival_notice_minutes', 30));
        $expiresAt = $arrivalAt->copy()->addMinutes(max(1, (int) config('notificaciones.turn_arrival_ttl_minutes', 30)));

        $name = $this->firstName($turn->client_name);
        $greeting = $name !== '' ? ', '.$name : '';
        $brand = $this->brand();

        $noticeBody = 'Hola'.$greeting.'. ¡Tenemos buenas noticias! Tu turno en '.$brand.' se está acercando.'."\n\n"
            .'Tu hora estimada de llegada es a las '.$this->time($arrivalAt)."\n\n"
            .'Te recomendamos acercarte a la barbería para que podamos atenderte oportunamente.'."\n\n"
            .'¡Te esperamos!';
        $reminderBody = '¡Hola'.$greeting.'! Te recordamos que faltan '.$reminderMinutes.' minutos para tu hora recomendada de llegada a '.$brand.'.'."\n\n"
            .'Tu turno está próximo. Puedes comenzar a acercarte para que estés listo cuando llegue el momento de atenderte.'."\n\n"
            .'¡Te esperamos!';

        if ($this->validPhone($turn->client_phone) === '') {
            $this->recordSkippedArrival($turn, $now, $noticeBody, $reminderBody);

            return;
        }

        $reminderAt = $arrivalAt->copy()->subMinutes($reminderMinutes);
        $this->upsertArrival($turn, self::ARRIVAL_NOTICE, 'Tu turno se acerca', $noticeBody, $arrivalAt->copy()->subMinutes($leadMinutes), $expiresAt, $now);

        // Si el primer aviso salió después de la hora del recordatorio, el recordatorio ya no se manda.
        $notice = $this->arrivalRow($turn, self::ARRIVAL_NOTICE);
        if ($notice && $notice->status === ClientNotification::SENT && $notice->sent_at && $notice->sent_at->gt($reminderAt)) {
            $reminder = $this->arrivalRow($turn, self::ARRIVAL_REMINDER);
            if ($reminder && in_array($reminder->status, [ClientNotification::PENDING, ClientNotification::SENDING], true)) {
                $reminder->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'El primer aviso salió cuando ya había pasado la hora del recordatorio.']);
            }

            return;
        }

        $this->upsertArrival($turn, self::ARRIVAL_REMINDER, 'Faltan '.$reminderMinutes.' minutos para tu turno', $reminderBody, $reminderAt, $expiresAt, $now, skipIfPast: true);
    }

    private function upsertArrival(Turn $turn, string $type, string $title, string $body, Carbon $at, Carbon $expiresAt, Carbon $now, bool $skipIfPast = false): void
    {
        $key = $turn->notificationKey().':'.$type.':whatsapp';
        $existing = ClientNotification::where('dedupe_key', $key)->first();

        // Ya enviado, en envío o agotó sus reintentos: no se vuelve a programar ni se modifica.
        if ($existing && in_array($existing->status, [ClientNotification::SENDING, ClientNotification::SENT, ClientNotification::FAILED], true)) {
            return;
        }

        // La hora del aviso ya pasó antes de existir (p. ej. turno creado dentro de los últimos 15 min).
        if ($skipIfPast && $at->lt($now) && (! $existing || $existing->status !== ClientNotification::PENDING)) {
            return;
        }

        $title = Str::limit($title, 140, '');
        $url = $this->trackUrl($turn);

        if ($existing) {
            $scheduleChanged = ! $existing->scheduled_for || ! $existing->scheduled_for->equalTo($at);
            $existing->title = $title;
            $existing->body = $body;
            $existing->url = $url;
            $existing->scheduled_for = $at;
            $existing->expires_at = $expiresAt;
            if ($scheduleChanged) {
                $existing->attempts = 0;
                $existing->last_error = null;
            }
            if ($existing->status === ClientNotification::CANCELLED) {
                $existing->status = ClientNotification::PENDING;
                $existing->attempts = 0;
                $existing->last_error = null;
                $existing->sent_at = null;
            }
            if ($existing->isDirty()) {
                $existing->save();
            }

            return;
        }

        try {
            ClientNotification::create([
                'notifiable_type' => $turn->getMorphClass(),
                'notifiable_id' => $turn->getKey(),
                'type' => $type,
                'channel' => 'whatsapp',
                'title' => $title,
                'body' => $body,
                'url' => $url,
                'dedupe_key' => $key,
                'scheduled_for' => $at,
                'expires_at' => $expiresAt,
                'status' => ClientNotification::PENDING,
                'attempts' => 0,
                'last_error' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Otro proceso programó el mismo aviso al mismo tiempo: no se duplica.
        }
    }

    /**
     * Motivo por el cual el cliente no puede recibir avisos por WhatsApp, o null si sí puede.
     * Se usa para avisar al equipo cuando una cita o turno quedaría sin ningún canal de aviso.
     */
    public function whatsAppBlockReason(Model $subject): ?string
    {
        if ($subject instanceof Appointment || $subject instanceof Turn) {
            if ($this->isManualContact($subject)) {
                return 'El cliente escribe desde un chat con un teléfono escrito a mano, sin número verificado.';
            }
            if ($this->hasExplicitOptOut($subject)) {
                return 'El cliente pidió no recibir avisos por WhatsApp.';
            }
        }

        if ($this->validPhone($subject->client_phone ?? null) === '') {
            return filled($subject->client_phone ?? null)
                ? 'El teléfono registrado no es válido.'
                : 'No tiene teléfono registrado.';
        }

        return null;
    }

    /** Teléfono en dígitos con indicativo listo para WhatsApp, o '' si no es un número válido. */
    private function validPhone(?string $phone): string
    {
        $normalized = $this->whatsApp->normalizePhone((string) $phone);

        return preg_match('/\A[1-9][0-9]{7,14}\z/D', $normalized) === 1 ? $normalized : '';
    }

    /** Teléfono escrito a mano en el chat: no identifica al remitente ni recibe avisos a ese número. */
    private function isManualContact(Appointment|Turn $subject): bool
    {
        if (filled($subject->history_whatsapp_phone)) {
            return false;
        }

        return ConsentRecord::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('purpose', 'tratamiento_reserva')
            ->where('channel', 'whatsapp_manual')
            ->exists();
    }

    /** Baja explícita (BAJA/STOP): se respeta aunque la casilla de avisos no sea obligatoria. */
    private function hasExplicitOptOut(Appointment|Turn $subject): bool
    {
        if (filled($subject->whatsapp_opt_out_at)) {
            return true;
        }

        if ($subject->whatsapp_consent) {
            return false;
        }

        return ConsentRecord::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('purpose', 'avisos_whatsapp')
            ->whereNotNull('revoked_at')
            ->exists();
    }

    private function arrivalRow(Turn $turn, string $type): ?ClientNotification
    {
        return ClientNotification::where('dedupe_key', $turn->notificationKey().':'.$type.':whatsapp')->first();
    }

    /** Sin teléfono válido no hay envío: deja el motivo registrado (una sola vez) y omite los avisos. */
    private function recordSkippedArrival(Turn $turn, Carbon $now, string $noticeBody, string $reminderBody): void
    {
        $reason = 'Aviso de llegada omitido: el turno no tiene un teléfono válido.';
        $rows = [
            self::ARRIVAL_NOTICE => ['Tu turno se acerca', $noticeBody],
            self::ARRIVAL_REMINDER => ['Recordatorio de llegada', $reminderBody],
        ];

        foreach ($rows as $type => [$title, $body]) {
            $key = $turn->notificationKey().':'.$type.':whatsapp';
            $existing = ClientNotification::where('dedupe_key', $key)->first();

            if ($existing) {
                if (in_array($existing->status, [ClientNotification::PENDING, ClientNotification::SENDING], true)) {
                    $existing->update(['status' => ClientNotification::CANCELLED, 'last_error' => $reason]);
                }
                continue;
            }

            try {
                ClientNotification::create([
                    'notifiable_type' => $turn->getMorphClass(),
                    'notifiable_id' => $turn->getKey(),
                    'type' => $type,
                    'channel' => 'whatsapp',
                    'title' => $title,
                    'body' => $body,
                    'url' => $this->trackUrl($turn),
                    'dedupe_key' => $key,
                    'scheduled_for' => $now,
                    'expires_at' => $now,
                    'status' => ClientNotification::CANCELLED,
                    'attempts' => 0,
                    'last_error' => $reason,
                ]);
                Log::warning('Aviso de llegada omitido: el turno no tiene un teléfono válido', ['turno' => $turn->id, 'tipo' => $type]);
            } catch (UniqueConstraintViolationException) {
                // Ya quedó registrado por otro proceso.
            }
        }
    }

    /** Mensaje de agradecimiento cuando el servicio (cita o turno) quedó como atendido. Se envía una sola vez. */
    public function serviceThanks(Appointment|Turn $subject): void
    {
        if ($subject instanceof Turn) {
            $this->cancelPending($subject, self::ARRIVAL_TYPES);
        }
        $name = $this->firstName($subject->client_name);
        $url = SiteUrl::root();

        $body = '¡Gracias por tu visita'.($name !== '' ? ', '.$name : '').'! 💈'."\n\n"
            .'Fue un gusto atenderte en '.$this->brand().'. Esperamos que disfrutes tu nuevo estilo.'."\n\n"
            .'Cuando quieras volver, reserva aquí: '.$url."\n\n"
            .'¡Te esperamos pronto!';

        $this->queue(
            $subject,
            'service_thanks',
            '¡Gracias por tu visita!',
            $body,
            ttlMinutes: (int) config('notificaciones.ttl_minutes.change', 120),
        );
    }

    /** La cita o el turno se canceló solo porque el cliente no confirmó a tiempo tras el recordatorio. */
    public function cancelledWithoutConfirmation(Appointment|Turn $subject, int $minutes): void
    {
        $this->cancelPending($subject);
        $isTurn = $subject instanceof Turn;
        $name = $this->firstName($subject->client_name);
        $url = SiteUrl::root();

        $detail = $isTurn
            ? 'tu turno '.$this->number($subject)
            : 'tu cita '.$this->appointmentWhen($subject, lower: true);

        $body = 'Hola'.($name !== '' ? ', '.$name : '').'.'."\n\n"
            .'Como no recibimos tu confirmación en los '.$minutes.' minutos siguientes al recordatorio, '
            .$detail.' fue *cancelad'.($isTurn ? 'o' : 'a').'* para darle el espacio a otro cliente.'."\n\n"
            .'Si aún quieres atenderte, puedes '.($isTurn ? 'tomar un turno nuevo' : 'agendar otra cita').' aquí: '.$url."\n"
            .'o escribiéndonos por este chat.'."\n\n"
            .$this->brand();

        $this->queue(
            $subject,
            $isTurn ? 'turn_cancelled' : 'appt_cancelled',
            ($isTurn ? 'Turno' : 'Cita').' cancelad'.($isTurn ? 'o' : 'a').' por falta de confirmación',
            $body,
            ttlMinutes: (int) config('notificaciones.ttl_minutes.change', 120),
            stamp: 'sin-confirmar',
        );
    }

    /** Confirmación de cancelación de turno, la pida el cliente o la barbería. */
    public function turnCancelled(Turn $turn): void
    {
        if ($turn->status !== 'cancelado') {
            return;
        }

        $this->cancelPending($turn);
        $this->queue(
            $turn,
            'turn_cancelled',
            'Turno '.$this->number($turn).' cancelado',
            $this->cancellationBody($turn),
            ttlMinutes: (int) config('notificaciones.ttl_minutes.change', 120),
            stamp: ($turn->finished_at ?? now())->format('YmdHis'),
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Citas
    // ---------------------------------------------------------------------------------------------

    /** Confirmación inmediata + recordatorios (1 hora antes, 15 minutos antes y a la hora). */
    public function appointmentBooked(Appointment $appointment): void
    {
        $autoConfirmed = $this->autoConfirmIfSoon($appointment);

        if ($autoConfirmed) {
            // Agendada en el último cuarto de hora: queda confirmada sola, sin pregunta de confirmación.
            $title = '✅ Tu cita quedó confirmada';
            $body = AppointmentMessages::confirmed($appointment, automatic: true);
            $push = AppointmentMessages::short($appointment).'. Ya quedó confirmada.';
        } elseif ($appointment->status === 'confirmada') {
            // Agendada ya confirmada (p. ej. desde el panel): se envía directamente la confirmación completa.
            $title = '✅ Tu cita quedó confirmada';
            $body = AppointmentMessages::confirmed($appointment);
            $push = AppointmentMessages::short($appointment);
        } else {
            // Primero se pide confirmar; al confirmar llega el mensaje "¡Hola…! Tu cita quedó confirmada".
            $title = '📅 Confirma tu cita';
            $body = AppointmentMessages::confirmationRequest($appointment);
            $push = AppointmentMessages::short($appointment).'. Toca para confirmarla.';
        }

        $this->queue(
            $appointment,
            'appt_booked',
            $title,
            $body,
            ttlMinutes: (int) config('notificaciones.ttl_minutes.confirmation', 120),
            pushBody: $push,
        );
        $this->scheduleAppointmentReminders($appointment);
    }

    /**
     * Cita agendada faltando 15 minutos o menos (página, panel o bot): no hay tiempo para pedir
     * confirmación, así que queda confirmada sola. Devuelve true si se confirmó automáticamente.
     */
    public function autoConfirmIfSoon(Appointment $appointment): bool
    {
        $window = (int) config('notificaciones.confirm_window_minutes', 15);
        $minutesLeft = now()->diffInMinutes($appointment->startsAt(), false);

        if ($minutesLeft > $window || ! in_array($appointment->status, ['pendiente', 'confirmada'], true)) {
            return false;
        }

        if ($appointment->status !== 'confirmada') {
            $appointment->update(['status' => 'confirmada']);
        }
        AttendanceConfirmation::mark($appointment);

        return true;
    }

    /**
     * Llamar después de modificar una cita. $before = ['status' => ..., 'starts_at' => Carbon] con los valores anteriores.
     * Todo cambio de estado se le avisa al cliente por WhatsApp (si lo autorizó) y por push al navegador:
     * confirmada, pendiente otra vez, reprogramada, cancelada, reactivada o atendida.
     *
     * $by: 'client' (lo hizo el cliente en la página), 'staff' (panel) o 'bot' (el cliente por WhatsApp:
     * el bot ya le contestó en el chat, así que solo se manda el push para no repetir el mensaje).
     */
    public function appointmentChanged(Appointment $appointment, array $before, string $by = 'staff'): void
    {
        $appointment->loadMissing(['service', 'barber']);
        $from = $before['status'] ?? null;
        $to = $appointment->status;
        $active = in_array($to, ['pendiente', 'confirmada'], true);
        $wasActive = in_array($from, ['pendiente', 'confirmada'], true);
        $start = $appointment->startsAt();
        $moved = isset($before['starts_at']) && ! $start->equalTo($before['starts_at']);
        if (($by === 'staff' && $moved) || (in_array($to, ['pendiente', 'cancelada'], true) && $to !== $from)) {
            AttendanceConfirmation::forget($appointment);
            if ($appointment->attendance_status === null) {
                $appointment->forceFill([
                    'attendance_status' => null,
                    'attendance_verified_at' => null,
                    'attendance_verified_by' => null,
                    'attendance_prompted_at' => null,
                    'started_at' => null,
                ])->save();
            }
        }
        $ttl = (int) config('notificaciones.ttl_minutes.change', 120);
        $only = $by === 'bot' ? ['push'] : null;
        $stamp = now()->format('YmdHis');
        $short = AppointmentMessages::short($appointment); // resumen de una línea para el aviso del navegador

        if (! $active) {
            // Las invitaciones de encuesta están desactivadas; se conserva únicamente el agradecimiento por la visita.
            $this->cancelPending($appointment, except: ['survey_invite']);

            if ($to === 'cancelada' && $from !== 'cancelada') {
                $cancelStamp = ($appointment->updated_at ?? now())->format('YmdHis');
                $this->queue($appointment, 'appt_cancelled', 'Cita cancelada', $this->cancellationBody($appointment),
                    ttlMinutes: $ttl, stamp: $cancelStamp, only: $only, pushBody: $short.'. Si quieres, agenda otra cita.');
            } elseif ($to === 'atendida' && $from !== 'atendida') {
                $this->serviceThanks($appointment);
            }

            return;
        }

        if (! $wasActive) { // se reactivó una cita cancelada o atendida
            $this->scheduleAppointmentReminders($appointment);
            $this->queue($appointment, 'appt_reactivated', 'Tu cita fue reactivada', AppointmentMessages::reactivated($appointment),
                ttlMinutes: $ttl, stamp: $stamp, only: $only, pushBody: $short.($appointment->status === 'pendiente' ? '. Toca para confirmarla.' : ''));

            return;
        }

        if ($moved) {
            $this->cancelPending($appointment, self::REMINDER_TYPES);
            $this->scheduleAppointmentReminders($appointment);
            $this->queue($appointment, 'appt_rescheduled', '🔄 Tu cita fue reprogramada', AppointmentMessages::rescheduled($appointment),
                ttlMinutes: $ttl, stamp: $start->format('YmdHi'), only: $only, pushBody: 'Nuevo horario: '.$short);

            return;
        }

        if ($from === 'pendiente' && $to === 'confirmada') {
            $this->queue($appointment, 'appt_confirmed', '✅ Tu cita quedó confirmada',
                AppointmentMessages::confirmed($appointment, thanks: $by !== 'staff'),
                ttlMinutes: $ttl, stamp: $stamp, only: $only, pushBody: $short);
        } elseif ($from === 'confirmada' && $to === 'pendiente') {
            $this->queue($appointment, 'appt_pending', '📅 Confirma tu cita',
                AppointmentMessages::confirmationRequest($appointment, 'Tu cita en *'.$this->brand().'* quedó *pendiente de confirmación*.'),
                ttlMinutes: $ttl, stamp: $stamp, only: $only, pushBody: $short.'. Toca para confirmarla.');
        }
    }

    /**
     * $justConfirmed: el cliente acaba de confirmar en el chat (reserva por el bot): si la hora del
     * recordatorio ya pasó, no se le pregunta otra vez.
     */
    public function scheduleAppointmentReminders(Appointment $appointment, bool $justConfirmed = false): void
    {
        if (! in_array($appointment->status, ['pendiente', 'confirmada'], true)) {
            return;
        }

        $start = $appointment->startsAt();
        $barber = $appointment->barber?->name ?: 'tu barbero';
        $hour = $this->time($start);
        $date = $start->copy()->locale('es')->translatedFormat('l j \d\e F');
        $texts = [
            30 => [
                'Tu cita es en 30 minutos',
                "¡Hola".($this->firstName($appointment->client_name) !== '' ? ', '.$this->firstName($appointment->client_name) : '')."!\n\n"
                .'¡Tu cita está próxima! En 30 minutos te esperamos en '.$this->brand().'.'."\n\n"
                .(trim((string) $appointment->client_name) !== '' ? '👤 *Cliente:* '.trim((string) $appointment->client_name)."\n" : '')
                .'📅 *Fecha:* '.$date."\n"
                .'🕒 *Hora:* '.$hour."\n"
                .($appointment->service?->name ? '✂️ *Servicio:* '.$appointment->service->name."\n" : '')
                .'💈 *Barbero:* '.$barber."\n\n"
                .'Dirígete a la barbería 5 minutos antes para comenzar a tiempo.'."\n\n"
                .'Si necesitas cancelar o tienes alguna novedad, responde *CANCELAR* o escríbenos por este chat.'."\n\n"
                .'¡Estamos listos para atenderte! Te esperamos.',
            ],
        ];

        $normalScheduled = false;

        foreach ((array) config('notificaciones.appointment_reminders', [30 => 20]) as $minutesBefore => $ttl) {
            $at = $start->copy()->subMinutes((int) $minutesBefore);
            $early = false;
            $covered = false;
            if ($at->lte(now())) {
                // La hora del recordatorio ya pasó (cita agendada o movida sobre la hora). Con menos de 15 minutos
                // se confirmó sola; si el cliente ya confirmó (o lo acaba de hacer en el chat) no se le pregunta otra vez.
                if ($justConfirmed || now()->diffInMinutes($start, false) <= (int) config('notificaciones.confirm_window_minutes', 15) || AttendanceConfirmation::confirmed($appointment)) {
                    continue;
                }
                if ($appointment->status === 'confirmada') {
                    // Ya tiene confirmación o reprogramación con todos los datos: no se manda un recordatorio tardío aparte.
                    continue;
                }
                $at = now();
                $early = true;
                // Cita pendiente: quien llama (reserva, reprogramación o reactivación) manda en este mismo momento
                // un mensaje que ya pide responder SÍ. El recordatorio no sale aparte (eran dos mensajes a la vez);
                // queda registrado como enviado para que corran igual los 15 minutos para confirmar.
                $covered = true;
            } else {
                $normalScheduled = true;
            }
            [$title, $body] = $texts[$minutesBefore] ?? ['Recordatorio de tu cita', "Tu cita con {$barber} es a las {$hour}"];
            $left = (int) ceil(now()->diffInMinutes($start, false));
            if ($early && $left < (int) $minutesBefore) {
                // Enviado antes de tiempo: el texto dice los minutos que faltan de verdad.
                $title = str_replace($minutesBefore.' minutos', $left.' minutos', $title);
                $body = str_replace($minutesBefore.' minutos', $left.' minutos', $body);
            }
            $this->queue($appointment, 'appt_reminder_'.$minutesBefore, $title, $body, $at, (int) $ttl, $start->format('YmdHi'), covered: $covered);
        }

        if (! $normalScheduled) {
            // Cita agendada o movida con menos de 30 minutos: se programa un segundo aviso más cercano.
            $this->scheduleLateAppointmentReminder($appointment, $start);
        }
    }

    private function scheduleLateAppointmentReminder(Appointment $appointment, Carbon $start): void
    {
        $appointment->loadMissing(['service', 'barber']);
        $barber = $appointment->barber?->name ?: 'tu barbero';
        $hour = $this->time($start);
        $date = $start->copy()->locale('es')->translatedFormat('l j \d\e F');
        $firstName = $this->firstName($appointment->client_name);

        foreach ((array) config('notificaciones.appointment_late_reminders', [10 => 10, 5 => 5]) as $minutesBefore => $ttl) {
            $minutesBefore = (int) $minutesBefore;
            $at = $start->copy()->subMinutes($minutesBefore);
            if ($at->lte(now())) {
                continue;
            }

            $closing = $minutesBefore <= 5
                ? 'Dirígete ya a la barbería para llegar a tiempo.'
                : 'Dirígete a la barbería 5 minutos antes para comenzar a tiempo.';
            $title = 'Tu cita es en '.$minutesBefore.' minutos';
            $body = '¡Hola'.($firstName !== '' ? ', '.$firstName : '')."!\n\n"
                .'¡Tu cita está próxima! En '.$minutesBefore.' minutos te esperamos en '.$this->brand().".\n\n"
                .(trim((string) $appointment->client_name) !== '' ? '👤 *Cliente:* '.trim((string) $appointment->client_name)."\n" : '')
                .'📅 *Fecha:* '.$date."\n"
                .'🕒 *Hora:* '.$hour."\n"
                .($appointment->service?->name ? '✂️ *Servicio:* '.$appointment->service->name."\n" : '')
                .'💈 *Barbero:* '.$barber."\n\n"
                .$closing."\n\n"
                .'Si necesitas cancelar o tienes alguna novedad, responde *CANCELAR* o escríbenos por este chat.'."\n\n"
                .'¡Estamos listos para atenderte! Te esperamos.';

            $this->queue($appointment, 'appt_reminder_'.$minutesBefore, $title, $body, $at, (int) $ttl, $start->format('YmdHi'));

            return;
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Cola, envío y cancelación
    // ---------------------------------------------------------------------------------------------

    /**
     * Guarda el aviso (push siempre; WhatsApp cuando hay teléfono registrado, aunque la casilla
     * de avisos no se haya marcado). Respeta la baja explícita BAJA/STOP.
     * $stamp distingue avisos del mismo tipo que sí deben repetirse (p. ej. recordatorios tras reprogramar).
     * $covered: el contenido ya lo lleva otro mensaje enviado ahora mismo. Se registra como enviado
     * (cuenta para las reglas de asistencia) pero no se manda.
     */
    public function queue(Model $subject, string $type, string $title, string $body, ?Carbon $at = null, int $ttlMinutes = 60, string $stamp = '', ?string $url = null, ?array $only = null, ?string $pushBody = null, bool $covered = false, bool $refreshPending = false): void
    {
        $at = $at ?: now();
        $channels = ['push'];
        $isBooking = $subject instanceof Appointment || $subject instanceof Turn;
        $manual = $isBooking && $this->isManualContact($subject);
        $optedOut = $isBooking && $this->hasExplicitOptOut($subject);
        $operational = $subject instanceof Turn
            && in_array($type, self::OPERATIONAL_TURN_TYPES, true)
            && ! $manual;
        $surveyInvite = $type === 'survey_invite';
        $canWhatsApp = ! $manual && ! $optedOut
            && (! $surveyInvite || $subject->whatsapp_consent)
            && ($operational ? $this->validPhone($subject->client_phone) !== '' : filled($subject->client_phone));
        if ($canWhatsApp) {
            $channels[] = 'whatsapp';
        }
        if ($only !== null) {
            $channels = array_values(array_intersect($channels, $only)); // p. ej. solo push cuando el bot ya respondió
        }

        foreach ($channels as $channel) {
            $key = implode(':', array_filter([$subject->notificationKey(), $type, $stamp, $channel], fn ($part) => $part !== ''));
            $attributes = [
                'notifiable_type' => $subject->getMorphClass(),
                'notifiable_id' => $subject->getKey(),
                'type' => $type,
                'channel' => $channel,
                'title' => Str::limit($title, 140, ''),
                // WhatsApp lleva el mensaje completo; el aviso del navegador, un resumen corto y sin asteriscos.
                'body' => $channel === 'push' ? $this->pushSummary($pushBody ?? $body) : $body,
                'url' => $url ?? $this->trackUrl($subject),
                'scheduled_for' => $at,
                'expires_at' => $at->copy()->addMinutes(max(1, $ttlMinutes)),
                'status' => ClientNotification::PENDING,
                'attempts' => 0,
                'last_error' => null,
            ];
            if ($covered) {
                $attributes = array_merge($attributes, [
                    'status' => ClientNotification::SENT,
                    'sent_at' => now(),
                    'last_error' => 'Incluido en el mensaje enviado al mismo tiempo (no se mandó aparte).',
                ]);
            }

            try {
                $existing = ClientNotification::where('dedupe_key', $key)->first();
                if ($existing) {
                    if ($existing->status === ClientNotification::CANCELLED) {
                        $existing->update($attributes);
                        $row = $existing;
                    } elseif ($existing->status === ClientNotification::PENDING && $refreshPending) {
                        $refresh = $attributes;
                        unset($refresh['status'], $refresh['attempts'], $refresh['last_error']);
                        if (! $existing->scheduled_for || ! $existing->scheduled_for->equalTo($at)) {
                            $refresh['attempts'] = 0;
                            $refresh['last_error'] = null;
                        }
                        $existing->update($refresh);
                        $row = $existing;
                    } else {
                        // Ya existe: solo se reactiva si estaba cancelada (p. ej. la cita volvió a su hora original).
                        continue;
                    }
                } else {
                    $row = ClientNotification::create($attributes + ['dedupe_key' => $key]);
                }
                if ($at->lte(now()) && ! $covered) {
                    $this->queued[] = $row->id;
                }
            } catch (UniqueConstraintViolationException) {
                // Otro proceso guardó el mismo aviso al mismo tiempo: no se duplica.
            }
        }
    }

    /** Envía ahora los avisos inmediatos guardados en esta petición. Lo que falle lo reintenta el programador. */
    public function flush(): void
    {
        $ids = array_unique($this->queued);
        $this->queued = [];

        foreach ($ids as $id) {
            $this->deliverSafely(ClientNotification::find($id));
        }
    }

    /** Envía lo pendiente de un turno o cita (se usa cuando el cliente acaba de activar los avisos en un dispositivo). */
    public function deliverPendingFor(Model $subject): void
    {
        $subject->clientNotifications()
            ->where('status', ClientNotification::PENDING)
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->get()
            ->each(fn (ClientNotification $n) => $this->deliverSafely($n));
    }

    /** Tarea de cada minuto: caducidad, recuperación de envíos colgados y envío de todo lo que ya debe salir. */
    public function processDue(int $limit = 300): int
    {
        $now = now();

        ClientNotification::where('status', ClientNotification::PENDING)
            ->where('expires_at', '<', $now)
            ->update(['status' => ClientNotification::EXPIRED, 'updated_at' => $now]);

        // Si el servidor se apagó a mitad de un envío, el aviso vuelve a la cola.
        ClientNotification::where('status', ClientNotification::SENDING)
            ->where('updated_at', '<', $now->copy()->subMinutes(3))
            ->update(['status' => ClientNotification::PENDING, 'updated_at' => $now]);

        $due = ClientNotification::where('status', ClientNotification::PENDING)
            ->where('scheduled_for', '<=', $now)
            ->orderBy('scheduled_for')
            ->limit($limit)
            ->get();

        $sent = 0;
        foreach ($due as $notification) {
            $sent += $this->deliverSafely($notification) ? 1 : 0;
        }

        return $sent;
    }

    /** Cancela los avisos que aún no han salido (todos, o solo los tipos indicados). */
    public function cancelPending(Model $subject, ?array $types = null, array $except = []): void
    {
        $subject->clientNotifications()
            ->whereIn('status', [ClientNotification::PENDING, ClientNotification::SENDING])
            ->when($types, fn ($query) => $query->whereIn('type', $types))
            ->when($except, fn ($query) => $query->whereNotIn('type', $except))
            ->update(['status' => ClientNotification::CANCELLED, 'updated_at' => now()]);
    }

    private function deliverSafely(?ClientNotification $notification): bool
    {
        if (! $notification) {
            return false;
        }

        try {
            return $this->deliver($notification);
        } catch (Throwable $e) {
            Log::error('Aviso a cliente: error inesperado', ['id' => $notification->id, 'error' => $e->getMessage()]);
            ClientNotification::whereKey($notification->id)
                ->where('status', ClientNotification::SENDING)
                ->update(['status' => ClientNotification::PENDING, 'last_error' => Str::limit($e->getMessage(), 500)]);

            return false;
        }
    }

    private function deliver(ClientNotification $notification): bool
    {
        // "Reclamo" atómico: si dos procesos intentan enviar el mismo aviso, solo uno lo logra.
        $claimed = ClientNotification::whereKey($notification->id)
            ->where('status', ClientNotification::PENDING)
            ->update(['status' => ClientNotification::SENDING, 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $notification->refresh();

        // Las invitaciones de encuesta están desactivadas: también se bloquean las que ya
        // estaban pendientes antes de publicar este cambio, para que ninguna salga por WhatsApp o push.
        if ($notification->type === 'survey_invite') {
            $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'Envío de encuestas desactivado.']);

            return false;
        }

        $subject = $notification->notifiable;
        $subjectCancelled = $subject && in_array($subject->status, ['cancelado', 'cancelada'], true);
        $isCancellationNotice = in_array($notification->type, ['turn_cancelled', 'appt_cancelled'], true);

        if (! $subject || ($subjectCancelled && ! $isCancellationNotice)) {
            $notification->update(['status' => ClientNotification::CANCELLED]);

            return false;
        }

        if ($subject instanceof Appointment && in_array($notification->type, self::REMINDER_TYPES, true)) {
            if (! in_array($subject->status, ['pendiente', 'confirmada'], true)) {
                $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'La cita ya no está activa: recordatorio cancelado.']);

                return false;
            }

            if ($subject->startsAt()->lte(now())) {
                $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'La cita ya comenzó: recordatorio vencido.']);

                return false;
            }
        }

        if ($subject instanceof Turn && in_array($notification->type, array_merge(self::ARRIVAL_TYPES, ['turn_reminder', 'turn_next']), true)) {
            if ($subject->status !== 'esperando') {
                $reason = in_array($notification->type, self::ARRIVAL_TYPES, true)
                    ? 'El turno ya no está en espera: aviso de llegada cancelado.'
                    : 'El turno ya no está en espera: recordatorio cancelado.';
                $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => $reason]);

                return false;
            }

            if (! $subject->turn_date || ! $subject->turn_date->isSameDay(now())) {
                $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'El turno no corresponde a la fecha actual: aviso cancelado.']);

                return false;
            }

            if ($notification->type === self::ARRIVAL_REMINDER) {
                $notice = $this->arrivalRow($subject, self::ARRIVAL_NOTICE);
                if ($notice && $notice->status === ClientNotification::SENT && $notice->sent_at && $notice->sent_at->gt($notification->scheduled_for)) {
                    $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'El primer aviso salió cuando ya había pasado la hora del recordatorio.']);

                    return false;
                }
            }
        }

        if ($notification->expires_at && $notification->expires_at->isPast()) {
            $notification->update(['status' => ClientNotification::EXPIRED]);

            return false;
        }

        return $notification->channel === 'whatsapp'
            ? $this->deliverWhatsApp($notification, $subject)
            : $this->deliverPush($notification, $subject);
    }

    private function deliverPush(ClientNotification $notification, Model $subject): bool
    {
        $subscriptions = $subject->pushSubscriptions()->get();
        if ($subscriptions->isEmpty()) {
            // Aún no hay dispositivos: queda pendiente hasta que el cliente active los avisos o el aviso caduque.
            $notification->update(['status' => ClientNotification::PENDING]);

            return false;
        }

        $ttl = $notification->expires_at ? max(60, (int) now()->diffInSeconds($notification->expires_at, false)) : 600;
        $payload = [
            'title' => $notification->title,
            'body' => $this->plainText($notification->body), // el push no interpreta la negrita de WhatsApp
            'url' => $notification->url ?: '/',
            'tag' => preg_replace('/:push$/', '', $notification->dedupe_key),
        ];

        $delivered = 0;
        $remaining = 0;
        $error = null;
        foreach ($subscriptions as $subscription) {
            $result = $this->push->send($subscription, $payload, $ttl);
            if ($result['ok']) {
                $delivered++;
                $remaining++;
                $subscription->forceFill(['last_success_at' => now()])->save();
            } elseif ($result['gone']) {
                $subscription->delete(); // el cliente quitó el permiso o desinstaló: se limpia la suscripción inválida
            } else {
                $remaining++;
                $error = $result['error'];
            }
        }

        if ($delivered > 0) {
            $notification->update(['status' => ClientNotification::SENT, 'sent_at' => now(), 'last_error' => $error]);

            return true;
        }

        if ($remaining === 0) {
            $notification->update(['status' => ClientNotification::PENDING, 'last_error' => 'Las suscripciones del cliente ya no eran válidas.']);

            return false;
        }

        $this->registerFailure($notification, $error);

        return false;
    }

    private function deliverWhatsApp(ClientNotification $notification, Model $subject): bool
    {
        $isArrival = $subject instanceof Turn && in_array($notification->type, self::ARRIVAL_TYPES, true);
        $isOperational = $subject instanceof Turn && in_array($notification->type, self::OPERATIONAL_TURN_TYPES, true);

        if ($subject instanceof Appointment || $subject instanceof Turn) {
            if ($this->isManualContact($subject)) {
                $notification->update([
                    'status' => ClientNotification::CANCELLED,
                    'last_error' => 'Contacto escrito manualmente en el chat: no se envían avisos al teléfono sin verificar.',
                ]);

                return false;
            }
            if ($this->hasExplicitOptOut($subject)) {
                $notification->update([
                    'status' => ClientNotification::CANCELLED,
                    'last_error' => 'El cliente pidió no recibir avisos por WhatsApp.',
                ]);

                return false;
            }
        }

        if ($isOperational) {
            // Los avisos operativos del turno (llamado, próximo, recordatorio y llegada) se envían
            // al teléfono registrado siempre que sea válido, aunque la casilla de avisos no se haya marcado.
            if ($this->validPhone($subject->client_phone) === '') {
                $reason = $isArrival
                    ? 'Aviso de llegada omitido: el turno no tiene un teléfono válido.'
                    : 'Aviso del turno omitido: el turno no tiene un teléfono válido.';
                $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => $reason]);

                return false;
            }
        } elseif ($this->validPhone($subject->client_phone) === '') {
            $notification->update(['status' => ClientNotification::CANCELLED, 'last_error' => 'Sin teléfono válido.']);

            return false;
        }

        if (! $this->whatsApp->isConfigured()) {
            Log::info('WhatsApp (simulado, sin API configurada)', ['to' => \App\Support\Pii::phone($subject->client_phone), 'caracteres' => mb_strlen((string) $notification->body)]);
            $notification->update(['status' => ClientNotification::FAILED, 'last_error' => 'WhatsApp Business no está configurado.']);

            return false;
        }

        // Solo la Cloud API de Meta usa plantillas; con Evolution se manda el texto libre.
        $template = $this->whatsApp->usesTemplates() ? config('services.whatsapp.templates.'.$notification->type) : null;
        if ($template) {
            $ok = $this->whatsApp->sendTemplate($subject->client_phone, $template, [$subject->client_name, $notification->body]);
        } else {
            $this->paceWhatsApp((string) $subject->client_phone);
            $ok = $this->whatsApp->sendText($subject->client_phone, $notification->body);
        }

        if ($ok) {
            $notification->update(['status' => ClientNotification::SENT, 'sent_at' => now()]);
            $identity = $this->whatsApp->normalizePhone((string) $subject->client_phone);

            // Mensajes que el cliente contesta ("SÍ", "1️⃣", "CANCELAR"): su respuesta se lee contra este
            // mensaje, no contra un menú del bot que haya quedado abierto de antes. La confirmación del
            // turno abre su propio menú (volver, finalizar o cancelar el turno).
            if ($notification->type === 'turn_confirmed' && $subject instanceof Turn && ! str_contains((string) $notification->dedupe_key, ':arrival:')) {
                app(\App\Services\WhatsApp\WhatsappBotService::class)->rememberTurnConfirmation($identity, (int) $subject->id);
            } elseif (in_array($notification->type, self::ANSWERABLE_TYPES, true)) {
                app(\App\Services\WhatsApp\WhatsappBotService::class)->forgetConversation($identity);
            }

            return true;
        }

        $this->registerFailure($notification, 'WhatsApp rechazó el mensaje (revisa storage/logs/laravel.log).');

        return false;
    }

    /**
     * Deja el mismo espacio mínimo que la bandeja entre mensajes seguidos al mismo número.
     * Así el llamado no sale pegado a la confirmación y WhatsApp no lo deja esperando/perdido.
     */
    private function paceWhatsApp(string $phone): void
    {
        $gap = (int) config('services.evolution.send_gap_ms', 1200);
        $destination = $this->whatsApp->normalizePhone($phone);

        if ($gap <= 0 || $destination === '') {
            return;
        }

        $key = 'whatsapp:pace:'.hash('sha256', $destination);
        $last = (int) Cache::get($key, 0);
        $now = (int) (microtime(true) * 1000);

        if ($last > 0 && ($wait = $gap - ($now - $last)) > 0) {
            Sleep::usleep(min($wait, $gap) * 1000);
        }

        Cache::put($key, (int) (microtime(true) * 1000), now()->addMinutes(5));
    }

    private function registerFailure(ClientNotification $notification, ?string $error): void
    {
        $attempts = $notification->attempts + 1;
        $maxAttempts = (int) config('notificaciones.max_attempts', 3);
        if ($notification->channel === 'whatsapp'
            && $notification->notifiable_type === (new Turn)->getMorphClass()
            && in_array($notification->type, self::OPERATIONAL_TURN_TYPES, true)) {
            // Los avisos operativos del turno siguen reintentando mientras estén vigentes:
            // una caída breve de Evolution no puede dejar al cliente sin su llamado.
            $maxAttempts = max($maxAttempts, (int) config('notificaciones.operational_max_attempts', 10));
        }
        if ($notification->channel === 'whatsapp'
            && $notification->notifiable_type === (new Appointment)->getMorphClass()
            && in_array($notification->type, self::REMINDER_TYPES, true)) {
            // El recordatorio de cita tiene 20 minutos de vigencia: una caída temporal de Evolution
            // no debe agotar los 3 intentos generales en el primer minuto.
            $maxAttempts = max($maxAttempts, (int) config('notificaciones.reminder_max_attempts', 10));
        }
        $notification->update([
            'attempts' => $attempts,
            'status' => $attempts >= $maxAttempts ? ClientNotification::FAILED : ClientNotification::PENDING,
            'last_error' => Str::limit((string) $error, 500),
        ]);
        Log::warning('Aviso a cliente no entregado', ['id' => $notification->id, 'canal' => $notification->channel, 'intento' => $attempts, 'error' => $error]);
    }

    // ---------------------------------------------------------------------------------------------
    // Textos
    // ---------------------------------------------------------------------------------------------

    public function trackUrl(Model $subject): string
    {
        return route('track.show', [
            'type' => $subject instanceof Turn ? 'turno' : 'cita',
            'token' => $subject->public_token,
        ], false);
    }

    private function number(Turn $turn): string
    {
        return '#'.str_pad((string) $turn->turn_number, 3, '0', STR_PAD_LEFT);
    }

    private function withBarberAndService(Turn $turn): string
    {
        $text = $turn->barber?->name ? ' con '.$turn->barber->name : '';
        if ($turn->service?->name) {
            $text .= ' ('.$turn->service->name.')';
        }

        return $text;
    }

    private function appointmentWhen(Appointment $appointment, bool $lower = false): string
    {
        $text = Str::ucfirst('el '.$this->dateTime($appointment->startsAt()));
        if ($appointment->barber?->name) {
            $text .= ' con '.$appointment->barber->name;
        }
        if ($appointment->service?->name) {
            $text .= ' ('.$appointment->service->name.')';
        }

        return $lower ? Str::lcfirst($text) : $text;
    }

    private function dateTime(Carbon $moment): string
    {
        return $moment->copy()->locale('es')->translatedFormat('l j \d\e F').' a las '.$this->time($moment);
    }

    private function time(Carbon $moment): string
    {
        return $moment->format('g:i').' '.((int) $moment->format('G') >= 12 ? 'p. m.' : 'a. m.');
    }

    /** Cierra la frase sin duplicar el punto cuando ya termina en «p. m.» o «a. m.». */
    private function withDot(string $text): string
    {
        return str_ends_with($text, '.') ? $text : $text.'.';
    }

    /** Quita la negrita de WhatsApp (*texto*) para los canales que la muestran tal cual. */
    /**
     * Texto para la notificación del navegador o de la app: sin asteriscos, sin opciones de menú
     * ("1. Volver…" o "1️⃣ Volver…") ni enlaces sueltos, y en máximo 160 caracteres.
     */
    private function pushSummary(string $text): string
    {
        $lines = collect(preg_split('/\R/u', str_replace('*', '', $text)))
            ->map(fn ($line) => trim($line))
            ->filter(fn ($line) => $line !== ''
                && ! preg_match('/^\d+\.\s/u', $line)
                && ! preg_match('/^(?:[0-9]\x{FE0F}?\x{20E3}|🔟)/u', $line)
                && ! preg_match('~^https?://~u', $line));

        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $lines->take(2)->implode(' '))), 160, '…');
    }

    private function plainText(string $text): string
    {
        return (string) preg_replace('/\*{1,2}([^*\n]+)\*{1,2}/u', '$1', $text);
    }

    private function firstName(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? '' : explode(' ', $name)[0];
    }

    private function brand(): string
    {
        $settings = SiteSetting::currentData();

        return (string) ($settings['brand_name'] ?? config('app.name', 'la barbería'));
    }

    /**
     * Confirmación de cancelación (cita o turno) con los datos de la página:
     * fecha y hora de la reserva, el enlace oficial para volver a reservar, la marca y el eslogan.
     */
    private function cancellationBody(Appointment|Turn $subject): string
    {
        $settings = SiteSetting::currentData();
        $brand = (string) ($settings['brand_name'] ?? config('app.name', 'la barbería'));
        $tagline = trim((string) ($settings['tagline'] ?? ''));
        $url = SiteUrl::root();
        $isTurn = $subject instanceof Turn;

        $lines = [
            '*Confirmación de cancelación de '.($isTurn ? 'turno' : 'cita').'*',
            '',
            $isTurn
                ? 'Te informamos que tu turno ha sido cancelado correctamente.'
                : 'Te informamos que tu cita ha sido cancelada correctamente.',
            '',
        ];

        if ($isTurn) {
            $lines[] = '*Turno:* '.$this->number($subject);
            $lines[] = '*Fecha:* '.$subject->turn_date->copy()->locale('es')->translatedFormat('l j \d\e F');
        } else {
            $start = $subject->startsAt();
            $lines[] = '*Fecha:* '.$start->copy()->locale('es')->translatedFormat('l j \d\e F');
            $lines[] = '*Hora:* '.$this->time($start);
        }

        $lines[] = '';
        $lines[] = $isTurn
            ? 'Si deseas reservar un nuevo turno, puedes hacerlo fácilmente a través de nuestro sitio web oficial:'
            : 'Si deseas reservar una nueva cita, puedes hacerlo fácilmente a través de nuestro sitio web oficial:';
        $lines[] = '';
        $lines[] = '🌐 '.$url;
        $lines[] = '';
        $lines[] = 'Será un gusto atenderte nuevamente.';
        $lines[] = '';
        $lines[] = '*'.$brand.'*';
        if ($tagline !== '') {
            $lines[] = str_ends_with($tagline, '.') ? $tagline : $tagline.'.';
        }

        return implode("\n", $lines);
    }
}

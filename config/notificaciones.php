<?php

// Ajustes del sistema automático de turnos y de las notificaciones a clientes.
return [

    // Minutos que tiene el cliente para llegar después del aviso "puedes pasar".
    // Al cumplirse, empieza a correr el tiempo del servicio aunque el barbero no toque nada.
    'turn_grace_minutes' => (int) env('TURN_GRACE_MINUTES', 10),

    // Duración que se asume cuando el turno no tiene servicio o el servicio no tiene duración.
    'default_service_minutes' => (int) env('TURN_DEFAULT_SERVICE_MINUTES', 30),

    // Cada cuántos minutos se ofrecen horas de cita a partir de la apertura del día. Además de esa
    // grilla se ofrece siempre el primer minuto libre después de cada cita ya agendada.
    'appointment_slot_minutes' => (int) env('APPOINTMENT_SLOT_MINUTES', 30),

    // Activa o desactiva el avance automático de la fila (finalizar y llamar al siguiente sin botones).
    'auto_queue' => (bool) env('TURN_AUTO_QUEUE', true),

    // Recordatorios de citas: minutos antes de la hora => minutos de vigencia del aviso.
    'appointment_reminders' => [
        30 => 20,
    ],

    // Si la cita se agenda o mueve con menos de 30 minutos, se usa el primer respaldo cuya hora
    // todavía esté por venir: 10 minutos antes o, si ya pasó, 5 minutos antes.
    'appointment_late_reminders' => [
        10 => 10,
        5 => 5,
    ],

    // Minutos antes de la cita en que se avisa al equipo si el cliente no tiene ningún canal para recibir avisos.
    'unreachable_alert_minutes' => (int) env('UNREACHABLE_ALERT_MINUTES', 120),

    // Minutos antes del inicio estimado del turno en que se avisa al cliente.
    'turn_reminder_minutes' => (int) env('TURN_REMINDER_MINUTES', 15),

    // Avisos de llegada del turno: el primero sale 'turn_arrival_notice_minutes' antes de la hora
    // estimada de llegada y el recordatorio siempre 'turn_arrival_reminder_minutes' antes de esa hora.
    'turn_arrival_notice_minutes' => (int) env('TURN_ARRIVAL_NOTICE_MINUTES', 30),
    'turn_arrival_reminder_minutes' => (int) env('TURN_ARRIVAL_REMINDER_MINUTES', 15),
    'turn_arrival_ttl_minutes' => (int) env('TURN_ARRIVAL_TTL_MINUTES', 30),

    // Minutos que tiene el cliente para confirmar después del recordatorio por WhatsApp.
    // Si no confirma, la cita o el turno se cancela y se le avisa. Además, una cita agendada
    // faltando menos de este tiempo queda confirmada sola.
    'confirm_window_minutes' => (int) env('CONFIRM_WINDOW_MINUTES', 15),

    // Vigencia (minutos) de los avisos inmediatos. Pasado ese tiempo ya no se entregan.
    // Días después de la fecha de la cita o turno en que vence el enlace de seguimiento del cliente.
    'track_link_days' => (int) env('TRACK_LINK_DAYS', 30),

    'ttl_minutes' => [
        'confirmation' => 120,
        'turn_next' => 30,
        'turn_called' => 15,
        'change' => 120,
    ],

    // Reintentos máximos cuando el envío falla por un error temporal.
    'max_attempts' => 3,

    // Reintentos de los avisos operativos del turno por WhatsApp (llamado, próximo, recordatorio y llegada).
    'operational_max_attempts' => 10,

    // Reintentos del recordatorio de cita por WhatsApp mientras siga vigente.
    'reminder_max_attempts' => 10,
];

<?php

namespace App\Console\Commands;

use App\Services\AttendanceAutomation;
use App\Services\ClientNotifier;
use App\Services\ReminderSafeguard;
use App\Services\TurnQueueService;
use App\Services\WhatsApp\WhatsappBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessQueueAndNotifications extends Command
{
    protected $signature = 'barberia:tick';

    protected $description = 'Avanza la fila automática de turnos y envía los avisos y recordatorios que ya deben salir';

    public function handle(TurnQueueService $queue, ClientNotifier $notifier, AttendanceAutomation $attendance, WhatsappBotService $bot, ReminderSafeguard $safeguard): int
    {
        // Cada paso va aislado: si uno falla, los demás (sobre todo los avisos) siguen saliendo.
        $failed = 0;
        $step = function (string $name, callable $work, $fallback = null) use (&$failed) {
            $started = microtime(true);
            try {
                $result = $work();
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                Log::critical('tarea.paso_fallido', ['paso' => $name, 'error' => class_basename($e)]);

                return $fallback;
            }
            $ms = (int) ((microtime(true) - $started) * 1000);
            if ($ms > 20000) {
                Log::warning('tarea.paso_lento', ['paso' => $name, 'ms' => $ms]);
            }

            return $result;
        };

        $step('pausas_whatsapp', fn () => $bot->resumeUnansweredAdvisorChats());
        $closedDays = $step('cierre_dias_anteriores', fn () => $queue->closePreviousDays(), 0);
        $step('fila', fn () => $queue->advanceAll());
        $step('recordatorios_turnos', fn () => $queue->remindUpcoming());
        // Sin confirmar antes del inicio → cancelar; al iniciar → pedir verificación; con llegada verificada y servicio terminado → atendida.
        $result = $step('asistencia', fn () => $attendance->run(), ['cancelled' => 0, 'attended' => 0, 'prompted' => 0]);
        $step('encuestas', fn () => app(\App\Services\Surveys\SurveyService::class)->tick());
        $sent = $step('avisos', fn () => $notifier->processDue(), 0);
        // Red de seguridad: detecta clientes sin canal y avisos fallidos o vencidos para alertar al equipo.
        $alerts = $step('guardia_avisos', fn () => $safeguard->run(), 0);

        // Latido: /salud avisa si la tarea dejó de correr (scheduler o worker caído).
        Cache::put('salud:tick', now()->toIso8601String(), now()->addDay());

        $this->info('Fila revisada. Turnos cerrados de días anteriores: '.$closedDays.'. Canceladas sin confirmar: '.$result['cancelled'].'. Verificaciones solicitadas: '.$result['prompted'].'. Citas finalizadas: '.$result['attended'].'. Avisos enviados: '.$sent.'. Alertas de aviso: '.$alerts);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

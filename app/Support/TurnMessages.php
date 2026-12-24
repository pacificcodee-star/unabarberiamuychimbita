<?php

namespace App\Support;

use App\Models\Turn;
use App\Services\TurnQueueService;
use Carbon\Carbon;

final class TurnMessages
{
    public static function confirmed(Turn $turn, ?Carbon $arrivalAt = null): string
    {
        $turn->loadMissing(['barber', 'service']);
        $arrivalAt ??= app(TurnQueueService::class)->estimatedArrivalAt($turn);

        $number = '#'.str_pad((string) $turn->turn_number, 3, '0', STR_PAD_LEFT);
        $barber = $turn->barber?->name ?: 'tu barbero';

        $lines = [
            '✅ ¡Perfecto! Tu turno *'.$number.'* con *'.$barber.'* quedó registrado correctamente.',
            '',
        ];

        if ($turn->service?->name) {
            $lines[] = '✂️ Servicio: *'.$turn->service->name.'*';
            $lines[] = '';
        }

        if (trim((string) $turn->client_name) !== '') {
            $lines[] = '👤 Cliente: *'.trim((string) $turn->client_name).'*';
            $lines[] = '';
        }

        if ($arrivalAt) {
            $lines[] = '🕒 Hora aproximada: '.self::time($arrivalAt);
            $lines[] = '';
        }

        $lines[] = '📲 Recibirás por este chat el aviso cuando sea tu turno.';
        $lines[] = '';
        $lines[] = KeycapNumber::format(1).' 🏠 Volver al menú principal.';
        $lines[] = KeycapNumber::format(2).' 👋 Finalizar conversación.';
        $lines[] = KeycapNumber::format(3).' ❌ Cancelar mi turno.';

        return implode("\n", $lines);
    }

    private static function time(Carbon $moment): string
    {
        return $moment->format('g:i').' '.((int) $moment->format('G') >= 12 ? 'p. m.' : 'a. m.');
    }
}

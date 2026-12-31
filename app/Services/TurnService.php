<?php

namespace App\Services;

use App\Models\Service;
use App\Models\Turn;
use App\Models\User;
use App\Services\Pricing\PriceEngine;
use App\Services\WhatsApp\BookingMessenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TurnService
{
    public function __construct(private TurnQueueService $queue)
    {
    }

    /** $notify = false cuando el bot ya responde en el chat (evita mensajes duplicados). */
    public function createFor(User $barber, array $data, bool $notify = true, bool $advanceQueue = true): Turn
    {
        $turnDate = Carbon::parse($data['turn_date'] ?? now()->toDateString())->startOfDay();

        // Si el servidor estuvo apagado a medianoche, el primer turno del día también cierra la jornada anterior.
        $this->queue->closePreviousDays();

        $turn = DB::transaction(function () use ($barber, $data, $turnDate) {
            // Releer la modalidad, el catálogo y la fila tras adquirir el bloqueo.
            $barber = User::barbers()->whereKey($barber->id)->lockForUpdate()->first();
            if (! $barber || ! $barber->active || $barber->attention_mode !== 'llegada') {
                throw ValidationException::withMessages(['barber_id' => 'El barbero seleccionado no atiende por orden de llegada.']);
            }
            if (! $turnDate->isToday()) {
                throw ValidationException::withMessages(['turn_date' => 'Los turnos por orden de llegada solo se pueden pedir para hoy.']);
            }
            $date = $turnDate->toDateString();
            $service = isset($data['service_id']) ? Service::active()->find($data['service_id']) : null;
            if (isset($data['service_id']) && (! $service || ! $barber->offersService($service->id))) {
                throw ValidationException::withMessages(['service_id' => 'Este servicio ya no está disponible con el barbero seleccionado.']);
            }

            $fit = app(BusinessHours::class)->turnFit($barber, $service);
            if (! $fit['ok']) {
                throw ValidationException::withMessages(['barber_id' => $fit['message']]);
            }

            // Contador por fecha: la numeración reinicia sola cada día y no se repite aunque lleguen
            // varias solicitudes a la vez (la fila del contador queda bloqueada dentro de la transacción).
            DB::table('turn_sequences')->insertOrIgnore([
                'turn_date' => $date,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $lastSequence = (int) DB::table('turn_sequences')->where('turn_date', $date)->lockForUpdate()->value('last_number');
            $lastTurn = (int) Turn::query()->where('turn_date', $date)->max('turn_number');
            $nextNumber = max($lastSequence, $lastTurn) + 1;

            DB::table('turn_sequences')->where('turn_date', $date)->update([
                'last_number' => $nextNumber,
                'updated_at' => now(),
            ]);

            // El turno congela el precio del momento del registro (base + ajuste vigente).
            $pricing = $service ? app(PriceEngine::class)->priceFor($service) : null;

            return Turn::create([
                'barber_id' => $barber->id,
                'service_id' => $data['service_id'] ?? null,
                'service_price' => $pricing['final'] ?? null,
                'price_base' => $pricing['base'] ?? null,
                'price_percentage' => $pricing ? $pricing['adjustment']?->signedPercentage() : null,
                'price_adjustment_id' => $pricing['adjustment']?->id ?? null,
                'client_name' => $data['client_name'],
                'client_phone' => $data['client_phone'] ?? null,
                'history_whatsapp_phone' => $data['history_whatsapp_phone'] ?? null,
                'client_email' => $data['client_email'] ?? null,
                'whatsapp_consent' => (bool) ($data['whatsapp_consent'] ?? false),
                'payment_method' => $data['payment_method'] ?? null,
                'turn_date' => $date,
                'turn_number' => $nextNumber,
                'status' => 'esperando',
                'notes' => $data['notes'] ?? null,
            ]);
        });

        // Confirmación al cliente y, si el barbero está libre, se le llama de una vez (la fila avanza sola).
        $turn->load(['service', 'barber']);

        if ($notify) {
            app(ClientNotifier::class)->turnConfirmed($turn);
            app(BookingMessenger::class)->announceTurn($turn);
        }

        if (! $advanceQueue) {
            return $turn;
        }

        $this->queue->advance($barber->id);
        $this->queue->remindUpcoming(null, $barber->id);
        app(ClientNotifier::class)->flush();

        return $turn->refresh();
    }
}

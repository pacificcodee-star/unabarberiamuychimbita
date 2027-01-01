<?php

namespace App\Services\Pricing;

use App\Models\PriceAdjustment;
use App\Models\Service;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Motor centralizado de precios: todo el sistema (web, citas, turnos, bot, panel y
 * facturación) consulta aquí el precio efectivo de un servicio.
 *
 * El precio base del servicio queda intacto en la base de datos. El ajuste se calcula
 * siempre sobre ese precio base (nunca sobre un precio ya ajustado) y deja de aplicarse
 * solo cuando vence la vigencia o se desactiva el ajuste.
 */
class PriceEngine
{
    /** Ajuste activo y vigente que cubre al servicio en el momento dado. */
    public function adjustmentFor(Service $service, ?CarbonInterface $at = null): ?PriceAdjustment
    {
        $at ??= now();

        return PriceAdjustment::query()
            ->vigente($at)
            ->where(function ($query) use ($service) {
                $query->where('scope', 'todos')
                    ->orWhereHas('services', fn ($services) => $services->whereKey($service->id));
            })
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Precio efectivo de un servicio: base, porcentaje, final y ajuste aplicado.
     * Para citas se consulta con la fecha/hora programadas; para turnos y catálogo, con now().
     *
     * @return array{base: float, percentage: float, final: float, adjustment: ?PriceAdjustment}
     */
    public function priceFor(Service $service, ?CarbonInterface $at = null): array
    {
        // price_base existe cuando el modelo ya fue decorado para exhibición: siempre se calcula
        // sobre el base real, nunca sobre un precio ya ajustado (sin acumulación).
        $base = round((float) ($service->price_base ?? $service->price), 2);
        $adjustment = $this->adjustmentFor($service, $at);
        $percentage = $adjustment ? round((float) $adjustment->percentage, 2) : 0.0;

        return [
            'base' => $base,
            'percentage' => $percentage,
            'final' => $adjustment ? $this->apply($base, $adjustment) : $base,
            'adjustment' => $adjustment,
        ];
    }

    public function effectivePrice(Service $service, ?CarbonInterface $at = null): float
    {
        return $this->priceFor($service, $at)['final'];
    }

    /** Incremento o descuento sobre el precio base, en pesos colombianos con dos decimales. */
    public function apply(float $base, PriceAdjustment $adjustment): float
    {
        $percentage = round((float) $adjustment->percentage, 2);
        $factor = $adjustment->type === 'descuento' ? 1 - $percentage / 100 : 1 + $percentage / 100;

        return round($base * $factor, 2);
    }

    /**
     * Prepara una lista de servicios para mostrar: el atributo price pasa a ser el precio
     * efectivo y price_base conserva el original. Solo en memoria: estos modelos de
     * exhibición nunca se guardan (el precio base real no se toca).
     */
    public function decorate(iterable $services, ?CarbonInterface $at = null): iterable
    {
        foreach ($services as $service) {
            $price = $this->priceFor($service, $at);
            $service->setAttribute('price_base', $price['base']);
            $service->setAttribute('price_percentage', $price['percentage']);
            $service->setAttribute('price_adjustment_id', $price['adjustment']?->id);
            $service->setAttribute('price', $price['final']);
        }

        return $services;
    }

    /** Anuncio vigente para el canal pedido (web o whatsapp), o null si no hay. */
    public function currentAnnouncement(string $channel = 'web', ?CarbonInterface $at = null): ?PriceAdjustment
    {
        $column = $channel === 'whatsapp' ? 'announce_whatsapp' : 'announce_web';

        return PriceAdjustment::query()
            ->vigente($at ?? now())
            ->where($column, true)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Ajustes activos que se cruzan en el tiempo con este y comparten al menos un servicio.
     * Dos ajustes no pueden coincidir sobre un mismo servicio en el mismo intervalo.
     */
    public function conflicts(PriceAdjustment $adjustment): Collection
    {
        $serviceIds = $adjustment->scope === 'seleccionados'
            ? $adjustment->services->pluck('id')
            : collect();

        return PriceAdjustment::query()
            ->where('active', true)
            ->when($adjustment->exists, fn ($query) => $query->whereKeyNot($adjustment->id))
            ->where('starts_at', '<', $adjustment->ends_at)
            ->where('ends_at', '>', $adjustment->starts_at)
            ->where(function ($query) use ($adjustment, $serviceIds) {
                // Un ajuste sobre todos los servicios choca con cualquiera; uno selectivo,
                // solo con los que cubren alguno de sus servicios.
                if ($adjustment->scope === 'todos') {
                    return;
                }

                $query->where('scope', 'todos');
                if ($serviceIds->isNotEmpty()) {
                    $query->orWhereHas('services', fn ($services) => $services->whereIn('services.id', $serviceIds));
                }
            })
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Vista previa para el panel: precios originales y ajustados de los servicios cubiertos.
     *
     * @return list<array{service: Service, base: float, final: float}>
     */
    public function preview(PriceAdjustment $adjustment): array
    {
        $services = $adjustment->scope === 'todos'
            ? Service::query()->orderBy('name')->get()
            : $adjustment->services()->orderBy('name')->get();

        return $services->map(function (Service $service) use ($adjustment) {
            $base = round((float) $service->price, 2);

            return [
                'service' => $service,
                'base' => $base,
                'final' => $this->apply($base, $adjustment),
            ];
        })->all();
    }

    /** Servicios afectados en texto legible (anuncios web y WhatsApp). */
    public function affectedServicesLabel(PriceAdjustment $adjustment): string
    {
        if ($adjustment->scope === 'todos') {
            return 'Todos los servicios';
        }

        $names = $adjustment->services->pluck('name');

        return $names->isNotEmpty() ? $names->implode(', ') : 'Servicios seleccionados';
    }

    /** Bloque de anuncio compartido por la página web y el mensaje de bienvenida del bot. */
    public function announcementText(PriceAdjustment $adjustment): string
    {
        $title = trim((string) ($adjustment->announcement_title ?: $adjustment->name));
        $percent = rtrim(rtrim(number_format((float) $adjustment->percentage, 2, '.', ''), '0'), '.');
        $lines = [
            '📢 *'.$title.'*',
            '',
            ($adjustment->type === 'descuento' ? '🏷️ *Descuento del ' : '🔼 *Incremento del ').$percent.'%*',
        ];

        if (filled($adjustment->reason)) {
            $lines[] = '📝 *Motivo:* '.trim((string) $adjustment->reason);
        }
        if (filled($adjustment->announcement_body)) {
            $lines[] = '';
            $lines[] = trim((string) $adjustment->announcement_body);
        }

        $lines[] = '';
        $lines[] = '💈 *Servicios:* '.$this->affectedServicesLabel($adjustment);
        $lines[] = '🟢 *Apertura:* '.$adjustment->starts_at->format('d/m/Y h:i A');
        $lines[] = '🔴 *Cierre:* '.$adjustment->ends_at->format('d/m/Y h:i A');

        if (filled($adjustment->conditions)) {
            $lines[] = '📌 *Condiciones:* '.trim((string) $adjustment->conditions);
        }

        return implode("\n", $lines);
    }
}
<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Incremento o descuento temporal sobre el precio base de los servicios.
 * El precio base del servicio nunca se modifica: el motor de precios calcula
 * el precio efectivo mientras el ajuste está vigente y activo.
 */
class PriceAdjustment extends Model
{
    public const TYPES = [
        'incremento' => 'Incremento',
        'descuento' => 'Descuento',
    ];

    protected $fillable = [
        'name',
        'type',
        'percentage',
        'reason',
        'description',
        'scope',
        'starts_at',
        'ends_at',
        'announcement_title',
        'announcement_body',
        'conditions',
        'announce_web',
        'announce_whatsapp',
        'active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'announce_web' => 'boolean',
            'announce_whatsapp' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'price_adjustment_service');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(PriceAdjustmentLog::class)->latest('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Ajustes activos cuya vigencia cubre el momento dado (zona horaria de la app: America/Bogota). El fin es excluyente: finalizar con ends_at = ahora surte efecto de inmediato. */
    public function scopeVigente(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('active', true)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    public function isVigenteAt(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->active && $this->starts_at->lte($at) && $this->ends_at->gt($at);
    }

    public function covers(Service $service): bool
    {
        return $this->scope === 'todos'
            || $this->services->contains('id', $service->id);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }

    /** +10.00 / -15.00 según el tipo, para mostrar y calcular. */
    public function signedPercentage(): float
    {
        $value = round((float) $this->percentage, 2);

        return $this->type === 'descuento' ? -$value : $value;
    }

    public function statusLabel(): string
    {
        if (! $this->active) {
            return 'Desactivado';
        }
        if (now()->lt($this->starts_at)) {
            return 'Programado';
        }
        if (now()->gte($this->ends_at)) {
            return 'Finalizado';
        }

        return 'Vigente';
    }

    public function log(string $action, ?User $user, array $changes = []): void
    {
        $this->logs()->create([
            'user_id' => $user?->id,
            'action' => $action,
            'changes' => $changes,
        ]);
    }
}
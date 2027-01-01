<?php

namespace App\Http\Controllers;

use App\Models\PriceAdjustment;
use App\Models\Service;
use App\Services\Pricing\PriceEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestión de precios: incrementos y descuentos temporales sobre el precio base.
 * Solo administradores. Cada cambio queda auditado (quién, cuándo, valores anteriores y nuevos).
 */
class PriceAdjustmentController extends Controller
{
    public function __construct(private readonly PriceEngine $engine) {}

    public function index(Request $request)
    {
        $adjustments = PriceAdjustment::query()
            ->with('services')
            ->when($request->filled('search'), fn ($query) => $query->where('name', 'like', '%'.$request->input('search').'%'))
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        return view('prices.index', [
            'adjustments' => $adjustments,
            'current' => $this->engine->currentAnnouncement('web'),
        ]);
    }

    public function create()
    {
        return view('prices.create', [
            'adjustment' => new PriceAdjustment([
                'type' => 'descuento',
                'scope' => 'todos',
                'percentage' => 10,
                'announce_web' => true,
                'announce_whatsapp' => true,
                'active' => true,
                'starts_at' => now(),
                'ends_at' => now()->addWeek(),
            ]),
            'services' => Service::query()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $adjustment = new PriceAdjustment($data);
        $adjustment->created_by = $request->user()->id;
        $this->assertNoConflicts($adjustment, $data['service_ids'] ?? []);

        $adjustment->save();
        $adjustment->services()->sync($data['service_ids'] ?? []);
        $adjustment->log('crear', $request->user(), ['new' => $this->auditValues($adjustment)]);

        return redirect()
            ->route('prices.index')
            ->with('success', 'Ajuste de precios "'.$adjustment->name.'" creado correctamente.');
    }

    public function edit(PriceAdjustment $priceAdjustment)
    {
        return view('prices.edit', [
            'adjustment' => $priceAdjustment->load('services'),
            'services' => Service::query()->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, PriceAdjustment $priceAdjustment): RedirectResponse
    {
        $data = $this->validatedData($request);
        $before = $this->auditValues($priceAdjustment);

        $candidate = clone $priceAdjustment;
        $candidate->fill($data);
        $candidate->setRelation('services', Service::query()->whereKey($data['service_ids'] ?? [])->get());
        $this->assertNoConflicts($candidate, $data['service_ids'] ?? []);

        $priceAdjustment->fill($data)->save();
        $priceAdjustment->services()->sync($data['service_ids'] ?? []);
        $priceAdjustment->log('editar', $request->user(), [
            'old' => $before,
            'new' => $this->auditValues($priceAdjustment->refresh()),
        ]);

        return redirect()
            ->route('prices.index')
            ->with('success', 'Ajuste "'.$priceAdjustment->name.'" actualizado correctamente.');
    }

    /** Elimina el ajuste. Si estaba vigente, los precios vuelven de inmediato a su valor base; las reservas ya confirmadas conservan su precio. */
    public function destroy(PriceAdjustment $priceAdjustment): RedirectResponse
    {
        $name = $priceAdjustment->name;
        $priceAdjustment->delete();

        return redirect()
            ->route('prices.index')
            ->with('success', 'Ajuste "'.$name.'" eliminado correctamente.');
    }

    /** Activa o desactiva el ajuste sin borrar nada. Al reactivar se vuelven a comprobar los conflictos. */
    public function toggle(Request $request, PriceAdjustment $priceAdjustment): RedirectResponse
    {
        $activating = ! $priceAdjustment->active;

        if ($activating) {
            $priceAdjustment->load('services');
            $this->assertNoConflicts($priceAdjustment, $priceAdjustment->services->pluck('id')->all());
        }

        $priceAdjustment->update(['active' => $activating]);
        $priceAdjustment->log($activating ? 'activar' : 'desactivar', $request->user(), [
            'old' => ['active' => ! $activating],
            'new' => ['active' => $activating],
        ]);

        return back()->with('success', $activating
            ? 'Ajuste "'.$priceAdjustment->name.'" activado.'
            : 'Ajuste "'.$priceAdjustment->name.'" desactivado: los precios vuelven a su valor normal.');
    }

    /** Duplica el ajuste como borrador desactivado, listo para editar y programar. */
    public function duplicate(Request $request, PriceAdjustment $priceAdjustment): RedirectResponse
    {
        $copy = $priceAdjustment->replicate();
        $copy->name = 'Copia de '.$priceAdjustment->name;
        $copy->active = false;
        $copy->created_by = $request->user()->id;
        $copy->save();
        $copy->services()->sync($priceAdjustment->services->pluck('id'));
        $copy->log('duplicar', $request->user(), ['from' => $priceAdjustment->id, 'new' => $this->auditValues($copy)]);

        return redirect()
            ->route('prices.edit', $copy)
            ->with('success', 'Ajuste duplicado como borrador desactivado. Edítalo y actívalo cuando quieras.');
    }

    /** Finaliza anticipadamente un ajuste vigente: los precios regresan de inmediato a la normalidad. */
    public function end(Request $request, PriceAdjustment $priceAdjustment): RedirectResponse
    {
        if (! $priceAdjustment->isVigenteAt()) {
            return back()->with('error', 'Solo se puede finalizar anticipadamente un ajuste vigente.');
        }

        $before = $priceAdjustment->ends_at->toDateTimeString();
        $priceAdjustment->update(['ends_at' => now()]);
        $priceAdjustment->log('finalizar', $request->user(), [
            'old' => ['ends_at' => $before],
            'new' => ['ends_at' => $priceAdjustment->ends_at->toDateTimeString()],
        ]);

        return back()->with('success', 'Ajuste "'.$priceAdjustment->name.'" finalizado. Los precios volvieron a su valor normal.');
    }

    /** Precios originales y ajustados antes de publicar (o para revisar un ajuste existente). */
    public function preview(PriceAdjustment $priceAdjustment)
    {
        return view('prices.preview', [
            'adjustment' => $priceAdjustment->load('services'),
            'rows' => $this->engine->preview($priceAdjustment),
        ]);
    }

    public function logs(PriceAdjustment $priceAdjustment)
    {
        return view('prices.logs', [
            'adjustment' => $priceAdjustment,
            'logs' => $priceAdjustment->logs()->with('user')->paginate(30),
        ]);
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_keys(PriceAdjustment::TYPES))],
            'percentage' => ['required', 'numeric', 'min:0.01', 'max:'.($request->input('type') === 'descuento' ? 100 : 1000)],
            'reason' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'scope' => ['required', Rule::in(['todos', 'seleccionados'])],
            'service_ids' => ['required_if:scope,seleccionados', 'array'],
            'service_ids.*' => ['integer', Rule::exists('services', 'id')],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'announcement_title' => ['nullable', 'string', 'max:160'],
            'announcement_body' => ['nullable', 'string', 'max:2000'],
            'conditions' => ['nullable', 'string', 'max:1000'],
        ], [
            'percentage.max' => 'Un descuento no puede pasar del 100 % ni un incremento del 1000 %.',
            'service_ids.required_if' => 'Selecciona al menos un servicio cuando el ajuste no aplica a todos.',
            'ends_at.after' => 'La fecha de finalización debe ser posterior a la de inicio.',
        ]);

        $data['announce_web'] = $request->boolean('announce_web');
        $data['announce_whatsapp'] = $request->boolean('announce_whatsapp');
        $data['active'] = $request->boolean('active', true);
        $data['percentage'] = round((float) $data['percentage'], 2);

        return $data;
    }

    /** Dos ajustes activos no pueden coincidir sobre un mismo servicio en el mismo intervalo. */
    private function assertNoConflicts(PriceAdjustment $adjustment, array $serviceIds): void
    {
        if ($adjustment->scope === 'seleccionados') {
            $adjustment->setRelation('services', Service::query()->whereKey($serviceIds)->get());
        }

        $conflicts = $this->engine->conflicts($adjustment);
        if ($conflicts->isNotEmpty()) {
            throw ValidationException::withMessages([
                'starts_at' => 'Ya existe un ajuste activo que coincide en fechas y servicios: '
                    .$conflicts->pluck('name')->implode(', ').'. Ajusta las fechas o los servicios.',
            ]);
        }
    }

    private function auditValues(PriceAdjustment $adjustment): array
    {
        return [
            'name' => $adjustment->name,
            'type' => $adjustment->type,
            'percentage' => (string) $adjustment->percentage,
            'reason' => $adjustment->reason,
            'scope' => $adjustment->scope,
            'service_ids' => $adjustment->relationLoaded('services') ? $adjustment->services->pluck('id')->all() : null,
            'starts_at' => $adjustment->starts_at?->toDateTimeString(),
            'ends_at' => $adjustment->ends_at?->toDateTimeString(),
            'announce_web' => (bool) $adjustment->announce_web,
            'announce_whatsapp' => (bool) $adjustment->announce_whatsapp,
            'active' => (bool) $adjustment->active,
        ];
    }
}
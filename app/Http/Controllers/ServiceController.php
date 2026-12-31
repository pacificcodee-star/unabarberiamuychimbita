<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\Turn;
use App\Rules\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServiceController extends Controller
{
    public function index(Request $request)
    {
        $query = Service::query()->orderBy('name');

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->input('search').'%');
        }

        $services = $query->paginate(12)->withQueryString();
        // El listado muestra el precio efectivo de hoy; el precio base real queda intacto.
        app(\App\Services\Pricing\PriceEngine::class)->decorate($services->getCollection());

        // Cuántas veces se ha realizado cada servicio y cuánto ha dejado (todo el tiempo), igual que en Informes.
        $stats = \App\Models\SaleItem::query()
            ->whereIn('service_id', $services->pluck('id'))
            ->groupBy('service_id')
            ->select('service_id', \Illuminate\Support\Facades\DB::raw('SUM(quantity) as qty'), \Illuminate\Support\Facades\DB::raw('SUM(subtotal) as total'))
            ->get()
            ->keyBy('service_id');

        return view('services.index', compact('services', 'stats'));
    }

    public function create()
    {
        return view('services.create');
    }

    public function store(Request $request)
    {
        $data = $this->validatedData($request);
        $data['active'] = $request->boolean('active', true);
        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('services', 'public');
        }
        unset($data['image']);

        Service::create($data);

        return redirect()
            ->route('services.index')
            ->with('success', 'Servicio creado correctamente.');
    }

    public function edit(Service $service)
    {
        return view('services.edit', compact('service'));
    }

    public function update(Request $request, Service $service)
    {
        $data = $this->validatedData($request);
        $data['active'] = $request->boolean('active');

        // La duración es parte de la ocupación real de cada cita. Cambiarla con reservas vigentes
        // podría crear solapamientos o hacer que un servicio termine después del cierre.
        $cambiaDuracion = (int) $data['duration_minutes'] !== (int) $service->duration_minutes;
        $tieneReservasVigentes = $cambiaDuracion && (
            $service->appointments()
                ->where('status', '!=', 'cancelada')
                ->whereDate('appointment_date', '>=', today())
                ->exists()
            || Turn::query()
                ->where('service_id', $service->id)
                ->whereDate('turn_date', '>=', today())
                ->whereIn('status', ['esperando', 'llamado', 'atendiendo'])
                ->exists()
        );
        if ($tieneReservasVigentes) {
            throw ValidationException::withMessages([
                'duration_minutes' => 'No se puede cambiar la duración mientras haya citas o turnos vigentes con este servicio. Crea otro servicio para la nueva duración.',
            ]);
        }

        if ($request->hasFile('image')) {
            $newPath = $request->file('image')->store('services', 'public');
            if ($service->image_path) {
                Storage::disk('public')->delete($service->image_path);
            }
            $data['image_path'] = $newPath;
        }
        unset($data['image']);

        $service->update($data);

        return redirect()
            ->route('services.index')
            ->with('success', 'Servicio actualizado correctamente.');
    }

    public function destroy(Service $service)
    {
        if ($service->saleItems()->exists() || $service->appointments()->exists()) {
            $service->update(['active' => false]);

            return redirect()
                ->route('services.index')
                ->with('success', 'El servicio tiene registros asociados, por eso se desactivó en lugar de eliminarse.');
        }

        $service->delete();
        if ($service->image_path) {
            Storage::disk('public')->delete($service->image_path);
        }

        return redirect()
            ->route('services.index')
            ->with('success', 'Servicio eliminado correctamente.');
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['nullable', 'string', Rule::in(array_keys(Service::CATEGORIES))],
            'description' => ['nullable', 'string'],
            'image' => ['nullable', 'file', new ImageUpload, 'max:20480'],
            'price' => ['required', 'numeric', 'min:0'],
            // Límite de almacenamiento de la columna unsignedInteger.
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ], [
            'name.max' => 'El nombre del servicio no puede superar los :max caracteres.',
            'category.in' => 'Elige una categoría válida.',
            'duration_minutes.required' => 'Ingresa la duración del servicio en minutos.',
            'duration_minutes.integer' => 'Ingresa la duración en minutos enteros.',
            'duration_minutes.min' => 'La duración debe ser de al menos un minuto.',
            'duration_minutes.max' => 'La duración indicada supera la capacidad de almacenamiento.',
        ]);

        $data['category'] = filled($data['category'] ?? null) ? $data['category'] : Service::guessCategory($data['name']);

        return $data;
    }
}

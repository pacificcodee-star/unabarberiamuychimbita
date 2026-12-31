@php($editing = $adjustment->exists)

<form method="POST" action="{{ $editing ? route('prices.update', $adjustment) : route('prices.store') }}">
    @csrf
    @if($editing)
        @method('PUT')
    @endif

    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-tags me-1 text-warning"></i>
            {{ $editing ? 'Editar ajuste de precios' : 'Nuevo ajuste de precios' }}
        </div>
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label fw-semibold" for="adjustmentName">Nombre del ajuste <span class="text-danger">*</span></label>
                <input type="text" id="adjustmentName" name="name" value="{{ old('name', $adjustment->name) }}" class="form-control" required maxlength="120" placeholder="Ej: Promoción de temporada">
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="adjustmentType">Tipo <span class="text-danger">*</span></label>
                    <select id="adjustmentType" name="type" class="form-select" required>
                        @foreach(\App\Models\PriceAdjustment::TYPES as $key => $label)
                            <option value="{{ $key }}" @selected(old('type', $adjustment->type) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="adjustmentPercentage">Porcentaje <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <input type="number" id="adjustmentPercentage" name="percentage" value="{{ old('percentage', $adjustment->percentage) }}" class="form-control" min="0.01" step="0.01" required>
                        <span class="input-group-text">%</span>
                    </div>
                    <div class="form-text">Descuentos hasta 100 %; incrementos hasta 1000 %. Se calcula sobre el precio base.</div>
                </div>
            </div>

            <div class="mb-3 mt-3">
                <label class="form-label fw-semibold" for="adjustmentReason">Motivo</label>
                <input type="text" id="adjustmentReason" name="reason" value="{{ old('reason', $adjustment->reason) }}" class="form-control" maxlength="255" placeholder="Ej: Aniversario de la barbería">
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold" for="adjustmentDescription">Descripción interna</label>
                <textarea id="adjustmentDescription" name="description" rows="2" class="form-control" maxlength="2000" placeholder="Notas para el equipo (no se muestran al cliente)">{{ old('description', $adjustment->description) }}</textarea>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="adjustmentScope">Aplica a <span class="text-danger">*</span></label>
                <select id="adjustmentScope" name="scope" class="form-select" required>
                    <option value="todos" @selected(old('scope', $adjustment->scope) === 'todos')>Todos los servicios</option>
                    <option value="seleccionados" @selected(old('scope', $adjustment->scope) === 'seleccionados')>Solo servicios seleccionados</option>
                </select>
            </div>
            <div class="mb-3 d-none" id="servicePicker">
                <label class="form-label fw-semibold">Servicios afectados <span class="text-danger">*</span></label>
                <div class="border rounded p-2" style="max-height: 220px; overflow: auto;">
                    @foreach($services as $service)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="service_ids[]" value="{{ $service->id }}" id="service{{ $service->id }}"
                                @checked(in_array($service->id, old('service_ids', $editing ? $adjustment->services->pluck('id')->all() : [])))>
                            <label class="form-check-label" for="service{{ $service->id }}">
                                {{ $service->name }} · {{ format_money($service->price) }}
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="adjustmentStarts">Inicio <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="adjustmentStarts" name="starts_at" value="{{ old('starts_at', $adjustment->starts_at?->format('Y-m-d\TH:i')) }}" class="form-control" required>
                    <div class="form-text">Hora de Colombia (America/Bogota). Puede quedar programado a futuro.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold" for="adjustmentEnds">Finalización <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="adjustmentEnds" name="ends_at" value="{{ old('ends_at', $adjustment->ends_at?->format('Y-m-d\TH:i')) }}" class="form-control" required>
                    <div class="form-text">Al vencer, los precios regresan solos a su valor normal.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><i class="bi bi-megaphone me-1 text-warning"></i> Anuncio</div>
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label fw-semibold" for="announcementTitle">Título del anuncio</label>
                <input type="text" id="announcementTitle" name="announcement_title" value="{{ old('announcement_title', $adjustment->announcement_title) }}" class="form-control" maxlength="160" placeholder="Por defecto se usa el nombre del ajuste">
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold" for="announcementBody">Contenido del anuncio</label>
                <textarea id="announcementBody" name="announcement_body" rows="3" class="form-control" maxlength="2000" placeholder="Mensaje para el cliente (opcional)">{{ old('announcement_body', $adjustment->announcement_body) }}</textarea>
            </div>
            <div class="mb-3">
                <label class="form-label fw-semibold" for="adjustmentConditions">Condiciones aplicables</label>
                <textarea id="adjustmentConditions" name="conditions" rows="2" class="form-control" maxlength="1000" placeholder="Ej: Válido para citas agendadas dentro del periodo">{{ old('conditions', $adjustment->conditions) }}</textarea>
            </div>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" role="switch" id="announceWeb" name="announce_web" value="1" @checked(old('announce_web', $adjustment->announce_web ?? true))>
                <label class="form-check-label" for="announceWeb">Mostrar anuncio emergente en la página web</label>
            </div>
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" role="switch" id="announceWhatsapp" name="announce_whatsapp" value="1" @checked(old('announce_whatsapp', $adjustment->announce_whatsapp ?? true))>
                <label class="form-check-label" for="announceWhatsapp">Incluir el anuncio en la bienvenida de WhatsApp</label>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="adjustmentActive" name="active" value="1" @checked(old('active', $adjustment->active ?? true))>
                <label class="form-check-label" for="adjustmentActive">Ajuste activo (se aplica dentro de su vigencia)</label>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('prices.index') }}" class="btn btn-outline-dark">Cancelar</a>
                <button type="submit" class="btn btn-gold">
                    <i class="bi bi-check-lg me-1"></i> {{ $editing ? 'Guardar cambios' : 'Crear ajuste' }}
                </button>
            </div>
        </div>
    </div>
</form>

@push('scripts')
<script>
    (function () {
        var scope = document.getElementById('adjustmentScope');
        var picker = document.getElementById('servicePicker');
        function sync() { picker.classList.toggle('d-none', scope.value !== 'seleccionados'); }
        scope.addEventListener('change', sync);
        sync();
    })();
</script>
@endpush
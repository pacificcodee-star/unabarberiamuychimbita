@extends('layouts.app')

@section('title', 'Turnos')

@section('actions')
    <form method="POST" action="{{ route('turns.call-next') }}" class="d-flex align-items-center gap-2">
        @csrf
        @if(auth()->user()->isAdmin())
            <select name="barber_id" class="form-select topbar-select" aria-label="Barbero para llamar" required>
                <option value="">Barbero para llamar</option>
                @foreach($barbers->where('attention_mode', 'llegada') as $barber)
                    <option value="{{ $barber->id }}" @selected(request('barber_id') == $barber->id)>{{ $barber->name }}</option>
                @endforeach
            </select>
        @endif
        <button class="btn btn-gold" type="submit">
            <i class="bi bi-megaphone me-1"></i> Llamar siguiente
        </button>
    </form>
@endsection

@section('content')
    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('turns.index') }}" class="row g-2 align-items-end">
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label small text-muted mb-1">Fecha</label>
                    <input type="date" name="date" value="{{ $date }}" class="form-control">
                </div>
                @if(auth()->user()->isAdmin())
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small text-muted mb-1">Barbero</label>
                        <select name="barber_id" class="form-select">
                            <option value="">Todos</option>
                            @foreach($barbers as $barber)
                                <option value="{{ $barber->id }}" @selected(request('barber_id') == $barber->id)>{{ $barber->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="col-sm-6 col-lg-2">
                    <label class="form-label small text-muted mb-1">Estado</label>
                    <select name="status" class="form-select">
                        <option value="">Todos</option>
                        @foreach(\App\Models\Turn::STATUSES as $key => $label)
                            <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <button class="btn btn-dark"><i class="bi bi-funnel me-1"></i> Filtrar</button>
                </div>
                <div class="col-auto">
                    <a href="{{ route('turns.index') }}" class="btn btn-outline-dark">Hoy</a>
                </div>
            </form>
        </div>
    </div>

    <div class="status-strip" data-booking-region="counts">
        @foreach(\App\Models\Turn::STATUSES as $key => $label)
            <div class="status-chip">
                <span>{{ $label }}</span>
                <span class="badge-soft {{ $key === 'cancelado' ? 'red' : ($key === 'atendido' ? 'green' : ($key === 'atendiendo' ? 'blue' : 'gold')) }}">{{ $counts[$key] }}</span>
            </div>
        @endforeach
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span><i class="bi bi-person-plus me-1 text-warning"></i> Dar turno</span>
            <span class="small text-muted">Por orden de llegada · las citas con hora se agendan en <a href="{{ route('appointments.index') }}">Citas</a></span>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('turns.store') }}" class="row g-2 align-items-end" data-turn-form>
                @csrf
                @if(auth()->user()->isAdmin())
                    <div class="col-md-3">
                        <label class="form-label small text-muted mb-1">Barbero</label>
                        <select name="barber_id" class="form-select" required>
                            <option value="">Selecciona</option>
                            {{-- Solo barberos que atienden por orden de llegada (Barberos → Modalidad de atención) --}}
                            @foreach($barbers as $barber)
                                <option value="{{ $barber->id }}" @selected(old('barber_id') == $barber->id)>{{ $barber->name }}</option>
                            @endforeach
                        </select>
                        @if($barbers->isEmpty())
                            <div class="form-text text-danger">No hay barberos activos que atiendan por orden de llegada.</div>
                        @endif
                    </div>
                @endif
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1">Cliente</label>
                    <input type="text" name="client_name" class="form-control" required maxlength="120" placeholder="Nombre del cliente">
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Teléfono</label>
                    <input type="text" name="client_phone" class="form-control" maxlength="30" placeholder="Opcional">
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1">Servicio</label>
                    <select name="service_id" class="form-select">
                        <option value="">Por definir</option>
                        @foreach($services as $service)
                            <option value="{{ $service->id }}">{{ $service->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 d-grid">
                    <button class="btn btn-gold"><i class="bi bi-plus-lg"></i> Dar turno</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><i class="bi bi-list-ol"></i> Turnos por orden de llegada</div>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                <tr>
                    <th>Turno</th>
                    <th>Hora de atención</th>
                    <th>Cliente</th>
                    <th>Servicio</th>
                    <th>Barbero</th>
                    <th>Estado</th>
                    <th class="text-end">Acciones</th>
                </tr>
                </thead>
                <tbody data-booking-region="queue">
                @forelse($turns as $turn)
                    @php
                        $verification = app(\App\Services\AttendanceVerificationService::class);
                        $turnQueue = app(\App\Services\TurnQueueService::class);
                        $canVerify = auth()->user()->isAdmin() && $verification->canVerify($turn);
                        $dueAt = $turn->status === 'llamado' ? $verification->dueAt($turn) : null;
                        // Mostrar la misma hora estimada de atención que WhatsApp mientras el turno espera.
                        // Cuando ya fue llamado o empezó el servicio, mostrar la hora correspondiente a ese estado.
                        $displayTime = match ($turn->status) {
                            'esperando' => $turnQueue->estimatedArrivalAt($turn) ?? $turn->created_at,
                            'llamado' => $turnQueue->expectedStart($turn),
                            'atendiendo', 'atendido' => $turn->started_at ?? $turn->called_at ?? $turn->created_at,
                            default => $turn->created_at,
                        };
                    @endphp
                    <tr id="turn-{{ $turn->id }}" class="{{ request('attendance') == $turn->id ? 'is-attendance-target' : '' }}">
                        <td><span class="agenda-time">#{{ $turn->turn_number }}</span></td>
                        <td class="text-nowrap">
                            {{ ($turnTimes[$turn->id]['time'] ?? $turn->created_at)->format('h:i A') }}
                            <div class="small text-muted">{{ $turnTimes[$turn->id]['label'] ?? 'Registro' }}</div>
                            <div class="small text-muted">Registro: {{ $displayTime->format('h:i A') }}</div>
                        </td>
                        <td>
                            <div class="fw-semibold">{{ $turn->client_name }}</div>
                            <div class="small text-muted">{{ $turn->client_phone ?: 'Sin teléfono' }}</div>
                        </td>
                        <td>{{ $turn->service?->name ?? 'Por definir' }}</td>
                        <td>{{ $turn->barber?->name }}</td>
                        <td>
                            @if(in_array($turn->status, ['atendida', 'atendido'], true))
                                <span class="badge-soft green"><i class="bi bi-lock-fill me-1"></i>{{ \App\Models\Turn::STATUSES['atendido'] }}</span>
                                @if($turn->sale)
                                    <div class="small text-success mt-1"><i class="bi bi-cash-coin"></i> Generó ingreso: <strong>{{ format_money($turn->sale->total) }}</strong> · {{ $turn->sale->paymentLabel() }}</div>
                                @else
                                    <form method="POST" action="{{ route('turns.status', $turn) }}" class="mt-1">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="status" value="{{ $turn->status }}">
                                        <div class="small text-danger mb-1"><i class="bi bi-exclamation-circle"></i> Sin ingreso registrado</div>
                                        <div class="input-group input-group-sm">
                                            <select name="payment_method" class="form-select" aria-label="Medio de pago">
                                                @foreach(\App\Models\Sale::PAYMENT_METHODS as $pm => $pmLabel)<option value="{{ $pm }}">{{ $pmLabel }}</option>@endforeach
                                            </select>
                                            <button class="btn btn-gold" title="Registrar el ingreso de este servicio">Registrar</button>
                                        </div>
                                    </form>
                                @endif
                            @else
                                <form method="POST" action="{{ route('turns.status', $turn) }}" data-turn-status-form onsubmit="return this.elements.status.value !== 'atendido' || confirm('¿Finalizar este servicio y cobrarlo completo? El tiempo sobrante quedará libre.');">
                                    @csrf
                                    @method('PATCH')
                                    <select name="status" class="form-select form-select-sm" aria-label="Estado del turno" onchange="attendedChange(this)" style="min-width: 140px;">
                                        @foreach(\App\Models\Turn::STATUSES as $key => $label)
                                            @php
                                                $isCurrent = $turn->status === $key;
                                                $canUse = $isCurrent || $turn->canTransitionTo($key);
                                                // La asistencia sigue siendo obligatoria: estas dos opciones
                                                // no se habilitan hasta que el administrador marque "Llegó".
                                                if (in_array($key, ['atendiendo', 'atendido'], true) && $turn->attendance_status !== 'presente' && ! ($turn->status === 'atendiendo' && $key === 'atendido')) {
                                                    $canUse = $isCurrent;
                                                }
                                                if ($key === 'cancelado' && $turn->attendance_status === 'presente') {
                                                    $canUse = $isCurrent;
                                                }
                                                if ($turn->attendance_status === 'ausente' && $key !== 'cancelado') {
                                                    $canUse = $isCurrent;
                                                }
                                            @endphp
                                            <option value="{{ $key }}" @selected($isCurrent) @disabled(! $canUse)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <select name="payment_method" class="form-select form-select-sm mt-1 attended-pay" aria-label="Medio de pago" title="¿Cómo pagó el cliente?" hidden>
                                        @foreach(\App\Models\Sale::PAYMENT_METHODS as $pm => $pmLabel)<option value="{{ $pm }}">{{ $pmLabel }}</option>@endforeach
                                    </select>
                                </form>
                                @if($turn->attendance_status === 'presente')
                                    <div class="small text-success mt-1"><i class="bi bi-person-check"></i> Llegada verificada</div>
                                @elseif($turn->attendance_status === 'ausente')
                                    <div class="small text-danger mt-1"><i class="bi bi-person-x"></i> No llegó</div>
                                @elseif($turn->status === 'llamado')
                                    <div class="small {{ $canVerify ? 'text-warning fw-semibold' : 'text-muted' }} mt-1">
                                        <i class="bi bi-clock"></i> {{ $canVerify ? 'Verificar llegada ahora' : 'Verificar desde las '.$dueAt->format('h:i A') }}
                                    </div>
                                @endif
                            @endif
                        </td>
                        <td class="text-end text-nowrap">
                            @if($canVerify)
                                <form method="POST" action="{{ route('turns.attendance', $turn) }}" class="d-inline-flex gap-1 ms-1" data-attendance-form>
                                    @csrf
                                    @method('PATCH')
                                    <button name="decision" value="presente" class="btn btn-sm btn-success"><i class="bi bi-person-check me-1"></i> Llegó</button>
                                    <button name="decision" value="ausente" class="btn btn-sm btn-outline-danger" onclick="return confirm('¿Marcar que el cliente no llegó? Se cancelará sin generar ingreso.');"><i class="bi bi-person-x me-1"></i> No llegó</button>
                                </form>
                            @endif

                            <form method="POST" action="{{ route('turns.destroy', $turn) }}" class="d-inline" onsubmit="return confirm('{{ $turn->sale_id ? '¿Eliminar este turno? También se borrará el ingreso que generó.' : '¿Eliminar este turno?' }}');">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger btn-icon" aria-label="Eliminar" title="Eliminar"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <i class="bi bi-list-ol"></i>
                                No hay turnos para esta fecha.
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection

@push('styles')
<style>
    .is-attendance-target > td { background: var(--c-amber-soft); }
</style>
@endpush

@push('scripts')
<script>
    const target = document.querySelector('.is-attendance-target');
    if (target) target.scrollIntoView({ block: 'center', behavior: 'smooth' });

    // Al marcar como finalizado se pregunta el medio de pago antes de registrar el ingreso.
    function attendedChange(select) {
        const form = select.form;
        const pay = form.querySelector('.attended-pay');
        if (['atendida', 'atendido'].includes(select.value) && pay) {
            // Mostrar el medio de pago y un botón para confirmar (así no se guarda por accidente).
            pay.hidden = false;
            if (!form.querySelector('.attended-confirm')) {
                const btn = document.createElement('button');
                btn.type = 'submit';
                btn.className = 'btn btn-sm btn-gold w-100 mt-1 attended-confirm';
                btn.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Confirmar finalizado';
                form.appendChild(btn);
            }
            pay.focus();
            return;
        }
        form.submit();
    }
</script>
@endpush

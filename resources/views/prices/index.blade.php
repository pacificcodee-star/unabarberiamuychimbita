@extends('layouts.app')

@section('title', 'Gestión de precios')

@section('actions')
    <a href="{{ route('prices.create') }}" class="btn btn-gold">
        <i class="bi bi-plus-lg me-1"></i> Nuevo ajuste
    </a>
@endsection

@section('content')
    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('prices.index') }}" class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small text-muted mb-1">Buscar ajuste</label>
                    <input type="text" name="search" value="{{ request('search') }}" class="form-control" placeholder="Nombre del ajuste">
                </div>
                <div class="col-auto">
                    <button class="btn btn-dark"><i class="bi bi-search me-1"></i> Buscar</button>
                </div>
                @if(request('search'))
                    <div class="col-auto">
                        <a href="{{ route('prices.index') }}" class="btn btn-outline-dark">Limpiar</a>
                    </div>
                @endif
            </form>
        </div>
    </div>

    @if($current)
        <div class="alert alert-warning d-flex align-items-center gap-2">
            <i class="bi bi-megaphone"></i>
            <div>
                Hay un ajuste vigente: <strong>{{ $current->name }}</strong>
                ({{ $current->typeLabel() }} del {{ rtrim(rtrim(number_format((float) $current->percentage, 2), '0'), '.') }} %)
                hasta el {{ $current->ends_at->format('d/m/Y h:i A') }}.
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-header">
            <i class="bi bi-tags me-1 text-warning"></i> Incrementos y descuentos
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Ajuste</th>
                        <th>Tipo</th>
                        <th>Aplica a</th>
                        <th>Vigencia</th>
                        <th>Estado</th>
                        <th class="text-end">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($adjustments as $adjustment)
                        @php($status = $adjustment->statusLabel())
                        <tr>
                            <td>
                                <strong>{{ $adjustment->name }}</strong>
                                @if($adjustment->reason)
                                    <div class="small text-muted">{{ $adjustment->reason }}</div>
                                @endif
                            </td>
                            <td>
                                {{ $adjustment->typeLabel() }}
                                <strong>{{ rtrim(rtrim(number_format((float) $adjustment->percentage, 2), '0'), '.') }} %</strong>
                            </td>
                            <td class="small">
                                @if($adjustment->scope === 'todos')
                                    Todos los servicios
                                @else
                                    {{ $adjustment->services->pluck('name')->implode(', ') ?: '—' }}
                                @endif
                            </td>
                            <td class="small">
                                {{ $adjustment->starts_at->format('d/m/Y h:i A') }}<br>
                                {{ $adjustment->ends_at->format('d/m/Y h:i A') }}
                            </td>
                            <td>
                                <span class="badge {{ ['Vigente' => 'text-bg-success', 'Programado' => 'text-bg-info', 'Finalizado' => 'text-bg-secondary', 'Desactivado' => 'text-bg-warning'][$status] ?? 'text-bg-secondary' }}">
                                    {{ $status }}
                                </span>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                    <a href="{{ route('prices.preview', $adjustment) }}" class="btn btn-sm btn-outline-dark" title="Vista previa de precios"><i class="bi bi-eye"></i></a>
                                    <a href="{{ route('prices.edit', $adjustment) }}" class="btn btn-sm btn-outline-dark" title="Editar"><i class="bi bi-pencil"></i></a>
                                    <form method="POST" action="{{ route('prices.duplicate', $adjustment) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-dark" title="Duplicar"><i class="bi bi-copy"></i></button>
                                    </form>
                                    <form method="POST" action="{{ route('prices.toggle', $adjustment) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button class="btn btn-sm {{ $adjustment->active ? 'btn-outline-warning' : 'btn-outline-success' }}" title="{{ $adjustment->active ? 'Desactivar' : 'Activar' }}">
                                            <i class="bi {{ $adjustment->active ? 'bi-pause-circle' : 'bi-play-circle' }}"></i>
                                        </button>
                                    </form>
                                    @if($status === 'Vigente')
                                        <form method="POST" action="{{ route('prices.end', $adjustment) }}" onsubmit="return confirm('¿Finalizar anticipadamente este ajuste? Los precios volverán a su valor normal.');">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-danger" title="Finalizar ahora"><i class="bi bi-stop-circle"></i></button>
                                        </form>
                                    @endif
                                    <a href="{{ route('prices.logs', $adjustment) }}" class="btn btn-sm btn-outline-dark" title="Historial de cambios"><i class="bi bi-clock-history"></i></a>
                                    <form method="POST" action="{{ route('prices.destroy', $adjustment) }}" onsubmit="return confirm('¿Eliminar este ajuste? Esta acción no se puede deshacer.');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger" title="Eliminar"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">
                                Todavía no hay ajustes de precios. Crea el primero con «Nuevo ajuste».
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($adjustments->hasPages())
            <div class="card-footer">{{ $adjustments->links() }}</div>
        @endif
    </div>
@endsection
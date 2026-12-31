@extends('layouts.app')

@section('title', 'Historial del ajuste')

@section('actions')
    <a href="{{ route('prices.index') }}" class="btn btn-outline-dark">
        <i class="bi bi-arrow-left me-1"></i> Volver
    </a>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="card">
                <div class="card-header">
                    <i class="bi bi-clock-history me-1 text-warning"></i> Historial de «{{ $adjustment->name }}»
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Fecha y hora</th>
                                <th>Usuario</th>
                                <th>Acción</th>
                                <th>Cambios</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($logs as $log)
                                <tr>
                                    <td class="text-nowrap">{{ $log->created_at->format('d/m/Y h:i:s A') }}</td>
                                    <td>{{ $log->user?->name ?? 'Sistema' }}</td>
                                    <td><span class="badge bg-secondary">{{ ucfirst($log->action) }}</span></td>
                                    <td class="small">
                                        @if(($log->changes['old'] ?? null) && ($log->changes['new'] ?? null))
                                            @foreach($log->changes['new'] as $field => $newValue)
                                                @if(($log->changes['old'][$field] ?? null) !== $newValue)
                                                    <div>
                                                        <strong>{{ $field }}:</strong>
                                                        <span class="text-muted">{{ is_array($log->changes['old'][$field] ?? null) ? json_encode($log->changes['old'][$field]) : ($log->changes['old'][$field] ?? '—') }}</span>
                                                        →
                                                        <span>{{ is_array($newValue) ? json_encode($newValue) : ($newValue ?? '—') }}</span>
                                                    </div>
                                                @endif
                                            @endforeach
                                        @elseif($log->changes['new'] ?? null)
                                            <span class="text-muted">Valores iniciales registrados.</span>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-4">Todavía no hay movimientos registrados.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($logs->hasPages())
                    <div class="card-footer">{{ $logs->links() }}</div>
                @endif
            </div>
        </div>
    </div>
@endsection
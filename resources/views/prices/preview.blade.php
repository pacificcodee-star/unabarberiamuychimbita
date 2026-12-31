@extends('layouts.app')

@section('title', 'Vista previa de precios')

@section('actions')
    <a href="{{ route('prices.edit', $adjustment) }}" class="btn btn-outline-dark">
        <i class="bi bi-pencil me-1"></i> Editar
    </a>
    <a href="{{ route('prices.index') }}" class="btn btn-outline-dark">
        <i class="bi bi-arrow-left me-1"></i> Volver
    </a>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header">
                    <i class="bi bi-eye me-1 text-warning"></i> Precios con «{{ $adjustment->name }}»
                </div>
                <div class="card-body">
                    <p class="mb-2">
                        <span class="badge {{ $adjustment->type === 'descuento' ? 'bg-success' : 'bg-warning text-dark' }}">
                            {{ $adjustment->typeLabel() }} del {{ rtrim(rtrim(number_format($adjustment->percentage, 2), '0'), '.') }} %
                        </span>
                        <span class="badge bg-{{ $adjustment->statusLabel() === 'Vigente' ? 'success' : 'secondary' }}">{{ $adjustment->statusLabel() }}</span>
                    </p>
                    <p class="text-muted mb-0">
                        Vigencia: {{ $adjustment->starts_at->format('d/m/Y h:i A') }} a {{ $adjustment->ends_at->format('d/m/Y h:i A') }}.
                        Comparación sobre el precio base actual; nada se guarda hasta que el ajuste esté vigente.
                    </p>
                </div>
            </div>

            <div class="card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Servicio</th>
                                <th class="text-end">Precio base</th>
                                <th class="text-end">Precio ajustado</th>
                                <th class="text-end">Diferencia</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($rows as $row)
                                <tr>
                                    <td>{{ $row['service']->name }}</td>
                                    <td class="text-end">{{ format_money($row['base']) }}</td>
                                    <td class="text-end fw-semibold">{{ format_money($row['final']) }}</td>
                                    <td class="text-end {{ $row['final'] < $row['base'] ? 'text-success' : 'text-warning' }}">
                                        {{ $row['final'] < $row['base'] ? '−' : '+' }}{{ format_money(abs($row['final'] - $row['base'])) }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-4">Este ajuste no cubre ningún servicio activo.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
@extends('layouts.app')

@section('title', 'Editar ajuste de precios')

@section('actions')
    <a href="{{ route('prices.index') }}" class="btn btn-outline-dark">
        <i class="bi bi-arrow-left me-1"></i> Volver
    </a>
@endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            @include('prices._form')
        </div>
    </div>
@endsection
@extends('layouts.admin')

@section('title', 'Importa utenti')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('admin.users.index') }}">Utenti</a></li>
    <li class="breadcrumb-item active">Importa da Excel</li>
@endsection

@section('content')
@php
    $rows = collect($preview['rows']);
    $new = $rows->where('status', 'new');
    $exists = $rows->where('status', 'exists');
    $errors = $rows->where('status', 'error');
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h4 class="fw-bold mb-0"><i class="bi bi-file-earmark-excel me-2 text-success"></i>Anteprima import utenti</h4>
    <span class="text-muted small"><i class="bi bi-file-earmark me-1"></i>{{ $preview['file'] }}</span>
</div>

@foreach($preview['errors'] as $message)
    <div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-1"></i>{{ $message }}</div>
@endforeach

@if($rows->isNotEmpty())
<div class="row g-3 mb-3">
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body py-2 text-center">
        <div class="fs-4 fw-bold text-success">{{ $new->count() }}</div><div class="small text-muted">da creare</div></div></div></div>
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body py-2 text-center">
        <div class="fs-4 fw-bold text-secondary">{{ $exists->count() }}</div><div class="small text-muted">già esistenti</div></div></div></div>
    <div class="col-4"><div class="card border-0 shadow-sm"><div class="card-body py-2 text-center">
        <div class="fs-4 fw-bold {{ $errors->count() ? 'text-danger' : 'text-secondary' }}">{{ $errors->count() }}</div><div class="small text-muted">con errori</div></div></div></div>
</div>

@if($errors->count())
    <div class="alert alert-warning small">
        <i class="bi bi-exclamation-triangle me-1"></i>Le righe con errori non verranno create. Puoi correggerle nel file e importarlo di nuovo:
        gli utenti già creati risulteranno "già esistenti" e non verranno toccati.
    </div>
@endif

<div class="card border-0 shadow-sm mb-3">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr><th>Riga</th><th>Nome</th><th>Nome utente</th><th>Ruolo</th><th>Esito</th></tr>
            </thead>
            <tbody>
            @foreach($rows as $row)
                <tr class="{{ $row['status'] === 'error' ? 'table-danger' : ($row['status'] === 'exists' ? 'table-light text-muted' : '') }}">
                    <td class="text-muted">{{ $row['line'] }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td><code>{{ $row['username'] }}</code></td>
                    <td>{{ $roleLabels[$row['role']] ?? $row['role'] }}</td>
                    <td>
                        @if($row['status'] === 'new')
                            <span class="badge bg-success"><i class="bi bi-person-plus me-1"></i>Da creare</span>
                        @elseif($row['status'] === 'exists')
                            <span class="badge bg-secondary">{{ $row['problem'] }}</span>
                        @else
                            <span class="text-danger small"><i class="bi bi-x-circle me-1"></i>{{ $row['problem'] }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

<div class="d-flex justify-content-end gap-2">
    <a href="{{ route('admin.users.index') }}" class="btn btn-secondary">Annulla</a>
    @if($new->count())
    <form method="POST" action="{{ route('admin.users.import.confirm') }}" class="m-0"
          onsubmit="this.querySelector('button').disabled = true;">
        @csrf
        <input type="hidden" name="token" value="{{ $preview['token'] }}">
        <button type="submit" class="btn btn-success"><i class="bi bi-check-lg me-1"></i>Crea {{ $new->count() }} utenti</button>
    </form>
    @endif
</div>
@endsection

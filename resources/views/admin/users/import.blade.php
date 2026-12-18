@extends('layouts.admin')

@section('title', 'Importa utenti')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('admin.users.index') }}">Utenti</a></li>
    <li class="breadcrumb-item active">Importa da Excel</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-file-earmark-spreadsheet me-2 text-primary"></i>Importa utenti da Excel</h4>
    <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Torna agli utenti
    </a>
</div>

<div class="row g-4">
    <div class="col-12 col-lg-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header fw-semibold bg-primary text-white">
                <i class="bi bi-upload me-2"></i>Carica file
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('admin.users.import.store') }}" enctype="multipart/form-data">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label fw-semibold">File Excel (.xlsx)</label>
                        <input type="file" name="file" class="form-control @error('file') is-invalid @enderror" accept=".xlsx" required>
                        @error('file')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="dry_run" value="1" id="dry_run" checked>
                        <label class="form-check-label" for="dry_run">
                            Solo anteprima (non crea nessun utente)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-cloud-upload me-1"></i>Elabora file
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-7">
        <div class="alert alert-info mb-0 h-100">
            <i class="bi bi-info-circle me-2"></i>
            La prima riga deve contenere le intestazioni. Colonne usate:
            <ul class="mb-2 mt-2">
                <li><strong>Nome completo (in app)</strong> &rarr; nome visualizzato (se vuoto: <em>Nome</em> + <em>Cognome</em>)</li>
                <li><strong>Nome utente</strong> &rarr; username (spazi rimossi, convertito in minuscolo)</li>
                <li><strong>Password</strong> &rarr; password (minimo 6 caratteri)</li>
            </ul>
            Tutti gli utenti vengono creati con ruolo <strong>Operatore</strong> e stato <strong>Attivo</strong>.
            Le altre colonne (es. <em>#</em>, <em>Note</em>) vengono ignorate.
            <br><small class="text-muted">Gli utenti già esistenti non vengono mai modificati: le righe con un nome utente già presente vengono saltate.</small>
        </div>
    </div>
</div>

@if($report)
    @php
        $nCreated = count($report['created']);
        $nSkipped = count($report['skipped']);
        $nErrors  = count($report['errors']);
    @endphp

    <div class="card border-0 shadow-sm mt-4">
        <div class="card-header fw-semibold {{ $report['dry_run'] ? 'bg-warning' : 'bg-success text-white' }}">
            @if($report['dry_run'])
                <i class="bi bi-eye me-2"></i>Anteprima: {{ $nCreated }} utenti verrebbero creati, {{ $nSkipped }} saltati, {{ $nErrors }} con errori
            @else
                <i class="bi bi-check-circle me-2"></i>Importazione completata: {{ $nCreated }} utenti creati, {{ $nSkipped }} saltati, {{ $nErrors }} con errori
            @endif
        </div>
        <div class="card-body">
            @if($report['dry_run'])
                <p class="mb-3">Nessun utente è stato creato. Se il risultato è corretto, carica di nuovo il file togliendo la spunta da <em>Solo anteprima</em>.</p>
            @endif

            @if($nErrors)
                <h6 class="fw-bold text-danger"><i class="bi bi-x-octagon me-1"></i>Righe con errori ({{ $nErrors }})</h6>
                <div class="table-responsive mb-4">
                    <table class="table table-sm align-middle">
                        <thead class="table-light"><tr><th>Riga</th><th>Nome utente</th><th>Errori</th></tr></thead>
                        <tbody>
                            @foreach($report['errors'] as $e)
                                <tr>
                                    <td>{{ $e['row'] }}</td>
                                    <td><code>{{ $e['username'] ?: '—' }}</code></td>
                                    <td class="text-danger">{{ implode('; ', $e['messages']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if($nSkipped)
                <h6 class="fw-bold text-warning"><i class="bi bi-skip-forward me-1"></i>Righe saltate ({{ $nSkipped }})</h6>
                <div class="table-responsive mb-4">
                    <table class="table table-sm align-middle">
                        <thead class="table-light"><tr><th>Riga</th><th>Nome utente</th><th>Motivo</th></tr></thead>
                        <tbody>
                            @foreach($report['skipped'] as $s)
                                <tr>
                                    <td>{{ $s['row'] }}</td>
                                    <td><code>{{ $s['username'] }}</code></td>
                                    <td>{{ $s['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if($nCreated)
                <h6 class="fw-bold text-success">
                    <i class="bi bi-person-check me-1"></i>{{ $report['dry_run'] ? 'Utenti da creare' : 'Utenti creati' }} ({{ $nCreated }})
                </h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light"><tr><th>Riga</th><th>Nome</th><th>Nome utente</th></tr></thead>
                        <tbody>
                            @foreach($report['created'] as $c)
                                <tr>
                                    <td>{{ $c['row'] }}</td>
                                    <td>{{ $c['name'] }}</td>
                                    <td><code>{{ $c['username'] }}</code></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endif
@endsection

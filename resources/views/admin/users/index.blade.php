@extends('layouts.admin')

@section('title', 'Utenti')

@section('breadcrumb')
    <li class="breadcrumb-item active">Utenti</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-people me-2 text-primary"></i>Gestione Utenti</h4>
    <div class="d-flex flex-wrap gap-2">
        @if(auth()->user()->isSuperAdmin())
        <form method="POST" action="{{ route('admin.users.bulk_active') }}" class="m-0"
              onsubmit="return confirm('Attivare tutti gli account ({{ $toActivate }} ora disattivati)?');">
            @csrf
            <input type="hidden" name="action" value="activate">
            <button type="submit" class="btn btn-outline-success" {{ $toActivate ? '' : 'disabled' }}>
                <i class="bi bi-play-circle me-1"></i>Attiva tutti
            </button>
        </form>
        <form method="POST" action="{{ route('admin.users.bulk_active') }}" class="m-0"
              onsubmit="return confirm('Disattivare tutti gli account ({{ $toDeactivate }} ora attivi)? Chi è collegato verrà disconnesso. L\'account admin resta attivo.');">
            @csrf
            <input type="hidden" name="action" value="deactivate">
            <button type="submit" class="btn btn-outline-warning" {{ $toDeactivate ? '' : 'disabled' }}>
                <i class="bi bi-pause-circle me-1"></i>Disattiva tutti
            </button>
        </form>
        @endif
        <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#modal-import-users">
            <i class="bi bi-file-earmark-excel me-1"></i>Importa da Excel
        </button>
        <a href="{{ route('admin.users.create') }}" class="btn btn-primary">
            <i class="bi bi-person-plus me-1"></i>Nuovo Utente
        </a>
    </div>
</div>

@php
    $roleNames = ['operator' => 'Operatori', 'backoffice' => 'Backoffice', 'viewer' => 'Visualizzatori', 'quality' => 'Qualità', 'admin' => 'Admin'];
@endphp
<form method="GET" action="{{ route('admin.users.index') }}" class="card border-0 shadow-sm mb-3">
    <div class="card-body py-3">
        <div class="row g-2 align-items-center">
            <div class="col-12 col-md">
                <div class="input-group">
                    <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                    <input type="search" name="q" value="{{ $search }}" class="form-control"
                           placeholder="Cerca per nome o nome utente…" autocomplete="off">
                </div>
            </div>
            <div class="col-8 col-md-3">
                <select name="role" class="form-select" onchange="this.form.submit()">
                    <option value="">Tutti i ruoli ({{ $total }})</option>
                    @foreach($roleNames as $value => $label)
                        <option value="{{ $value }}" {{ $role === $value ? 'selected' : '' }}>{{ $label }} ({{ $roleCounts[$value] ?? 0 }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-4 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary flex-fill"><i class="bi bi-funnel me-1"></i>Filtra</button>
                @if($search !== '' || $role !== '')
                    <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary" title="Azzera filtri"><i class="bi bi-x-lg"></i></a>
                @endif
            </div>
        </div>
        @if($search !== '' || $role !== '')
            <div class="small text-muted mt-2">{{ $users->count() }} utenti su {{ $total }}</div>
        @endif
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Nome</th>
                        <th>Username</th>
                        <th>Ruolo</th>
                        <th>Stato</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $user)
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center"
                                    style="width:36px;height:36px;font-size:0.85rem;flex-shrink:0;">
                                    {{ strtoupper(substr($user->name, 0, 1)) }}
                                </div>
                                <div>
                                    <div class="fw-semibold">{{ $user->name }}</div>
                                    @if($user->id === auth()->id())
                                        <small class="text-primary">(tu)</small>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td><code>{{ $user->username }}</code></td>
                        <td>
                            @if($user->role === 'admin')
                                <span class="badge bg-danger">Admin</span>
                            @elseif($user->role === 'backoffice')
                                <span class="badge bg-info text-dark">Backoffice</span>
                            @elseif($user->role === 'viewer')
                                <span class="badge bg-primary">Visualizzatore</span>
                            @elseif($user->role === 'quality')
                                <span class="badge bg-warning text-dark">Qualità</span>
                            @else
                                <span class="badge bg-secondary">Operatore</span>
                            @endif
                        </td>
                        <td>
                            @if($user->active)
                                <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Attivo</span>
                            @else
                                <span class="badge bg-secondary"><i class="bi bi-x-circle me-1"></i>Disattivo</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <a href="{{ route('admin.users.edit', $user) }}" class="btn btn-sm btn-outline-primary me-1">
                                <i class="bi bi-pencil"></i>
                            </a>
                            @if(auth()->user()->isSuperAdmin() && $user->id !== auth()->id())
                                <form method="POST" action="{{ route('admin.users.toggle_active', $user) }}" class="d-inline">
                                    @csrf
                                    <button type="submit"
                                        class="btn btn-sm {{ $user->active ? 'btn-outline-warning' : 'btn-outline-success' }}"
                                        title="{{ $user->active ? 'Disattiva utente' : 'Attiva utente' }}">
                                        <i class="bi bi-{{ $user->active ? 'pause-circle' : 'play-circle' }}"></i>
                                    </button>
                                </form>
                            @endif
                            @if(auth()->user()->isSuperAdmin() && $user->id !== auth()->id() && ! $user->isSuperAdmin())
                                @php $n = $recordCounts[$user->id] ?? 0; @endphp
                                <form method="POST" action="{{ route('admin.users.destroy', $user) }}" class="d-inline"
                                      data-confirm="{{ $n
                                          ? "Eliminare l'utente {$user->name}? Non potrà più accedere e sparirà dall'elenco. Le sue {$n} registrazioni restano nell'inventario con il suo nome. L'operazione non si può annullare."
                                          : "Eliminare l'utente {$user->name}? L'operazione non si può annullare." }}"
                                      onsubmit="return confirm(this.dataset.confirm);">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger ms-1" title="Elimina utente">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4">
                            <i class="bi bi-people display-6 d-block mb-2"></i>
                            Nessun utente trovato.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Import from Excel --}}
<div class="modal fade" id="modal-import-users" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ route('admin.users.import') }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-upload me-2"></i>Importa utenti da Excel</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="file" name="file" class="form-control mb-3" accept=".xlsx,.xls" required>
                    <div class="small text-muted">
                        Una riga per utente, con la riga di intestazione. Colonne riconosciute:
                        <ul class="mb-2 mt-2 ps-3">
                            <li><strong>Nome utente</strong> e <strong>Password</strong> (obbligatorie, password di almeno 6 caratteri);</li>
                            <li><strong>Nome completo (in app)</strong>, oppure <strong>Nome</strong> e <strong>Cognome</strong>;</li>
                            <li><strong>Ruolo</strong> (facoltativa): Operatore, Backoffice, Visualizzatore, Qualità o Admin. Se manca o è vuota l'utente è <strong>Operatore</strong>.</li>
                        </ul>
                        Gli utenti già esistenti non vengono modificati. Prima di salvare vedrai l'elenco di chi verrà creato.
                        <div class="mt-2"><a href="{{ route('admin.users.import.template') }}"><i class="bi bi-download me-1"></i>Scarica il modello Excel</a></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-eye me-1"></i>Vedi anteprima</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

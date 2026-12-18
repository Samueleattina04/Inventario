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
        @php
            $others = $users->filter(fn($u) => $u->username !== 'admin' && $u->id !== auth()->id());
            $toActivate = $others->where('active', false)->count();
            $toDeactivate = $others->where('active', true)->count();
        @endphp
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
        <a href="{{ route('admin.users.create') }}" class="btn btn-primary">
            <i class="bi bi-person-plus me-1"></i>Nuovo Utente
        </a>
    </div>
</div>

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
@endsection

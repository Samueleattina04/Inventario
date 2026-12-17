@extends('layouts.admin')

@section('title', 'Dashboard')

@section('breadcrumb')
    <li class="breadcrumb-item active">Dashboard</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-speedometer2 me-2 text-primary"></i>Dashboard
        @if($currentInventory)<small class="text-muted fw-normal fs-6 ms-2">{{ $currentInventory->name }}</small>@endif
    </h4>
    <a href="{{ route('admin.inventory.export') }}" class="btn btn-success">
        <i class="bi bi-file-earmark-excel me-1"></i>Esporta Excel
    </a>
</div>

{{-- Inventories --}}
<div class="card border-0 shadow-sm mb-4" id="inventari">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="fw-semibold"><i class="bi bi-journals me-2"></i>Inventari</span>
        @if(auth()->user()->isAdmin())
        <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#newInventoryForm">
            <i class="bi bi-plus-circle me-1"></i>Avvia nuovo inventario
        </button>
        @endif
    </div>
    @if(auth()->user()->isAdmin())
    <div class="collapse {{ $errors->has('name') ? 'show' : '' }}" id="newInventoryForm">
        <div class="card-body border-bottom bg-light">
            <form method="POST" action="{{ route('admin.inventories.store') }}"
                  onsubmit="return confirm('Avviare il nuovo inventario? L\'inventario in corso verrà chiuso e da ora gli operatori registreranno nel nuovo. I dati di quello vecchio restano consultabili.');">
                @csrf
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-6">
                        <label class="form-label fw-semibold mb-1">Nome del nuovo inventario</label>
                        <input type="text" name="name" class="form-control @error('name') is-invalid @enderror"
                               value="{{ old('name', 'Inventario ' . now()->year) }}" maxlength="100" required>
                        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-12 col-md-auto">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-play-fill me-1"></i>Avvia</button>
                    </div>
                </div>
                <div class="form-text">
                    L'inventario in corso viene chiuso: le sue registrazioni, le giacenze Esolver importate e i log restano separati e consultabili.
                    Il nuovo inventario parte vuoto: ricorda di importare le giacenze Esolver aggiornate.
                </div>
            </form>
        </div>
    </div>
    @endif
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Inventario</th>
                        <th>Periodo</th>
                        <th class="text-end">Registrazioni</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($inventories as $inv)
                    <tr class="{{ $currentInventory && $inv->id === $currentInventory->id ? 'table-primary' : '' }}">
                        <td>
                            <span class="fw-semibold">{{ $inv->name }}</span>
                            @if($inv->active)
                                <span class="badge bg-success ms-1">In corso</span>
                            @else
                                <span class="badge bg-secondary ms-1">Chiuso</span>
                            @endif
                            @if($currentInventory && $inv->id === $currentInventory->id)
                                <small class="text-primary ms-1"><i class="bi bi-eye-fill"></i> visualizzato</small>
                            @endif
                            @if(auth()->user()->isAdmin())
                            <form method="POST" action="{{ route('admin.inventories.update', $inv) }}" class="collapse mt-1" id="rename{{ $inv->id }}">
                                @csrf @method('PUT')
                                <div class="input-group input-group-sm" style="max-width: 320px">
                                    <input type="text" name="name" class="form-control" value="{{ $inv->name }}" maxlength="100" required>
                                    <button class="btn btn-outline-primary" type="submit">Salva</button>
                                </div>
                            </form>
                            @endif
                        </td>
                        <td class="text-nowrap"><small>
                            {{ $inv->started_at?->format('d/m/Y') ?? '—' }}
                            &rarr; {{ $inv->closed_at?->format('d/m/Y') ?? ($inv->active ? 'oggi' : '—') }}
                        </small></td>
                        <td class="text-end"><span class="badge bg-primary rounded-pill">{{ $inv->records_count }}</span></td>
                        <td class="text-end text-nowrap">
                            @if(! $currentInventory || $inv->id !== $currentInventory->id)
                            <form method="POST" action="{{ route('inventories.view', $inv) }}" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye me-1"></i>Visualizza</button>
                            </form>
                            @endif
                            @if(auth()->user()->isAdmin())
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse"
                                    data-bs-target="#rename{{ $inv->id }}" title="Rinomina"><i class="bi bi-pencil"></i></button>
                            @if(! $inv->active)
                            <form method="POST" action="{{ route('admin.inventories.activate', $inv) }}" class="d-inline"
                                  onsubmit="return confirm('Rendere di nuovo attivo questo inventario? Gli operatori registreranno qui e l\'inventario in corso verrà chiuso.');">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-outline-warning" title="Riattiva"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                            @endif
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Summary cards --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-primary" id="todayCount">{{ $todayCount }}</div>
                <div class="text-muted small mt-1">Registrazioni oggi</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-success" id="totalCount">{{ $totalCount }}</div>
                <div class="text-muted small mt-1">Totale complessivo</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        @if(auth()->user()->isAdmin())
        <button type="button" class="card border-0 shadow-sm h-100 w-100 p-0 text-reset" id="activeOpsCard"
                data-bs-toggle="collapse" data-bs-target="#activeOpsPanel" aria-expanded="false" title="Mostra chi sono">
            <div class="card-body text-center w-100">
                <div class="display-5 fw-bold text-info" id="activeOpsCount">{{ $activeOperators }}</div>
                <div class="text-muted small mt-1">
                    Operatori attivi
                    <span class="badge bg-success ms-1 d-none" id="activeOpsOnlineBadge"></span>
                </div>
                <div class="small text-primary mt-1"><i class="bi bi-people me-1"></i>Vedi chi sono <i class="bi bi-chevron-down" id="activeOpsChevron"></i></div>
            </div>
        </button>
        @else
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body text-center">
                <div class="display-5 fw-bold text-info">{{ $activeOperators }}</div>
                <div class="text-muted small mt-1">Operatori attivi</div>
            </div>
        </div>
        @endif
    </div>
</div>

@if(auth()->user()->isAdmin())
{{-- Active operators, live (admin only) --}}
<div class="collapse mb-4" id="activeOpsPanel">
    <div class="card border-0 shadow-sm">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="fw-semibold"><i class="bi bi-broadcast me-2 text-success"></i>Operatori attivi in tempo reale</span>
            <small class="text-muted">Aggiornato alle <span id="activeOpsUpdated">—</span> · si aggiorna ogni 15 secondi</small>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Operatore</th>
                            <th>Stato</th>
                            <th class="text-end">Registrazioni oggi</th>
                            <th>Ultima registrazione</th>
                        </tr>
                    </thead>
                    <tbody id="activeOpsBody">
                        <tr><td colspan="4" class="text-center text-muted py-3">Caricamento…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer small text-muted" id="activeOpsNote"></div>
    </div>
</div>
@endif

{{-- By warehouse today --}}
@if($byWarehouse->count())
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header fw-semibold">
        <i class="bi bi-building me-2"></i>Registrazioni oggi per magazzino
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Magazzino</th>
                        <th class="text-end">Registrazioni oggi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($byWarehouse as $wh)
                        @if($wh->inventory_records_count > 0)
                        <tr>
                            <td>{{ $wh->name }} <small class="text-muted">({{ $wh->code }})</small></td>
                            <td class="text-end">
                                <span class="badge bg-primary rounded-pill">{{ $wh->inventory_records_count }}</span>
                            </td>
                        </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

{{-- Last records table --}}
<div class="card border-0 shadow-sm">
    <div class="card-header d-flex align-items-center justify-content-between">
        <span class="fw-semibold"><i class="bi bi-clock-history me-2"></i>Ultime registrazioni</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0" id="lastRecordsTable">
                <thead class="table-light">
                    <tr>
                        <th>Data/Ora</th>
                        <th>Operatore</th>
                        <th>Articolo</th>
                        <th>Magazzino/Area</th>
                        <th class="text-end">Qtà</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($lastRecords as $record)
                    <tr>
                        <td class="text-nowrap">
                            <small>{{ $record->created_at?->format('d/m/Y H:i') }}</small>
                        </td>
                        <td>{{ $record->user?->name }}</td>
                        <td>
                            <div class="fw-semibold">{{ $record->article_code }}</div>
                            <small class="text-muted">{{ Str::limit($record->description, 30) }}</small>
                        </td>
                        <td>
                            <small>{{ $record->warehouse?->name }} / {{ $record->area?->name }}</small>
                        </td>
                        <td class="text-end fw-bold">
                            {{ number_format($record->quantity, 2, ',', '.') }}
                            @if($record->um)
                                <small class="text-muted">{{ $record->um }}</small>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer text-center">
        <a href="{{ route('admin.inventory.index') }}" class="btn btn-sm btn-outline-primary">
            Vedi tutto l'inventario
        </a>
    </div>
</div>
@endsection

@if(auth()->user()->isAdmin())
@section('scripts')
<script>
(function () {
    const panel = document.getElementById('activeOpsPanel');
    const body  = document.getElementById('activeOpsBody');
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let timer = null;

    async function load() {
        try {
            const res = await fetch('{{ route('admin.api.active-operators') }}', { headers: { 'Accept': 'application/json' } });
            if (!res.ok) throw new Error(res.status);
            const d = await res.json();

            document.getElementById('activeOpsCount').textContent = d.total;
            const badge = document.getElementById('activeOpsOnlineBadge');
            if (d.tracking) { badge.textContent = d.online + ' online'; badge.classList.remove('d-none'); }
            document.getElementById('activeOpsUpdated').textContent = d.updated_at;
            document.getElementById('activeOpsNote').textContent = d.tracking
                ? 'Online = ha usato l\'app negli ultimi ' + d.online_minutes + ' minuti. Registrazioni dell\'inventario visualizzato.'
                : 'Lo stato online non è disponibile (le sessioni non sono salvate nel database).';

            if (!d.operators.length) {
                body.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-3">Nessun operatore attivo.</td></tr>';
                return;
            }
            body.innerHTML = d.operators.map(o => {
                const state = !d.tracking ? '<span class="text-muted">—</span>'
                    : o.online ? '<span class="badge bg-success"><i class="bi bi-circle-fill me-1" style="font-size:.5rem;vertical-align:middle"></i>Online</span>'
                    : (o.last_seen ? '<span class="badge bg-light text-dark border">Visto ' + esc(o.last_seen) + '</span>'
                                   : '<span class="badge bg-secondary">Non collegato</span>');
                const last = o.last_record
                    ? '<div class="small"><strong>' + esc(o.last_record.article) + '</strong> · ' + esc(o.last_record.when) + '</div>'
                      + '<div class="small text-muted">' + esc(o.last_record.location) + '</div>'
                    : '<span class="small text-muted">—</span>';
                return '<tr' + (o.online ? '' : ' class="text-muted"') + '>'
                    + '<td><div class="fw-semibold">' + esc(o.name) + '</div><small class="text-muted">' + esc(o.username) + '</small></td>'
                    + '<td>' + state + '</td>'
                    + '<td class="text-end"><span class="badge bg-primary rounded-pill">' + o.today_count + '</span></td>'
                    + '<td>' + last + '</td></tr>';
            }).join('');
        } catch (e) {
            body.innerHTML = '<tr><td colspan="4" class="text-center text-danger py-3">Impossibile aggiornare l\'elenco.</td></tr>';
        }
    }

    panel.addEventListener('show.bs.collapse', () => {
        document.getElementById('activeOpsChevron').className = 'bi bi-chevron-up';
        load(); timer = setInterval(load, 15000);
    });
    panel.addEventListener('hide.bs.collapse', () => {
        document.getElementById('activeOpsChevron').className = 'bi bi-chevron-down';
        clearInterval(timer);
    });
    load(); // online badge on the card right away
})();
</script>
@endsection
@endif

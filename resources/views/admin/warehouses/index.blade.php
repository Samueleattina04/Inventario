@extends('layouts.admin')

@section('title', 'Magazzini e Aree')
@section('breadcrumb')
    <li class="breadcrumb-item active">Magazzini/Aree</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-building me-2 text-primary"></i>Magazzini, Aree e Postazioni</h4>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('admin.warehouses.export') }}" class="btn btn-success">
            <i class="bi bi-file-earmark-excel me-1"></i>Esporta Excel
        </a>
        <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#modal-import">
            <i class="bi bi-upload me-1"></i>Importa Excel
        </button>
        <a href="{{ route('admin.warehouses.create') }}" class="btn btn-primary">
            <i class="bi bi-plus-circle me-1"></i>Nuovo Magazzino
        </a>
    </div>
</div>
@error('file')
    <div class="alert alert-danger py-2">{{ $message }}</div>
@enderror

@if($warehouses->count() > 1)
<div class="d-flex justify-content-end gap-2 mb-2">
    <button type="button" class="btn btn-sm btn-link text-decoration-none" id="wh-expand-all"><i class="bi bi-arrows-expand me-1"></i>Espandi tutti</button>
    <button type="button" class="btn btn-sm btn-link text-decoration-none" id="wh-collapse-all"><i class="bi bi-arrows-collapse me-1"></i>Chiudi tutti</button>
</div>
@endif

@forelse($warehouses as $warehouse)
@php
    // Closed by default; open when coming back from a change to one of its areas or positions
    $whOpen = (int) request('wh') === $warehouse->id
        || (request('area') && $warehouse->areas->contains('id', (int) request('area')));
@endphp
<div class="card border-0 shadow-sm mb-3 wh-card">
    <div class="card-header bg-white border-bottom d-flex align-items-center justify-content-between py-3">
        <div class="wh-toggle d-flex align-items-center flex-grow-1 {{ $whOpen ? '' : 'collapsed' }}" role="button"
             data-bs-toggle="collapse" data-bs-target="#wh-body-{{ $warehouse->id }}"
             aria-expanded="{{ $whOpen ? 'true' : 'false' }}" data-wh="{{ $warehouse->id }}">
            <i class="bi bi-chevron-right wh-chevron me-2 text-muted"></i>
            <span class="fw-bold fs-5">{{ $warehouse->name }}</span>
            <span class="badge bg-secondary ms-2">{{ $warehouse->code }}</span>
            <span class="badge bg-light text-dark border ms-2">{{ $warehouse->areas->count() }} {{ $warehouse->areas->count() === 1 ? 'area' : 'aree' }}</span>
            @if(!$warehouse->active)
                <span class="badge bg-warning text-dark ms-1">Disattivato</span>
            @endif
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-sm btn-outline-success btn-add-area"
                    data-warehouse-id="{{ $warehouse->id }}"
                    data-warehouse-name="{{ $warehouse->name }}"
                    data-store-url="{{ route('admin.warehouses.areas.store', $warehouse) }}">
                <i class="bi bi-plus me-1"></i>Area
            </button>
            <a href="{{ route('admin.warehouses.edit', $warehouse) }}" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-pencil"></i>
            </a>
            <form method="POST" action="{{ route('admin.warehouses.destroy', $warehouse) }}" class="d-inline"
                  onsubmit="return confirm('Eliminare il magazzino {{ addslashes($warehouse->name) }} e tutte le sue aree?')">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
            </form>
        </div>
    </div>
    <div class="collapse wh-body {{ $whOpen ? 'show' : '' }}" id="wh-body-{{ $warehouse->id }}" data-wh="{{ $warehouse->id }}">
    <div class="card-body p-0">
        @if($warehouse->areas->count())
        @if($warehouse->areas->count() >= 12)
        <div class="px-3 pt-3">
            <input type="text" class="form-control form-control-sm area-filter" placeholder="Cerca area o postazione in {{ $warehouse->name }}…" autocomplete="off">
        </div>
        @endif
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr>
                <th>Area</th><th>Codice</th><th>Lati</th><th>Stato</th><th>Postazioni</th><th class="text-end">Azioni</th>
            </tr></thead>
            <tbody>
                @foreach($warehouse->areas as $area)
                <tr class="area-row" data-search="{{ mb_strtolower($area->name . ' ' . $area->code . ' ' . $area->positions->pluck('name')->implode(' ')) }}">
                    <td class="fw-semibold">{{ $area->name }}</td>
                    <td><code>{{ $area->code }}</code></td>
                    <td>
                        @foreach($area->sideList() as $s)<span class="badge bg-info text-dark me-1">{{ $s }}</span>@endforeach
                        @if(! $area->sides)<span class="text-muted small">—</span>@endif
                    </td>
                    <td>
                        @if($area->active)
                            <span class="badge bg-success">Attiva</span>
                        @else
                            <span class="badge bg-secondary">Disattiva</span>
                        @endif
                    </td>
                    <td>
                        <button type="button" class="btn btn-sm {{ $area->positions->count() ? 'btn-outline-dark' : 'btn-outline-secondary' }}"
                                data-bs-toggle="collapse" data-bs-target="#positions-{{ $area->id }}">
                            <i class="bi bi-grid-3x3-gap me-1"></i>{{ $area->positions->count() ?: 'Nessuna' }}
                        </button>
                    </td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-outline-primary me-1 btn-edit-area"
                                data-area-id="{{ $area->id }}"
                                data-area-name="{{ $area->name }}"
                                data-area-code="{{ $area->code }}"
                                data-area-active="{{ $area->active ? '1' : '0' }}" data-area-sides="{{ $area->sides }}"
                                data-update-url="{{ route('admin.warehouses.areas.update', [$warehouse, $area]) }}">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <form method="POST" action="{{ route('admin.warehouses.areas.destroy', [$warehouse, $area]) }}"
                              class="d-inline" onsubmit="return confirm('Eliminare area {{ addslashes($area->name) }}?')">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
                <tr class="collapse positions-row {{ (int) request('area') === $area->id ? 'show' : '' }}" id="positions-{{ $area->id }}" data-area-row>
                    <td colspan="6" class="bg-light ps-4">
                        <div class="small fw-semibold mb-2"><i class="bi bi-grid-3x3-gap me-1"></i>Postazioni di {{ $area->name }}</div>
                        @if($area->positions->count())
                        <table class="table table-sm table-bordered bg-white mb-2">
                            <thead><tr><th>Postazione</th><th style="width:110px">Codice</th><th style="width:130px">Lati</th><th style="width:90px">Stato</th><th class="text-end" style="width:100px"></th></tr></thead>
                            <tbody>
                            @foreach($area->positions as $position)
                                <tr>
                                    <td>{{ $position->name }}</td>
                                    <td><code>{{ $position->code }}</code></td>
                                    <td>
                                        @foreach($position->sideList() as $s)<span class="badge bg-info text-dark me-1">{{ $s }}</span>@endforeach
                                        @if(! $position->sides)<span class="text-muted small">—</span>@endif
                                    </td>
                                    <td>
                                        @if($position->active)
                                            <span class="badge bg-success">Attiva</span>
                                        @else
                                            <span class="badge bg-secondary">Disattiva</span>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-primary py-0 btn-edit-position"
                                                data-name="{{ $position->name }}" data-code="{{ $position->code }}"
                                                data-active="{{ $position->active ? '1' : '0' }}" data-sides="{{ $position->sides }}"
                                                data-update-url="{{ route('admin.warehouses.positions.update', [$warehouse, $area, $position]) }}">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" action="{{ route('admin.warehouses.positions.destroy', [$warehouse, $area, $position]) }}"
                                              class="d-inline" onsubmit="return confirm('Eliminare la postazione {{ addslashes($position->name) }}?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                        @else
                        <div class="small text-muted mb-2">Nessuna postazione: l'operatore sceglie solo l'area.</div>
                        @endif
                        <form method="POST" action="{{ route('admin.warehouses.positions.store', [$warehouse, $area]) }}" class="row g-2 align-items-center">
                            @csrf
                            <div class="col-sm-4"><input type="text" name="name" class="form-control form-control-sm" placeholder="Nuova postazione (es. Scaffale A1)" required></div>
                            <div class="col-sm-2"><input type="text" name="code" class="form-control form-control-sm" placeholder="Codice (facoltativo)" style="text-transform:uppercase"></div>
                            <div class="col-sm-3 small text-nowrap" title="Se spunti dei lati, l'operatore dovrà scegliere anche il lato">
                                Lati:
                                @foreach(\App\Models\Position::SIDES as $s => $label)
                                    <label class="ms-1"><input type="checkbox" name="sides[]" value="{{ $s }}" class="form-check-input"> {{ $s }}</label>
                                @endforeach
                            </div>
                            <input type="hidden" name="active" value="1">
                            <div class="col-sm-3 d-grid"><button type="submit" class="btn btn-sm btn-success"><i class="bi bi-plus me-1"></i>Aggiungi</button></div>
                        </form>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @else
        <p class="text-center text-muted py-3 mb-0">
            Nessuna area.
            <a href="#" class="btn-add-area"
               data-warehouse-id="{{ $warehouse->id }}"
               data-warehouse-name="{{ $warehouse->name }}"
               data-store-url="{{ route('admin.warehouses.areas.store', $warehouse) }}">
               Aggiungi la prima area
            </a>.
        </p>
        @endif
    </div>
    </div>
</div>
@empty
<div class="text-center py-5 text-muted">
    <i class="bi bi-building display-4 d-block mb-3"></i>
    Nessun magazzino. <a href="{{ route('admin.warehouses.create') }}">Crea il primo magazzino</a>.
</div>
@endforelse

{{-- Import: choose file --}}
<div class="modal fade" id="modal-import" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ route('admin.warehouses.import') }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-upload me-2"></i>Importa magazzini e aree</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="file" name="file" class="form-control mb-3" accept=".xlsx,.xls" required>
                    <div class="small text-muted">
                        Usa lo stesso formato del file <strong>Esporta Excel</strong>: una riga per area, con il magazzino ripetuto su ogni riga
                        (un magazzino senza aree ha una riga con le colonne dell'area vuote).
                        <ul class="mb-0 mt-2 ps-3">
                            <li>Magazzini e aree sono riconosciuti dal <strong>codice</strong>: un codice nuovo crea un magazzino o un'area.
                                Se il codice di un'area o di una postazione è vuoto, vengono riconosciute dal <strong>nome</strong>; se non esistono, il codice viene assegnato in automatico.</li>
                            <li>Le colonne <strong>Postazione</strong> (scaffale, fila…) sono facoltative: una riga per postazione, con magazzino e area ripetuti.</li>
                            <li>Le colonne Sì/No accettano <code>SI</code> o <code>NO</code>. Una cella vuota lascia il valore attuale.</li>
                            <li>Le colonne <strong>Lati postazione</strong> e <strong>Lati area</strong> (facoltative) indicano i lati tra cui l'operatore sceglie, es. <code>SX,CN,DX</code>; <code>NO</code> li toglie. I lati dell'area valgono se l'area non ha postazioni.</li>
                            <li>Quello che non c'è nel file <strong>non viene eliminato</strong>.</li>
                        </ul>
                        Prima di salvare vedrai l'elenco delle modifiche e potrai escluderne alcune.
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

@if($importPreview)
@include('admin.warehouses.import-preview', ['preview' => $importPreview])
@endif

{{-- Single Add Area Modal --}}
<div class="modal fade" id="modal-add-area" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" id="form-add-area" action="">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Aggiungi Area — <span id="add-area-warehouse-name"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Nome area <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required placeholder="Es. Area 1, Scaffale Nord...">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Codice <span class="text-danger">*</span></label>
                        <input type="text" name="code" class="form-control" required placeholder="Es. A1, SN..." style="text-transform:uppercase">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Lati</label>
                        <div>
                            @foreach(\App\Models\Position::SIDES as $s => $label)
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input add-area-side" type="checkbox" name="sides[]" value="{{ $s }}" id="add-area-side-{{ $s }}">
                                    <label class="form-check-label" for="add-area-side-{{ $s }}">{{ $s }} — {{ $label }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div class="form-text">Se spunti dei lati, l'operatore dovrà scegliere anche il lato (vale se l'area non ha postazioni).</div>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="active" value="1" id="add-active" checked>
                        <label class="form-check-label" for="add-active">Area attiva</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-plus-circle me-1"></i>Aggiungi</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Edit Position Modal --}}
<div class="modal fade" id="modal-edit-position" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" id="form-edit-position" action="">
                @csrf @method('PUT')
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Modifica Postazione</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Nome <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="edit-position-name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Codice <span class="text-danger">*</span></label>
                        <input type="text" name="code" id="edit-position-code" class="form-control" required style="text-transform:uppercase">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Lati</label>
                        <div>
                            @foreach(\App\Models\Position::SIDES as $s => $label)
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input edit-position-side" type="checkbox" name="sides[]" value="{{ $s }}" id="edit-position-side-{{ $s }}">
                                    <label class="form-check-label" for="edit-position-side-{{ $s }}">{{ $s }} — {{ $label }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div class="form-text">Se spunti dei lati, l'operatore dovrà scegliere anche il lato. Nessuna spunta: niente menu "Lato".</div>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="active" value="1" id="edit-position-active">
                        <label class="form-check-label" for="edit-position-active">Postazione attiva</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Single Edit Area Modal --}}
<div class="modal fade" id="modal-edit-area" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" id="form-edit-area" action="">
                @csrf @method('PUT')
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Modifica Area</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Nome area <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="edit-area-name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Codice <span class="text-danger">*</span></label>
                        <input type="text" name="code" id="edit-area-code" class="form-control" required style="text-transform:uppercase">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Lati</label>
                        <div>
                            @foreach(\App\Models\Position::SIDES as $s => $label)
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input edit-area-side" type="checkbox" name="sides[]" value="{{ $s }}" id="edit-area-side-{{ $s }}">
                                    <label class="form-check-label" for="edit-area-side-{{ $s }}">{{ $s }} — {{ $label }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div class="form-text">Se spunti dei lati, l'operatore dovrà scegliere anche il lato (vale se l'area non ha postazioni).</div>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="active" value="1" id="edit-active">
                        <label class="form-check-label" for="edit-active">Area attiva</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@section('extra-styles')
        .wh-toggle { cursor: pointer; user-select: none; }
        .wh-chevron { transition: transform .2s; }
        .wh-toggle:not(.collapsed) .wh-chevron { transform: rotate(90deg); }
@endsection

@section('scripts')
<script>
// Warehouses closed by default; the ones opened are remembered on this browser
(function () {
    const KEY = 'inventario-admin-open-warehouses';
    let open = [];
    try { open = JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) {}
    const save = () => localStorage.setItem(KEY, JSON.stringify(open));
    document.querySelectorAll('.wh-body').forEach(function (body) {
        const id = body.dataset.wh;
        if (open.includes(id) && !body.classList.contains('show')) {
            body.classList.add('show');
            const t = document.querySelector('.wh-toggle[data-wh="' + id + '"]');
            if (t) { t.classList.remove('collapsed'); t.setAttribute('aria-expanded', 'true'); }
        }
        body.addEventListener('shown.bs.collapse', e => { if (e.target === body && !open.includes(id)) { open.push(id); save(); } });
        body.addEventListener('hidden.bs.collapse', e => { if (e.target === body) { open = open.filter(x => x !== id); save(); } });
    });
    const all = (show) => document.querySelectorAll('.wh-body').forEach(b => bootstrap.Collapse.getOrCreateInstance(b, { toggle: false })[show ? 'show' : 'hide']());
    document.getElementById('wh-expand-all')?.addEventListener('click', () => all(true));
    document.getElementById('wh-collapse-all')?.addEventListener('click', () => all(false));
})();

document.querySelectorAll('.btn-add-area').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        document.getElementById('add-area-warehouse-name').textContent = this.dataset.warehouseName;
        document.getElementById('form-add-area').action = this.dataset.storeUrl;
        document.querySelector('#form-add-area input[name="name"]').value = '';
        document.querySelector('#form-add-area input[name="code"]').value = '';
        document.getElementById('add-active').checked = true;
        document.querySelectorAll('.add-area-side').forEach(cb => cb.checked = false);
        new bootstrap.Modal(document.getElementById('modal-add-area')).show();
    });
});

document.querySelectorAll('.btn-edit-area').forEach(function(btn) {
    btn.addEventListener('click', function() {
        document.getElementById('form-edit-area').action = this.dataset.updateUrl;
        document.getElementById('edit-area-name').value = this.dataset.areaName;
        document.getElementById('edit-area-code').value = this.dataset.areaCode;
        document.getElementById('edit-active').checked = this.dataset.areaActive === '1';
        const sides = (this.dataset.areaSides || '').split(',');
        document.querySelectorAll('.edit-area-side').forEach(cb => cb.checked = sides.includes(cb.value));
        new bootstrap.Modal(document.getElementById('modal-edit-area')).show();
    });
});

document.querySelectorAll('.btn-edit-position').forEach(function(btn) {
    btn.addEventListener('click', function() {
        document.getElementById('form-edit-position').action = this.dataset.updateUrl;
        document.getElementById('edit-position-name').value = this.dataset.name;
        document.getElementById('edit-position-code').value = this.dataset.code;
        document.getElementById('edit-position-active').checked = this.dataset.active === '1';
        const sides = (this.dataset.sides || '').split(',');
        document.querySelectorAll('.edit-position-side').forEach(cb => cb.checked = sides.includes(cb.value));
        new bootstrap.Modal(document.getElementById('modal-edit-position')).show();
    });
});

// Filter the areas of a warehouse (by area name, code or one of its positions)
document.querySelectorAll('.area-filter').forEach(function(input) {
    input.addEventListener('input', function() {
        const words = this.value.toLowerCase().split(/\s+/).filter(Boolean);
        this.closest('.card-body').querySelectorAll('tr.area-row').forEach(function(row) {
            const match = words.every(w => row.dataset.search.includes(w));
            row.classList.toggle('d-none', !match);
            const positions = row.nextElementSibling;
            if (positions && positions.hasAttribute('data-area-row') && !match) positions.classList.remove('show');
        });
    });
});

// Back from saving a position: scroll to its area
const openPositions = document.querySelector('.positions-row.show');
if (openPositions) openPositions.scrollIntoView({ block: 'center' });
</script>
@endsection

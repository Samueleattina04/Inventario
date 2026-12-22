@extends('layouts.app')

@section('title', 'Seleziona Posizione')

@section('content')
<div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-primary text-white py-3">
                <h5 class="mb-0 fw-bold">
                    <i class="bi bi-geo-alt-fill me-2"></i>Seleziona Magazzino, Area e Postazione
                </h5>
            </div>
            <div class="card-body p-3 p-md-4">
                @if ($errors->any())
                    <div class="alert alert-danger">
                        @foreach ($errors->all() as $error)
                            <div><i class="bi bi-exclamation-circle me-1"></i>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                <form method="POST" action="{{ route('location') }}" id="locationForm">
                    @csrf

                    <div class="mb-3">
                        <label for="warehouse_id" class="form-label fw-semibold fs-5">
                            <i class="bi bi-building me-1"></i>Magazzino
                        </label>
                        <select
                            id="warehouse_id"
                            name="warehouse_id"
                            class="form-select form-select-lg @error('warehouse_id') is-invalid @enderror"
                            onchange="updateAreas(this.value)"
                        >
                            <option value="">— Seleziona magazzino —</option>
                            @foreach($warehouses as $warehouse)
                                <option
                                    value="{{ $warehouse->id }}"
                                    data-areas="{{ json_encode($warehouse->activeAreas->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn($a) => ['id' => $a->id, 'name' => $a->name, 'code' => $a->code, 'sides' => $a->sideList(), 'positions' => $a->activePositions->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn($p) => ['id' => $p->id, 'name' => $p->name, 'sides' => $p->sideList()])->values()])->values()) }}"
                                    {{ old('warehouse_id', $errors->hasAny(['position_id', 'side']) ? session('warehouse_id') : '') == $warehouse->id ? 'selected' : '' }}
                                >
                                    {{ $warehouse->name }} ({{ $warehouse->code }})
                                </option>
                            @endforeach
                        </select>
                        @error('warehouse_id')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-4" id="areaSection">
                        <label for="area_id" class="form-label fw-semibold fs-5">
                            <i class="bi bi-layers me-1"></i>Area
                        </label>
                        <input type="text" id="areaFilter" class="form-control mb-2 d-none" placeholder="Cerca area…" autocomplete="off">
                        <select
                            id="area_id"
                            name="area_id"
                            class="form-select form-select-lg @error('area_id') is-invalid @enderror"
                            disabled
                        >
                            <option value="">— Prima seleziona un magazzino —</option>
                        </select>
                        @error('area_id')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                        <div id="areaAlert" class="alert alert-warning mt-2 d-none">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>Seleziona un'area.
                        </div>
                    </div>

                    <div class="mb-4 d-none" id="positionSection">
                        <label for="position_id" class="form-label fw-semibold fs-5">
                            <i class="bi bi-grid-3x3-gap me-1"></i>Postazione
                        </label>
                        <input type="text" id="positionFilter" class="form-control mb-2 d-none" placeholder="Cerca postazione…" autocomplete="off">
                        <select
                            id="position_id"
                            name="position_id"
                            class="form-select form-select-lg @error('position_id') is-invalid @enderror"
                        ></select>
                        @error('position_id')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                        <div id="positionAlert" class="alert alert-warning mt-2 d-none">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>Seleziona una postazione.
                        </div>
                    </div>

                    <div class="mb-4 d-none" id="sideSection">
                        <label for="side" class="form-label fw-semibold fs-5">
                            <i class="bi bi-signpost-split me-1"></i>Lato
                        </label>
                        <select id="side" name="side" class="form-select form-select-lg @error('side') is-invalid @enderror"></select>
                        @error('side')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                        <div id="sideAlert" class="alert alert-warning mt-2 d-none">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>Seleziona il lato.
                        </div>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-success btn-lg" id="submitBtn" disabled>
                            <i class="bi bi-play-fill me-2"></i>Inizia Inventario
                        </button>
                    </div>
                </form>
            </div>
        </div>

        @if(session('warehouse_name'))
            <div class="card border-0 shadow-sm mt-3">
                <div class="card-body py-2 px-3">
                    <small class="text-muted">
                        <i class="bi bi-clock-history me-1"></i>Ultima posizione:
                        <strong>{{ session('warehouse_name') }} / {{ session('area_name') }}</strong>
                    </small>
                    <a href="{{ route('scan') }}" class="btn btn-sm btn-outline-primary ms-2">
                        <i class="bi bi-arrow-right-circle"></i> Continua
                    </a>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@section('scripts')
<script>
const warehouseSelect = document.getElementById('warehouse_id');
const areaSelect      = document.getElementById('area_id');
const positionSelect  = document.getElementById('position_id');
const positionSection = document.getElementById('positionSection');
const areaFilter      = document.getElementById('areaFilter');
const positionFilter  = document.getElementById('positionFilter');
const submitBtn       = document.getElementById('submitBtn');
const areaAlert       = document.getElementById('areaAlert');
const positionAlert   = document.getElementById('positionAlert');
const FILTER_FROM     = 12; // show the search box for lists at least this long

let areas = [];               // areas of the chosen warehouse
let warehouseHasAreas = false;
let oldAreaId     = '{{ old('area_id', $errors->hasAny(['position_id', 'side']) ? session('area_id') : '') }}';
let oldPositionId = '{{ old('position_id', $errors->has('side') ? session('position_id') : '') }}';
let oldSide       = '{{ old('side') }}';
const sideSelect  = document.getElementById('side');
const sideSection = document.getElementById('sideSection');
const sideAlert   = document.getElementById('sideAlert');
const SIDE_LABELS = @json(\App\Models\Position::SIDES);

function currentArea() {
    return areas.find(a => String(a.id) === areaSelect.value) || null;
}
function areaNeedsPosition() {
    const a = currentArea();
    return !!(a && a.positions && a.positions.length);
}
function currentPosition() {
    const a = currentArea();
    return a && a.positions ? (a.positions.find(p => String(p.id) === positionSelect.value) || null) : null;
}
// Sides of the chosen position, or of the area when it has no positions
function currentSides() {
    const a = currentArea();
    if (!a) return [];
    if (a.positions && a.positions.length) {
        const p = currentPosition();
        return p && p.sides ? p.sides : [];
    }
    return a.sides || [];
}
function positionNeedsSide() {
    return currentSides().length > 0;
}
function refreshSubmit() {
    submitBtn.disabled = (warehouseHasAreas && !areaSelect.value) || (areaNeedsPosition() && !positionSelect.value)
        || (positionNeedsSide() && !sideSelect.value);
}
// Only positions with sides (left / centre / right) show the "Lato" menu
function updateSides() {
    sideAlert.classList.add('d-none');
    const sides = currentSides();
    const keep = sideSelect.value || oldSide;
    oldSide = '';
    sideSection.classList.toggle('d-none', !sides.length);
    sideSelect.innerHTML = '<option value="">— Seleziona lato —</option>'
        + sides.map(s => `<option value="${s}">${s} — ${SIDE_LABELS[s] || s}</option>`).join('');
    if (sides.includes(keep)) sideSelect.value = keep;
    if (sides.length === 1) sideSelect.value = sides[0];
}

// Fill a select with items whose name matches the filter text; keeps the current value when still listed
function fillSelect(select, items, placeholder, filterText, keep) {
    const words = (filterText || '').toLowerCase().split(/\s+/).filter(Boolean);
    const shown = items.filter(it => words.every(w => it.name.toLowerCase().includes(w)));
    select.innerHTML = '';
    const first = document.createElement('option');
    first.value = '';
    first.textContent = shown.length ? placeholder : '— Nessun risultato —';
    select.appendChild(first);
    shown.forEach(it => {
        const opt = document.createElement('option');
        opt.value = it.id;
        opt.textContent = it.name;
        select.appendChild(opt);
    });
    if (keep && shown.some(it => String(it.id) === String(keep))) select.value = keep;
    // A single match is selected straight away
    if (!select.value && shown.length === 1 && words.length) select.value = shown[0].id;
}

function updatePositions() {
    positionAlert.classList.add('d-none');
    const a = currentArea();
    const list = a && a.positions ? a.positions : [];
    if (!list.length) {
        positionSection.classList.add('d-none');
        positionSelect.innerHTML = '';
        positionFilter.value = '';
        updateSides();
        refreshSubmit();
        return;
    }
    positionSection.classList.remove('d-none');
    positionFilter.classList.toggle('d-none', list.length < FILTER_FROM);
    fillSelect(positionSelect, list, '— Seleziona postazione —', positionFilter.value, positionSelect.value || oldPositionId);
    if (list.length === 1) positionSelect.value = list[0].id;
    oldPositionId = '';
    updateSides();
    refreshSubmit();
}

function updateAreas(warehouseId) {
    areaSelect.innerHTML = '';
    areaSelect.disabled  = true;
    areaAlert.classList.add('d-none');
    areaFilter.value = '';
    areaFilter.classList.add('d-none');
    positionFilter.value = '';
    warehouseHasAreas = false;
    areas = [];

    if (!warehouseId) {
        areaSelect.innerHTML = '<option value="">— Prima seleziona un magazzino —</option>';
        updatePositions();
        submitBtn.disabled = true;
        return;
    }

    const option = warehouseSelect.querySelector(`option[value="${warehouseId}"]`);
    if (!option) return;
    areas = JSON.parse(option.dataset.areas || '[]');

    if (areas.length === 0) {
        // Magazzino senza aree: si può procedere subito
        areaSelect.innerHTML = '<option value="">Nessuna area</option>';
        updatePositions();
        submitBtn.disabled = false;
        return;
    }

    // Magazzino con aree: area obbligatoria
    warehouseHasAreas = true;
    areaFilter.classList.toggle('d-none', areas.length < FILTER_FROM);
    fillSelect(areaSelect, areas, '— Seleziona area —', '', oldAreaId);
    oldAreaId = '';
    areaSelect.disabled = false;
    updatePositions();
}

areaSelect.addEventListener('change', function () {
    areaAlert.classList.add('d-none');
    positionFilter.value = '';
    positionSelect.value = '';
    updatePositions();
});
positionSelect.addEventListener('change', function () {
    positionAlert.classList.add('d-none');
    updateSides();
    refreshSubmit();
});
sideSelect.addEventListener('change', function () {
    sideAlert.classList.add('d-none');
    refreshSubmit();
});
areaFilter.addEventListener('input', function () {
    const keep = areaSelect.value;
    fillSelect(areaSelect, areas, '— Seleziona area —', this.value, keep);
    if (areaSelect.value !== keep) { positionFilter.value = ''; positionSelect.value = ''; }
    updatePositions();
});
positionFilter.addEventListener('input', function () {
    const a = currentArea();
    fillSelect(positionSelect, a ? a.positions : [], '— Seleziona postazione —', this.value, positionSelect.value);
    updateSides();
    refreshSubmit();
});
// Enter in a search box must not submit the form
[areaFilter, positionFilter].forEach(el => el.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); }));

document.getElementById('locationForm').addEventListener('submit', function (e) {
    if (warehouseHasAreas && !areaSelect.value) {
        e.preventDefault();
        areaAlert.classList.remove('d-none');
        areaSelect.focus();
        return;
    }
    if (areaNeedsPosition() && !positionSelect.value) {
        e.preventDefault();
        positionAlert.classList.remove('d-none');
        positionSelect.focus();
        return;
    }
    if (positionNeedsSide() && !sideSelect.value) {
        e.preventDefault();
        sideAlert.classList.remove('d-none');
        sideSelect.focus();
    }
});

window.addEventListener('DOMContentLoaded', function () {
    if (warehouseSelect.value) updateAreas(warehouseSelect.value);
});
</script>
@endsection

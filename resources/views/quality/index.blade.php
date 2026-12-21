@extends('layouts.admin')

@section('title', 'Controllo lotti Qualità')
@section('breadcrumb')
    <li class="breadcrumb-item active">Controllo lotti</li>
@endsection

@use('App\Services\QualityLotCheckService', 'Q')
@php
    $num = fn ($n, $dec = 2) => rtrim(rtrim(number_format((float) $n, $dec, ',', '.'), '0'), ',');
    $low = fn ($v) => mb_strtolower(trim((string) $v));
    // Detail columns shown in the unit header / highlighted; the others go in "Tutti i valori"
    $headerCols = ['unità logistica', 'unita logistica', 'safety', 'esito', 'giudizio', 'extra/normal'];
    $mainCols   = ['motivo sintetico', 'motivo safety (valori e fonti)', 'nota giudizio'];
@endphp

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-clipboard2-check me-2 text-primary"></i>Controllo lotti Qualità</h4>
</div>

{{-- File in use + inventory --}}
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-12 col-lg-6">
                <div class="form-label fw-semibold mb-1">File della Qualità in uso</div>
                @if($latest)
                    <div>
                        <i class="bi bi-file-earmark-excel text-success me-1"></i><strong>{{ $latest['file_name'] }}</strong>
                        <a href="{{ route('quality.download') }}" class="small ms-1"><i class="bi bi-download"></i> scarica</a>
                    </div>
                    <div class="small text-muted">
                        Caricato il {{ \Illuminate\Support\Carbon::parse($latest['uploaded_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
                        da {{ $latest['uploaded_by'] }} · {{ count($latest['lots']) }} lotti,
                        {{ array_sum(array_column($latest['lots'], 'units')) }} unità logistiche
                    </div>
                @else
                    <div class="text-muted">Nessun file caricato: carica il file della Qualità qui sotto.</div>
                @endif
            </div>
            <div class="col-12 col-md-7 col-lg-4">
                <form method="GET" action="{{ route('quality.index') }}" class="m-0">
                    <label class="form-label fw-semibold">Confronta con l'inventario</label>
                    <select name="inventory_id" class="form-select" onchange="this.form.submit()">
                        @foreach($inventories as $inv)
                            <option value="{{ $inv->id }}" {{ $selectedId === $inv->id ? 'selected' : '' }}>
                                {{ $inv->name }} — {{ $inv->active ? 'In corso' : 'Chiuso' }}
                            </option>
                        @endforeach
                    </select>
                </form>
            </div>
            <div class="col-12 col-md-5 col-lg-2">
                <button class="btn {{ $latest ? 'btn-outline-primary' : 'btn-primary' }} w-100" type="button"
                        data-bs-toggle="collapse" data-bs-target="#uploadBox">
                    <i class="bi bi-upload me-1"></i>{{ $latest ? 'Carica nuovo file' : 'Carica file' }}
                </button>
            </div>
        </div>

        <div class="collapse {{ $latest && ! $errors->any() ? '' : 'show' }}" id="uploadBox">
            <form method="POST" action="{{ route('quality.check') }}" enctype="multipart/form-data" class="row g-3 align-items-end border-top pt-3 mt-3">
                @csrf
                <input type="hidden" name="inventory_id" value="{{ $selectedId }}">
                <div class="col-12 col-lg-8">
                    <label class="form-label fw-semibold">File Excel (.xlsx)</label>
                    <input type="file" name="file" class="form-control @error('file') is-invalid @enderror" accept=".xlsx,.xls" required>
                    @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-lg-4">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-cloud-arrow-up me-1"></i>Carica e confronta</button>
                </div>
                <div class="col-12">
                    <div class="form-text">
                        Il file deve avere la colonna <strong>Lotto</strong> (es. l'export <em>Safety per Unit</em>: una riga per unità logistica).
                        Sostituisce il file in uso, che resta fino al prossimo caricamento.
                        Un lotto risulta inventariato se coincide con il lotto Esolver o con il lotto OMNI di una registrazione
                        (maiuscole e spazi non contano; le registrazioni nascoste non vengono considerate).
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

@if($result)
    @php
        $sections = [
            'in_both'        => ['Nel file e inventariati', 'success', 'bi-check2-circle'],
            'only_file'      => ['Nel file ma non inventariati', 'danger', 'bi-exclamation-octagon'],
            'only_inventory' => ['Inventariati ma non nel file', 'warning', 'bi-question-circle'],
        ];
        // Filter values with the number of lots that have them
        $safetyValues = $judgementValues = [];
        foreach (array_merge($result['in_both'], $result['only_file']) as $lot) {
            foreach (array_unique(array_filter(array_column($lot['details'] ?? [], 'safety'))) as $v) {
                $safetyValues[$v] = ($safetyValues[$v] ?? 0) + 1;
            }
            foreach (array_unique(array_filter(array_column($lot['details'] ?? [], 'judgement'))) as $v) {
                $judgementValues[$v] = ($judgementValues[$v] ?? 0) + 1;
            }
        }
        $byRank = fn ($a, $b) => Q::safetyRank($a) <=> Q::safetyRank($b) ?: strnatcasecmp($a, $b);
        uksort($safetyValues, $byRank);
        uksort($judgementValues, $byRank);
    @endphp

    <ul class="nav nav-pills gap-2 mb-3" role="tablist">
        @foreach($sections as $key => [$label, $color, $icon])
            <li class="nav-item" role="presentation">
                <button class="nav-link border border-{{ $color }} {{ $loop->first ? 'active' : '' }}" data-bs-toggle="pill"
                        data-bs-target="#tab-{{ $key }}" type="button" role="tab">
                    <i class="bi {{ $icon }} me-1 text-{{ $color }}"></i>{{ $label }}
                    <span class="badge bg-{{ $color }} {{ $color === 'warning' ? 'text-dark' : '' }} ms-1" data-count="{{ $key }}">{{ count($result[$key]) }}</span>
                </button>
            </li>
        @endforeach
    </ul>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2">
            <div class="row g-2 align-items-center">
                <div class="col-12 col-md-4">
                    <input type="search" id="lotSearch" class="form-control" placeholder="Cerca lotto, articolo, motivo…" autocomplete="off">
                </div>
                <div class="col-6 col-md-3">
                    <select id="filterJudgement" class="form-select">
                        <option value="">Giudizio: tutti</option>
                        @foreach($judgementValues as $v => $n)
                            <option value="{{ $low($v) }}">{{ $v }} ({{ $n }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <select id="filterSafety" class="form-select">
                        <option value="">Esito safety: tutti</option>
                        @foreach($safetyValues as $v => $n)
                            <option value="{{ $low($v) }}">{{ $v }} ({{ $n }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-2 d-flex gap-2">
                    <button type="button" id="expandAll" class="btn btn-outline-secondary flex-fill" title="Espandi / chiudi tutti">
                        <i class="bi bi-arrows-expand"></i>
                    </button>
                    <button type="button" id="resetFilters" class="btn btn-outline-secondary flex-fill" title="Azzera filtri">
                        <i class="bi bi-x-lg"></i>
                    </button>
                </div>
            </div>
            <div class="small text-muted mt-1">Tocca un lotto per vedere tutte le sue unità logistiche con i dettagli del file.
                I filtri mostrano i lotti che hanno almeno un'unità con quel valore.</div>
        </div>
    </div>

    <div class="tab-content">
        @foreach($sections as $key => [$label, $color, $icon])
        @php $fromFile = $key !== 'only_inventory'; $cols = $key === 'in_both' ? 8 : ($key === 'only_file' ? 6 : 4); @endphp
        <div class="tab-pane fade {{ $loop->first ? 'show active' : '' }}" id="tab-{{ $key }}" role="tabpanel">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    @if(empty($result[$key]))
                        <div class="text-center text-muted py-5">Nessun lotto.</div>
                    @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 lot-table" data-section="{{ $key }}">
                            <thead class="table-light">
                                <tr>
                                    <th>Lotto</th>
                                    <th>Articolo</th>
                                    @if($fromFile)
                                        <th>Safety (unità)</th>
                                        <th>Giudizio</th>
                                        <th>Mag. file</th>
                                        <th class="text-end">Saldo kg (file)</th>
                                    @endif
                                    @if($key !== 'only_file')
                                        <th class="text-end">Quantità inventariata</th>
                                        <th>Magazzini inventario</th>
                                    @endif
                                </tr>
                            </thead>
                            @foreach($result[$key] as $row)
                                @php
                                    $inv = $key === 'only_inventory' ? $row : ($row['inventory'] ?? null);
                                    $details = $row['details'] ?? [];
                                    $judgementCounts = array_count_values(array_filter(array_column($details, 'judgement')));
                                    uksort($judgementCounts, $byRank);
                                @endphp
                                <tbody class="lot-group"
                                       data-safety="|{{ implode('|', array_map($low, array_column($details, 'safety'))) }}|"
                                       data-judgement="|{{ implode('|', array_map($low, array_column($details, 'judgement'))) }}|">
                                    <tr class="{{ $fromFile ? 'lot-row' : '' }}" style="{{ $fromFile ? 'cursor:pointer' : '' }}">
                                        <td class="text-nowrap">
                                            @if($fromFile)<i class="bi bi-chevron-right lot-chevron me-1 text-muted"></i>@endif
                                            <code>{{ $row['lot'] }}</code>
                                            @if($inv && $inv['omni_lots'])
                                                <div class="small text-muted">OMNI: {{ implode(', ', $inv['omni_lots']) }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="small fw-semibold">{{ implode(', ', $row['articles']) ?: '—' }}</div>
                                            <div class="small text-muted">{{ $row['description'] }}</div>
                                        </td>
                                        @if($fromFile)
                                            <td>
                                                @forelse($row['safety'] as $s => $n)
                                                    <span class="badge {{ Q::badgeClass($s) }}">{{ $s }} · {{ $n }}</span>
                                                @empty
                                                    <span class="text-muted">—</span>
                                                @endforelse
                                            </td>
                                            <td>
                                                @forelse($judgementCounts as $g => $n)
                                                    <span class="badge {{ Q::badgeClass($g) }}">{{ $g }}{{ count($details) > 1 ? ' · ' . $n : '' }}</span>
                                                @empty
                                                    <span class="text-muted">—</span>
                                                @endforelse
                                            </td>
                                            <td class="small">{{ implode(', ', $row['mags']) ?: '—' }}</td>
                                            <td class="text-end text-nowrap">{{ $row['kg'] !== null ? $num($row['kg']) : '—' }}</td>
                                        @endif
                                        @if($key !== 'only_file')
                                            <td class="text-end text-nowrap">
                                                @foreach($inv['qty'] as $um => $q)
                                                    <div>{{ $num($q, 4) }} <small class="text-muted">{{ $um }}</small></div>
                                                @endforeach
                                            </td>
                                            <td class="small">{{ implode(', ', $inv['warehouses']) ?: '—' }}</td>
                                        @endif
                                    </tr>
                                    @if($fromFile)
                                    <tr class="lot-detail d-none">
                                        <td colspan="{{ $cols }}" class="bg-light p-2 p-md-3">
                                            <div class="small fw-semibold mb-2">{{ count($details) }} {{ count($details) === 1 ? 'unità logistica' : 'unità logistiche' }} nel file</div>
                                            <div class="row g-2">
                                            @foreach($details as $i => $d)
                                                @php
                                                    $fields = $d['fields'];
                                                    $extra = collect($fields)->first(fn ($v, $k) => $low($k) === 'extra/normal');
                                                    $main = collect($fields)->filter(fn ($v, $k) => in_array($low($k), $mainCols, true));
                                                    $rest = collect($fields)->reject(fn ($v, $k) => in_array($low($k), $headerCols, true) || in_array($low($k), $mainCols, true));
                                                @endphp
                                                <div class="col-12 unit-card" data-safety="{{ $low($d['safety']) }}" data-judgement="{{ $low($d['judgement']) }}">
                                                    <div class="card border-start border-4 {{ str_replace(['bg-', ' text-dark'], ['border-', ''], Q::badgeClass($d['safety'] ?: $d['judgement'])) }}">
                                                        <div class="card-body p-2">
                                                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                                                <strong>{{ $d['unit'] !== '' ? $d['unit'] : 'Unità ' . ($i + 1) }}</strong>
                                                                @if($d['safety'] !== '')<span class="badge {{ Q::badgeClass($d['safety']) }}">Esito: {{ $d['safety'] }}</span>@endif
                                                                @if($d['judgement'] !== '')<span class="badge {{ Q::badgeClass($d['judgement']) }}">Giudizio: {{ $d['judgement'] }}</span>@endif
                                                                @if($extra)<span class="badge bg-info text-dark">{{ $extra }}</span>@endif
                                                            </div>
                                                            @foreach($main as $label => $value)
                                                                <div class="small mb-1"><span class="text-muted">{{ $label }}:</span> <span style="white-space:pre-line">{{ $value }}</span></div>
                                                            @endforeach
                                                            @if($rest->isNotEmpty())
                                                                <div class="row g-1 mt-1 small">
                                                                    @foreach($rest as $label => $value)
                                                                        <div class="col-6 col-md-4 col-xl-3">
                                                                            <div class="text-muted text-truncate" title="{{ $label }}">{{ $label }}</div>
                                                                            <div class="fw-semibold text-break">{{ $value }}</div>
                                                                        </div>
                                                                    @endforeach
                                                                </div>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            @endforeach
                                            </div>
                                        </td>
                                    </tr>
                                    @endif
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                    @endif
                </div>
            </div>
        </div>
        @endforeach
    </div>
@endif
@endsection

@section('scripts')
<script>
(function () {
    const search = document.getElementById('lotSearch');
    if (!search) return;
    const fJudgement = document.getElementById('filterJudgement');
    const fSafety = document.getElementById('filterSafety');

    function toggle(group, open) {
        const detail = group.querySelector('.lot-detail');
        if (!detail) return;
        detail.classList.toggle('d-none', !open);
        const chev = group.querySelector('.lot-chevron');
        if (chev) chev.className = 'bi lot-chevron me-1 text-muted ' + (open ? 'bi-chevron-down' : 'bi-chevron-right');
    }
    document.querySelectorAll('.lot-row').forEach(tr => tr.addEventListener('click', () => {
        const group = tr.closest('.lot-group');
        toggle(group, group.querySelector('.lot-detail').classList.contains('d-none'));
    }));

    function apply() {
        const q = search.value.trim().toLowerCase();
        const j = fJudgement.value, s = fSafety.value;
        document.querySelectorAll('.lot-table').forEach(table => {
            const fromFile = table.dataset.section !== 'only_inventory';
            let visible = 0;
            table.querySelectorAll('.lot-group').forEach(g => {
                const ok = (!q || g.textContent.toLowerCase().includes(q))
                    && (!fromFile || !j || g.dataset.judgement.includes('|' + j + '|'))
                    && (!fromFile || !s || g.dataset.safety.includes('|' + s + '|'));
                g.style.display = ok ? '' : 'none';
                if (ok) visible++;
                // Units not matching the filters are dimmed in the detail
                g.querySelectorAll('.unit-card').forEach(u => {
                    u.classList.toggle('opacity-50', (!!j && u.dataset.judgement !== j) || (!!s && u.dataset.safety !== s));
                });
            });
            const badge = document.querySelector('[data-count="' + table.dataset.section + '"]');
            if (badge) badge.textContent = visible;
        });
    }
    [search, fJudgement, fSafety].forEach(el => el.addEventListener('input', apply));

    document.getElementById('resetFilters').addEventListener('click', () => {
        search.value = ''; fJudgement.value = ''; fSafety.value = '';
        apply();
    });
    let expanded = false;
    document.getElementById('expandAll').addEventListener('click', () => {
        expanded = !expanded;
        document.querySelectorAll('.tab-pane.active .lot-group').forEach(g => { if (g.style.display !== 'none') toggle(g, expanded); });
    });
})();
</script>
@endsection

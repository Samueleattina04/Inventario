@extends('layouts.admin')

@section('title', 'Controllo lotti Qualità')
@section('breadcrumb')
    <li class="breadcrumb-item active">Controllo lotti</li>
@endsection

@php
    $safetyClass = fn ($s) => match ($s) {
        'Conforme'      => 'bg-success',
        'Sospetta'      => 'bg-warning text-dark',
        'Bloccata'      => 'bg-danger',
        'Da analizzare' => 'bg-secondary',
        default         => 'bg-light text-dark border',
    };
    $num = fn ($n, $dec = 2) => rtrim(rtrim(number_format((float) $n, $dec, ',', '.'), '0'), ',');
@endphp

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-clipboard2-check me-2 text-primary"></i>Controllo lotti Qualità</h4>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header fw-semibold bg-primary text-white">
        <i class="bi bi-upload me-2"></i>Carica il file della Qualità
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('quality.check') }}" enctype="multipart/form-data" class="row g-3 align-items-end">
            @csrf
            <div class="col-12 col-lg-5">
                <label class="form-label fw-semibold">File Excel (.xlsx)</label>
                <input type="file" name="file" class="form-control @error('file') is-invalid @enderror" accept=".xlsx,.xls" required>
                @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12 col-lg-4">
                <label class="form-label fw-semibold">Con quale inventario vuoi confrontarlo?</label>
                <select name="inventory_id" class="form-select @error('inventory_id') is-invalid @enderror" required>
                    @foreach($inventories as $inv)
                        <option value="{{ $inv->id }}" {{ (int) old('inventory_id', $selectedId) === $inv->id ? 'selected' : '' }}>
                            {{ $inv->name }} — {{ $inv->active ? 'In corso' : 'Chiuso' }}
                        </option>
                    @endforeach
                </select>
                @error('inventory_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12 col-lg-3">
                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-search me-1"></i>Confronta
                </button>
            </div>
            <div class="col-12">
                <div class="form-text">
                    Il file deve avere la colonna <strong>Lotto</strong> (es. l'export <em>Safety per Unit</em>: una riga per unità logistica).
                    Un lotto risulta inventariato se coincide con il lotto Esolver o con il lotto OMNI di una registrazione
                    (maiuscole e spazi non contano; le registrazioni nascoste non vengono considerate).
                </div>
            </div>
        </form>
    </div>
</div>

@if($result)
    @php
        $sections = [
            'in_both'        => ['Nel file e inventariati', 'success', 'bi-check2-circle'],
            'only_file'      => ['Nel file ma non inventariati', 'danger', 'bi-exclamation-octagon'],
            'only_inventory' => ['Inventariati ma non nel file', 'warning', 'bi-question-circle'],
        ];
    @endphp

    <div class="alert alert-light border mb-3">
        <i class="bi bi-file-earmark-excel me-1"></i><strong>{{ $fileName }}</strong>
        confrontato con <strong>{{ $inventory->name }}</strong>
        <span class="badge {{ $inventory->active ? 'bg-success' : 'bg-secondary' }} ms-1">{{ $inventory->active ? 'In corso' : 'Chiuso' }}</span>
    </div>

    <ul class="nav nav-pills gap-2 mb-3" role="tablist">
        @foreach($sections as $key => [$label, $color, $icon])
            <li class="nav-item" role="presentation">
                <button class="nav-link border border-{{ $color }} {{ $loop->first ? 'active' : '' }}" data-bs-toggle="pill"
                        data-bs-target="#tab-{{ $key }}" type="button" role="tab">
                    <i class="bi {{ $icon }} me-1 text-{{ $color }}"></i>{{ $label }}
                    <span class="badge bg-{{ $color }} {{ $color === 'warning' ? 'text-dark' : '' }} ms-1">{{ count($result[$key]) }}</span>
                </button>
            </li>
        @endforeach
        <li class="nav-item ms-auto">
            <input type="search" id="lotSearch" class="form-control" placeholder="Cerca lotto, articolo, safety…" autocomplete="off">
        </li>
    </ul>

    <div class="tab-content">
        @foreach($sections as $key => [$label, $color, $icon])
        <div class="tab-pane fade {{ $loop->first ? 'show active' : '' }}" id="tab-{{ $key }}" role="tabpanel">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    @if(empty($result[$key]))
                        <div class="text-center text-muted py-5">Nessun lotto.</div>
                    @else
                    <div class="table-responsive">
                        <table class="table table-hover table-sm align-middle mb-0 lot-table">
                            <thead class="table-light">
                                <tr>
                                    <th>Lotto</th>
                                    <th>Articolo</th>
                                    @if($key !== 'only_inventory')
                                        <th>Safety (unità)</th>
                                        <th>Giudizio</th>
                                        <th>Mag. file</th>
                                        <th class="text-end">Saldo kg (file)</th>
                                    @endif
                                    @if($key !== 'only_file')
                                        <th class="text-end">Quantità inventariata</th>
                                        <th>Magazzini inventario</th>
                                        <th class="text-end">Registr.</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($result[$key] as $row)
                                    @php $inv = $key === 'only_inventory' ? $row : ($row['inventory'] ?? null); @endphp
                                    <tr>
                                        <td class="text-nowrap">
                                            <code>{{ $row['lot'] }}</code>
                                            @if($inv && $inv['omni_lots'])
                                                <div class="small text-muted">OMNI: {{ implode(', ', $inv['omni_lots']) }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @php $articles = $row['articles']; @endphp
                                            <div class="small fw-semibold">{{ implode(', ', $articles) ?: '—' }}</div>
                                            <div class="small text-muted">{{ $row['description'] }}</div>
                                        </td>
                                        @if($key !== 'only_inventory')
                                            <td>
                                                @forelse($row['safety'] as $s => $n)
                                                    <span class="badge {{ $safetyClass($s) }}">{{ $s }} · {{ $n }}</span>
                                                @empty
                                                    <span class="text-muted">—</span>
                                                @endforelse
                                            </td>
                                            <td class="small">{{ implode(', ', $row['judgements']) ?: '—' }}</td>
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
                                            <td class="text-end">{{ $inv['records'] }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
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
    document.getElementById('lotSearch')?.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        document.querySelectorAll('.lot-table tbody tr').forEach(tr => {
            tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
        });
    });
</script>
@endsection

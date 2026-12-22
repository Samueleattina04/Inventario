{{-- Import preview: every change the file would make, each one can be excluded before confirming --}}
@php
    $typeInfo = [
        'create_warehouse' => ['Nuovo magazzino',    'bg-success'],
        'update_warehouse' => ['Modifica magazzino', 'bg-primary'],
        'create_area'      => ['Nuova area',         'bg-success bg-opacity-75'],
        'update_area'      => ['Modifica area',      'bg-info text-dark'],
        'create_position'  => ['Nuova postazione',   'bg-success bg-opacity-50 text-dark'],
        'update_position'  => ['Modifica postazione','bg-info bg-opacity-50 text-dark'],
    ];
    $labels = [
        'name' => 'Nome', 'mag_code' => 'Codice Esolver', 'active' => 'Attivo', 'sides' => 'Lati',
    ];
    $fmt = fn($v) => is_bool($v) ? ($v ? 'Sì' : 'No') : (($v === null || $v === '') ? '—' : $v);

    // Each warehouse followed by its areas, each area by its positions
    $changes = collect($preview['changes'])->sortBy(fn($c) => match (true) {
        str_ends_with($c['type'], 'warehouse') => $c['code'] . '|0',
        str_ends_with($c['type'], 'area')      => $c['warehouse_code'] . '|1|' . $c['code'] . '|0',
        default                                => $c['warehouse_code'] . '|1|' . $c['area_code'] . '|1|' . $c['code'],
    })->values();
    $counts = $changes->countBy('type');
@endphp

<div class="modal fade" id="modal-import-preview" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="{{ route('admin.warehouses.import.confirm') }}" id="form-import-confirm" class="d-flex flex-column h-100 overflow-hidden">
                @csrf
                <input type="hidden" name="token" value="{{ $preview['token'] }}">
                <input type="hidden" name="selected" id="importSelected" value="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">
                        <i class="bi bi-eye me-2"></i>Anteprima import
                        <small class="text-muted fw-normal fs-6 ms-1">{{ $preview['file'] }}</small>
                    </h5>
                    <a href="{{ route('admin.warehouses.index') }}" class="btn-close" aria-label="Chiudi"></a>
                </div>

                <div class="modal-body">
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        @foreach($typeInfo as $type => [$label, $class])
                            <span class="badge {{ $class }} fs-6 fw-normal">{{ $label }}: {{ $counts[$type] ?? 0 }}</span>
                        @endforeach
                        <span class="badge bg-light text-dark border fs-6 fw-normal">
                            Invariati: {{ $preview['unchanged']['warehouses'] }} magazzini, {{ $preview['unchanged']['areas'] }} aree,
                            {{ $preview['unchanged']['positions'] ?? 0 }} postazioni
                        </span>
                    </div>

                    @if($preview['errors'])
                    <div class="alert alert-danger py-2">
                        <div class="fw-semibold mb-1"><i class="bi bi-x-circle me-1"></i>Righe non importabili ({{ count($preview['errors']) }})</div>
                        <ul class="mb-0 small">@foreach($preview['errors'] as $msg)<li>{{ $msg }}</li>@endforeach</ul>
                    </div>
                    @endif
                    @if($preview['warnings'])
                    <div class="alert alert-warning py-2">
                        <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Avvisi ({{ count($preview['warnings']) }})</div>
                        <ul class="mb-0 small">@foreach($preview['warnings'] as $msg)<li>{{ $msg }}</li>@endforeach</ul>
                    </div>
                    @endif

                    @if($changes->isEmpty())
                        <div class="text-center text-muted py-4">
                            <i class="bi bi-check2-circle display-6 d-block mb-2"></i>
                            Il file non contiene modifiche rispetto ai dati attuali.
                        </div>
                    @else
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small text-muted">Togli la spunta alle modifiche che non vuoi applicare.</span>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary" id="importSelectAll">Seleziona tutte</button>
                            <button type="button" class="btn btn-outline-secondary" id="importSelectNone">Nessuna</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:36px"></th>
                                    <th>Tipo</th>
                                    <th>Magazzino</th>
                                    <th>Area</th>
                                    <th>Postazione</th>
                                    <th>Prima</th>
                                    <th>Dopo l'import</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($changes as $c)
                                @php
                                    [$label, $class] = $typeInfo[$c['type']];
                                    $isArea     = str_ends_with($c['type'], 'area');
                                    $isPosition = str_ends_with($c['type'], 'position');
                                    $isWarehouse = ! $isArea && ! $isPosition;
                                    $keys   = isset($c['fields']) ? array_keys($c['fields']) : array_keys($c['after']);
                                @endphp
                                <tr class="import-row {{ $isWarehouse ? 'table-light' : '' }}">
                                    <td>
                                        <input class="form-check-input import-check" type="checkbox" name="changes[]"
                                               id="chg-{{ $loop->index }}" checked
                                               data-id="{{ $c['id'] }}" data-parent="{{ $c['parent'] ?? '' }}">
                                    </td>
                                    <td><label for="chg-{{ $loop->index }}" class="badge {{ $class }}">{{ $label }}</label></td>
                                    <td>
                                        <span class="{{ $isWarehouse ? 'fw-semibold' : '' }}">{{ $c['warehouse'] }}</span>
                                        <code class="ms-1">{{ $c['warehouse_code'] ?? $c['code'] }}</code>
                                    </td>
                                    <td>
                                        @if($isArea)
                                            <span class="fw-semibold">{{ $c['after']['name'] }}</span> <code class="ms-1">{{ $c['code'] }}</code>
                                            @if(! empty($c['parent']))
                                                <div class="small text-muted parent-note">nel nuovo magazzino</div>
                                            @endif
                                        @elseif($isPosition)
                                            {{ $c['area'] }} <code class="ms-1">{{ $c['area_code'] }}</code>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($isPosition)
                                            {{ $c['after']['name'] }} <code class="ms-1">{{ $c['code'] }}</code>
                                            @if(! empty($c['parent']))
                                                <div class="small text-muted parent-note">nella nuova area</div>
                                            @endif
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="small">
                                        @if($c['before'] === null)
                                            <span class="text-muted">non esiste</span>
                                        @else
                                            @foreach($keys as $k)
                                                <div><span class="text-muted">{{ $labels[$k] }}:</span> <span class="text-decoration-line-through text-danger">{{ $fmt($c['before'][$k]) }}</span></div>
                                            @endforeach
                                        @endif
                                    </td>
                                    <td class="small">
                                        @foreach($keys as $k)
                                            <div><span class="text-muted">{{ $labels[$k] }}:</span> <strong class="text-success">{{ $fmt($c['after'][$k]) }}</strong></div>
                                        @endforeach
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @endif

                    @if($preview['missing'])
                    <details class="mt-3 small">
                        <summary class="text-muted">
                            {{ count($preview['missing']) }} elementi esistenti non sono nel file: <strong>non verranno modificati né eliminati</strong>
                        </summary>
                        <ul class="mt-2 mb-0">@foreach($preview['missing'] as $m)<li>{{ $m }}</li>@endforeach</ul>
                    </details>
                    @endif
                </div>

                <div class="modal-footer">
                    <a href="{{ route('admin.warehouses.index') }}" class="btn btn-secondary">Annulla import</a>
                    @if($changes->isNotEmpty())
                    <button type="submit" class="btn btn-success" id="importConfirmBtn">
                        <i class="bi bi-check2-circle me-1"></i>Conferma import (<span id="importSelectedCount">{{ $changes->count() }}</span>)
                    </button>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('modal-import-preview');
    new bootstrap.Modal(modalEl).show();

    const checks = Array.from(modalEl.querySelectorAll('.import-check'));
    const countEl = document.getElementById('importSelectedCount');
    const btn = document.getElementById('importConfirmBtn');

    // A new area needs its new warehouse, a new position its new area (rows are in parent → child order)
    function refresh() {
        const selected = new Set();
        checks.forEach(c => {
            if (c.dataset.parent) {
                const parentOn = selected.has(c.dataset.parent);
                c.disabled = !parentOn;
                if (!parentOn) c.checked = false;
                c.closest('tr').classList.toggle('opacity-50', !parentOn);
            }
            if (c.checked && !c.disabled) selected.add(c.dataset.id);
        });
        checks.forEach(c => c.closest('tr').classList.toggle('text-muted', !c.checked));
        const n = checks.filter(c => c.checked && !c.disabled).length;
        if (countEl) countEl.textContent = n;
        if (btn) btn.disabled = n === 0;
    }

    checks.forEach(c => c.addEventListener('change', function () {
        // Turning a new warehouse or area back on selects what is inside it again
        if (this.checked) {
            const ids = new Set([this.dataset.id]);
            checks.forEach(x => { if (ids.has(x.dataset.parent)) { x.checked = true; ids.add(x.dataset.id); } });
        }
        refresh();
    }));
    document.getElementById('importSelectAll')?.addEventListener('click', () => { checks.forEach(c => c.checked = true); refresh(); });
    document.getElementById('importSelectNone')?.addEventListener('click', () => { checks.forEach(c => c.checked = false); refresh(); });

    document.getElementById('form-import-confirm').addEventListener('submit', function (e) {
        const ids = checks.filter(c => c.checked && !c.disabled).map(c => c.dataset.id);
        if (!confirm('Applicare ' + ids.length + ' modifiche a magazzini, aree e postazioni?')) { e.preventDefault(); return; }
        document.getElementById('importSelected').value = JSON.stringify(ids);
    });
    refresh();
});
</script>

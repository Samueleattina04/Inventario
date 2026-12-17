@extends('layouts.app')

@section('title', 'Storico Registrazioni')

@section('extra-styles')
.record-row:hover { background-color: #f8f9fa; }
.badge-source { font-size: 0.7rem; }
@endsection

@section('content')
<div class="row justify-content-center">
    <div class="col-12 col-lg-10">

        <div class="d-flex align-items-center justify-content-between mb-3">
            <h5 class="mb-0 fw-bold">
                <i class="bi bi-clock-history me-2 text-primary"></i>Le mie registrazioni
            </h5>
            <a href="{{ route('scan') }}" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-qr-code-scan me-1"></i>Nuova scansione
            </a>
        </div>

        <form method="GET" action="{{ route('history') }}" id="historySearchForm" class="mb-3" role="search">
            <div class="input-group">
                <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                <input type="text" name="q" id="historySearch" class="form-control"
                       placeholder="Cerca codice, descrizione, lotto, magazzino..."
                       value="{{ $search }}" autocomplete="off" enterkeyhint="search">
                <button type="button" class="btn btn-outline-secondary {{ $search === '' ? 'd-none' : '' }}" id="historySearchClear" title="Cancella">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
        </form>

        <div id="historyResults">
        @if($search !== '')
            <div class="small text-muted mb-2">
                {{ $records->total() }} {{ $records->total() === 1 ? 'registrazione trovata' : 'registrazioni trovate' }} per "<strong>{{ $search }}</strong>"
            </div>
        @endif

        @if($records->isEmpty())
            <div class="card border-0 shadow-sm">
                <div class="card-body text-center py-5 text-muted">
                    <i class="bi bi-{{ $search !== '' ? 'search' : 'inbox' }} display-4"></i>
                    <p class="mt-3">{{ $search !== '' ? 'Nessuna registrazione corrisponde alla ricerca.' : 'Nessuna registrazione ancora effettuata.' }}</p>
                </div>
            </div>
        @else
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Data/Ora</th>
                                    <th>Magazzino / Area</th>
                                    <th>Codice</th>
                                    <th class="d-none d-md-table-cell">Descrizione</th>
                                    <th>Lotto</th>
                                    <th class="d-none d-sm-table-cell">Scadenza</th>
                                    <th class="text-end pe-3">Quantità</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($records as $record)
                                    <tr class="record-row">
                                        <td class="ps-3 text-nowrap">
                                            <span class="fw-semibold">{{ $record->created_at->format('d/m/Y') }}</span>
                                            <br><small class="text-muted">{{ $record->created_at->format('H:i') }}</small>
                                        </td>
                                        <td>
                                            <span class="text-nowrap">{{ $record->warehouse?->name ?? '—' }}</span>
                                            @if($record->area)
                                                <br><small class="text-muted">{{ $record->area_label }}</small>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="fw-bold text-primary">{{ $record->article_code }}</span>
                                            @if($record->db_source === 'not_found')
                                                <br><span class="badge bg-danger badge-source">Non in DB</span>
                                            @endif
                                        </td>
                                        <td class="d-none d-md-table-cell">
                                            <small>{{ $record->description ?: '—' }}</small>
                                        </td>
                                        <td>
                                            {{ $record->lot ?: '—' }}
                                        </td>
                                        <td class="d-none d-sm-table-cell">
                                            @if($record->expiry_date)
                                                @php $exp = \Carbon\Carbon::parse($record->expiry_date); @endphp
                                                <span class="small {{ $exp->isPast() ? 'text-danger fw-semibold' : ($exp->diffInDays() < 30 ? 'text-warning fw-semibold' : '') }}">
                                                    {{ $exp->format('d/m/Y') }}
                                                </span>
                                            @else
                                                <span class="text-muted small">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end pe-3 fw-bold">
                                            {{ rtrim(rtrim(number_format((float)$record->quantity, 4, '.', ''), '0'), '.') }}
                                            @if($record->um)
                                                <small class="text-muted fw-normal">{{ $record->um }}</small>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="mt-3 d-flex justify-content-center">
                {{ $records->links() }}
            </div>
        @endif
        </div>

    </div>
</div>
@endsection

@section('scripts')
<script>
// Live search: results update while typing, without reloading the page
(function () {
    const form = document.getElementById('historySearchForm');
    const input = document.getElementById('historySearch');
    const clearBtn = document.getElementById('historySearchClear');
    const results = document.getElementById('historyResults');
    let timer = null, controller = null;

    async function search() {
        const url = new URL(form.action);
        const q = input.value.trim();
        if (q) url.searchParams.set('q', q);
        clearBtn.classList.toggle('d-none', q === '');
        if (controller) controller.abort();
        controller = new AbortController();
        try {
            const res = await fetch(url, { signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const html = await res.text();
            const fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('historyResults');
            if (fresh) results.innerHTML = fresh.innerHTML;
            history.replaceState(null, '', url);
        } catch (e) {
            if (e.name !== 'AbortError') form.submit();
        }
    }

    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 350); });
    form.addEventListener('submit', e => { e.preventDefault(); clearTimeout(timer); search(); input.blur(); });
    clearBtn.addEventListener('click', () => { input.value = ''; search(); input.focus(); });
})();
</script>
@endsection

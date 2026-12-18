@extends('layouts.admin')

@section('title', 'Modalità offline')
@section('breadcrumb')
    <li class="breadcrumb-item active">Modalità offline</li>
@endsection

@section('content')
<h4 class="fw-bold mb-4"><i class="bi bi-wifi-off me-2 text-primary"></i>Modalità offline</h4>

<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold">Copia dei dati per i telefoni</div>
            <div class="card-body">
                @if(! $manifest)
                    <div class="alert alert-warning mb-0">
                        La copia non è ancora stata generata. Sul server lancia
                        <code>php artisan inventario:offline-data</code> (e programmala ogni 15 minuti).
                    </div>
                @else
                    @php $age = \Carbon\Carbon::parse($manifest['generated_at']); @endphp
                    <p class="mb-2">
                        Generata il <strong>{{ $age->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</strong>
                        <span class="text-muted">({{ $age->diffForHumans() }})</span>
                        · {{ number_format($manifest['bytes'] / 1048576, 1, ',', '.') }} MB
                        · versione <code>{{ $manifest['version'] }}</code>
                    </p>
                    @php $checked = \Carbon\Carbon::parse($manifest['checked_at'] ?? $manifest['generated_at']); @endphp
                    <p class="small text-muted mb-2">
                        Ultimo controllo dei dati: {{ $checked->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
                        ({{ $checked->diffForHumans() }}). I telefoni riscaricano la copia solo quando i dati cambiano.
                    </p>
                    @if($checked->lt(now()->subHour()) && (! $lastRun || \Carbon\Carbon::parse($lastRun['at'])->lt(now()->subHour())))
                        <div class="alert alert-warning py-2">
                            Nessun aggiornamento da più di un'ora: controlla che l'attività pianificata sul server sia attiva.
                        </div>
                    @endif
                    @if($lastRun && ! empty($lastRun['errors']) && ! $lastRun['published'])
                        <div class="alert alert-danger py-2 small">
                            <strong>Ultimo aggiornamento ({{ \Carbon\Carbon::parse($lastRun['at'])->timezone(config('app.timezone'))->format('d/m H:i') }}) non riuscito</strong>:
                            i telefoni continuano a usare la copia precedente, completa.
                            @foreach($lastRun['errors'] as $k => $msg)
                                <div><strong>{{ \App\Services\OfflineDataService::SECTIONS[$k] ?? $k }}:</strong> {{ $msg }}</div>
                            @endforeach
                        </div>
                    @endif
                    <table class="table table-sm mb-2">
                        @foreach(\App\Services\OfflineDataService::SECTIONS as $k => $label)
                            <tr>
                                <td>{{ $label }}</td>
                                <td class="text-end">{{ number_format($manifest['counts'][$k] ?? 0, 0, ',', '.') }} righe</td>
                                <td class="text-end" style="width:2rem">
                                    @if(isset($manifest['errors'][$k]))
                                        <i class="bi bi-x-circle-fill text-danger" title="{{ $manifest['errors'][$k] }}"></i>
                                    @else
                                        <i class="bi bi-check-circle-fill text-success"></i>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                    @foreach($manifest['errors'] ?? [] as $k => $msg)
                        <div class="alert alert-danger py-2 small mb-1">
                            <strong>{{ \App\Services\OfflineDataService::SECTIONS[$k] ?? $k }}:</strong> {{ $msg }}
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold">Registrazioni fatte senza rete</div>
            <div class="card-body">
                <div class="d-flex gap-4">
                    <div><div class="display-6 fw-bold">{{ $offlineToday }}</div><div class="text-muted small">oggi</div></div>
                    <div><div class="display-6 fw-bold">{{ $offlineTotal }}</div><div class="text-muted small">in questo inventario</div></div>
                </div>
                <p class="small text-muted mt-3 mb-0">
                    Sono le registrazioni salvate sul telefono senza WiFi e inviate dopo. Nel dettaglio di ogni
                    registrazione il Log Attività riporta quando è stata inviata.
                </p>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-semibold">Verifica: ricerca offline uguale a quella online</div>
    <div class="card-body">
        <p class="small text-muted">
            Prende lotti, QR e codici reali a caso da Esolver e OmniTrack, li cerca come fa il telefono senza rete
            (sulla copia dei dati) e come fa il server, e confronta i risultati campo per campo.
        </p>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
            <select id="sampleSize" class="form-select" style="width:auto">
                <option value="10">10 per tipo</option>
                <option value="40" selected>40 per tipo</option>
                <option value="100">100 per tipo</option>
            </select>
            <button type="button" class="btn btn-primary" id="runCheck" @disabled(! $manifest)>
                <i class="bi bi-play-fill me-1"></i>Avvia verifica
            </button>
            <span id="checkStatus" class="small text-muted" style="white-space:pre-wrap"></span>
        </div>
        <div id="checkSummary"></div>
        <div class="table-responsive">
            <table class="table table-sm small d-none" id="diffTable">
                <thead class="table-light"><tr><th>Tipo</th><th>Input</th><th>Campo</th><th>Online</th><th>Offline</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="/js/offline-lookup.js?v=3"></script>
<script>
(function () {
    const FIELDS = ['found', 'source', 'article_code', 'description', 'um', 'lot', 'lot_match',
                    'expiry_date', 'esolver_lot', 'esolver_article_code', 'multiple'];
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const statusEl = document.getElementById('checkStatus');
    const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));

    // Same as the scanner page
    function parseQrInput(raw) {
        if (!raw.includes('#')) return { lot: raw };
        const beforeHash = raw.split('#')[0];
        if (/[a-zA-Z]/.test(beforeHash)) return { lot: raw };
        return { lot: beforeHash };
    }
    // On a server error show its text (e.g. a PHP fatal error) instead of "not valid JSON"
    async function readJson(resp, what) {
        const text = await resp.text();
        try {
            const data = JSON.parse(text);
            if (!resp.ok) throw new Error(data.message || ('HTTP ' + resp.status));
            return data;
        } catch (e) {
            const plain = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
            throw new Error(`${what} (HTTP ${resp.status}): ` + (e instanceof SyntaxError ? plain.slice(0, 600) : e.message));
        }
    }
    const norm = v => (v === undefined || v === null || v === '' || v === false) ? '' : String(v);
    function compare(a, b) {
        const diffs = [];
        FIELDS.forEach(f => { if (norm(a[f]) !== norm(b[f])) diffs.push([f, a[f], b[f]]); });
        // Several articles: same set, in any order
        const set = r => (r.candidates || []).map(c => [c.article_code, c.description, c.um, c.expiry_date || ''].join('|')).sort().join('\n');
        if (set(a) !== set(b)) diffs.push(['candidates', set(a), set(b)]);
        const lots = r => (r.esolver_lot_choices || []).map(c => [c.esolver_lot, c.esolver_article_code, c.um].join('|')).join('\n');
        if (lots(a) !== lots(b)) diffs.push(['esolver_lot_choices', lots(a), lots(b)]);
        // First candidate fills the top-level fields: only the set matters
        if (a.multiple && b.multiple) return diffs.filter(d => !['article_code', 'description', 'um', 'expiry_date'].includes(d[0]));
        return diffs;
    }

    document.getElementById('runCheck').addEventListener('click', async function () {
        this.disabled = true;
        const tbody = document.querySelector('#diffTable tbody');
        tbody.innerHTML = '';
        document.getElementById('diffTable').classList.add('d-none');
        document.getElementById('checkSummary').innerHTML = '';
        try {
            statusEl.textContent = 'Scaricamento copia dei dati…';
            const t0 = performance.now();
            const bundleResp = await fetch(@json(route('api.offline.bundle')), { credentials: 'same-origin' });
            const text = await bundleResp.text();
            const mb = (text.length / 1048576).toFixed(1);
            statusEl.textContent = 'Caricamento…';
            await new Promise(r => setTimeout(r, 20));
            const t1 = performance.now();
            OfflineLookup.load(JSON.parse(text));
            const loadMs = Math.round(performance.now() - t1);
            const dlMs = Math.round(t1 - t0);

            statusEl.textContent = 'Preparazione campioni…';
            const samples = await readJson(await fetch(@json(route('admin.api.offline.sample')) + '?n=' + document.getElementById('sampleSize').value,
                { headers: { Accept: 'application/json' } }), 'campioni');

            let ok = 0, bad = 0;
            const byKind = {};
            for (let i = 0; i < samples.length; i++) {
                const s = samples[i];
                statusEl.textContent = `Confronto ${i + 1} / ${samples.length}…`;
                const lot = parseQrInput(s.input.trim()).lot;
                const live = await readJson(await fetch(@json(route('api.article-lookup')), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({ lot, scan_type: 'unified' }),
                }), 'ricerca di ' + s.input);
                const offline = OfflineLookup.lookup(lot);
                const diffs = compare(live, offline);
                byKind[s.kind] = byKind[s.kind] || { ok: 0, bad: 0 };
                if (diffs.length) {
                    bad++; byKind[s.kind].bad++;
                    diffs.forEach(([f, a, b]) => tbody.insertAdjacentHTML('beforeend',
                        `<tr><td>${esc(s.kind)}</td><td><code>${esc(s.input)}</code></td><td>${esc(f)}</td>
                         <td style="white-space:pre-wrap">${esc(a)}</td><td style="white-space:pre-wrap">${esc(b)}</td></tr>`));
                } else {
                    ok++; byKind[s.kind].ok++;
                }
            }
            statusEl.textContent = '';
            const rows = Object.entries(byKind).map(([k, v]) =>
                `<tr><td>${esc(k)}</td><td class="text-end">${v.ok}</td><td class="text-end ${v.bad ? 'text-danger fw-bold' : ''}">${v.bad}</td></tr>`).join('');
            document.getElementById('checkSummary').innerHTML = `
                <div class="alert ${bad ? 'alert-warning' : 'alert-success'}">
                    <strong>${ok} uguali, ${bad} diversi</strong> su ${samples.length} prove.
                    Copia: ${mb} MB (scaricata in ${(dlMs / 1000).toFixed(1)} s, caricata in ${(loadMs / 1000).toFixed(1)} s su questo PC).
                    ${bad ? '<br>Le differenze sono elencate sotto: se un lotto è stato creato dopo la generazione della copia, è normale.' : ''}
                </div>
                <table class="table table-sm small" style="max-width:420px"><thead><tr><th>Tipo</th><th class="text-end">Uguali</th><th class="text-end">Diversi</th></tr></thead><tbody>${rows}</tbody></table>`;
            if (bad) document.getElementById('diffTable').classList.remove('d-none');
        } catch (e) {
            statusEl.textContent = 'Errore: ' + e.message;
        } finally {
            this.disabled = false;
        }
    });
})();
</script>
@endsection

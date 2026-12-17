@extends('layouts.app')

@section('title', 'Scanner')

@section('extra-styles')
#qr-reader { width: 100% !important; border-radius: 12px; overflow: hidden; }
#qr-reader video { border-radius: 12px; }
.toast-container { z-index: 9999; }
.btn-scan-action { min-height: 52px; font-size: 1.05rem; }
#startQrBtn, #stopQrBtn { min-height: 48px; }
.article-result-item { cursor: pointer; border: 2px solid transparent; transition: .15s; }
.article-result-item:hover, .article-result-item.selected { border-color: #0d6efd; background: #f0f5ff; }
.lot-badge { font-size: 1rem; font-weight: 600; letter-spacing: .03em; }
@endsection

@section('content')

{{-- Toast --}}
<div class="toast-container position-fixed top-0 end-0 p-3">
    <div id="scanToast" class="toast align-items-center text-white border-0" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="toastMessage"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    </div>
</div>

{{-- Loading --}}
<div id="loadingOverlay" class="d-none position-fixed top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center" style="background:rgba(0,0,0,0.5); z-index:2000;">
    <div class="text-center text-white">
        <div class="spinner-border mb-2" role="status"></div>
        <div>Ricerca in corso...</div>
    </div>
</div>

<div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">

        {{-- Location bar --}}
        <div class="alert alert-primary py-2 mb-3 d-flex align-items-center gap-2">
            <i class="bi bi-geo-alt-fill fs-5"></i>
            <div><strong>{{ $warehouseName }}</strong> &rarr; <strong>{{ $areaName }}</strong></div>
            <a href="{{ route('location') }}" class="btn btn-sm btn-outline-primary ms-auto">
                <i class="bi bi-pencil-square"></i> Cambia
            </a>
        </div>

        {{-- Scanner card --}}
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body p-3">

                {{-- Camera QR --}}
                <div id="qr-reader" class="mb-3" style="display:none;"></div>
                {{-- Photo fallback: live camera needs https; a photo works on plain http too --}}
                <div id="qr-file-reader" class="d-none"></div>
                <input type="file" id="qrPhotoInput" accept="image/*" capture="environment" class="d-none">
                <div id="qrPhotoHint" class="small text-muted mb-2 d-none">
                    <i class="bi bi-camera me-1"></i>Scatta una foto al QR da vicino (deve riempire buona parte della foto), con il telefono fermo.
                </div>
                <div class="d-flex gap-2 mb-3">
                    <button id="startQrBtn" class="btn btn-outline-primary flex-fill" onclick="startScanner()">
                        <i class="bi bi-qr-code-scan me-1"></i>Scansiona QR con Camera
                    </button>
                    <button id="stopQrBtn" class="btn btn-outline-secondary flex-fill d-none" onclick="stopScanner()">
                        <i class="bi bi-camera-video-off me-1"></i>Ferma Camera
                    </button>
                </div>

                <hr class="my-2">

                {{-- Lot / article code input (also receives barcode scanner input) --}}
                <label class="form-label fw-semibold">Lotto, QR o Codice Articolo</label>
                <div class="input-group mb-2">
                    <input type="text" id="lotInput" class="form-control form-control-lg"
                        placeholder="Scansiona o inserisci lotto / codice articolo"
                        autocomplete="off" autocorrect="off" spellcheck="false">
                    <button class="btn btn-primary px-3" onclick="manualLookup()">
                        <i class="bi bi-search"></i>
                    </button>
                </div>
                <div class="form-check form-switch mt-2">
                    <input class="form-check-input" type="checkbox" id="manualModeToggle">
                    <label class="form-check-label text-muted small" for="manualModeToggle">
                        Inserimento manuale <span class="text-muted">(disabilita auto-invio scanner)</span>
                    </label>
                </div>

            </div>
        </div>

        {{-- Lot shared by several articles: the operator picks one --}}
        <div id="multiplePanel" class="card border-primary border-2 shadow-sm mb-3 d-none">
            <div class="card-header bg-primary text-white fw-bold">
                <i class="bi bi-list-check me-2"></i>Lotto associato a più articoli
            </div>
            <div class="card-body p-3">
                <div class="mb-2">
                    <label class="form-label small fw-semibold text-muted mb-0">Lotto</label>
                    <div class="lot-badge text-primary" id="multipleLot"></div>
                </div>
                <p class="small text-muted mb-2">Seleziona l'articolo che stai contando:</p>
                <div id="multipleList"></div>
                <button type="button" class="btn btn-outline-secondary w-100 mt-2" onclick="hideMultiple()">
                    <i class="bi bi-x-circle me-1"></i>Annulla
                </button>
            </div>
        </div>

        {{-- Not-found panel --}}
        <div id="notFoundPanel" class="card border-warning border-2 shadow-sm d-none">
            <div class="card-header bg-warning text-dark fw-bold">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>Lotto non trovato nel database
            </div>
            <div class="card-body p-3">

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Lotto inserito</label>
                    <div class="lot-badge text-primary" id="notFoundLot"></div>
                </div>

                <p class="text-muted small mb-2">Cerca il codice articolo manualmente:</p>

                {{-- Article search --}}
                <div class="input-group mb-2">
                    <input type="text" id="articleSearchInput" class="form-control"
                        placeholder="Cerca per codice o descrizione..." autocomplete="off">
                    <button class="btn btn-outline-secondary" onclick="searchArticles()">
                        <i class="bi bi-search"></i>
                    </button>
                </div>

                <div id="articleSearchResults" class="mb-3" style="max-height:220px; overflow-y:auto;"></div>

                {{-- Selected article + quantity --}}
                <div id="selectedArticlePanel" class="d-none">
                    <div class="alert alert-success py-2 mb-3">
                        <strong id="selectedCode"></strong>
                        <div class="small text-muted" id="selectedDesc"></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold" id="quantityLabel">Quantità</label>
                        <input type="number" id="overrideQty" class="form-control form-control-lg text-center"
                            step="0.001" min="0" placeholder="0">
                    </div>

                    <button class="btn btn-warning w-100 fw-bold btn-scan-action" onclick="proceedWithOverride()">
                        <i class="bi bi-arrow-right-circle me-2"></i>Continua
                    </button>
                </div>

            </div>
        </div>

    </div>
</div>
@endsection

@section('scripts')
<script src="/js/html5-qrcode.min.js"></script>
<script src="/js/jsQR.js"></script>
<script src="/js/qr-photo.js?v=3"></script>
<script>
let qrScanner = null;
let lastLot = '';
let selectedArticle = null;
let searchTimeout = null;

// ── Toast ──────────────────────────────────────────────────────────────────
function showToast(message, type = 'danger') {
    const toast = document.getElementById('scanToast');
    toast.className = `toast align-items-center text-white border-0 bg-${type}`;
    document.getElementById('toastMessage').textContent = message;
    bootstrap.Toast.getOrCreateInstance(toast, { delay: 4000 }).show();
}

function setLoading(show) {
    const el = document.getElementById('loadingOverlay');
    el.classList.toggle('d-none', !show);
    el.classList.toggle('d-flex', show);
}

// ── Camera QR ──────────────────────────────────────────────────────────────
// Browsers allow the live camera only on https (or localhost). On plain http the
// button opens the phone camera to take a photo of the QR, which is decoded here.
function liveCameraAvailable() {
    return window.isSecureContext && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
}

async function startScanner() {
    if (!liveCameraAvailable()) {
        document.getElementById('qrPhotoInput').click();
        return;
    }
    const reader = document.getElementById('qr-reader');
    reader.style.display = '';
    qrScanner = new Html5Qrcode('qr-reader');
    try {
        await qrScanner.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 250, height: 250 }, formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE] },
            (decodedText) => { if (!qrScanner) return; stopScanner(); doLookup(decodedText); },
            () => {}
        );
        document.getElementById('startQrBtn').classList.add('d-none');
        document.getElementById('stopQrBtn').classList.remove('d-none');
    } catch (err) {
        reader.style.display = 'none';
        showToast('Impossibile avviare la camera: ' + err, 'danger');
    }
}

async function stopScanner() {
    if (!qrScanner) return;
    try { await qrScanner.stop(); qrScanner.clear(); } catch (e) {}
    qrScanner = null;
    document.getElementById('qr-reader').style.display = 'none';
    document.getElementById('startQrBtn').classList.remove('d-none');
    document.getElementById('stopQrBtn').classList.add('d-none');
}

document.getElementById('qrPhotoInput').addEventListener('change', async function () {
    const file = this.files && this.files[0];
    this.value = '';
    if (!file) return;
    setLoading(true);
    try {
        const decodedText = await decodeQrPhoto(file, 'qr-file-reader');
        setLoading(false);
        doLookup(decodedText);
    } catch (e) {
        setLoading(false);
        showToast('QR non leggibile nella foto: avvicinati finché il QR riempie buona parte dell\'inquadratura, tieni fermo il telefono e riprova.', 'warning');
    }
});

// In photo mode, tell the operator how to take the photo
if (!liveCameraAvailable()) {
    document.getElementById('qrPhotoHint').classList.remove('d-none');
}

// ── Lookup ─────────────────────────────────────────────────────────────────
function manualLookup() {
    const lot = document.getElementById('lotInput').value.trim();
    if (!lot) { showToast('Inserisci il valore del lotto.', 'warning'); return; }
    doLookup(lot);
}

// Parse OmniTrack QR before sending to server:
// Format: {lot}#37{qty}#15{YYMMDD}  e.g. 7891-14326112#371080#15271119
// If no letters before first '#' → OmniTrack; extract lot and expiry client-side.
function parseQrInput(raw) {
    if (!raw.includes('#')) return { lot: raw, expiry: '' };
    const beforeHash = raw.split('#')[0];
    if (/[a-zA-Z]/.test(beforeHash)) return { lot: raw, expiry: '' }; // Esolver QR: send as-is
    // OmniTrack QR: strip #37... and #15... fields
    const lot = beforeHash;
    let expiry = '';
    const m = raw.match(/#15(\d{6})/);
    if (m) {
        const yy = m[1].slice(0, 2);
        const mm = m[1].slice(2, 4);
        const dd = m[1].slice(4, 6);
        expiry = `20${yy}-${mm}-${dd}`;
    }
    return { lot, expiry };
}

async function doLookup(lotValue) {
    setLoading(true);
    hideNotFound();
    document.getElementById('multiplePanel').classList.add('d-none');

    const parsed   = parseQrInput(lotValue.trim());
    const sendLot  = parsed.lot;
    const clientExpiry = parsed.expiry;

    try {
        const resp = await fetch('{{ route('api.article-lookup') }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ lot: sendLot, scan_type: 'unified' }),
        });

        const data = await resp.json();
        setLoading(false);

        if (data.found && Array.isArray(data.candidates) && data.candidates.length > 1) {
            showMultiple(data.lot, data.candidates, clientExpiry);
        } else if (data.found) {
            goToArticle(data, clientExpiry);
        } else {
            showNotFound(sendLot);
        }
    } catch (err) {
        setLoading(false);
        showToast('Errore di rete: ' + err.message, 'danger');
    }
}

function goToArticle(data, clientExpiry = '') {
    const params = new URLSearchParams({
        article_code: data.article_code,
        description:  data.description,
        um:           data.um,
        lot:          data.lot,
        esolver_lot:  data.esolver_lot || '',
        esolver_article_code: data.esolver_article_code || '',
        expiry_date:  data.expiry_date || clientExpiry,
        db_source:    data.source,
        lot_match:    data.lot_match ? '1' : '0',
    });
    window.location.href = '{{ route('article') }}?' + params.toString();
}

// ── Lot shared by several articles ─────────────────────────────────────────
function showMultiple(lot, candidates, clientExpiry) {
    const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
    document.getElementById('multipleLot').textContent = lot;
    const list = document.getElementById('multipleList');
    list.innerHTML = candidates.map((c, i) => `
        <button type="button" class="article-result-item w-100 text-start p-2 rounded mb-1 border bg-white" data-i="${i}">
            <div class="fw-semibold">${esc(c.article_code)}</div>
            <div class="text-muted small">${esc(c.description) || '—'}</div>
            ${c.um ? `<span class="badge bg-secondary">${esc(c.um)}</span>` : ''}
        </button>`).join('');
    list.querySelectorAll('button').forEach(btn =>
        btn.addEventListener('click', () => goToArticle(candidates[btn.dataset.i], clientExpiry)));
    const panel = document.getElementById('multiplePanel');
    panel.classList.remove('d-none');
    panel.scrollIntoView({ behavior: 'smooth' });
}

function hideMultiple() {
    document.getElementById('multiplePanel').classList.add('d-none');
    document.getElementById('lotInput').value = '';
    document.getElementById('lotInput').focus();
}

// ── Not-found panel ────────────────────────────────────────────────────────
function showNotFound(lot) {
    lastLot = lot;
    document.getElementById('notFoundLot').textContent = lot;
    document.getElementById('notFoundPanel').classList.remove('d-none');
    document.getElementById('notFoundPanel').scrollIntoView({ behavior: 'smooth' });
    document.getElementById('articleSearchInput').value = '';
    document.getElementById('articleSearchResults').innerHTML = '';
    document.getElementById('selectedArticlePanel').classList.add('d-none');
    selectedArticle = null;
}

function hideNotFound() {
    document.getElementById('notFoundPanel').classList.add('d-none');
}

// ── Article search ─────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('articleSearchInput').addEventListener('input', function() {
        clearTimeout(searchTimeout);
        const q = this.value.trim();
        if (q.length < 2) {
            document.getElementById('articleSearchResults').innerHTML = '';
            return;
        }
        searchTimeout = setTimeout(() => searchArticles(), 400);
    });

    document.getElementById('articleSearchInput').addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); searchArticles(); }
    });

    // ── Modalità manuale / scanner ─────────────────────────────────────────
    // Toggle "Inserimento manuale": se attivo, nessun auto-submit.
    // Se disattivo (default), lo scanner Zebra invia automaticamente.
    // La preferenza viene salvata in localStorage.
    let submitTimer = null;
    let lookupPending = false;

    const lotInput        = document.getElementById('lotInput');
    const manualToggle    = document.getElementById('manualModeToggle');

    // Ripristina preferenza salvata
    manualToggle.checked = localStorage.getItem('manualMode') === '1';
    manualToggle.addEventListener('change', function() {
        localStorage.setItem('manualMode', this.checked ? '1' : '0');
    });

    function isManualMode() { return manualToggle.checked; }

    function fireLookup() {
        if (lookupPending) return;
        const val = lotInput.value.replace(/[\r\n]/g, '').trim();
        if (!val) return;
        lookupPending = true;
        lotInput.value = val;
        clearTimeout(submitTimer);
        manualLookup();
        setTimeout(() => { lookupPending = false; }, 1500);
    }

    // Enter/CR — funziona sia in modalità scanner che manuale
    ['keydown', 'keypress'].forEach(evt => {
        lotInput.addEventListener(evt, function(e) {
            if (e.key === 'Enter' || e.keyCode === 13) { e.preventDefault(); fireLookup(); }
        });
    });
    lotInput.addEventListener('beforeinput', function(e) {
        if (e.inputType === 'insertLineBreak') { e.preventDefault(); fireLookup(); }
    });

    lotInput.addEventListener('input', function() {
        // CR/LF nel valore (alcuni Zebra)
        if (/[\r\n]/.test(this.value)) { fireLookup(); return; }

        // In modalità manuale nessun auto-submit
        if (isManualMode()) return;

        clearTimeout(submitTimer);
        const val = this.value.trim();
        if (!val) return;

        // Auto-submit dopo 80ms se c'è contenuto (scanner ha già finito di iniettare)
        submitTimer = setTimeout(() => {
            if (lotInput.value.trim()) fireLookup();
        }, 80);
    });

    lotInput.focus();
});

async function searchArticles() {
    const q = document.getElementById('articleSearchInput').value.trim();
    if (q.length < 2) return;

    const container = document.getElementById('articleSearchResults');
    container.innerHTML = '<div class="text-center py-2"><div class="spinner-border spinner-border-sm"></div></div>';

    try {
        const resp = await fetch('{{ route('api.articles.search') }}?q=' + encodeURIComponent(q), {
            headers: { 'Accept': 'application/json' },
        });
        const data = await resp.json();

        if (!data.length) {
            container.innerHTML = '<p class="text-muted small text-center py-2">Nessun risultato.</p>';
            return;
        }

        container.innerHTML = data.map(a => `
            <div class="article-result-item p-2 rounded mb-1 border"
                 onclick="selectArticle(${JSON.stringify(a).replace(/"/g, '&quot;')})">
                <div class="fw-semibold small">${a.code}</div>
                <div class="text-muted" style="font-size:.8rem;">${a.description}</div>
                <span class="badge bg-secondary">${a.um_label}</span>
            </div>
        `).join('');
    } catch (err) {
        container.innerHTML = '<p class="text-danger small text-center py-2">Errore nella ricerca.</p>';
    }
}

function selectArticle(article) {
    selectedArticle = article;

    document.querySelectorAll('.article-result-item').forEach(el => el.classList.remove('selected'));
    event.currentTarget.classList.add('selected');

    document.getElementById('selectedCode').textContent = article.code;
    document.getElementById('selectedDesc').textContent = article.description;
    document.getElementById('quantityLabel').textContent = `Quantità (${article.um_label})`;
    document.getElementById('overrideQty').value = '';
    document.getElementById('selectedArticlePanel').classList.remove('d-none');
    document.getElementById('overrideQty').focus();
}

function proceedWithOverride() {
    if (!selectedArticle) { showToast('Seleziona un articolo.', 'warning'); return; }
    const qty = parseFloat(document.getElementById('overrideQty').value);
    if (!qty || qty <= 0) { showToast('Inserisci una quantità valida.', 'warning'); return; }

    const params = new URLSearchParams({
        article_code: selectedArticle.code,
        description:  selectedArticle.description,
        um:           selectedArticle.um_label,
        lot:          lastLot,
        db_source:    'not_found',
        lot_match:    '0',
    });
    window.location.href = '{{ route('article') }}?' + params.toString();
}
</script>
@endsection

@extends('layouts.app')

@section('title', 'Scanner')

{{--
    Single page for scan → article → save, so it keeps working without WiFi:
    lookups fall back to the data copy on the phone (public/js/offline-lookup.js) and every record
    is written on the phone first, then sent to the server (public/js/offline-store.js).
    The page must stay open: without network it cannot be loaded again.
--}}

@section('extra-styles')
#qr-reader { width: 100% !important; border-radius: 12px; overflow: hidden; }
#qr-reader video { border-radius: 12px; }
.toast-container { z-index: 9999; }
.btn-scan-action { min-height: 52px; font-size: 1.05rem; }
#startQrBtn, #stopQrBtn { min-height: 48px; }
.article-result-item { cursor: pointer; border: 2px solid transparent; transition: .15s; }
.article-result-item:hover, .article-result-item.selected { border-color: #0d6efd; background: #f0f5ff; }
.lot-badge { font-size: 1rem; font-weight: 600; letter-spacing: .03em; }
.article-card { border-left: 4px solid #0d6efd; }
.article-card.not-found { border-left-color: #dc3545; }
.lot-warning { background: #fff3cd; border: 1px solid #ffc107; border-radius: 8px; }
.weight-calc { background: #f0f9ff; border: 1px solid #0dcaf0; border-radius: 10px; }
.qty-input { font-size: 1.5rem; font-weight: 700; text-align: center; }
.net-dot { width: .7rem; height: .7rem; border-radius: 50%; display: inline-block; flex: none; }
#netBar { cursor: pointer; }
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
        <div id="loadingText">Ricerca in corso...</div>
    </div>
</div>

<div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">

        {{-- Connection / records waiting to be sent --}}
        <div id="netBar" class="alert py-2 px-3 mb-2 d-flex align-items-center gap-2 small alert-light border" title="Dettagli">
            <span class="net-dot bg-secondary" id="netDot"></span>
            <span id="netText" class="fw-semibold">Verifica connessione…</span>
            <span id="netPending" class="ms-auto text-end"></span>
            <i class="bi bi-chevron-down" id="netChevron"></i>
        </div>
        <div id="sessionAlert" class="alert alert-danger py-2 small d-none">
            <i class="bi bi-person-x-fill me-1"></i>
            <strong>Sessione scaduta.</strong> Le registrazioni restano salvate sul telefono.
            Quando sei sotto WiFi <a href="{{ route('login') }}" class="alert-link">accedi di nuovo</a> con lo stesso utente: verranno inviate da sole.
        </div>

        {{-- Details: records on the phone, data copy --}}
        <div id="queuePanel" class="card border-0 shadow-sm mb-3 d-none">
            <div class="card-body p-3 small">
                <div class="d-flex align-items-center mb-2">
                    <strong><i class="bi bi-phone me-1"></i>Registrazioni sul telefono</strong>
                    <button type="button" class="btn btn-sm btn-primary ms-auto" id="syncNowBtn">
                        <i class="bi bi-cloud-upload me-1"></i>Invia ora
                    </button>
                </div>
                <div id="queueList" class="mb-3"></div>
                <div class="text-muted" id="dataInfo"></div>
                <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="refreshDataBtn">
                    <i class="bi bi-arrow-repeat me-1"></i>Aggiorna dati offline
                </button>
            </div>
        </div>

        {{-- Location bar --}}
        <div class="alert alert-primary py-2 mb-3 d-flex align-items-center gap-2">
            <i class="bi bi-geo-alt-fill fs-5"></i>
            <div><strong id="locWarehouse"></strong> &rarr; <strong id="locArea"></strong></div>
            <button type="button" class="btn btn-sm btn-outline-primary ms-auto" id="changeLocationBtn">
                <i class="bi bi-pencil-square"></i> Cambia
            </button>
        </div>

        {{-- ═══════════════ SCAN ═══════════════ --}}
        <div id="scanView">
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

            {{-- OmniTrack lot linked to several Esolver lots: the operator picks the one in hand --}}
            <div id="esolverLotPanel" class="card border-primary border-2 shadow-sm mb-3 d-none">
                <div class="card-header bg-primary text-white fw-bold">
                    <i class="bi bi-list-check me-2"></i>Lotto collegato a più lotti Esolver
                </div>
                <div class="card-body p-3">
                    <div class="mb-1">
                        <label class="form-label small fw-semibold text-muted mb-0">Lotto OmniTrack</label>
                        <div class="lot-badge text-primary" id="esolverLotOmni"></div>
                        <div class="small text-muted" id="esolverLotArticle"></div>
                    </div>
                    <p class="small text-muted mb-2">Seleziona il lotto Esolver (lotto fornitore) che hai in mano:</p>
                    <div id="esolverLotList"></div>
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
                    <div id="notFoundOfflineNote" class="alert alert-secondary py-2 small d-none">
                        <i class="bi bi-wifi-off me-1"></i>Cercato nella copia dei dati sul telefono: se il lotto è più recente della copia,
                        all'invio il server lo cercherà di nuovo e completerà i dati.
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

        {{-- ═══════════════ ARTICLE ═══════════════ --}}
        <div id="articleView" class="d-none">
            <div class="card border-0 shadow-sm mb-3 article-card" id="articleCard">
                <div class="card-header py-2 d-flex align-items-center justify-content-between text-white" id="articleHeader">
                    <span class="fw-bold" id="articleHeaderText"></span>
                    <button type="button" class="btn btn-sm btn-light" onclick="backToScan()">
                        <i class="bi bi-arrow-left"></i> Indietro
                    </button>
                </div>
                <div class="card-body p-3">
                    <table class="table table-sm mb-0">
                        <tr><th class="text-muted" style="width:40%">Codice</th><td class="fw-bold" id="aCode"></td></tr>
                        <tr><th class="text-muted">Descrizione</th><td id="aDesc"></td></tr>
                        <tr><th class="text-muted">U.M.</th><td id="aUm"></td></tr>
                        <tr><th class="text-muted">Lotto</th><td><span id="aLot"></span><span id="aLotBadge"></span></td></tr>
                        <tr id="aEsolverCodeRow">
                            <th class="text-muted">Codice Esolver</th>
                            <td class="fw-semibold"><code id="aEsolverCode"></code>
                                <small class="text-muted d-block">da OmniTrack (CodArtEsolver)</small></td>
                        </tr>
                        <tr id="aEsolverLotRow">
                            <th class="text-muted">Lotto Esolver</th>
                            <td class="fw-semibold"><span id="aEsolverLot"></span>
                                <small class="text-muted d-block">da OmniTrack (Codice lotto fornitore)</small></td>
                        </tr>
                        <tr><th class="text-muted">Scadenza</th><td id="aExpiry"></td></tr>
                        <tr><th class="text-muted">Magazzino</th><td id="aLocation"></td></tr>
                    </table>
                    <div id="aOfflineNote" class="small text-muted mt-2 d-none">
                        <i class="bi bi-wifi-off me-1"></i><span></span>
                    </div>
                </div>
            </div>

            <div class="lot-warning p-3 mb-3 d-none" id="lotWarning">
                <i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>
                <strong>Attenzione:</strong> Il lotto scansionato non corrisponde a quello nel database.
                Verifica che il prodotto sia corretto prima di procedere.
            </div>

            <form id="saveForm" novalidate>
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body p-3">

                        <div class="alert alert-danger d-none" id="saveError"></div>

                        {{-- Weight calculator (always available, collapsed by default) --}}
                        <div class="weight-calc p-3 mb-3">
                            <button type="button"
                                class="btn btn-sm btn-outline-info w-100 d-flex align-items-center justify-content-between"
                                id="calcToggle" onclick="toggleCalc()">
                                <span class="fw-bold">
                                    <i class="bi bi-calculator me-2"></i>Calcolatore Peso
                                </span>
                                <i class="bi bi-chevron-right" id="calcChevron"></i>
                            </button>
                            <div id="calcBody" style="display:none" class="mt-3">
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold">Pezzi campione</label>
                                        <input type="text" inputmode="numeric" id="sample_count_calc"
                                            class="form-control text-center" placeholder="N.">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold">Peso campione (kg)</label>
                                        <input type="number" id="sample_weight_calc"
                                            class="form-control text-center" step="0.001" min="0.001" placeholder="kg">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold">Peso totale (kg)</label>
                                        <input type="number" id="total_weight_calc"
                                            class="form-control text-center" step="0.001" min="0" placeholder="kg">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold">
                                            Tara (kg) <span class="text-muted fw-normal">(opzionale)</span>
                                        </label>
                                        <input type="number" id="tare_calc"
                                            class="form-control text-center" step="0.001" min="0" placeholder="0" value="0">
                                    </div>
                                </div>
                                <button type="button" class="btn btn-info w-100 text-white fw-bold" onclick="calculateQty()">
                                    <i class="bi bi-calculator me-2"></i>Calcola Quantità
                                </button>
                                <small class="text-muted d-block text-center mt-1">
                                    Formula: ((Peso totale − Tara) ÷ Peso campione) × Pezzi campione
                                    <br>Se l'unità di misura è a pezzi il risultato è arrotondato per difetto.
                                </small>
                                <div class="alert alert-warning py-2 px-3 mt-2 mb-0 text-start" style="font-size:0.8rem">
                                    <i class="bi bi-info-circle me-1"></i>
                                    <strong>Come inserire i numeri:</strong>
                                    usa <strong>punto o virgola solo per i decimali</strong> (es. <code>1.5</code> oppure <code>1,5</code> = un chilo e mezzo).
                                    Per numeri grandi scrivi tutto attaccato senza separatori (es. <code>10000</code> = diecimila pezzi, non <code>10.000</code>).
                                </div>
                            </div>
                        </div>

                        {{-- UM selezionabile --}}
                        <div class="mb-2">
                            <label class="form-label fw-semibold small mb-1">
                                <i class="bi bi-rulers me-1"></i>Unità di misura
                            </label>
                            <select id="um-select" class="form-select form-select-sm" style="max-width:200px"></select>
                            <input type="text" id="um-custom" class="form-control form-control-sm mt-1 d-none"
                                   style="max-width:200px" placeholder="Scrivi unità di misura..." maxlength="50">
                        </div>

                        {{-- Quantity --}}
                        <div class="mb-3">
                            <label for="quantity" class="form-label fw-bold fs-5">
                                <i class="bi bi-123 me-1"></i>Quantità *
                            </label>
                            <input type="number" id="quantity" class="form-control qty-input"
                                step="any" min="0" placeholder="0" required>
                            <div class="invalid-feedback" id="quantityError"></div>
                        </div>

                        {{-- Notes --}}
                        <div class="mb-3">
                            <label for="notes" class="form-label fw-semibold">
                                <i class="bi bi-chat-left-text me-1"></i>Note <small class="text-muted">(opzionale)</small>
                            </label>
                            <textarea id="notes" class="form-control" rows="2" placeholder="Note aggiuntive..." maxlength="1000"></textarea>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-success btn-lg fw-bold" id="saveBtn">
                                <i class="bi bi-floppy-fill me-2"></i>Salva Registrazione
                            </button>
                            <button type="button" class="btn btn-outline-secondary" onclick="backToScan()">
                                <i class="bi bi-x-circle me-2"></i>Annulla
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

    </div>
</div>

{{-- ═══════════════ LOCATION ═══════════════ --}}
<div class="modal fade" id="locationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-geo-alt-fill me-2"></i>Dove ti trovi?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="mWarehouse">Magazzino</label>
                    <select id="mWarehouse" class="form-select form-select-lg"></select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="mArea">Area</label>
                    <input type="search" id="mAreaFilter" class="form-control mb-1 d-none" placeholder="Cerca area..." autocomplete="off">
                    <select id="mArea" class="form-select form-select-lg"></select>
                    <div class="text-danger small mt-1 d-none" id="mAreaAlert">Seleziona un'area.</div>
                </div>
                <div class="mb-3 d-none" id="mPositionSection">
                    <label class="form-label fw-semibold" for="mPosition">Postazione</label>
                    <input type="search" id="mPositionFilter" class="form-control mb-1 d-none" placeholder="Cerca postazione..." autocomplete="off">
                    <select id="mPosition" class="form-select form-select-lg"></select>
                    <div class="text-danger small mt-1 d-none" id="mPositionAlert">Seleziona una postazione.</div>
                </div>
                <div class="mb-3 d-none" id="mSideSection">
                    <label class="form-label fw-semibold" for="mSide">Lato</label>
                    <select id="mSide" class="form-select form-select-lg"></select>
                    <div class="text-danger small mt-1 d-none" id="mSideAlert">Seleziona il lato.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary w-100 btn-scan-action" id="mConfirm">
                    <i class="bi bi-check-lg me-1"></i>Conferma posizione
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="/js/html5-qrcode.min.js"></script>
<script src="/js/jsQR.js"></script>
<script src="/js/qr-photo.js?v=3"></script>
<script src="/js/offline-lookup.js?v=3"></script>
<script src="/js/offline-store.js?v=2"></script>
<script>
const USER_ID   = {{ (int) auth()->id() }};
const TREE      = @json($tree);
const UM_LIST   = @json($umList);
const PIECE_UMS = @json(array_map('strtoupper', config('inventory.piece_ums', [])));
const URLS = {
    lookup:   @json(route('api.article-lookup')),
    search:   @json(route('api.articles.search')),
    location: @json(route('location')),
    ping:     @json(route('api.offline.ping')),
    manifest: @json(route('api.offline.manifest')),
    bundle:   @json(route('api.offline.bundle')),
    sync:     @json(route('api.offline.sync')),
};
const CSRF = document.querySelector('meta[name="csrf-token"]').content;
const LOCATION_KEY = 'inventario-location-' + USER_ID;

let qrScanner = null;
let lastLot = '';
let lastLookupOffline = false;
let selectedArticle = null;
let searchTimeout = null;
let current = null;          // article shown in the article view
let lookupPending = false;   // ignores a double read of the same scan

const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));

// ── Toast ──────────────────────────────────────────────────────────────────
function showToast(message, type = 'danger', delay = 4000) {
    const toast = document.getElementById('scanToast');
    toast.className = `toast align-items-center border-0 bg-${type} ${type === 'warning' ? 'text-dark' : 'text-white'}`;
    document.getElementById('toastMessage').textContent = message;
    bootstrap.Toast.getOrCreateInstance(toast, { delay }).show();
}

function setLoading(show, text = 'Ricerca in corso...') {
    const el = document.getElementById('loadingOverlay');
    document.getElementById('loadingText').textContent = text;
    el.classList.toggle('d-none', !show);
    el.classList.toggle('d-flex', show);
}

// ── Location ───────────────────────────────────────────────────────────────
// Current location: the session one, or one picked without network (sent to the server when online)
let location_ = @json($location);
try {
    const saved = JSON.parse(localStorage.getItem(LOCATION_KEY) || 'null');
    if (saved && saved.pending) location_ = saved;
} catch (e) {}

function findWarehouse(id) { return TREE.find(w => w.id === Number(id)) || null; }

function renderLocation() {
    document.getElementById('locWarehouse').textContent = location_.warehouse_name;
    document.getElementById('locArea').textContent = location_.area_label;
    const nav = document.getElementById('navLocation');
    if (nav) nav.textContent = `${location_.warehouse_name} / ${location_.area_label}`;
    const navM = document.getElementById('navLocationMobile');
    if (navM) navM.textContent = `${location_.warehouse_name} → ${location_.area_label}`;
}

/** Tell the server the location chosen on the phone (keeps the session in step) */
let pushingLocation = false;
async function pushLocation() {
    if (!location_.pending || pushingLocation || !OfflineStore.isOnline()) return;
    pushingLocation = true;
    const body = new URLSearchParams({ _token: OfflineStore.csrf(), warehouse_id: location_.warehouse_id,
        area_id: location_.area_id || '', position_id: location_.position_id || '', side: location_.side || '' });
    try {
        const resp = await OfflineStore.request(URLS.location, { method: 'POST', body,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'text/html' } });
        if (resp.ok) {
            location_.pending = false;
            localStorage.removeItem(LOCATION_KEY);
        }
    } catch (e) {
    } finally {
        pushingLocation = false;
    }
}

const FILTER_FROM = 12;
const mWarehouse = document.getElementById('mWarehouse');
const mArea = document.getElementById('mArea');
const mPosition = document.getElementById('mPosition');
const mAreaFilter = document.getElementById('mAreaFilter');
const mPositionFilter = document.getElementById('mPositionFilter');
const mSide = document.getElementById('mSide');
const SIDE_LABELS = @json(\App\Models\Position::SIDES);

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
function mAreas() { const w = findWarehouse(mWarehouse.value); return w ? w.areas : []; }
function mCurrentArea() { return mAreas().find(a => String(a.id) === mArea.value) || null; }

function mCurrentPosition() {
    const a = mCurrentArea();
    return a ? (a.positions.find(x => String(x.id) === mPosition.value) || null) : null;
}
// Sides of the chosen position, or of the area when it has no positions
function mCurrentSides() {
    const a = mCurrentArea();
    if (!a) return [];
    if (a.positions.length) { const p = mCurrentPosition(); return p && p.sides ? p.sides : []; }
    return a.sides || [];
}
// Only positions / areas with sides (left / centre / right) show the "Lato" menu
function mUpdateSides(keep) {
    document.getElementById('mSideAlert').classList.add('d-none');
    const sides = mCurrentSides();
    const current = keep || mSide.value;
    document.getElementById('mSideSection').classList.toggle('d-none', !sides.length);
    mSide.innerHTML = '<option value="">— Seleziona lato —</option>'
        + sides.map(s => `<option value="${s}">${s} — ${esc(SIDE_LABELS[s] || s)}</option>`).join('');
    if (sides.includes(current)) mSide.value = current;
    if (sides.length === 1) mSide.value = sides[0];
}
function mUpdatePositions(keep, keepSide) {
    document.getElementById('mPositionAlert').classList.add('d-none');
    const a = mCurrentArea();
    const list = a ? a.positions : [];
    const section = document.getElementById('mPositionSection');
    if (!list.length) { section.classList.add('d-none'); mPosition.innerHTML = ''; mPositionFilter.value = ''; mUpdateSides(keepSide); return; }
    section.classList.remove('d-none');
    mPositionFilter.classList.toggle('d-none', list.length < FILTER_FROM);
    fillSelect(mPosition, list, '— Seleziona postazione —', mPositionFilter.value, keep || mPosition.value);
    if (list.length === 1) mPosition.value = list[0].id;
    mUpdateSides(keepSide);
}
function mUpdateAreas(keepArea, keepPosition, keepSide) {
    document.getElementById('mAreaAlert').classList.add('d-none');
    mAreaFilter.value = ''; mPositionFilter.value = '';
    const areas = mAreas();
    if (!areas.length) {
        mArea.innerHTML = '<option value="">Nessuna area</option>';
        mArea.disabled = true;
        mAreaFilter.classList.add('d-none');
    } else {
        mArea.disabled = false;
        mAreaFilter.classList.toggle('d-none', areas.length < FILTER_FROM);
        fillSelect(mArea, areas, '— Seleziona area —', '', keepArea);
    }
    mPosition.innerHTML = '';
    mUpdatePositions(keepPosition, keepSide);
}

function openLocation() {
    mWarehouse.innerHTML = '<option value="">— Seleziona magazzino —</option>' +
        TREE.map(w => `<option value="${w.id}">${esc(w.name)}</option>`).join('');
    mWarehouse.value = location_.warehouse_id || '';
    mUpdateAreas(location_.area_id, location_.position_id, location_.side);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('locationModal')).show();
}

mWarehouse.addEventListener('change', () => mUpdateAreas());
mArea.addEventListener('change', () => { mPositionFilter.value = ''; mPosition.value = ''; mUpdatePositions(); });
mAreaFilter.addEventListener('input', function () {
    const keep = mArea.value;
    fillSelect(mArea, mAreas(), '— Seleziona area —', this.value, keep);
    if (mArea.value !== keep) { mPositionFilter.value = ''; mPosition.value = ''; }
    mUpdatePositions();
});
mPositionFilter.addEventListener('input', function () {
    const a = mCurrentArea();
    fillSelect(mPosition, a ? a.positions : [], '— Seleziona postazione —', this.value, mPosition.value);
    mUpdateSides();
});
mPosition.addEventListener('change', () => mUpdateSides());
mSide.addEventListener('change', () => document.getElementById('mSideAlert').classList.add('d-none'));
document.getElementById('changeLocationBtn').addEventListener('click', openLocation);

document.getElementById('mConfirm').addEventListener('click', () => {
    const w = findWarehouse(mWarehouse.value);
    if (!w) { mWarehouse.focus(); return; }
    const a = mCurrentArea();
    if (w.areas.length && !a) { document.getElementById('mAreaAlert').classList.remove('d-none'); mArea.focus(); return; }
    const p = a ? a.positions.find(x => String(x.id) === mPosition.value) : null;
    if (a && a.positions.length && !p) { document.getElementById('mPositionAlert').classList.remove('d-none'); mPosition.focus(); return; }
    const sides = mCurrentSides();
    const side = sides.length ? mSide.value : '';
    if (sides.length && !sides.includes(side)) { document.getElementById('mSideAlert').classList.remove('d-none'); mSide.focus(); return; }

    location_ = {
        warehouse_id: w.id, warehouse_name: w.name,
        area_id: a ? a.id : null, position_id: p ? p.id : null, side: side || null,
        area_label: [a && a.name, p && p.name, side].filter(Boolean).join(' › '),
        pending: true,
    };
    localStorage.setItem(LOCATION_KEY, JSON.stringify(location_));
    renderLocation();
    pushLocation();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('locationModal')).hide();
    showToast('Posizione aggiornata.', 'success', 2000);
});

// ── Connection status and queue ────────────────────────────────────────────
function fmtDate(iso) {
    const d = new Date(iso);
    return isNaN(d) ? '' : d.toLocaleString('it-IT', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function renderStatus(s) {
    const bar = document.getElementById('netBar');
    document.getElementById('netDot').className = 'net-dot ' + (s.online ? 'bg-success' : 'bg-danger');
    bar.className = 'alert py-2 px-3 mb-2 d-flex align-items-center gap-2 small border ' + (s.online ? 'alert-light' : 'alert-warning');
    document.getElementById('netText').textContent = s.online ? 'Connesso' : 'Senza rete — salvo sul telefono';
    let p = '';
    if (s.pending) p += `<span class="badge bg-warning text-dark">${s.pending} da inviare</span> `;
    if (s.errors) p += `<span class="badge bg-danger">${s.errors} con errore</span>`;
    if (!s.pending && !s.errors) p = '<span class="text-success"><i class="bi bi-check2-all"></i> tutto inviato</span>';
    document.getElementById('netPending').innerHTML = p;
    document.getElementById('sessionAlert').classList.toggle('d-none', !s.sessionExpired);

    let info;
    if (s.dataReady && s.dataInfo) info = `Dati per lavorare senza rete: copia del ${fmtDate(s.dataInfo.generated_at)}` + (s.dataLoading ? ' (verifica aggiornamenti…)' : '');
    else if (s.dataLoading) info = 'Scaricamento dati per lavorare senza rete…';
    else info = '<span class="text-danger">Dati per lavorare senza rete non ancora scaricati: serve il WiFi.</span>';
    document.getElementById('dataInfo').innerHTML = info;

    renderQueue();
    if (s.online) pushLocation();
}

function renderQueue() {
    const q = OfflineStore.queue();
    const list = document.getElementById('queueList');
    if (!q.length) { list.innerHTML = '<div class="text-muted">Nessuna registrazione in attesa.</div>'; return; }
    list.innerHTML = q.map(r => `
        <div class="border rounded p-2 mb-1 ${r.error ? 'border-danger' : ''}">
            <div class="d-flex">
                <div>
                    <strong>${esc(r.article_code)}</strong> · ${esc(r.quantity)} ${esc(r.um || '')}
                    <div class="text-muted">${esc(r.lot || '')} · ${esc(r.location_label || '')} · ${fmtDate(r.scanned_at)}</div>
                </div>
                ${r.error ? '' : '<span class="badge bg-warning text-dark ms-auto align-self-start">in attesa</span>'}
            </div>
            ${r.error ? `<div class="text-danger mt-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>${esc(r.error)}</div>
                <div class="mt-1 d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-retry="${esc(r.uuid)}">Riprova</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-remove="${esc(r.uuid)}">Elimina</button>
                </div>` : ''}
        </div>`).join('');
    list.querySelectorAll('[data-retry]').forEach(b => b.addEventListener('click', () => OfflineStore.retry(b.dataset.retry)));
    list.querySelectorAll('[data-remove]').forEach(b => b.addEventListener('click', () => {
        if (confirm('Eliminare questa registrazione? Non verrà salvata sul server.')) OfflineStore.remove(b.dataset.remove);
    }));
}

document.getElementById('netBar').addEventListener('click', () => {
    const panel = document.getElementById('queuePanel');
    panel.classList.toggle('d-none');
    document.getElementById('netChevron').className = panel.classList.contains('d-none') ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
});
document.getElementById('syncNowBtn').addEventListener('click', async () => {
    await OfflineStore.ping();
    if (!OfflineStore.isOnline()) { showToast('Il server non risponde (WiFi assente o server occupato). Le registrazioni restano sul telefono: riprovo da solo.', 'warning'); return; }
    await OfflineStore.sync();
    const s = OfflineStore.status();
    showToast(s.pending ? `${s.pending} registrazioni ancora da inviare.` + (s.lastSyncError ? ' ' + s.lastSyncError : '') : 'Tutte le registrazioni sono state inviate.', s.pending ? 'warning' : 'success');
});
document.getElementById('refreshDataBtn').addEventListener('click', async () => {
    if (!OfflineStore.isOnline()) { showToast('Serve il WiFi per aggiornare i dati.', 'warning'); return; }
    await OfflineStore.refreshData(true);
    showToast('Dati verificati.', 'success', 2000);
});

// Without network the app cannot be loaded again: stay on this page
document.addEventListener('click', e => {
    const a = e.target.closest('a[href]');
    if (!a || a.getAttribute('href').startsWith('#') || OfflineStore.isOnline()) return;
    e.preventDefault();
    showToast('Sei senza rete: resta su questa pagina finché non torna il WiFi.', 'warning');
});
const logoutForm = document.getElementById('logoutForm');
if (logoutForm) {
    logoutForm.addEventListener('submit', async e => {
        if (logoutForm.dataset.confirmed) return;
        e.preventDefault();
        if (!OfflineStore.isOnline()) { showToast('Sei senza rete: non puoi uscire adesso.', 'warning'); return; }
        await OfflineStore.sync();
        const s = OfflineStore.status();
        if ((s.pending || s.errors) && !confirm(`Ci sono ${s.pending + s.errors} registrazioni non inviate. Restano su questo telefono e verranno inviate al prossimo accesso con il tuo utente. Uscire comunque?`)) return;
        logoutForm.dataset.confirmed = '1';
        logoutForm.submit();
    });
}
window.addEventListener('beforeunload', e => {
    if (!OfflineStore.isOnline()) { e.preventDefault(); e.returnValue = ''; }
});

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

if (!liveCameraAvailable()) {
    document.getElementById('qrPhotoHint').classList.remove('d-none');
}

// ── Lookup ─────────────────────────────────────────────────────────────────
// What the reader sent, without line breaks and the ';' some Zebra readers add at the end
function cleanScan(raw) {
    return String(raw).replace(/[\r\n]/g, '').trim().replace(/;+$/, '').trim();
}

function manualLookup() {
    const lotInput = document.getElementById('lotInput');
    const lot = cleanScan(lotInput.value);
    lotInput.value = lot;
    if (!lot) { showToast('Inserisci il valore del lotto.', 'warning'); return; }
    doLookup(lot);
}

// Parse OmniTrack QR before the lookup:
// Format: {lot}#37{qty}#15{YYMMDD}  e.g. 7891-14326112#371080#15271119
// If no letters before first '#' → OmniTrack; extract lot and expiry client-side.
function parseQrInput(raw) {
    if (!raw.includes('#')) return { lot: raw, expiry: '' };
    const beforeHash = raw.split('#')[0];
    if (/[a-zA-Z]/.test(beforeHash)) return { lot: raw, expiry: '' }; // Esolver QR: as-is
    const lot = beforeHash;
    let expiry = '';
    const m = raw.match(/#15(\d{6})/);
    if (m) expiry = `20${m[1].slice(0, 2)}-${m[1].slice(2, 4)}-${m[1].slice(4, 6)}`;
    return { lot, expiry };
}

/** Same answer as the server; the copy on the phone when the server cannot be reached */
async function lookupAny(lot) {
    if (OfflineStore.isOnline()) {
        try {
            const resp = await OfflineStore.request(URLS.lookup, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': OfflineStore.csrf() },
                body: JSON.stringify({ lot, scan_type: 'unified' }),
            }, 8000);
            if (resp.ok) return { data: await resp.json(), offline: false };
            if (resp.status === 401 || resp.status === 419) OfflineStore.ping();
        } catch (e) {
            OfflineStore.setOnline(false);
        }
    }
    if (!OfflineLookup.ready()) return { data: null, offline: true };
    return { data: OfflineLookup.lookup(lot), offline: true };
}

async function doLookup(lotValue) {
    setLoading(true);
    hideNotFound();
    document.getElementById('multiplePanel').classList.add('d-none');
    document.getElementById('esolverLotPanel').classList.add('d-none');

    const parsed = parseQrInput(cleanScan(lotValue));
    const sendLot = parsed.lot;
    const clientExpiry = parsed.expiry;

    try {
        const { data, offline } = await lookupAny(sendLot);
        setLoading(false);
        lastLookupOffline = offline;
        if (!data) {
            showToast('Senza rete e senza dati sul telefono: torna sotto WiFi per scaricarli.', 'danger', 6000);
            return;
        }
        if (data.found && Array.isArray(data.candidates) && data.candidates.length > 1) {
            showMultiple(data.lot, data.candidates, clientExpiry, sendLot);
        } else if (data.found && Array.isArray(data.esolver_lot_choices) && data.esolver_lot_choices.length > 1) {
            showEsolverLotChoice(data, clientExpiry, sendLot);
        } else if (data.found) {
            showArticle(data, clientExpiry, sendLot);
        } else {
            showNotFound(sendLot);
        }
    } catch (err) {
        setLoading(false);
        showToast('Errore nella ricerca: ' + err.message, 'danger');
    }
}

// ── Lot shared by several articles ─────────────────────────────────────────
function showMultiple(lot, candidates, clientExpiry, lookupInput) {
    document.getElementById('multipleLot').textContent = lot;
    const list = document.getElementById('multipleList');
    list.innerHTML = candidates.map((c, i) => `
        <button type="button" class="article-result-item w-100 text-start p-2 rounded mb-1 border bg-white" data-i="${i}">
            <div class="fw-semibold">${esc(c.article_code)}</div>
            <div class="text-muted small">${esc(c.description) || '—'}</div>
            ${c.um ? `<span class="badge bg-secondary">${esc(c.um)}</span>` : ''}
        </button>`).join('');
    list.querySelectorAll('button').forEach(btn =>
        btn.addEventListener('click', () => showArticle(candidates[btn.dataset.i], clientExpiry, lookupInput)));
    const panel = document.getElementById('multiplePanel');
    panel.classList.remove('d-none');
    panel.scrollIntoView({ behavior: 'smooth' });
}

function showEsolverLotChoice(data, clientExpiry, lookupInput) {
    document.getElementById('esolverLotOmni').textContent = data.lot;
    document.getElementById('esolverLotArticle').textContent = `${data.article_code} — ${data.description || ''}`;
    const list = document.getElementById('esolverLotList');
    list.innerHTML = data.esolver_lot_choices.map((c, i) => `
        <button type="button" class="article-result-item w-100 text-start p-2 rounded mb-1 border bg-white" data-i="${i}">
            <div class="fw-semibold">Lotto Esolver ${esc(c.esolver_lot)}</div>
            <div class="text-muted small">${esc(c.esolver_article_code || '')}</div>
            ${c.um ? `<span class="badge bg-secondary">${esc(c.um)}</span>` : ''}
        </button>`).join('');
    list.querySelectorAll('button').forEach(btn =>
        btn.addEventListener('click', () => showArticle(Object.assign({}, data, data.esolver_lot_choices[btn.dataset.i]), clientExpiry, lookupInput)));
    const panel = document.getElementById('esolverLotPanel');
    panel.classList.remove('d-none');
    panel.scrollIntoView({ behavior: 'smooth' });
}

function hideMultiple() {
    document.getElementById('esolverLotPanel').classList.add('d-none');
    document.getElementById('multiplePanel').classList.add('d-none');
    document.getElementById('lotInput').value = '';
    document.getElementById('lotInput').focus();
}

// ── Not-found panel ────────────────────────────────────────────────────────
function showNotFound(lot) {
    lastLot = lot;
    document.getElementById('notFoundLot').textContent = lot;
    document.getElementById('notFoundOfflineNote').classList.toggle('d-none', !lastLookupOffline);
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

async function searchAny(q) {
    if (OfflineStore.isOnline()) {
        try {
            const resp = await OfflineStore.request(URLS.search + '?q=' + encodeURIComponent(q), {}, 8000);
            if (resp.ok) return await resp.json();
        } catch (e) {
            OfflineStore.setOnline(false);
        }
    }
    return OfflineLookup.search(q);
}

async function searchArticles() {
    const q = document.getElementById('articleSearchInput').value.trim();
    if (q.length < 2) return;

    const container = document.getElementById('articleSearchResults');
    container.innerHTML = '<div class="text-center py-2"><div class="spinner-border spinner-border-sm"></div></div>';

    try {
        const data = await searchAny(q);
        if (!data.length) {
            container.innerHTML = '<p class="text-muted small text-center py-2">Nessun risultato.</p>';
            return;
        }
        container.innerHTML = data.map((a, i) => `
            <div class="article-result-item p-2 rounded mb-1 border" data-i="${i}">
                <div class="fw-semibold small">${esc(a.code)}</div>
                <div class="text-muted" style="font-size:.8rem;">${esc(a.description)}</div>
                <span class="badge bg-secondary">${esc(a.um_label)}</span>
            </div>`).join('');
        container.querySelectorAll('.article-result-item').forEach(el =>
            el.addEventListener('click', () => selectArticle(data[el.dataset.i], el)));
    } catch (err) {
        container.innerHTML = '<p class="text-danger small text-center py-2">Errore nella ricerca.</p>';
    }
}

function selectArticle(article, el) {
    selectedArticle = article;
    document.querySelectorAll('#articleSearchResults .article-result-item').forEach(x => x.classList.remove('selected'));
    el.classList.add('selected');
    document.getElementById('selectedCode').textContent = article.code;
    document.getElementById('selectedDesc').textContent = article.description;
    document.getElementById('quantityLabel').textContent = `Quantità (${article.um_label})`;
    document.getElementById('overrideQty').value = '';
    document.getElementById('selectedArticlePanel').classList.remove('d-none');
    document.getElementById('overrideQty').focus();
}

function proceedWithOverride() {
    if (!selectedArticle) { showToast('Seleziona un articolo.', 'warning'); return; }
    const qtyText = document.getElementById('overrideQty').value;
    const qty = parseFloat(qtyText);
    if (!qty || qty <= 0) { showToast('Inserisci una quantità valida.', 'warning'); return; }

    showArticle({
        article_code: selectedArticle.code,
        description:  selectedArticle.description,
        um:           selectedArticle.um_label,
        lot:          lastLot,
        source:       'not_found',
        lot_match:    false,
    }, '', lastLot, qtyText);
}

// ── Article view ───────────────────────────────────────────────────────────
function showArticle(data, clientExpiry, lookupInput, presetQty = '') {
    current = {
        article_code: data.article_code || '',
        description:  data.description || '',
        um:           data.um || '',
        lot:          data.lot || '',
        esolver_lot:  data.esolver_lot || '',
        esolver_article_code: data.esolver_article_code || '',
        expiry_date:  data.expiry_date || clientExpiry || '',
        db_source:    data.source || 'not_found',
        lot_match:    !!data.lot_match,
        offline:      lastLookupOffline,
        lookup_input: lookupInput,
    };
    const nf = current.db_source === 'not_found';

    document.getElementById('articleCard').classList.toggle('not-found', nf);
    const header = document.getElementById('articleHeader');
    header.classList.toggle('bg-danger', nf);
    header.classList.toggle('bg-success', !nf);
    document.getElementById('articleHeaderText').innerHTML = nf
        ? '<i class="bi bi-exclamation-triangle-fill me-2"></i>Articolo non in DB'
        : `<i class="bi bi-check-circle-fill me-2"></i>Articolo trovato <small class="ms-2 opacity-75">(${current.db_source.startsWith('sqlsrv') ? 'SQL Server' : 'Access'})</small>`;

    document.getElementById('aCode').textContent = current.article_code;
    document.getElementById('aDesc').textContent = current.description || '—';
    document.getElementById('aUm').textContent = current.um || '—';
    document.getElementById('aLot').textContent = current.lot || '—';
    const showMismatch = !!current.lot && !current.lot_match && !nf;
    document.getElementById('aLotBadge').innerHTML = showMismatch
        ? ' <span class="badge bg-warning text-dark ms-1"><i class="bi bi-exclamation-triangle-fill"></i> Lotto diverso</span>'
        : (current.lot && current.lot_match ? ' <span class="badge bg-success ms-1"><i class="bi bi-check-circle-fill"></i> Corrispondente</span>' : '');
    document.getElementById('lotWarning').classList.toggle('d-none', !showMismatch);

    document.getElementById('aEsolverCodeRow').classList.toggle('d-none', !current.esolver_article_code);
    document.getElementById('aEsolverCode').textContent = current.esolver_article_code;
    document.getElementById('aEsolverLotRow').classList.toggle('d-none', !current.esolver_lot);
    document.getElementById('aEsolverLot').textContent = current.esolver_lot;

    const exp = document.getElementById('aExpiry');
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(current.expiry_date);
    if (m) {
        const d = new Date(+m[1], +m[2] - 1, +m[3]);
        const now = new Date();
        const cls = d < now ? 'text-danger' : ((d - now) / 86400000 < 30 ? 'text-warning' : 'text-success');
        exp.innerHTML = `<span class="fw-semibold ${cls}">${m[3]}/${m[2]}/${m[1]}</span>`;
    } else {
        exp.innerHTML = '<span class="text-muted small">Non presente su Esolver</span>';
    }
    document.getElementById('aLocation').textContent = `${location_.warehouse_name} / ${location_.area_label}`;

    const note = document.getElementById('aOfflineNote');
    const info = OfflineStore.status().dataInfo;
    note.classList.toggle('d-none', !current.offline);
    note.querySelector('span').textContent = 'Senza rete: dati dalla copia sul telefono' + (info ? ` del ${fmtDate(info.generated_at)}` : '') + '.';

    // Form
    document.getElementById('saveError').classList.add('d-none');
    ['sample_count_calc', 'sample_weight_calc', 'total_weight_calc', 'notes'].forEach(id => document.getElementById(id).value = '');
    document.getElementById('tare_calc').value = '0';
    document.getElementById('calcBody').style.display = 'none';
    document.getElementById('calcChevron').className = 'bi bi-chevron-right';
    const qty = document.getElementById('quantity');
    qty.value = presetQty;
    qty.classList.remove('is-invalid');
    fillUmSelect(current.um);

    document.getElementById('scanView').classList.add('d-none');
    document.getElementById('articleView').classList.remove('d-none');
    window.scrollTo(0, 0);
    qty.focus();
}

function backToScan() {
    current = null;
    document.getElementById('articleView').classList.add('d-none');
    document.getElementById('scanView').classList.remove('d-none');
    document.getElementById('multiplePanel').classList.add('d-none');
    document.getElementById('esolverLotPanel').classList.add('d-none');
    hideNotFound();
    lookupPending = false;   // the next scan may come right away
    const lotInput = document.getElementById('lotInput');
    lotInput.value = '';
    window.scrollTo(0, 0);
    lotInput.focus();
}

// UM select (same list as before, plus "Altra...")
const umSelect = document.getElementById('um-select');
const umCustom = document.getElementById('um-custom');
function fillUmSelect(um) {
    const list = UM_LIST.slice();
    if (um && !list.includes(um)) list.unshift(um);
    umSelect.innerHTML = '<option value="">— Nessuna UM —</option>' +
        list.map(u => `<option value="${esc(u)}">${esc(u)}</option>`).join('') +
        '<option value="__custom__">+ Altra...</option>';
    umSelect.value = um || '';
    umCustom.classList.add('d-none');
    umCustom.value = '';
}
umSelect.addEventListener('change', function () {
    const custom = this.value === '__custom__';
    umCustom.classList.toggle('d-none', !custom);
    if (custom) umCustom.focus(); else umCustom.value = '';
});
function chosenUm() {
    return umSelect.value === '__custom__' ? umCustom.value.trim() : umSelect.value;
}

// Weight calculator
function isPieceUm(um) { return PIECE_UMS.includes(String(um || '').trim().toUpperCase()); }
function parseCount(val) { return parseInt(val.replace(/\./g, '').replace(/,/g, '').trim(), 10); }

function calculateQty() {
    const sc   = parseCount(document.getElementById('sample_count_calc').value);
    const sw   = parseFloat(document.getElementById('sample_weight_calc').value);
    const tw   = parseFloat(document.getElementById('total_weight_calc').value);
    const tare = parseFloat(document.getElementById('tare_calc').value) || 0;

    if (!sc || sc <= 0 || !sw || sw <= 0 || isNaN(tw) || tw <= 0) {
        alert('Inserisci pezzi campione, peso campione e peso totale per il calcolo.');
        return;
    }
    const netWeight = tw - tare;
    if (netWeight <= 0) {
        alert('Il peso netto (peso totale − tara) deve essere maggiore di zero.');
        return;
    }
    let qty = (netWeight / sw) * sc;
    // Pieces can only be whole: round down (the epsilon keeps 99.9999999 at 100)
    if (isPieceUm(chosenUm())) qty = Math.floor(qty + 1e-9);
    const display = Number.isInteger(qty) ? qty.toString() : parseFloat(qty.toFixed(4)).toString();
    const q = document.getElementById('quantity');
    q.value = display;
    q.focus();
    q.select();
}

function toggleCalc() {
    const body = document.getElementById('calcBody');
    const open = body.style.display === 'none';
    body.style.display = open ? '' : 'none';
    document.getElementById('calcChevron').className = open ? 'bi bi-chevron-down' : 'bi bi-chevron-right';
}

// ── Save: always on the phone first, then sent ─────────────────────────────
document.getElementById('saveForm').addEventListener('submit', async e => {
    e.preventDefault();
    if (!current) return;
    const errBox = document.getElementById('saveError');
    errBox.classList.add('d-none');

    const qtyEl = document.getElementById('quantity');
    const qtyText = qtyEl.value.trim();
    if (qtyText === '' || isNaN(Number(qtyText)) || Number(qtyText) < 0) {
        qtyEl.classList.add('is-invalid');
        document.getElementById('quantityError').textContent = qtyText === '' ? 'La quantità è obbligatoria.'
            : (isNaN(Number(qtyText)) ? 'La quantità deve essere un numero.' : 'La quantità non può essere negativa.');
        qtyEl.focus();
        return;
    }
    qtyEl.classList.remove('is-invalid');
    if (umSelect.value === '__custom__' && !umCustom.value.trim()) { umCustom.focus(); return; }

    const record = {
        article_code: current.article_code,
        description:  current.description,
        um:           chosenUm(),
        lot:          current.lot,
        esolver_lot:  current.esolver_lot,
        esolver_article_code: current.esolver_article_code,
        expiry_date:  current.expiry_date,
        db_source:    current.db_source,
        quantity:     qtyText,
        sample_count: document.getElementById('sample_count_calc').value.trim(),
        sample_weight: document.getElementById('sample_weight_calc').value.trim(),
        total_weight: document.getElementById('total_weight_calc').value.trim(),
        tare:         document.getElementById('tare_calc').value.trim(),
        notes:        document.getElementById('notes').value.trim(),
        warehouse_id: location_.warehouse_id,
        area_id:      location_.area_id,
        position_id:  location_.position_id,
        side:         location_.area_id ? (location_.side || null) : null,
        location_label: `${location_.warehouse_name} / ${location_.area_label}`,
        offline:      current.offline || !OfflineStore.isOnline(),
        offline_lookup: current.offline,
        lookup_input: current.lookup_input,
    };

    let id;
    try {
        id = OfflineStore.add(record);
    } catch (err) {
        errBox.textContent = 'Impossibile salvare sul telefono (memoria piena?). Registrazione NON salvata.';
        errBox.classList.remove('d-none');
        return;
    }

    if (!OfflineStore.isOnline()) {
        backToScan();
        showToast('Salvato sul telefono: verrà inviato appena torna il WiFi.', 'warning');
        return;
    }

    setLoading(true, 'Salvataggio...');
    const results = await Promise.race([
        OfflineStore.sync(),
        new Promise(r => setTimeout(() => r({}), 12000)),
    ]);
    setLoading(false);
    const res = results[id];
    if (res && res.status === 'error') {
        // Refused by the server: back to the form to correct it, as with the old page
        OfflineStore.remove(id);
        errBox.textContent = res.message || 'Errore nel salvataggio.';
        errBox.classList.remove('d-none');
        return;
    }
    backToScan();
    if (res) showToast('Articolo salvato con successo.', 'success');
    else showToast('Salvato sul telefono: verrà inviato appena torna il WiFi.', 'warning');
});

// ── Start ──────────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    renderLocation();
    OfflineStore.onChange(renderStatus);
    OfflineStore.init({ userId: USER_ID, csrf: CSRF, urls: URLS });
    renderStatus(OfflineStore.status());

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
    let submitTimer = null;

    const lotInput     = document.getElementById('lotInput');
    const manualToggle = document.getElementById('manualModeToggle');

    manualToggle.checked = localStorage.getItem('manualMode') === '1';
    manualToggle.addEventListener('change', function() {
        localStorage.setItem('manualMode', this.checked ? '1' : '0');
    });
    function isManualMode() { return manualToggle.checked; }

    function fireLookup() {
        if (lookupPending) return;
        const val = cleanScan(lotInput.value);
        if (!val) { lotInput.value = ''; return; }
        lookupPending = true;
        lotInput.value = val;
        clearTimeout(submitTimer);
        manualLookup();
        setTimeout(() => { lookupPending = false; }, 1500);
    }

    ['keydown', 'keypress'].forEach(evt => {
        lotInput.addEventListener(evt, function(e) {
            if (e.key === 'Enter' || e.keyCode === 13) { e.preventDefault(); fireLookup(); }
        });
    });
    lotInput.addEventListener('beforeinput', function(e) {
        if (e.inputType === 'insertLineBreak') { e.preventDefault(); fireLookup(); }
    });
    lotInput.addEventListener('input', function() {
        if (/[\r\n]/.test(this.value)) { fireLookup(); return; }
        if (isManualMode()) return;
        clearTimeout(submitTimer);
        if (!cleanScan(this.value)) return;
        submitTimer = setTimeout(() => { if (lotInput.value.trim()) fireLookup(); }, 80);
    });

    lotInput.focus();
});
</script>
@endsection

/*
 * Offline support of the scanner page (plain http: no service worker, so the page itself stays open).
 *  - data copy: the Esolver / OmniTrack bundle is kept in IndexedDB and loaded into OfflineLookup;
 *    it is refreshed when the server has a newer one
 *  - queue: every record is first written on the phone (localStorage, per user) and then sent
 *    to /api/offline/sync; each carries a uuid so a resend never saves it twice
 *  - connection: a ping every 20 s tells whether the server is reachable
 */
(function () {
    'use strict';

    const PING_EVERY = 20000;
    const DATA_CHECK_EVERY = 15 * 60000;

    let cfg = null;
    let online = navigator.onLine !== false;
    let sessionExpired = false;
    let dataInfo = null;          // {version, generated_at} of the copy loaded in memory
    let dataLoading = false;
    let syncPromise = null;
    let syncAgain = false;
    let syncStarted = 0;
    let syncRun = 0;
    const SYNC_STUCK_AFTER = 150000;   // a send still running after this is considered lost
    let lastSyncError = null;     // why the last send failed: shown by "Invia ora"
    const listeners = [];

    // ── helpers ──────────────────────────────────────────────────────────
    function uuid() {
        if (window.crypto && crypto.randomUUID && window.isSecureContext) return crypto.randomUUID();
        const b = crypto.getRandomValues(new Uint8Array(16));
        b[6] = (b[6] & 0x0f) | 0x40;
        b[8] = (b[8] & 0x3f) | 0x80;
        const h = [...b].map(x => x.toString(16).padStart(2, '0')).join('');
        return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
    }

    /**
     * fetch with a time limit that covers the whole answer, body included: when the WiFi drops
     * while the answer is arriving (or iOS suspends the page) the body could wait forever and
     * keep the send blocked until the page is reloaded.
     */
    async function request(url, opts = {}, timeout = 10000) {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), timeout);
        try {
            const resp = await fetch(url, Object.assign({
                credentials: 'same-origin',
                cache: 'no-store',
                signal: ctrl.signal,
            }, opts, {
                headers: Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, opts.headers || {}),
            }));
            const body = await resp.text();
            return new Response(body, { status: resp.status, statusText: resp.statusText, headers: resp.headers });
        } finally {
            clearTimeout(timer);
        }
    }

    function emit() {
        const s = status();
        listeners.forEach(fn => { try { fn(s); } catch (e) { console.error(e); } });
    }

    function setOnline(value) {
        if (online === value) return;
        online = value;
        emit();
        if (value) sync();
    }

    function authFailed(resp) {
        if (resp.status === 401 || resp.status === 419) {
            sessionExpired = true;
            emit();
            return true;
        }
        return false;
    }

    // ── IndexedDB (data copy) ─────────────────────────────────────────────
    function idb() {
        return new Promise((resolve, reject) => {
            const req = indexedDB.open('inventario-offline', 1);
            req.onupgradeneeded = () => req.result.createObjectStore('kv');
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
    }
    async function idbGet(k) {
        const db = await idb();
        return new Promise((resolve, reject) => {
            const r = db.transaction('kv').objectStore('kv').get(k);
            r.onsuccess = () => resolve(r.result);
            r.onerror = () => reject(r.error);
        });
    }
    async function idbPut(k, v) {
        const db = await idb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction('kv', 'readwrite');
            tx.objectStore('kv').put(v, k);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
            tx.onabort = () => reject(tx.error);
        });
    }

    function loadText(text, info) {
        const bundle = JSON.parse(text);
        OfflineLookup.load(bundle);
        dataInfo = { version: info.version, generated_at: bundle.generated_at || info.generated_at };
    }

    /** Load the copy saved on the phone, then download a newer one if the server has it */
    async function refreshData(force = false) {
        if (dataLoading) return;
        dataLoading = true;
        emit();
        try {
            if (!dataInfo) {
                try {
                    const saved = await idbGet('bundle');
                    if (saved && saved.text) loadText(saved.text, saved);
                } catch (e) {
                    console.warn('Offline data: cannot read the saved copy', e);
                }
                emit();
            }
            if (!online && !force) return;

            const resp = await request(cfg.urls.manifest, {}, 10000);
            if (authFailed(resp) || !resp.ok) return;
            const manifest = await resp.json();
            if (dataInfo && dataInfo.version === manifest.version) return;

            const bundleResp = await request(cfg.urls.bundle, {}, 10 * 60000);
            if (authFailed(bundleResp) || !bundleResp.ok) return;
            const text = await bundleResp.text();
            loadText(text, manifest);
            try {
                await idbPut('bundle', { version: manifest.version, generated_at: manifest.generated_at, text });
            } catch (e) {
                console.warn('Offline data: cannot save the copy on the phone', e);
            }
        } catch (e) {
            console.warn('Offline data refresh failed', e);
        } finally {
            dataLoading = false;
            emit();
        }
    }

    // ── queue ─────────────────────────────────────────────────────────────
    const queueKey = () => 'inventario-queue-' + cfg.userId;

    function readQueue() {
        try { return JSON.parse(localStorage.getItem(queueKey()) || '[]'); } catch (e) { return []; }
    }
    function writeQueue(q) {
        localStorage.setItem(queueKey(), JSON.stringify(q));
        emit();
    }

    /** Write a record on the phone; returns its uuid */
    function add(record) {
        const item = Object.assign({}, record, {
            uuid: uuid(),
            user_id: cfg.userId,
            scanned_at: new Date().toISOString(),
            error: null,
        });
        const q = readQueue();
        q.push(item);
        writeQueue(q);   // throws when the phone storage is full: the caller keeps the form
        return item.uuid;
    }

    function remove(id) {
        writeQueue(readQueue().filter(r => r.uuid !== id));
    }

    /** Clear the error of a record so the next sync sends it again */
    function retry(id) {
        writeQueue(readQueue().map(r => (r.uuid === id ? Object.assign(r, { error: null }) : r)));
        sync();
    }

    /** Send the waiting records (records with an error wait for the operator). Resolves to the results by uuid. */
    function sync() {
        if (syncPromise && Date.now() - syncStarted < SYNC_STUCK_AFTER) {
            syncAgain = true;
            return syncPromise;
        }
        // (a stuck send is left behind: a record sent twice is saved once, thanks to its uuid)
        const run = ++syncRun;
        syncStarted = Date.now();
        syncPromise = (async () => {
            const done = {};
            try {
                const later = new Set();   // records the server asked to send again later
                let tokenRefreshed = false;
                lastSyncError = null;
                do {
                    syncAgain = false;
                    for (;;) {
                        const batch = readQueue().filter(r => !r.error && !later.has(r.uuid)).slice(0, 20);
                        if (!batch.length) break;
                        let resp, data;
                        try {
                            resp = await request(cfg.urls.sync, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                                body: JSON.stringify({ v: 2, records: batch }),
                            }, 90000);
                        } catch (e) {
                            // Timeout: the server is busy, not unreachable; the next ping decides
                            if (e && e.name === 'AbortError') {
                                lastSyncError = 'Il server è lento a rispondere: riprovo tra poco.';
                            } else {
                                lastSyncError = 'Server non raggiungibile.';
                                setOnline(false);
                            }
                            return done;
                        }
                        if (resp.status === 419 && !tokenRefreshed) {
                            // Security token of the page out of date: take a fresh one and send again
                            tokenRefreshed = true;
                            await ping(true);
                            continue;
                        }
                        if (authFailed(resp)) { lastSyncError = 'Sessione scaduta: accedi di nuovo.'; return done; }
                        try {
                            if (!resp.ok) throw new Error('HTTP ' + resp.status);
                            data = await resp.json();
                        } catch (e) {
                            // Server error: try again at the next ping
                            console.warn('Sync failed', resp.status, e);
                            lastSyncError = `Errore del server (${resp.status}): riprovo tra poco.`;
                            return done;
                        }
                        setOnline(true);
                        const byId = {};
                        (data.results || []).forEach(r => {
                            byId[r.uuid] = r;
                            if (r.status === 'retry') later.add(r.uuid); else done[r.uuid] = r;
                        });
                        const q = readQueue()
                            .filter(r => !(byId[r.uuid] && (byId[r.uuid].status === 'saved' || byId[r.uuid].status === 'duplicate')))
                            .map(r => (byId[r.uuid] && byId[r.uuid].status === 'error' ? Object.assign(r, { error: byId[r.uuid].message || 'Errore' }) : r));
                        writeQueue(q);
                        if (!(data.results || []).length) break;
                    }
                } while (syncAgain);
                return done;
            } finally {
                if (run === syncRun) syncPromise = null;
            }
        })();
        return syncPromise;
    }

    // ── connection ────────────────────────────────────────────────────────
    async function ping(tokenOnly = false) {
        try {
            const resp = await request(cfg.urls.ping, {}, 10000);
            if (authFailed(resp)) { setOnline(true); return; }
            if (!resp.ok) { setOnline(false); return; }
            const data = await resp.json();
            if (data.user_id !== cfg.userId) { sessionExpired = true; emit(); return; }
            if (data.csrf) cfg.csrf = data.csrf;
            if (tokenOnly) return;
            sessionExpired = false;
            setOnline(true);
            if (readQueue().some(r => !r.error)) sync();
            if (data.data && (!dataInfo || dataInfo.version !== data.data)) refreshData();
        } catch (e) {
            setOnline(false);
        }
    }

    function status() {
        const q = cfg ? readQueue() : [];
        return {
            online,
            sessionExpired,
            pending: q.filter(r => !r.error).length,
            errors: q.filter(r => r.error).length,
            dataReady: OfflineLookup.ready(),
            dataLoading,
            dataInfo,
            lastSyncError,
        };
    }

    function init(options) {
        cfg = options;
        window.addEventListener('online', ping);
        window.addEventListener('offline', () => setOnline(false));
        document.addEventListener('visibilitychange', () => { if (!document.hidden) ping(); });
        setInterval(ping, PING_EVERY);
        setInterval(() => { if (online) refreshData(); }, DATA_CHECK_EVERY);
        ping();
        refreshData();
    }

    window.OfflineStore = {
        init,
        add,
        remove,
        retry,
        sync,
        ping,
        refreshData,
        queue: readQueue,
        status,
        isOnline: () => online,
        csrf: () => cfg.csrf,
        setOnline,
        request,
        onChange: fn => listeners.push(fn),
        // Read-only access for pages that only show the queue (history)
        peek: userId => { try { return JSON.parse(localStorage.getItem('inventario-queue-' + userId) || '[]'); } catch (e) { return []; } },
    };
})();

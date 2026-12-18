/*
 * Lot lookup without network: the same rules as app/Services/ArticleLookupService.php,
 * run on the copy of Esolver / OmniTrack data downloaded by the phone (see OfflineDataService).
 * Keep the two in step: any change to the lookup on the server must be made here too.
 *
 * OfflineLookup.load(bundle)  → builds the indexes
 * OfflineLookup.lookup(text)  → same result as POST /api/article-lookup
 * OfflineLookup.search(text)  → same result as GET /api/articles/search
 */
(function () {
    'use strict';

    // How SQL Server and Access compare text: case-insensitive, trailing spaces ignored
    const key = v => String(v ?? '').replace(/ +$/, '').toUpperCase();
    // Access numeric ids: "007891" finds 7891, text finds nothing
    const idKey = v => { const s = String(v ?? '').trim(); return /^-?\d+$/.test(s) ? String(parseInt(s, 10)) : null; };
    // PHP semantics
    const truthy = v => !(v === null || v === undefined || v === '' || v === '0' || v === 0 || v === false);
    const nn = (v, d) => (v === null || v === undefined ? d : v);       // $v ?? $d
    const elvis = (v, d) => (truthy(v) ? v : d);                         // $v ?: $d
    const phpTrim = s => String(s).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
    const pad = n => String(n).padStart(2, '0');
    // Carbon::createFromFormat: out-of-range days/months roll over like PHP
    const ymd = (y, m, d) => {
        const dt = new Date(Date.UTC(Number(y), Number(m) - 1, Number(d)));
        if (isNaN(dt)) return null;
        return String(dt.getUTCFullYear()).padStart(4, '0') + '-' + pad(dt.getUTCMonth() + 1) + '-' + pad(dt.getUTCDate());
    };

    let db = null;

    function load(bundle) {
        const L = new Map(), X = new Map(), A = new Map(), K = new Map();
        const Iid = new Map(), Icg = new Map(), Pid = new Map(), Pcg = new Map();

        for (const [lot, cod] of bundle.L || []) {
            const k = key(lot);
            let list = L.get(k);
            if (!list) L.set(k, list = []);
            // SELECT DISTINCT on SQL Server: case-insensitive, trailing spaces ignored
            if (!list.some(c => c === cod || (c !== null && cod !== null && key(c) === key(cod)))) list.push(cod);
        }
        for (const [cod, lot, date] of bundle.X || []) {
            const k = key(cod) + '\u0001' + key(lot);
            if (!X.has(k)) X.set(k, date);
        }
        for (const r of bundle.A || []) {
            const k = key(r[0]);
            if (!A.has(k)) A.set(k, r);
        }
        for (const r of bundle.I || []) {
            const ik = idKey(r[0]);
            if (ik !== null && !Iid.has(ik)) Iid.set(ik, r);
            if (r[2] !== null && !Icg.has(key(r[2]))) Icg.set(key(r[2]), r);
        }
        for (const r of bundle.P || []) {
            const ik = idKey(r[0]);
            if (ik !== null && !Pid.has(ik)) Pid.set(ik, r);
            if (r[2] !== null && !Pcg.has(key(r[2]))) Pcg.set(key(r[2]), r);
        }
        for (const r of bundle.K || []) {
            const k = key(r[0]);
            let list = K.get(k);
            if (!list) K.set(k, list = []);
            list.push(r);
        }
        db = { L, X, A, K, Iid, Icg, Pid, Pcg, I: bundle.I || [], P: bundle.P || [] };
    }

    // ── Entry point (ArticleLookupService::lookup) ──────────────────────────
    function lookup(scanned) {
        // Zebra readers may add ';' after the code: it is not part of it
        scanned = phpTrim(phpTrim(scanned).replace(/;+$/, ''));

        let accessExpiry = null;
        if (scanned.includes(';')) {
            const i = scanned.indexOf(';');
            const rawDate = scanned.slice(i + 1);
            scanned = scanned.slice(0, i);
            const m = phpTrim(rawDate).match(/^(\d{1,2})\/(\d{1,2})\/(\d{1,4})$/);
            accessExpiry = m ? ymd(m[3], m[2], m[1]) : null;
        }

        if (scanned.includes('#')) {
            const beforeHash = scanned.split('#')[0];
            const result = /[a-zA-Z]/.test(beforeHash) ? lookupQr(scanned) : lookupOmnitrackQr(scanned);
            return mergeAccessExpiry(result, accessExpiry);
        }

        const [id, type] = parseLot(scanned);

        let result = lookupEsolverByFullLot(scanned, id);
        if (result.found) return mergeAccessExpiry(result, accessExpiry);

        if (type !== 'invalid') {
            result = lookupAccessById(scanned, id, type);
            if (result.found) return mergeAccessExpiry(result, accessExpiry);
        }

        result = lookupByArticleCode(scanned);
        if (result.found) return mergeAccessExpiry(result, accessExpiry);

        return notFound(scanned);
    }

    function mergeAccessExpiry(result, accessExpiry) {
        if (accessExpiry !== null && !truthy(result.expiry_date)) {
            result.expiry_date = accessExpiry;
        }
        if (accessExpiry !== null && Array.isArray(result.candidates) && result.candidates.length) {
            result.candidates = result.candidates.map(c => mergeAccessExpiry(c, accessExpiry));
        }
        return result;
    }

    // ── Lot shared by several articles ─────────────────────────────────────
    function esolverLotResult(codArt, lot, fallbackExpiry = null) {
        const data = getEsolverArticleData(codArt);
        return {
            found: true, source: 'sqlsrv', article_code: codArt,
            description: data.description, um: data.um, lot, lot_match: true,
            expiry_date: nn(getEsolverLotExpiry(codArt, lot), fallbackExpiry),
        };
    }

    function multipleArticlesResult(codArts, lot, fallbackExpiry = null) {
        const candidates = codArts.map(c => esolverLotResult(String(c ?? ''), lot, fallbackExpiry)); // PHP (string) null = ''
        return Object.assign({}, candidates[0], { multiple: true, candidates });
    }

    // ── QR (Esolver) ───────────────────────────────────────────────────────
    function lookupQr(scanned) {
        const h = scanned.indexOf('#');
        const articlePart = scanned.slice(0, h);
        const lotPart = scanned.slice(h + 1);

        const codGestionale = articlePart.replace(/^[0-9]+/, '');
        let esolverLot = lotPart.length > 2 ? lotPart.slice(2) : lotPart;

        let qrEmbeddedExpiry = null;
        if (esolverLot.includes('#')) {
            const cleanLot = esolverLot.split('#')[0];
            const m = esolverLot.match(/#15(\d{6})/);
            if (m) qrEmbeddedExpiry = ymd('20' + m[1].slice(0, 2), m[1].slice(2, 4), m[1].slice(4, 6));
            esolverLot = cleanLot;
        }

        const [esolverCodArt, lotCodArts] = lookupEsolverLot(esolverLot, codGestionale);

        if (!truthy(esolverCodArt) && lotCodArts.length > 1) {
            return multipleArticlesResult(lotCodArts, esolverLot, qrEmbeddedExpiry);
        }

        const accessResult = lookupAccessByCodGestionale(codGestionale, scanned);
        const esolverData = getEsolverArticleData(nn(esolverCodArt, codGestionale));

        if (truthy(esolverCodArt)) {
            return {
                found: true,
                source: accessResult.found ? 'sqlsrv+access' : 'sqlsrv',
                article_code: esolverCodArt,
                description: elvis(esolverData.description, nn(accessResult.description, '')),
                um: elvis(esolverData.um, nn(accessResult.um, '')),
                lot: esolverLot,
                lot_match: true,
                expiry_date: nn(getEsolverLotExpiry(esolverCodArt, esolverLot), qrEmbeddedExpiry),
            };
        }

        if (accessResult.found) {
            const expiry = nn(truthy(esolverData.um) ? getEsolverLotExpiry(codGestionale, esolverLot) : null, qrEmbeddedExpiry);
            return Object.assign({}, accessResult, {
                lot: esolverLot,
                description: elvis(esolverData.description, accessResult.description),
                um: elvis(esolverData.um, accessResult.um),
                source: truthy(esolverData.um) ? 'sqlsrv+access' : 'access',
                expiry_date: expiry,
            });
        }

        if (truthy(esolverData.description) || truthy(esolverData.um)) {
            return {
                found: true, source: 'sqlsrv', article_code: codGestionale,
                description: esolverData.description, um: esolverData.um,
                lot: esolverLot, lot_match: false,
                expiry_date: nn(getEsolverLotExpiry(codGestionale, esolverLot), qrEmbeddedExpiry),
            };
        }

        return notFound(scanned);
    }

    // ── QR (OmniTrack) ─────────────────────────────────────────────────────
    function lookupOmnitrackQr(scanned) {
        const lot = scanned.split('#')[0];
        let expiryDate = null;
        const m = scanned.match(/#15(\d{6})/);
        if (m) expiryDate = ymd('20' + m[1].slice(0, 2), m[1].slice(2, 4), m[1].slice(4, 6));

        const [id, type] = parseLot(lot);

        let result = lookupEsolverByFullLot(lot, id);
        if (result.found) return mergeAccessExpiry(result, expiryDate);

        if (type !== 'invalid') {
            result = lookupAccessById(lot, id, type);
            if (result.found) {
                if (truthy(expiryDate)) result.expiry_date = expiryDate;
                return result;
            }
        }
        return notFound(lot);
    }

    // ── Barcode / manual ───────────────────────────────────────────────────
    function lookupEsolverByFullLot(fullLot, id) {
        const codArts = (db.L.get(key(fullLot)) || []).filter(truthy);
        if (codArts.length > 1) return multipleArticlesResult(codArts, fullLot);
        if (codArts.length === 1) return esolverLotResult(codArts[0], fullLot);
        return { found: false };
    }

    function lookupAccessById(fullLot, id, type) {
        const ik = idKey(id);
        if (type === 'ingrediente') {
            const row = ik !== null ? db.Iid.get(ik) : null;
            if (row) {
                return withEsolverLot({
                    found: true, source: 'access',
                    article_code: nn(row[2], id),
                    description: nn(row[1], ''),
                    um: row[3], lot: fullLot, lot_match: false,
                });
            }
        } else if (type === 'prodotto') {
            const row = ik !== null ? db.Pid.get(ik) : null;
            if (row) {
                return withEsolverLot({
                    found: true, source: 'access',
                    article_code: elvis(row[2], nn(row[3], id)),
                    description: nn(row[1], ''),
                    um: row[4], lot: fullLot, lot_match: false,
                });
            }
        }
        return { found: false };
    }

    // OMNI lot → Esolver lot(s), Esolver article and its UM (T_linkfattlotti)
    function withEsolverLot(result) {
        result.esolver_lot = null;
        result.esolver_article_code = null;
        let firstCodArt = null;
        const lots = new Map();     // key(Esolver lot) → [lot, CodArtEsolver]
        for (const [, lot, codArt] of db.K.get(key(result.lot)) || []) {
            if (firstCodArt === null && codArt !== '') firstCodArt = codArt;
            if (lot === '') continue;
            const k = lot.toUpperCase();
            if (!lots.has(k)) lots.set(k, [lot, codArt]);
            else if (lots.get(k)[1] === '' && codArt !== '') lots.get(k)[1] = codArt;
        }
        result.esolver_article_code = firstCodArt;
        const choices = [];
        for (const [lot, cod] of lots.values()) {
            const codArt = cod !== '' ? cod : firstCodArt;
            choices.push({
                esolver_lot: lot,
                esolver_article_code: codArt,
                um: elvis(esolverUmForLot(codArt, lot), result.um),
            });
        }
        if (choices.length) Object.assign(result, choices[0], { lot_match: true });
        if (choices.length > 1) result.esolver_lot_choices = choices;
        return result;
    }

    function esolverUmForLot(codArt, lot) {
        if (codArt !== null && codArt !== '') {
            const um = getEsolverArticleData(codArt).um;
            if (um !== '') return um;
        }
        const codArts = (db.L.get(key(lot)) || []).filter(truthy);
        if (codArts.length === 1) return getEsolverArticleData(String(codArts[0])).um;
        return '';
    }

    function lookupAccessByCodGestionale(codGestionale, fullLot) {
        let row = db.Icg.get(key(codGestionale));
        if (row) {
            return {
                found: true, source: 'access', article_code: row[2],
                description: nn(row[1], ''), um: row[3], lot: fullLot, lot_match: true,
            };
        }
        row = db.Pcg.get(key(codGestionale));
        if (row) {
            return {
                found: true, source: 'access', article_code: elvis(row[2], row[3]),
                description: nn(row[1], ''), um: row[4], lot: fullLot, lot_match: true,
            };
        }
        return { found: false };
    }

    /** [matched CodArt (null if none or ambiguous), every CodArt holding the lot] */
    function lookupEsolverLot(esolverLot, codGestionale = '') {
        const all = db.L.get(key(esolverLot)) || [];

        if (codGestionale !== '') {
            const exact = all.find(c => c !== null && key(c) === key(codGestionale));
            if (exact !== undefined) return [exact, [exact]];
        }
        if (!all.length) return [null, []];

        if (codGestionale !== '') {
            // PHP str_starts_with(null) behaves as ''
            const preferred = all.find(c => (c ?? '').startsWith(codGestionale) || codGestionale.startsWith(c ?? ''));
            if (truthy(preferred)) return [preferred, all.slice()];
        }
        if (all.length === 1) return [all[0], all.slice()];
        return [null, all.slice()];
    }

    function getEsolverLotExpiry(codArt, lot) {
        if (codArt === '' || lot === '') return null;
        return nn(db.X.get(key(codArt) + '\u0001' + key(lot)), null);
    }

    function getEsolverArticleData(codArt) {
        const row = db.A.get(key(codArt));
        return row ? { description: row[1], um: row[2] } : { description: '', um: '' };
    }

    function lookupByArticleCode(code) {
        const row = db.A.get(key(code));
        if (row) {
            return {
                found: true, source: 'sqlsrv', article_code: row[0],
                description: row[1], um: row[2], lot: '', lot_match: false,
            };
        }
        const accessResult = lookupAccessByCodGestionale(code, '');
        if (accessResult.found) return Object.assign(accessResult, { lot: '', lot_match: false });
        return { found: false };
    }

    // ── Article search (not-found panel) ───────────────────────────────────
    function search(query) {
        if (String(query).length < 2 || !db) return [];
        const q = String(query).toUpperCase();
        const like = v => v !== null && v !== undefined && String(v).toUpperCase().includes(q);
        // Access ORDER BY on text: nulls first, case-insensitive
        const byText = i => (a, b) => {
            const x = a[i] === null ? null : String(a[i]).toUpperCase(), y = b[i] === null ? null : String(b[i]).toUpperCase();
            if (x === y) return 0;
            if (x === null) return -1;
            if (y === null) return 1;
            return x < y ? -1 : 1;
        };
        const results = [];
        for (const r of db.I.filter(r => like(r[2]) || like(r[1])).sort(byText(2))) {
            results.push({ code: elvis(r[2], String(r[0])), description: nn(r[1], ''), um_label: r[3], type: 'ingrediente' });
        }
        for (const r of db.P.filter(r => like(r[2]) || like(r[3]) || like(r[1])).sort(byText(3))) {
            results.push({ code: elvis(r[2], elvis(r[3], String(r[0]))), description: nn(r[1], ''), um_label: r[4], type: 'prodotto' });
        }
        return results.slice(0, 40);
    }

    function parseLot(lot) {
        for (const [sep, type] of [['.', 'ingrediente'], ['-', 'prodotto']]) {
            if (lot.includes(sep)) {
                const i = lot.indexOf(sep);
                const a = lot.slice(0, i), b = lot.slice(i + 1);
                return a !== '' && b !== '' ? [a, type] : [lot, 'invalid'];
            }
        }
        return [lot, 'invalid'];
    }

    function notFound(lot) {
        return { found: false, source: 'not_found', article_code: '', description: '', um: '', lot, lot_match: false };
    }

    window.OfflineLookup = {
        load,
        ready: () => db !== null,
        lookup: text => lookup(String(text)),
        search,
    };
})();

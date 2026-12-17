/*
 * Reads a QR code from a phone photo (used when the live camera is not allowed, e.g. on plain http).
 * Phone photos are large and the QR is often a small part of them, so the photo is tried at several
 * sizes and in overlapping tiles with jsQR, then with html5-qrcode as a last resort.
 * decodeQrPhoto(file, fallbackElementId) → Promise<string> (rejects when no QR is found)
 */
(function () {
    async function loadImage(file) {
        if (window.createImageBitmap) {
            try { return await createImageBitmap(file, { imageOrientation: 'from-image' }); } catch (e) {}
            try { return await createImageBitmap(file); } catch (e) {}
        }
        return await new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => { URL.revokeObjectURL(url); resolve(img); };
            img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('immagine non leggibile')); };
            img.src = url;
        });
    }

    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d', { willReadFrequently: true });

    // Thin the dark modules by `passes` pixels (3x3 max filter on the brightness).
    // Labels printed with ink bleed have fat black modules that jsQR cannot read as they are.
    function thinDark(rgba, w, h, passes) {
        let a = new Uint8ClampedArray(w * h), b = new Uint8ClampedArray(w * h);
        for (let i = 0, j = 0; i < a.length; i++, j += 4) a[i] = (rgba[j] * 77 + rgba[j + 1] * 150 + rgba[j + 2] * 29) >> 8;
        for (let p = 0; p < passes; p++) {
            for (let y = 0; y < h; y++) {          // horizontal
                const r = y * w;
                for (let x = 0; x < w; x++) {
                    let m = a[r + x];
                    if (x > 0 && a[r + x - 1] > m) m = a[r + x - 1];
                    if (x < w - 1 && a[r + x + 1] > m) m = a[r + x + 1];
                    b[r + x] = m;
                }
            }
            for (let y = 0; y < h; y++) {          // vertical
                const r = y * w;
                for (let x = 0; x < w; x++) {
                    let m = b[r + x];
                    if (y > 0 && b[r - w + x] > m) m = b[r - w + x];
                    if (y < h - 1 && b[r + w + x] > m) m = b[r + w + x];
                    a[r + x] = m;
                }
            }
        }
        const out = new Uint8ClampedArray(w * h * 4);
        for (let i = 0, j = 0; i < a.length; i++, j += 4) { out[j] = out[j + 1] = out[j + 2] = a[i]; out[j + 3] = 255; }
        return out;
    }

    // Decode the region (sx, sy, sw, sh) of the image scaled so its longest side is maxSide,
    // optionally thinning the dark modules by `thin` pixels first
    function tryRegion(img, sx, sy, sw, sh, maxSide, thin) {
        const scale = Math.min(1, maxSide / Math.max(sw, sh));
        const w = Math.max(1, Math.round(sw * scale)), h = Math.max(1, Math.round(sh * scale));
        canvas.width = w; canvas.height = h;
        ctx.drawImage(img, sx, sy, sw, sh, 0, 0, w, h);
        let data = ctx.getImageData(0, 0, w, h).data;
        if (thin) data = thinDark(data, w, h, thin);
        const code = jsQR(data, w, h, { inversionAttempts: thin ? 'dontInvert' : 'attemptBoth' });
        return code && code.data ? code.data : null;
    }

    const pause = () => new Promise(r => setTimeout(r, 0)); // keep the page responsive

    window.decodeQrPhoto = async function (file, fallbackElementId) {
        const img = await loadImage(file);
        const W = img.width, H = img.height;

        const attempts = [
            // 1. Whole photo, as it is
            [1200, 0], [800, 0],
            // 2. Labels with ink bleed (fat black modules): thin them first
            [1000, 1], [1000, 2], [1000, 3], [700, 1], [700, 2], [1000, 4], [1400, 2], [1400, 4], [700, 3],
            // 3. Large photos where the QR is a small part
            [1800, 0], [2400, 0],
        ];
        for (const [side, thin] of attempts) {
            const r = tryRegion(img, 0, 0, W, H, side, thin);
            if (r) return r;
            await pause();
        }
        // 4. Centre, then overlapping tiles (half the photo each), for a small QR
        const regions = [[W * 0.2, H * 0.2, W * 0.6, H * 0.6]];
        for (const fy of [0, 0.25, 0.5]) for (const fx of [0, 0.25, 0.5]) regions.push([W * fx, H * fy, W * 0.5, H * 0.5]);
        for (const [sx, sy, sw, sh] of regions) {
            for (const [side, thin] of [[1200, 0], [1800, 0], [1000, 2]]) {
                const r = tryRegion(img, sx, sy, sw, sh, side, thin);
                if (r) return r;
                await pause();
            }
        }
        // 5. html5-qrcode (ZXing) on the original file
        if (window.Html5Qrcode && fallbackElementId) {
            const scanner = new Html5Qrcode(fallbackElementId);
            try { return await scanner.scanFile(file, false); }
            finally { try { scanner.clear(); } catch (e) {} }
        }
        throw new Error('QR non trovato');
    };
})();

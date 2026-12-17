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

    // Decode the region (sx, sy, sw, sh) of the image scaled so its longest side is maxSide
    function tryRegion(img, sx, sy, sw, sh, maxSide) {
        const scale = Math.min(1, maxSide / Math.max(sw, sh));
        const w = Math.max(1, Math.round(sw * scale)), h = Math.max(1, Math.round(sh * scale));
        canvas.width = w; canvas.height = h;
        ctx.drawImage(img, sx, sy, sw, sh, 0, 0, w, h);
        const data = ctx.getImageData(0, 0, w, h);
        const code = jsQR(data.data, w, h, { inversionAttempts: 'attemptBoth' });
        return code && code.data ? code.data : null;
    }

    const pause = () => new Promise(r => setTimeout(r, 0)); // keep the page responsive

    window.decodeQrPhoto = async function (file, fallbackElementId) {
        const img = await loadImage(file);
        const W = img.width, H = img.height;

        // 1. Whole photo at a few sizes
        for (const side of [1200, 1800, 2400, 800]) {
            const r = tryRegion(img, 0, 0, W, H, side);
            if (r) return r;
            await pause();
        }
        // 2. Centre, then overlapping tiles (half the photo each), for a small QR
        const regions = [[W * 0.2, H * 0.2, W * 0.6, H * 0.6]];
        for (const fy of [0, 0.25, 0.5]) for (const fx of [0, 0.25, 0.5]) regions.push([W * fx, H * fy, W * 0.5, H * 0.5]);
        for (const [sx, sy, sw, sh] of regions) {
            for (const side of [1200, 1800]) {
                const r = tryRegion(img, sx, sy, sw, sh, side);
                if (r) return r;
                await pause();
            }
        }
        // 3. html5-qrcode (ZXing) on the original file
        if (window.Html5Qrcode && fallbackElementId) {
            const scanner = new Html5Qrcode(fallbackElementId);
            try { return await scanner.scanFile(file, false); }
            finally { try { scanner.clear(); } catch (e) {} }
        }
        throw new Error('QR non trovato');
    };
})();

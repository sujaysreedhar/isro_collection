// Stream nearby cards first. Reserve larger textures for the closest works.
export function createArtworkStream(records, load, apply, concurrency = 4) {
    const entries = records.map(record => ({
        record, distance: Infinity, current: null, pending: false, failed: new Set()
    }));
    let nearby = [], active = 0, disposed = false;

    function target(entry, index) {
        const { card, display, thumb } = entry.record.item;
        const close = index < 3 && entry.distance <= 5 * 5;
        // Keep a loaded detail texture until the visitor moves out of close range.
        const keepDetail = index < 3 && entry.current === display && entry.distance <= 6 * 6;
        const urls = close || keepDetail ? [display, card, thumb] : [card, thumb, display];
        return urls.find(url => url && !entry.failed.has(url));
    }

    function pump() {
        if (disposed) return;
        for (let i = 0; i < nearby.length && active < concurrency; i++) {
            const entry = nearby[i];
            if (entry.pending) continue;
            const url = target(entry, i);
            if (!url || entry.current === url) continue;
            active++;
            entry.pending = true;
            load(url, texture => {
                active--;
                entry.pending = false;
                if (disposed || entry.distance > 24 * 24) {
                    texture?.dispose();
                } else if (texture) {
                    entry.current = url;
                    apply(entry.record, texture);
                } else {
                    // Avoid a request on every frame for a missing image.
                    entry.failed.add(url);
                }
                pump();
            });
        }
    }

    return {
        update(x, z) {
            if (disposed) return;
            nearby = [];
            let nearest = null;
            for (const entry of entries) {
                const dx = entry.record.x - x, dz = entry.record.z - z;
                entry.distance = dx * dx + dz * dz;
                if (!nearest || entry.distance < nearest.distance) nearest = entry;
                if (entry.distance < 15 * 15) {
                    nearby.push(entry);
                } else if (entry.distance > 24 * 24) {
                    if (entry.current) apply(entry.record, null);
                    entry.current = null;
                    entry.failed.clear();
                }
            }
            nearby.sort((a, b) => a.distance - b.distance);
            pump();
            return nearest?.record;
        },
        dispose() {
            disposed = true;
            nearby = [];
        }
    };
}

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const file = new URL('../modules/virtual_museum/assets/streaming.js', import.meta.url);
const { createArtworkStream } = await import('data:text/javascript;base64,' + readFileSync(file).toString('base64'));
const records = Array.from({ length: 100 }, (_, x) => ({
    x, z: 0, item: { display: 'large-' + x, card: 'card-' + x, thumb: 'thumb-' + x }
})).reverse();
const pending = [], requests = [], applied = new Map();
const stream = createArtworkStream(records, (url, done) => {
    pending.push({ url, done });
    requests.push(url);
    assert.ok(pending.length <= 4, 'Too many concurrent downloads');
}, (record, texture) => applied.set(record.x, texture));
const flush = () => {
    while (pending.length) {
        assert.ok(requests.length < 100, 'Runaway texture retry');
        const {url, done} = pending.shift();
        done(url.endsWith('-6') ? null : { url });
    }
};
assert.equal(stream.update(0, 0).x, 0);
assert.deepEqual(requests, ['large-0', 'large-1', 'large-2', 'card-3']);
flush();
assert.equal(applied.get(14).url, 'card-14');
assert.equal(applied.has(15), false);
assert.deepEqual(requests.filter(url => url.endsWith('-6')), ['card-6','thumb-6','large-6']);
const first = requests.length;
stream.update(0, 0);
assert.equal(requests.length, first, 'Unchanged position must not start more requests');
stream.update(8, 0);
flush();
assert.equal(applied.get(8).url, 'large-8');
assert.equal(applied.get(0).url, 'card-0');
stream.update(40, 0);
assert.equal(applied.get(8), null, 'Distant texture should be released');
const stale = pending.shift();
stream.update(80, 0);
let disposed = 0;
stale.done({dispose: () => disposed++});
assert.equal(disposed, 1, 'Stale download must be released');
stream.dispose();
const inFlight = pending.length;
for (const {done} of pending) done({dispose: () => disposed++});
assert.equal(disposed, 1 + inFlight, 'Late textures must be disposed after navigation');
console.log('PASS: bounded nearest-first loading, upgrades, fallback, unloading and disposal');

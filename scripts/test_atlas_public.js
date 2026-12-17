const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const source = path.join(__dirname, '../assets/js/atlas_public.js');
assert.ok(fs.existsSync(source), 'Shared public Atlas behavior must exist');
const atlas = require(source);
assert.deepEqual(atlas.coordinates({latitude: '0', longitude: '20'}), [0, 20]);
assert.deepEqual(atlas.coordinates({latitude: '-12.5', longitude: '0'}), [-12.5, 0]);
for (const pair of [[null, 20], ['', 20], ['abc', 20], [91, 20], [20, 181], [0, 0], ['12oops', 77]]) {
    assert.equal(atlas.coordinates({latitude: pair[0], longitude: pair[1]}), null);
}
const locations = [
    {id: 1, post_office: 'Bangalore GPO', state: 'Karnataka', district: 'Bengaluru', pin_code: 560001, is_acquired: '1', linked_item_title: 'Space stamp'},
    {id: 2, post_office: 'Thrissur', state: 'Kerala', pin_code: '680001', is_acquired: 0},
    {id: 3, post_office: 'Mysore', state: 'Karnataka', pin_code: '570001', is_acquired: 0}
];
const filter = (query = '', status = 'all', state = '') => locations.filter(l => atlas.matches(l, {query, status, state})).map(l => l.id);
assert.deepEqual(filter('  SPACE  560001 ', 'collected', 'Karnataka'), [1]);
assert.deepEqual(filter('', 'seeking', 'Karnataka'), [3]);
assert.deepEqual(filter('Thrissur', 'collected'), []);
assert.deepEqual(filter('not found'), []);
assert.deepEqual(filter(), [1, 2, 3]);
assert.equal(atlas.safeImageUrl('javascript:alert(1)', 'https://example.com'), null);
assert.equal(atlas.safeImageUrl('data:image/svg+xml,bad', 'https://example.com'), null);
assert.equal(atlas.safeImageUrl('/uploads/thumbnails/test.webp', 'https://example.com'), 'https://example.com/uploads/thumbnails/test.webp');
// Progress counts every location, mapped or not, and groups by the same state value the filter uses.
const counts = atlas.progress([
    {state: 'Karnataka', latitude: 12, longitude: 77, is_acquired: '1'}, {state: 'Karnataka', latitude: null, longitude: null, is_acquired: 0},
    {state: 'Goa', latitude: 15, longitude: 74, is_acquired: 1}, {state: null, latitude: 10, longitude: 76, is_acquired: 0},
    {state: 'Kerala', latitude: 10, longitude: 76, is_acquired: 0}, {state: 'Kerala', latitude: 10, longitude: 76, is_acquired: 0}
]);
assert.deepEqual([counts.total, counts.collected, counts.unmapped], [6, 2, 1]);
assert.deepEqual(counts.states.find(s => s.name === 'Karnataka'), {name: 'Karnataka', total: 2, collected: 1, unmapped: 1});
const order = by => atlas.sortStates(counts.states, by).map(s => s.name);
assert.deepEqual(order('complete'), ['Goa', 'Karnataka', 'Kerala', '']);
assert.deepEqual(order('remaining'), ['Kerala', 'Karnataka', '', 'Goa']);
assert.deepEqual(order('name'), ['Goa', 'Karnataka', 'Kerala', '']);
assert.deepEqual([[0, 0], [0, 5], [1, 500], [499, 500], [1, 4], [5, 5]].map(([collected, total]) => atlas.percentLabel({collected, total})), ['0%', '0%', '<1%', '99%', '25%', '100%']);
assert.deepEqual(atlas.progress([]), {total: 0, collected: 0, unmapped: 0, states: []});
// One state spelled several ways is one row, labelled with its commonest readable spelling.
const mixed = ['KERALA', 'KERALA', ' Kerala', 'Jammu & Kashmir', 'JAMMU AND  KASHMIR', 'Jammu And Kashmir', 'Jammu And Kashmir', 'GOA']
    .map((state, i) => ({state, latitude: 10, longitude: 76, is_acquired: i === 0 ? 1 : 0}));
assert.deepEqual(atlas.progress(mixed).states.map(s => [s.name, s.collected, s.total]), [['Kerala', 1, 3], ['Jammu And Kashmir', 0, 4], ['GOA', 0, 1]]);
assert.equal(mixed.filter(l => atlas.matches(l, {status: 'all', state: 'Kerala'})).length, 3);
assert.equal(mixed.filter(l => atlas.matches(l, {status: 'all', state: 'Jammu And Kashmir'})).length, 4);
console.log('PASS Atlas progress totals, state grouping, sorting, honest rounding');
console.log('PASS Atlas coordinate validation, combined search/filters, reset defaults, image URLs');

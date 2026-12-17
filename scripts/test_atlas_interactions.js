// Run the real controller with small DOM/Leaflet adapters; no network or database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
class Element {
    constructor(tag = 'div') { this.tag = tag; this.children = []; this.events = {}; this.attrs = {}; this.value = ''; this.hidden = false; this.textContent = ''; this.style = {}; }
    get firstElementChild() { return this.children[0]; }
    addEventListener(name, callback) { this.events[name] = callback; }
    fire(name, extra = {}) { this.events[name]?.({target: this, preventDefault() {}, ...extra}); }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren(...items) { this.children = items; }
    setAttribute(key, value) { this.attrs[key] = value; }
    removeAttribute(key) { delete this.attrs[key]; }
    querySelectorAll() { return this.children.filter(child => child.attrs.role === 'option'); }
    scrollIntoView() {}
    contains(target) { return target === this || this.children.includes(target); }
    focus() { this.fire('focus'); }
    remove() { this.removed = true; }
}
function setup(clustered = true, data = null, leaflet = true) {
    const ids = ['atlas-data','atlas-notice','atlas-summary','atlas-search-input','atlas-search-clear','atlas-search-dropdown','atlas-state','atlas-status','atlas-show-all','btn-locate','atlas-search-wrapper',
        'atlas-progress','atlas-progress-count','atlas-progress-percent','atlas-progress-detail','atlas-progress-bar','atlas-states','atlas-states-sort','atlas-states-list'];
    const nodes = Object.fromEntries(ids.map(id => [id, new Element()]));
    nodes['atlas-status'].value = 'all';
    nodes['atlas-progress'].hidden = nodes['atlas-states'].hidden = true;
    nodes['atlas-states-sort'].value = 'complete';
    nodes['atlas-progress-bar'].appendChild(new Element('span'));
    nodes['atlas-data'].textContent = JSON.stringify({siteUrl: 'https://example.com', locations: data || [
        {id:1, post_office:'Bangalore GPO', state:'Karnataka', latitude:12.98, longitude:77.59, is_acquired:1, linked_item_id:12, linked_item_title:'Public stamp', preview_url:'/uploads/thumbnails/stamp.webp'},
        {id:2, post_office:'Bangalore museum', state:'Karnataka', latitude:12.98, longitude:77.59, is_acquired:0},
        {id:3, post_office:'Thrissur', state:'Kerala', latitude:10.52, longitude:76.21, is_acquired:1},
        {id:4, post_office:'Unmapped', latitude:null, longitude:null, is_acquired:0}
    ]});
    const group = {layers:[], addTo(){return this;}, clearLayers(){this.layers=[];}, addLayers(items){this.layers.push(...items);}, addLayer(item){this.layers.push(item);}, zoomToShowLayer(marker, cb){this.revealed=marker; cb();}};
    const map = {fits:0, setView(point){this.point=point;return this;}, fitBounds(bounds){this.bounds=bounds;this.fits++;}, closePopup(){}, removeLayer(){}, getZoom(){return 5;},getContainer:()=>({getBoundingClientRect:()=>({top:100}),scrollIntoView(){}})};
    let tileUrl, geolocationError, geolocationSuccess;
    const watchesCleared = [];
    const L = {
        map:()=>map, tileLayer:(url)=>{tileUrl=url;return {addTo(){return this;},on(){}};},
        control:{scale:()=>({addTo(){}})}, featureGroup:()=>group, divIcon:options=>options,
        latLngBounds:points=>({points,pad(){return this;}}),
        marker:(point, options)=>({point,options,bindPopup(factory){this.popup=factory;return this;},bindTooltip(){return this;},openPopup(){this.opened=true;}})
    };
    if (clustered) L.markerClusterGroup = () => group;
    const window = {L:leaflet ? L : undefined,innerHeight:800,AtlasText:require('../assets/js/atlas_text.js'),isSecureContext:true,addEventListener(){}};
    const document = {readyState:'complete',getElementById:id=>nodes[id],createElement:tag=>new Element(tag),addEventListener(){}};
    const timers = new Map(); let timerId=0;
    const context = {window,document,URL,setTimeout:fn=>{timers.set(++timerId,fn);return timerId;},clearTimeout:id=>timers.delete(id),navigator:{geolocation:{watchPosition(success,error){geolocationSuccess=success;geolocationError=error;return 7;},clearWatch:id=>watchesCleared.push(id)}}};
    vm.runInNewContext(fs.readFileSync(require.resolve('../assets/js/atlas_public.js'),'utf8'),context);
    return {nodes,group,map,tileUrl,watchesCleared,denyLocation:()=>geolocationError({code:1}),lateLocation:()=>geolocationSuccess({coords:{latitude:1,longitude:2,accuracy:10}}),flush:()=>{for(const fn of timers.values())fn();timers.clear();}};
}
const app = setup();
const n = app.nodes;
assert.equal(app.tileUrl,'https://tile.openstreetmap.org/{z}/{x}/{y}.png');
assert.equal(app.group.layers.length,3);
assert.match(n['atlas-summary'].textContent,/3 of 3 locations.*2 collected.*1 seeking.*1 without/);
// Search selection must respect combined filters, including markers at identical coordinates.
n['atlas-status'].value='seeking'; n['atlas-status'].fire('change');
n['atlas-search-input'].value='Bangalore'; n['atlas-search-input'].fire('input'); app.flush();
assert.equal(app.group.layers.length,1);
assert.equal(n['atlas-search-dropdown'].querySelectorAll().length,1);
n['atlas-search-input'].fire('keydown',{key:'ArrowDown'});
n['atlas-search-input'].fire('keydown',{key:'Enter'});
assert.equal(app.group.revealed.options.title,'Bangalore museum — Seeking');
assert.equal(app.group.revealed.opened,true);
// Rapid new input must not activate an old suggestion on Enter.
n['atlas-search-input'].value='No match'; n['atlas-search-input'].fire('input');
n['atlas-search-input'].fire('keydown',{key:'Enter'});
assert.equal(app.group.layers.length,0);
assert.match(n['atlas-summary'].textContent,/No locations match/);
n['atlas-state'].value='Kerala'; n['atlas-state'].fire('change');
n['atlas-show-all'].fire('click');
assert.equal(n['atlas-search-input'].value,''); assert.equal(n['atlas-status'].value,'all'); assert.equal(n['atlas-state'].value,'');
assert.equal(app.group.layers.length,3);
// Preview is constructed as text/DOM and links to the visible item.
const popup=app.group.layers[0].popup();
const link=popup.children.find(child=>child.tag==='a');
assert.equal(link.href,'https://example.com/item/12');
assert.equal(link.children[0].src,'https://example.com/uploads/thumbnails/stamp.webp');
// A permission denial resets the button/watch and ignores late callbacks.
n['btn-locate'].fire('click'); app.denyLocation(); app.lateLocation();
assert.equal(n['btn-locate'].textContent,'Locate me'); assert.equal(n['btn-locate'].attrs['aria-pressed'],'false');
assert.deepEqual(app.watchesCleared,[7]); assert.match(n['atlas-notice'].textContent,/denied/);
const fallback=setup(false); assert.equal(fallback.group.layers.length,3); assert.match(fallback.nodes['atlas-notice'].textContent,/grouping is unavailable/);
// Progress: totals include the unmapped location; state rows drive and mirror the state filter.
const p=setup(); const pn=p.nodes;
assert.equal(pn['atlas-progress'].hidden,false);
assert.equal(pn['atlas-progress-count'].textContent,'2 of 4 collected'); assert.equal(pn['atlas-progress-percent'].textContent,'50%');
assert.match(pn['atlas-progress-detail'].textContent,/2 still to find · 1 state complete · 1 location counted here is not on the map/);
assert.equal(pn['atlas-progress-bar'].attrs['aria-valuenow'],2); assert.equal(pn['atlas-progress-bar'].firstElementChild.style.width,'50%');
const rows=()=>pn['atlas-states-list'].children.map(item=>item.children[0]);
assert.deepEqual(rows().map(row=>row.children[0].textContent),['Kerala','Karnataka','State not recorded']);
assert.deepEqual(rows().map(row=>row.tag),['button','button','div']);
rows()[0].fire('click');
assert.equal(pn['atlas-state'].value,'Kerala'); assert.equal(p.group.layers.length,1); assert.equal(rows()[0].attrs['aria-pressed'],'true');
rows()[0].fire('click');
assert.equal(pn['atlas-state'].value,''); assert.equal(p.group.layers.length,3); assert.equal(rows()[0].attrs['aria-pressed'],'false');
pn['atlas-state'].value='Karnataka'; pn['atlas-state'].fire('change');
assert.equal(rows()[1].attrs['aria-pressed'],'true');
pn['atlas-states-sort'].value='name'; pn['atlas-states-sort'].fire('change');
assert.equal(rows()[0].children[0].textContent,'Karnataka'); assert.equal(rows()[0].attrs['aria-pressed'],'true');
// The readable spelling exists only on an unmapped record; the row must still drive the filter.
const spelled=setup(true,[{id:1,state:'Kerala',latitude:null,longitude:null,is_acquired:0},{id:2,state:'KERALA',latitude:10,longitude:76,is_acquired:1}]);
assert.deepEqual(spelled.nodes['atlas-state'].children.map(option=>option.value),['Kerala']);
spelled.nodes['atlas-states-list'].children[0].children[0].fire('click');
assert.equal(spelled.nodes['atlas-state'].value,'Kerala'); assert.equal(spelled.group.layers.length,1);
// Without Leaflet the progress still shows, with nothing to click.
const offline=setup(true,null,false);
assert.equal(offline.nodes['atlas-summary'].textContent,'Map unavailable'); assert.equal(offline.nodes['atlas-progress'].hidden,false);
assert.ok(offline.nodes['atlas-states-list'].children.every(item=>item.children[0].tag==='div'));
console.log('PASS Atlas progress panel: totals, state filter toggle and sync, sorting, map unavailable');
const empty=setup(true,[]); assert.equal(empty.nodes['atlas-progress'].hidden,true); assert.match(empty.nodes['atlas-summary'].textContent,/No mapped locations/); empty.nodes['atlas-show-all'].fire('click');
console.log('PASS Atlas controller: OSM, clustering selection, combined filters, rapid search, reset, previews, denied geolocation, fallback, empty data');

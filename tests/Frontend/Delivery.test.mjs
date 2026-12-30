import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const source = (await readFile(new URL('../../resources/js/delivery.js', import.meta.url), 'utf8'))
    .replace(/^import .*;\s*$/gm, '').replace('export function initDelivery', 'function initDelivery');
const tick = () => new Promise((resolve) => setImmediate(resolve));
const ok = (data) => ({ok:true, json:async()=>data});
const result = (coverage='paid', expires=Math.floor(Date.now()/1000)+600, routeDistance=650, amount='10.00') => ({coverage,distance_m:100,route_distance_m:coverage==='free'?null:routeDistance,amount:coverage==='paid'?amount:'0.00',token:coverage==='consult'?null:'signed',expires_at:expires});

function setup(override=null) {
    const events={}, calls=[], tasks=new Map(), notices=[]; let clock=0, next=0, marker, geo, circles=0;
    const el=(extra={})=>({value:'',textContent:'',hidden:false,children:[],addEventListener(n,f){this[n]=f;},append(c){this.children.push(c);},replaceChildren(){this.children=[];},...extra});
    const address=el(), addressStatus=el(), status=el(), warning=el({hidden:true}), locate=el(), suggestions=el(), mapElement=el(), reference=el({value:'Porton'}), choice=el();
    const panel=el({dataset:{latitude:'-17.3769946',longitude:'-66.1771762',tileUrl:'/tiles',searchUrl:'/search',reverseUrl:'/reverse',coverageUrl:'/coverage'},querySelector(s){return ({'[data-delivery-address]':address,'[data-delivery-address-status]':addressStatus,'[data-delivery-status]':status,'[data-delivery-geolocate]':locate,'[data-delivery-suggestions]':suggestions,'[data-delivery-map]':mapElement,'[data-delivery-cost-warning]':warning})[s];}});
    const form={dataset:{},selected:'delivery',querySelector:()=>({value:form.selected}),querySelectorAll:()=>[choice],elements:{namedItem:()=>reference},dispatchEvent(e){notices.push(e);}};
    const map={setView(){return this;},on(n,f){events[n]=f;},invalidateSize(){}};
    const layer=()=>({addTo(){return this;},bindPopup(){return this;}});
    const L={map:()=>map,tileLayer:layer,circle:()=>{circles++;return layer();},circleMarker:layer,divIcon:()=>({}),marker(point){marker={point,setLatLng(p){this.point=p;},addTo(){return this;},on(n,f){events[n]=f;},getLatLng(){return {lat:this.point[0],lng:this.point[1]};}};return marker;}};
    const context={L,form,document:{querySelector(s){return s==='[data-delivery-fields]'?panel:{content:'csrf'};},createElement:()=>el()},navigator:{geolocation:{getCurrentPosition(ok,fail){geo={ok,fail};}}},AbortController,Event:class{constructor(type){this.type=type;}},CustomEvent:class{constructor(type,init){this.type=type;this.detail=init.detail;}},
      setTimeout(fn,ms){const id=++next;tasks.set(id,{at:clock+ms,fn});return id;},clearTimeout(id){tasks.delete(id);},
      fetch:async(url,options)=>{calls.push({url,body:JSON.parse(options.body)});if(override)return override(url,options);if(url==='/reverse')return ok({address:'Calle aproximada'});if(url==='/search')return ok({results:[{label:'Calle',latitude:1,longitude:2}]});return ok(result());}};
    const api=runInNewContext(`${source}\ninitDelivery(form);`,context);
    const advance=async(ms)=>{const end=clock+ms;for(;;){const due=[...tasks.entries()].filter(([,t])=>t.at<=end).sort((a,b)=>a[1].at-b[1].at)[0];if(!due)break;tasks.delete(due[0]);clock=due[1].at;due[1].fn();await tick();}clock=end;await tick();};
    return {api,form,address,addressStatus,status,warning,reference,suggestions,events,calls,notices,advance,marker:()=>marker,locate,geo:()=>geo,circles:()=>circles};
}

test('map draws no free-zone circle, reverse geocodes and quotes paid route after 600 ms',async()=>{
 const ui=setup();assert.equal(ui.circles(),0);ui.events.click({latlng:{lat:1,lng:2}});await tick();
 assert.equal(ui.address.value,'Calle aproximada');assert.equal(ui.status.textContent,'Calculando envío...');assert.equal(ui.api.payload(),null);
 await ui.advance(599);assert.equal(ui.calls.filter(x=>x.url==='/coverage').length,0);
 await ui.advance(1);assert.equal(ui.calls.filter(x=>x.url==='/coverage').length,1);assert.equal(ui.api.payload().latitude,1);assert.equal(ui.api.payload().longitude,2);assert.equal(ui.api.payload().quote_coverage,'paid');
 assert.equal(ui.status.textContent,'650 m por calles · Envío Bs 10.00.');assert.doesNotMatch(ui.status.textContent,/gratuit/i);
});

test('dragend immediately invalidates and quotes the final marker, paid',async()=>{
 const ui=setup(url=>Promise.resolve(url==='/reverse'?ok({address:'Calle'}):ok(result('paid',Math.floor(Date.now()/1000)+600,2500,'14.00'))));
 ui.events.click({latlng:{lat:1,lng:2}});await ui.advance(600);assert.equal(ui.api.payload().quote_coverage,'paid');
 ui.marker().point=[3,4];ui.events.dragend();assert.equal(ui.api.payload(),null);await ui.advance(600);
 assert.equal(ui.api.payload().latitude,3);assert.equal(ui.api.payload().longitude,4);assert.equal(ui.notices.at(-1).detail.amount,'14.00');assert.equal(ui.reference.value,'Porton');
});

test('rapid changes debounce route requests and stale responses cannot win',async()=>{
 const pending=[];const ui=setup(url=>url==='/reverse'?Promise.resolve(ok({address:'Calle'})):new Promise(resolve=>pending.push(resolve)));
 ui.events.click({latlng:{lat:1,lng:2}});await ui.advance(600);assert.equal(pending.length,1);
 ui.events.click({latlng:{lat:3,lng:4}});await ui.advance(300);ui.events.click({latlng:{lat:5,lng:6}});await ui.advance(599);assert.equal(pending.length,1);
 await ui.advance(1);assert.equal(pending.length,2);pending[1](ok(result('paid')));await tick();pending[0](ok(result()));await tick();
 assert.equal(ui.api.payload().latitude,5);assert.equal(ui.api.payload().quote_coverage,'paid');assert.equal(ui.calls.filter(x=>x.url==='/coverage').length,2);
});

test('reverse lookup does not block quote and cannot overwrite manual edits',async()=>{
 let reverse;const ui=setup(url=>url==='/reverse'?new Promise(resolve=>{reverse=resolve;}):Promise.resolve(ok(result())));
 ui.events.click({latlng:{lat:1,lng:2}});ui.address.value='Manual';ui.address.input();await ui.advance(600);
 assert.equal(ui.api.payload().address,'Manual');reverse(ok({address:'Late address'}));await tick();assert.equal(ui.address.value,'Manual');assert.equal(ui.api.payload().latitude,1);
});

test('reverse and routing failures stay independent and never confirm an invalid price',async()=>{
 const ui=setup(url=>url==='/reverse'?Promise.reject(Error('offline')):Promise.resolve({ok:false}));
 ui.events.click({latlng:{lat:1,lng:2}});await tick();assert.match(ui.addressStatus.textContent,/manualmente/);ui.address.value='Manual';ui.address.input();await ui.advance(600);
 assert.match(ui.status.textContent,/No se pudo calcular el envío/);assert.equal(ui.api.payload(),null);assert.equal(ui.notices.at(-1).detail,null);
});

test('consultation over 18 km, free coverage responses and expired quotes cannot be submitted, pickup remains available',async()=>{
 const ui=setup(url=>Promise.resolve(url==='/reverse'?ok({address:'Calle'}):ok(result('consult'))));
 ui.events.click({latlng:{lat:1,lng:2}});await ui.advance(600);assert.equal(ui.status.textContent,'Consultar precio: la ruta supera 18 km.');assert.equal(ui.api.payload(),null);ui.form.selected='pickup';assert.equal(ui.api.payload().fulfillment,'pickup');
 const legacyFree=setup(url=>Promise.resolve(url==='/reverse'?ok({address:'Calle'}):ok(result('free'))));
 legacyFree.events.click({latlng:{lat:1,lng:2}});await legacyFree.advance(600);assert.match(legacyFree.status.textContent,/No se pudo calcular el envío/);assert.equal(legacyFree.api.payload(),null);assert.equal(legacyFree.notices.at(-1).detail,null);
 const expired=setup(url=>Promise.resolve(url==='/reverse'?ok({address:'Calle'}):ok(result('paid',Math.floor(Date.now()/1000)-1))));
 expired.events.click({latlng:{lat:1,lng:2}});await expired.advance(600);assert.equal(expired.api.payload(),null);assert.equal(expired.notices.at(-1).detail,null);
});

test('old reverse lookup cannot replace new marker and browser location uses the same flow',async()=>{
 const reverse=[];const ui=setup(url=>url==='/reverse'?new Promise(resolve=>reverse.push(resolve)):Promise.resolve(ok(result())));
 ui.events.click({latlng:{lat:1,lng:2}});ui.marker().point=[3,4];ui.events.dragend();reverse[1](ok({address:'Nuevo'}));await tick();reverse[0](ok({address:'Anterior'}));await tick();assert.equal(ui.address.value,'Nuevo');
 ui.locate.click();ui.geo().ok({coords:{latitude:5,longitude:6}});reverse[2](ok({address:'Ubicacion'}));await ui.advance(600);assert.equal(ui.api.payload().latitude,5);assert.equal(ui.api.payload().longitude,6);
});

test('an accepted quote is invalidated when it expires',async()=>{
 const ui=setup();ui.events.click({latlng:{lat:1,lng:2}});await ui.advance(600);assert.equal(ui.api.payload().quote_token,'signed');
 await ui.advance(601000);assert.equal(ui.api.payload(),null);assert.equal(ui.notices.at(-1).detail,null);
});

test('address suggestion selects its coordinates and automatically obtains a quote',async()=>{
 const ui=setup();ui.address.value='calle';ui.address.input();await ui.advance(450);
 assert.equal(ui.suggestions.children.length,1);ui.suggestions.children[0].children[0].click();await ui.advance(600);
 assert.equal(ui.api.payload().latitude,1);assert.equal(ui.api.payload().longitude,2);
});

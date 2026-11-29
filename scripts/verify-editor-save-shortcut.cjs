// Logic/lifecycle regression only. Synthetic events DO NOT prove real browser Ctrl+S.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; console.log('PASS: ' + message); }
class Target {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, fn) { if (!this.listeners.has(type)) this.listeners.set(type, new Set()); this.listeners.get(type).add(fn); }
    removeEventListener(type, fn) { this.listeners.get(type)?.delete(fn); }
    emit(type, e = {}) { for (const fn of [...(this.listeners.get(type) || [])]) fn(e); }
    count(type) { return this.listeners.get(type)?.size || 0; }
}
class Observer {
    constructor(fn) { this.fn = fn; Observer.last = this; }
    observe() { this.active = true; }
    disconnect() { this.active = false; }
    change() { if (this.active) this.fn(); }
}
function document() { const doc = new Target(); doc.defaultView = new Target(); doc.defaultView.MutationObserver = Observer; doc.documentElement = {}; doc.frames = []; doc.querySelectorAll = () => doc.frames; return doc; }
function keyboard(view, fields) {
    const e = {key:'s', code:'KeyS', ctrlKey:true, metaKey:false, altKey:false, shiftKey:false, repeat:false, keyCode:83, defaultPrevented:false, preventedPropagation:false, preventDefault(){this.defaultPrevented=true;}, stopPropagation(){this.preventedPropagation=true;}, ...fields};
    view.emit('keydown', e); return e;
}
const scope = {window:{}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../wp-content/plugins/offside-core/assets/editor-save-shortcut.js'),'utf8'), scope);
const doc = document(); let saves = 0;
check(!keyboard(doc.defaultView).defaultPrevented, 'Outside an installed editor binding browser default is unchanged');
const cleanup = scope.window.offsideBindSaveShortcut(doc, () => { saves++; }); const observer = Observer.last;
check(keyboard(doc.defaultView).defaultPrevented && saves===1, 'Main document Ctrl+S cancels default and requests one Save');
check(keyboard(doc.defaultView,{key:'і'}).defaultPrevented && saves===2, 'Ukrainian physical KeyS is recognized without Latin key text');
check(keyboard(doc.defaultView,{key:'ы'}).defaultPrevented && saves===3, 'Other non-Latin physical KeyS is recognized');
check(keyboard(doc.defaultView,{key:'і',code:'',keyCode:83}).defaultPrevented && saves===4, 'Legacy keyCode fallback');
check(keyboard(doc.defaultView,{ctrlKey:false,metaKey:true}).defaultPrevented && saves===5, 'Command+S uses same callback');
for (const fields of [{ctrlKey:false},{shiftKey:true},{altKey:true},{key:'a',code:'KeyA',keyCode:65}]) { check(!keyboard(doc.defaultView,fields).defaultPrevented && saves===5, 'Unrelated combination keeps browser default: ' + JSON.stringify(fields)); }
check(keyboard(doc.defaultView,{repeat:true}).defaultPrevented && saves===5, 'Held shortcut cancels default without repeating Save');
const frame = new Target(); const first = document(); frame.contentDocument = first; doc.frames = [frame]; observer.change();
check(keyboard(first.defaultView,{key:'і'}).defaultPrevented && saves===6, 'Mock iframe Window receives its own binding');
observer.change(); observer.change(); check(first.defaultView.count('keydown')===1, 'Repeated observation does not duplicate listeners');
const second = document(); frame.contentDocument = second; frame.emit('load');
check(first.defaultView.count('keydown')===0 && second.defaultView.count('keydown')===1, 'Iframe navigation detaches stale document and binds new one');
check(keyboard(second.defaultView).defaultPrevented && saves===7, 'Save after iframe load targets current document');
const third = document(); frame.contentDocument = third; doc.emit('focusin');
check(second.defaultView.count('keydown')===0 && keyboard(third.defaultView).defaultPrevented && saves===8, 'Focus repairs binding if document changed before load was observed');
doc.frames=[]; observer.change(); check(third.defaultView.count('keydown')===0 && frame.count('load')===0, 'Removed editor canvas releases its listeners');
const forbidden = new Target(); Object.defineProperty(forbidden,'contentDocument',{get(){throw new Error('cross-origin');}}); doc.frames=[forbidden];
assert.doesNotThrow(()=>observer.change()); checks++; console.log('PASS: Cross-origin iframe is never accessed beyond guarded lookup');
cleanup(); check(doc.defaultView.count('keydown')===0 && doc.defaultView.count('focus')===0 && doc.count('focusin')===0 && !observer.active, 'Unmount cleans all owning-editor listeners');
check(!keyboard(doc.defaultView).defaultPrevented && saves===8, 'After leaving editor browser shortcut is unchanged');
console.log('Shortcut logic/lifecycle: ' + checks + ' passed; real_browser_acceptance=false');

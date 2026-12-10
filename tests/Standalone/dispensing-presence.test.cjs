// Node doubles only. No browser, application bootstrap or database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../resources/views/livewire/pharmacy/dispensing/ownership-script.blade.php'), 'utf8');
const channels = new Map(), timers = new Map(), storage = new Map();
let sequence = 0;
class Channel {
    constructor(name) { this.name = name; this.closed = false; if (!channels.has(name)) channels.set(name, new Set()); channels.get(name).add(this); }
    postMessage(data) {
        for (const peer of channels.get(this.name)) {
            if (peer !== this && !peer.closed) peer.onmessage?.({data});
        }
    }
    close() { this.closed = true; channels.get(this.name).delete(this); }
}
const context = {
    window: {addEventListener(){}, removeEventListener(){}}, BroadcastChannel: Channel,
    localStorage: {getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value)},
    setTimeout: fn => { const id = ++sequence; timers.set(id, fn); return id; },
    clearTimeout: id => timers.delete(id), setInterval: () => ++sequence, clearInterval(){},
};
vm.createContext(context);
vm.runInContext(source.match(/<script>([\s\S]*?)<\/script>/)[1], context);
function tab(id, blocked, predecessor = 'owner') {
    const element = {dataset: {claimComponent: id, claimPresence: 'patient', claimPredecessors: JSON.stringify([predecessor])}};
    const calls = [];
    const wire = {dispensingBlocked: blocked, async call(method, previous) {
        calls.push([method, previous]); wire.dispensingBlocked = false; return true;
    }};
    return {component: context.window.dispensingOwnership(element, wire), calls, wire, element};
}
async function flush() {
    const pending = [...timers.values()]; timers.clear();
    await Promise.all(pending.map(fn => fn()));
}
(async () => {
    const owner = tab('owner', false), remaining = tab('remaining', true);
    assert.equal(remaining.component.accessReady, false, 'Page must initialize quietly before checking presence');
    owner.component.init(); owner.component.remember(); remaining.component.init();
    await flush();
    assert.equal(remaining.calls.length, 0, 'Responsive owner must prevent automatic transfer');
    assert.equal(remaining.component.conflictVisible, true, 'A confirmed live owner should show the modal');
    assert.equal(remaining.component.accessReady, true, 'Live owner response completes initialization');
    owner.component.stop();
    await flush();
    assert.deepEqual(remaining.calls, [['autoRecoverDispensingClaim', 'owner']], 'Owner close should automatically hand off the observed predecessor');
    assert.equal(remaining.wire.dispensingBlocked, false);
    assert.equal(remaining.component.conflictVisible, false, 'A recovered single tab must not show the modal');
    assert.equal(storage.get('dispensing-owner:patient'), 'remaining');
    remaining.component.destroy();

    const alone = tab('alone', true, 'closed');
    storage.clear(); alone.component.init(); await flush();
    assert.deepEqual(alone.calls, [['autoRecoverDispensingClaim', 'closed']], 'A single surviving tab should recover its server-known predecessor');
    alone.component.destroy();

    storage.clear();
    const ghost = tab('ghost', false), survivor = tab('survivor', true, 'ghost');
    ghost.component.init(); ghost.element.isConnected = false;
    survivor.component.init(); await flush();
    assert.equal(ghost.component.disposed, true, 'Detached page must stop answering presence probes');
    assert.equal(survivor.calls.length, 1, 'A detached owner must not block recovery');
    assert.equal(survivor.component.conflictVisible, false, 'Detached owner must not show a false conflict');
    survivor.component.destroy();

    storage.clear();
    const stale = tab('stale-candidate', true, 'wrong-old-id');
    stale.wire.call = async (method, value) => {
        stale.calls.push([method, value]);
        if (method === 'autoRecoverDispensingClaim') return false;
        stale.wire.dispensingBlocked = false; return true;
    };
    stale.component.init(); await flush();
    assert.deepEqual(stale.calls, [['autoRecoverDispensingClaim', 'wrong-old-id'], ['recoverDispensingClaim', true]], 'Stale browser candidate must fall back to server-known prior ownership');
    assert.equal(stale.component.conflictVisible, false, 'A single tab must remain free of a blocking modal during recovery');
    stale.component.destroy();

    const vanished = tab('vanished', true);
    vanished.component.init(); vanished.component.destroy(); await flush();
    assert.equal(vanished.calls.length, 0, 'A disposed page must not issue delayed recovery requests');

    const unavailable = tab('unsupported', true);
    const saved = context.BroadcastChannel; context.BroadcastChannel = undefined;
    unavailable.component.init(); await flush();
    assert.equal(unavailable.calls.length, 0, 'Unsupported browser must fall back to server expiry, not takeover');
    context.BroadcastChannel = saved;
    console.log('PASS: live-owner exclusion, automatic close/single-tab recovery, observed-token targeting, disposal and unsupported-browser fallback.');
})().catch(error => { console.error(error); process.exitCode = 1; });

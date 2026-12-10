@once
<script>
window.dispensingOwnership = function (element, wire) {
    return {
        channel: null, waiting: null, leaveHandler: null, restoreHandler: null, focusHandler: null,
        busy: false, alive: false, request: '', cursor: 0, disposed: false,
        conflictVisible: false,
        accessReady: false,
        init() {
            if (typeof BroadcastChannel === 'undefined') { this.accessReady = true; return; }
            try {
                this.channel = new BroadcastChannel('pdims-dispensing:' + element.dataset.claimPresence);
                this.channel.onmessage = ({ data }) => {
                    if (this.disposed) return;
                    if (element.isConnected === false) { this.stop(); return; }
                    if (data.type === 'probe' && !wire.dispensingBlocked) {
                        this.channel.postMessage({ type: 'alive', request: data.request, component: element.dataset.claimComponent });
                    } else if (data.type === 'alive' && data.request === this.request) {
                        if (data.component === element.dataset.claimComponent) return;
                        this.alive = true;
                        this.accessReady = true;
                        this.conflictVisible = true;
                    } else if (data.type === 'leaving') {
                        this.check();
                    }
                };
                this.leaveHandler = () => this.stop();
                window.addEventListener('pagehide', this.leaveHandler);
                if (!this.restoreHandler) {
                    this.restoreHandler = event => {
                        if (event.persisted && this.disposed) { this.disposed = false; this.init(); }
                    };
                    window.addEventListener('pageshow', this.restoreHandler);
                }
                this.focusHandler = () => this.check();
                window.addEventListener('focus', this.focusHandler);
                this.check();
            } catch (error) { this.accessReady = true; this.stop(); }
        },
        async restore() {
            try {
                const navigation = performance.getEntriesByType('navigation')[0];
                if (navigation?.type === 'reload' || navigation?.type === 'back_forward') {
                    const ticket = sessionStorage.getItem('dispensing-ticket:' + element.dataset.claimPresence);
                    if (ticket && await wire.call('resumeDispensingTicket', ticket)) { this.remember(); return; }
                    const previous = sessionStorage.getItem(element.dataset.claimStorage);
                    if (previous && previous !== element.dataset.claimComponent
                        && await wire.call('resumeDispensingClaim', previous)) { this.remember(); return; }
                }
                this.remember();
            } catch (error) { /* Action-time ownership checks still protect writes. */ }
        },
        check() {
            if (element.isConnected === false) { this.stop(); return; }
            if (this.disposed || !this.channel || this.busy || !wire.dispensingBlocked) return;
            this.busy = true;
            this.alive = false;
            this.request = element.dataset.claimComponent + ':' + Date.now() + ':' + Math.random();
            this.channel.postMessage({ type: 'probe', request: this.request });
            this.waiting = setTimeout(async () => {
                try {
                    if (this.disposed || this.alive || !wire.dispensingBlocked) return;
                    this.conflictVisible = false;
                    this.accessReady = true;
                    let observed = null;
                    try { observed = localStorage.getItem('dispensing-owner:' + element.dataset.claimPresence); } catch (error) {}
                    const candidates = [...new Set([observed, ...JSON.parse(element.dataset.claimPredecessors || '[]').reverse()])]
                        .filter(id => id && id !== element.dataset.claimComponent);
                    // One fixed predecessor per attempt. Another claimant winning
                    // first fences this token; do not chase the new owner in a loop.
                    const previous = candidates.length ? candidates[this.cursor++ % candidates.length] : null;
                    let owned = previous ? await wire.call('autoRecoverDispensingClaim', previous) : false;
                    // A stale browser candidate must not delay matching the
                    // actual older owner recorded in this login session.
                    if (!owned && !this.alive && !this.disposed) owned = await wire.call('recoverDispensingClaim', true);
                    if (owned && !this.disposed) this.remember();
                } catch (error) { /* Server lease expiry remains the fallback. */ }
                finally { this.busy = false; }
            }, 2200);
        },
        remember() {
            if (wire.dispensingBlocked || this.disposed) return;
            this.accessReady = true;
            this.conflictVisible = false;
            try {
                localStorage.setItem('dispensing-owner:' + element.dataset.claimPresence, element.dataset.claimComponent);
            } catch (error) {}
            try {
                sessionStorage.setItem(element.dataset.claimStorage, element.dataset.claimComponent);
                const ticket = wire.dispensingResumeTicket || element.dataset.claimTicket;
                if (ticket) sessionStorage.setItem('dispensing-ticket:' + element.dataset.claimPresence, ticket);
            } catch (error) {}
        },
        stop() {
            if (this.disposed) return;
            this.disposed = true;
            clearTimeout(this.waiting);
            this.busy = false;
            if (this.channel) {
                this.channel.postMessage({ type: 'leaving' });
                this.channel.close();
                this.channel = null;
            }
            if (this.leaveHandler) window.removeEventListener('pagehide', this.leaveHandler);
            if (this.focusHandler) window.removeEventListener('focus', this.focusHandler);
        },
        destroy() {
            this.stop();
            if (this.restoreHandler) window.removeEventListener('pageshow', this.restoreHandler);
        },
    };
};
</script>
@endonce

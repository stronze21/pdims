@include('livewire.pharmacy.dispensing.ownership-script')
<div
    data-claim-presence="{{ hash('sha256', (string) auth()->id() . ':' . (string) $hpercode) }}"
    data-claim-predecessors="{{ json_encode($dispensingClaimPredecessors) }}"
    data-claim-component="{{ $this->getId() }}"
    data-claim-storage="dispensing-claim:{{ hash('sha256', (string) auth()->id() . ':' . (string) $hpercode . ':' . (string) $enccode) }}"
    data-claim-ticket="{{ $dispensingResumeTicket }}"
    x-data="dispensingOwnership($el, $wire)" x-effect="if (!$wire.dispensingBlocked) remember()"
    x-init="restore()">
    @if ($hpercode && $dispensingBlocked)
        <p x-show="!conflictVisible &amp;&amp; !$wire.dispensingForeignClaim" class="text-sm text-base-content" role="status" aria-live="polite">
            Checking dispensing access…
        </p>
        <div wire:key="dispensing-ownership-conflict" role="dialog" aria-modal="true" class="grid"
            x-show="accessReady &amp;&amp; (conflictVisible || $wire.dispensingForeignClaim)"
            aria-labelledby="dispensing-ownership-title" aria-describedby="dispensing-ownership-message"
            style="display:none;position:fixed;inset:0;z-index:2147483000;place-items:center;padding:20px;background:rgba(15,23,42,.3);"
            x-data x-effect="if (accessReady &amp;&amp; (conflictVisible || $wire.dispensingForeignClaim)) $nextTick(() => $refs.retryAccess.focus())"
            x-on:keydown.escape.prevent.stop
            x-on:keydown.tab="if ($event.shiftKey && document.activeElement === $refs.leaveDispensing) { $event.preventDefault(); $refs.retryAccess.focus(); } else if (!$event.shiftKey && document.activeElement === $refs.retryAccess) { $event.preventDefault(); $refs.leaveDispensing.focus(); }">
            <section class="bg-base-100 text-base-content"
                style="width:100%;max-width:460px;max-height:calc(100vh - 40px);overflow:auto;border-radius:14px;padding:28px;box-shadow:0 20px 60px rgba(15,23,42,.18);">
                <h2 id="dispensing-ownership-title" style="font-size:20px;font-weight:700;line-height:1.4;margin:0;">Dispensing unavailable</h2>
                <p id="dispensing-ownership-message" style="font-size:15px;line-height:1.65;margin:12px 0 24px;">{{ $dispensingClaimMessage }}</p>
                <div style="display:flex;justify-content:flex-end;gap:12px;flex-wrap:wrap;">
                    <a x-ref="leaveDispensing" href="{{ route('dashboard') }}" class="btn btn-ghost"
                        style="text-transform:none;font-weight:600;">Leave dispensing</a>
                    <button x-ref="retryAccess" type="button" class="btn btn-primary" wire:click="recoverDispensingClaim"
                        wire:loading.attr="disabled" wire:target="recoverDispensingClaim"
                        style="text-transform:none;font-weight:600;">Recover my access</button>
                </div>
            </section>
        </div>
    @elseif ($hpercode)
        <div class="flex justify-end mb-2">
            <button type="button" class="btn btn-sm btn-ghost" wire:click="finishDispensing"
                wire:loading.attr="disabled">Finish dispensing</button>
        </div>
    @endif
</div>

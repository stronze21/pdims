@php
    $grand_total = 0;
@endphp

<div class="flex flex-col h-full" x-data="{
    processingBusy: false, processingResult: null, processingTitle: '', processingCount: 0, processingElapsed: 0, processingTimer: null,
    processingCleanup: null,
    chargePreviewUrl: '',
    chargePreviewState: 'loading',
    pendingChargeSlipUrl: '',
    openChargeSlipPreview(url) {
        if (this.processingBusy) { this.pendingChargeSlipUrl = url; return; }
        if (this.$refs.processingDialog?.open &amp;&amp; this.processingResult?.status === 'success') this.$refs.processingDialog.close();
        if (this.$refs.chargeSlipPreview.open) return;
        const preview = new URL(url, window.location.origin);
        preview.searchParams.set('preview', '1');
        this.chargePreviewState = 'loading';
        this.chargePreviewUrl = preview.href;
        this.$refs.chargeSlipPreview.showModal();
    },
    checkChargeSlipPreview(frame) {
        try {
            const page = frame.contentDocument;
            if (page?.URL === 'about:blank') return;
            this.chargePreviewState = page?.querySelector('[data-charge-slip-preview]')?.dataset.chargeSlipPreview ?? 'error';
        } catch (error) {
            this.chargePreviewState = 'error';
        }
    },
    printChargeSlipPreview() {
        const frame = this.$refs.chargeSlipFrame;
        if (!frame) return;
        this.checkChargeSlipPreview(frame);
        if (this.chargePreviewState !== 'ready') return;
        frame.contentWindow.focus();
        frame.contentWindow.print();
    },
    pendingDialog: null,
    failedDialog: null,
    async openPreparedDialog(model, method = null, ...args) {
        const dialog = document.getElementById('dispensing-' + model);
        if (!dialog || dialog.open || this.pendingDialog || this.processingBusy) return;
        this.failedDialog = null;
        if (!method) {
            this.$wire.$set(model, true, false);
            dialog.showModal();
            return;
        }

        this.pendingDialog = { model, method };
        dialog.showModal();
        try {
            await this.$wire.call(method, ...args);
        } catch (error) {
            if (this.pendingDialog?.model === model) this.failedDialog = model;
        } finally {
            if (this.pendingDialog?.model === model) this.pendingDialog = null;
        }
    },
    syncPreparedDialog(dialog, model) {
        const visible = this.pendingDialog?.model === model || this.failedDialog === model || this.$wire[model];
        if (visible && !dialog.open) dialog.showModal();
        if (!visible && dialog.open) dialog.close();
    },
    dismissPreparedDialog(model, closeMethod) {
        if (this.pendingDialog?.model === model) return;
        const wasReady = this.$wire[model];
        if (this.failedDialog === model) this.failedDialog = null;
        this.$wire.$set(model, false, false);
        if (wasReady && closeMethod) this.$wire.call(closeMethod);
    },
    stockLoading: false,
    stockLoadError: false,
    stockReady: false,
    issueLoading: false,
    issueLoadError: false,
    issueReady: false,
    async openIssueDialog() {
        if (this.processingBusy || this.issueLoading || this.$refs.issueDialog.open) return;
        this.issueReady = false;
        this.issueLoadError = false;
        this.issueLoading = true;
        this.$refs.issueDialog.showModal();
        try {
            await this.$wire.openIssueModal();
            if (!this.issueLoading) return;
            this.issueReady = this.$wire.showIssueModal;
            if (!this.issueReady) this.closeIssueDialog();
        } catch (error) {
            this.issueLoadError = true;
        } finally {
            this.issueLoading = false;
        }
    },
    closeIssueDialog() {
        this.issueReady = false;
        this.$wire.showIssueModal = false;
        this.$refs.issueDialog.close();
    },
    async openStockItem(...stock) {
        if (this.stockLoading || this.$refs.addStockDialog.open) return;
        this.stockReady = false;
        this.stockLoadError = false;
        this.stockLoading = true;
        this.$refs.addStockDialog.showModal();
        try {
            await this.$wire.selectStock(...stock);
            if (!this.stockLoading) return;
            this.stockReady = this.$wire.showAddItemModal;
            this.stockLoadError = !this.stockReady;
            if (this.stockReady) this.$nextTick(() => this.$refs.addStockQuantity.querySelector('input').focus());
        } catch (error) {
            this.stockLoadError = true;
        } finally {
            this.stockLoading = false;
        }
    },
    closeStockDialog() {
        this.stockReady = false;
        this.$wire.showAddItemModal = false;
        this.$refs.addStockDialog.close();
    },
    init() {
        this.processingCleanup = Livewire.hook('request', ({payload, fail, respond}) => {
            const data = typeof payload === 'string' ? JSON.parse(payload) : payload;
            const pending = this.pendingDialog;
            if (pending &amp;&amp; (data.components || []).some(item => JSON.parse(item.snapshot).memo.id === this.$wire.$id
                &amp;&amp; (item.calls || []).some(call => call.method === pending.method))) {
                fail(({preventDefault}) => {
                    if (this.pendingDialog?.model !== pending.model) return;
                    preventDefault();
                    this.failedDialog = pending.model;
                    this.pendingDialog = null;
                });
            }
            const loadingStock = (data.components || []).some(item => JSON.parse(item.snapshot).memo.id === this.$wire.$id &amp;&amp; (item.calls || []).some(call => call.method === 'selectStock'));
            if (loadingStock) fail(({preventDefault}) => {
                preventDefault();
                this.stockLoading = false;
                this.stockLoadError = true;
            });
            const loadingIssue = (data.components || []).some(item => JSON.parse(item.snapshot).memo.id === this.$wire.$id &amp;&amp; (item.calls || []).some(call => call.method === 'openIssueModal'));
            if (loadingIssue) fail(({preventDefault}) => {
                preventDefault();
                this.issueLoading = false;
                this.issueLoadError = true;
            });
            const ours = (data.components || []).some(item => JSON.parse(item.snapshot).memo.id === this.$wire.$id &amp;&amp; (item.calls || []).some(call => ['charge_items', 'issue_order', 'return_issued'].includes(call.method)));
            if (!ours) return;
            fail(({preventDefault}) => { preventDefault(); this.processingFailed(); });
            respond(packet => {
                const response = packet.response;
                const read = response.text.bind(response);
                response.text = async () => {
                    try {
                        const content = await read();
                        if (response.ok) JSON.parse(content);
                        return content;
                    } catch (error) { this.processingFailed(); throw error; }
                };
            });
        });
    },
    processingFailed() {
        clearInterval(this.processingTimer);
        this.processingBusy = false;
        this.processingResult = { status: 'uncertain', message: 'The result could not be confirmed. Refresh the orders before trying again.' };
    },
    async startDispensing(operation, orderKey = null) {
        if (this.processingBusy) return;
        if (this.processingResult?.status === 'uncertain') { this.$refs.processingDialog.showModal(); return; }
        this.processingBusy = true;
        this.processingResult = null;
        this.pendingChargeSlipUrl = '';
        this.processingTitle = operation === 'return' ? 'Returning medicine' : (operation === 'charge' ? 'Charging selected items' : 'Issuing selected medicines');
        this.processingCount = operation === 'return' ? 1 : this.selectedItems.length;
        if (operation === 'return') {
            document.getElementById('dispensing-showReturnModal')?.close();
            this.$wire.$set('showReturnModal', false, false);
        }
        this.processingElapsed = 0;
        this.$refs.processingSteps.textContent = 'Sending request…';
        this.$refs.processingDialog.showModal();
        const started = Date.now();
        this.processingTimer = setInterval(() => this.processingElapsed = Math.floor((Date.now() - started) / 1000), 1000);
        try {
            const result = operation === 'return'
                ? await this.$wire.call('return_issued', orderKey)
                : await this.$wire.call(operation === 'charge' ? 'charge_items' : 'issue_order');
            this.processingResult = result &amp;&amp; result.status ? result : { status: 'uncertain', message: 'The result could not be confirmed. Refresh the orders before trying again.' };
        } catch (error) {
            this.processingResult = { status: 'uncertain', message: 'The result could not be confirmed. Refresh the orders before trying again.' };
        } finally {
            clearInterval(this.processingTimer);
            this.processingBusy = false;
            const pendingSlip = this.pendingChargeSlipUrl;
            this.pendingChargeSlipUrl = '';
            if (pendingSlip &amp;&amp; this.processingResult?.status === 'success') this.openChargeSlipPreview(pendingSlip);
        }
    },
    destroy() { clearInterval(this.processingTimer); if (this.processingCleanup) this.processingCleanup(); },
    selectedItems: @entangle('selected_items'),
    orderStates: {},
    selectionMatches(status) {
        return this.selectedItems.length > 0 && this.selectedItems.every(key => {
            const order = this.orderStates[key];
            return order && order.estatus === status && (status === 'U' ? !order.pcchrgcod : !!order.pcchrgcod);
        });
    },
    chargeSlipUrl(fallback) {
        const codes = [...new Set(this.selectedItems.map(key => this.orderStates[key]?.pcchrgcod).filter(Boolean))];
        return codes.length > 1
            ? '{{ route('dispensing.uddds.chargeslips', [], false) }}' + '?codes=' + encodeURIComponent(codes.join(','))
            : fallback;
    },
    toggleItem(event, pcchrgcod) {
        const checked = event.target.checked;
        if (!checked) {
            this.selectedItems = this.selectedItems.filter(i => i !== event.target.value);
            $wire.call('updateSelectedItems', this.selectedItems);
            return;
        }
        const groupCheckboxes = document.querySelectorAll(
            `[data-pcchrgcod='${pcchrgcod}']`
        );
        groupCheckboxes.forEach(cb => {
            const val = cb.value;
            if (!this.selectedItems.includes(val)) {
                this.selectedItems.push(val);
            }
        });
        $wire.call('updateSelectedItems', this.selectedItems);
    },
    selectAllPending() {
        document.querySelectorAll('.pending-checkbox').forEach(cb => {
            const val = cb.value;
            if (!this.selectedItems.includes(val)) {
                this.selectedItems.push(val);
            }
        });
        $wire.call('updateSelectedItems', this.selectedItems);
    },
    clearSelection() {
        this.selectedItems = [];
        $wire.call('updateSelectedItems', this.selectedItems);
    }
}" x-on:start-dispensing-charge="startDispensing('charge')" x-on:open-dispensing-issue="openIssueDialog()"
    x-on:open-dispensing-dialog="openPreparedDialog(...$event.detail)"
    x-on:preview-charge-slip="openChargeSlipPreview($event.detail.url)">
    @include('livewire.pharmacy.dispensing.processing-dialog')
    @unless($opdTraining ?? false)
        @includeWhen($hpercode, 'livewire.pharmacy.dispensing.ownership')
    @endunless
    @unless($opdTraining ?? false)
        @include('livewire.pharmacy.dispensing.charge-slip-preview')
    @endunless
    <span class="hidden" x-effect="orderStates = @js(collect($orders)->mapWithKeys(fn ($order) => [$order->docointkey => ['estatus' => $order->estatus, 'pcchrgcod' => $order->pcchrgcod]])->all())"></span>
    @if ($opdTraining ?? false)
        @include('layouts.partials.opd-training-banner')
        @includeWhen($trainingDisplay, 'layouts.partials.opd-training-tv')
    @endif

    {{-- Queue Controller Bar (always visible) --}}
    <div class="border-b border-primary/20">
        {{-- Queue Header Bar --}}
        <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-2 bg-primary/5">
            <div class="flex flex-wrap items-center gap-3 min-w-0">
                @if ($queueId)
                    <div class="badge badge-primary badge-lg font-mono font-bold gap-1">
                        <x-heroicon-o-queue-list class="w-4 h-4" />
                        {{ $currentQueueNumber }}
                    </div>
                    <span class="text-sm">
                        Status:
                        <span
                            class="font-semibold
                            @if ($currentQueueStatus === 'dispensed') text-success
                            @elseif($currentQueueStatus === 'ready') text-accent
                            @elseif($currentQueueStatus === 'charging') text-warning
                            @else text-info @endif">
                            {{ strtoupper($currentQueueStatus) }}
                        </span>
                    </span>
                    @if ($queueChargeSlipNo)
                        <span class="badge badge-ghost badge-sm font-mono">
                            {{ $queueChargeSlipNo }}
                        </span>
                    @endif
                    @if ($currentQueueStatus === 'dispensed')
                        <div class="badge badge-success badge-sm gap-1">
                            <x-heroicon-o-check-circle class="w-3 h-3" /> Completed
                        </div>
                    @endif
                    @if ($currentQueueStatus === 'preparing' && !($opdTraining ?? false))
                        <x-mary-button label="Mark Ready for Claiming" icon="o-bell-alert"
                            class="btn-sm btn-primary text-base font-bold"
                            wire:click="markReadyForClaiming"
                            wire:mary-confirm="Mark queue {{ $currentQueueNumber }} as ready for claiming?"
                            spinner="markReadyForClaiming" />
                    @elseif ($currentQueueStatus === 'ready')
                        <x-mary-button label="Call for Patient" icon="o-megaphone"
                            class="btn-sm btn-outline text-base font-bold"
                            data-opd-action="call-patient"
                            wire:click="callForPatient"
                            wire:mary-confirm="Call patient for queue {{ $currentQueueNumber }}?" />
                    @endif
                    @if ($currentQueueStatus === 'ready' && (!($opdTraining ?? false) || $itemIssued))
                        <x-mary-button label="Mark Claimed" icon="o-check"
                            class="btn-sm btn-primary text-base font-bold"
                            data-opd-action="mark-claimed"
                            wire:click="markClaimed"
                            wire:confirm="Mark this queue as claimed? Confirm the patient has collected the items."
                            spinner="markClaimed" />
                    @endif
                @else
                    <div class="flex items-center gap-2">
                        <x-heroicon-o-queue-list class="w-4 h-4 text-primary" />
                        <span class="text-sm font-semibold">Queue</span>
                        @php $waitingCount = collect($queueList)->where('queue_status', 'waiting')->count(); @endphp
                        @if ($waitingCount > 0)
                            <span class="badge badge-warning badge-sm">{{ $waitingCount }} waiting</span>
                        @endif
                    </div>
                @endif
            </div>
            @unless($opdTraining ?? false)
            <div class="flex flex-wrap items-center justify-start gap-2 w-full sm:w-auto sm:justify-end">
                @if (!$queueId || $currentQueueStatus === 'dispensed')
                    <x-mary-button :label="$queueId ? 'Next Queue' : 'Call Next Queue'" icon="o-arrow-right"
                        class="btn-sm btn-primary text-base font-bold"
                        wire:click="queueCallNext" />
                @endif
                <button wire:click="toggleQueuePanel" class="btn btn-sm btn-ghost gap-1">
                    <x-heroicon-o-queue-list class="w-4 h-4" />
                    {{ $showQueuePanel ? 'Hide' : 'Show' }} Queue
                </button>
                <x-mary-button label="Back to Queue Controller" icon="o-arrow-left" class="btn-sm btn-outline"
                    wire:click="returnToQueueController" />
            </div>
            @endunless
        </div>

        {{-- Expandable Queue Panel --}}
        @if ($showQueuePanel)
            <div class="bg-base-100 border-t border-primary/10">
                <div class="flex gap-0 divide-x divide-base-200">
                    {{-- Left: Waiting Queues --}}
                    <div class="flex-1 min-w-0">
                        <div
                            class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70">
                            Waiting Queues
                        </div>
                        <div class="overflow-x-auto max-h-40 overflow-y-auto">
                            <table class="table table-xs">
                                <thead class="sticky top-0 bg-base-100 z-10">
                                    <tr>
                                        <th>Queue #</th>
                                        <th>Patient</th>
                                        <th>Priority</th>
                                        <th>Time</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php $waitingQueues = collect($queueList)->where('queue_status', 'waiting'); @endphp
                                    @forelse ($waitingQueues as $q)
                                        <tr class="hover">
                                            <td class="font-mono font-bold">{{ $q['queue_number'] }}</td>
                                            <td class="text-xs">
                                                @if ($q['patient'] ?? null)
                                                    {{ $q['patient']['patlast'] }}, {{ $q['patient']['patfirst'] }}
                                                @endif
                                            </td>
                                            <td>
                                                @if (($q['priority'] ?? 'normal') !== 'normal')
                                                    <div class="badge badge-xs badge-error">
                                                        {{ strtoupper($q['priority']) }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="text-xs">
                                                {{ \Carbon\Carbon::parse($q['queued_at'])->format('h:i A') }}
                                            </td>
                                            <td>
                                                <button wire:click="queueSelectAndOpen({{ $q['id'] }})"
                                                    class="btn btn-xs btn-primary"
                                                    wire:mary-confirm="Open queue {{ $q['queue_number'] }}?">
                                                    Select
                                                </button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="5" class="text-center py-3 text-gray-400 text-xs">No waiting
                                                queues</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- Middle: Charged Queues --}}
                    <div class="flex-1 min-w-0">
                        <div
                            class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70">
                            Charged Queues
                            @if (count($chargedQueues) > 0)
                                <span class="badge badge-xs badge-warning ml-1">{{ count($chargedQueues) }}</span>
                            @endif
                        </div>
                        <div class="overflow-x-auto max-h-40 overflow-y-auto">
                            <table class="table table-xs">
                                <thead class="sticky top-0 bg-base-100 z-10">
                                    <tr>
                                        <th>Queue #</th>
                                        <th>Patient</th>
                                        <th>Status</th>
                                        <th>Charge Slip</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($chargedQueues as $cq)
                                        <tr
                                            class="hover {{ $queueId && $cq['id'] == $queueId ? 'bg-primary/10 font-semibold' : '' }}">
                                            <td class="font-mono font-bold">{{ $cq['queue_number'] }}</td>
                                            <td class="text-xs">
                                                @if ($cq['patient'] ?? null)
                                                    {{ $cq['patient']['patlast'] }}, {{ $cq['patient']['patfirst'] }}
                                                @endif
                                            </td>
                                            <td>
                                                @php
                                                    $cqBadge =
                                                        $cq['queue_status'] === 'ready'
                                                            ? 'badge-success'
                                                            : 'badge-secondary';
                                                @endphp
                                                <div class="badge badge-xs {{ $cqBadge }}">
                                                    {{ strtoupper($cq['queue_status']) }}
                                                </div>
                                            </td>
                                            <td class="text-xs font-mono">
                                                {{ $cq['charge_slip_no'] ?? '-' }}
                                            </td>
                                            <td>
                                                @if ($queueId && $cq['id'] == $queueId)
                                                    <span class="badge badge-xs badge-primary">Current</span>
                                                @else
                                                    <button wire:click="queueSelectAndOpen({{ $cq['id'] }})"
                                                        class="btn btn-xs btn-accent"
                                                        wire:mary-confirm="Open {{ $cq['queue_number'] }} for dispensing?">
                                                        Dispense
                                                    </button>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="5" class="text-center py-3 text-gray-400 text-xs">No charged
                                                queues</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- Right: Charged Encounters (not in queue) --}}
                    <div class="flex-1 min-w-0">
                        <div
                            class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70">
                            Charged Encounters
                            @if (count($chargedEncounters) > 0)
                                <span class="badge badge-xs badge-info ml-1">{{ count($chargedEncounters) }}</span>
                            @endif
                        </div>
                        <div class="overflow-x-auto max-h-40 overflow-y-auto">
                            <table class="table table-xs">
                                <thead class="sticky top-0 bg-base-100 z-10">
                                    <tr>
                                        <th>Patient</th>
                                        <th>Charge Slip</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($chargedEncounters as $ce)
                                        <tr class="hover">
                                            <td class="text-xs">
                                                {{ $ce->patlast }}, {{ $ce->patfirst }}
                                                <br><span class="text-base-content/50">{{ $ce->hpercode }}</span>
                                            </td>
                                            <td class="text-xs font-mono">
                                                {{ $ce->pcchrgcod }}
                                            </td>
                                            <td>
                                                <button wire:click="navigateToEncounter('{{ $ce->enccode }}')"
                                                    class="btn btn-xs btn-accent">
                                                    Open
                                                </button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="3" class="text-center py-3 text-gray-400 text-xs">No charged
                                                encounters outside queue</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    @if (!$hasEncounter)
        {{-- Empty State: No patient/encounter selected --}}
        <div class="flex flex-col items-center justify-center flex-1 p-8">
            <div class="max-w-md text-center">
                <div class="flex items-center justify-center w-20 h-20 mx-auto mb-6 rounded-full bg-base-200">
                    <x-heroicon-o-clipboard-document-list class="w-10 h-10 text-base-content/30" />
                </div>
                <h2 class="text-2xl font-bold mb-2">Dispensing Encounter</h2>
                <p class="text-base-content/60 mb-6">No patient or encounter selected. Search for a patient and select
                    an
                    encounter to begin dispensing.</p>
                <x-mary-button label="Search Patient & Encounter" icon="o-magnifying-glass" class="btn-primary btn-lg"
                    x-on:click="openPreparedDialog('showEncounterSelectorModal', 'openEncounterSelector')" />
            </div>
        </div>
    @else
        {{-- Patient Info Bar --}}
        <div class="border-b bg-base-100 border-base-200">
            <div class="px-4 py-2">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex items-center flex-1 min-w-0 gap-4">
                        <div
                            class="flex items-center justify-center flex-shrink-0 w-12 h-12 rounded-full bg-primary/10">
                            <x-heroicon-o-user class="w-6 h-6 text-primary" />
                        </div>
                        <div class="min-w-0">
                            <h2 class="text-lg font-bold">{{ $patlast }}, {{ $patfirst }}
                                {{ $patmiddle }}
                            </h2>
                            <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-base-content/70">
                                <span>{{ $hpercode }}</span>
                                <span>|</span>
                                <span class="font-medium">
                                    @if ($toecode == 'ADM' || $toecode == 'OPDAD' || $toecode == 'ERADM')
                                        {{ $wardname }} - {{ $rmname }}
                                    @else
                                        {{ $toecode }}
                                    @endif
                                </span>
                                <span>|</span>
                                <span>Classification: <strong>{{ $this->getAccommodationLabel() }}</strong></span>
                                @error('transaction')
                                    <div class="text-error" role="alert">{{ $message }}</div>
                                @enderror
                                @if ($diagtext)
                                    <x-mary-hr />
                                    <span>Dx: {{ \Illuminate\Support\Str::limit($diagtext, 255) }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center justify-start gap-2 w-full pr-0 lg:w-auto lg:justify-end lg:pr-5">
                        @if ($this->isMghTransaction())
                            <div class="badge badge-warning gap-1" title="Take Home / MGH transaction">
                                <x-heroicon-o-home class="w-3 h-3" /> TAKE HOME / MGH
                            </div>
                        @endif
                        @if ($billstat == '02' || $billstat == '03')
                            <div class="badge badge-error gap-1">
                                <x-heroicon-o-lock-closed class="w-3 h-3" /> FINAL BILL
                            </div>
                        @endif
                        @unless($opdTraining ?? false)
                        <x-mary-button label="Browse Encounters" icon="o-queue-list"
                            class="btn-sm btn-outline btn-accent" x-on:click="openPreparedDialog('showEncounterSelectorModal', 'openEncounterSelector')"
                            tooltip-bottom="Browse Encounters (F3)" />
                        <x-mary-button label="Change Patient" icon="o-arrows-right-left" class="btn-sm btn-outline"
                            x-on:click="openPreparedDialog('showEncounterSelectorModal', 'openChangePatient')" tooltip-bottom="Change Patient (F2)" />
                        @endunless
                    </div>
                </div>
            </div>
        </div>

        {{-- Main Content --}}
        <div @class([
            'flex flex-1 min-w-0',
            'flex-col overflow-y-auto sm:flex-row sm:overflow-hidden' => $opdTraining ?? false,
            'overflow-hidden' => !($opdTraining ?? false),
        ])>
            {{-- Left: Orders Table --}}
            <div @class([
                'flex flex-col flex-1 min-w-0 overflow-hidden border-r border-base-200',
                'min-h-64 shrink-0 sm:min-h-0 sm:shrink' => $opdTraining ?? false,
            ])>
                @if ($this->isMghTransaction())
                    <div class="flex items-start gap-2 px-4 py-2 text-sm border-b border-warning/30 bg-warning/10 text-warning-content">
                        <x-heroicon-o-information-circle class="w-5 h-5 mt-0.5 flex-shrink-0" />
                        <div>
                            <span class="font-semibold">Take Home / MGH transaction.</span>
                            All added and issued items will be marked as MGH and recorded under Walk-In.
                        </div>
                    </div>
                @endif
                {{-- Action Bar --}}
                <div class="border-b bg-base-200/50 border-base-200">
                    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">

                        <!-- TOOLS DROPDOWN -->
                        <div class="dropdown dropdown-start">
                            <label tabindex="0" class="btn btn-sm btn-outline" data-opd-action="tools">
                                <x-heroicon-o-wrench-screwdriver class="w-4 h-4 mr-1"/>
                                Tools
                            </label>

                            <ul tabindex="0"
                                class="dropdown-content menu bg-base-100 rounded-box z-50 w-56 p-2 shadow-lg border border-base-200">

                                @unless($opdTraining ?? false)
                                <li>
                                    <button type="button" x-on:click="openPreparedDialog('showPrescriptionListModal')">
                                        <x-heroicon-o-clipboard-document-list class="w-4 h-4"/>
                                        Prescriptions
                                    </button>
                                </li>
                                @endunless

                                <li>
                                    <button type="button" data-opd-action="print-rx"
                                        x-on:click="openPreparedDialog('showPrintModal', 'openPrintPrescriptionsModal')"
                                        @disabled(($opdTraining ?? false) && $currentQueueStatus !== 'dispensed')>
                                        <x-heroicon-o-printer class="w-4 h-4"/>
                                        Print Rx
                                    </button>
                                </li>

                                @unless($opdTraining ?? false)
                                <li>
                                    <button type="button" x-on:click="openPreparedDialog('showSummaryModal')">
                                        <x-heroicon-o-document-text class="w-4 h-4"/>
                                        Summary of Issued
                                    </button>
                                </li>

                                <li>
                                    <a href="{{ route('dispensing.rxo.return.sum', $hpercode) }}" target="_blank">
                                        <x-heroicon-o-arrow-uturn-left class="w-4 h-4"/>
                                        Issued with Return
                                    </a>
                                </li>

                                @endunless
                            </ul>
                        </div>

                        <!-- PRIMARY ACTIONS -->
                        @if ($can_add_items)
                        <div class="flex flex-wrap items-center gap-2">

                            <x-mary-button label="Select All Pending"
                                icon="o-check-circle"
                                class="btn-sm btn-ghost"
                                x-on:click="selectAllPending()" />

                            <x-mary-button label="Clear"
                                icon="o-x-circle"
                                class="btn-sm btn-ghost"
                                x-on:click="clearSelection()" />

                            <div class="border-l border-base-300 h-6 mx-1"></div>

                            @unless($opdTraining ?? false)
                            <x-mary-button label="Delete"
                                x-bind:disabled="!selectionMatches('U')"
                                icon="o-trash"
                                class="btn-sm btn-error btn-outline"
                                wire:click="delete_item"
                                wire:mary-confirm="Delete selected pending items?" />
                            @endunless

                            <x-mary-button label="Charge" data-opd-action="charge"
                                x-bind:disabled="!selectionMatches('U')"
                                icon="o-credit-card"
                                class="btn-sm btn-info btn-outline"
                                x-on:click="startDispensing('charge')" />

                            <x-mary-button label="Issue" data-opd-action="issue"
                                :data-opd-requires-call="($opdTraining ?? false) ? 'yes' : null"
                                x-bind:disabled="!selectionMatches('P') || ($el.dataset.opdRequiresCall === 'yes' && !$wire.patientCalled)"
                                icon="o-paper-airplane"
                                class="btn-sm btn-primary text-base font-bold"
                                x-on:click="openIssueDialog()" />

                        </div>
                        @endif

                    </div>
                </div>
                <div class="flex-1 overflow-y-auto">
                    <table class="table table-xs table-pin-rows">
                        <thead>
                            <tr class="bg-base-200">
                                <th class="w-8">
                                    <input type="checkbox" id="uncheck-all" class="checkbox checkbox-xs"
                                        aria-label="Uncheck all items" title="Uncheck all items"
                                        :checked="selectedItems.length > 0"
                                        :disabled="selectedItems.length === 0"
                                        x-on:change="clearSelection()" />
                                </th>
                                <th class="text-center">Status</th>
                                <th>Date Created</th>
                                <th>Drug / Medicine</th>
                                <th class="text-center">Ordered</th>
                                <th class="text-center">Issued</th>
                                <th class="text-center">Balance</th>
                                <th class="text-right">Unit Price</th>
                                <th class="text-right">Amount</th>
                                <th>Remarks</th>
                                <th class="w-10"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($orders as $rxo)
                                @php $grand_total += $rxo->pcchrgamt; @endphp
                                <tr class="hover" wire:key="order-{{ $rxo->docointkey }}">
                                    <td>
                                        @if ($rxo->estatus == 'U' && !$rxo->pcchrgcod)
                                            <input type="checkbox"
                                                class="checkbox checkbox-xs pending-checkbox" data-opd-action="select-order"
                                                aria-label="Select {{ $rxo->drug_concat }}"
                                                value="{{ $rxo->docointkey }}"
                                                data-pcchrgcod="{{ $rxo->pcchrgcod }}"
                                                :checked="selectedItems.includes('{{ $rxo->docointkey }}')"
                                                x-on:change="toggleItem($event, '{{ $rxo->pcchrgcod }}')" />
                                        @elseif ($rxo->pcchrgcod)
                                            <input type="checkbox" class="checkbox checkbox-xs" data-opd-action="select-order"
                                                aria-label="Select {{ $rxo->drug_concat }}"
                                                value="{{ $rxo->docointkey }}"
                                                data-pcchrgcod="{{ $rxo->pcchrgcod }}"
                                                :checked="selectedItems.includes('{{ $rxo->docointkey }}')"
                                                x-on:change="toggleItem($event, '{{ $rxo->pcchrgcod }}')" />
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if ($rxo->pcchrgcod && ($opdTraining ?? false))
                                            {{ $rxo->pcchrgcod }}
                                        @elseif ($rxo->pcchrgcod)
                                            <a href="{{ route('dispensing.rxo.chargeslip', $rxo->pcchrgcod, false) }}"
                                                x-bind:href="chargeSlipUrl(@js(route('dispensing.rxo.chargeslip', $rxo->pcchrgcod, false)))"
                                                x-on:click="if (!$event.ctrlKey && !$event.metaKey && !$event.shiftKey && !$event.altKey) { $event.preventDefault(); openChargeSlipPreview($el.href) }"
                                                target="_blank" rel="noopener noreferrer"
                                                class="link link-primary text-xs">
                                                {{ $rxo->pcchrgcod }}
                                            </a>
                                            <br>
                                        @endif
                                        @if ($rxo->estatus == 'U' && !$rxo->pcchrgcod)
                                            <span class="badge badge-xs badge-warning">Pending</span>
                                        @elseif ($rxo->estatus == 'P' && $rxo->pcchrgcod)
                                            <span class="badge badge-xs badge-info">Charged</span>
                                        @elseif ($rxo->estatus == 'S')
                                            <span class="badge badge-xs badge-success">Issued</span>
                                            @if ($rxo->tx_type)
                                                <span
                                                    class="badge badge-xs badge-ghost">{{ strtoupper($rxo->tx_type) }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-xs">
                                        {{ \Carbon\Carbon::parse($rxo->dodate)->format('M d, Y g:i A') }}
                                    </td>
                                    <td class="text-xs font-medium max-w-xs truncate"
                                        title="{{ $rxo->drug_concat }}">
                                        {{ $rxo->drug_concat }}
                                        @if ($rxo->prescription_data_id)
                                            <x-heroicon-s-document-check class="inline w-3 h-3 text-primary" />
                                        @endif
                                        @if (!empty($rxo->original_enccode))
                                            <span class="badge badge-xs badge-warning align-middle ml-1 gap-1" title="Take Home / MGH">
                                                <x-heroicon-o-home class="w-3 h-3" />
                                                MGH
                                            </span>
                                        @endif
                                        <br>
                                        <span class="badge badge-xs badge-ghost">{{ $rxo->chrgdesc }}</span>
                                        @if ($toecode === 'ADM')
                                            @include('livewire.pharmacy.dispensing.uddds-order-type', ['orderType' => $rxo->order_type ?? 'BASIC'])
                                        @endif
                                        @if ($toecode === 'ADM' && empty($rxo->uddds_source_docointkey) && $can_add_items && ($udddsReady ?? false))
                                            @if ($rxo->is_uddds)
                                                @include('livewire.pharmacy.dispensing.uddds-schedule-summary')
                                                <button type="button" class="btn btn-ghost btn-xs" wire:click="removeUdddsEnrollment(@js($rxo->docointkey))" wire:confirm="Remove this UDDDS enrollment?">Remove UDDDS</button>
                                            @elseif ($rxo->estatus === 'S')
                                                <button type="button" class="btn btn-outline btn-xs" x-on:click="openPreparedDialog('udddsModalOpen', 'openUdddsEnrollment', @js($rxo->docointkey))">Enable UDDDS</button>
                                            @endif
                                        @endif

                                    </td>
                                    <td class="text-xs text-center">
                                        {{ number_format($rxo->pchrgqty, 0) }}
                                    </td>
                                    <td class="text-xs text-center font-semibold">
                                        <span class="inline-flex items-center gap-1">
                                            {{ number_format($rxo->qtyissued ?? 0, 0) }}
                                            @if (!($opdTraining ?? false) && $rxo->estatus == 'S' && $rxo->qtyissued > 0)
                                                <button type="button" class="btn btn-ghost btn-xs btn-square text-error"
                                                    title="Return item" aria-label="Return {{ $rxo->drug_concat }}"
                                                    x-on:click="openPreparedDialog('showReturnModal', 'openReturnModal', @js($rxo->docointkey), @js($rxo->pchrgup))">
                                                    <x-heroicon-o-arrow-uturn-left class="w-4 h-4" />
                                                </button>
                                            @endif
                                        </span>
                                    </td>
                                    <td class="text-xs text-center">
                                        {{ number_format($rxo->qtybal ?? 0, 0) }}
                                    </td>
                                    <td class="text-xs text-right">{{ number_format($rxo->pchrgup, 2) }}</td>
                                    <td class="text-xs text-right font-semibold">
                                        {{ number_format($rxo->pcchrgamt, 2) }}
                                    </td>
                                    <td class="text-xs max-w-[150px]" title="{{ $rxo->remarks }}{{ $rxo->rx_remark ? ' | ' . $rxo->rx_remark : '' }}">
                                        @if ($rxo->remarks)
                                            <div class="truncate">{{ $rxo->remarks }}</div>
                                        @endif
                                        @if ($rxo->rx_remark || $rxo->rx_addtl_remarks)
                                            <div class="text-[10px] text-base-content/60 italic truncate">
                                                @if ($rxo->rx_remark){{ $rxo->rx_remark }}@endif
                                                @if ($rxo->rx_addtl_remarks) ({{ $rxo->rx_addtl_remarks }})@endif
                                            </div>
                                        @endif
                                    </td>
                                    <td>
                                        @unless($opdTraining ?? false)
                                        <div class="dropdown dropdown-end">
                                            <label tabindex="0" class="btn btn-ghost btn-xs tooltip tooltip-left"
                                                data-tip="Actions">
                                                <x-heroicon-o-ellipsis-vertical class="w-4 h-4" />
                                            </label>
                                            <ul tabindex="0"
                                                class="dropdown-content menu bg-base-100 rounded-box z-50 w-44 p-2 shadow-lg border border-base-200">
                                                @if ($rxo->estatus == 'U' && !$rxo->pcchrgcod)
                                                    <li>
                                                        <a
                                                            x-on:click="openPreparedDialog('showUpdateQtyModal', 'openUpdateQtyModal', @js($rxo->docointkey), @js($rxo->pchrgqty), @js($rxo->pchrgup))">
                                                            <x-heroicon-o-pencil-square class="w-4 h-4" /> Edit Qty
                                                        </a>
                                                    </li>
                                                @endif

                                                @if ($rxo->estatus == 'S' && $rxo->qtyissued > 0)
                                                    <li>
                                                        <a
                                                            x-on:click="openPreparedDialog('showReturnModal', 'openReturnModal', @js($rxo->docointkey), @js($rxo->pchrgup))">
                                                            <x-heroicon-o-arrow-uturn-left class="w-4 h-4" /> Return
                                                        </a>
                                                    </li>
                                                @endif

                                                <li>
                                                    <a
                                                        x-on:click="openPreparedDialog('showRemarksModal', 'openRemarksModal', @js($rxo->docointkey), @js($rxo->remarks))">
                                                        <x-heroicon-o-chat-bubble-left class="w-4 h-4" /> Remarks
                                                    </a>
                                                </li>

                                            </ul>
                                        </div>
                                        @endunless
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="12" class="text-center py-8 text-base-content/50">
                                        <x-heroicon-o-inbox class="w-8 h-8 mx-auto mb-2 opacity-30" />
                                        No orders found
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{-- Grand Total Footer --}}
                <div class="flex items-center justify-between px-4 py-2 border-t bg-base-200 border-base-300">
                    <span class="text-sm text-base-content/70">{{ count($orders) }} item(s)</span>
                    <span class="text-lg font-bold">Total: {{ number_format($grand_total, 2) }}</span>
                </div>
            </div>

            {{-- Right Sidebar: Stocks & Prescriptions --}}
            <div @class([
                'flex flex-col w-full max-w-full xl:w-[420px] xl:min-w-[420px] overflow-hidden bg-base-100',
                'min-h-64 shrink-0 sm:min-h-0 sm:w-64 lg:w-80' => $opdTraining ?? false,
            ]) x-data="{ stockCount: @entangle('stocksDisplayCount') }">

                {{-- Search & Filter --}}
                <div class="p-2 space-y-2 border-b border-base-200" @if ($opdTraining ?? false) inert @endif>
                    <x-mary-input wire:model.live.debounce.300ms="generic" icon="o-magnifying-glass"
                        placeholder="Search drug name..." class="input-sm" clearable />
                    <x-mary-choices wire:model.live="charge_code_filter" :options="$charges" option-value="chrgcode"
                        option-label="chrgdesc" placeholder="Filter by fund source..." class="select-sm" multiple />
                </div>

                @if ($stockSearchMode === 'equivalence')
                    <div class="border-b border-primary/20 bg-primary/5 px-3 py-2 text-xs">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-semibold text-primary">Prescription stock search</div>
                                <div class="mt-0.5 truncate" title="{{ $stockSearchPrescriptionLabel }}">
                                    {{ $stockSearchPrescriptionLabel }}
                                </div>
                                @if ($stockSearchGroupMemberCount > 1)
                                    <div class="mt-1 text-base-content/60">
                                        Showing the prescribed drug and {{ $stockSearchGroupMemberCount - 1 }} approved equivalent(s).
                                    </div>
                                @else
                                    <div class="mt-1 text-warning">No approved equivalents. Showing the exact prescribed drug only.</div>
                                @endif
                            </div>
                            <button type="button" wire:click="clearStockPrescriptionFilter"
                                class="btn btn-ghost btn-xs shrink-0" aria-label="Clear prescription stock filter">
                                Clear
                            </button>
                        </div>
                    </div>
                @endif

                {{-- Stocks Section --}}
                <div class="flex flex-col flex-1 min-h-0 border-b border-base-200">
                    <div
                        class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70 border-b border-base-300">
                        Stocks
                    </div>
                    <div class="flex-1 overflow-y-auto"
                        x-on:scroll.debounce.150ms="if ($el.scrollTop + $el.clientHeight >= $el.scrollHeight - 100) { $wire.loadMoreStocks() }">
                        <table class="table table-xs table-pin-rows table-zebra">
                            <thead>
                                <tr class="bg-base-200">
                                    <th>Drug / Medicine</th>
                                    <th class="text-end">Bal/Price</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($stocks as $stock)
                                    <tr class="cursor-pointer hover"
                                        wire:key="stock-{{ $stock->id }}-{{ $stock->chrgcode }}"
                                        @if ($can_add_items) @click="openStockItem(@js($stock->id), @js($stock->chrgcode), @js($stock->dmdcomb),
                                        @js($stock->dmdctr), @js($stock->loc_code), @js((string) $stock->dmdprdte), @js((string) $stock->exp_date),
                                        @js($stock->stock_bal), @js($stock->dmselprice), @js($stock->drug_concat))" @endif>
                                        <td class="text-xs">
                                            <div class="font-medium truncate max-w-[280px]"
                                                title="{{ $stock->drug_concat }}">
                                                {{ $stock->drug_concat }}
                                            </div>
                                            @if (str_contains($stock->chrgdesc, 'Consignment'))
                                                <span class="text-white badge badge-sm bg-pink"
                                                    style="background:#db2777;">
                                                    {{ $stock->chrgdesc }}
                                                </span>
                                            @else
                                                <span class="badge badge-xs badge-ghost">{{ $stock->chrgdesc }}</span>
                                            @endif
                                            @if ($stock->days_to_expiry <= 90)
                                                <span
                                                    class="badge badge-xs badge-error">{{ date('m/Y', strtotime($stock->exp_date)) }}</span>
                                            @elseif ($stock->days_to_expiry <= 180)
                                                <span
                                                    class="badge badge-xs badge-warning">{{ date('m/Y', strtotime($stock->exp_date)) }}</span>
                                            @else
                                                <span
                                                    class="badge badge-xs badge-success">{{ date('m/Y', strtotime($stock->exp_date)) }}</span>
                                            @endif

                                        </td>
                                        <td class="text-xs text-end">
                                            <div class=" font-semibold">
                                                {{ number_format($stock->stock_bal, 0) }}
                                            </div>
                                            <div>
                                                {{ number_format($stock->dmselprice, 2) }}
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4" class="text-center py-4 text-base-content/50">No stocks
                                            found</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                        @if (count($stocks) >= $stocksDisplayCount)
                            <div class="p-2 text-center">
                                <button wire:click="loadMoreStocks" class="btn btn-xs btn-ghost">Load more...</button>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Prescriptions Section --}}
                <div class="flex flex-col flex-1 min-h-0">
                    <div
                        class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70 border-b border-base-300">
                        Prescriptions
                        @if (count($active_prescription) > 0)
                            <span class="badge badge-xs badge-primary ml-1">{{ count($active_prescription) }}</span>
                        @endif
                    </div>
                    <div class="flex-1 overflow-y-auto">
                        @forelse ($active_prescription as $presc)
                            @forelse ($presc->data_active ?? [] as $presc_data)
                                <div class="flex items-center gap-2 px-3 py-2 border-b border-base-200 hover:bg-base-200/50"
                                    wire:key="rx-{{ $presc_data->id }}">
                                    <div class="flex-1 min-w-0">
                                        <div class="text-xs font-medium truncate"
                                            title="{{ $presc_data->dm->drug_concat() }}">
                                            {{ $presc_data->dm->drug_concat() }}
                                        </div>
                                        <div class="flex gap-2 text-xs text-base-content/60">
                                            <span>Qty: {{ $presc_data->qty }}</span>
                                            @switch(strtoupper($presc_data->order_type ?? ''))
                                                @case('G24')
                                                    <span class="badge badge-xs badge-error">G24</span>
                                                @break

                                                @case('OR')
                                                    <span class="badge badge-xs badge-secondary">OR</span>
                                                @break

                                                @default
                                                    <span class="badge badge-xs badge-accent">Basic</span>
                                            @endswitch
                                            @if ($presc_data->remark)
                                                <span>{{ $presc_data->remark }}</span>
                                            @endif
                                        </div>
                                    </div>
                                    @if ($can_add_items && !($opdTraining ?? false))
                                        <button class="btn btn-xs btn-ghost tooltip tooltip-left"
                                            data-tip="Search in Stocks"
                                            wire:click="searchGenericItem({{ $presc_data->id }},'{{ $presc_data->dm->drug_concat }}','{{ $presc_data->dmdcomb }}','{{ $presc_data->dmdctr }}','{{ $presc->empid }}')">
                                            <x-heroicon-o-magnifying-glass class="w-3 h-3" />
                                        </button>

                                        @if ($toecode == 'OPD' || $toecode == 'WALKN')
                                            <button class="btn btn-xs btn-primary tooltip tooltip-left"
                                                data-tip="Add Prescribed Item"
                                                x-on:click="openPreparedDialog('showPrescribedItemModal', 'openPrescribedItemModal', @js($presc_data->id), @js($presc_data->dmdcomb), @js($presc_data->dmdctr), @js($presc->empid), @js($presc_data->qty))">
                                                <x-heroicon-o-plus class="w-3 h-3" />
                                            </button>
                                        @endif

                                        <button class="btn btn-xs btn-ghost btn-error tooltip tooltip-left"
                                            data-tip="Deactivate Rx"
                                            x-on:click="openPreparedDialog('showDeactivateRxModal', 'confirmDeactivateRx', @js($presc_data->id))">
                                            <x-heroicon-o-x-mark class="w-3 h-3" />
                                        </button>
                                    @endif
                                </div>
                            @empty
                            @endforelse
                        @empty
                            <div class="py-8 text-center text-base-content/50">
                                <x-heroicon-o-clipboard-document class="w-8 h-8 mx-auto mb-2 opacity-30" />
                                No active prescriptions
                            </div>
                        @endforelse

                        {{-- Extra prescriptions from previous encounter --}}
                        @if (count($extra_prescriptions) > 0)
                            <div class="px-3 py-1 text-xs font-semibold bg-base-200">Previous Encounter</div>
                            @foreach ($extra_prescriptions as $extra)
                                @forelse ($extra->data_active ?? [] as $extra_data)
                                    <div class="flex items-center gap-2 px-3 py-2 border-b border-base-200 hover:bg-base-200/50 opacity-75"
                                        wire:key="extra-rx-{{ $extra_data->id }}">
                                        <div class="flex-1 min-w-0">
                                            <div class="text-xs font-medium truncate">
                                                {{ $extra_data->dm->drug_concat() }}
                                            </div>
                                            <div class="flex gap-2 text-xs text-base-content/60">
                                                <span>Qty: {{ $extra_data->qty }}</span>
                                            </div>
                                        </div>
                                        @if ($can_add_items)
                                            <button class="btn btn-xs btn-ghost tooltip tooltip-left"
                                                data-tip="Search in Stocks"
                                                wire:click="searchExtraGeneric({{ $extra_data->id }},'{{ explode(',', $extra_data->dm->drug_concat())[0] }}','{{ $extra_data->dmdcomb }}','{{ $extra_data->dmdctr }}','{{ $extra->empid }}')">
                                                <x-heroicon-o-magnifying-glass class="w-3 h-3" />
                                            </button>
                                        @endif
                                    </div>
                                @empty
                                @endforelse
                            @endforeach
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @unless($opdTraining ?? false)
        {{-- Add Stock Item Modal --}}
        <x-dispensing-dialog model="udddsModalOpen" title="Enable UDDDS">
            @if ($udddsModalOpen)
                @include('livewire.pharmacy.dispensing.uddds-schedule-fields')
            @endif
            <x-slot:actions>
                <button type="button" class="btn btn-ghost" x-on:click="dismissPreparedDialog(model, closeMethod)">Cancel</button>
                <button type="button" class="btn btn-primary" wire:click="saveUdddsEnrollment" wire:loading.attr="disabled" @disabled($rx_order_type !== 'BASIC')>Enable</button>
            </x-slot:actions>
        </x-dispensing-dialog>

        {{-- The browser owns the dialog's open attribute; Livewire still updates its contents. --}}
        <dialog wire:ignore.self x-ref="addStockDialog" class="modal backdrop-blur" aria-labelledby="add-stock-title"
            @cancel.prevent="if (!stockLoading) closeStockDialog()"
            x-effect="if (stockReady && !$wire.showAddItemModal) closeStockDialog()">
            <div class="modal-box">
            <h2 id="add-stock-title" class="mb-5 text-xl font-bold">Add Item</h2>
            <button type="button" class="btn btn-circle btn-sm btn-ghost absolute end-2 top-2"
                aria-label="Close" :disabled="stockLoading" @click="closeStockDialog()">×</button>

            <div x-show="stockLoading" x-cloak class="space-y-4" role="status">
                <span class="sr-only">Loading stock item</span>
                <div class="skeleton h-4 w-32"></div>
                <div class="skeleton h-16 w-full"></div>
                <div class="grid grid-cols-3 gap-4">
                    <div class="skeleton col-span-2 h-32"></div>
                    <div class="space-y-3">
                        <div class="skeleton h-12 w-full"></div>
                        <div class="skeleton h-12 w-full"></div>
                    </div>
                </div>
                <div class="skeleton h-20 w-full"></div>
            </div>
            <p x-show="stockLoadError" x-cloak role="alert" class="text-sm text-error">
                Could not load the stock item. Close this dialog and select the item again.
            </p>

            <div x-show="stockReady" x-cloak>
            <div class="space-y-4">
                <div class="text-sm font-medium text-base-content/70">
                    Selected stock item
                </div>
                @if ($item_drug_concat)
                    <div class="rounded-lg border border-base-300 bg-base-200/50 p-3 text-sm">
                        <span class="font-semibold">Drug Description:</span>
                        <span>{{ $item_drug_concat }}</span>
                    </div>
                @endif
                @if (count($matched_prescription_data) > 0)
                    <div class="rounded-lg border border-info/30 bg-info/5 p-3">
                        <div class="mb-2 text-sm font-semibold text-info">Matching prescription data found</div>
                        <div class="space-y-2">
                            @foreach ($matched_prescription_data as $rxMatch)
                                <div class="rounded border border-base-300 bg-base-100 p-2 text-sm">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="font-medium">{{ $rxMatch['source'] }}</div>
                                        <div class="flex items-center gap-2">
                                        @if (($rxMatch['order_type'] ?? '') === 'G24')
                                            <span class="badge badge-xs badge-error">G24</span>
                                        @elseif(($rxMatch['order_type'] ?? '') === 'OR')
                                            <span class="badge badge-xs badge-secondary">OR</span>
                                        @else
                                            <span class="badge badge-xs badge-accent">Basic</span>
                                            @endif
                                            <span class="badge badge-xs badge-outline">Rx #{{ $rxMatch['id'] }}</span>
                                        </div>
                                    </div>
                                    <div class="mt-1 text-xs text-base-content/70">
                                        Qty/Admin: {{ $rxMatch['qty'] }}
                                        @if ($rxMatch['schedule_text'])
                                            | Schedule: {{ $rxMatch['schedule_text'] }}
                                        @endif
                                        @if ($rxMatch['days_to_cover'])
                                            | Days: {{ $rxMatch['days_to_cover'] }}
                                        @endif
                                    </div>
                                    @if ($rxMatch['remark'] || $rxMatch['addtl_remarks'])
                                        <div class="mt-1 text-xs text-base-content/70">
                                            @if ($rxMatch['remark'])
                                                <span>{{ $rxMatch['remark'] }}</span>
                                            @endif
                                            @if ($rxMatch['addtl_remarks'])
                                                <span>{{ $rxMatch['remark'] ? ' | ' : '' }}{{ $rxMatch['addtl_remarks'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                                    @if ($rxMatch['prescribed_by'] || $rxMatch['updated_at'])
                                        <div class="mt-1 text-xs text-base-content/50">
                                            @if ($rxMatch['prescribed_by'])
                                                <span>By: {{ $rxMatch['prescribed_by'] }}</span>
                                            @endif
                                            @if ($rxMatch['updated_at'])
                                                <span>{{ $rxMatch['prescribed_by'] ? ' | ' : '' }}Updated: {{ $rxMatch['updated_at'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
                <div class="grid grid-cols-3 gap-4">
                    <div class="col-span-2" x-ref="addStockQuantity">
                        <x-mary-input label="Quantity" wire:model.live="order_qty" type="number" min="1"
                            class="input-lg text-6xl text-center font-bold h-32 pr-4" />
                    </div>
                    <div class="space-y-2">
                        <x-mary-input label="Unit Price" wire:model.live="unit_price" type="number" step="0.01" />
                        <div class="text-xl font-bold">
                            <x-mary-input label="TOTAL" type="text" value="{{ number_format(((float) ($order_qty ?: 0)) * ((float) ($unit_price ?: 0)), 2) }}" readonly /></strong>
                        </div>
                    </div>
                </div>
                <div>
                    <label class="label"><span class="label-text">Remarks</span></label>
                    <textarea wire:model="remarks" class="w-full textarea textarea-bordered" rows="2"
                        placeholder="Optional remarks..."></textarea>
                </div>
            </div>
            @include('livewire.pharmacy.dispensing.uddds-schedule-fields')
            </div>
            <div class="modal-action">
                <x-mary-button label="Cancel" @click="closeStockDialog()" x-bind:disabled="stockLoading" />
                <x-mary-button label="Add Item" icon="o-plus" class="btn-primary" wire:click="add_item" spinner
                    x-show="stockReady" x-cloak />
            </div>
            </div>
        </dialog>

        {{-- Add Prescribed Item Modal (OPD/WALKN) --}}
        <x-dispensing-dialog model="showPrescribedItemModal" title="Add Prescribed Item">
            @can('view-drug-clinical')
                @if ($showPrescribedItemModal && $rx_dmdcomb !== null && $rx_dmdctr !== null)
                    <livewire:pharmacy.drug-clinical-panel :comb="(string) $rx_dmdcomb" :ctr="(string) $rx_dmdctr" :location="(string) $location_id" :check="$clinicalCheck ?? []" :key="'rx-clinical-'.$rx_dmdcomb.'-'.$rx_dmdctr" />
                @endif
            @endcan

            <div class="space-y-4">
                <div class="grid grid-cols-1 gap-4">
                    @if ($selected_prescription_data)
                        <div class="rounded-lg border border-info/30 bg-info/5 p-3">
                            <div class="mb-2 text-sm font-semibold text-info">Selected prescription</div>
                            <div class="rounded border border-base-300 bg-base-100 p-2 text-sm">
                                <div class="flex items-center justify-between gap-2">
                                    <div class="font-medium">{{ $selected_prescription_data['source'] }}</div>
                                    <div class="flex items-center gap-2">
                                        @if (($selected_prescription_data['order_type'] ?? '') === 'G24')
                                            <span class="badge badge-xs badge-error">G24</span>
                                        @elseif(($selected_prescription_data['order_type'] ?? '') === 'OR')
                                            <span class="badge badge-xs badge-secondary">OR</span>
                                        @else
                                            <span class="badge badge-xs badge-accent">Basic</span>
                                        @endif
                                        <span class="badge badge-xs badge-outline">Rx #{{ $selected_prescription_data['id'] }}</span>
                                    </div>
                                </div>
                                <div class="mt-1 text-xs text-base-content/70">
                                    Qty/Admin: {{ $selected_prescription_data['qty'] }}
                                    @if ($selected_prescription_data['schedule_text'])
                                        | Schedule: {{ $selected_prescription_data['schedule_text'] }}
                                    @endif
                                    @if ($selected_prescription_data['days_to_cover'])
                                        | Days: {{ $selected_prescription_data['days_to_cover'] }}
                                    @endif
                                </div>
                                @if ($selected_prescription_data['remark'] || $selected_prescription_data['addtl_remarks'])
                                    <div class="mt-1 text-xs text-base-content/70">
                                        @if ($selected_prescription_data['remark'])
                                            <span>{{ $selected_prescription_data['remark'] }}</span>
                                        @endif
                                        @if ($selected_prescription_data['addtl_remarks'])
                                            <span>{{ $selected_prescription_data['remark'] ? ' | ' : '' }}{{ $selected_prescription_data['addtl_remarks'] }}</span>
                                        @endif
                                    </div>
                                @endif
                                @if ($selected_prescription_data['prescribed_by'] || $selected_prescription_data['updated_at'])
                                    <div class="mt-1 text-xs text-base-content/50">
                                        @if ($selected_prescription_data['prescribed_by'])
                                            <span>By: {{ $selected_prescription_data['prescribed_by'] }}</span>
                                        @endif
                                        @if ($selected_prescription_data['updated_at'])
                                            <span>{{ $selected_prescription_data['prescribed_by'] ? ' | ' : '' }}Updated: {{ $selected_prescription_data['updated_at'] }}</span>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endif
                    <x-mary-input label="Quantity" wire:model="order_qty" type="number" min="1"
                        class="input-lg text-4xl text-center font-bold" autofocus />
                    <div>
                        <label class="label"><span class="label-text">Fund Source</span></label>
                        @if (count($rx_available_charges) > 0)
                            <div class="space-y-1">
                                @foreach ($rx_available_charges as $avail)
                                    <label
                                        class="flex items-center justify-between p-2 rounded-lg border cursor-pointer hover:bg-base-200 transition-colors {{ $rx_charge_code === $avail->chrgcode ? 'border-primary bg-primary/5' : 'border-base-300' }}">
                                        <div class="flex items-center gap-2">
                                            <input type="radio" name="rx_charge_code"
                                                class="radio radio-sm radio-primary" wire:model="rx_charge_code"
                                                value="{{ $avail->chrgcode }}" />
                                            <span class="text-sm">{{ $avail->chrgdesc }}</span>
                                        </div>
                                        <span
                                            class="badge badge-sm badge-ghost font-semibold">{{ number_format($avail->stock_bal, 0) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @else
                            <div class="p-3 rounded-lg bg-warning/10 text-sm text-warning">
                                No stock available for this item in any fund source.
                            </div>
                        @endif
                    </div>
                    <div>
                        <label class="label"><span class="label-text">Remarks</span></label>
                        <textarea wire:model="remarks" class="w-full textarea textarea-bordered" rows="2"
                            placeholder="Optional remarks..."></textarea>
                    </div>
                </div>
            </div>
            @include('livewire.pharmacy.dispensing.uddds-schedule-fields')
            <x-slot:actions>
                <x-mary-button label="Cancel" x-on:click="dismissPreparedDialog(model, closeMethod)" />
                <x-mary-button label="Add Item" icon="o-plus" class="btn-primary" wire:click="add_prescribed_item"
                    spinner />
            </x-slot:actions>
        </x-dispensing-dialog>

        {{-- Update Qty Modal --}}
        <x-dispensing-dialog model="showUpdateQtyModal" title="Update Order Quantity">
            <div class="space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <x-mary-input label="Quantity" wire:model="order_qty" type="number" min="1"
                        class="input-lg text-4xl text-center font-bold" autofocus />
                    <div class="space-y-2">
                        <x-mary-input label="Unit Price" wire:model="unit_price" type="number" step="0.01"
                            readonly />
                        <div class="text-sm text-right">
                            Total: <strong>{{ number_format(((float) ($order_qty ?: 0)) * ((float) ($unit_price ?: 0)), 2) }}</strong>
                        </div>
                    </div>
                </div>
            </div>
            <x-slot:actions>
                <x-mary-button label="Cancel" x-on:click="dismissPreparedDialog(model, closeMethod)" />
                <x-mary-button label="Update" icon="o-check" class="btn-primary" wire:click="update_qty" spinner />
            </x-slot:actions>
        </x-dispensing-dialog>

        {{-- Return Issued Modal --}}
        <x-dispensing-dialog model="showReturnModal" title="Return Issued Item" close-method="closeReturnModal">
            <div class="space-y-4">
                <x-mary-input label="Return Quantity" wire:model="return_qty" type="number" min="1"
                    class="input-lg text-center font-bold" autofocus />
                <x-mary-input label="Unit Price" wire:model="unit_price" type="number" step="0.01" readonly />
                <div class="text-sm text-right">
                    Total Return: <strong
                        class="text-error">{{ number_format(((float) ($return_qty ?: 0)) * ((float) ($unit_price ?: 0)), 2) }}</strong>
                </div>
            </div>
            <x-slot:actions>
                <x-mary-button id="cancel-return-modal" label="Cancel" wire:click="closeReturnModal" />
                <x-mary-button label="Return Item" icon="o-arrow-uturn-left" class="btn-error"
                    x-on:click="startDispensing('return', @js($docointkey))" x-bind:disabled="processingBusy" />
            </x-slot:actions>
        </x-dispensing-dialog>

        {{-- Deactivate Prescription Modal --}}
        <x-dispensing-dialog model="showDeactivateRxModal" title="Deactivate Prescription">
            <div class="space-y-4">
                <div class="p-3 rounded-lg bg-warning/10">
                    <p class="text-sm">This will mark the prescription as inactive. Please provide a reason.</p>
                </div>
                <x-mary-input label="Reason / Remarks" wire:model="adttl_remarks" placeholder="Enter reason..." />
            </div>
            <x-slot:actions>
                <x-mary-button label="Cancel" x-on:click="dismissPreparedDialog(model, closeMethod)" />
                <x-mary-button label="Deactivate" icon="o-x-mark" class="btn-error" wire:click="deactivate_rx"
                    spinner />
            </x-slot:actions>
        </x-dispensing-dialog>

        @endunless
        {{-- Issue Confirmation Modal --}}
        <dialog wire:ignore.self x-ref="issueDialog" class="modal backdrop-blur" aria-labelledby="issue-dialog-title"
            x-on:cancel.prevent="if (!issueLoading && !processingBusy) closeIssueDialog()"
            x-effect="if (issueReady && !$wire.showIssueModal) closeIssueDialog()">
            <div class="modal-box">
            <h2 id="issue-dialog-title" class="mb-5 text-xl font-bold" tabindex="-1" autofocus>Issue Selected Items</h2>
            <button type="button" class="btn btn-circle btn-sm btn-ghost absolute end-2 top-2"
                aria-label="Close" x-bind:disabled="issueLoading || processingBusy" x-on:click="closeIssueDialog()">×</button>
            <div x-show="issueLoading" x-cloak class="space-y-4" role="status">
                <span class="sr-only">Loading issue options</span>
                <div class="skeleton h-11 w-full"></div>
                <div class="skeleton h-4 w-12"></div>
                <div class="skeleton h-32 w-full"></div>
                <div class="skeleton h-10 w-full"></div>
            </div>
            <p x-show="issueLoadError" x-cloak role="alert" class="text-sm text-error">
                Could not load the issue options. Close this dialog and try again.
            </p>
            <div x-show="issueReady" x-cloak class="space-y-4">
                <div class="p-3 rounded-lg bg-info/10">
                    <p class="text-sm">Issue all charged items to the patient.</p>
                </div>

                @if ($this->isMghTransaction())
                    <div class="flex items-start gap-2 p-3 rounded-lg bg-warning/10 text-warning-content">
                        <x-heroicon-o-information-circle class="w-5 h-5 mt-0.5 flex-shrink-0" />
                        <div class="text-sm">
                            <div class="font-semibold">Take Home / MGH</div>
                            Selected items will be issued as MGH and recorded under Walk-In.
                        </div>
                    </div>
                @elseif ($toecode == 'ADM' || $toecode == 'OPDAD' || $toecode == 'ERADM')
                    <div class="text-sm">
                        Accommodation: <strong>{{ $this->getAccommodationLabel() }}</strong>
                        <p>The transaction type follows the encounter accommodation recorded in registration.</p>
                    </div>
                @else
                    {{-- OPD/ER/WALKN: Tag selection --}}
                    <div class="space-y-3">
                        <label class="label font-bold"><span class="label-text">TAG</span></label>
                        <div class="grid grid-cols-3 gap-2">
                            @foreach (['pay' => 'Pay', 'ems' => 'EMS', 'konsulta' => 'Konsulta', 'wholesale' => 'Wholesale', 'caf' => 'CAF', 'maip' => 'MAIP', 'is_ris' => 'RIS', 'pcso' => 'PCSO', 'phic' => 'PHIC'] as $key => $label)
                                <label
                                    class="flex items-center gap-2 p-2 rounded-lg border border-base-300 cursor-pointer hover:bg-base-200 transition-colors"
                                    :class="{ 'border-primary bg-primary/5': $wire.{{ $key }} }">
                                    <input type="radio" name="issue_tag" class="radio radio-sm radio-primary"
                                        wire:click="selectIssueTag('{{ $key }}')"
                                        @checked($$key ?? false) />
                                    <span class="text-sm">{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>

                        @if ($toecode != 'ER')
                            <div>
                                <label for="issue-department" class="label font-bold">
                                    <span class="label-text">{{ $toecode === 'OPD' ? 'OPD clinic' : 'Department' }}</span>
                                </label>
                                <select id="issue-department" wire:model="deptcode" class="w-full select select-bordered"
                                    data-opd-action="department" @if ($toecode === 'OPD') aria-describedby="issue-clinic-help" @endif>
                                    <option value="">{{ $toecode === 'OPD' ? 'Select OPD clinic…' : 'Select department…' }}</option>
                                    @foreach ($departments as $dept)
                                        <option value="{{ $dept->deptcode }}">{{ $dept->deptname }}</option>
                                    @endforeach
                                </select>
                                @if ($toecode === 'OPD')
                                    <p id="issue-clinic-help" class="mt-1 text-sm text-base-content/70">
                                        {{ $prescriptionClinicCode ? 'Prefilled from the prescription’s OPD visit.' : 'Choose the clinic that prescribed the selected medication.' }}
                                    </p>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
            </div>
            <div class="modal-action">
                <x-mary-button label="Cancel" x-on:click="closeIssueDialog()" x-bind:disabled="issueLoading || processingBusy" />
                <x-mary-button label="Confirm Issue" icon="o-paper-airplane" class="btn-success" data-opd-action="confirm-issue"
                    x-show="issueReady" x-cloak x-on:click="startDispensing('issue')" x-bind:disabled="!issueReady || processingBusy" />
            </div>
            </div>
        </dialog>

        @unless($opdTraining ?? false)
        {{-- Summary Modal --}}
        <x-dispensing-dialog model="showSummaryModal" title="Summary of Issued Drugs and Meds" box-class="max-w-3xl">
            <table class="table table-xs">
                <thead>
                    <tr class="bg-base-200">
                        <th>Item Description</th>
                        <th class="text-right">Qty Issued</th>
                        <th>Time of Last Issuance</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($summaries as $sum)
                        <tr class="hover">
                            <td class="text-xs">{{ $sum->drug_concat }}</td>
                            <td class="text-xs text-right font-semibold">{{ $sum->qty_issued }}</td>
                            <td class="text-xs">{{ $sum->last_issue }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center py-4 text-base-content/50">No issued items</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
            <x-slot:actions>
                <x-mary-button label="Close" x-on:click="dismissPreparedDialog(model, closeMethod)" />
            </x-slot:actions>
        </x-dispensing-dialog>

        {{-- Prescription List Modal (All including inactive) --}}
        <x-dispensing-dialog model="showPrescriptionListModal" title="All Prescriptions" box-class="max-w-4xl">
            <table class="table table-xs">
                <thead>
                    <tr class="bg-base-200">
                        <th>Date</th>
                        <th>Drug / Medicine</th>
                        <th class="text-center">Type</th>
                        <th>Remark</th>
                        <th>Physician</th>
                        <th class="text-center">Status</th>
                        <th class="w-10"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($active_prescription_all as $presc_all)
                        @forelse ($presc_all->data ?? [] as $presc_all_data)
                            <tr class="hover" wire:key="rx-all-{{ $presc_all_data->id }}">
                                <td class="text-xs">
                                    {{ date('Y-m-d', strtotime($presc_all_data->updated_at)) }}
                                    {{ date('h:i A', strtotime($presc_all_data->updated_at)) }}
                                </td>
                                <td class="text-xs cursor-pointer"
                                    @if ($presc_all_data->stat == 'A') @if ($toecode == 'OPD' || $toecode == 'WALKN')
                                    x-on:click="openPreparedDialog('showPrescribedItemModal', 'openPrescribedItemFromAll', @js($presc_all_data->id), @js($presc_all_data->dmdcomb), @js($presc_all_data->dmdctr), @js($presc_all->empid), @js($presc_all_data->qty))"
                                    @else
                                    wire:click="searchGenericFromAll({{ $presc_all_data->id }},'{{ explode(',', $presc_all_data->dm->drug_concat())[0] }}','{{ $presc_all_data->dmdcomb }}','{{ $presc_all_data->dmdctr }}','{{ $presc_all->empid }}')" @endif
                                    @endif>
                                    {{ $presc_all_data->dm->drug_concat() }}
                                </td>
                                <td class="text-xs text-center">
                                    @switch(strtoupper($presc_all_data->order_type ?? ''))
                                        @case('G24')
                                            <span class="badge badge-xs badge-error">G24 ({{ $presc_all_data->qty }})</span>
                                        @break

                                        @case('OR')
                                            <span class="badge badge-xs badge-secondary">OR
                                                ({{ $presc_all_data->qty }})
                                            </span>
                                        @break

                                        @default
                                            <span class="badge badge-xs badge-accent">{{ $presc_all_data->qty }}</span>
                                    @endswitch
                                </td>
                                <td class="text-xs">{{ $presc_all_data->remark }}</td>
                                <td class="text-xs">
                                    {{ $presc_all_data->employee ? $presc_all_data->employee->fullname : '' }}</td>
                                <td class="text-xs text-center">
                                    @if ($presc_all_data->stat == 'A' && !$presc_all_data->archive && $presc_all_data->archive != 1)
                                        <span class="badge badge-xs badge-primary">A</span>
                                    @else
                                        @if ($presc_all_data->archive && $presc_all_data->archive == 1)
                                            <span class="badge badge-xs badge-error uppercase">Dicontinued</span>
                                        @else
                                            <span class="badge badge-xs badge-warning">{{ $presc_all_data->stat }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    @if (!$presc_all_data->archive && $presc_all_data->archive != 1)
                                        @if ($presc_all_data->stat == 'A')
                                            <button class="btn btn-xs btn-ghost btn-error tooltip tooltip-left"
                                                data-tip="Deactivate"
                                                x-on:click="openPreparedDialog('showDeactivateRxModal', 'confirmDeactivatePrescription', @js($presc_all_data->id), @js($presc_all_data->dmdcomb), @js($presc_all_data->dmdctr), @js($presc_all->empid))">
                                                <x-heroicon-o-x-mark class="w-3 h-3" />
                                            </button>
                                        @else
                                            <button class="btn btn-xs btn-ghost btn-success tooltip tooltip-left"
                                                        data-tip="Reorder"
                                                        wire:click="reactivate_rx({{ $presc_all_data->id }})">
                                                <x-heroicon-o-check class="w-3 h-3" />
                                            </button>
                                        @endif
                                    @endif
                                </td>

                            </tr>
                        @empty
                        @endforelse
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-4 text-base-content/50">No prescriptions found
                            </td>
                        </tr>
                    @endforelse

                    {{-- Extra prescriptions from previous encounter --}}
                    @if (count($extra_prescriptions_all) > 0)
                        <tr>
                            <td colspan="7" class="font-semibold bg-base-200">Previous Encounter</td>
                        </tr>
                        @foreach ($extra_prescriptions_all as $extra_all)
                            @forelse ($extra_all->data ?? [] as $extra_all_data)
                                <tr class="hover opacity-75" wire:key="rx-extra-all-{{ $extra_all_data->id }}">
                                    <td class="text-xs">
                                        {{ date('Y-m-d h:i A', strtotime($extra_all_data->updated_at)) }}
                                    </td>
                                    <td class="text-xs cursor-pointer"
                                        @if ($extra_all_data->stat == 'A') wire:click="$wire.$set('rx_id', {{ $extra_all_data->id }});
                                                                                        $wire.$set('generic', '{{ explode(',', $extra_all_data->dm->drug_concat())[0] }}');
                                                                                        $wire.$set('rx_dmdcomb', '{{ $extra_all_data->dmdcomb }}');
                                                                                        $wire.$set('rx_dmdctr', '{{ $extra_all_data->dmdctr }}');
                                                                                        $wire.$set('empid', '{{ $extra_all->empid }}')" @endif>
                                        {{ $extra_all_data->dm->drug_concat() }}
                                    </td>
                                    <td class="text-xs text-center">
                                        @switch(strtoupper($extra_all_data->order_type ?? ''))
                                            @case('G24')
                                                <span class="badge badge-xs badge-error">G24
                                                    ({{ $extra_all_data->qty }})
                                                </span>
                                            @break

                                            @case('OR')
                                                <span class="badge badge-xs badge-secondary">OR
                                                    ({{ $extra_all_data->qty }})
                                                </span>
                                            @break

                                            @default
                                                <span class="badge badge-xs badge-accent">{{ $extra_all_data->qty }}</span>
                                        @endswitch
                                    </td>
                                    <td class="text-xs">{{ $extra_all_data->remark }}</td>
                                    <td class="text-xs">
                                        {{ $extra_all->employee ? $extra_all->employee->fullname : '' }}</td>
                                    <td class="text-xs text-center">
                                        @if ($extra_all_data->stat == 'A' && !$extra_all_data->archive && $extra_all_data->archive != 1)
                                            <span class="badge badge-xs badge-primary">A</span>
                                        @else
                                            @if ($extra_all_data->archive && $extra_all_data->archive == 1)
                                                <span class="badge badge-xs badge-error uppercase">Dicontinued</span>
                                            @else
                                                <span class="badge badge-xs badge-warning">{{ $extra_all_data->stat }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td>
                                        @if (!$extra_all_data->archive && $extra_all_data->archive != 1)
                                            @if ($extra_all_data->stat == 'A')
                                                <button class="btn btn-xs btn-ghost btn-error tooltip tooltip-left"
                                                    data-tip="Deactivate"
                                                    x-on:click="openPreparedDialog('showDeactivateRxModal', 'confirmDeactivatePrescription', @js($extra_all_data->id), @js($extra_all_data->dmdcomb), @js($extra_all_data->dmdctr), @js($extra_all->empid))">
                                                    <x-heroicon-o-x-mark class="w-3 h-3" />
                                                </button>
                                            @else
                                                <button class="btn btn-xs btn-ghost btn-success tooltip tooltip-left"
                                                        data-tip="Reorder"
                                                        wire:click="reactivate_rx({{ $extra_all_data->id }})">
                                                    <x-heroicon-o-check class="w-3 h-3" />
                                                </button>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @empty
                            @endforelse
                        @endforeach
                    @endif
                </tbody>
            </table>
            <x-slot:actions>
                <x-mary-button label="Close" x-on:click="dismissPreparedDialog(model, closeMethod)" />
            </x-slot:actions>
        </x-dispensing-dialog>
        @endunless
    @endif {{-- End: @if (!$hasEncounter) --}}

    @unless($opdTraining ?? false)
    {{-- Encounter / Prescription Selector Modal --}}
    <x-dispensing-dialog model="showEncounterSelectorModal" title="Browse Encounters & Rx/Orders" box-class="max-w-5xl" drawer>
        @php
            $encounterBrowserLoadingTargets = 'switchSelectorMode,selectorSearchPatients,selectorSelectPatient,selectorClearPatient,selectEncounterPrescriptions,encounter_area_filter,encounter_detail_tab,setRxBrowseArea,setRxBrowseTagFilter,loadRxBrowseResults,rx_browse_search,rx_browse_date,rx_browse_wardcode';
        @endphp
        <div class="relative min-h-40">
            <div wire:loading.flex wire:target="{{ $encounterBrowserLoadingTargets }}"
                class="absolute inset-0 z-20 flex-col items-center justify-center gap-3 rounded-lg bg-base-100/90"
                style="display: none;" role="status" aria-live="polite" aria-atomic="true">
                <span class="loading loading-spinner loading-md text-primary motion-reduce:animate-none"
                    aria-hidden="true"></span>
                <span class="text-sm font-medium text-base-content">Loading encounters &amp; orders...</span>
            </div>
            <div class="space-y-4">
            {{-- Mode Switcher --}}
            <div class="flex items-center justify-between">
                <div class="flex gap-1 p-1 rounded-lg bg-base-200">
                    <button class="btn btn-sm {{ $selector_mode === 'patient' ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="switchSelectorMode('patient')">
                        <x-heroicon-o-user class="w-4 h-4" /> Patient Encounters
                    </button>
                    <button class="btn btn-sm {{ $selector_mode === 'rx_orders' ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="switchSelectorMode('rx_orders')">
                        <x-heroicon-o-clipboard-document-list class="w-4 h-4" /> Rx/Orders
                    </button>
                </div>
            </div>

            @if ($selector_mode === 'patient')
                {{-- ═══════════ PATIENT ENCOUNTERS MODE ═══════════ --}}
                {{-- Patient Search Bar --}}
                <div class="p-3 rounded-lg border border-base-300 bg-base-200/30">
                    @if ($selector_selected_hpercode)
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="flex items-center justify-center w-8 h-8 rounded-full bg-primary/10">
                                    <x-heroicon-o-user class="w-4 h-4 text-primary" />
                                </div>
                                <div>
                                    <div class="font-semibold text-sm">{{ $selector_patient_name }}</div>
                                    <div class="text-xs text-base-content/60">{{ $selector_selected_hpercode }}</div>
                                </div>
                            </div>
                            <x-mary-button label="Change Patient" icon="o-arrows-right-left" class="btn-sm btn-ghost"
                                wire:click="selectorClearPatient" />
                        </div>
                    @else
                        <div class="space-y-2">
                            <div class="text-xs font-semibold text-base-content/70">Search Patient</div>
                            <form class="flex flex-wrap gap-2" wire:submit="selectorSearchPatients">
                                <x-mary-input wire:model="selector_search_hpercode" placeholder="Hospital #"
                                    aria-label="Hospital number" enterkeyhint="search" class="input-sm flex-1" />
                                <x-mary-input wire:model="selector_search_lastname" placeholder="Last Name"
                                    class="input-sm flex-1" />
                                <x-mary-input wire:model="selector_search_firstname" placeholder="First Name"
                                    class="input-sm flex-1" />
                                <x-mary-button label="Search" icon="o-magnifying-glass" class="btn-sm btn-primary"
                                    type="submit" spinner="selectorSearchPatients" />
                            </form>
                            @if (count($selector_patient_results) > 0)
                                <div class="flex items-center gap-2 pt-2 text-sm font-semibold" role="status">
                                    <span class="badge badge-primary">{{ count($selector_patient_results) }}</span>
                                    {{ count($selector_patient_results) === 1 ? 'Patient found' : 'Patients found' }}
                                </div>
                                <div class="max-h-60 space-y-2 overflow-y-auto" wire:loading.class="opacity-50" wire:target="selectorSearchPatients">
                                    @foreach ($selector_patient_results as $selectorPat)
                                        <button type="button" wire:key="sel-pat-{{ $selectorPat->hpercode }}"
                                            class="flex w-full items-center justify-between gap-3 rounded-lg border border-l-4 border-primary bg-base-100 px-4 py-3 text-left text-sm hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
                                            wire:click="selectorSelectPatient('{{ $selectorPat->hpercode }}')">
                                            <span>
                                                <strong class="block">{{ $selectorPat->patlast }},
                                                    {{ $selectorPat->patfirst }} {{ $selectorPat->patmiddle }}</strong>
                                                <span class="text-xs text-base-content/80">Hospital # {{ $selectorPat->hpercode }}</span>
                                            </span>
                                            <span class="text-xs font-semibold text-primary">View encounters &rarr;</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                @if ($selector_selected_hpercode)
                    {{-- Area Filter Tabs --}}
                    <div class="flex gap-2">
                        @foreach (['all' => 'All', 'ward' => 'Ward (Admitted)', 'er' => 'ER', 'opd' => 'OPD'] as $filterKey => $filterLabel)
                            <button
                                class="btn btn-sm {{ $encounter_area_filter === $filterKey ? 'btn-primary' : 'btn-ghost' }}"
                                wire:click="$set('encounter_area_filter', '{{ $filterKey }}')">
                                {{ $filterLabel }}
                            </button>
                        @endforeach
                        <x-mary-button label="Walk-In" icon="o-arrow-right-circle" wire:click="initiateWalkIn"
                            spinner="initiateWalkIn" class="btn-error btn-sm" />
                    </div>

                    <div class="grid grid-cols-5 gap-4 min-h-[400px]">
                        {{-- Left: Encounter List --}}
                        <div class="col-span-2 border rounded-lg border-base-300 overflow-hidden flex flex-col">
                            <div
                                class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide bg-base-200 text-base-content/70 border-b border-base-300">
                                Encounters
                            </div>
                            <div class="flex-1 overflow-y-auto">
                                @forelse ($patient_encounters as $enc)
                                    <div wire:key="enc-sel-{{ md5($enc->enccode) }}"
                                        class="px-3 py-2 border-b border-base-200 cursor-pointer hover:bg-base-200/50 transition-colors {{ $selected_encounter_code === $enc->enccode ? 'bg-primary/10 border-l-4 border-l-primary' : '' }}"
                                        wire:click="selectEncounterPrescriptions('{{ $enc->enccode }}')">
                                        <div class="flex items-center justify-between">
                                            <span
                                                class="badge badge-xs {{ match ($enc->toecode) {'ADM', 'OPDAD', 'ERADM' => 'badge-info','ER' => 'badge-error','OPD' => 'badge-success',default => 'badge-ghost'} }}">
                                                {{ $enc->toecode }}
                                            </span>
                                            <div class="flex gap-1">
                                                @if ($enc->active_rx_count > 0)
                                                    <span
                                                        class="badge badge-xs badge-primary">{{ $enc->active_rx_count }}
                                                        Rx</span>
                                                @else
                                                    <span class="badge badge-xs badge-ghost">0 Rx</span>
                                                @endif
                                                @if ($enc->order_count > 0)
                                                    <span class="badge badge-xs badge-info">{{ $enc->order_count }}
                                                        Ord</span>
                                                @endif
                                            </div>
                                        </div>
                                        <div class="text-xs mt-1">
                                            {{ date('M d, Y h:i A', strtotime($enc->encdate)) }}
                                        </div>
                                        @if ($enc->wardname)
                                            <div class="text-xs text-base-content/60">{{ $enc->wardname }} -
                                                {{ $enc->rmname }}</div>
                                        @endif
                                        @if ($enc->diagtext)
                                            <div class="text-xs text-base-content/50 truncate"
                                                title="{{ $enc->diagtext }}">Dx:
                                                {{ Illuminate\Support\Str::limit($enc->diagtext, 50) }}</div>
                                        @endif
                                        @if ($enc->billstat == '02' || $enc->billstat == '03')
                                            <span class="badge badge-xs badge-error mt-1">Final Bill</span>
                                        @endif
                                    </div>
                                @empty
                                    <div class="py-8 text-center text-base-content/50">
                                        <x-heroicon-o-folder-open class="w-8 h-8 mx-auto mb-2 opacity-30" />
                                        No encounters found
                                    </div>
                                @endforelse
                            </div>
                        </div>

                        {{-- Right: Prescriptions & Orders for Selected Encounter --}}
                        <div class="col-span-3 border rounded-lg border-base-300 overflow-hidden flex flex-col">
                            <div
                                class="px-3 py-1.5 bg-base-200 border-b border-base-300 flex items-center justify-between">
                                @if ($selected_encounter_code)
                                    <div class="flex gap-1">
                                        <button
                                            class="btn btn-xs {{ $encounter_detail_tab === 'prescriptions' ? 'btn-primary' : 'btn-ghost' }}"
                                            wire:click="$set('encounter_detail_tab', 'prescriptions')">
                                            Prescriptions
                                            <span
                                                class="badge badge-xs {{ $encounter_detail_tab === 'prescriptions' ? 'badge-primary-content' : 'badge-ghost' }}">{{ collect($selected_encounter_prescriptions)->sum(fn($p) => count($p->data_active ?? [])) }}</span>
                                        </button>
                                        <button
                                            class="btn btn-xs {{ $encounter_detail_tab === 'orders' ? 'btn-primary' : 'btn-ghost' }}"
                                            wire:click="$set('encounter_detail_tab', 'orders')">
                                            Orders
                                            <span
                                                class="badge badge-xs {{ $encounter_detail_tab === 'orders' ? 'badge-primary-content' : 'badge-ghost' }}">{{ count($selected_encounter_orders) }}</span>
                                        </button>
                                    </div>
                                    <button class="btn btn-xs btn-accent tooltip tooltip-left"
                                        data-tip="Open this Encounter"
                                        wire:click="navigateToEncounter('{{ $selected_encounter_code }}')">
                                        <x-heroicon-o-arrow-top-right-on-square class="w-3 h-3" /> Go to Encounter
                                    </button>
                                @else
                                    <span class="text-xs font-semibold uppercase tracking-wide text-base-content/70">
                                        Prescriptions & Orders
                                    </span>
                                @endif
                            </div>
                            <div class="flex-1 overflow-y-auto">
                                @if ($selected_encounter_code)
                                    @if ($encounter_detail_tab === 'prescriptions')
                                        {{-- Prescriptions Tab --}}
                                        <table class="table table-xs table-pin-rows">
                                            <thead>
                                                <tr class="bg-base-200">
                                                    <th>Drug / Medicine</th>
                                                    <th class="text-center">Type</th>
                                                    <th class="text-center">Qty</th>
                                                    <th class="text-center">Status</th>
                                                    <th class="w-10"></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @php $hasActiveRx = false; @endphp
                                                @forelse ($selected_encounter_prescriptions as $selPresc)
                                                    @forelse ($selPresc->data_active ?? [] as $selData)
                                                        @php $hasActiveRx = true; @endphp
                                                        <tr class="hover" wire:key="enc-rx-{{ $selData->id }}">
                                                            <td class="text-xs font-medium max-w-[220px] truncate"
                                                                title="{{ $selData->dm->drug_concat() }}">
                                                                {{ $selData->dm->drug_concat() }}
                                                                @if ($selData->remark)
                                                                    <br><span
                                                                        class="text-base-content/50">{{ $selData->remark }}</span>
                                                                @endif
                                                            </td>
                                                            <td class="text-xs text-center">
                                                                @switch(strtoupper($selData->order_type ?? ''))
                                                                    @case('G24')
                                                                        <span class="badge badge-xs badge-error">G24</span>
                                                                    @break

                                                                    @case('OR')
                                                                        <span class="badge badge-xs badge-secondary">OR</span>
                                                                    @break

                                                                    @default
                                                                        <span class="badge badge-xs badge-accent">Basic</span>
                                                                @endswitch
                                                            </td>
                                                            <td class="text-xs text-center font-semibold">
                                                                {{ $selData->qty }}</td>
                                                            <td class="text-xs text-center">
                                                                <span
                                                                    class="badge badge-xs badge-primary">Active</span>
                                                            </td>
                                                            <td>
                                                                @if ($hasEncounter && $can_add_items)
                                                                    <button
                                                                        class="btn btn-xs btn-ghost tooltip tooltip-left"
                                                                        data-tip="Search in Stocks"
                                                                        wire:click="searchGenericItem({{ $selData->id }},'{{ $selData->dm->drug_concat }}','{{ $selData->dmdcomb }}','{{ $selData->dmdctr }}','{{ $selPresc->empid }}')">
                                                                        <x-heroicon-o-magnifying-glass class="w-3 h-3" />
                                                                    </button>
                                                                    <button
                                                                        class="btn btn-xs btn-primary tooltip tooltip-left"
                                                                        data-tip="Add to Current Encounter"
                                                                        @if (in_array($toecode, ['OPD', 'WALKN'], true))
                                                                            x-on:click="openPreparedDialog('showPrescribedItemModal', 'addPrescriptionFromEncounter', @js($selData->id), @js($selData->dmdcomb), @js($selData->dmdctr), @js($selPresc->empid), @js($selData->qty))"
                                                                        @else
                                                                            wire:click="addPrescriptionFromEncounter({{ $selData->id }}, '{{ $selData->dmdcomb }}', '{{ $selData->dmdctr }}', '{{ $selPresc->empid }}', '{{ $selData->qty }}')"
                                                                        @endif>
                                                                        <x-heroicon-o-plus class="w-3 h-3" />
                                                                    </button>
                                                                @endif
                                                            </td>
                                                        </tr>
                                                    @empty
                                                    @endforelse
                                                @empty
                                                @endforelse

                                                @if (!$hasActiveRx)
                                                    <tr>
                                                        <td colspan="5"
                                                            class="text-center py-4 text-base-content/50">
                                                            No active prescriptions for this encounter
                                                        </td>
                                                    </tr>
                                                @endif
                                            </tbody>
                                        </table>
                                    @else
                                        {{-- Orders Tab --}}
                                        <table class="table table-xs table-pin-rows">
                                            <thead>
                                                <tr class="bg-base-200">
                                                    <th class="text-center">Status</th>
                                                    <th>Drug / Medicine</th>
                                                    <th class="text-center">Qty</th>
                                                    <th class="text-right">Amount</th>
                                                    <th>Remarks</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @forelse ($selected_encounter_orders as $selOrder)
                                                    <tr class="hover"
                                                        wire:key="enc-ord-{{ $selOrder->docointkey }}">
                                                        <td class="text-xs text-center">
                                                            @if ($selOrder->pcchrgcod)
                                                                <span
                                                                    class="text-[10px] text-primary">{{ $selOrder->pcchrgcod }}</span><br>
                                                            @endif
                                                            @if ($selOrder->estatus == 'U' && !$selOrder->pcchrgcod)
                                                                <span
                                                                    class="badge badge-xs badge-warning">Pending</span>
                                                            @elseif ($selOrder->estatus == 'P' && $selOrder->pcchrgcod)
                                                                <span class="badge badge-xs badge-info">Charged</span>
                                                            @elseif ($selOrder->estatus == 'S')
                                                                <span
                                                                    class="badge badge-xs badge-success">Issued</span>
                                                                @if ($selOrder->tx_type)
                                                                    <span
                                                                        class="badge badge-xs badge-ghost">{{ strtoupper($selOrder->tx_type) }}</span>
                                                                @endif
                                                            @endif
                                                        </td>
                                                        <td class="text-xs font-medium max-w-[200px] truncate"
                                                            title="{{ $selOrder->drug_concat }}">
                                                            {{ $selOrder->drug_concat }}
                                                            @if ($selOrder->prescription_data_id)
                                                                <x-heroicon-s-document-check
                                                                    class="inline w-3 h-3 text-primary" />
                                                            @endif
                                                            @if (!empty($selOrder->original_enccode))
                                                                <span class="badge badge-xs badge-warning align-middle ml-1 gap-1" title="Take Home / MGH">
                                                                    <x-heroicon-o-home class="w-3 h-3" />
                                                                    MGH
                                                                </span>
                                                            @endif
                                                            <br><span
                                                                class="badge badge-xs badge-ghost">{{ $selOrder->chrgdesc }}</span>
                                                        </td>
                                                        <td class="text-xs text-center font-semibold">
                                                            @if ($selOrder->estatus == 'S')
                                                                {{ number_format($selOrder->qtyissued, 0) }}
                                                            @else
                                                                {{ number_format($selOrder->pchrgqty, 0) }}
                                                            @endif
                                                        </td>
                                                        <td class="text-xs text-right">
                                                            {{ number_format($selOrder->pcchrgamt, 2) }}</td>
                                                        <td class="text-xs max-w-[100px] truncate"
                                                            title="{{ $selOrder->remarks }}">
                                                            {{ $selOrder->remarks }}</td>
                                                    </tr>
                                                @empty
                                                    <tr>
                                                        <td colspan="5"
                                                            class="text-center py-4 text-base-content/50">
                                                            No orders found for this encounter
                                                        </td>
                                                    </tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    @endif
                                @else
                                    <div class="py-8 text-center text-base-content/50">
                                        <x-heroicon-o-arrow-left class="w-8 h-8 mx-auto mb-2 opacity-30" />
                                        Select an encounter to view its prescriptions and orders
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @elseif (count($selector_patient_results) === 0)
                    <div
                        class="py-12 text-center text-base-content/50 min-h-[300px] flex flex-col items-center justify-center">
                        <x-heroicon-o-magnifying-glass class="w-10 h-10 mx-auto mb-3 opacity-30" />
                        <p class="text-sm">Search for a patient above to view their encounters and prescriptions</p>
                    </div>
                @endif
            @else
                {{-- ═══════════ RX/ORDERS BROWSING MODE ═══════════ --}}

                {{-- Area Tabs --}}
                <div class="flex justify-center gap-2">
                    <button class="btn btn-sm {{ $rx_browse_area === 'ward' ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="setRxBrowseArea('ward')">
                        <x-heroicon-o-building-office-2 class="w-4 h-4" /> Wards
                    </button>
                    <button class="btn btn-sm {{ $rx_browse_area === 'opd' ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="setRxBrowseArea('opd')">
                        <x-heroicon-o-user-group class="w-4 h-4" /> Out Patient Department
                    </button>
                    <button class="btn btn-sm {{ $rx_browse_area === 'er' ? 'btn-primary' : 'btn-ghost' }}"
                        wire:click="setRxBrowseArea('er')">
                        <x-heroicon-o-heart class="w-4 h-4" /> Emergency Room
                    </button>
                </div>

                {{-- Filters Row --}}
                <div class="grid grid-cols-3 gap-3 p-3 rounded-lg border border-base-300 bg-base-200/30">
                    {{-- Rx Tag Filter --}}
                    <div>
                        <div class="text-xs font-semibold text-base-content/70 mb-1">Rx Tag</div>
                        <div class="flex gap-1 flex-wrap">
                            <button wire:click="setRxBrowseTagFilter('all')"
                                class="btn btn-xs {{ $rx_browse_tag_filter === 'all' ? 'btn-primary' : 'btn-ghost' }}">All</button>
                            <button wire:click="setRxBrowseTagFilter('basic')"
                                class="btn btn-xs {{ $rx_browse_tag_filter === 'basic' ? 'btn-accent' : 'btn-ghost' }}">BASIC</button>
                            <button wire:click="setRxBrowseTagFilter('g24')"
                                class="btn btn-xs {{ $rx_browse_tag_filter === 'g24' ? 'btn-error' : 'btn-ghost' }}">G24</button>
                            <button wire:click="setRxBrowseTagFilter('or')"
                                class="btn btn-xs {{ $rx_browse_tag_filter === 'or' ? 'btn-secondary' : 'btn-ghost' }}">OR</button>
                        </div>
                    </div>
                    {{-- Patient Search --}}
                    <div>
                        <div class="text-xs font-semibold text-base-content/70 mb-1">Patient</div>
                        <x-mary-input wire:model.live.debounce.300ms="rx_browse_search" icon="o-magnifying-glass"
                            placeholder="Search patient..." class="input-sm" />
                    </div>
                    {{-- Date / Ward Filter --}}
                    <div>
                        @if ($rx_browse_area === 'ward')
                            <div class="text-xs font-semibold text-base-content/70 mb-1">Ward</div>
                            <select wire:model.live="rx_browse_wardcode"
                                class="select select-sm select-bordered w-full">
                                <option value="">All Wards</option>
                                @foreach (\App\Models\Hospital\Ward::where('wardstat', 'A')->orderBy('wardname')->get() as $ward)
                                    <option value="{{ $ward->wardcode }}">{{ $ward->wardname }}</option>
                                @endforeach
                            </select>
                        @else
                            <div class="text-xs font-semibold text-base-content/70 mb-1">Date</div>
                            <x-mary-input type="date" wire:model.live="rx_browse_date" :max="date('Y-m-d')"
                                class="input-sm" />
                        @endif
                    </div>
                </div>

                {{-- Results Table --}}
                <div class="overflow-y-auto max-h-[400px] border rounded-lg border-base-300">
                    <table class="table table-xs table-pin-rows table-zebra">
                        <thead>
                            <tr class="bg-base-200">
                                <th class="w-8">#</th>
                                <th>Date</th>
                                <th>Patient Name</th>
                                <th>Department</th>
                                <th>Classification</th>
                                <th>Rx Tag</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php $rxRowNum = 0; @endphp
                            @forelse ($rx_browse_results as $rx)
                                @php
                                    // Rx Tag filter
                                    if ($rx_browse_tag_filter === 'basic') {
                                        $showRow = $rx->basic > 0;
                                    } elseif ($rx_browse_tag_filter === 'g24') {
                                        $showRow = $rx->g24 > 0;
                                    } elseif ($rx_browse_tag_filter === 'or') {
                                        $showRow = $rx->or > 0;
                                    } else {
                                        $showRow = true;
                                    }

                                    // Search filter
                                    if ($rx_browse_search && $showRow) {
                                        $s = strtolower($rx_browse_search);
                                        $name = strtolower(
                                            $rx->patlast .
                                                ' ' .
                                                $rx->patfirst .
                                                ' ' .
                                                $rx->patmiddle,
                                        );
                                        $showRow =
                                            str_contains($name, $s) ||
                                            str_contains(strtolower($rx->hpercode), $s);
                                    }
                                @endphp

                                @if ($showRow)
                                    @php $rxRowNum++; @endphp
                                    <tr wire:key="rxb-{{ md5($rx->enccode) }}"
                                        wire:click="rxBrowseSelectEncounter('{{ $rx->enccode }}')"
                                        class="cursor-pointer hover">
                                        <td class="text-xs">{{ $rxRowNum }}</td>
                                        <td class="text-xs whitespace-nowrap">
                                            @if ($rx_browse_area === 'opd')
                                                {{ \Carbon\Carbon::parse($rx->opddate)->format('Y/m/d') }}
                                                <br><span
                                                    class="text-base-content/50">{{ \Carbon\Carbon::parse($rx->opdtime)->format('g:i A') }}</span>
                                            @elseif ($rx_browse_area === 'ward')
                                                {{ $rx->admdate ? \Carbon\Carbon::parse($rx->admdate)->format('Y/m/d') : '---' }}
                                            @elseif ($rx_browse_area === 'er')
                                                {{ \Carbon\Carbon::parse($rx->erdate)->format('Y/m/d') }}
                                                <br><span
                                                    class="text-base-content/50">{{ \Carbon\Carbon::parse($rx->ertime)->format('g:i A') }}</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap">
                                            <div class="text-xs font-medium">
                                                {{ strtoupper($rx->patlast) }}, {{ strtoupper($rx->patfirst) }}
                                                {{ strtoupper($rx->patsuffix ?? '') }}
                                                {{ strtoupper($rx->patmiddle) }}
                                            </div>
                                            <span class="badge badge-ghost badge-xs">{{ $rx->hpercode }}</span>
                                        </td>
                                        <td class="text-xs whitespace-nowrap">
                                            @if ($rx_browse_area === 'opd')
                                                Out Patient Department
                                                @if ($rx->tsdesc)
                                                    <br><span class="text-base-content/50">{{ $rx->tsdesc }}</span>
                                                @endif
                                            @elseif ($rx_browse_area === 'ward')
                                                {{ $rx->wardname ?? '---' }}
                                                @if ($rx->rmname)
                                                    <br><span class="text-base-content/50">{{ $rx->rmname }}</span>
                                                @endif
                                            @elseif ($rx_browse_area === 'er')
                                                Emergency Room
                                                @if ($rx->tsdesc)
                                                    <br><span class="text-base-content/50">{{ $rx->tsdesc }}</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            @php
                                                $class = match ($rx->mssikey) {
                                                    'MSSA11111999', 'MSSB11111999' => 'Pay',
                                                    'MSSC111111999' => 'PP1',
                                                    'MSSC211111999' => 'PP2',
                                                    'MSSC311111999' => 'PP3',
                                                    'MSSD11111999' => 'Indigent',
                                                    default => $rx->mssikey
                                                        ? '---'
                                                        : 'Indigent',
                                                };
                                                $badgeClass = match ($class) {
                                                    'Pay' => 'badge-success',
                                                    'PP1', 'PP2', 'PP3' => 'badge-warning',
                                                    'Indigent' => 'badge-ghost',
                                                    default => 'badge-info',
                                                };
                                            @endphp
                                            <span
                                                class="badge {{ $badgeClass }} badge-xs">{{ $class }}</span>
                                        </td>
                                        <td>
                                            <div class="flex gap-1">
                                                @if ($rx->basic)
                                                    <span class="badge badge-accent badge-xs tooltip"
                                                        data-tip="BASIC">{{ $rx->basic }}</span>
                                                @endif
                                                @if ($rx->g24)
                                                    <span class="badge badge-error badge-xs tooltip"
                                                        data-tip="Good For 24 Hrs">{{ $rx->g24 }}</span>
                                                @endif
                                                @if ($rx->or)
                                                    <span class="badge badge-secondary badge-xs tooltip"
                                                        data-tip="For Operating Use">{{ $rx->or }}</span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center py-8 text-base-content/50">
                                        <x-heroicon-o-clipboard-document-list
                                            class="w-8 h-8 mx-auto mb-2 opacity-30" />
                                        No prescriptions found
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif {{-- end selector_mode --}}
            </div>
        </div>
        <x-slot:actions>
            <x-mary-button label="Close" x-on:click="dismissPreparedDialog(model, closeMethod)" />
        </x-slot:actions>
    </x-dispensing-dialog>

    {{-- Inline Remarks Edit --}}
        <x-dispensing-dialog model="showRemarksModal" title="Edit Remarks" close-method="closeRemarksModal">
            <x-mary-input label="Remarks" wire:model="new_remarks" placeholder="Enter remarks..." />
            <x-slot:actions>
                <x-mary-button id="cancel-remarks-modal" label="Cancel" wire:click="closeRemarksModal" />
                <x-mary-button label="Save" icon="o-check" class="btn-primary" wire:click="update_remarks"
                    spinner />
            </x-slot:actions>
        </x-dispensing-dialog>

    @endunless
    {{-- Print Prescriptions Modal --}}
    <x-dispensing-dialog model="showPrintModal" title="Print Prescriptions" box-class="max-w-3xl">
        @php
            $printUpdates = 'printIncludeInactive,printDeductIssued,selectAllPrintItems,togglePrintItemSelection';
        @endphp
        <fieldset class="min-w-0 space-y-4" wire:loading.attr="disabled" wire:target="{{ $printUpdates }}">
            <div class="p-3 rounded-lg bg-base-200">
                <div class="text-sm">
                    <strong>Patient:</strong> {{ $patlast ?? '' }}, {{ $patfirst ?? '' }} {{ $patmiddle ?? '' }}
                </div>
                <div class="text-xs text-base-content/60">{{ $hpercode ?? '' }}</div>
            </div>

            <div class="flex items-center justify-between mb-3">
                <div class="flex items-center gap-2 font-semibold">
                    Print Options
                    <span wire:loading.inline-flex wire:target="{{ $printUpdates }}" role="status"
                        class="items-center gap-1 text-xs font-normal text-primary">
                        <span class="loading loading-spinner loading-xs" aria-hidden="true"></span>
                        Updating…
                    </span>
                </div>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" class="checkbox checkbox-sm checkbox-primary"
                        wire:model.live="printIncludeInactive">
                    <span>Include inactive items</span>
                </label>
            </div>

                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" class="checkbox checkbox-sm checkbox-primary" wire:model.live="printDeductIssued">
                    <span>Deduct already issued quantity (print remaining balance)</span>
                </label>

            @if (count($printItems) > 0)
                <div>
                    <div class="flex justify-between items-center mb-3">
                        <div class="font-semibold">Select Items to Print</div>
                        <div class="flex gap-2">
                            <button wire:click="selectAllPrintItems" class="btn btn-xs btn-primary">
                                {{ count($printSelectedItems) === count($printItems) ? 'Deselect All' : 'Select All' }}
                            </button>
                        </div>
                    </div>

                    <div class="overflow-x-auto max-h-96 overflow-y-auto border rounded"
                        wire:loading.class="opacity-50" wire:target="{{ $printUpdates }}">
                        <table class="table table-sm">
                            <thead class="sticky top-0 bg-base-100">
                                <tr>
                                    <th class="w-8">
                                        <input type="checkbox" class="checkbox checkbox-sm"
                                            @if (count($printSelectedItems) === count($printItems)) checked @endif
                                            wire:click="selectAllPrintItems">
                                    </th>
                                    <th>Drug</th>
                                    <th>Ordered Qty</th>
                                    <th>Schedule</th>
                                    <th>Days</th>
                                    <th>Type</th>
                                    <th>Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($printItems as $pItem)
                                    <tr class="hover" wire:key="print-item-{{ $pItem['id'] }}">
                                        <td>
                                            <span wire:loading wire:target="togglePrintItemSelection({{ $pItem['id'] }})"
                                                class="loading loading-spinner loading-sm text-primary" aria-hidden="true"></span>
                                            <input type="checkbox" class="checkbox checkbox-sm checkbox-primary" data-opd-action="select-print-item"
                                                wire:loading.remove wire:target="togglePrintItemSelection({{ $pItem['id'] }})"
                                                aria-label="Include {{ $pItem['drug_concat'] }} in the prescription"
                                                @if (in_array($pItem['id'], $printSelectedItems)) checked @endif
                                                wire:click="togglePrintItemSelection({{ $pItem['id'] }})">
                                        </td>
                                        <td>
                                            <div class="text-sm font-medium">{{ $pItem['drug_concat'] }}</div>
                                            @if (($pItem['stat'] ?? 'A') !== 'A')
                                                <div class="text-xs text-warning">Inactive</div>
                                            @endif
                                        </td>
                                        <td>{{ $pItem['ordered_qty'] ?? '—' }}</td>
                                        <td>{{ $pItem['schedule_text'] ?? ($pItem['remark'] ?? '') }}</td>
                                        <td>{{ $pItem['days_to_cover'] ?? '' }}</td>
                                        <td>
                                            <div class="badge badge-xs">{{ $pItem['order_type'] ?? 'Basic' }}</div>
                                        </td>
                                        <td class="text-xs">
                                            @if ($pItem['addtl_remarks'] ?? null)
                                                <div class="text-warning">{{ $pItem['addtl_remarks'] }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3 text-sm opacity-70">
                        Selected: <span class="font-semibold">{{ count($printSelectedItems) }}</span> of
                        <span class="font-semibold">{{ count($printItems) }}</span> items
                    </div>
                </div>
            @else
                <div class="py-8 text-center text-base-content/50">
                    <x-heroicon-o-clipboard-document class="w-8 h-8 mx-auto mb-2 opacity-30" />
                    No prescription items found for the current filter
                </div>
            @endif
        </fieldset>
        <x-slot:actions>
            <x-mary-button label="Cancel" x-on:click="dismissPreparedDialog(model, closeMethod)" />
            <x-mary-button label="Print Selected Items" icon="o-printer" class="btn-primary" data-opd-action="print-selected"
                :disabled="($opdTraining ?? false) && !$printSelectedItems"
                wire:click="printPrescriptions" :spinner="$printUpdates . ',printPrescriptions'" />
        </x-slot:actions>
    </x-dispensing-dialog>


    @unless($opdTraining ?? false)
    {{-- Keyboard Shortcuts --}}
    @script
        <script>
            document.addEventListener('keydown', e => {
                if ($wire.$el.querySelector('dialog[open]')) return;
                // Skip if user is typing in an input/textarea/select
                const tag = e.target.tagName;
                const isInput = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';

                // Ctrl+C - Charge items
                if (e.ctrlKey && e.key === 'c' && !e.shiftKey) {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('start-dispensing-charge'));
                }
                // Ctrl+I - Open Issue modal
                if (e.ctrlKey && e.key === 'i') {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('open-dispensing-issue'));
                }
                // Ctrl+A - Select all pending (only outside inputs)
                if (e.ctrlKey && e.key === 'a' && !isInput) {
                    e.preventDefault();
                    document.querySelectorAll('.pending-checkbox').forEach(cb => {
                        const val = cb.value;
                        const items = $wire.get('selected_items') || [];
                        if (!items.includes(val)) items.push(val);
                        $wire.set('selected_items', items);
                    });
                    // Trigger Alpine selectAllPending
                    const el = document.querySelector('[x-data]');
                    if (el && el.__x) el.__x.$data.selectAllPending();
                }
                // Escape - Clear selection (only outside inputs)
                if (e.key === 'Escape' && !isInput) {
                    const el = document.querySelector('[x-data]');
                    if (el && el.__x) el.__x.$data.clearSelection();
                }
                // Delete - Delete selected pending items
                if (e.key === 'Delete' && !isInput) {
                    e.preventDefault();
                    $wire.delete_item();
                }
                // F2 - Change patient
                if (e.key === 'F2') {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('open-dispensing-dialog', { detail: ['showEncounterSelectorModal', 'openChangePatient'] }));
                }
                // F3 - Browse encounters
                if (e.key === 'F3') {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('open-dispensing-dialog', { detail: ['showEncounterSelectorModal', 'openEncounterSelector'] }));
                }
                // F4 - Prescriptions list
                if (e.key === 'F4') {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('open-dispensing-dialog', { detail: ['showPrescriptionListModal'] }));
                }
                // F5 - Summary
                if (e.key === 'F5') {
                    e.preventDefault();
                    $wire.$el.dispatchEvent(new CustomEvent('open-dispensing-dialog', { detail: ['showSummaryModal'] }));
                }
                // F6 - Open Issued with Return in new tab
                if (e.key === 'F6') {
                    e.preventDefault();
                    const hpercode = '{{ $hpercode ?? '' }}';
                    if (hpercode) {
                        window.open('{{ url('/dispensing/return-slip') }}' + '/' + hpercode, '_blank');
                    }
                }
            });

            $wire.on('open-charge-slip', ({
                pcchrgcod
            }) => {
                const url = @js(route('dispensing.rxo.chargeslip', ['pcchrgcod' => '__slip__'], false))
                    .replace('__slip__', encodeURIComponent(pcchrgcod));
                $wire.$el.dispatchEvent(new CustomEvent('preview-charge-slip', { detail: { url } }));
            });
        </script>
    @endscript
    @include('livewire.pharmacy.partials.prescription-print-window')
    @endunless
</div>

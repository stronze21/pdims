<div class="flex flex-col px-5 mx-auto max-w-screen">
    <x-mary-header title="IO Transactions" separator progress-indicator>
        <x-slot:middle class="!justify-end">
            <div class="flex items-end h-full">
                <div class="flex items-center gap-2 px-3 py-1
                    bg-white rounded-lg shadow-sm border">
                    <x-mary-icon name="o-map-pin" class="w-4 h-4 text-blue-600" />
                    <span class="text-sm font-semibold">
                        {{ auth()->user()->location->description }}
                    </span>
                </div>
            </div>
        </x-slot:middle>
        <x-slot:actions>
            <div class="flex items-center space-x-2">
                <x-mary-button label="New Request" icon="o-plus" class="btn-sm btn-primary"
                    wire:click="$set('requestModal', true)" />
                <x-mary-button label="Append Last" icon="o-arrow-path" class="btn-sm btn-warning"
                    wire:click="addMoreRequest" />
            </div>
        </x-slot:actions>
    </x-mary-header>

    {{-- Quick filter buttons --}}
    <div class="flex items-center gap-2 mb-3">
        <span class="text-xs font-semibold text-gray-500">Quick Filter:</span>
        <x-mary-button label="My Requests" icon="o-arrow-up-tray"
            class="btn-xs {{ $requesting_location_id == auth()->user()->pharm_location_id && !$issuing_location_id ? 'btn-primary' : 'btn-outline' }}"
            wire:click="setMyLocationAs('requesting')" spinner />
        <x-mary-button label="Requests to Me" icon="o-inbox-arrow-down"
            class="btn-xs {{ $issuing_location_id == auth()->user()->pharm_location_id && !$requesting_location_id ? 'btn-primary' : 'btn-outline' }}"
            wire:click="setMyLocationAs('issuing')" spinner />
    </div>

    <div class="flex flex-wrap items-end gap-3 mb-4">
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Issuing Location</span></label>
            <select class="select select-bordered select-sm" wire:model.live="issuing_location_id"
                wire:key="issuing-select-{{ $issuing_location_id }}">
                <option value="">All</option>
                @foreach ($locations as $loc)
                    @if ($loc->id != $requesting_location_id)
                        <option value="{{ $loc->id }}">{{ $loc->description }}</option>
                    @endif
                @endforeach
            </select>
        </div>
        {{-- Swap button --}}
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">&nbsp;</span></label>
            <x-mary-button icon="o-arrows-right-left" class="btn-sm btn-ghost btn-circle" tooltip="Swap locations"
                wire:click="swapLocations" spinner />
        </div>
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Requesting Location</span></label>
            <select class="select select-bordered select-sm" wire:model.live="requesting_location_id"
                wire:key="requesting-select-{{ $requesting_location_id }}">
                <option value="">All</option>
                @foreach ($locations as $loc)
                    @if ($loc->id != $issuing_location_id)
                        <option value="{{ $loc->id }}">{{ $loc->description }}</option>
                    @endif
                @endforeach
            </select>
        </div>
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Status</span></label>
            <select class="select select-bordered select-sm" wire:model.live="trans_stat">
                <option value="">All</option>
                <option value="Requested">Requested</option>
                <option value="Issued">Issued</option>
                <option value="Received">Received</option>
                <option value="Returned">Returned</option>
                <option value="Cancelled">Cancelled</option>
                <option value="Declined">Declined</option>
            </select>
        </div>
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Date From</span></label>
            <input type="date" class="input input-bordered input-sm" wire:model.live="date_from" />
        </div>
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Date To</span></label>
            <input type="date" class="input input-bordered input-sm" wire:model.live="date_to" />
        </div>
        <div class="form-control">
            <label class="label"><span class="label-text text-xs">Search</span></label>
            <input type="text" placeholder="Search by ref# or drug name..." class="input input-bordered input-sm"
                wire:model.live.debounce.300ms="search" />
        </div>
    </div>

    {{-- Legend --}}
    <div class="flex items-center space-x-4 mb-3 px-4 py-2 bg-white rounded-lg shadow-sm border border-gray-100">
        <span class="text-xs font-semibold text-gray-600">Status:</span>
        <div class="flex items-center space-x-1">
            <span class="badge badge-xs bg-slate-400 border-0"></span>
            <span class="text-xs text-gray-600">Requested</span>
        </div>
        <div class="flex items-center space-x-1">
            <span class="badge badge-xs bg-blue-500 border-0"></span>
            <span class="text-xs text-gray-600">Issued</span>
        </div>
        <div class="flex items-center space-x-1">
            <span class="badge badge-xs bg-green-500 border-0"></span>
            <span class="text-xs text-gray-600">Received</span>
        </div>
        <div class="flex items-center space-x-1">
            <span class="badge badge-xs bg-red-500 border-0"></span>
            <span class="text-xs text-gray-600">Cancelled/Declined/Returned</span>
        </div>
    </div>

    <div class="bg-white rounded-2xl shadow-lg border border-gray-100 overflow-hidden">
        <div class="overflow-x-auto max-h-[calc(100vh-400px)]">
            <table class="table table-sm">
                <thead class="bg-base-200 text-base-content sticky top-0 z-10">
                    <tr>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Ref #</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Date</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Drug Name</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4 text-center">
                            Requested
                        </th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4 text-center">Issued
                        </th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4 text-center">Received
                        </th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">From</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">To</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Status</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Remarks</th>
                        <th class="text-base-content text-xs font-bold uppercase tracking-wide py-3 px-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($trans as $tran)
                        @php
                            $status_class = match ($tran->trans_stat) {
                                'Requested' => 'badge-neutral',
                                'Issued' => 'badge-info',
                                'Received' => 'badge-success',
                                'Cancelled', 'Declined', 'Denied', 'Returned' => 'badge-error',
                                default => 'badge-ghost',
                            };
                        @endphp
                        <tr class="hover:bg-blue-50 transition-colors border-b border-gray-100"
                            wire:key="io-trans-{{ $tran->id }}">
                            <td
                                class="py-3 px-4 text-xs font-mono font-bold text-blue-600 cursor-pointer hover:underline">
                                <a href="{{ route('inventory.io-trans.view-ref', ['reference_no' => $tran->trans_no]) }}"
                                    wire:navigate>{{ $tran->trans_no }}</a>
                            </td>
                            <td class="py-3 px-4 text-xs text-blue-600 cursor-pointer hover:underline">
                                <a href="{{ route('inventory.io-trans.view-date', ['date' => date('Y-m-d', strtotime($tran->created_at))]) }}"
                                    wire:navigate>{{ $tran->created_at() }}</a>
                            </td>
                            <td class="py-3 px-4 text-xs font-bold text-gray-900">
                                {{ $tran->drug ? $tran->drug->drug_concat : '' }}</td>
                            <td class="py-3 px-4 text-xs text-center">{{ number_format($tran->requested_qty ?? 0) }}
                            </td>
                            <td class="py-3 px-4 text-xs text-center">{{ number_format($tran->issued_qty ?? 0) }}</td>
                            <td class="py-3 px-4 text-xs text-center">{{ number_format($tran->received_qty ?? 0) }}
                            </td>
                            <td class="py-3 px-4 text-xs text-gray-600">
                                {{ $tran->from_location ? $tran->from_location->description : '' }}</td>
                            <td class="py-3 px-4 text-xs text-gray-600">
                                {{ $tran->location ? $tran->location->description : '' }}</td>
                            <td class="py-3 px-4">
                                <span
                                    class="badge badge-sm {{ $status_class }}">{{ $tran->trans_stat == 'Denied' ? 'Declined' : $tran->trans_stat }}</span>
                            </td>
                            <td class="py-3 px-4 text-xs text-gray-500 max-w-[150px] truncate"
                                title="{{ $tran->remarks_request }}">
                                {{ $tran->remarks_request }}
                            </td>
                            <td class="py-3 px-4">
                                <div class="flex space-x-1">
                                    @if ($tran->trans_stat == 'Requested')
                                        {{-- Issuing location can update item --}}
                                        @if ($tran->request_from == auth()->user()->pharm_location_id)
                                            <x-mary-button icon="o-pencil-square" class="btn-xs btn-warning"
                                                tooltip-left="Change Item"
                                                wire:click="openUpdateItem({{ $tran->id }})" spinner />
                                        @endif
                                        {{-- Warehouse can issue --}}
                                        @if ($tran->request_from == auth()->user()->pharm_location_id)
                                            <x-mary-button icon="o-check" class="btn-xs btn-success"
                                                tooltip-left="Issue" wire:click="selectRequest({{ $tran->id }})"
                                                spinner />
                                            <x-mary-button icon="o-x-mark" class="btn-xs btn-error"
                                                tooltip-left="Decline" wire:click="denyRequest('Declined by admin')"
                                                wire:mary-confirm="Are you sure you want to decline this request?"
                                                spinner />
                                        @endif
                                    @elseif ($tran->trans_stat == 'Issued')
                                        {{-- Requestor can receive --}}
                                        @if ($tran->loc_code == auth()->user()->pharm_location_id)
                                            <x-mary-button icon="o-inbox-arrow-down" class="btn-xs btn-success"
                                                tooltip-left="Receive"
                                                wire:click="receiveIssued({{ $tran->id }})"
                                                wire:mary-confirm="Confirm receipt of all items?" spinner />
                                        @endif
                                        {{-- Issuer can cancel --}}
                                        @if ($tran->request_from == auth()->user()->pharm_location_id)
                                            <x-mary-button icon="o-x-mark" class="btn-xs btn-error"
                                                tooltip-left="Cancel" wire:click="cancelTx({{ $tran->id }})"
                                                wire:mary-confirm="Cancel this transaction? All issued items will be returned."
                                                spinner />
                                        @endif
                                    @elseif ($tran->trans_stat == 'Received')
                                        @if ($this->canReturnReceived($tran))
                                            <x-mary-button icon="o-arrow-uturn-left" class="btn-xs btn-error"
                                                tooltip-left="Return Received Item"
                                                wire:click="returnReceived({{ $tran->id }})"
                                                wire:mary-confirm="Return this received item to the issuing location?"
                                                spinner />
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="text-center py-8 text-gray-400 font-semibold">No transactions
                                found!</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4">
            {{ $trans->links() }}
        </div>
    </div>

    {{-- New Request Modal --}}
    <x-mary-modal wire:model="requestModal" title="New IO Trans Request" class="backdrop-blur">
        <div class="space-y-4">
            <div class="form-control w-full">
                <label class="label"><span class="label-text">Request From Location</span></label>
                <select class="select select-bordered" wire:model="location_id">
                    <option value="">Select location...</option>
                    @foreach ($locations as $loc)
                        <option value="{{ $loc->id }}">{{ $loc->description }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-control w-full">
                <label class="label"><span class="label-text">Drug/Medicine</span></label>
                <select class="select select-bordered" wire:model="stock_id">
                    <option value="">Select drug...</option>
                    @foreach ($drugs as $drug)
                        <option value="{{ $drug->dmdcomb }},{{ $drug->dmdctr }}">{{ $drug->drug_concat }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-control w-full">
                <label class="label"><span class="label-text">Quantity</span></label>
                <input type="number" class="input input-bordered" wire:model="requested_qty" min="1" />
            </div>
            <div class="form-control w-full">
                <label class="label"><span class="label-text">Remarks</span></label>
                <input type="text" class="input input-bordered" wire:model="remarks" />
            </div>
        </div>
        <x-slot:actions>
            <x-mary-button label="Cancel" wire:click="$set('requestModal', false)" />
            <x-mary-button label="Submit" class="btn-primary" wire:click="addRequest" spinner="addRequest" />
        </x-slot:actions>
    </x-mary-modal>

    {{-- Update Requested Item Modal --}}
    <x-mary-modal wire:model="updateItemModal" title="Change Requested Item" class="backdrop-blur">
        @if ($updating_transaction)
            <div class="space-y-4">
                <div class="bg-amber-50 rounded-lg p-3 text-sm">
                    <p><strong>Current Item:</strong>
                        {{ $updating_transaction->drug ? $updating_transaction->drug->drug_concat : '' }}</p>
                    <p><strong>Requested QTY:</strong> {{ number_format($updating_transaction->requested_qty ?? 0) }}
                    </p>
                    <p><strong>Generic:</strong>
                        {{ $updating_transaction->drug && $updating_transaction->drug->generic ? $updating_transaction->drug->generic->gendesc : 'N/A' }}
                    </p>
                </div>

                <div class="form-control w-full">
                    <label class="label"><span class="label-text">Select Item (Same Generic with Available
                            Stock)</span></label>
                    <select class="select select-bordered" wire:model="new_stock_id">
                        <option value="">Select item...</option>
                        @foreach ($same_generic_drugs as $sgd)
                            <option value="{{ $sgd->dmdcomb }},{{ $sgd->dmdctr }}">
                                {{ $sgd->drug_concat }} ({{ number_format($sgd->total_stock) }} in stock)
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>
        @endif
        <x-slot:actions>
            <x-mary-button label="Cancel" wire:click="$set('updateItemModal', false)" />
            <x-mary-button label="Update Item" class="btn-warning" wire:click="updateRequestedItem"
                spinner="updateRequestedItem" />
        </x-slot:actions>
    </x-mary-modal>

    {{-- Issue Modal --}}
    <x-mary-modal wire:model="issueModal" title="Issue Request" class="backdrop-blur">
        @if ($selected_request)
            <div class="space-y-4">
                <div class="bg-blue-50 rounded-lg p-3 text-sm">
                    <p><strong>Drug:</strong> {{ $selected_request->drug ? $selected_request->drug->drug_concat : '' }}
                    </p>
                    <p><strong>Requested QTY:</strong> {{ number_format($selected_request->requested_qty ?? 0) }}</p>
                    <p><strong>Requested by:</strong>
                        {{ $selected_request->location ? $selected_request->location->description : '' }}</p>
                </div>

                <div class="form-control w-full">
                    <label class="label"><span class="label-text">Fund Source (Available stocks)</span></label>
                    <select class="select select-bordered" wire:model="chrgcode">
                        <option value="">Select fund source...</option>
                        @forelse ($available_drugs as $avail)
                            <option value="{{ $avail->chrgcode }}">{{ $avail->chrgdesc }}
                                ({{ number_format($avail->avail) }} available)
                            </option>
                        @empty
                            <option disabled>No unexpired stock available at the issuing location</option>
                        @endforelse
                    </select>
                </div>

                <div class="form-control w-full">
                    <label class="label"><span class="label-text">Quantity to Issue</span></label>
                    <input type="number" class="input input-bordered" wire:model="issue_qty" min="1" />
                </div>

                <div class="form-control w-full">
                    <label class="label"><span class="label-text">Remarks</span></label>
                    <input type="text" class="input input-bordered" wire:model="remarks" />
                </div>
            </div>
        @endif
        <x-slot:actions>
            <x-mary-button label="Cancel" wire:click="$set('issueModal', false)" />
            <x-mary-button label="Issue" class="btn-primary" wire:click="issueRequest" spinner="issueRequest" />
        </x-slot:actions>
    </x-mary-modal>
</div>

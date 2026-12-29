<div class="alert alert-warning" role="alert">
    <span>Pharmacy reports are busy. Please try again in a moment.</span>
    <button type="button" class="btn btn-sm" wire:click="{{ $retryAction ?? '$refresh' }}"
        wire:loading.attr="disabled">Retry</button>
</div>

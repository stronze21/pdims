<dialog wire:ignore class="modal" data-print-blocked aria-label="Print window blocked">
    <div class="modal-box">
        <h3 class="text-lg font-bold">Print window blocked</h3>
        <p class="py-4">The browser couldn't open the print window. Open the print page below or allow pop-ups for this site and try again.</p>
        <form method="dialog" class="modal-action">
            <button class="btn">Cancel</button>
            <button type="button" class="btn btn-primary" data-retry-print>
                Open print page
            </button>
        </form>
    </div>
</dialog>

@script
    <script>
        $wire.on('open-print-window', ({ url }) => {
            const dialog = $wire.$el.querySelector('[data-print-blocked]');
            const openPrintPage = () => {
                const printWindow = window.open(url, '_blank', 'width=800,height=600');
                if (!printWindow) {
                    if (!dialog.open) dialog.showModal();
                    return;
                }

                if (dialog.open) dialog.close();
                $wire.$set('showPrintModal', false);
            };

            dialog.querySelector('[data-retry-print]').onclick = openPrintPage;
            openPrintPage();
        });
    </script>
@endscript

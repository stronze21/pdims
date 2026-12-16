<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prescription Form</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 16px; font: 10pt/1.3 Arial, sans-serif; color: #000; }
        .toolbar, .form { width: 132.5mm; margin: 0 auto; }
        .toolbar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
        .toolbar button { margin-left: auto; }
        .toolbar small { width: 100%; }
        /* Reserve 3 mm for printer rounding and differences in font metrics. */
        .form { min-height: 191mm; display: flex; flex-direction: column; overflow-wrap: anywhere; }
        .form > * { flex-shrink: 0; }
        .credentials .line:has(img) { min-height: 15mm; }
        #sheets.first-header .continuation-page header,
        #sheets.last-footer .continued footer > :not(.page-number) { display: none; }
        footer { margin-top: auto; break-inside: avoid; }
        .page-number { text-align: right; font-size: 9pt; margin-top: 2mm; }
        .form + .form { margin-top: 24px; }
        header { text-align: center; margin-bottom: 8px; }
        header p, h1 { margin: 0 0 2px; }
        h1 { font-size: 14pt; }
        .form-code { font-size: 9pt; }
        .field { display: flex; align-items: baseline; gap: 5px; margin-bottom: 4px; }
        .line { display: block; flex: 1; min-width: 0; min-height: 1.4em; border-bottom: 1px solid; }
        .field strong { flex-shrink: 0; }
        .license { width: 45%; margin-left: auto; }
        .patient { display: grid; grid-template-columns: minmax(0, 1fr) 12% 12%; gap: 10px; margin-bottom: 6px; }
        .patient div:not(:first-child) { text-align: center; }
        .location { display: grid; grid-template-columns: minmax(0, 1fr) 32%; gap: 16px; }
        .rx { border-top: 3px double; padding-top: 8px; display: flex; gap: 8px; min-height: 48mm; }
        .rx-mark { font: bold 23pt/1 Georgia, serif; }
        ol { flex: 1; min-width: 0; margin: 0; padding-left: 2em; }
        li { padding-left: 2px; margin-bottom: 6px; break-inside: avoid; }
        .quantity { white-space: nowrap; }
        .directions { font-size: 9pt; }
        .note { white-space: pre-line; }
        .signature, .processing { break-inside: avoid; }
        .signature { display: grid; grid-template-columns: minmax(0, 1fr) 42%; gap: 16px; align-items: end; }
        .prescriber-signature { display: block; width: auto; max-width: 100%; height: auto; max-height: 15mm; }
        .generics { margin: 0 0 4px; font: bold 15pt Georgia, serif; }
        .credentials .field { display: grid; grid-template-columns: minmax(0, 1fr) 65px; }
        .processing { border-top: 3px double; padding-top: 5px; display: grid; grid-template-columns: 60% minmax(0, 1fr); gap: 0 12px; }
        .received { grid-column: 2; grid-row: 2; }
        .costed { grid-column: 1; grid-row: 2; }

        @if ($opdTraining ?? false)
            @media screen and (prefers-reduced-motion: no-preference) {
                .form { animation: training-form-arrival 220ms ease-out both; }
                @keyframes training-form-arrival {
                    from { opacity: .6; }
                    to { opacity: 1; }
                }
            }
        @endif

        @page { size: 148.5mm 210mm; margin: 8mm; }

        @media print {
            body { padding: 0; }
            .toolbar { display: none; }
            .form + .form { break-before: page; margin-top: 0; }
        }
    </style>
</head>

<body>
    @php
        $patientName = $patient
            ? trim($patient->patlast . ', ' . $patient->patfirst . ' ' . $patient->patmiddle . ' ' . $patient->patsuffix)
            : '';
        $date = now();
        $address = $patient?->primaryAddress ? $patient->getFullAddress() : '';
        $pages = $items->values()
            ->chunkWhile(fn ($item, $key, $group) =>
                ($item->signature_id ?? null) === ($group->last()->signature_id ?? null))
            ->flatMap(fn ($group) => $group->values()->chunk(10));
        $itemNumber = 1;
    @endphp

    <div class="toolbar">
        <label><input type="checkbox" id="repeat-header" checked> Header on all pages</label>
        <label><input type="checkbox" id="repeat-footer" checked> Footer on all pages</label>
        @if ($opdTraining ?? false)
            <a href="{{ route($prescriptionSource ? 'prescriptions.opd-walkthrough.'.$prescriptionSource : 'prescriptions.opd-walkthrough') }}">Restart walkthrough</a>
            · <a href="{{ route('prescriptions.queue.controller2') }}">Exit walkthrough</a>
            · <button type="button" disabled>Print</button>
        @else
            <button type="button" onclick="window.print()" disabled>Print</button>
        @endif
        <small>For each prescriber, uncheck Header to show it only on the first page or Footer to show it only on the last page.</small>
    </div>

    <div id="sheets">
    @foreach ($pages->isEmpty() ? [collect()] : $pages as $page)
        @php
            $firstItem = $page->first();
            $prescriber = isset($firstItem->signature_id) && !($opdTraining ?? false) ? $firstItem : null;
        @endphp
        <main class="form">
            @if ($opdTraining ?? false)
                <strong style="text-align: center">TRAINING SAMPLE — SYNTHETIC PATIENT RECORD</strong>
            @endif
            <header>
                <p class="form-code">MMMHMC-M-PHM/QP-002 Form 1 Rev. 1 – Prescription Form</p>
                <p><strong>MARIANO MARCOS MEMORIAL HOSPITAL AND MEDICAL CENTER</strong></p>
                <p><strong>BATAC CITY, ILOCOS NORTE</strong></p>
                <h1>PRESCRIPTION FORM</h1>
            </header>

            <div class="field"><strong>PRINT:</strong><span class="line">{{ $prescriber->prescriber_name ?? '' }}</span><strong>MD</strong></div>
            <div class="field license"><span class="line">{{ trim($prescriber->prescriber_license ?? '') }}</span><strong>LICENSE NO.</strong></div>

            <div class="patient">
                <div><span class="line">{{ $patientName }}</span><strong>NAME OF PATIENT</strong></div>
                <div><span class="line">{{ $patient?->patbdate?->age }}</span><strong>AGE</strong></div>
                <div><span class="line">{{ $patient?->patsex }}</span><strong>SEX</strong></div>
            </div>

            <div class="field"><strong>ADDRESS:</strong><span class="line">{{ $address }}</span></div>
            <div class="location">
                <div class="field"><strong>WARD/RM. NO.</strong><span class="line">{{ $wardRoom }}</span></div>
                <div class="field"><strong>DATE:</strong><span class="line">{{ $date->format('m/d/Y') }}</span></div>
            </div>

            <section class="rx" aria-label="Prescription items"
                @if (!$loop->first && ($pages[$loop->index - 1]->last()->signature_id ?? null) === ($firstItem->signature_id ?? null))
                    data-continuation
                @endif>
                <span class="rx-mark" aria-hidden="true">℞</span>
                <ol start="{{ $itemNumber }}">
                    @foreach ($page as $item)
                    <li>
                        <strong>{{ $item->drug_concat }}</strong>
                        @if ($item->print_qty !== null)
                            <strong class="quantity">#{{ $item->print_qty }}</strong>
                        @endif
                        <div class="directions">
                            @unless ($item->deduct_issued)
                                Full prescribed qty {{ $item->print_qty ?? 'Unavailable' }} ·
                            @endunless
                            Remaining qty {{ $item->remaining_qty ?? 'Unavailable' }}
                            · Issued qty {{ $item->qty_issued ?? 0 }}
                        </div>
                        @if ($item->qty_per_administration !== null || $item->schedule_text || $item->days_to_cover)
                            <div class="directions">
                                @if ($item->qty_per_administration !== null)
                                    Qty per dose {{ $item->qty_per_administration }}
                                @endif
                                {{ $item->schedule_text }}
                                @if ($item->days_to_cover)
                                    ({{ $item->days_to_cover }} day(s))
                                @endif
                            </div>
                        @endif
                        @if ($item->addtl_remarks)
                            <div class="directions note"><strong>Note:</strong> {{ $item->addtl_remarks }}</div>
                        @endif
                    </li>
                    @endforeach
                </ol>
            </section>

            <footer>
                <div class="signature">
                    <p class="generics">“mag generics tayo”</p>
                    <div class="credentials">
                        <div class="field">
                            <span class="line">
                                @if (!empty($prescriber->signature_png))
                                    <img class="prescriber-signature" src="data:image/png;base64,{{ $prescriber->signature_png }}"
                                        alt="Prescriber's signature">
                                @endif
                            </span>
                            <strong>MD</strong>
                        </div>
                        <div class="field"><span class="line"></span><strong>PTR NO.</strong></div>
                        <div class="field"><span class="line"></span><strong>S2 NO.</strong></div>
                    </div>
                </div>
                <div class="processing">
                    <div class="field"><strong>FILLED BY:</strong><span class="line"></span></div>
                    <div class="field costed"><strong>COSTED BY:</strong><span class="line"></span></div>
                    <div class="field received"><strong>RCV'D BY:</strong><span class="line"></span></div>
                </div>
                <div class="page-number">Page {{ $loop->iteration }} of {{ $loop->count }}</div>
            </footer>
        </main>
        @php($itemNumber += $page->count())
    @endforeach
    </div>
    <script>
        // Prepare pages immediately so even an early print request has the correct layout.
        (() => {
            const sheets = document.getElementById('sheets');
            const header = document.getElementById('repeat-header');
            const footer = document.getElementById('repeat-footer');
            const source = sheets.cloneNode(true);

            function paginate() {
                sheets.classList.toggle('first-header', !header.checked);
                sheets.classList.toggle('last-footer', !footer.checked);
                sheets.replaceChildren(...source.cloneNode(true).children);
                sheets.querySelectorAll('.form').forEach(splitForm);
                const numbers = sheets.querySelectorAll('.page-number');
                numbers.forEach((number, index) => {
                    number.textContent = 'Page ' + (index + 1) + ' of ' + numbers.length;
                });
            }

            function splitForm(form) {
                if (!form.isConnected) return;
                const limit = parseFloat(getComputedStyle(form).minHeight);
                let list = form.querySelector('ol');
                const items = Array.from(list.children);
                // Recombine the server's ten-item fallback pages for this signature.
                while (form.nextElementSibling?.querySelector('.rx[data-continuation]')) {
                    const continuation = form.nextElementSibling;
                    items.push(...continuation.querySelectorAll('li'));
                    continuation.remove();
                }
                list.replaceChildren();
                for (let index = 0; index < items.length; index++) {
                    // Reserve the footer on the last page even when it isn't repeated.
                    form.classList.toggle('continued', index < items.length - 1);
                    list.append(items[index]);
                    if (form.getBoundingClientRect().height <= limit + 0.1) {
                        continue;
                    }

                    // If a single large entry fills the sheet, carry the intact footer forward.
                    const footerOnly = list.childElementCount === 1;
                    if (!footerOnly) {
                        items[index].remove();
                        index--; // Measure this entry again on the fresh sheet.
                    }
                    const next = form.cloneNode(true);
                    next.classList.add('continuation-page');
                    const nextList = next.querySelector('ol');
                    nextList.start = list.start + list.childElementCount;
                    nextList.replaceChildren();
                    form.classList.add('continued');
                    if (footerOnly) {
                        form.querySelector('footer').replaceChildren(form.querySelector('.page-number'));
                        if (index === items.length - 1) next.querySelector('.rx').remove();
                    }
                    form.after(next);
                    form = next;
                    list = nextList;
                }
            }

            for (const checkbox of [header, footer]) {
                const key = 'pdims.prescription.print.' + checkbox.id;
                try {
                    const saved = localStorage.getItem(key);
                    if (saved !== null) checkbox.checked = saved === 'true';
                } catch {
                    // Keep the defaults when browser storage is blocked.
                }
                checkbox.addEventListener('change', () => {
                    try {
                        localStorage.setItem(key, String(checkbox.checked));
                    } catch {
                        // The current preview still works without saved preferences.
                    }
                    paginate();
                });
            }
            window.addEventListener('beforeprint', paginate);
            paginate();
            document.fonts.ready.then(paginate);
            @unless ($opdTraining ?? false)
                document.querySelector('.toolbar button').disabled = false;
            @endunless
        })();
    </script>
</body>

</html>

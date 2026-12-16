{{-- The patient's scan orders from the Scan Desk, each with its result files (16 Dec 2026). A scan marked
     done without a file still shows, so the doctor knows it was done and where the result should be.
     Needs $scanOrders (ScanOrder with items, documents, orderedBy, partner); $scanTitle optional. --}}
@if($scanOrders->isNotEmpty())
    <div class="ui-panel mb-4" data-tour="patient-scan-orders">
        <div class="ui-section-heading">
            <h6 class="mb-0 font-semibold"><i class="fas fa-eye text-teal-700 mr-1"></i> {{ $scanTitle ?? 'Scans from the Scan Desk' }} <span class="fx-tag">{{ $scanOrders->count() }}</span></h6>
        </div>
        <div class="p-4 space-y-3">
            @foreach($scanOrders as $scanOrder)
                @php
                    $done = in_array($scanOrder->status, ['reported', 'sent'], true);
                    $stage = match (true) {
                        $done => ['Done', 'bg-green-100 text-green-800'],
                        $scanOrder->status === 'scanned' => ['Scanned, report to follow', 'bg-sky-100 text-sky-800'],
                        (bool) $scanOrder->sale_id => ['Paid, waiting for the scan', 'bg-sky-100 text-sky-800'],
                        default => ['Waiting to pay', 'bg-amber-100 text-amber-800'],
                    };
                @endphp
                <div class="border-b border-slate-100 pb-3 last:border-0 last:pb-0" wire:key="pso-{{ $scanOrder->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="text-sm">
                            <div class="font-semibold text-slate-900">{{ $scanOrder->items->map->label()->implode(', ') }}</div>
                            <div class="text-xs text-slate-500">{{ $scanOrder->order_number }} · {{ $scanOrder->created_at->format('d M Y') }} · {{ $scanOrder->referrerLabel() }}
                                @if($done && $scanOrder->reported_at) · done {{ $scanOrder->reported_at->format('d M Y, H:i') }}@endif</div>
                            @if($scanOrder->notes)<div class="text-xs text-slate-500">Note: {{ $scanOrder->notes }}</div>@endif
                        </div>
                        <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold {{ $stage[1] }}">{{ $stage[0] }}</span>
                    </div>
                    @if($scanOrder->documents->isNotEmpty())
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach($scanOrder->documents as $file)
                                <a href="{{ $file->url }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 rounded border border-teal-200 bg-teal-50 px-2 py-1 text-xs font-semibold text-teal-800 hover:bg-teal-100">
                                    <i class="fas {{ str_starts_with((string) $file->mime_type, 'image/') ? 'fa-image' : 'fa-file-pdf' }}" aria-hidden="true"></i> {{ $file->title ?: $file->original_name }}</a>
                            @endforeach
                        </div>
                    @elseif($done || $scanOrder->status === 'scanned')
                        <div class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-xs text-amber-900">
                            No result file attached. The scan room adds it on Front Desk → Diagnostic Scans: open {{ $scanOrder->order_number }}, then Result files.
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif

@if($canCharts)
<div class="history-charts-grid">
                        {{-- VA Trend Chart --}}
                        <div class="metrics-card">
                            <div class="metrics-card__header">
                                <div class="metrics-card__title">
                                    <i class="fas fa-chart-line" style="color:#2563EB;"></i>
                                    Visual Acuity Trend
                                </div>
                                <span class="metrics-card__subtitle">6m decimal equivalent · LogMAR scale</span>
                            </div>
                            <div class="metrics-card__body--chart">
                                @if($clinicalTrendData['summary']['hasVaData'] ?? false)
                                    <canvas id="visualAcuityTrendChart" wire:ignore></canvas>
                                @else
                                    <div class="chart-empty">
                                        <i class="fas fa-eye"></i>
                                        <span>No visual acuity data recorded yet</span>
                                    </div>
                                @endif
                            </div>
                        <div class="history-chart-stats"><div class="history-eye-od">Latest OD VA<strong>{{ $clinicalTrendData['summary']['latestVaOd'] ?? '—' }}</strong></div><div class="history-eye-os">Latest OS VA<strong>{{ $clinicalTrendData['summary']['latestVaOs'] ?? '—' }}</strong></div></div></div>                    {{-- IOP Trend --}}
                    <div class="metrics-card">
                        <div class="metrics-card__header">
                            <div class="metrics-card__title">
                                <i class="fas fa-chart-area" style="color:#22C55E;"></i>
                                IOP Trend
                            </div>
                            <span class="metrics-card__subtitle">mmHg · Normal &lt; 21</span>
                        </div>
                        <div class="metrics-card__body--chart">
                            @if($clinicalTrendData['summary']['hasIopData'] ?? false)
                                <canvas id="iopTrendChart" wire:ignore></canvas>
                            @else
                                <div class="chart-empty">
                                    <i class="fas fa-chart-line"></i>
                                    <span>No IOP data recorded yet</span>
                                </div>
                            @endif
                        </div>
                    <div class="history-chart-stats"><div class="history-eye-od">Latest OD IOP<strong>{{ $clinicalTrendData['summary']['latestIopOd'] ?? '—' }} <small>mmHg</small></strong></div><div class="history-eye-os">Latest OS IOP<strong>{{ $clinicalTrendData['summary']['latestIopOs'] ?? '—' }} <small>mmHg</small></strong></div></div></div></div>@endif

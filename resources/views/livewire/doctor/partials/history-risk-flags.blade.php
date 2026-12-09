                    {{-- Eye Disease Risk Flags --}}
                    @if($canCharts)
                    <div class="section-card mb-section">
                        <div class="section-card__header">
                            <div class="section-card__title">
                                <i class="fas fa-flag" style="color:#EF4444;"></i>
                                Eye Disease Risk Flags
                            </div>
                            <span class="metrics-card__subtitle">Calculated from recent visits</span>
                        </div>
                        <div class="section-card__body">
                            <div class="risk-grid">
                                @foreach($eyeDiseaseRiskFlags as $flag)
                                    <div class="risk-card risk-card--{{ $flag['level'] }}">
                                        <div class="risk-card__head">
                                            <span class="risk-card__name">
                                                @if($flag['name'] === 'Glaucoma')
                                                    <i class="fas fa-eye"></i>
                                                @elseif($flag['name'] === 'Cataract')
                                                    <i class="fas fa-circle-notch"></i>
                                                @else
                                                    <i class="fas fa-tint"></i>
                                                @endif
                                                {{ $flag['name'] }}
                                            </span>
                                            @if($flag['level'] === 'warning')
                                                <span class="risk-badge risk-badge--review">Review</span>
                                            @elseif($flag['level'] === 'urgent')
                                                <span class="risk-badge risk-badge--urgent">Urgent</span>
                                            @else
                                                <span class="risk-badge risk-badge--clear">No flag</span>
                                            @endif
                                        </div>
                                        @if(!empty($flag['reasons']))
                                            <ul class="risk-card__reasons">
                                                @foreach($flag['reasons'] as $reason)
                                                    <li>{{ $reason }}</li>
                                                @endforeach
                                            </ul>
                                        @else
                                            <p class="risk-card__empty">No obvious risk marker found in recorded data.</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    @endif

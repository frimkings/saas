<div data-livewire-root>
<div class="emr-root">

    @include($folderClassic ? 'livewire.doctor.partials.folder-classic.header' : 'livewire.doctor.partials.folder.header')

    {{-- Main Content Card --}}
    <div class="emr-main-card">
        @include($folderClassic ? 'livewire.doctor.partials.folder-classic.tabbar' : 'livewire.doctor.partials.folder.tabbar')

        <div class="emr-tab-content">
            <div class="emr-tab-loading" wire:loading.flex wire:target="switchTab" aria-live="polite">
                <div class="emr-tab-loading__spinner"><i class="fas fa-circle-notch fa-spin"></i></div>
                <div><strong>Loading section</strong><span>Fetching only the records needed for this tab…</span></div>
            </div>
            {{-- TAB 1: CONSULTATION HISTORY --}}
            @if($activeTab === 'history')
                @if($historyClassic)
                    @include('livewire.doctor.partials.history-classic')
                @else
                    @include('livewire.doctor.partials.history-redesign')
                @endif
            @endif

            {{-- TAB 2: CONSULTATION FORM --}}
            @if($activeTab === 'consultation')
                @include($folderClassic ? 'livewire.doctor.partials.folder-classic.consultation' : 'livewire.doctor.partials.folder.consultation')
            @endif

            {{-- TAB 3: REFRACTION --}}
            @if($activeTab === 'refraction')
                @include($folderClassic ? 'livewire.doctor.partials.folder-classic.refraction' : 'livewire.doctor.partials.folder.refraction')
            @endif

            {{-- TAB 4: MANAGEMENT (tab key "prescription"): glasses and drugs, then follow-up, scans, referral and the note to the patient --}}
            @if($activeTab === 'prescription')
                @include($folderClassic ? 'livewire.doctor.partials.folder-classic.management' : 'livewire.doctor.partials.folder.management')
            @endif

            {{-- TAB 5: CLINICAL DOCUMENTS (tab key "bills") --}}
            @if($activeTab === 'bills')
                @include($folderClassic ? 'livewire.doctor.partials.folder-classic.documents' : 'livewire.doctor.partials.folder.documents')
            @endif
        </div>
    </div>
</div>
</div>

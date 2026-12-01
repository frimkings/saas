<div class="clinic-ui ui-page space-y-5">
    @include('livewire.optical.partials.order-ui')
    {{-- Shown at a branch with no lab of its own: the clinic's lab branch makes its glasses. --}}
    <div class="ui-heading">
        <h1 class="text-xl font-bold text-slate-900">Lab Workbench</h1>
        <p class="ui-muted text-sm">{{ $here?->name }} has no optical lab.</p>
    </div>

    <section class="ui-panel bg-white p-5 max-w-2xl">
        <h2 class="text-base font-bold text-slate-900"><i class="fas fa-code-branch mr-1 text-indigo-700"></i> {{ $here?->name }} glasses are made at the {{ $labBranch->name }} lab</h2>
        <ul class="mt-3 space-y-2 text-sm text-slate-700 list-disc pl-5">
            <li>Create the order as usual, with <b>Who makes the glasses?</b> set to <b>Our {{ $labBranch->name }} lab</b>, or press <b>Send to {{ $labBranch->name }} lab</b> on a Pending order.</li>
            <li>The {{ $labBranch->name }} lab makes them and sends them back. You are told when they leave.</li>
            <li>When the glasses arrive, check them and mark the order <b>Ready</b>. The patient can then collect them here.</li>
        </ul>
        <div class="mt-4 flex flex-wrap gap-2">
            <a href="{{ route('optical.orders') }}" class="oo-btn primary" style="padding:9px 14px"><i class="fas fa-clipboard-list"></i> Orders</a>
            <a href="{{ route('optical.jobs') }}" class="oo-btn" style="padding:9px 14px"><i class="fas fa-hourglass-half"></i> Job Tracking</a>
        </div>
    </section>
</div>

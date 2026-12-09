{{-- Wider screens: shrink the side menu to icons or open it full again (resources/js/sidebar.js).
     Inside the layout's appSidebar() scope. Once, for people who know their way round, a note says
     the menu can be shrunk; it never shrinks by itself. $button: colours for the layout's top bar. --}}
<div class="relative hidden md:block" data-tour="nav-toggle">
    <button type="button" x-on:click="toggle()" :aria-pressed="mini.toString()"
            :aria-label="mini ? 'Show the full menu' : 'Shrink the menu to icons'" :title="(mini ? 'Show the full menu' : 'Shrink the menu to icons') + ' (Ctrl+B)'"
            class="flex h-9 w-9 items-center justify-center rounded-md {{ $button }}">
        <i class="fas" :class="mini ? 'fa-indent' : 'fa-outdent'" aria-hidden="true"></i>
    </button>
    <div x-show="hint && ! tour" x-cloak x-transition.opacity role="status"
         class="absolute left-0 top-11 z-50 w-72 rounded-lg border border-slate-200 bg-white p-3 text-left text-sm text-slate-700 shadow-lg">
        <span class="absolute -top-1.5 left-3 h-3 w-3 rotate-45 border-l border-t border-slate-200 bg-white" aria-hidden="true"></span>
        <p class="m-0 font-semibold text-slate-800">Need more room?</p>
        <p class="m-0 mt-1 text-slate-600">This button shrinks the menu to icons, so pages like the till get more space. Click it again (or press Ctrl+B) to bring the full menu back.</p>
        <div class="mt-3 flex justify-end gap-2">
            <button type="button" x-on:click="dismissHint()" class="h-8 rounded-md px-3 text-slate-600 hover:bg-slate-100">Keep full menu</button>
            <button type="button" x-on:click="toggle()" class="h-8 rounded-md bg-teal-600 px-3 font-semibold text-white hover:bg-teal-700">Try it</button>
        </div>
    </div>
</div>

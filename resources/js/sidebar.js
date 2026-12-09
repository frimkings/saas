/**
 * The side menu on wider screens: full (icons and words) or shrunk to a strip of icons, to give busy
 * pages like the till more room. Each person's choice is kept on their account, so the page opens the
 * way they left it on any device; the app never shrinks it by itself.
 *
 * In the strip, a menu group opens as a small pop-out list beside its icon. A guided tour shows the
 * full menu while it runs (its steps point at the words), then puts the strip back.
 */
const save = (body) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    fetch('/context/sidebar', {
        method: 'POST', keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
        body: JSON.stringify(body),
    }).catch(() => {});
};

window.appSidebar = (mini, hint = false) => ({
    nav: false,          // the phone drawer
    mini,                // shrunk to icons (wider screens only)
    tour: false,         // a guided tour is running: show the full menu
    hint,                // the one-time "you can shrink this" note
    fly: null,           // the group whose pop-out is open
    flyTop: 0,

    get compact() { return this.mini && ! this.tour; },

    init() {
        window.addEventListener('guide-tour:started', () => { this.tour = true; this.fly = null; });
        window.addEventListener('guide-tour:closed', () => { this.tour = false; });
        window.addEventListener('keydown', (event) => {
            if (! (event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'b' || event.altKey || event.shiftKey) return;
            if (event.target.isContentEditable || window.innerWidth < 768) return;
            event.preventDefault();
            this.toggle();
        });
    },

    toggle() {
        this.mini = ! this.mini;
        this.fly = null;
        this.hint = false;
        save({ collapsed: this.mini });
    },

    dismissHint() {
        this.hint = false;
        save({ hint: 'seen' });
    },

    // A group in the strip: open its pop-out beside the icon (or close it if it is open).
    openFly(key, el) {
        if (this.fly === key) { this.fly = null; return; }
        const box = el.getBoundingClientRect();
        this.flyTop = Math.max(8, Math.min(box.top, window.innerHeight - 260));
        this.fly = key;
    },
});

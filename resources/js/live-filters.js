/**
 * Lists that filter as you type.
 *
 * Every list in the product filters through the one filter bar (the
 * x-filter-bar component), which is an ordinary form: fill it in, press the
 * button, the page comes back filtered. This keeps that form and removes the
 * button press. Typing in a box, choosing from a dropdown or picking a date
 * asks the server for the same page with those filters, and puts the answer
 * in place of what is on the screen — the heading, the count, the list, the
 * page numbers — without the page blinking or the cursor leaving the box.
 * The box being typed in is never replaced, only what is around it: a new box
 * in its place loses letters typed meanwhile, and the cursor with them.
 *
 * The server still does the filtering, exactly as it does for the button, so
 * a list of ten thousand rows is searched properly and not just the page that
 * happens to be on screen. The address bar follows, so a filtered list can
 * still be bookmarked, reloaded or sent to someone.
 *
 * If anything goes wrong — the session has ended, the server is unreachable —
 * the browser is simply sent to the filtered address the ordinary way.
 */
const TYPING_PAUSE = 400;

let timer = null;
let inFlight = null;
// While the list is being changed, a field that goes may still say it changed.
let swapping = false;

function addressFor(form) {
    const params = new URLSearchParams();

    // Blank boxes are left out, so the address stays as short as the filter.
    for (const [name, value] of new FormData(form)) {
        if (typeof value === 'string' && value.trim() !== '') params.append(name, value);
    }

    const base = (form.getAttribute('action') || window.location.pathname).split('?')[0];
    const query = params.toString();

    return query === '' ? base : base + '?' + query;
}

/** Menus and calendars drawn outside the list for fields that are about to go. */
function clearFloating(root) {
    root.querySelectorAll('select, input').forEach(field => field._floating?.remove());
}

function clearFloatingIn(node) {
    if (node.nodeType !== Node.ELEMENT_NODE) return;

    node._floating?.remove();
    clearFloating(node);
}

const TYPED = 'input:not([type=checkbox]):not([type=radio]):not([type=date]):not([type=month]):not([type=hidden]), textarea';

/** An element and everything it sits in, up to the top, outermost first. */
function pathTo(element, top) {
    const path = [];

    for (let at = element; at && at !== top; at = at.parentElement) path.unshift(at);

    return path;
}

/**
 * Put the fresh page in around one box, which stays as it is. Says no, and
 * changes nothing, when the two pages are not built alike around that box.
 */
function swapAround(field, main, freshField, fresh) {
    const old = pathTo(field, main);
    const next = pathTo(freshField, fresh);

    if (old.length !== next.length || old.some((element, i) => element.tagName !== next[i].tagName)) return false;

    old.forEach((element, i) => {
        const twin = next[i];

        while (element.previousSibling) { clearFloatingIn(element.previousSibling); element.previousSibling.remove(); }
        while (element.nextSibling) { clearFloatingIn(element.nextSibling); element.nextSibling.remove(); }

        const before = [];
        const after = [];

        for (let at = twin.previousSibling; at; at = at.previousSibling) before.unshift(at);
        for (let at = twin.nextSibling; at; at = at.nextSibling) after.push(at);

        element.before(...before);
        element.after(...after);

        if (element !== field && element.className !== twin.className) element.className = twin.className;
    });

    return true;
}

async function refresh(form) {
    // Replaced since it asked: whatever took its place answers for itself.
    if (! form.isConnected) return;

    const url = addressFor(form);
    const main = form.closest('main');

    if (! main) {
        window.location.assign(url);
        return;
    }

    inFlight?.abort();
    inFlight = new AbortController();

    const index = [...main.querySelectorAll('form[data-live-filter]')].indexOf(form);

    let page;

    try {
        const response = await fetch(url, {
            signal: inFlight.signal,
            credentials: 'same-origin',
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        });

        // Sent somewhere else (signed out, a security check): go there properly.
        if (! response.ok || new URL(response.url).pathname !== new URL(url, window.location.origin).pathname) {
            window.location.assign(url);
            return;
        }

        page = new DOMParser().parseFromString(await response.text(), 'text/html');
    } catch (error) {
        if (error.name !== 'AbortError') window.location.assign(url);

        return;
    }

    const fresh = page.querySelector('main');

    if (! fresh) {
        window.location.assign(url);
        return;
    }

    // Gone from the page while the answer was on its way.
    if (! form.isConnected) return;

    // The box the cursor is in now, not when the question was asked.
    const active = document.activeElement;
    const field = active?.name && form.contains(active) ? active : null;
    const twinOf = (root, name) => {
        const again = [...root.querySelectorAll('form[data-live-filter]')][index];

        return again ? [...again.elements].find(element => element.name === name) : null;
    };
    const twin = field?.matches(TYPED) ? twinOf(fresh, field.name) : null;

    swapping = true;

    try {
        if (! twin || ! swapAround(field, main, twin, fresh)) {
            clearFloating(main);
            main.innerHTML = fresh.innerHTML;

            if (field) twinOf(main, field.name)?.focus({ preventScroll: true });
        }
    } finally {
        swapping = false;
    }

    // The heading above the list often says what is being shown.
    const heading = document.querySelector('[data-live-header]');
    const freshHeading = page.querySelector('[data-live-header]');

    if (heading && freshHeading) heading.innerHTML = freshHeading.innerHTML;

    if (page.title) document.title = page.title;

    window.history.replaceState(null, '', url);
}

function schedule(form, wait) {
    clearTimeout(timer);
    timer = setTimeout(() => refresh(form), wait);
}

export function startLiveFilters() {
    // The button is not needed once filtering answers each keystroke.
    document.documentElement.classList.add('live-filters');

    document.addEventListener('input', event => {
        const form = event.target.closest?.('form[data-live-filter]');

        if (swapping || ! form || ! event.target.name) return;

        // A box being typed in waits for a pause; anything chosen goes at once.
        const typed = event.target.matches(TYPED);

        schedule(form, typed ? TYPING_PAUSE : 0);
    });

    document.addEventListener('change', event => {
        const form = event.target.closest?.('form[data-live-filter]');

        if (swapping || ! form || ! event.target.name) return;

        // Leaving a box whose answer is already on the page asks nothing again.
        if (addressFor(form) === window.location.pathname + window.location.search) return;

        schedule(form, 0);
    });

    // Enter still works, and answers at once.
    document.addEventListener('submit', event => {
        const form = event.target.closest?.('form[data-live-filter]');

        if (! form) return;

        event.preventDefault();
        schedule(form, 0);
    });
}

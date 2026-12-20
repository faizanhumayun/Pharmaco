/**
 * The entry windows that open over a page (Add a product, Add a company).
 *
 * While one is open the keyboard belongs to it: F2 and F9 do nothing to the
 * page behind, and Escape closes a list that is open before it closes the
 * window. With two open, Escape is for the one on top.
 *
 * This also knows whether the page behind holds anything typed and not saved,
 * so a window that refreshes the page when it closes can leave it alone.
 */
const open = [];

const PAGE_KEYS = ['F2', 'F9'];
const LISTS = '[data-kebab-wrap][role="listbox"], [data-date-wrap].fixed, [role="dialog"] ul[role="listbox"]';

/** Anything entered on the page itself since it was loaded. */
let touched = false;
/** What `touched` was before the click now being handled. */
let before = false;

const listOpen = () => [...document.querySelectorAll(LISTS)].some(list => list.getClientRects().length > 0);

/** On the page, and not in a window over it or in a filter that only looks things up. */
const onPage = target => Boolean(target?.closest?.('main'))
    && ! target.closest('[role="dialog"], form[method="get" i]');

function enters(event) {
    if (onPage(event.target)) touched = true;
}

function onClick(event) {
    before = touched;

    // Rows are also added and removed by buttons, with nothing typed. The
    // dropdowns' and calendars' own buttons say so when a value is chosen.
    const button = event.target.closest?.('button[type="button"]');
    if (button && ! button.closest('[data-kebab-wrap], [data-date-wrap]')) enters(event);
}

function onKey(event) {
    const top = open[open.length - 1];
    if (! top) return;

    if (PAGE_KEYS.includes(event.key)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    } else if (event.key === 'Escape' && ! listOpen()) {
        event.preventDefault();
        event.stopImmediatePropagation();
        top.escape();
    }
}

export function startPopUps() {
    window.addEventListener('keydown', onKey, true);
    document.addEventListener('input', enters, true);
    document.addEventListener('change', enters, true);
    document.addEventListener('click', onClick, true);

    // A click that only opened one of these windows entered nothing.
    for (const name of ['add-product', 'add-company']) {
        window.addEventListener(name, () => { touched = before; });
    }

    window.popUps = {
        opened(popUp) { if (! open.includes(popUp)) open.push(popUp); },
        closed(popUp) { const at = open.indexOf(popUp); if (at >= 0) open.splice(at, 1); },
        anyOpen: () => open.length > 0,
        pageHasEntries: () => touched,
    };
}

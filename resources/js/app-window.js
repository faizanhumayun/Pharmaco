/**
 * Links that open beside the page, when Pharmaco runs in a window of its own.
 *
 * The shop's desktop icon opens Pharmaco with no tabs and no address bar. Such
 * a window has nowhere to put a new tab, so the browser opens an ordinary
 * browser window instead. Here the link opens a second Pharmaco window, as
 * bare as the first. In an ordinary browser nothing changes: a tab is a tab.
 */
const ownWindow = () => ! window.matchMedia('(display-mode: browser)').matches;

function onClick(event) {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

    const link = event.target.closest?.('a[target="_blank"][href]');
    if (! link || link.hasAttribute('download') || link.origin !== window.location.origin || ! ownWindow()) return;

    const { availWidth: width, availHeight: height, availLeft: left = 0, availTop: top = 0 } = window.screen;
    const opened = window.open(link.href, '_blank', `popup,width=${width},height=${height},left=${left},top=${top}`);

    // Refused: the link does what it would have done.
    if (opened) event.preventDefault();
}

/*
 * ONE WORKSPACE WINDOW
 *
 * Every workspace page (body[data-workspace], the business's id) answers when
 * another window asks whether the workspace is open. POS asks on its way out:
 * if it is, POS closes and the person is back where they were. Loading the
 * dashboard into the POS window would leave one more of them open each time.
 */
const channelFor = (business) => ('BroadcastChannel' in window ? new BroadcastChannel('pharmaco-workspace-' + business) : null);

function answerForWorkspace() {
    const business = document.body?.dataset.workspace;
    const channel = business ? channelFor(business) : null;
    if (! channel) return;

    channel.onmessage = ({ data }) => {
        if (data === 'anyone?') channel.postMessage('here');

        // Come back to from POS: the figures on it are from before the sales.
        // Left alone while something is being entered on it.
        if (data?.refresh === window.location.pathname && ! window.popUps?.anyOpen() && ! window.popUps?.pageHasEntries()) {
            window.location.reload();
        }
    };
}

/** The window this one was opened from, while it is still there. */
function openedFrom() {
    try {
        return window.opener && ! window.opener.closed ? window.opener : null;
    } catch (e) {
        return null;
    }
}

function workspaceIsOpen(business) {
    const channel = channelFor(business);
    if (! channel) return Promise.resolve(false);

    return new Promise((resolve) => {
        const done = (open) => { clearTimeout(timer); channel.close(); resolve(open); };
        const timer = setTimeout(() => done(false), 300);

        channel.onmessage = ({ data }) => { if (data === 'here') done(true); };
        channel.postMessage('anyone?');
    });
}

/** Leaves this window for the workspace already open, or goes to `url` here. */
window.backToWorkspace = async (url, business) => {
    const from = openedFrom();

    if (from || await workspaceIsOpen(business)) {
        const channel = channelFor(business);
        channel?.postMessage({ refresh: new URL(url, window.location.href).pathname });
        channel?.close();

        try { from?.focus(); } catch (e) { /* closing this one shows it */ }
        window.close();
        // Still here: the browser would not close it.
        await new Promise((resolve) => setTimeout(resolve, 400));
        if (window.closed) return;
    }

    window.location.href = url;
};

export function startAppWindow() {
    document.addEventListener('click', onClick);

    if (document.body) answerForWorkspace();
    else document.addEventListener('DOMContentLoaded', answerForWorkspace);
}

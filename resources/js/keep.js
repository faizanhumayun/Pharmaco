/**
 * One request that keeps, or removes, what is being typed on a screen.
 *
 * Gives the answer, or null when it did not work: the screen goes on either
 * way and tries again later, so nothing here is ever thrown.
 */
window.sendKept = async (method, url, data = null) => {
    const body = data ? JSON.stringify(data) : undefined;

    try {
        const response = await fetch(url, {
            method, body,
            headers: {
                'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            credentials: 'same-origin',
            // Outlives the page when it is closed; browsers cap the size of those.
            keepalive: new Blob([body ?? '']).size < 60000,
            signal: AbortSignal.timeout?.(10000),
        });

        // Already gone is as good as removed.
        if (method === 'DELETE' && response.status === 404) return {};

        return response.ok ? await response.json() : null;
    } catch (e) {
        return null;
    }
};

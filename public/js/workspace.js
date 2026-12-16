(() => {
    const refreshInterval = 10000;
    const idleInterval = 30000;

    window.pollVisible = (refresh) => {
        let delay = refreshInterval;
        let lastStarted = Date.now();
        let timer;
        let request;

        const schedule = (wait = delay) => {
            window.clearTimeout(timer);
            if (document.visibilityState === 'visible' && !request) {
                timer = window.setTimeout(run, wait);
            }
        };

        const run = async () => {
            if (document.visibilityState !== 'visible' || request) {
                return;
            }

            lastStarted = Date.now();
            request = new AbortController();
            try {
                const changed = await refresh(request.signal);
                delay = changed ? refreshInterval : Math.min(delay * 2, idleInterval);
            } catch (error) {
                if (!request.signal.aborted) {
                    delay = idleInterval;
                    console.error('Unable to refresh this page section.', error);
                }
            } finally {
                request = null;
                schedule();
            }
        };

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                window.clearTimeout(timer);
                request?.abort();
            } else {
                delay = refreshInterval;
                schedule(Math.max(0, refreshInterval - (Date.now() - lastStarted)));
            }
        });
        schedule();
    };

    const pendingForms = new WeakSet();
    document.addEventListener('click', async (event) => {
        const open = event.target.closest('[data-panel-open]');
        if (open) {
            document.getElementById(open.dataset.panelOpen)?.showModal();
        }
        const close = event.target.closest('[data-panel-close]');
        if (close) {
            event.preventDefault();
            close.closest('dialog')?.close();
        }

        const link = event.target.closest('a[data-panel-load]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        const region = link.closest('[data-panel-region]');
        const dialog = region.querySelector('dialog[data-panel-loader]');
        if (dialog.open) {
            return;
        }
        const content = dialog.querySelector('[data-panel-content]');
        content.textContent = 'Loading…';
        dialog.showModal();
        try {
            const response = await fetch(link.href);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const form = page.querySelector('main form');
            if (!response.ok || !form) {
                throw new Error('The form could not be loaded.');
            }
            form.dataset.panelSubmit = '';
            const cancel = form.querySelector('.warehouse-form-actions a');
            if (cancel) {
                cancel.dataset.panelClose = '';
            }
            const heading = page.querySelector('main h1');
            content.replaceChildren(...[heading, form].filter(Boolean));
        } catch (error) {
            content.textContent = error.message;
        }
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (event.defaultPrevented || !form.matches('[data-panel-submit]')) {
            return;
        }
        event.preventDefault();
        if (pendingForms.has(form)) {
            return;
        }
        const region = form.closest('[data-panel-region]');
        const dialog = form.closest('dialog');
        const status = dialog?.querySelector('[data-panel-error]') ?? region.querySelector('[data-panel-status]');
        const body = new FormData(form, event.submitter ?? undefined);
        pendingForms.add(form);
        form.setAttribute('aria-busy', 'true');
        status.hidden = true;

        try {
            const response = await fetch(form.action, {
                method: 'POST', body, headers: { Accept: 'application/json' },
            });
            if (response.status === 422) {
                const result = await response.json();
                throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'Check the form values.');
            }
            if (!response.ok) {
                throw new Error('The request could not be saved.');
            }
            const refreshUrl = form.hasAttribute('data-panel-follow') && response.redirected ? response.url : location.href;
            const updated = await fetch(refreshUrl);
            const page = new DOMParser().parseFromString(await updated.text(), 'text/html');
            const replacement = [...page.querySelectorAll('[data-panel-region]')]
                .find((candidate) => candidate.dataset.panelRegion === region.dataset.panelRegion);
            if (!updated.ok || !replacement) {
                throw new Error('Saved. Reload this page to see the updated records.');
            }
            dialog?.close();
            region.replaceWith(replacement);
            if (refreshUrl !== location.href && new URL(refreshUrl).origin === location.origin) {
                history.replaceState(null, '', refreshUrl);
            }
            const message = replacement.querySelector('[data-panel-status]');
            if (message) {
                message.hidden = false;
                message.textContent = 'Saved.';
            }
        } catch (error) {
            status.textContent = error.message;
            status.hidden = false;
        } finally {
            pendingForms.delete(form);
            form.removeAttribute('aria-busy');
        }
    });

    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || form.getAttribute('method')?.toLowerCase() !== 'post' ||
            form.getAttribute('target') || event.submitter?.formTarget) {
            return;
        }
        if (pendingForms.has(form)) {
            event.preventDefault();
            return;
        }

        pendingForms.add(form);
        form.dataset.submitting = '';
        form.setAttribute('aria-busy', 'true');
        if (event.submitter) {
            event.submitter.dataset.requestPending = '';
        }
    });

    window.addEventListener('click', (event) => {
        const link = event.target.closest('.side-link[href], .side-sublink[href]');
        if (link && link.origin === location.origin && !link.target && !link.hasAttribute('download') &&
            !event.defaultPrevented && event.button === 0 && !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            link.dataset.requestPending = '';
        }
    });

    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-submitting]').forEach((form) => {
            pendingForms.delete(form);
            form.removeAttribute('aria-busy');
            delete form.dataset.submitting;
        });
        document.querySelectorAll('[data-request-pending]').forEach((control) => {
            delete control.dataset.requestPending;
        });
    });
})();

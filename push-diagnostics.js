(() => {
    const panel = 'details[data-sv-push]';
    function filter(root) {
        const query = root.querySelector('[data-find]')?.value.trim().toLowerCase() || '';
        for (const device of root.querySelectorAll('[data-device]')) {
            device.hidden = !device.textContent.toLowerCase().includes(query);
        }
    }
    async function load(root, device) {
        if (root.inert || root.getAttribute('aria-busy') === 'true') return;
        const body = new URLSearchParams({action:'serviam_push_diagnostics', nonce:root.dataset.nonce});
        if (device) {
            const choice = device.querySelector('select');
            if (!confirm('Send a practice alert for “' + choice.selectedOptions[0].text + '” to ' +
                device.querySelector('summary').textContent + '?')) return;
            body.set('target',device.dataset.device);
            body.set('type',choice.value);
        }
        const status = root.querySelector('[role=status]');
        const results = root.querySelector('[data-results]');
        root.setAttribute('aria-busy','true');
        status.textContent = device ? 'Sending test…' : 'Checking devices…';
        try {
            const response = await fetch(root.dataset.svPush,{method:'POST',credentials:'same-origin',body});
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error();
            const query = results.querySelector('[data-find]')?.value || '';
            const open = new Set([...results.querySelectorAll('[data-device][open]')].map(d => d.dataset.device));
            results.innerHTML = result.data.html;
            const input = results.querySelector('[data-find]');
            if (input) input.value = query;
            filter(root);
            for (const d of results.querySelectorAll('[data-device]')) {
                d.open = open.has(d.dataset.device);
                if (d.dataset.device === body.get('target') && d.querySelector('select')) {
                    d.querySelector('select').value = body.get('type');
                }
            }
            status.textContent = result.data.message || '';
        } catch {
            status.textContent = 'Unable to confirm the result. Refresh the dashboard and check recent activity.';
        } finally {
            root.removeAttribute('aria-busy');
        }
    }
    document.addEventListener('toggle', e => {
        if (e.target.matches?.(panel) && e.target.open) load(e.target);
    },true);
    document.addEventListener('input', e => {
        const root = e.target.closest(panel);
        if (root && e.target.matches('[data-find]')) filter(root);
    });
    document.addEventListener('click', e => {
        const root = e.target.closest(panel);
        if (root && e.target.closest('[data-refresh],[data-send]')) load(root,e.target.closest('[data-device]'));
    });
})();

function serviamLeaderMembers(scope) {
scope.querySelectorAll('[data-request-history]').forEach(panel => {
    const filter = panel.querySelector('select');
    if (!filter) return;
    const rows = panel.querySelectorAll('[data-status]');
    const update = () => {
        let shown = 0;
        for (const row of rows) {
            row.hidden = !!filter.value && filter.value !== row.dataset.status;
            if (!row.hidden) shown++;
        }
        panel.querySelector('[role=status]').hidden = shown > 0;
        panel.querySelector('[tabindex]').scrollTop = 0;
    };
    filter.addEventListener('change', update);
    update();
});

scope.querySelectorAll('[data-leader-members]').forEach(panel => {
    const form = panel.querySelector('form');
    const input = form.querySelector('input[type=search]');
    const results = form.elements.member;
    const submit = form.querySelector('button');
    const status = form.querySelector('[role=status]');
    let timer, serial = 0;
    input.addEventListener('input', () => {
        clearTimeout(timer);
        const request = ++serial;
        const query = input.value.trim();
        submit.disabled = results.disabled = true;
        results.replaceChildren(new Option('Choose a minister', ''));
        status.textContent = query.length < 2 ? 'Enter at least two letters.' : 'Searching…';
        if (query.length < 2) return;
        timer = setTimeout(async () => {
            try {
                const body = new URLSearchParams({
                    action: 'serviam_member_search', query,
                    role: form.elements.role.value, portal_token: form.elements.portal_token.value
                });
                const response = await fetch(panel.dataset.leaderMembers, {method:'POST', body});
                const json = await response.json();
                if (request !== serial) return;
                if (!json.success) {status.textContent = json.data; return;}
                const rows = json.data;
                for (const [id,name] of rows) results.add(new Option(name,id));
                results.disabled = !rows.length;
                status.textContent = rows.length ? 'Select a match below. Refine your search if needed.' : 'No matching active ministers outside this ministry.';
            } catch {
                if (request === serial) status.textContent = 'Search unavailable. Refresh and try again.';
            }
        },250);
    });
    results.addEventListener('change', () => {submit.disabled = !results.value;});
    form.addEventListener('submit', event => {
        if (results.disabled || !results.value) event.preventDefault();
    });
});
}
serviamLeaderMembers(document);

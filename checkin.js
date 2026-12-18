const dialog = document.querySelector('dialog[aria-labelledby="confirm-name"]');
const headcounts = document.querySelector('#count-dialog');
if (headcounts) {
    const form = headcounts.querySelector('form');
    const service = form.elements.headcount_event;
    const input = form.elements.headcount;
    const status = form.querySelector('[role=status]');
    const clear = form.querySelector('[data-clear]');
    const open = document.querySelector('#count-open');
    function showCount() {
        const option = service.selectedOptions[0];
        input.value = option.dataset.count || '';
        input.disabled = !service.value;
        clear.hidden = input.value === '';
        status.textContent = clear.hidden ? '' : 'Recorded count: ' + input.value;
    }
    open.onclick = () => {
        showCount();
        headcounts.showModal();
        if (service.value) input.focus();
    };
    service.onchange = showCount;
    form.querySelector('[data-close]').onclick = () => headcounts.close();
    async function save(remove) {
        const option = service.selectedOptions[0];
        const data = new FormData(form);
        data.set('count_nonce', option.dataset.nonce);
        data.set('count_revision', option.dataset.revision);
        if (remove) data.set('clear_count','1');
        const buttons = form.querySelectorAll('button');
        buttons.forEach(button => button.disabled = true);
        service.disabled = input.disabled = true;
        status.textContent = 'Saving…';
        try {
            let count = remove ? null : Number(input.value);
            if (live) {
                const response = await fetch(form.action,{method:'POST',body:data});
                const result = await response.json();
                if (!result.success) {
                    status.textContent = result.data;
                    return;
                }
                count = result.data.count;
                option.dataset.revision = result.data.revision;
            }
            option.dataset.count = count ?? '';
            showCount();
            status.textContent = (live ? '' : 'Practice · ') + (remove ? 'Count cleared.' : 'Saved attendance: ' + count);
            form.querySelector('[data-close]').textContent = 'Done';
        } catch {
            status.textContent = 'Could not confirm the save. Refresh and check the count.';
        } finally {
            buttons.forEach(button => button.disabled = false);
            service.disabled = input.disabled = false;
        }
    }
    form.onsubmit = event => {
        event.preventDefault();
        save(false);
    };
    clear.onclick = () => {
        if (confirm('Clear the recorded count for this service?')) save(true);
    };
}
const live = document.body.dataset.mode === 'live';
if (location.hash.startsWith('#enable=')) history.replaceState(null,'',location.pathname+location.search);












let pending;
const used = new Set();
document.querySelectorAll('main form').forEach(form => {
    const search = form.querySelector('input[type=search]');
    if (!search) return;
    const results = form.querySelector('.matches');
    const replacement = form.elements.namedItem('replacement');
    const details = form.querySelector('details');
    const name = form.querySelector('.tile span').textContent;
    let timer, request;
    function confirmPerson(person) {
        replacement.value = person?.id || '';
        pending = {form, person};
        dialog.returnValue = 'cancel';
        dialog.querySelector('h2').textContent = person
            ? 'Sign in as ' + person.label + ' for ' + name + '?'
            : 'Sign in as ' + name + '?';
        dialog.showModal();
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (document.activeElement !== search) confirmPerson(null);
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    details.addEventListener('toggle', () => {
        if (details.open) {
            document.querySelectorAll('main details[open]').forEach(other => {
                if (other !== details) other.open = false;
            });
            search.focus();
        } else {
            clearTimeout(timer);
            request?.abort();
            search.value = '';
            results.replaceChildren();
        }
    });
    search.addEventListener('input', () => {
        clearTimeout(timer);
        request?.abort();
        results.replaceChildren();
        const term = search.value.trim();
        if (!term) return;
        results.textContent = 'Searching…';
        timer = setTimeout(async () => {
            request = new AbortController();
            const {signal} = request;
            const body = new FormData(form);
            body.set('lookup', term);
            try {
                const response = await fetch(form.action, {method:'POST', body, signal});
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (signal.aborted) return;
                results.replaceChildren();
                result.data.forEach(person => {
                    if (used.has(form.dataset.role + ':' + person.id)) return;
                    const choice = document.createElement('button');
                    choice.type = 'button';
                    choice.className = 'cover';
                    choice.textContent = person.label;
                    choice.addEventListener('click', () => confirmPerson(person));
                    results.append(choice);
                });
                if (!results.childElementCount) results.textContent = 'No eligible minister found. Try another spelling.';
                else if (result.data.length === 12) results.append('Type more letters to narrow the list.');
            } catch (error) {
                if (!signal.aborted) results.textContent = 'Search unavailable. Refresh the page and try again.';
            }
        }, 220);
    });
});
dialog.addEventListener('close', () => {
    if (!pending) return;
    const {form, person} = pending;
    pending = null;
    if (dialog.returnValue !== 'yes') return;
    const button = form.querySelector('.tile');
    button.disabled = true;
    if (live) {
        form.submit();
        return;
    }
    if (person) {
        button.querySelector('span').textContent = person.name;
        used.add(form.dataset.role + ':' + person.id);
    }
    form.querySelector('details')?.remove();
    button.querySelector('b').textContent = '✓ Signed in';
    const bar = document.querySelector('progress');
    bar.value += 1;
    document.getElementById('count').textContent = bar.value;
});
if (live) {
    setInterval(() => {
        if (!dialog.open && !headcounts?.open && !document.hidden && !document.querySelector('details[open]')) location.reload();
    }, 90000);
}

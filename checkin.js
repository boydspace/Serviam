if (location.hash.startsWith('#enable=')) history.replaceState(null,'',location.pathname+location.search);
const dialog = document.querySelector('dialog[aria-labelledby="confirm-name"]');

const live = document.body.dataset.mode === 'live';
const kiosk = document.querySelector('header[data-welcome]')?.dataset;
const welcome = kiosk?.welcome;
let saving = false;
const idleMs = (Number(kiosk?.idleSeconds) || 90) * 1000;
let deadline, idleTimer;
function checkIdle() {
    clearTimeout(idleTimer);
    if (saving || !welcome) return;
    const left = deadline - Date.now();
    if (left > 0) idleTimer = setTimeout(checkIdle, left);
    else location.replace(welcome);
}
function activity() {
    deadline = Date.now() + idleMs;
    checkIdle();
}
if (welcome) {
    for (const event of ['pointerdown','keydown','input','scroll','click']) {
        document.addEventListener(event, activity, {capture:true,passive:true});
    }
    document.addEventListener('visibilitychange', checkIdle);
    window.addEventListener('pageshow', checkIdle);
    activity();
}
const headcounts = document.querySelector('#count-dialog');
if (headcounts && !headcounts.querySelector('[name=headcount_event]')) {
    document.querySelector('#count-open').onclick = () => headcounts.showModal();
} else if (headcounts) {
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
        form.querySelector('[type=submit]').disabled = !service.value;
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
        saving = true;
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
            saving = false;
            activity();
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

if (headcounts && location.hash === '#attendance') {
    history.replaceState(null, '', location.pathname + location.search);
    document.querySelector('#count-open').click();
}
let pending;
const used = new Set();
document.querySelectorAll('main form').forEach(form => {
    const search = form.querySelector('input[type=search]');
    if (!search) return;
    const results = form.querySelector('.matches');
    const replacement = form.elements.namedItem('replacement');
    const details = form.querySelector('details');
    const tile = form.querySelector('.tile');
    const undo = form.querySelector('[data-undo]');
    const initial = tile.querySelector('span').textContent;
    const vacant = tile.disabled;
    tile.addEventListener('click', () => {
        if (!undo.hidden) details.open = !details.open;
    });
    undo.addEventListener('click', () => confirmPerson(null));
    let timer, request;
    function confirmPerson(person) {
        replacement.value = person?.id || '';
        pending = {form, person};
        dialog.returnValue = 'cancel';
        const name = tile.querySelector('span').textContent;
        dialog.querySelector('[value=yes]').textContent = undo.hidden ? 'Yes, sign me in' : person ? 'Replace minister' : 'Undo sign-in';
        dialog.querySelector('h2').textContent = !undo.hidden
            ? (person ? 'Replace ' + name + ' with ' + person.label + '?' : 'Undo sign-in for ' + name + '?')
            : person
            ? 'Sign in as ' + person.label + ' for ' + name + '?'
            : 'Sign in as ' + name + '?';
        dialog.showModal();
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (undo.hidden && document.activeElement !== search) confirmPerson(null);
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    details.addEventListener('toggle', () => {
        if (!undo.hidden) tile.setAttribute('aria-expanded', String(details.open));
        if (details.open) {
            document.querySelectorAll('main details[open]').forEach(other => {
                if (other !== details) other.open = false;
            });
            if (undo.hidden) search.focus();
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
    form.practice = person => {
        const correcting = !undo.hidden;
        const removing = correcting && !person;
        if (form.dataset.used) used.delete(form.dataset.used);
        form.dataset.used = person ? form.dataset.role + ':' + person.id : '';
        if (person) used.add(form.dataset.used);
        details.open = false;
        undo.hidden = removing;
        tile.type = removing ? 'submit' : 'button';
        tile.disabled = removing && vacant;
        if (removing) tile.removeAttribute('aria-expanded');
        else tile.setAttribute('aria-expanded','false');
        tile.querySelector('span').textContent = person?.name || initial;
        tile.querySelector('b').textContent = removing ? (vacant ? 'Open' : 'Sign in') : '✓ Signed in';
        details.querySelector('summary').textContent = removing ? (vacant ? 'Fill in here' : 'Fill in for ' + initial) : 'Correct sign-in';
        details.querySelector('label span').textContent = removing ? 'Find your name' : 'Choose a replacement';
        const bar = document.querySelector('progress');
        bar.value += removing ? -1 : correcting ? 0 : 1;
        document.getElementById('count').textContent = bar.value;
    };
});
dialog?.addEventListener('close', () => {
    if (!pending) return;
    const {form, person} = pending;
    pending = null;
    if (dialog.returnValue !== 'yes') return;
    const button = form.querySelector('.tile');
    button.disabled = true;
    if (live) {
        clearTimeout(idleTimer);
        form.submit();
        return;
    }
    form.practice(person);
});

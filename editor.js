function parishBindEditor() {
    const board = document.querySelector('#service-board');
    if (!board) return;
    function bindDay(saved) {
    const data = JSON.parse(board.querySelector('#editor-data').textContent);
    const pane = board.querySelector('.people-pane');
    const form = pane.querySelector('form');
    const search = pane.querySelector('input[type=search]');
    const sort = pane.querySelector('#people-sort');
    const eligible = pane.querySelector('input[type=checkbox]');
    const role = pane.querySelector('[name=directory-role]');
    const rows = [...board.querySelectorAll('button.duty-row')];
    const counts = new Map();
    Object.values(data.people).forEach(p => counts.set(p.name, (counts.get(p.name) || 0) + 1));
    const list = pane.querySelector('.candidate-list');
    const ranks = ['', 'Preferred', 'Available', 'Backup'];
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    let current;
    const element = (tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    };
    const action = (label, id) => {
        const button = element('button', label);
        button.type = 'button';
        button.className = 'button';
        button.addEventListener('click', () => save(id));
        return button;
    };
    function save(id) {
        const person = data.people[id]?.name || 'Open position';
        const original = current.querySelector('b').textContent;
        const job = current.querySelector('.duty-label').textContent;
        if (String(id) !== current.dataset.person &&
            !window.confirm(current.dataset.context + '\n' + job + ' · ' + original + ' → ' + person + '\nSave this assignment?')) return;
        form.elements.namedItem('who').value = id;
        form.requestSubmit();
    }
    function refresh() {
        const pool = data.pools[current?.dataset.pool] || {};
        const query = normalize(search.value.trim());
        const results = Object.entries(data.people).filter(([id,p]) => {
            if (eligible?.checked && !pool[id]) return false;
            if (Number(role?.value) && !p.roles.includes(Number(role.value))) return false;
            return normalize(p.name).includes(query);
        });
        results.sort(([a,x],[b,y]) => {
            if (sort.value === 'count' && x.count !== y.count) return x.count - y.count;
            if (sort.value === 'rank' && pool[a] !== pool[b]) return (pool[a] || 9) - (pool[b] || 9);
            return (x.sortName || x.name).localeCompare(y.sortName || y.name);
        });
        const nodes = results.map(([id,p]) => {
            const canAssign = !!pool[id];
            const item = document.createElement(canAssign ? 'button' : 'div');
            item.className = 'candidate';
            if (canAssign) {
                item.type = 'button';
                item.addEventListener('click', () => save(id));
                item.setAttribute('aria-description','Assign to the selected position');
            }
            const text = document.createElement('span');
            const detail = current ? (ranks[pool[id]] || (id === current.dataset.person ? 'Assigned here' : 'Unavailable')) + ' · ' : '';
            text.append(element('b',counts.get(p.name)>1 ? p.name+' (#'+id+')' : p.name),element('small',detail + p.count + (p.count === 1 ? ' assignment' : ' assignments')));
            const initials = p.name.trim().split(/\s+/).slice(0,2).map(word => word.charAt(0)).join('');
            item.append(element('i',initials.toUpperCase()),text,element('small',canAssign ? '+' : ''));
            item.firstElementChild.setAttribute('aria-hidden','true');
            item.lastElementChild.setAttribute('aria-hidden','true');
            item.title = text.firstChild.textContent;
            return item;
        });
        pane.querySelector('.picker-count').textContent = results.length + (results.length === 1 ? ' minister' : ' ministers');
        list.replaceChildren(...nodes);
        list.scrollTop = 0;
        if (!nodes.length) list.append(element('p',query ? 'No matching names.' : 'No eligible ministers for this position.'));
    }
    function select(row, clicked) {
        current = row;
        rows.forEach(other => other.setAttribute('aria-pressed',String(other === row)));
        form.elements.namedItem('event').value = row.dataset.event;
        form.elements.namedItem('slot').value = row.dataset.slot;
        pane.querySelector('.chosen-role').replaceChildren(element('b',row.querySelector('.duty-label').textContent),element('small',row.dataset.context));
        const controls = pane.querySelector('.selected-actions');
        controls.replaceChildren();
        if (row.dataset.person !== '0') {
            if (row.querySelector('small').textContent === 'Auto') controls.append(action('Pin assignment',row.dataset.person));
            controls.append(action('Unassign',0));
        }
        search.value = '';
        refresh();
        if (clicked && matchMedia('(max-width: 740px)').matches) {
            pane.scrollIntoView({block:'start'});
            if (clicked.detail===0) search.focus({preventScroll:true});
        }
    }
    search.addEventListener('input',refresh);
    pane.addEventListener('change',refresh);
    rows.forEach(row => row.addEventListener('click',event => select(row,event)));
    if (rows.length) select(rows.find(row=>saved && row.dataset.event===saved.get('event') && row.dataset.slot===saved.get('slot')) || rows[data.selected],false);
    else {
        sort.querySelector('[value=rank]').remove();
        pane.querySelector('.chosen-role').textContent = board.querySelector('.sv-replace') ? 'Use Change minister beside an assignment to record a replacement.' : 'Reopen the schedule to edit assignments.';
        refresh();
    }
    }
    bindDay();
    const scroll = board.querySelector('.months-scroll');
    const month = scroll.querySelector('.current-month');
    if (month) {
        scroll.scrollTop = month.offsetTop - scroll.offsetTop;
        scroll.scrollLeft = month.offsetLeft - scroll.offsetLeft;
    }
    function remember(date) {
        document.querySelectorAll('.editor-top form[method=post]').forEach(f => {
            const input = f.querySelector('[name=focus_date]') || document.createElement('input');
            input.type = 'hidden';
            input.name = 'focus_date';
            input.value = date;
            f.append(input);
        });
    }
    remember(board.querySelector('[aria-current=date]').dataset.date);
    let pending;
    let writing = false;
    let timer;
    const status = board.querySelector('.day-status');
    board.addEventListener('submit', event => {
        if (!event.target.matches('.people-pane form')) return;
        event.preventDefault();
        if (pending) return;
        const body = new URLSearchParams(new FormData(event.target));
        update(board.querySelector('[aria-current=date]'),body);
    });
    board.addEventListener('click', event => {
        const link = event.target.closest('.date-grid a, .day-switch a, .next-gap');
        if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (!writing) update(link);
    });
    async function update(link, assignment = null) {
        writing = !!assignment;
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const url = new URL(link.href);
        const date = url.searchParams.get('focus_date');
        const target = board.querySelector('[data-date="' + date + '"]');
        const body = assignment || new URLSearchParams(url.search);
        body.set('action',writing?'parish_editor_assign':'parish_editor_day');
        body.set('_ajax_nonce',board.dataset.nonce);
        body.set('revision',board.dataset.revision);
        board.setAttribute('aria-busy','true');
        clearTimeout(timer);
        status.className = writing ? 'day-status saving' : 'day-status';
        status.textContent = writing ? 'Saving assignment…' : '';
        const controls = document.querySelectorAll('.editor-top button,.editor-notes button');
        if (writing) controls.forEach(button => {button.disabled=true;});
        let failure = writing ? 'Could not confirm the change. Check the schedule before retrying.' : 'Could not load the service day.';
        try {
            const response = await fetch(board.dataset.endpoint,{method:'POST',body,signal:controller.signal});
            const result = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !result.success) {
                if (typeof result.data==='string') failure=result.data;
                throw new Error();
            }
            const html = document.createElement('template');
            html.innerHTML = writing ? result.data.html : result.data;
            const fragment = html.content;
            if (!target || !fragment.querySelector('#editor-data')) throw new Error();
            const sort = board.querySelector('#people-sort').value;
            const eligible = board.querySelector('.eligible-check input')?.checked;
            const query = board.querySelector('.people-pane input[type=search]').value;
            const listTop = board.querySelector('.candidate-list').scrollTop;
            if (writing) {
                const {revision,total,open,dayOpen,title,name} = result.data;
                board.dataset.revision = revision;
                document.querySelectorAll('.parish input[name=revision]').forEach(input=>{ input.value=revision; });
                target.className = dayOpen ? 'needs' : 'complete';
                target.title = title;
                target.setAttribute('aria-label',title);
                const coverage = document.querySelector('.coverage');
                coverage.querySelector('progress').value = total-open;
                coverage.querySelector('b').textContent = (total-open)+' of '+total+' filled';
                coverage.querySelector('strong').textContent = open+' open';

                const printed = document.querySelectorAll('.full-print section');
                const service = Array.from(board.querySelectorAll('.service-card')).find(card=>card.querySelector('[data-event]')?.dataset.event===assignment.get('event'));
                if (service) {
                    const offset = Number(service.dataset.printIndex);
                    const label = printed[offset]?.querySelectorAll('p span')[Number(assignment.get('slot'))];
                    if (label) label.textContent=name;
                }
            }
            const gap = fragment.querySelector('.next-gap');
            const x = window.scrollX, y = window.scrollY;
            // Reserve only the visible portion so a shorter day cannot pull the page upward.
            board.style.minHeight = Math.max(0, innerHeight - board.getBoundingClientRect().top) + 'px';
            board.querySelector('.next-gap')?.remove();
            if (gap) status.before(gap);
            for (const selector of ['.day-pane','.people-pane','#editor-data']) {
                board.querySelector(selector).replaceWith(fragment.querySelector(selector));
            }
            board.querySelector('[aria-current=date]').removeAttribute('aria-current');
            target.setAttribute('aria-current','date');
            const ordering = board.querySelector('#people-sort');
            ordering.value = sort;
            const check = board.querySelector('.eligible-check input');
            if (check && eligible !== undefined) check.checked = eligible;
            bindDay(assignment);
            if (writing) {
                const search = board.querySelector('.people-pane input[type=search]');
                search.value = query;
                search.dispatchEvent(new Event('input'));
                board.querySelector('.candidate-list').scrollTop = listTop;
            }
            remember(date);
            history.replaceState(history.state,'',url);
            const cell = target.getBoundingClientRect(), box = scroll.getBoundingClientRect();
            if (cell.top < box.top || cell.bottom > box.bottom) scroll.scrollTop += cell.top - box.top - box.height/2;
            if (cell.left < box.left || cell.right > box.right) scroll.scrollLeft += cell.left - box.left - box.width/2;
            if (link !== target) target.focus({preventScroll:true});
            window.scrollTo(x,y);
            if (writing) {
                status.className='day-status saved';
                status.textContent = assignment.get('who')==='0' ? 'Position reopened' : 'Assignment saved';
                timer=setTimeout(()=>{ status.className='day-status'; status.textContent=''; },2200);
            } else status.textContent = board.querySelector('.day-switch h2').textContent + ' loaded';
        } catch (error) {
            if (controller.signal.aborted) return;
            const retry = document.createElement('a');
            retry.href = link.href;
            retry.textContent = 'Reload this date';
            status.className='day-status';
            status.replaceChildren(failure+' ',retry);
            window.parishDialog?.('Schedule error',failure);
        } finally {
            if (pending === controller) {
                if (writing) controls.forEach(button=>{button.disabled=false;});
                writing=false;
                pending=null;
                board.removeAttribute('aria-busy');
            }
        }
    }
}
parishBindEditor();

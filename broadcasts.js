(() => {
    const reviews = new WeakMap();
    function render(root) {
        const find = selector => root.querySelector(selector);
        const group = find('[data-field=group]').value;
        const level = find('[data-field=level]');
        for (const list of root.querySelectorAll('[data-list]')) list.hidden = list.dataset.list !== group;
        const title = find('[data-field=title]').value.trim();
        const body = find('[data-field=body]').value.trim();
        find('[data-title]').textContent = level.selectedOptions[0].text + ' · ' + (title || 'Notification title');
        find('[data-title]').style.color = level.value === 'emergency' ? '#942e22' : '#25365c';
        find('[data-body]').textContent = body || 'Your message will appear here.';
        find('[data-count]').textContent = title.length + '/60 title · ' + body.length + '/250 message';
        find('[data-review]').hidden = true;
        find('[data-confirm]').checked = false;
        find('[data-emergency]').value = '';
        find('[role=status]').textContent = '';
        reviews.delete(root);
    }
    document.querySelectorAll('[data-broadcast]').forEach(render);
    new MutationObserver(records => {
        for (const record of records) for (const node of record.addedNodes) {
            if (node.nodeType !== 1) continue;
            if (node.matches('[data-broadcast]')) render(node);
            node.querySelectorAll('[data-broadcast]').forEach(render);
        }
    }).observe(document.body,{childList:true,subtree:true});
    document.addEventListener('input',e => {
        const root = e.target.closest('[data-broadcast]');
        if (root && e.target.matches('[data-field],[data-list] input')) render(root);
    });
    document.addEventListener('click',async e => {
        const button = e.target.closest('[data-broadcast] button[data-mode]');
        if (!button) return;
        const root = button.closest('[data-broadcast]');
        const find = selector => root.querySelector(selector);
        const mode = button.dataset.mode;
        const status = find('[role=status]');
        const data = new URLSearchParams({action:'serviam_broadcast',nonce:root.dataset.nonce,mode});
        for (const field of root.querySelectorAll('[data-field]')) {
            if (!field.reportValidity()) return;
            data.set(field.dataset.field,field.value);
        }
        for (const box of root.querySelectorAll('[data-list]:not([hidden]) input:checked')) data.append('ids[]',box.value);
        if (mode === 'send') {
            const review = reviews.get(root);
            if (!review || !find('[data-confirm]').checked ||
                (review.level === 'emergency' && find('[data-emergency]').value !== 'SEND')) {
                status.textContent = 'Complete the confirmation below before sending.';
                return;
            }
            for (const key of ['id','proof','stamp']) data.set(key,review[key]);
            data.set('confirm','yes');
            data.set('emergency',find('[data-emergency]').value);
        }
        render(root);
        const controls = root.querySelectorAll('button, input, select, textarea');
        controls.forEach(c => c.disabled=true);
        status.textContent = mode === 'preview' ? 'Checking registrations…' : 'Sending…';
        try {
            const response = await fetch(root.dataset.broadcast,{method:'POST',credentials:'same-origin',body:data});
            const result = await response.json();
            if (!result.success) {
                status.textContent = result.data || 'Refresh the page and try again.';
                return;
            }
            const row = result.data;
            if (mode === 'preview') {
                reviews.set(root,row);
                find('[data-title]').textContent = row.headline;
                find('[data-body]').textContent = row.body;
                find('[data-summary]').textContent = row.summary;
                find('[data-names]').textContent = row.names.join(', ');
                find('[data-extra]').hidden = row.level !== 'emergency';
                find('[data-review]').hidden = false;
                status.textContent = 'Review the phone preview and audience. This review expires in five minutes.';
            } else {
                status.textContent = row.summary;
                find('[data-history]').innerHTML = row.history;
                if (mode === 'send') {
                    find('[data-field=title]').value = '';
                    find('[data-field=body]').value = '';
                    render(root);
                    status.textContent = row.summary;
                }
            }
        } catch {
            status.textContent = 'Could not confirm the result. Reload and check history before retrying.';
        } finally {
            controls.forEach(c => c.disabled=false);
        }
    });
})();

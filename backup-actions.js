document.addEventListener('click', async event => {
    const button = event.target.closest('[data-cloud-list],[data-cloud-more]');
    if (!button) return;
    const root = button.closest('[data-cloud-browser]');
    const panel = root.closest('[data-sv-backups]');
    const status = root.querySelector('[role=status]');
    const select = root.querySelector('select');
    const more = root.querySelector('[data-cloud-more]');
    const cursor = button === more ? more.dataset.cursor : '';
    const buttons = [...root.querySelectorAll('button')];
    buttons.forEach(item => item.disabled = true);
    status.textContent = 'Looking for cloud backups…';
    if (!cursor) {
        select.replaceChildren();
        select.form.hidden = more.hidden = true;
        more.style.display = 'none';
    }
    try {
        const response = await fetch(panel.dataset.svBackups, {
            method:'POST', credentials:'same-origin',
            body:new URLSearchParams({action:'serviam_cloud_files', nonce:panel.dataset.nonce, more:cursor})
        });
        const result = await response.json();
        if (!result.success) {
            status.textContent = typeof result.data === 'string' ? result.data : 'Refresh the dashboard and try again.';
            return;
        }
        const previous = select.value;
        for (const file of result.data.files) {
            const option = new Option(file.label, file.ticket);
            option.dataset.stamp = file.stamp;
            select.add(option);
        }
        select.replaceChildren(...Array.from(select.options).sort((a,b) => b.dataset.stamp - a.dataset.stamp));
        if (previous) select.value = previous;
        more.dataset.cursor = result.data.more;
        more.hidden = !result.data.more;
        more.style.display = more.hidden ? 'none' : 'inline-block';
        select.form.hidden = !select.length;
        status.textContent = (select.length ? select.length + ' cloud backups listed. Choose a copy to preview.' : 'No supported .parish backups found.') +
            (more.hidden ? '' : ' More files are available.');
    } catch {
        status.textContent = 'Could not load cloud backups. Check your connection and try again.';
    } finally {
        buttons.forEach(item => item.disabled = false);
    }
});

document.addEventListener('click', event => {
    const trigger = event.target.closest('button[data-sv-restore]');
    if (!trigger) return;
    const panel = trigger.closest('[data-sv-backups]');
    const copy = trigger.form.elements.copy_id.selectedOptions[0];
    if (!copy) return;
    const cloud = trigger.hasAttribute('data-cloud-source');
    const dialog = document.createElement('dialog');
    dialog.style.cssText = 'width:min(540px,90vw);max-height:85vh;overflow:auto;border:1px solid #dce1f6;border-radius:14px;padding:24px;color:#283557;background:white;box-sizing:border-box';
    dialog.setAttribute('aria-label','Restore Serviam backup');
    dialog.innerHTML = `<form>
        <h2>Restore Serviam backup</h2>
        <p data-copy></p>
        <label>Original backup password<br><input type="password" autocomplete="off" minlength="12" required autofocus></label>
        <div data-review hidden>
            <p style="white-space:pre-line;overflow-wrap:anywhere"></p>
            <label><input type="checkbox"> I understand this replaces the current Serviam data.</label>
        </div>
        <p role="status" aria-live="polite"></p>
        <button type="button" class="button">Cancel</button>
        <button type="submit" class="button button-primary">Preview restore</button>
    </form>`;
    const form = dialog.querySelector('form');
    const review = form.querySelector('[data-review]');
    const password = form.querySelector('[type=password]');
    const agree = form.querySelector('[type=checkbox]');
    const cancel = form.querySelector('[type=button]');
    const submit = form.querySelector('[type=submit]');
    const status = form.querySelector('[role=status]');
    form.querySelector('[data-copy]').textContent = copy.textContent;
    let token = '', busy = false, restored = false;
    cancel.onclick = () => dialog.close();
    dialog.oncancel = e => { if (busy) e.preventDefault(); };
    dialog.onclose = () => {
        password.value = '';
        dialog.remove();
        if (restored) window.location.reload();
    };
    agree.onchange = () => { submit.disabled = busy || !agree.checked; };
    form.onsubmit = async e => {
        e.preventDefault();
        if (busy || restored || (token && !agree.checked)) return;
        busy = submit.disabled = cancel.disabled = password.readOnly = true;
        status.textContent = token ? 'Restoring…' : 'Verifying backup…';
        try {
            const response = await fetch(panel.dataset.svBackups, {
                method:'POST', credentials:'same-origin',
                body:new URLSearchParams({action:'serviam_dashboard_restore', nonce:trigger.dataset.svRestore,
                    front:panel.dataset.front, copy_id:cloud ? 0 : copy.value, cloud_ticket:cloud ? copy.value : '', backup_password:password.value,
                    step:token?'confirm':'preview', restore_token:token, acknowledge:agree.checked?'yes':''})
            });
            const result = await response.json();
            if (!result.success || !result.data) throw new Error(typeof result.data==='string'?result.data:'');
            if (!token && result.data.token) {
                token = result.data.token;
                password.closest('label').hidden = true;
                review.hidden = false;
                review.querySelector('p').textContent = result.data.summary;
                submit.textContent = 'Restore this backup';
                submit.style.background = '#a42938';
                status.textContent = 'Preview expires in 10 minutes.';
                dialog.scrollTop = 0;
            } else if (token && result.data.message) {
                restored = true;
                password.value = '';
                review.hidden = submit.hidden = true;
                status.textContent = result.data.message;
                cancel.textContent = 'Refresh dashboard';
            } else throw new Error();
        } catch (error) {
            status.textContent = error.message || 'Could not verify the result. Refresh before retrying.';
            if (token) {
                password.value = '';
                review.hidden = submit.hidden = true;
                cancel.textContent = 'Close';
            }
        } finally {
            busy = cancel.disabled = password.readOnly = false;
            submit.disabled = !!token && !agree.checked;
        }
    };
    document.body.appendChild(dialog);
    dialog.showModal();
});

document.addEventListener('click', async event => {
    const button = event.target.closest('button[data-sv-backup-task]');
    if (!button) return;
    const panel = button.closest('[data-sv-backups]');
    if (!panel || panel.hasAttribute('aria-busy')) return;
    const task = button.dataset.svBackupTask;
    const page = button.dataset.page || '1';
    if (task === 'run' && !window.confirm('Create a verified backup now and apply the saved local retention limit?')) return;
    const status = panel.querySelector('[role="status"]');
    const buttons = [...panel.querySelectorAll('button:enabled')];
    buttons.forEach(item => item.disabled = true);
    panel.setAttribute('aria-busy', 'true');
    status.textContent = task === 'history' ? 'Loading history…' : task === 'run' ? 'Creating and verifying backup…' : 'Testing connection…';
    try {
        const {nonce, compact, front} = panel.dataset;
        const response = await fetch(panel.dataset.svBackups, {
            method: 'POST', credentials: 'same-origin',
            body: new URLSearchParams({action:'serviam_dashboard_backup', nonce, task, compact, front, page})
        });
        const result = await response.json();
        if (!result.success) throw new Error();
        const template = document.createElement('template');
        template.innerHTML = result.data.html;
        if (task === 'history') {
            const history = template.content.querySelector('[data-sv-history]');
            panel.querySelector('[data-sv-history]').replaceWith(history);
            status.textContent = '';
            history.querySelector('h3').focus();
            return;
        }
        const updated = template.content.querySelector('[data-sv-backups]');
        panel.replaceWith(updated);
        updated.querySelector('[role="status"]').textContent = result.data.message;
        updated.querySelector('[data-sv-backup-task="' + task + '"]').focus({preventScroll:true});
    } catch {
        status.textContent = 'Could not confirm the result. Refresh the dashboard before trying again.';
    } finally {
        panel.removeAttribute('aria-busy');
        buttons.forEach(item => item.disabled = false);
    }
});

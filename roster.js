window.serviamAdminHelp = function(root) {
    root.querySelectorAll('.sv-admin-help').forEach(center => {
        const tools = center.querySelector('.sv-guide-search');
        if (!tools.hidden) return;
        const input = tools.querySelector('input');
        const section = tools.querySelector('select');
        const status = center.querySelector('[role=status]');
        const normalize = text => text.toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();
        const groups = Array.from(center.querySelectorAll('[data-guide-section]'), group => ({
            group,
            articles: Array.from(group.querySelectorAll('details'), item => ({
                item, text:normalize(group.querySelector('h3').textContent+' '+item.dataset.search+' '+item.textContent)
            }))
        }));
        function filter() {
            const words = normalize(input.value).split(' ');
            let count = 0;
            for (const {group,articles} of groups) {
                const before = count;
                for (const {item,text} of articles) {
                    item.hidden = !!(section.value && section.value !== group.dataset.guideSection) ||
                        !words.every(word => text.includes(word));
                    if (!item.hidden) count++;
                }
                group.hidden = count === before;
            }
            status.textContent = count ? count+(count===1?' guide':' guides') : 'No matching guides. Try fewer words or clear the filters.';
        }
        input.addEventListener('input',filter);
        section.addEventListener('change',filter);
        tools.querySelector('button').addEventListener('click',() => {
            input.value = section.value = '';
            filter();
            input.focus();
        });
        tools.hidden = false;
        filter();
    });
};
document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-cert-email]');
    if (!button || button.disabled) return;
    const form=button.form;
    const body=new FormData(form);
    body.set('op','cert_batch');
    const panel=button.closest('[data-cert-roster]');
    if (button.dataset.certEmail) body.set('cert_recipient',button.dataset.certEmail);
    body.set('_parish_json','1');
    button.disabled=true;
    let sending=false;
    try {
        const preview=await parishPost(form,body);
        if (!preview) return;
        const label=preview.token?'Send '+preview.count+' email'+(preview.count===1?'':'s'):null;
        if (!await parishDialog('Certification email preview','',label,preview.report,body) || !preview.token) return;
        body.set('batch_token',preview.token);
        sending=true;
        const result=await parishPost(form,body);
        if (result) {
            for (const row of panel.querySelectorAll('[data-cert-person]')) {
                const label=result.updates?.[row.dataset.certPerson];
                if (!label) continue;
                row.querySelector('[data-cert-last]').textContent=label;
                const resend=row.querySelector('[data-cert-email]');
                if (resend) resend.textContent='Resend email';
            }
            await parishDialog('Certification emails',result.message);
        }
    } catch (error) {
        await parishDialog('Certification emails',sending?'Sending interrupted. Check the delivery log before trying again.':'Could not load the preview. Reopen this ministry and try again.');
    } finally {
        button.disabled=false;
    }
});
function filterCertificationRoster(panel) {
    const query=panel.querySelector('[data-cert-search]')?.value.trim().toLowerCase() || '';
    const issues=panel.querySelector('[data-cert-issues]')?.checked;
    let count=0;
    for (const row of panel.querySelectorAll('[data-cert-rank]')) {
        row.hidden=(issues && row.dataset.certRank==='2') || !row.querySelector('b').textContent.toLowerCase().includes(query);
        if (!row.hidden) count++;
    }
    const empty=panel.querySelector('[data-cert-empty]');
    if (empty) empty.hidden=count>0;
}
document.addEventListener('input',event=>{
    const panel=event.target.closest('[data-cert-roster]');
    if (panel) filterCertificationRoster(panel);
});
function openMinistryEditor(button) {
    const dialog=document.getElementById('sv-role');
    const [form,remove]=dialog.querySelectorAll('form');
    const id=button.dataset.editRole;
    const values=JSON.parse(button.dataset.roleValues || '{"name":"","leaders":[],"certs":[]}');
    form.reset();
    dialog.querySelectorAll('details').forEach(item=>item.open=false);
    dialog.querySelector('#sv-role-title').textContent=id==='0'?'Add ministry':'Edit ministry';
    form.elements.namedItem('id').value=id;
    form.elements.namedItem('name').value=values.name;
    for (const panel of dialog.querySelectorAll('[data-cert-roster]')) {
        panel.hidden=panel.dataset.certRoster!==id;
        if (!panel.hidden) filterCertificationRoster(panel);
    }
    remove.hidden=id==='0';
    remove.elements.namedItem('id').value=id;
    const leaders=Object.values(values.leaders).map(String);
    for (const input of form.querySelectorAll('[name="leaders[]"]')) {
        input.checked=leaders.includes(input.value);
        input.closest('label').hidden=false;
    }
    for (const row of form.querySelectorAll('[data-captain-link]')) row.hidden=!leaders.includes(row.dataset.captainLink);
    for (const input of form.querySelectorAll('[name="cert_keys[]"]')) input.checked=values.certs.includes(input.value);
    dialog.showModal();
    dialog.scrollTop=0;
    form.elements.namedItem('name').focus();
}
document.addEventListener('click',event=>{
    const edit=event.target.closest('[data-edit-role]');
    if (edit) openMinistryEditor(edit);
    if (event.target.closest('[data-library]')) document.getElementById('sv-library').showModal();
    if (event.target.closest('[data-close-role]')) event.target.closest('dialog').close();
});
document.addEventListener('change', event => {
    const input = event.target;
    if (!input.matches('[data-count-line]')) return;
    const graph = input.closest('[data-count-trends]');
    graph.querySelectorAll('[data-count-series]').forEach(line => {
        if (line.dataset.countSeries === input.dataset.countLine) line.style.display = input.checked ? '' : 'none';
    });
});

async function confirmMinisterEmail(form,body,field) {
    const input=form.elements.namedItem(field);
    if (!input || !Number(body.get('id')) || input.value.trim().toLowerCase()===input.defaultValue.trim().toLowerCase()) return true;
    const choice=await parishDialog('Update email and login?',
        'Save '+input.value.trim()+' as the minister’s contact and sign-in email. Existing sessions and temporary passwords will expire. Sending a welcome email replaces the password with a new 48-hour temporary password.',
        'Save and send welcome email',null,null,'Save without email');
    if (!choice) return false;
    body.set('email_action',choice==='save'?'sync':'welcome');
    return true;
}

function parishDialog(title, message, confirmLabel, report=null, body=null, alternate=null) {
    return new Promise(resolve => {
        const box = document.createElement('dialog');
        box.className = 'parish-dialog';
        box.setAttribute('aria-label',title);
        const heading = document.createElement('h2');
        heading.textContent = title;
        const detail = document.createElement('div');
        if (report) {
            box.style.width='min(750px,88vw)';
            detail.style.whiteSpace='normal';
            detail.innerHTML=report;
        } else detail.textContent = message;
        box.append(heading,detail);
        function button(label,value) {
            const btn = document.createElement('button');
            btn.className = value ? 'button button-primary' : 'button';
            btn.textContent = label;
            btn.onclick = () => {
                if (report && value) {
                    const choices = detail.querySelectorAll('input[name="accept_review[]"]');
                    for (const choice of choices) if (!choice.reportValidity()) return;
                    choices.forEach(choice=>body.append('accept_review[]',choice.value));
                }
                box.close(value);
                finish();
            };
            box.append(btn);
        }
        button(confirmLabel ? 'Cancel' : 'Close','');
        if (alternate) button(alternate,'save');
        if (confirmLabel) button(confirmLabel,'yes');
        function finish() {
            box.onclose = null;
            box.remove();
            resolve(alternate && box.returnValue==='save'?'save':box.returnValue === 'yes');
        }
        box.onclose = finish;
        document.body.append(box);
        box.showModal();
    });
}
document.addEventListener('click',event=>{
    const button=event.target.closest('[data-welcome-list] [data-pick]');
    if (!button) return;
    for (const box of button.form.querySelectorAll('[data-welcome]:not(:disabled)')) {
        box.checked=button.dataset.pick==='all' || button.dataset.pick===box.dataset.welcome;
    }
});

document.addEventListener('change',event=>{
    if (!event.target.matches('[data-login-filter]')) return;
    const filter=event.target.value;
    for (const row of event.target.closest('section').querySelectorAll('[data-login-status]')) {
        row.hidden=!!filter && !row.dataset.loginStatus.split(' ').includes(filter);
    }
});

async function sendWelcomeBatch(form,body) {
    const boxes=[...form.querySelectorAll('[data-welcome]:checked:not(:disabled)')];
    const status=form.querySelector('[role=status]');
    if (!boxes.length) return parishDialog('Select recipients','Choose at least one login first.');
    const restored=boxes.filter(box=>['restore','correct_restore'].includes(box.dataset.welcome)).length;
    const summary=boxes.map(box=>box.closest('label').innerText).join('\n');
    if (!await parishDialog('Send '+boxes.length+' welcome email(s)?',
        'This replaces existing passwords, signs these accounts out and enables '+restored+' restored login(s). Confirm the email and phone contacts before continuing.\n\n'+summary,'Send welcome emails')) return;
    let sent=0, failed=0;
    const controls=form.querySelectorAll('[data-pick],[data-welcome]:not(:disabled)');
    controls.forEach(el=>el.disabled=true);
    try {
        for (const box of boxes) {
            status.textContent='Sending '+(sent+failed+1)+' of '+boxes.length+'… Keep this page open.';
            body.set('recipient',box.value);
            body.set('mode',box.dataset.welcome);
            const result=await parishPost(form,body);
            if (!result) {
                status.textContent='Stopped after '+sent+' accepted emails. Refresh and review before continuing.';
                return;
            }
            body.set('revision',result.revision);
            form.elements.revision.value=result.revision;
            const note=box.closest('label').querySelector('small');
            if (result.accepted) {
                sent++;
                box.checked=false;
                box.dataset.sent='1';
                note.textContent='Accepted by WordPress · Temporary password valid for 48 hours';
            } else {
                failed++;
                note.textContent='Email rejected · Previous login retained. Select to retry.';
            }
        }
        status.textContent=sent+' accepted by WordPress · '+failed+' failed. Confirm inbox delivery. Reload to refresh account details.';
    } catch(error) {
        status.textContent='Delivery interrupted. Refresh before retrying.';
        throw error;
    } finally {
        controls.forEach(el=>el.disabled=!!el.dataset.sent);
    }
}

async function parishPost(form,body) {
    const response = await fetch(form.getAttribute('action'),{method:'POST',body,redirect:'error'});
    if (response.ok && /^attachment\b/i.test(response.headers.get('content-disposition') || '')) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await response.blob());
        link.download = response.headers.get('content-disposition')?.match(/filename="?([^";]+)/i)?.[1] || 'schedule.pdf';
        link.click();
        if (body.get('op')==='backup') form.reset();
        setTimeout(()=>URL.revokeObjectURL(link.href),60000);
        return;
    }
    const result = await response.json();
    if (result.success) return result.data;
    await parishDialog('Check your entries',typeof result.data === 'string' ? result.data : 'Refresh the page and sign in again.');
}

document.addEventListener('input', event => {
    if (!event.target.matches('[data-account-members] input[type="search"]')) return;
    const query=event.target.value.trim().toLowerCase();
    for (const row of event.target.closest('[data-account-members]').querySelectorAll('fieldset label')) {
        row.hidden=!row.textContent.toLowerCase().includes(query);
    }
});

document.addEventListener('submit', async event => {
    const form = event.target;
    if (event.defaultPrevented || !form.matches('.parish form')) return;
    const fields = form.elements;
    if (fields.from?.type==='date' && fields.to?.type==='date') {
        const days = (fields.to.valueAsNumber-fields.from.valueAsNumber)/86400000;
        if (days<0 || days>365) {
            event.preventDefault();
            await parishDialog('Check dates','Choose a date range of 1 to 366 days.');
            fields.to.focus();
            return;
        }
    }
    if (!form.matches('[data-confirm]')) return;
    event.preventDefault();
    if (form.dataset.saving || (form.dataset.confirm && !window.confirm(form.dataset.confirm))) return;
    for (const prefix of ['', 'alt_']) {
        const start = fields[prefix+'start'], end = fields[prefix+'end'];
        if (start?.type!=='time' || !end || start.disabled) continue;
        if (prefix && !form.querySelector('[name="months[]"]:checked')) continue;
        if (!start.value || !end.value || start.value>=end.value) {
            const details = end.closest('details');
            if (details) details.open = true;
            await parishDialog(prefix?'Check seasonal hours':'Check service hours','Enter both times. The end must be later on the same day. Check AM and PM.');
            (start.value ? end : start).focus();
            return;
        }
    }
    const body = new FormData(form,event.submitter);
    if (body.get('op')==='account' && form.querySelector('[data-personal-login]') &&
        !await confirmMinisterEmail(form,body,'code_email')) return;
    if (body.get('op')==='backup' && body.get('backup_password')!==body.get('repeat_password')) {
        await parishDialog('Check the password','The backup passwords do not match.');
        return;
    }
    body.set('_parish_json','1');
    form.dataset.saving='1';
    if (event.submitter) event.submitter.disabled=true;
    try {
        if (body.get('op')==='resend_welcome') return await sendWelcomeBatch(form,body);
        const data = await parishPost(form,body);
        if (!data) return;
        if (['emergency_cancel','retry_emergency'].includes(body.get('op'))) {
            const retry=body.get('op')==='retry_emergency';
            if (!await parishDialog(retry?'Retry cancellation emails':'Review emergency cancellation','',data.label,data.report,body)) return;
            body.set('emergency_token',data.token);
            const saved=await parishPost(form,body);
            if (saved) location.assign(saved.redirect);
            return;
        }
        if (['count_import','undo_count_import'].includes(body.get('op'))) {
            const undo=body.get('op')==='undo_count_import';
            const label=data.token?(undo?'Undo this import':'Import counts'):null;
            if (!await parishDialog(undo?'Review attendance undo':'Review historical attendance','',label,data.report,body) || !data.token) return;
            body.set('count_token',data.token);
            const saved=await parishPost(form,body);
            if (saved) location.assign(saved.redirect);
            return;
        }
        if (body.get('op')==='volunteer_digest') {
            const title=data.paused?'Invitation preview · Sending paused':'Review volunteer invitations';
            const label=data.paused ? null : 'Send '+data.count+(data.count===1?' email':' emails');
            if (!await parishDialog(title,'',label,data.report,body) || data.paused) return;
            body.set('digest_token',data.token);
            const result=await parishPost(form,body);
            if (result) location.assign(result.redirect);
            return;
        }
        if (body.get('op')==='review_schedule' || body.get('op')==='publish') {
            const publish=body.get('op')==='publish' && !data.blocked;
            const title='Schedule publication readiness report';
            if (!await parishDialog(title,data.summary,publish?'Publish schedule':null,data.report,body) || !publish) return;
            body.set('review_token',data.token);
            const result=await parishPost(form,body);
            if (result) location.assign(result.redirect);
            return;
        }
        if (body.get('op')==='tablet_code') {
            await parishDialog('Pairing code · '+data.code,'Open the check-in page on the tablet and select Pair this tablet. Enter this code within 10 minutes. It works once.');
            return;
        }
        if (body.get('op')==='clear_service') {
            if (!await parishDialog('Review schedule changes',data.summary,data.action)) return;
            body.set('clear_token',data.token);
            const saved = await parishPost(form,body);
            if (saved) location.assign(saved.redirect);
            return;
        }
        if (body.get('op')==='restore') {
            if (!await parishDialog('Replace this site’s scheduler data?',data.summary,'Replace scheduler data')) return;
            body.set('restore_token',data.token);
            const result=await parishPost(form,body);
            if (result) location.assign(result.redirect);
            return;
        }
        if (body.get('op')!=='apply_rules') {
            location.assign(data.redirect);
            return;
        }
        const {applied,skipped} = data;
        const lines = [applied.length ? applied.length+' proposed changes' : 'No new assignments to apply.', ...applied];
        if (skipped.length) lines.push('',skipped.length+' skipped',...skipped);
        lines.push('','Published services, pinned assignments and attendance stay unchanged.');
        if (!await parishDialog('Review pre-assignments',lines.join('\n'),applied.length ? 'Apply changes' : null)) return;
        body.set('confirm_rules','1');
        const saved = await parishPost(form,body);
        if (!saved) return;
        const response = await fetch(saved.redirect,{cache:'no-store'});
        const page = new DOMParser().parseFromString(await response.text(),'text/html');
        const next = page.querySelector('.parish.editing');
        if (!next?.querySelector('#service-board')) throw new Error();
        const top = document.querySelector('.months-scroll').scrollTop;
        const y = window.scrollY;
        document.querySelector('.parish.editing').replaceWith(next);
        parishBindEditor();
        document.querySelector('.months-scroll').scrollTop=top;
        window.scrollTo(window.scrollX,y);
    } catch {
        await parishDialog('Could not confirm the result','Check your connection and reload to verify saved changes before trying again.');
    } finally {
        delete form.dataset.saving;
        if (event.submitter) event.submitter.disabled=false;
    }
});
document.addEventListener('click',event=>{if (event.target.closest('#parish-print')) window.print();});
function syncRotationStarts(form) {
    const fields = form.elements;
    for (const group of form.querySelectorAll('[data-turns]')) {
        const turns = JSON.parse(group.dataset.turns)[fields.target_service.value] || {};
        const first = Object.keys(turns).sort().find(date => date >= fields.clear_from.value && date <= fields.clear_to.value);
        const select = group.querySelector('select');
        group.hidden = select.disabled = fields.clear_mode.value !== 'rules' || !first;
        if (group.hidden) { select.value = '0'; continue; }
        select.options[0].textContent = 'Continue current rotation · ' + turns[first];
        group.querySelector('[data-turn-note]').textContent = 'First turn on ' + first + '. Choosing a starter also sets the order for future schedules.';
    }
}
document.addEventListener('change',event=>{
    const form = event.target.form;
    if (form?.elements.op?.value === 'clear_service') syncRotationStarts(form);
});

function initServiamAdmin() {
window.serviamAdminHelp(document);

document.querySelectorAll('.sv-account').forEach(root => {
    const form = root.querySelector('form');
    const username=form.elements.namedItem('login');
    const email=form.elements.namedItem('code_email');
    if (form.querySelector('[data-personal-login]') && username?.value.includes('@')) {
        username.readOnly=true;
        email.addEventListener('input',()=>{username.value=email.value;});
    }
    const tabs = root.querySelectorAll('[data-page]');
    const show = name => {
        tabs.forEach(tab => tab.setAttribute('aria-pressed', String(tab.dataset.page === name)));
        root.querySelectorAll('[data-panel]').forEach(panel => panel.hidden = panel.dataset.panel !== name);
    };
    tabs.forEach(tab => tab.addEventListener('click', () => show(tab.dataset.page)));
    form.addEventListener('invalid', event => {
        const panel = event.target.closest('[data-panel]');
        if (panel) show(panel.dataset.panel);
    }, true);
    root.querySelector('.sa-nav').hidden = false;
    show('signin');
    const profiles = [...form.querySelectorAll('input[name="people[]"]')];
    const find = root.querySelector('input[type=search]');
    const filter = () => {
        const query = find.value.trim().toLowerCase();
        let matches = 0;
        profiles.forEach(input => {
            const row = input.closest('label');
            row.hidden = !row.textContent.toLowerCase().includes(query);
            if (!row.hidden) matches++;
        });
        root.querySelector('[data-empty]').hidden = !!matches;
    };
    find.addEventListener('input',filter);
    const refresh = () => {
        const selected = profiles.filter(input => input.checked);
        const linked = root.querySelector('[data-linked]');
        linked.replaceChildren();
        for (const input of selected) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = input.closest('label').textContent.trim() + ' ×';
            button.title = 'Unlink this profile';
            button.onclick = () => { input.checked = false; refresh(); };
            linked.append(button);
        }
        tabs[1].querySelector('small').textContent = selected.length;
        const enabled = form.elements.enabled.checked;
        root.querySelector('[data-status]').textContent = enabled ? 'Enabled' : 'Disabled';
        const levels = [...form.querySelectorAll('.sv-permissions select')];
        const scoped = levels.filter(input => input.value === 'ministry');
        const table = root.querySelector('[data-scope-table]');
        if (table) table.hidden = !scoped.length;
        root.querySelectorAll('[data-scope]').forEach(cell => {
            cell.hidden = !scoped.some(input => input.name === 'access_level[' + cell.dataset.scope + ']');
            const input = cell.querySelector('select');
            if (input) {
                input.disabled = cell.hidden;
                input.setAttribute('aria-label',cell.querySelector('span').textContent);
            }
        });
        levels.forEach(input => {
            input.setAttribute('aria-label',input.closest('label').firstChild.textContent);
            input.closest('label').classList.toggle('sa-granted',input.value !== 'none');
        });
        tabs[2].querySelector('small').textContent = levels.filter(input => input.value !== 'none').length || '';
        let hasLeader = false;
        root.querySelectorAll('[data-leader]').forEach(group => {
            group.disabled = group.hidden = selected.length !== 1 || selected[0].value !== group.dataset.leader;
            if (!group.hidden) hasLeader = true;
        });
        root.querySelector('[data-leaders]').hidden = !hasLeader;
        root.querySelector('[data-coordinators]').hidden = scoped.some(input => input.name === 'access_level[schedule]');
    };
    form.addEventListener('change',refresh);
    refresh();
});

const initialRole=document.querySelector('#sv-role')?.dataset.initial;
if (Number(initialRole)) {
    const edit=document.querySelector('[data-edit-role="'+initialRole+'"]');
    if (edit) openMinistryEditor(edit);
}

const wizardError = document.querySelector('.parish .vacant[role=alert]');
if (wizardError) parishDialog('Check your schedule',wizardError.textContent);

document.querySelector('.parish input[name=filter]')?.addEventListener('input', event => {
    const query = event.target.value.toLowerCase().trim();
    document.querySelectorAll('.parish article').forEach(row => {
        row.hidden = !row.textContent.toLowerCase().includes(query);
    });
});
document.querySelectorAll('input[value="clear_service"]').forEach(input=>syncRotationStarts(input.form));
document.querySelector('[data-rtf-file]')?.addEventListener('change',event=>{
    const year = event.target.files[0]?.name.match(/\b(?:19|20|21)\d{2}\b/);
    if (year) event.target.form.elements.source_year.value = year[0];
});
const ruleOptions = document.querySelector('#rule-options');
if (ruleOptions) {
    const map = JSON.parse(ruleOptions.textContent);
    const fields = ruleOptions.closest('form').elements;
    const rotation = ruleOptions.closest('form').querySelector('[data-rotation]');
    const list = rotation.querySelector('ol');
    const team = ruleOptions.closest('form').querySelector('[data-team]');
    const groups = team.querySelector('[data-groups]');
    const addTeam = () => {
        const row = groups.firstElementChild.cloneNode(true);
        row.querySelector('input[type=text]').value = '';
        row.querySelectorAll('input[type=checkbox]').forEach(box => box.checked = false);
        groups.append(row);
        return row;
    };
    const filter = (select, matches) => {
        for (const option of select.options) {
            const excluded = option.value !== '0' && !matches(option.value);
            option.hidden = option.disabled = excluded;
        }
        if (select.selectedOptions[0]?.disabled) select.value = '0';
    };
    const updateRule = () => {
        const role = Number(fields.role.value);
        filter(fields.service, id => map.services[id].includes(role));
        fields.service.disabled = !role;
        const service = fields.service.value;
        const available = new Set(map.eligible[service]?.[role] || []);
        const allowed = id => available.has(Number(id));
        const status = ruleOptions.closest('form').querySelector('[data-rule-status]');
        status.textContent = !role || service === '0' ? 'Choose a ministry and service to see eligible ministers.'
            : available.size ? available.size + ' eligible · Preferred, available and backup ministers. Date conflicts are checked when scheduling.'
            : 'No eligible ministers. Check ministry qualifications and service preferences.';
        filter(fields.person, allowed);
        ruleOptions.closest('form').querySelector('[data-rule-weeks]').hidden = fields.pattern.value !== 'ordinal';
        ruleOptions.closest('form').querySelector('[data-rotation-weeks]').hidden = fields.pattern.value !== 'rotation';
        const together = fields.unit.value === 'team';
        const turn = fields.pattern.querySelector('option[value="rotation"]');
        turn.textContent = together ? 'Team rotation' : 'Minister rotation';
        const cycle = together && fields.pattern.value === 'rotation';
        team.hidden = team.disabled = !together;
        if (cycle && groups.children.length < 2) addTeam();
        team.querySelector('[data-fixed]').hidden = cycle;
        team.querySelectorAll('[data-cycle]').forEach(el => el.hidden = !cycle);
        Array.from(groups.children).forEach((row,index) => {
            row.hidden = row.disabled = !cycle && index > 0;
            row.querySelector('legend').textContent = cycle ? 'Turn ' + (index+1) : 'Team';
            const name = row.querySelector('input[type=text]');
            name.name = cycle ? 'teams['+index+'][name]' : 'team_name';
            name.required = together;
            let selected = 0;
            row.querySelectorAll('input[type=checkbox]').forEach(box => {
                box.name = cycle ? 'teams['+index+'][members][]' : 'team_members[]';
                const show = allowed(box.value);
                box.closest('label').hidden = box.disabled = !show;
                if (show && box.checked) selected++;
            });
            row.querySelector('[data-team-count]').textContent = selected + ' selected · Choose at least two';
            row.querySelector('[data-up]').disabled = !index;
            row.querySelector('[data-down]').disabled = !row.nextElementSibling;
            row.querySelector('[data-remove]').disabled = groups.children.length <= 2;
        });
        const rotating = !together && fields.pattern.value === 'rotation';
        fields.rule_from.required = rotating || cycle || fields.pattern.value === 'fortnight';
        fields.person.closest('label').hidden = fields.person.disabled = rotating || together;
        rotation.hidden = rotation.disabled = !rotating;
        Array.from(list.children).forEach((row,index) => {
            const select = row.querySelector('select');
            filter(select, allowed);
            select.required = rotating;
            select.setAttribute('aria-label','Minister ' + (index+1));
            row.querySelector('[data-up]').disabled = !index;
            row.querySelector('[data-down]').disabled = !row.nextElementSibling;
            row.querySelector('[data-remove]').disabled = list.children.length <= 2;
        });
    };
    team.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        let row = button.closest('[data-group]');
        if (button.hasAttribute('data-add')) row = addTeam();
        else if (button.hasAttribute('data-remove')) row.remove();
        else if (button.hasAttribute('data-up')) row.previousElementSibling.before(row);
        else if (button.hasAttribute('data-down')) row.nextElementSibling.after(row);
        updateRule();
        if (row.isConnected) row.querySelector('input[type=text]').focus();
    });
    rotation.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        let row = button.closest('li');
        if (button.hasAttribute('data-add')) {
            row = list.firstElementChild.cloneNode(true);
            row.querySelector('select').value = '0';
            list.append(row);
        } else if (button.hasAttribute('data-remove')) {
            row.remove();
        } else if (button.hasAttribute('data-up')) {
            row.previousElementSibling.before(row);
        } else if (button.hasAttribute('data-down')) {
            row.nextElementSibling.after(row);
        }
        updateRule();
        if (row.isConnected) row.querySelector('select').focus();
    });
    for (const field of [fields.service,fields.role,fields.pattern,fields.unit,team]) field.addEventListener('change',updateRule);
    updateRule();
}
const kind = document.querySelector('.parish select[name=kind]');
if (kind) {
    const day = kind.form.querySelector('[name=day]');
    const panel = kind.form.querySelector('[data-annual-dates]');
    if (panel) {
        const calendar = JSON.parse(panel.dataset.annualDates);
        const {annual_rule: rule, annual_year: year, once: date} = kind.form.elements;
        const apply = panel.querySelector('[data-use-date]');
        let previous = '';
        const preview = () => {
            const calculated = calendar[year.value]?.[rule.value];
            panel.hidden = !calculated;
            if (!calculated) return;
            apply.textContent = 'Use ' + calculated;
            apply.onclick = () => { date.value = calculated; previous = calculated; };
            if (!date.value || date.value === previous) apply.onclick();
        };
        rule.addEventListener('change', preview);
        year.addEventListener('change', preview);
        preview();
    }
    const refresh = () => {
        kind.form.querySelectorAll('[data-kind]').forEach(panel => {
            panel.hidden = !panel.dataset.kind.split(' ').includes(kind.value);
            panel.querySelectorAll('input,select').forEach(input => {input.disabled = panel.hidden;});
        });
        kind.form.querySelector('[data-saturday]').hidden = day.value !== '6';
        kind.form.querySelectorAll('input[type=date]').forEach(date=>{date.required=!date.disabled;});
    };
    day.addEventListener('change', refresh);
    kind.addEventListener('change', refresh);
    refresh();
}
document.querySelectorAll('.annual-day').forEach(day => {
    const exceptions = day.querySelector('.weekly-exceptions');
    if (!exceptions) return;
    const toggle = day.querySelector('[role=switch]');
    toggle.parentElement.hidden = false;
    const skips = Array.from(exceptions.querySelectorAll('input'));
    toggle.addEventListener('change', () => {
        skips.forEach(box => { box.checked = !toggle.checked; });
    });
    const refresh = () => {
        const enabled = !!day.querySelector('input[name="annual[]"]:checked');
        toggle.disabled = !enabled;
        skips.forEach(box => {
            box.disabled = !enabled;
            if (!enabled) box.checked = false;
        });
        toggle.checked = skips.some(box => !box.checked);
        exceptions.querySelector('small').textContent = !enabled ? 'Regular times · select an annual service to make changes' :
            toggle.checked ? 'Regular times · check any to skip' : 'All regular services skipped on this date';
    };
    day.addEventListener('change', refresh);
    refresh();
});
}
document.addEventListener('serviam:admin',initServiamAdmin);
initServiamAdmin();

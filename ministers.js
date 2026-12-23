(() => {
    function init() {
    const root = document.querySelector('#minister-directory');
    if (!root) return;
    const box = root.querySelector('dialog');
    const content = root.querySelector('#minister-content');
    const status = root.querySelector('[role=status]');
    const search = root.querySelector('input[type=search]');
    const textFilter = root.querySelector('[data-text-filter]');
    const directory = root.querySelector('#minister-rows');
    const families = root.querySelector('#family-rows');
    const grouped = directory.hidden;
    families.hidden = !grouped;
    const list = grouped ? families : directory;
    const add = root.querySelector('.plan-title button');
    const retry = root.querySelector('[data-retry]');
    let saving = false;
    let loading;
    async function request(body, signal) {
        body.set('action','serviam_ministers');
        if (root.closest('.sv-manager')) body.set('sv_page','manage');
        body.set('_ajax_nonce',root.dataset.nonce);
        const response = await fetch(root.dataset.endpoint,{method:'POST',body,signal,redirect:'error'});
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(typeof result.data==='string' ? result.data : 'Your session may have expired. Reload and sign in again.');
        }
        return result.data;
    }
    function filter(message='') {
        const term = search.value.trim().toLowerCase();
        const consent = textFilter?.value || '';
        let visible = 0;
        for (const row of list.children) {
            const matches = !consent || row.dataset.texts.split(' ').includes(consent);
            const preferences = row.querySelector('.minister-notices');
            const searchable = preferences ? row.textContent.replace(preferences.textContent, '') : row.textContent;
            row.hidden = !matches || !searchable.toLowerCase().includes(term);
            if (!row.hidden) visible++;
        }
        const total = list.childElementCount;
        root.querySelector('#minister-count').textContent = term || consent ? visible+' of '+total : total;
        status.textContent = message || (!total ? (grouped?'Create a family to group existing ministers.':'Add your first minister to get started.') : !visible ? 'No matches.' : grouped?'Manage members to add or remove people. Select a name to edit availability.':'');
    }
    function refresh(data) {
        const y = window.scrollY;
        directory.innerHTML = data.html;
        families.innerHTML = data.families;
        const revision=root.querySelector('.minister-tools input[name=revision]');
        if (revision) revision.value = data.revision;
        filter(data.message);
        window.scrollTo(window.scrollX,y);
    }
    async function load() {
        retry.hidden = true;
        status.textContent = grouped?'Loading families…':'Loading ministers…';
        try {
            refresh(await request(new URLSearchParams({op:'list'})));
            add.disabled = false;
            const url = new URL(location.href);
            const edit = url.searchParams.get('edit');
            if (edit && /^\d+$/.test(edit)) {
                url.searchParams.delete('edit');
                history.replaceState(history.state,'',url);
                openMinister(edit);
            }
        } catch {
            status.textContent = 'Could not load the directory. Check your connection and try again.';
            retry.hidden = false;
        }
    }
    function close() {
        if (saving) return;
        loading?.abort();
        box.close();
        content.replaceChildren();
    }
    function bindFamilyPicker() {
        const picker = content.querySelector('.family-picker');
        const choice = picker.querySelector('[name=relative_id]');
        const summary = picker.querySelector('[data-family-summary]');
        const toggle = picker.querySelector('[data-family-search]');
        const clear = picker.querySelector('[data-family-clear]');
        const options = picker.querySelector('[data-family-options]');
        const find = options.querySelector('input');
        const results = options.querySelectorAll('[data-relative]');
        function filterRelatives() {
            const term = find.value.trim().toLowerCase();
            let count = 0;
            for (const button of results) {
                button.hidden = !button.textContent.toLowerCase().includes(term);
                if (!button.hidden) count++;
            }
            options.querySelector('p').hidden = count > 0;
        }
        function select(button) {
            choice.value = button ? button.dataset.choice || button.dataset.relative : '';
            const sharing = content.querySelector('.sv-sharing');
            if (sharing) sharing.hidden = true;
            picker.querySelector('small').textContent = button
                ? 'Save and reopen this minister to manage access in the new family.'
                : 'Saving removes access through this family.';
            content.querySelector('.serviam-away').dispatchEvent(new CustomEvent('familychange',{detail:button ? button.dataset.members : ''}));
            summary.textContent = button ? button.querySelector('b').textContent : 'No family linked.';
            clear.hidden = !button;
            options.hidden = true;
            if (toggle) {
                toggle.textContent = button ? 'Change family' : 'Link family';
                toggle.setAttribute('aria-expanded','false');
                toggle.focus();
            }
        }
        clear.onclick = ()=>select(null);
        if (!toggle) return;
        toggle.setAttribute('aria-expanded','false');
        toggle.onclick = ()=>{
            options.hidden = !options.hidden;
            toggle.setAttribute('aria-expanded',String(!options.hidden));
            if (!options.hidden) {
                find.value = '';
                filterRelatives();
                find.focus();
                options.scrollIntoView({block:'nearest'});
            }
        };
        find.oninput = filterRelatives;
        find.onkeydown = event=>{
            if (event.key==='Enter') {
                event.preventDefault();
                options.querySelector('[data-relative]:not([hidden])')?.focus();
            }
        };
        for (const button of results) button.onclick = ()=>select(button);
    }
    function bindPreferences() {
        const mobile=content.querySelector('[name=phone]');
        const consent=content.querySelector('[name=sms_opt_in]');
        if (mobile && consent) mobile.addEventListener('input',()=>{ consent.checked=false; });
        const roles = content.querySelector('.minister-roles');
        const choices = content.querySelectorAll('[data-ministry-choice]');
        const empty = content.querySelector('[data-no-services]');
        function update() {
            const selected = new Set(Array.from(roles.querySelectorAll('input:checked'),input=>input.value));
            let any = false;
            for (const choice of choices) {
                const match = selected.has(choice.dataset.ministryChoice);
                choice.hidden = !match;
                choice.disabled = !match;
                if (match) any = true;
            }
            empty.hidden = any;
            empty.textContent = selected.size ? 'No services currently need these ministries.' : 'Choose a ministry above to see eligible services.';
        }
        roles.addEventListener('change',update);
        update();
    }
    function bindHousehold() {
        const find=content.querySelector('[data-find-member]');
        const only=content.querySelector('[data-selected-only]');
        const members=content.querySelectorAll('[data-member]');
        const options=content.querySelector('[data-group-options]');
        const list=options.querySelector('[data-group-list]');
        const initial=JSON.parse(list.dataset.initial);
        const entries=new Map();
        for (const member of members) {
            const label=document.createElement('label');
            const box=document.createElement('input');
            box.type='checkbox';
            box.name='group_ids[]';
            box.value=member.dataset.member;
            box.checked=initial.includes(Number(box.value));
            label.append(box,' '+member.closest('label').querySelector('b').textContent);
            list.append(label);
            entries.set(member,box);
        }
        function update() {
            options.hidden=!content.querySelector('[name=together]').checked;
            list.hidden=!options.querySelector('[value=some]').checked;
            for (const [member,box] of entries) {
                box.disabled=!member.checked;
                box.parentElement.hidden=!member.checked;
            }
            let count=0, visible=0;
            for (const member of members) {
                if (member.checked) count++;
                const row=member.closest('label');
                row.hidden=(only.checked && !member.checked) || !row.textContent.toLowerCase().includes(find.value.trim().toLowerCase());
                if (!row.hidden) visible++;
            }
            content.querySelector('[data-member-count]').textContent=count+' selected';
            content.querySelector('[data-no-members]').hidden=visible>0;
        }
        find.oninput=update;
        find.onkeydown=e=>{ if (e.key==='Enter') e.preventDefault(); };
        content.querySelector('form').onchange=update;
        update();
    }
    async function openMinister(id,relative,household,calendar=false) {
        const controller = loading = new AbortController();
        const family=household!==undefined;
        box.querySelector('h2').textContent = calendar?'Family availability':family ? (household?'Manage family':'Create family') : id==='0' ? 'Add minister' : 'Edit minister';
        content.textContent = 'Loading form…';
        box.showModal();
        try {
            const data = await request(new URLSearchParams(family?{op:calendar?'family_calendar':'family_form',household}:{op:'form',id}),controller.signal);
            if (controller.signal.aborted) return;
            content.innerHTML = data.html;
            if (calendar) {
                window.serviamAvailability(content);
                content.querySelector('.sa-tools button').focus({preventScroll:true});
                return;
            }
            if (family) {
                bindHousehold();
                content.querySelector('[name=name]').focus({preventScroll:true});
                return;
            }
            bindFamilyPicker();
            bindPreferences();
            window.serviamAvailability(content);
            if (relative) {
                const member=content.querySelector('[data-relative="'+relative+'"]');
                if (!member) throw new Error('The family changed. Reload the directory before adding a relative.');
                member.click();
            }
            content.querySelector('[name=first_name]').focus({preventScroll:true});
        } catch (error) {
            if (!controller.signal.aborted) content.textContent = error.message;
        }
    }
    async function save(remove=false,restore=null) {
        if (saving) return;
        const form = content.querySelector('form');
        const body = new FormData(form);
        const family=form.hasAttribute('data-household');
        if (restore?.hasAttribute('data-reverse-renewal')) {
            if (!await parishDialog(restore.textContent+'?',restore.dataset.effect+' This changes scheduling eligibility, emails the minister if enabled and discards unsaved edits.',restore.textContent)) return;
            body.set('op','reverse_renewal');
            body.set('history_index',restore.dataset.reverseRenewal);
        } else if (restore) {
            if (!await parishDialog(restore.textContent+'?', 'Restore '+restore.dataset.value+' for this profile and login? Confirm this contact still belongs to the minister. They will be signed out on all devices. Other unsaved edits will be discarded.', 'Restore contact')) return;
            body.set('op','restore_contact');
            body.set('history_index',restore.dataset.restoreContact);
        } else if (family && remove) {
            if (!await parishDialog('Delete family?','This unlinks all members. Their profiles, unavailable dates and assignments will be kept.','Delete family')) return;
            body.set('op','delete_family');
        } else if (family) {
            const members=[...form.querySelectorAll('[data-member]:checked')];
            body.set('members',JSON.stringify(members.map(input=>Number(input.dataset.member))));
            const moves=members.map(input=>input.closest('label')).filter(row=>row.querySelector('em'));
            if (moves.length) {
                const names=moves.map(row=>row.querySelector('b').textContent+' · '+row.querySelector('em').textContent);
                if (!await parishDialog('Move to '+body.get('name')+'?',names.join('\n')+'\n\nThese ministers will leave their current families.','Move and save')) return;
                body.set('confirm_moves','1');
            }
        } else if (remove) {
            if (!await parishDialog('Remove minister?','Remove this minister from the directory? This cannot be undone.','Remove minister')) return;
            body.set('op','remove');
            body.set('type','people');
        }
        if (!remove && !restore && body.get('op')==='people' && !await confirmMinisterEmail(form,body,'email')) return;
        saving = true;
        box.setAttribute('aria-busy','true');
        const controls = box.querySelectorAll('button:enabled,input:enabled,select:enabled');
        controls.forEach(el=>el.disabled=true);
        const submit = form.querySelector('[type=submit]');
        const label = submit.textContent;
        submit.textContent = remove ? 'Removing…' : 'Saving…';
        let data, failure;
        try {
            data = await request(body);
        } catch (error) {
            failure=error.message;
        } finally {
            saving = false;
            box.removeAttribute('aria-busy');
            controls.forEach(el=>el.disabled=false);
            submit.textContent = label;
        }
        if (failure) {
            await parishDialog(form.hasAttribute('data-family-calendar')?'Could not save dates':family?'Could not save family':'Could not save minister',failure);
        } else if (data) {
            close();
            refresh(data);
        }
    }
    search.addEventListener('input',()=>filter());
    textFilter?.addEventListener('change',()=>filter());
    retry.addEventListener('click',load);
    const invite = root.querySelector('[data-invite-texts]');
    root.addEventListener('click',async event => {
        const button = event.target.closest('[data-invite-texts],[data-invite-person]');
        if (!button || !invite || invite.disabled) return;
        const original = button.textContent;
        invite.disabled = button.disabled = true;
        try {
            const body = new URLSearchParams({op:'invite_texts'});
            if (button.hasAttribute('data-invite-person')) body.set('invite_person',button.dataset.invitePerson);
            const preview = await request(body);
            if (!await parishDialog('Invite ministers to receive texts', '', 'Send '+preview.count+(preview.count===1?' email':' emails'), preview.report, body)) return;
            body.set('confirmation',preview.token);
            button.textContent = 'Sending…';
            const result = await request(body);
            await load();
            await parishDialog('Text opt-in invitations',result.message);
        } catch (error) {
            await parishDialog('Text opt-in invitations',error.message);
        } finally {
            invite.disabled = button.disabled = false;
            button.textContent = original;
        }
    });
    root.addEventListener('click',event=>{
        const household=event.target.closest('[data-family-edit]');
        const calendar=event.target.closest('[data-away-family]');
        if (calendar) openMinister(null,null,calendar.dataset.awayFamily,true);
        if (household) openMinister(null,null,household.dataset.familyEdit);
        const button = event.target.closest('[data-minister]');
        if (button) openMinister(button.dataset.minister);
        const relative=event.target.closest('[data-add-relative]');
        if (relative) openMinister('0',relative.dataset.addRelative);
        if (event.target.closest('[data-close]')) close();
        const restore=event.target.closest('[data-restore-contact],[data-reverse-renewal]');
        if (restore) save(false,restore);
        if (event.target.closest('[data-remove]')) save(true);
    });
    box.addEventListener('cancel',event=>{event.preventDefault(); close();});
    box.addEventListener('submit',event=>{event.preventDefault(); save();});
    load();
    }
    document.addEventListener('serviam:admin',init);
    init();
})();

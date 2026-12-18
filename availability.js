(() => {
    // Calendar dates follow the parish day, independent of browser time zone and DST.
    const day = 86400000;
    const parse = value => Date.parse(value+'T00:00:00Z');
    const iso = time => new Date(time).toISOString().slice(0,10);
    const format = options => new Intl.DateTimeFormat('en-US',{...options,timeZone:'UTC'}).format;
    const readable = format({month:'short',day:'numeric',year:'numeric'});
    const monthLabel = format({month:'long',year:'numeric'});
    function button(label, action, description) {
        const el = document.createElement('button');
        el.type = 'button';
        el.textContent = label;
        el.onclick = action;
        if (description) el.setAttribute('aria-label',description);
        return el;
    }
    function calendar(root) {
        const household=root.hasAttribute('data-family-calendar');
        const field = root.querySelector('input[name=away]');
        if (!field || field.type==='hidden') return;
        const selected = new Set(field.value.split(/[\s,]+/).filter(Boolean));
        const existing = new Set(selected);
        const original = Object.entries(JSON.parse(root.dataset.saved || '{}'));
        const shared = new Map(original);
        const removed = document.createElement('input');
        removed.type='hidden';
        removed.name='removed_dates';
        const familyField = document.createElement('input');
        familyField.type='hidden';
        familyField.name='family_dates';
        function saveSharing() {
            familyField.value=JSON.stringify(Object.fromEntries(shared));
            if (!household) return;
            const cleared={};
            for (const [key,ids] of original) {
                const gone=ids.filter(id=>!shared.get(key)?.includes(id));
                if (gone.length) cleared[key]=gone;
            }
            removed.value=JSON.stringify(cleared);
        }
        const today = root.dataset.today;
        let month = parse(today.slice(0,7)+'-01');
        let range = false, start = null;
        const panel = document.createElement('div');
        panel.innerHTML = '<div class="sa-tools"><b>Unavailable dates</b><button type="button" aria-expanded="false">Choose dates</button></div>'+
            '<div class="sa-picker" hidden><div class="sa-mode"></div><p role="status"></p>'+
            '<div class="sa-nav"><button type="button" aria-label="Previous month">‹</button><b aria-live="polite"></b><button type="button" aria-label="Next month">›</button></div>'+
            '<div class="sa-grid"></div></div><div class="sa-selected"></div><small>Applies to all ministries. Save the form to keep your changes.</small>';
        const find = selector=>panel.querySelector(selector);
        const picker=find('.sa-picker'), toggle=find('.sa-tools button'), grid=find('.sa-grid');
        const message=find('p'), list=find('.sa-selected');
        const recipients=document.createElement('small');
        list.after(recipients);
        root.addEventListener('familychange',event=>{
            root.dataset.relatives=event.detail;
            shared.clear();
            sync();
        });
        const single=button('Single days',()=>mode(false));
        const span=button('Date range',()=>mode(true));
        const current=button('This month',()=>{month=parse(today.slice(0,7)+'-01'); draw();});
        find('.sa-mode').append(single,span,current);
        function mode(value) {
            range=value;
            start=null;
            draw();
        }
        function move(offset) {
            const date=new Date(month);
            date.setUTCMonth(date.getUTCMonth()+offset);
            if (date.getUTCFullYear()<1000 || date.getUTCFullYear()>9999) return;
            month=date.getTime();
            draw();
        }
        find('.sa-nav button:first-child').onclick=()=>move(-1);
        find('.sa-nav button:last-child').onclick=()=>move(1);
        toggle.onclick=()=>{
            picker.hidden=!picker.hidden;
            toggle.setAttribute('aria-expanded',String(!picker.hidden));
            if (picker.hidden) mode(false);
            else {
                draw();
                picker.scrollIntoView({block:'nearest'});
            }
        };
        function sync() {
            if (household) {
                picker.inert=false;
                toggle.disabled=false;
            }
            const dates=[...selected].sort();
            field.value=dates.join(',');
            const relatives=Object.entries(JSON.parse(root.dataset.relatives || '{}'));
            for (const key of shared.keys()) if (!selected.has(key)) shared.delete(key);
            saveSharing();
            recipients.hidden=household || !relatives.length || !dates.length;
            recipients.textContent='Sharing adds dates once. Removing them here later only changes this calendar.';
            toggle.textContent=household?(picker.hidden?'Add dates':'Hide calendar'):picker.hidden?(dates.length?'Edit dates':'Choose dates'):'Done';
            list.replaceChildren();
            if (household && !dates.length) list.textContent='No unavailable dates selected.';
            for (let i=0;i<dates.length;i++) {
                const first=parse(dates[i]);
                let last=first;
                const keys=[dates[i]];
                // Keep adjacent personal dates separate from a newly chosen vacation.
                while (i+1<dates.length && parse(dates[i+1])===last+day &&
                    (!relatives.length || (existing.has(dates[i])===existing.has(dates[i+1]) &&
                    String(shared.get(dates[i]))===String(shared.get(dates[i+1]))))) {
                    last+=day;
                    i++;
                    keys.push(dates[i]);
                }
                const label=readable(first)+(first===last?'':' – '+readable(last));
                const row=document.createElement('div');
                row.className='sa-period';
                if (household) {
                    const heading=document.createElement('b');
                    heading.textContent=label;
                    row.append(heading);
                    const edit=button('Edit dates',()=>{
                        const editor=document.createElement('div');
                        editor.className='sa-edit-range';
                        function dateInput(text,key) {
                            const label=document.createElement('label');
                            const input=document.createElement('input');
                            input.type='date';
                            input.value=key;
                            input.required=true;
                            label.append(text,input);
                            editor.append(label);
                            return input;
                        }
                        const from=dateInput('From',keys[0]);
                        const to=dateInput('Through',keys[keys.length-1]);
                        from.onchange=()=>to.min=from.value;
                        to.min=from.value;
                        to.oninput=()=>to.setCustomValidity('');
                        editor.append(button('Apply range',()=>{
                            if (!from.reportValidity() || !to.reportValidity()) return;
                            const ids=shared.get(keys[0]) || [];
                            const begin=parse(from.value), end=parse(to.value);
                            if (end<begin || end-begin>Math.max(365*day,last-first)) {
                                to.setCustomValidity('For a longer period, add another range.');
                                to.reportValidity();
                                to.setCustomValidity('');
                                return;
                            }
                            keys.forEach(key=>{selected.delete(key);shared.delete(key);});
                            for (let d=begin;d<=end;d+=day) {
                                const key=iso(d);
                                selected.add(key);
                                shared.set(key,[...new Set([...(shared.get(key)||[]),...ids])].sort((a,b)=>a-b));
                            }
                            month=parse(from.value.slice(0,7)+'-01');
                            draw();
                        }),button('Cancel edit',()=>draw()));
                        row.append(editor);
                        for (const control of list.querySelectorAll('.sa-period > button')) control.disabled=true;
                        picker.inert=true;
                        toggle.disabled=true;
                        from.focus();
                    },'Edit dates for '+label);
                    row.append(edit);
                }
                row.append(button(household?'Remove':label+' ×',()=>{
                    for (let d=first;d<=last;d+=day) selected.delete(iso(d));
                    draw();
                    toggle.focus({preventScroll:true});
                },'Remove '+label));
                if (relatives.length) {
                    const group=document.createElement('fieldset');
                    group.className='sa-family';
                    const title=document.createElement('legend');
                    const owner=['first_name','last_name'].map(name=>field.form.elements.namedItem(name)?.value).filter(Boolean).join(' ') || root.dataset.personName || 'This minister';
                    title.textContent=household?'Who will be away?':owner+' is included. Who else will be away?';
                    group.setAttribute('aria-label','Unavailable for '+label);
                    group.append(title);
                    function checkbox(text) {
                        const option=document.createElement('label');
                        const check=document.createElement('input');
                        check.type='checkbox';
                        option.append(check,' '+text);
                        group.append(option);
                        return check;
                    }
                    const all=relatives.length>1 ? checkbox(household?'Select whole family':'Select all listed relatives') : null;
                    const checks=relatives.map(([id,name])=>{
                        const duplicate=relatives.some(([other,n])=>other!==id && n===name);
                        const check=checkbox(duplicate ? name+' (#'+id+')' : name);
                        check.checked=shared.get(keys[0])?.includes(Number(id)) || false;
                        check.onchange=update;
                        return check;
                    });
                    function update() {
                        const ids=relatives.filter((_,i)=>checks[i].checked).map(([id])=>Number(id));
                        if (all) {
                            all.checked=ids.length===checks.length;
                            all.indeterminate=ids.length>0 && !all.checked;
                        }
                        for (const key of keys) {
                            if (ids.length) shared.set(key,ids);
                            else shared.delete(key);
                        }
                        saveSharing();
                    }
                    if (all) all.onchange=()=>{
                        checks.forEach(check=>check.checked=all.checked);
                        update();
                    };
                    if (all) {
                        const total=checks.filter(check=>check.checked).length;
                        all.checked=total===checks.length;
                        all.indeterminate=total>0 && !all.checked;
                    }
                    row.append(group);
                }
                list.append(row);
            }
        }
        function choose(time) {
            const key=iso(time);
            if (!range) {
                if (selected.has(key)) selected.delete(key);
                else selected.add(key);
            } else if (start===null) {
                start=time;
            } else {
                for (let d=Math.min(start,time);d<=Math.max(start,time);d+=day) {
                    selected.add(iso(d));
                    existing.delete(iso(d));
                }
                start=null;
                range=false;
            }
            draw();
            grid.querySelector('[data-date="'+key+'"]').focus({preventScroll:true});
        }
        function draw() {
            sync();
            if (picker.hidden) return;
            single.setAttribute('aria-pressed',String(!range));
            span.setAttribute('aria-pressed',String(range));
            toggle.disabled=start!==null;
            if (household) list.inert=start!==null;
            message.textContent=start!==null?'From '+readable(start)+'. Pick the last day or select Single days to cancel.':
                range?'Pick the first and last day, including both.':'Select days to block them. Select again to remove.';
            find('.sa-nav b').textContent=monthLabel(month);
            grid.replaceChildren();
            for (const name of ['Su','Mo','Tu','We','Th','Fr','Sa']) {
                const el=document.createElement('span');
                el.textContent=name;
                grid.append(el);
            }
            const date=new Date(month);
            const end=Date.UTC(date.getUTCFullYear(),date.getUTCMonth()+1,1);
            for (let time=month;time<end;time+=day) {
                const key=iso(time);
                const cell=button(new Date(time).getUTCDate(),()=>choose(time),readable(time));
                cell.dataset.date=key;
                cell.setAttribute('aria-pressed',String(selected.has(key)));
                if (time===month) cell.style.gridColumnStart=date.getUTCDay()+1;
                if (key===today) cell.setAttribute('aria-current','date');
                if (time===start) cell.className='sa-start';
                grid.append(cell);
            }
        }
        // An incomplete range must never silently disappear on save.
        field.form.addEventListener('submit',event=>{
            const pending=list.querySelector('.sa-edit-range');
            if (pending) {
                event.preventDefault();
                event.stopImmediatePropagation();
                pending.querySelector('input').focus();
                if (!pending.querySelector('small')) {
                    const warning=document.createElement('small');
                    warning.textContent='Apply the range or cancel the edit before saving.';
                    pending.append(warning);
                }
                return;
            }
            if (start===null) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            const details=root.closest('details');
            if (details) details.open=true;
            message.textContent='Finish the range from '+readable(start)+' or select Single days to cancel it before saving.';
            single.focus();
        },true);
        field.type='hidden';
        root.replaceChildren(field,familyField,panel);
        if (household) {
            root.append(removed);
            picker.hidden=original.length>0;
            toggle.setAttribute('aria-expanded',String(!picker.hidden));
            find('.sa-tools').append(button('Reset changes',()=>{
                selected.clear();
                shared.clear();
                original.forEach(([key,ids])=>{selected.add(key);shared.set(key,ids);});
                mode(false);
            }));
            draw();
            return;
        }
        sync();
    }
    window.serviamAvailability=scope=>scope.querySelectorAll('.serviam-away').forEach(calendar);
    window.serviamAvailability(document);
})();

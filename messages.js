(() => {
    function init() {
    const root=document.querySelector('[data-message]');
    if (!root) return;
    const data=JSON.parse(root.dataset.message);
    const form=root.querySelector('form');
    const {subject,body,destination}=form.elements;
    const sample=root.querySelector('.msg-sample');
    const fill=value=>value.replace(/\[([a-z_]+)\]/g,(token,key)=>Object.hasOwn(data.values,key)?data.values[key]:token);
    let target=body;
    const draft=()=>JSON.stringify([subject?.value,body.value]);
    const saved=draft();
    root.serviamDirty=()=>draft()!==saved;
    function preview(){
        sample.querySelector('strong').textContent=subject?fill(subject.value):'';
        const text=fill(body.value);
        const output=sample.querySelector('p');
        output.replaceChildren();
        text.split('[open_positions]').forEach((part,index)=>{
            if (index) {
                for (const label of ['Thursday, Jan 7, 2027, 10:00 AM (QLS) — Nursing Home Visitation','Wednesday, Feb 10, 2027, 6:00 PM (Ash Wednesday) — Lector']) {
                    const line=document.createElement('span');
                    line.style.display='block';
                    const action=document.createElement('u');
                    action.style.color='#433da1';
                    action.textContent='Volunteer now';
                    line.append(label+' ',action);
                    output.append(line);
                }
            }
            output.append(part);
        });
        sample.querySelector('small').textContent=data.sms?Array.from(text).length+' characters in preview. Longer texts may use multiple segments.':'';
    }
    for (const field of [subject,body].filter(Boolean)) {
        field.onfocus=()=>{target=field;};
        field.oninput=preview;
    }
    preview();
    const picker=root.querySelector('.msg-picker');
    const search=picker.querySelector('input');
    const categories=picker.querySelector('.msg-categories');
    const groups=[...picker.querySelectorAll('.msg-fields')];
    let active=groups[0];
    function showFields(){
        const query=search.value.toLowerCase().trim();
        let count=0;
        groups.forEach((group,index)=>{
            const chosen=group===active;
            categories.children[index].setAttribute('aria-pressed',String(!query && chosen));
            let matches=0;
            for(const button of group.querySelectorAll('[data-insert]')){
                button.hidden=!button.textContent.toLowerCase().includes(query);
                if(!button.hidden) matches++;
            }
            group.hidden=query ? !matches : !chosen;
            if(!group.hidden) count+=matches;
        });
        picker.querySelector('[role=status]').hidden=!!count;
        picker.querySelector('.msg-options').scrollTop=0;
    }
    groups.forEach(group=>{
        const button=document.createElement('button');
        button.type='button';
        button.textContent=group.querySelector('strong').textContent;
        button.onclick=()=>{active=group;search.value='';showFields();};
        categories.append(button);
    });
    showFields();
    search.oninput=showFields;
    search.onkeydown=e=>{
        if(e.key==='Enter'){
            e.preventDefault();
            picker.querySelector('.msg-fields:not([hidden]) button:not([hidden])')?.click();
        }
    };
    picker.ontoggle=()=>{if(picker.open) search.focus();};
    picker.addEventListener('keydown',e=>{
        if(e.key==='Escape'){e.preventDefault();picker.open=false;target.focus();}
    });
    root.querySelectorAll('[data-insert]').forEach(button=>button.onclick=()=>{
        if (['[code]','[temporary_password]','[upcoming_assignments]','[open_positions]','[denial_reason]'].includes(button.dataset.insert)) target=body;
        target.setRangeText(button.dataset.insert,target.selectionStart,target.selectionEnd,'end');
        picker.open=false;
        search.value='';
        showFields();
        target.focus();
        preview();
    });
    const reset=root.querySelector('[data-default]');
    if (reset) reset.onclick=()=>{
        if (!confirm('Replace this draft with the default wording? Save the template to keep the change.')) return;
        if (subject) subject.value=data.subject;
        body.value=data.body;
        preview();
    };
    document.querySelectorAll('.msg-menu a,.parish .sv-shortcuts a,.parish nav a').forEach(link=>link.addEventListener('click',event=>{
        if (draft()!==saved && !confirm('Leave without saving your edits?')) event.preventDefault();
    }));
    const test=root.querySelector('[data-test]');
    destination.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();test.click();}};
    test.onclick=async()=>{
        if (!form.reportValidity()) return;
        if (!destination.value.trim()) {destination.focus();return;}
        if (!confirm('Send a test to '+destination.value.trim()+' now?')) return;
        const payload=new FormData(form);
        payload.set('op','test_message');
        payload.set('_parish_json','1');
        test.disabled=true;
        try {
            const result=await parishPost(form,payload);
            if (result) await parishDialog('Test message',result.message);
        } catch {await parishDialog('Unable to confirm delivery','Check the destination before trying again.');}
        finally {test.disabled=false;}
    };
    }
    document.addEventListener('serviam:admin',init);
    init();
})();

(() => {
    function initDesigner() {
        const root=document.querySelector('[data-email-design]');
        if (!root || root.dataset.ready) return;
        root.dataset.ready='1';
        const config=JSON.parse(root.dataset.emailDesign);
        const form=root.querySelector('form');
        const field=name=>form.elements.namedItem(name);
        const frame=root.querySelector('iframe');
        const status=root.querySelector('[role=status]');
        const subject=root.querySelector('.sv-subject');
        const controls=root.querySelectorAll('button[type=submit],[data-test-design]');
        function values() {
            return Object.fromEntries(Object.keys(config.defaults).map(name=>{
                const input=field(name);
                return [name,input.type==='checkbox'?Number(input.checked):input.value];
            }));
        }
        let saved=JSON.stringify(values()), timer, preview, saving=false;
        root.serviamDirty=()=>saved!==JSON.stringify(values());
        function show(text,error=false) {
            status.textContent=text;
            status.classList.toggle('vacant',error);
        }
        async function request(mode) {
            const design=values();
            if (mode==='preview') {
                preview?.abort();
                preview=new AbortController();
            } else {
                if (saving) return;
                saving=true;
                controls.forEach(b=>b.disabled=true);
                show(mode==='test'?'Sending test…':'Saving…');
            }
            const body=new URLSearchParams({action:'serviam_email_design',mode,nonce:config.nonce,revision:config.revision,sample:field('sample').value});
            for (const [key,value] of Object.entries(design)) body.set('design['+key+']',value);
            const signal=mode==='preview'?preview.signal:undefined;
            try {
                const response=await fetch(config.url,{method:'POST',body,signal,credentials:'same-origin',mode:'same-origin'});
                const result=await response.json();
                if (signal?.aborted || !root.isConnected) return;
                if (!result.success) throw new Error(typeof result.data==='string'?result.data:'Reload the designer and try again.');
                if (mode==='preview') {
                    subject.textContent=result.data.subject;
                    frame.srcdoc=result.data.html;
                } else {
                    if (mode==='save') {
                        saved=JSON.stringify(design);
                        config.revision=result.data.revision;
                    }
                    show(result.data.message);
                }
            } catch (error) {
                if (!signal?.aborted) show(error.message || 'Unable to contact WordPress.',true);
            } finally {
                if (mode!=='preview') {
                    saving=false;
                    controls.forEach(b=>b.disabled=false);
                }
            }
        }
        function refresh() {
            clearTimeout(timer);
            preview?.abort();
            root.querySelectorAll('input[type=range]').forEach(i=>i.parentNode.querySelector('output').textContent=i.value+' px');
            root.querySelectorAll('[data-art]').forEach(row=>{
                const key=row.dataset.art;
                row.hidden=key==='image' && field('logo').value!=='custom';
                row.querySelector('[data-clear-art]').hidden=!Number(field(key).value);
                if (!Number(field(key).value)) row.querySelector('img').hidden=true;
            });
            if (!saving) show(root.serviamDirty()?'Unsaved changes':'');
            timer=setTimeout(()=>request('preview'),280);
        }
        function apply(settings) {
            for (const [name,value] of Object.entries(settings)) {
                const input=field(name);
                if (input.type==='checkbox') input.checked=value;
                else input.value=value;
            }
            refresh();
        }
        form.addEventListener('input',refresh);
        form.addEventListener('change',refresh);
        form.addEventListener('submit',e=>{e.preventDefault();request('save');});
        form.addEventListener('click',e=>{
            const b=e.target.closest('button');
            if (!b) return;
            if (b.dataset.preset) apply(config.presets[b.dataset.preset]);
            if (b.hasAttribute('data-restore-design') && confirm('Restore the default design and switch styling off? Save to apply.')) apply(config.defaults);
            if (b.hasAttribute('data-test-design')) request('test');
            if (b.dataset.width) {
                frame.classList.toggle('sv-mobile',b.dataset.width==='mobile');
                root.querySelectorAll('[data-width]').forEach(item=>item.setAttribute('aria-pressed',item===b?'true':'false'));
            }
            const row=b.closest('[data-art]');
            if (!row) return;
            const input=field(row.dataset.art);
            if (b.hasAttribute('data-clear-art')) {
                input.value=0;
                if (row.dataset.art==='image') field('logo').value='none';
                refresh();
                return;
            }
            if (!window.wp?.media) return show('Reload this page to open the Media Library.',true);
            const picker=wp.media({title:'Choose an email image',library:{type:'image'},multiple:false,button:{text:'Use image'}});
            picker.on('select',()=>{
                const image=picker.state().get('selection').first();
                input.value=image.id;
                const thumb=row.querySelector('img');
                thumb.src=image.get('sizes')?.thumbnail?.url || image.get('url');
                thumb.hidden=false;
                refresh();
            });
            picker.open();
        });
        refresh();
    }
    document.addEventListener('serviam:admin',initDesigner);
    document.addEventListener('click',event=>{
        const root=document.querySelector('[data-email-design]');
        if (!root || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link=event.target.closest('.parish nav a,.sv-shortcuts a,#toplevel_page_parish-roster a,.sv-tabs a');
        if (link && !link.target && root.serviamDirty?.() && !confirm('Leave without saving the email design?')) event.preventDefault();
    },true);
    initDesigner();
})();

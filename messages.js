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

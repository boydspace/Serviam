(() => {
    function filter(root, pick) {
        let total=0, shown=0;
        const search=root.querySelector('[data-search]').value.trim().toLowerCase();
        const mode=root.querySelector('[data-mode]').value;
        for (const box of root.querySelectorAll('[data-pick-key]')) {
            const label=box.closest('label');
            const show=(!mode || box.dataset.modeKey===mode) && label.textContent.toLowerCase().includes(search);
            label.style.display=show?'':'none';
            if (pick) box.checked=pick==='pick' && show;
            if (box.checked) total++;
            if (show) shown++;
        }
        root.querySelector('[data-total]').textContent=total+' selected · '+shown+' visible';
    }
    document.addEventListener('input',e=>{
        const root=e.target.closest('[data-campaign]');
        if (root && e.target.matches('[data-search],[data-mode],[data-pick-key]')) filter(root);
    });
    document.addEventListener('click',async e=>{
        const button=e.target.closest('[data-campaign] button[data-cmd]');
        if (!button) return;
        const root=button.closest('[data-campaign]');
        if (root.hasAttribute('aria-busy')) return;
        let task=button.dataset.cmd;
        if (['pick','clear'].includes(task)) return filter(root,task);
        let cid=root.dataset.campaign;
        const preview=root.querySelector('[data-preview]');
        const args={};
        if (task==='open') cid=root.querySelector('[data-campaign-select]').value;
        if (task==='create') {
            args.name=root.querySelector('[data-name]').value.trim();
            args.size=root.querySelector('[data-size]').value;
            args.selected=Object.fromEntries([...root.querySelectorAll('[data-pick-key]:checked')].map(box=>[box.dataset.pickKey,box.value]));
        }
        if (task==='archive' && !confirm('Remove this campaign history? Accounts and the delivery log stay in place.')) return;
        if (task==='retry' || task==='preview') {
            args.retry=task==='retry';
            task='preview';
        } else if (['send','test','sample'].includes(task)) {
            args.sample=preview.querySelector('select').value;
            args.retry=preview.dataset.retry==='1';
            args.proof=preview.dataset.proof;
            if (task==='sample') task='preview';
            if (task==='send') {
                if (!confirm('Send to the '+preview.dataset.count+' listed recipients now? This replaces their passwords, signs them out and enables selected restored accounts.')) return;
                args.confirm=true;
            }
        }
        const status=root.querySelector('[role=status]');
        const request=new URLSearchParams({action:'serviam_campaign',nonce:root.dataset.nonce,front:root.dataset.front,task,cid,payload:JSON.stringify(args)});
        root.setAttribute('aria-busy','true');
        root.inert=true;
        status.textContent=task==='send'?'Sending this batch. Keep the page open…':'Working…';
        try {
            const response=await fetch(root.dataset.url,{method:'POST',credentials:'same-origin',body:request});
            const result=await response.json();
            if (!result.success) {
                status.textContent=typeof result.data==='string'?result.data:'Refresh the page and review delivery status.';
                status.scrollIntoView({block:'nearest'});
                return;
            }
            const data=result.data;
            if (data.html) {
                const template=document.createElement('template');
                template.innerHTML=data.html;
                const next=template.content.querySelector('[data-campaign]');
                root.replaceWith(next);
                next.querySelector('[role=status]').textContent=data.notice||'';
                next.scrollIntoView({block:'nearest'});
                return;
            }
            status.textContent=data.notice||'';
            if (task==='preview') {
                preview.dataset.retry=args.retry?'1':'0';
                preview.dataset.count=Object.keys(data.list).length;
                preview.dataset.proof=data.proof;
                preview.innerHTML=`<h3>Review this batch</h3><ol></ol>
                    <label>Sample recipient<select></select></label> <button type="button" class="button" data-cmd="sample">Update preview</button>
                    <div style="background:#f2f3ff;border-radius:12px;padding:18px;margin:14px 0;overflow-wrap:anywhere"><strong></strong><p style="white-space:pre-wrap"></p></div>
                    <p>Verify each contact. Sending replaces passwords with new 48-hour passwords, ends existing sessions and enables restored logins. Tests use a sample password and go only to your WordPress email.</p>
                    <button type="button" class="button" data-cmd="test">Send test to myself</button>
                    <button type="button" class="button button-primary" data-cmd="send">Send reviewed batch</button>`;
                for (const [key,label] of Object.entries(data.list)) {
                    const li=document.createElement('li');
                    li.textContent=label;
                    preview.querySelector('ol').append(li);
                    preview.querySelector('select').add(new Option(label,key,false,key===String(data.sample)));
                }
                preview.querySelector('strong').textContent=data.subject;
                preview.querySelector('div p').textContent=data.body;
                preview.querySelector('select').onchange=()=>{
                    preview.querySelector('[data-cmd=test]').disabled=true;
                    preview.querySelector('[data-cmd=send]').disabled=true;
                };
            }
            if (task==='test') status.scrollIntoView({block:'nearest'});
        } catch {
            status.textContent='Could not confirm the result. Refresh status and check the delivery log before retrying.';
        } finally {
            root.inert=false;
            root.removeAttribute('aria-busy');
        }
    });
})();

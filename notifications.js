(() => {
    function show(root,index=0) {
        const pages=root.querySelector('[data-notice-pages]');
        if (!pages) return;
        const category=root.querySelector('[data-notice-filter]').value;
        const urgent=root.querySelector('[data-notice-urgent]').checked;
        let count=0;
        root.querySelectorAll('.sv-alert').forEach(row=>{
            const match=(!category || row.dataset.category===category) && (!urgent || row.dataset.level==='0');
            row.hidden=!match || Math.floor(count++ / 6)!==index;
        });
        pages.dataset.index=index;
        pages.hidden=count>0 && count<=6;
        pages.querySelector('span').textContent=count?'Page '+(index+1)+' of '+Math.ceil(count/6):'No matching alerts';
        pages.querySelector('[data-shift="-1"]').disabled=index===0;
        pages.querySelector('[data-shift="1"]').disabled=(index+1)*6>=count;
    }
    const init=()=>document.querySelectorAll('.sv-notifications').forEach(root=>show(root));
    document.addEventListener('serviam:admin',init);
    init();
    document.addEventListener('change',e=>{
        if (e.target.matches('[data-notice-filter],[data-notice-urgent]')) show(e.target.closest('.sv-notifications'));
    });
    document.addEventListener('click',async e=>{
        const root=e.target.closest('.sv-notifications');
        if (!root) return;
        const shift=e.target.closest('[data-shift]');
        if (shift) return show(root,Number(shift.parentNode.dataset.index)+Number(shift.dataset.shift));
        const refresh=e.target.closest('[data-notice-refresh]');
        if (!refresh) return;
        refresh.disabled=true;
        const status=root.querySelector('[role=status]');
        status.textContent='Checking alerts…';
        try {
            const response=await fetch(root.dataset.endpoint,{method:'POST',credentials:'same-origin',
                body:new URLSearchParams({action:'serviam_notifications',nonce:root.dataset.nonce,front:root.dataset.front})});
            const data=await response.json();
            if (!data.success) throw new Error();
            const tpl=document.createElement('template');
            tpl.innerHTML=data.data;
            const next=tpl.content.querySelector('.sv-notifications');
            const filter=next.querySelector('[data-notice-filter]');
            if (filter) {
                filter.value=root.querySelector('[data-notice-filter]')?.value || '';
                if (filter.selectedIndex<0) filter.selectedIndex=0;
                next.querySelector('[data-notice-urgent]').checked=!!root.querySelector('[data-notice-urgent]')?.checked;
            }
            show(next);
            root.replaceWith(next);
            next.querySelector('button').focus({preventScroll:true});
        } catch {
            refresh.disabled=false;
            status.textContent='Alerts may be out of date. Reload the dashboard to refresh your session.';
        }
    });
})();

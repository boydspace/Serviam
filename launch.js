document.addEventListener('click', async event => {
    const button=event.target.closest('button[data-launch]');
    if (!button) return;
    const root=button.closest('[data-launch-url]');
    if (!root || root.hasAttribute('aria-busy')) return;
    const body=root.querySelector('[data-launch-body]');
    const status=root.querySelector('[role=status]');
    const toggle=root.querySelector('[data-launch=open]');
    const task=button.dataset.launch;
    if (task==='open' && body.firstElementChild) {
        body.replaceChildren();
        status.textContent='';
        toggle.textContent='Resume wizard';
        toggle.setAttribute('aria-expanded','false');
        return;
    }
    const step=button.dataset.key || body.querySelector('[data-current]')?.dataset.current || '';
    const {nonce,front,launchUrl}=root.dataset;
    root.setAttribute('aria-busy','true');
    status.textContent='Checking parish setup…';
    try {
        const response=await fetch(launchUrl,{method:'POST',credentials:'same-origin',
            body:new URLSearchParams({action:'serviam_launch',nonce,front,task,step,version:button.dataset.version||''})});
        const result=await response.json();
        if (!result.success) {
            status.textContent=typeof result.data==='string'?result.data:'Refresh the dashboard and try again.';
            return;
        }
        body.innerHTML=result.data;
        toggle.textContent='Close wizard';
        toggle.setAttribute('aria-expanded','true');
        status.textContent='';
        body.querySelector('h3').focus({preventScroll:true});
        if (root.getBoundingClientRect().top<0) root.scrollIntoView({block:'start'});
    } catch {
        status.textContent='Could not confirm the result. Reload the dashboard and check your progress.';
    } finally { root.removeAttribute('aria-busy'); }
});

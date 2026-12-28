(() => {
    const selector = '[data-sv-portal]';
    const sidebar='#toplevel_page_parish-roster';
    const partial = '[data-sv-portal="all"] .sv-help a,.sv-tabs a,.sv-tools a,.sv-pills a,.sv-home a,.sv-roster a,.sv-parish-filters a,.sv-admin a,.sv-admin-menu a,.sv-subnav a,.sv-shortcuts a,.msg-menu a,'+sidebar+' a';
    function syncSidebar(root) {
        const current=root.querySelector('.sv-admin-menu [aria-current]');
        if (!current) return;
        const section=url=>url.searchParams.get('history')==='backups'?'backups':url.searchParams.get('tab')||'dashboard';
        const tab=section(new URL(current.href));
        document.querySelectorAll(sidebar+' .wp-submenu a').forEach(link=>{
            const active=section(new URL(link.href))===tab;
            link.classList.toggle('current',active);
            link.closest('li').classList.toggle('current',active);
            if (active) link.setAttribute('aria-current','page');
            else link.removeAttribute('aria-current');
        });
    }
    function helpSearch(root) {
        root.querySelectorAll('.sv-help').forEach(help=>{
            const tools=help.querySelector('.sv-help-tools');
            if (!tools || !tools.hidden) return;
            const input=tools.querySelector('input');
            const topic=tools.querySelector('select');
            const status=help.querySelector('[role=status]');
            const normalize=text=>text.toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();
            const sections=[...help.querySelectorAll('[data-help-topic]')];
            function update() {
                const words=normalize(input.value).split(' ').filter(Boolean);
                let count=0;
                for (const section of sections) {
                    const before=count;
                    for (const item of section.querySelectorAll('details')) {
                        const text=normalize([section.dataset.helpTopic,item.dataset.keywords,item.textContent].join(' '));
                        item.hidden=(topic.value!=='' && section.dataset.helpTopic!==topic.value) || !words.every(word=>text.includes(word));
                        if (!item.hidden) count++;
                    }
                    section.hidden=count===before;
                }
                status.textContent=!count?'No matching guides. Try a shorter search or clear the topic.':words.length || topic.value?count+(count===1?' guide':' guides'):'';
            }
            input.addEventListener('input',update);
            topic.addEventListener('change',update);
            tools.querySelector('button').onclick=()=>{
                input.value=topic.value='';
                update();
                input.focus();
            };
            tools.hidden=false;
            update();
        });
    }
    helpSearch(document);
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button) return;
        const link = event.target.closest('.sv-lead-board a[href^="#sv-duty-"]');
        if (!link) return;
        const heading = document.getElementById(link.hash.slice(1));
        if (!heading) return;
        const plan = heading.closest('details');
        if (plan) plan.open = true;
        heading.focus({preventScroll:true});
    });
    let active;
    const assets = new Map();

    // Load only Serviam's own administration assets when entering management.
    async function loadManagement(page) {
        for (const handle of ['parish-roster','serviam-availability','serviam-messages','parish-editor']) {
            const sheet = page.getElementById(handle+'-css');
            if (sheet && !document.getElementById(sheet.id)) document.head.append(sheet.cloneNode(true));
        }
        for (const handle of ['parish-roster','serviam-availability','serviam-notifications','serviam-ministers','serviam-messages','parish-editor','serviam-branding','serviam-mobile-qr']) {
            const source = page.getElementById(handle+'-js');
            if (!source?.src) continue;
            if (assets.has(handle)) { await assets.get(handle); continue; }
            if (document.getElementById(source.id)) continue;
            if (!assets.has(handle)) {
                const src = new URL(source.src, location.href);
                if (src.origin !== location.origin) throw new Error('External asset');
                assets.set(handle, new Promise((resolve,reject) => {
                    const script = document.createElement('script');
                    script.id=source.id;
                    script.src=src.href;
                    script.onload=resolve;
                    script.onerror=reject;
                    document.body.append(script);
                }));
            }
            await assets.get(handle);
        }
    }

    async function navigate(root, url, back=false, signup=null) {
        active?.abort();
        const controller = active = new AbortController();
        const part = root.dataset.svPortal;
        const oldNav = signup?.row || root.querySelector('.sv-admin-menu') || root.querySelector('.sv-tabs') || root;
        const top = oldNav.getBoundingClientRect().top;
        root.setAttribute('aria-busy','true');
        try {
            const response = await fetch(url, {signal:controller.signal,credentials:'same-origin',cache:'no-store',mode:'same-origin'});
            if (!response.ok) throw new Error('Portal unavailable');
            const page = new DOMParser().parseFromString(await response.text(),'text/html');
            const next = [...page.querySelectorAll(selector)].find(el=>el.dataset.svPortal===part);
            if (!next || response.redirected) throw new Error('No portal');
            if (controller.signal.aborted) return;
            if (!back) {
                history.replaceState({...history.state,serviamPart:part},'',location.href);
                history.pushState({serviamPart:part},'',response.url+url.hash);
            }
            root.replaceWith(next);
            helpSearch(next);
            window.serviamAvailability?.(next);
            window.serviamFamilySwitch?.(next);
            window.serviamLeaderMembers?.(next);
            if (part==='wp-admin' || next.classList.contains('sv-manager')) {
                if (part==='wp-admin') {
                    document.title=page.title;
                    syncSidebar(next);
                }
                document.dispatchEvent(new CustomEvent('serviam:admin'));
                await loadManagement(page);
            }
            if (controller.signal.aborted) return;
            if (signup) {
                const row = next.querySelector('[data-sv-service="'+signup.row.dataset.svService+'"]') || next;
                const message=document.createElement('p');
                message.setAttribute('role',signup.ok?'status':'alert');
                message.textContent=signup.text;
                message.tabIndex=-1;
                row.prepend(message);
                window.scrollBy(0,row.getBoundingClientRect().top - Math.max(48,top));
                message.focus({preventScroll:true});
                return;
            }
            const target=url.hash && document.getElementById(url.hash.slice(1));
            if (target && next.contains(target)) {
                target.scrollIntoView();
                return;
            }
            const nav = next.querySelector('.sv-admin-menu') || next.querySelector('.sv-tabs') || next;
            window.scrollBy(0,nav.getBoundingClientRect().top - (top < 0 ? 48 : top));
            const heading = next.querySelector('.sv-subnav [aria-current],.sv-admin-menu [aria-current]') || next.querySelector('h2') || next;
            if (heading.matches('a')) { heading.focus({preventScroll:true}); return; }
            heading.tabIndex=-1;
            heading.focus({preventScroll:true});
        } catch (error) {
            if (!controller.signal.aborted) location.assign(url.href);
        } finally {
            if (active===controller) root.removeAttribute('aria-busy');
        }
    }

    document.addEventListener('click',event=>{
        if (event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link=event.target.closest(partial);
        const root=link?.closest(selector) || (link?.closest(sidebar) && document.querySelector('[data-sv-portal="wp-admin"]'));
        if (!root || link.target || link.hasAttribute('download')) return;
        const url=new URL(link.href);
        if (url.origin!==location.origin || url.pathname!==location.pathname || (url.hash && url.search===location.search)) return;
        if (root.dataset.svPortal==='wp-admin' && url.searchParams.get('page')!=='parish-roster') return;
        if (link.closest(sidebar) && document.querySelector('[data-message]')?.serviamDirty?.() && !confirm('Leave without saving your edits?')) {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        navigate(root,url);
    });
    document.addEventListener('submit',event=>{
        const form=event.target;
        const root=form.closest(selector);
        if (root && !event.defaultPrevented && form.matches('.sv-direct-signup form')) {
            event.preventDefault();
            if (root.dataset.signing) return;
            root.dataset.signing='1';
            const url=new URL(location.href);
            const row=form.closest('[data-sv-service]');
            const data=new FormData(form);
            data.set('sv_inline','1');
            const buttons=root.querySelectorAll('.sv-direct-signup button');
            buttons.forEach(button=>button.disabled=true);
            const pending={cover:'Confirming coverage…',signup:'Signing up…',request:'Requesting a substitute…',withdraw:'Withdrawing request…'};
            form.querySelector('button').textContent=pending[data.get('op')] || 'Saving…';
            fetch(form.action,{method:'POST',body:data,mode:'same-origin',credentials:'same-origin'})
                .then(response=>response.json())
                .then(result=>{
                    if (!root.isConnected || root.hasAttribute('aria-busy')) return;
                    return navigate(root,url,true,{row,ok:result.success,text:result.data});
                })
                .catch(()=>{
                    if (!root.isConnected) return;
                    const message=document.createElement('p');
                    message.setAttribute('role','alert');
                    message.textContent='Could not confirm the change. Refresh the schedule before trying again.';
                    form.replaceWith(message);
                });
            return;
        }
        if (!root || event.defaultPrevented || form.method!=='get' || !form.matches('.sv-parish-filters,.sv-admin form,.sv-management-button')) return;
        const url=new URL(form.action);
        if (url.origin!==location.origin) return;
        url.search=new URLSearchParams(new FormData(form));
        event.preventDefault();
        navigate(root,url);
    });
    window.addEventListener('popstate',event=>{
        const part=event.state?.serviamPart;
        if (!part) return;
        const root=[...document.querySelectorAll(selector)].find(el=>el.dataset.svPortal===part);
        if (root) navigate(root,new URL(location.href),true);
    });
})();

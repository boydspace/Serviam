(() => {
    document.querySelectorAll('form[data-sv-registration]').forEach(form => {
        const details = form.querySelector('[data-application]');
        const verify = form.querySelector('[data-verification]');
        const status = form.querySelector('[role=status]');
        const submit = form.querySelector('[type=submit]');
        const reset = form.querySelector('[type=button]');
        const stage = token => {
            details.disabled = details.hidden = !!token;
            verify.disabled = verify.hidden = reset.hidden = !token;
            form.elements.challenge.value = token;
            form.elements.pin.value = '';
            submit.textContent = token ? 'Verify and submit application' : 'Email me a code';
            status.textContent = token ? 'Enter the code we emailed you. It expires in 10 minutes.' : '';
            if (token) form.elements.pin.focus();
        };
        reset.onclick = () => stage('');
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submit.disabled) return;
            if (!details.disabled && !details.querySelector('input[name="interests[]"]:checked')) {
                status.textContent = 'Choose at least one ministry.';
                return;
            }
            submit.disabled = reset.disabled = true;
            status.textContent = verify.disabled ? 'Sending your code…' : 'Checking your code…';
            try {
                const response = await fetch(form.action, {method:'POST',body:new FormData(form)});
                const result = await response.json();
                if (!result.success) {
                    status.textContent = typeof result.data === 'string' ? result.data : 'Refresh the page and try again.';
                } else if (result.data.submitted) {
                    form.reset();
                    verify.hidden = submit.hidden = reset.hidden = true;
                    status.textContent = 'Thank you. Your application is awaiting parish review. We will email you the decision.';
                } else stage(result.data.challenge);
            } catch {
                status.textContent = 'Could not confirm your request. Check your connection and try again.';
            } finally {
                submit.disabled = reset.disabled = false;
            }
        });
    });
})();

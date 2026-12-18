document.addEventListener('click', async event => {
    const button = event.target.closest('[data-sv-copy]');
    if (!button) return;
    const input = button.closest('details').querySelector('[data-sv-feed]');
    input.select();
    try {
        await navigator.clipboard.writeText(input.value);
        button.nextElementSibling.textContent = 'Link copied';
    } catch {
        button.nextElementSibling.textContent = 'Copy the selected link manually.';
    }
});

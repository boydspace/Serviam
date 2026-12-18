function serviamFamilySwitch(scope) {
scope.querySelectorAll('[data-family-switch]').forEach(select => {
    const profiles = select.closest('.serviam-portal').querySelectorAll('[data-serviam-profile]');
    const show = () => {
        for (const profile of profiles) {
            profile.hidden = !!select.value && profile.dataset.serviamProfile !== select.value;
        }
    };
    select.addEventListener('change',show);
    show();
});
}
serviamFamilySwitch(document);

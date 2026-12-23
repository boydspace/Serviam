(() => {
    function init() {
    const button=document.getElementById('serviam-logo');
    if (!button) return;
    const logo=button.form.elements.parish_logo;
    const status=document.getElementById('serviam-logo-status');
    button.onclick=()=>{
        const picker=wp.media({title:'Choose parish logo',library:{type:'image'},multiple:false,button:{text:'Use this logo'}});
        picker.on('select',()=>{
            const image=picker.state().get('selection').first();
            logo.value=image.id;
            status.textContent=image.get('filename')+' selected';
        });
        picker.open();
    };
    document.getElementById('serviam-reset-logo').onclick=()=>{
        logo.value='0';
        status.textContent='Serviam emblem selected';
    };
    }
    document.addEventListener('serviam:admin',init);
    init();
})();

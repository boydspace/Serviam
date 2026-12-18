(() => {
    function format(event) {
        const field=event.target;
        if (!field.matches?.('input[type=tel],input[name=contact],input[name=destination]')) return;
        const raw=field.value.trim();
        if (!/^\+?[\d .()-]+$/.test(raw)) return;
        let digits=raw.replace(/\D/g,'');
        if (!raw.startsWith('+') && digits.length===10) digits='1'+digits;
        if (!raw.startsWith('+') && !digits.startsWith('1')) return;
        const match=/^([17])(\d{3})(\d{3})(\d{4})$/.exec(digits);
        if (!match) return;
        const [,country,area,exchange,line]=match;
        const before=field.value.slice(0,field.selectionStart).replace(/\D/g,'').length;
        const extra=digits.length-raw.replace(/\D/g,'').length;
        const formatted='+'+country+' ('+area+') '+exchange+'-'+line;
        if (field.value===formatted) return;
        field.value=formatted;
        const indices=[...formatted.matchAll(/\d/g)];
        const cursor=(indices[before+extra-1]?.index??-1)+1;
        field.setSelectionRange(cursor,cursor);
    }
    document.addEventListener('input',format);
    document.addEventListener('change',format);
})();

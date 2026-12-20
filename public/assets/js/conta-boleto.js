// Trava da conta de boleto: título de tipo que registra boleto só cai numa
// conta que emite boletos. No <select name="conta_destino_id" data-tipos-boleto='["boleto"]'>
// as opções trazem data-boleto="1|0" (opcoesContas); o tipo é o select[name=tipo]
// do mesmo formulário. As outras contas ficam desabilitadas; havendo uma só
// conta de boleto, ela já vem escolhida. O servidor confere de novo ao salvar.
(() => {
    function aplicar(conta) {
        const tipos = JSON.parse(conta.dataset.tiposBoleto || '[]');
        const tipo = conta.form ? conta.form.querySelector('select[name=tipo]')?.value : '';
        const deBoleto = [...conta.querySelectorAll('option[data-boleto="1"]')];
        const trava = tipos.includes(tipo) && deBoleto.length > 0;
        conta.querySelectorAll('option[data-boleto]').forEach((o) => {
            o.disabled = trava && o.dataset.boleto !== '1';
            o.textContent = o.textContent.replace(/ \(não emite boleto\)$/, '') + (o.disabled ? ' (não emite boleto)' : '');
        });
        if (trava && (!conta.value || conta.selectedOptions[0]?.disabled)) {
            conta.value = deBoleto.length === 1 ? deBoleto[0].value : '';
        }
    }
    window.aplicarTravaContaBoleto = aplicar;
    document.addEventListener('change', (ev) => {
        if (ev.target.matches('select[name=tipo]') && ev.target.form) ev.target.form.querySelectorAll('select[data-tipos-boleto]').forEach(aplicar);
    });
    // Formulários que chegam depois (janela do título): confere ao tocar na conta.
    document.addEventListener('focusin', (ev) => { if (ev.target.matches('select[data-tipos-boleto]')) aplicar(ev.target); });
    document.querySelectorAll('select[data-tipos-boleto]').forEach(aplicar);
})();

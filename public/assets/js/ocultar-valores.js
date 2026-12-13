// Ocultar valores: com o olho do topo ligado, todo texto com "R$ ..." ganha a
// classe .valor-oculto (borrado pelo CSS). A escolha fica no navegador
// (localStorage), e o <head> já liga a classe antes de desenhar a página,
// para nenhum valor aparecer nem por um instante.
(function () {
    const CHAVE = 'girosys-ocultar-valores';
    const raiz = document.documentElement;
    const DINHEIRO = /R\$\s?-?\s?[\d.]+(,\d{2})?/;

    function marcar(no) {
        if (no.nodeType === Node.TEXT_NODE) {
            const pai = no.parentNode;
            if (!pai || !DINHEIRO.test(no.nodeValue) || pai.closest?.('.valor-oculto, script, style, textarea, option')) return;
            if (pai instanceof SVGElement) { pai.classList.add('valor-oculto'); return; }
            // Envolve só o valor, para o rótulo ao lado continuar legível.
            const partes = no.nodeValue.split(/(R\$\s?-?\s?[\d.]+(?:,\d{2})?)/);
            const frag = document.createDocumentFragment();
            partes.forEach((p, i) => {
                if (!p) return;
                if (i % 2) { const s = document.createElement('span'); s.className = 'valor-oculto'; s.textContent = p; frag.appendChild(s); }
                else frag.appendChild(document.createTextNode(p));
            });
            pai.replaceChild(frag, no);
            return;
        }
        if (no.nodeType === Node.ELEMENT_NODE && !no.classList.contains('valor-oculto')) {
            const andar = document.createTreeWalker(no, NodeFilter.SHOW_TEXT);
            const textos = [];
            while (andar.nextNode()) textos.push(andar.currentNode);
            textos.forEach(marcar);
        }
    }

    let observador = null;
    function ligarMarcacao() {
        marcar(document.body);
        observador = new MutationObserver((mudancas) => mudancas.forEach((m) => {
            if (m.type === 'characterData') marcar(m.target);
            m.addedNodes.forEach(marcar);
        }));
        observador.observe(document.body, { childList: true, subtree: true, characterData: true });
    }

    function aplicar(ocultar) {
        raiz.classList.toggle('ocultar-valores', ocultar);
        const botao = document.getElementById('botao-ocultar-valores');
        if (botao) {
            botao.classList.toggle('ligado', ocultar);
            botao.title = ocultar ? 'Mostrar os valores' : 'Ocultar os valores';
            botao.querySelector('i').className = 'bi ' + (ocultar ? 'bi-eye-slash' : 'bi-eye');
        }
        if (ocultar && !observador) ligarMarcacao();
    }

    window.alternarOcultarValores = function () {
        const ocultar = !raiz.classList.contains('ocultar-valores');
        try { localStorage.setItem(CHAVE, ocultar ? '1' : '0'); } catch (e) { /* navegador sem armazenamento */ }
        aplicar(ocultar);
    };
    aplicar(raiz.classList.contains('ocultar-valores'));
})();

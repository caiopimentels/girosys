// PDF de vários boletos num arquivo só: busca um por um no Inter
// (boleto_pdf.php) e junta aqui no navegador (pdf-lib), pronto para imprimir.
// itens: [{id, nome}] só dos que têm boleto; falhas: textos dos que ficaram de fora.
async function juntarPdfsBoletos(botao, itens, falhas = [], nomeArquivo = '') {
    if (itens.length > 100) { alert('No máximo 100 boletos por vez.'); return; }
    const textoOriginal = botao.innerHTML;
    botao.disabled = true;
    try {
        if (!window.PDFLib) {
            await new Promise((ok, erro) => {
                const s = document.createElement('script');
                s.src = 'https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js';
                s.onload = ok; s.onerror = () => erro(new Error('Não consegui carregar o juntador de PDF.'));
                document.head.appendChild(s);
            });
        }
        const final = await PDFLib.PDFDocument.create();
        for (let i = 0; i < itens.length; i++) {
            botao.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Baixando ' + (i + 1) + ' de ' + itens.length + '...';
            try {
                const r = await fetch('/receber/boleto_pdf.php?id=' + itens[i].id);
                if (!(r.headers.get('Content-Type') || '').includes('pdf')) throw new Error((await r.text()).replace(/<[^>]+>/g, '').slice(0, 150));
                const doc = await PDFLib.PDFDocument.load(await r.arrayBuffer());
                (await final.copyPages(doc, doc.getPageIndices())).forEach((p) => final.addPage(p));
            } catch (e) {
                falhas.push(itens[i].nome + ': ' + e.message);
            }
        }
        if (final.getPageCount()) {
            const blob = new Blob([await final.save()], { type: 'application/pdf' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = nomeArquivo || 'boletos-' + new Date().toISOString().slice(0, 10) + '.pdf';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
        }
        if (falhas.length) alert('Ficaram de fora (' + falhas.length + '):\n' + falhas.join('\n'));
    } catch (e) {
        alert(e.message);
    } finally {
        botao.disabled = false;
        botao.innerHTML = textoOriginal;
    }
}

// Tela "Nova operação de desconto": monta as linhas e recalcula tudo ao
// vivo. A conta é a mesma de includes/desconto.php (que é a que vale ao gravar):
//   juros = valor × taxa% / 30 × dias   (juros simples, mês de 30 dias)
(function () {
    const { estado, contas, tipos } = window.OPERACAO;
    const tiposBoleto = window.OPERACAO.tiposBoleto || [];
    const $ = (sel, el = document) => el.querySelector(sel);
    const tabelaTitulos = $('#tabela-titulos');
    const corpoAdiant = $('#corpo-adiantamentos');
    const campoCliente = $('#cliente_nome');
    const campoTaxa = $('#taxa');
    let seq = 0;
    let clienteAtual = null; // resposta de /pessoas/info.php
    let taxaDigitada = estado.taxa !== '';
    let repassesCorrigidos = 0; // repasses marcados, corrigidos até a data base (para o cálculo de parcelas)
    let liquidoTitulos = 0; // líquido dos títulos já na tabela (o lote seguinte cobre o que falta)
    // Despesas a deixar marcadas quando a lista do cliente chegar: id => valor usado.
    let marcarAoCarregar = new Map(estado.adiantamentos.map((a) => [String(a.id), a.valor_usado]));
    let quitarAoCarregar = new Set(estado.adiantamentos.filter((a) => a.quitar_resto).map((a) => String(a.id)));

    const arred = (n) => Math.round((n + Number.EPSILON) * 100) / 100;
    const reais = (n) => Moeda.reais(n);
    const escapar = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ajax = { headers: { 'X-Requested-With': 'XMLHttpRequest' } };

    function diasEntre(de, ate) {
        if (!de || !ate) return 0;
        const [a1, m1, d1] = de.split('-').map(Number);
        const [a2, m2, d2] = ate.split('-').map(Number);
        return Math.round((Date.UTC(a2, m2 - 1, d2) - Date.UTC(a1, m1 - 1, d1)) / 86400000);
    }
    const juros = (valor, taxa, dias) => (dias > 0 ? arred(valor * taxa / 100 / 30 * dias) : 0);
    const taxaAtual = () => Moeda.ler(campoTaxa.value);

    function somarDias(data, dias) {
        if (!data) return '';
        const [a, m, d] = data.split('-').map(Number);
        return new Date(Date.UTC(a, m - 1, d + dias)).toISOString().slice(0, 10);
    }

    function opcoesConta(selecionada) {
        return '<option value="">—</option>' + contas.map((c) => `<option value="${c.id}" ${String(c.id) === String(selecionada) ? 'selected' : ''}>${escapar(c.nome)}</option>`).join('');
    }

    // Trava: título de tipo que registra boleto só cai em conta que emite boleto
    // (as outras ficam desabilitadas; havendo uma só, ela já vem escolhida).
    function travarContaBoleto(tb) {
        const sel = campo(tb, 'conta_destino_id');
        const deBoleto = contas.filter((c) => c.boleto);
        const trava = tiposBoleto.includes(campo(tb, 'tipo').value) && deBoleto.length > 0;
        [...sel.options].forEach((o) => {
            const c = contas.find((x) => String(x.id) === o.value);
            if (!c) return;
            o.disabled = trava && !c.boleto;
            o.textContent = c.nome + (o.disabled ? ' (não emite boleto)' : '');
        });
        if (trava && (!sel.value || sel.selectedOptions[0]?.disabled)) sel.value = deBoleto.length === 1 ? String(deBoleto[0].id) : '';
    }

    // ---------------- Títulos ----------------
    // Cada título é um cartão (div.titulo): a linha principal (tipo, vencimento, valor) e
    // a linha de detalhes (emitente, CPF, banco, nº, conta), que abre ao clicar.
    const titulos = () => [...tabelaTitulos.querySelectorAll('div.titulo')];
    const campo = (tb, nome) => $(`[data-campo="${nome}"]`, tb);

    function adicionarTitulo(t = {}, depoisDe = null) {
        const i = seq++;
        const ultimo = titulos().pop();
        const tipo = t.tipo || (ultimo ? campo(ultimo, 'tipo').value : 'cheque');
        const conta = t.conta_destino_id ?? ($('#conta_padrao_id').value || (ultimo ? campo(ultimo, 'conta_destino_id').value : ''));
        const tb = document.createElement('div');
        tb.className = 'titulo sem-calculo';
        tb.innerHTML = `
            <div class="titulo-topo">
                <input type="checkbox" class="form-check-input titulo-sel" aria-label="Selecionar este título">
                <span class="titulo-num"></span>
                <button type="button" class="titulo-pagador" data-acao="abrir" title="Clique para editar pagador, CPF, banco, nº e conta"><span class="titulo-resumo"></span><i class="bi bi-pencil chevron"></i></button>
                <div class="titulo-acoes">
                    <button type="button" class="btn-icone" data-acao="duplicar" title="Repetir com vencimento +30 dias"><i class="bi bi-copy"></i></button>
                    <button type="button" class="btn-icone perigo" data-acao="remover" title="Remover"><i class="bi bi-trash3"></i></button>
                </div>
            </div>
            <div class="titulo-principal">
                <label class="mini-campo"><span>Tipo</span><select class="form-select" name="titulos[${i}][tipo]" data-campo="tipo">${Object.entries(tipos).map(([k, v]) => `<option value="${k}" ${k === tipo ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
                <label class="mini-campo"><span>Vencimento</span><input type="date" class="form-control" name="titulos[${i}][vencimento]" data-campo="vencimento" value="${escapar(t.vencimento)}"></label>
                <label class="mini-campo"><span>Valor</span><input type="text" class="form-control text-end fw-semibold" name="titulos[${i}][valor]" data-campo="valor" data-moeda inputmode="decimal" placeholder="R$ 0,00" value="${t.valor ? Moeda.formatar(t.valor) : ''}"></label>
                <label class="mini-campo"><span>Nº do documento</span><input type="text" class="form-control" name="titulos[${i}][numero_titulo]" data-campo="numero_titulo" maxlength="15" placeholder="nº do pedido" value="${escapar(t.numero_titulo)}"></label>
                <div class="titulo-calc">
                    <div class="titulo-calc-rotulo">Líquido</div>
                    <div class="fw-semibold" data-saida="liquido">—</div>
                    <div class="titulo-calc-sub"><span data-saida="dias">-</span> dias · juros <span data-saida="juros">-</span></div>
                </div>
            </div>
            <div class="titulo-detalhes d-none">
                    <div class="row g-2">
                        <div class="col-md-8"><label class="form-label small mb-1">Pagador do título (emitente)</label>
                            <input type="text" class="form-control" name="titulos[${i}][emitente_nome]" data-campo="emitente_nome" data-busca-pessoa="pagador" autocomplete="off-busca" placeholder="em branco = cheque do próprio cliente" value="${escapar(t.emitente_nome)}">
                            <div class="emitente-info"></div></div>
                        <div class="col-md-4"><label class="form-label small mb-1">CPF/CNPJ</label><input type="text" class="form-control" name="titulos[${i}][emitente_documento]" data-campo="emitente_documento" inputmode="numeric" autocomplete="off-busca" value="${escapar(t.emitente_documento)}"></div>
                        <div class="col-md-2"><label class="form-label small mb-1">Banco</label><input type="text" class="form-control" name="titulos[${i}][banco_titulo]" data-campo="banco_titulo" placeholder="ex.: 756" value="${escapar(t.banco_titulo)}"></div>
                        <div class="col-md-2"><label class="form-label small mb-1">Agência</label><input type="text" class="form-control" name="titulos[${i}][agencia_titulo]" data-campo="agencia_titulo" inputmode="numeric" maxlength="10" value="${escapar(t.agencia_titulo)}"></div>
                        <div class="col-md-8"><label class="form-label small mb-1">Cai na conta</label><select class="form-select" name="titulos[${i}][conta_destino_id]" data-campo="conta_destino_id">${opcoesConta(conta)}</select></div>
                        <div class="col-12"><input type="text" class="form-control" name="titulos[${i}][observacao]" data-campo="observacao" placeholder="Observação (opcional)" value="${escapar(t.observacao)}"></div>
                    </div>
            </div>`;
        if (depoisDe) depoisDe.after(tb); else tabelaTitulos.appendChild(tb);
        if (t.emitente_nome) consultarEmitente(tb);
        travarContaBoleto(tb);
        atualizarResumoTitulo(tb);
        recalcular();
        return tb;
    }

    function abrirDetalhes(tb, abrir) {
        const det = $('.titulo-detalhes', tb);
        const vaiAbrir = abrir ?? det.classList.contains('d-none');
        det.classList.toggle('d-none', !vaiAbrir);
        tb.classList.toggle('aberto', vaiAbrir);
        if (vaiAbrir && abrir === undefined) campo(tb, 'emitente_nome').focus();
    }

    function atualizarResumoTitulo(tb) {
        const emitente = campo(tb, 'emitente_nome').value.trim();
        const sel = campo(tb, 'conta_destino_id');
        const conta = sel.value ? sel.options[sel.selectedIndex].text : '';
        const badge = tb.dataset.badge || '';
        const html = `<span class="titulo-pagador-nome">${emitente ? escapar(emitente) : '<span class="text-muted">Pagador: próprio cliente</span>'}</span>`
            + (emitente && badge ? `<span class="titulo-pagador-badge">${badge}</span>` : '')
            + `<span class="titulo-pagador-conta"><i class="bi bi-bank"></i> ${conta ? escapar(conta) : 'sem conta definida'}</span>`;
        // Só redesenha se mudou: trocar o conteúdo no meio de um clique (o
        // "change" do valor dispara no mousedown) faz o Chrome perder o clique.
        const celula = $('.titulo-resumo', tb);
        if (celula.innerHTML !== html) celula.innerHTML = html;
    }

    tabelaTitulos.addEventListener('click', (ev) => {
        const tb = ev.target.closest('div.titulo');
        if (!tb) return;
        const botao = ev.target.closest('[data-acao]');
        if (botao) {
            if (botao.dataset.acao === 'abrir') abrirDetalhes(tb);
            else if (botao.dataset.acao === 'remover') { tb.remove(); if (!titulos().length) adicionarTitulo(); recalcular(); atualizarLote(); }
            else {
                const dados = {};
                tb.querySelectorAll('[data-campo]').forEach((c) => (dados[c.dataset.campo] = c.value));
                dados.valor = Moeda.ler(dados.valor);
                dados.vencimento = somarDias(dados.vencimento, 30);
                dados.numero_titulo = /^\d+$/.test(dados.numero_titulo) ? String(Number(dados.numero_titulo) + 1).padStart(dados.numero_titulo.length, '0') : '';
                adicionarTitulo(dados, tb);
            }
            return;
        }
        // Clique na linha principal (fora dos campos) abre/fecha os detalhes.
        if (ev.target.closest('.titulo-principal, .titulo-topo') && !ev.target.closest('input, select, label, .input-group')) abrirDetalhes(tb);
    });

    tabelaTitulos.addEventListener('input', recalcular);
    tabelaTitulos.addEventListener('change', (ev) => {
        const tb = ev.target.closest('div.titulo');
        if (tb && ev.target.matches('[data-campo="emitente_nome"], [data-campo="emitente_documento"]')) consultarEmitente(tb);
        if (tb && ev.target.matches('[data-campo="tipo"], [data-campo="conta_destino_id"]')) travarContaBoleto(tb);
        if (tb) atualizarResumoTitulo(tb);
        recalcular();
    });
    // Enter no valor: vai para o próximo título (ou cria um).
    tabelaTitulos.addEventListener('keydown', (ev) => {
        if (ev.key !== 'Enter') return;
        ev.preventDefault();
        if (ev.target.dataset.campo === 'valor') {
            ev.target.dispatchEvent(new Event('focusout', { bubbles: true }));
            const tb = ev.target.closest('div.titulo');
            const proximo = titulos()[titulos().indexOf(tb) + 1] || adicionarTitulo();
            campo(proximo, 'vencimento').focus();
        }
    });

    function consultarEmitente(tb) {
        const nome = campo(tb, 'emitente_nome').value.trim();
        const documento = campo(tb, 'emitente_documento').value.trim();
        const info = $('.emitente-info', tb);
        tb.dataset.badge = '';
        if (!nome && !documento) { info.innerHTML = ''; atualizarResumoTitulo(tb); return; }
        fetch('/pessoas/info.php?' + new URLSearchParams({ nome, documento, papel: 'pagador' }), ajax)
            .then((r) => r.json())
            .then((d) => {
                if (!d.encontrado) {
                    info.innerHTML = '<span class="badge text-bg-light">Pagador novo — será cadastrado ao gravar</span>';
                } else {
                    info.innerHTML = `<a href="/pessoas/form.php?id=${d.id}&tab=emitente" target="_blank" title="${escapar(d.resumo)}">${d.badge}</a> <span class="text-muted">${escapar(d.resumo)}</span>`;
                    tb.dataset.badge = d.badge;
                    if (!campo(tb, 'emitente_documento').value && d.documento) campo(tb, 'emitente_documento').value = d.documento;
                }
                atualizarResumoTitulo(tb);
            })
            .catch(() => {});
    }

    // ---------------- Cliente ----------------
    function consultarCliente() {
        const nome = campoCliente.value.trim();
        const caixa = $('#cliente-info');
        clienteAtual = null;
        if (!nome) { caixa.innerHTML = ''; listarAdiantamentos(null); return; }
        fetch('/pessoas/info.php?' + new URLSearchParams({ nome, papel: 'cliente' }), ajax)
            .then((r) => r.json())
            .then((d) => {
                if (!d.encontrado) {
                    caixa.innerHTML = '<span class="badge text-bg-light">Cliente novo — será cadastrado ao gravar</span>';
                    $('#taxa-origem').textContent = '';
                    listarAdiantamentos(null);
                    return;
                }
                clienteAtual = d;
                caixa.innerHTML = `<a href="/pessoas/form.php?id=${d.id}&tab=cliente" target="_blank">ver cadastro</a>`
                    + (d.limite_credito !== null ? ` · limite ${reais(d.limite_credito)}, em uso ${reais(d.credito_em_uso)}` : ` · crédito em uso ${reais(d.credito_em_uso)}`);
                if (d.taxa_padrao !== null && (!taxaDigitada || campoTaxa.value === '')) {
                    campoTaxa.value = Moeda.formatar(d.taxa_padrao, 2).replace(/,00$/, ',0');
                    $('#taxa-origem').textContent = 'Taxa do cadastro do cliente';
                    taxaDigitada = false;
                } else if (d.taxa_padrao === null) {
                    $('#taxa-origem').textContent = 'Cliente sem taxa no cadastro — esta será gravada como a dele';
                }
                listarAdiantamentos(d);
            })
            .catch(() => {});
    }
    campoCliente.addEventListener('change', consultarCliente);
    campoTaxa.addEventListener('input', () => { taxaDigitada = true; $('#taxa-origem').textContent = 'Taxa só desta operação'; recalcular(); });
    ['#data_base', '#dias_compensacao'].forEach((s) => $(s).addEventListener('input', recalcular));
    // "Pago em" acompanha a data base até ser mexido.
    let dataPagamentoMexida = $('#data_pagamento_cliente').value !== $('#data_base').value;
    $('#data_pagamento_cliente').addEventListener('input', () => { dataPagamentoMexida = true; });
    $('#data_base').addEventListener('input', () => { if (!dataPagamentoMexida && !$('#pagamento-agendado').checked) $('#data_pagamento_cliente').value = $('#data_base').value; });

    // ---------------- Valores já passados (adiantamentos) ----------------
    // Lista todos os em aberto do cliente; só os marcados vão no formulário
    // (os campos dos desmarcados ficam desabilitados e não são enviados).
    function listarAdiantamentos(cliente) {
        // Guarda o que já estava marcado, para não perder ao recarregar a lista.
        corpoAdiant.querySelectorAll('tr[data-id]').forEach((tr) => {
            if (!$('.marcar', tr).checked) return;
            marcarAoCarregar.set(tr.dataset.id, Moeda.ler($('[data-usado]', tr).value));
            if ($('[data-quitar]', tr).checked) quitarAoCarregar.add(tr.dataset.id);
        });
        const itens = cliente ? cliente.adiantamentos : [];
        if (!cliente) {
            corpoAdiant.innerHTML = `<tr><td colspan="9" class="text-center text-muted py-3">${campoCliente.value.trim() ? 'Cliente novo: nenhum repasse ainda.' : 'Escolha o cliente para ver os repasses dele em aberto.'}</td></tr>`;
        } else if (!itens.length) {
            corpoAdiant.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-3">Nenhum repasse em aberto para este cliente. Lance em Repasses ou no "+" abaixo.</td></tr>';
        } else {
            corpoAdiant.innerHTML = '';
            itens.forEach((a) => {
                const i = seq++;
                const marcado = marcarAoCarregar.has(String(a.id));
                const usado = marcado ? marcarAoCarregar.get(String(a.id)) : a.em_aberto;
                const tr = document.createElement('tr');
                tr.dataset.id = a.id;
                tr.dataset.data = a.data;
                tr.dataset.emAberto = a.em_aberto;
                if (a.credito) tr.dataset.credito = '1';
                tr.className = 'cursor-pointer';
                tr.innerHTML = `
                    <td><input type="checkbox" class="form-check-input marcar" ${marcado ? 'checked' : ''}><input type="hidden" name="adiantamentos[${i}][id]" value="${a.id}" data-envia></td>
                    <td class="text-num">${escapar(a.data_br)}</td>
                    <td>${a.credito ? '<span class="badge text-bg-success me-1" title="Crédito a favor do cliente: soma no que ele recebe, sem correção">Crédito</span>' : ''}${escapar(a.descricao) || '-'}</td>
                    <td>${escapar(a.conta) || '—'}</td>
                    <td class="text-end text-num">${reais(a.em_aberto)}</td>
                    <td><input type="text" class="form-control form-control-sm text-end" name="adiantamentos[${i}][valor_usado]" data-usado data-envia data-moeda inputmode="decimal" value="${Moeda.formatar(usado)}">
                        <label class="quitar-resto" hidden title="O que falta deste repasse fica como quitado (perdoado) ao gravar"><input type="checkbox" class="form-check-input" name="adiantamentos[${i}][quitar_resto]" value="1" data-quitar data-envia ${quitarAoCarregar.has(String(a.id)) ? 'checked' : ''}> quitar resto <span data-resto></span></label></td>
                    <td class="calc text-end" data-saida="dias">-</td>
                    <td class="calc text-end" data-saida="juros">-</td>
                    <td class="calc text-end fw-semibold" data-saida="corrigido">-</td>`;
                corpoAdiant.appendChild(tr);
            });
        }
        marcarAoCarregar = new Map();
        quitarAoCarregar = new Set();
        recalcular();
    }
    corpoAdiant.addEventListener('click', (ev) => {
        const tr = ev.target.closest('tr[data-id]');
        if (!tr || ev.target.closest('input, label')) return;
        const c = $('.marcar', tr);
        // Clique no valor (cinza enquanto desmarcado) marca a linha e já deixa digitar.
        const noValor = ev.target.closest('td') === $('[data-usado]', tr).closest('td');
        if (noValor && c.checked) return;
        c.checked = !c.checked;
        recalcular();
        if (noValor && c.checked) $('[data-usado]', tr).select();
    });
    corpoAdiant.addEventListener('input', recalcular);
    corpoAdiant.addEventListener('change', recalcular);
    corpoAdiant.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') ev.preventDefault(); });
    $('#btn-marcar-todos').addEventListener('click', () => {
        const caixas = [...corpoAdiant.querySelectorAll('.marcar')];
        const todas = caixas.length && caixas.every((c) => c.checked);
        caixas.forEach((c) => (c.checked = !todas));
        recalcular();
    });

    $('#na-salvar').addEventListener('click', () => {
        if (!campoCliente.value.trim()) { $('#na-erro').textContent = 'Informe o cliente primeiro.'; return; }
        const corpo = new URLSearchParams({
            cliente_nome: campoCliente.value.trim(),
            cliente_documento: $('[name="cliente_documento"]').value,
            data: $('#na-data').value,
            valor: $('#na-valor').value,
            conta_id: $('#na-conta').value,
            descricao: $('#na-descricao').value,
        });
        fetch('/adiantamentos/criar_rapido.php', { method: 'POST', headers: { ...ajax.headers, 'Content-Type': 'application/x-www-form-urlencoded' }, body: corpo.toString() })
            .then((r) => r.json())
            .then((d) => {
                if (!d.sucesso) { $('#na-erro').textContent = d.mensagem; return; }
                marcarAoCarregar.set(String(d.adiantamento.id), d.adiantamento.em_aberto);
                ['#na-valor', '#na-descricao'].forEach((s) => ($(s).value = ''));
                $('#na-erro').textContent = '';
                $('#novo-adiantamento').open = false;
                consultarCliente();
            })
            .catch(() => ($('#na-erro').textContent = 'Não foi possível lançar. Tente de novo.'));
    });

    // ---------------- Cálculo ----------------
    function recalcular() {
        if ($('#modal-parcelas').classList.contains('show')) setTimeout(mostrarPrevia);
        const base = $('#data_base').value;
        const taxa = taxaAtual();
        const comp = Math.max(0, parseInt($('#dias_compensacao').value, 10) || 0);
        let bruto = 0, totJuros = 0, liquido = 0;

        titulos().forEach((tb) => {
            const valor = Moeda.ler(campo(tb, 'valor').value);
            const venc = campo(tb, 'vencimento').value;
            const saida = (k) => $(`[data-saida="${k}"]`, tb);
            tb.classList.toggle('sem-calculo', !(valor && venc && base));
            if (!valor || !venc || !base) { ['dias', 'juros'].forEach((k) => (saida(k).textContent = '-')); saida('liquido').textContent = '—'; return; }
            const dias = Math.max(0, diasEntre(base, venc) + comp);
            const j = juros(valor, taxa, dias);
            saida('dias').textContent = dias;
            saida('juros').textContent = Moeda.formatar(j);
            saida('liquido').textContent = Moeda.formatar(valor - j);
            bruto += valor; totJuros += j; liquido += arred(valor - j);
        });

        let adiant = 0, adiantJuros = 0, corrigido = 0, livre = 0;
        corpoAdiant.querySelectorAll('tr[data-id]').forEach((tr) => {
            const marcado = $('.marcar', tr).checked;
            const credito = tr.dataset.credito === '1';
            // O que sobra em aberto (corrigido) pode abater a diferença ao cliente.
            const sobraRepasse = credito ? 0 : marcado ? ($('[data-quitar]', tr).checked ? 0 : Math.max(0, arred(Number(tr.dataset.emAberto) - Moeda.ler($('[data-usado]', tr).value)))) : Number(tr.dataset.emAberto);
            livre += arred(sobraRepasse + juros(sobraRepasse, taxa, Math.max(0, diasEntre(tr.dataset.data, base))));
            tr.querySelectorAll('[data-envia]').forEach((c) => (c.disabled = !marcado));
            tr.classList.toggle('table-success', marcado);
            const usado = Moeda.ler($('[data-usado]', tr).value);
            $('[data-usado]', tr).classList.toggle('is-invalid', marcado && usado > Number(tr.dataset.emAberto) + 0.004);
            // Usou menos que o aberto: pode dar o resto como quitado (ex.: faltaram R$ 5,00).
            const resto = arred(Number(tr.dataset.emAberto) - usado);
            $('.quitar-resto', tr).hidden = !(marcado && usado > 0 && resto > 0.004);
            $('[data-resto]', tr).textContent = reais(resto);
            if ($('.quitar-resto', tr).hidden) $('[data-quitar]', tr).disabled = true;
            if (!marcado) { ['dias', 'juros', 'corrigido'].forEach((k) => ($(`[data-saida="${k}"]`, tr).textContent = '-')); return; }
            // Crédito ao cliente: sem correção e com sinal trocado (soma no que ele recebe).
            const sinal = credito ? -1 : 1;
            const dias = credito ? 0 : Math.max(0, diasEntre(tr.dataset.data, base));
            const j = juros(usado, taxa, dias);
            $('[data-saida="dias"]', tr).textContent = credito ? '-' : dias;
            $('[data-saida="juros"]', tr).textContent = credito ? '-' : Moeda.formatar(j);
            $('[data-saida="corrigido"]', tr).textContent = Moeda.formatar(sinal * (usado + j));
            adiant += sinal * usado; adiantJuros += j; corrigido += arred(sinal * (usado + j));
        });

        repassesCorrigidos = corrigido;
        liquidoTitulos = liquido;
        const saldo = arred(liquido - corrigido);
        const set = (id, v) => ($('#' + id).textContent = reais(v));
        set('tot-bruto', bruto); set('tot-juros', totJuros); set('tot-liquido', liquido);
        set('tot-adiant', adiant); set('tot-adiant-juros', adiantJuros); set('tot-adiant-corrigido', corrigido);
        set('r-bruto', bruto); set('r-juros', totJuros); set('r-liquido', liquido);
        set('r-adiant', adiant); set('r-adiant-juros', adiantJuros); set('r-adiant-corrigido', corrigido);
        set('r-lucro', totJuros + adiantJuros);

        const elSaldo = $('#r-saldo');
        elSaldo.textContent = reais(Math.abs(saldo));
        elSaldo.className = 'saldo-final ' + (saldo < 0 ? 'valor-negativo' : '');
        if (saldo < 0) {
            $('#r-saldo-rotulo').textContent = 'Residual: cliente ainda deve';
            $('#r-saldo-ajuda').textContent = 'O líquido dos títulos não cobre os repasses.';
        } else if (adiant > 0) {
            $('#r-saldo-rotulo').textContent = saldo > 0 ? 'Diferença a pagar ao cliente' : 'Zerado';
            $('#r-saldo-ajuda').textContent = saldo > 0 ? 'Líquido dos títulos − repasses corrigidos.' : 'Os títulos cobrem exatamente os repasses.';
        } else {
            $('#r-saldo-rotulo').textContent = 'Pagar ao cliente';
            $('#r-saldo-ajuda').textContent = 'Desconto direto: o cliente recebe o líquido.';
        }
        $('#bloco-pagar').style.display = saldo > 0 ? '' : 'none';
        // Abater do que ele me deve: a diferença entra nos repasses em aberto (não marcados) ao gravar.
        $('#opcao-abater').style.display = livre > 0.004 ? '' : 'none';
        if (livre <= 0.004 && $('#pagamento-abater').checked) $('#pagamento-pago').checked = true;
        const abater = saldo > 0 && $('#pagamento-abater').checked;
        $('#bloco-pagar-campos').style.display = abater ? 'none' : '';
        $('#bloco-abater').style.display = abater ? '' : 'none';
        $('#bloco-abater').innerHTML = abater ? (livre >= saldo - 0.004
            ? `Os ${reais(saldo)} quitam parte do que ele deve (${reais(livre)} corrigido até a data base). Não sai dinheiro de conta.`
            : `Abate ${reais(livre)} (tudo o que ele deve) e ainda ficam <strong>${reais(arred(saldo - livre))}</strong> a pagar: lance na tela da operação depois de gravar.`) : '';
        const agendado = $('#pagamento-agendado').checked;
        $('#rotulo-data-pagamento').textContent = agendado ? 'Pagar em (data prevista)' : 'Pago em';
        $('#data_pagamento_cliente').required = saldo > 0 && agendado;
        $('#conta_pagamento_id').required = saldo > 0 && !agendado && !abater;
        $('#conta_pagamento_id').options[0].textContent = agendado ? 'Sai de qual conta? (opcional)' : 'Sai de qual conta?';
        // Pago a menor (ex.: 4.027,05 → 4.000,00): o que falta é arredondamento ou fica devendo.
        $('#bloco-valor-pago').style.display = agendado ? 'none' : '';
        // Outras contas pagam uma parte; a principal, sem valor, paga o restante.
        const extras = arred([...document.querySelectorAll('#pagamentos-extra [data-extra-valor]')].reduce((t, c) => t + Moeda.ler(c.value), 0));
        const temExtras = !!document.querySelector('#pagamentos-extra .pagamento-extra');
        // Agendado ou sem nada a pagar: as outras contas não valem (nem bloqueiam o envio).
        document.querySelectorAll('#pagamentos-extra select, #pagamentos-extra input').forEach((c) => (c.disabled = agendado || abater || saldo <= 0));
        $('#rotulo-valor-pago').innerHTML = temExtras ? 'Valor desta conta <span class="text-muted">(vazio = o que falta)</span>' : 'Valor pago <span class="text-muted">(se pagou diferente)</span>';
        $('#valor_pago_cliente').placeholder = reais(Math.max(0, arred(saldo - extras)));
        const pagoDigitado = Moeda.ler($('#valor_pago_cliente').value);
        const totalPago = arred((pagoDigitado > 0 ? pagoDigitado : Math.max(0, saldo - extras)) + extras);
        const resto = !agendado && !abater && pagoDigitado > 0 ? arred(saldo - pagoDigitado - extras) : 0;
        $('#bloco-resto').style.display = resto > 0 ? '' : 'none';
        $('#r-resto').textContent = reais(resto);
        $('#valor_pago_cliente').classList.toggle('is-invalid', !agendado && temExtras && pagoDigitado <= 0 && extras >= saldo - 0.004);
        // Pagou a mais: o que passou vira repasse ao cliente (sai da conta principal).
        const aMais = !agendado && !abater && saldo > 0 ? arred(totalPago - saldo) : 0;
        $('#bloco-a-mais').style.display = aMais > 0.004 ? '' : 'none';
        $('#r-a-mais').textContent = reais(aMais);
        $('#r-a-mais-2').textContent = reais(aMais);
        $('#btn-perdoar-repasse').style.display = [...corpoAdiant.querySelectorAll('tr[data-id]:not([data-credito]) .marcar')].some((c) => c.checked) ? '' : 'none';
        $('#vencimento_resto_cliente').required = resto > 0 && $('#resto-agendar').checked;
        $('#vencimento_resto_cliente').disabled = !(resto > 0 && $('#resto-agendar').checked);
        $('#bloco-residual').style.display = saldo < 0 ? '' : 'none';
        $('#residual_vencimento').disabled = !$('#residual-receber').checked;

        // Limite de crédito: em aberto hoje − o que esta operação quita + títulos novos + residual.
        const limite = $('#bloco-limite');
        if (clienteAtual && clienteAtual.limite_credito !== null) {
            const depois = arred(clienteAtual.credito_em_uso - adiant + bruto + Math.max(0, -saldo));
            const disponivel = arred(clienteAtual.limite_credito - depois);
            limite.className = 'mt-2 small p-2 rounded ' + (disponivel < 0 ? 'bg-danger-subtle' : 'bg-body-tertiary');
            limite.innerHTML = `Limite ${reais(clienteAtual.limite_credito)} · depois desta operação em uso <strong>${reais(depois)}</strong>`
                + (disponivel < 0 ? `<div class="valor-negativo fw-semibold">Passa do limite em ${reais(-disponivel)}</div>` : `<div>Disponível: ${reais(disponivel)}</div>`);
        } else {
            limite.className = 'mt-2 small';
            limite.innerHTML = '';
        }
    }
    document.querySelectorAll('[name="pagamento_cliente"], [name="resto_cliente"]').forEach((r) => r.addEventListener('change', recalcular));
    $('#valor_pago_cliente').addEventListener('input', recalcular);

    // Pagou a mais com repasse marcado: em vez de virar repasse novo, usa
    // menos do repasse (o que sobrou do líquido) e perdoa o resto dele.
    // Ex.: líquido 10.076,79, pagou 10.000,00 → os 76,79 quitam o repasse
    // de 100,71 (corrigido) e o que faltar fica como quitado.
    $('#btn-perdoar-repasse').addEventListener('click', () => {
        const base = $('#data_base').value, taxa = taxaAtual();
        const marcadas = [...corpoAdiant.querySelectorAll('tr[data-id]')].filter((tr) => $('.marcar', tr).checked && tr.dataset.credito !== '1');
        const extras = arred([...document.querySelectorAll('#pagamentos-extra [data-extra-valor]')].reduce((t, c) => t + Moeda.ler(c.value), 0));
        const digitado = Moeda.ler($('#valor_pago_cliente').value);
        let sobra = arred(digitado + extras - Math.max(0, liquidoTitulos - repassesCorrigidos)); // o que passou da diferença
        // Tira do último repasse marcado para o primeiro.
        for (const tr of marcadas.reverse()) {
            if (sobra <= 0.004) break;
            const campoUsado = $('[data-usado]', tr);
            const usado = Moeda.ler(campoUsado.value);
            const fator = 1 + taxa / 100 / 30 * Math.max(0, diasEntre(tr.dataset.data, base));
            const corrigido = arred(usado + juros(usado, taxa, Math.max(0, diasEntre(tr.dataset.data, base))));
            const alvo = Math.max(0, arred(corrigido - sobra));
            // Maior valor usado cujo corrigido não passa do alvo (acerta os centavos).
            let novo = Math.floor(alvo / fator * 100) / 100;
            const corr = (v) => arred(v + juros(v, taxa, Math.max(0, diasEntre(tr.dataset.data, base))));
            while (corr(arred(novo + 0.01)) <= alvo + 0.004) novo = arred(novo + 0.01);
            sobra = arred(sobra - (corrigido - corr(novo)));
            if (novo <= 0) { $('.marcar', tr).checked = false; continue; }
            campoUsado.value = Moeda.formatar(novo);
            $('[data-quitar]', tr).checked = true;
        }
        recalcular();
        // Centavos que não fecharam por arredondamento: a conta principal paga o exato.
        const saldoNovo = arred(liquidoTitulos - repassesCorrigidos);
        if (digitado > 0 && arred(digitado + extras - saldoNovo) > 0 && arred(digitado + extras - saldoNovo) < 0.05) {
            $('#valor_pago_cliente').value = Moeda.formatar(arred(saldoNovo - extras));
            recalcular();
        }
    });

    // Pagamento ao cliente dividido em mais de uma conta.
    let seqExtra = 0;
    function adicionarPagamentoExtra(x = {}) {
        const i = seqExtra++;
        const linha = document.createElement('div');
        linha.className = 'pagamento-extra';
        linha.innerHTML = `<select class="form-select form-select-sm" name="pagamentos_extra[${i}][conta_id]" required>${'<option value="">Outra conta...</option>' + contas.map((c) => `<option value="${c.id}" ${String(c.id) === String(x.conta_id ?? '') ? 'selected' : ''}>${escapar(c.nome)}</option>`).join('')}</select>
            <input type="text" class="form-control form-control-sm text-end" name="pagamentos_extra[${i}][valor]" data-extra-valor data-moeda inputmode="decimal" placeholder="R$ 0,00" required value="${x.valor ? Moeda.formatar(x.valor) : ''}">
            <button type="button" class="btn-icone perigo" title="Tirar"><i class="bi bi-x-lg"></i></button>`;
        $('button', linha).addEventListener('click', () => { linha.remove(); recalcular(); });
        $('input', linha).addEventListener('input', recalcular);
        $('#pagamentos-extra').appendChild(linha);
        recalcular();
        return linha;
    }
    $('#btn-pagamento-extra').addEventListener('click', () => $('select', adicionarPagamentoExtra()).focus());
    (estado.pagamentos_extra || []).forEach(adicionarPagamentoExtra);

    document.querySelectorAll('[name="residual_modo"]').forEach((r) => r.addEventListener('change', recalcular));
    $('#btn-add-titulo').addEventListener('click', () => campo(adicionarTitulo(), 'vencimento').focus());

    // Conta padrão trocada: vale também para os títulos já lançados sem conta.
    $('#conta_padrao_id').addEventListener('change', () => {
        if (!$('#conta_padrao_id').value) return;
        titulos().forEach((tb) => {
            if (!campo(tb, 'conta_destino_id').value) { campo(tb, 'conta_destino_id').value = $('#conta_padrao_id').value; atualizarResumoTitulo(tb); }
        });
    });

    // ---------------- Vários títulos de uma vez ----------------
    // Marque os cartões e troque pagador, conta ou tipo de todos juntos.
    const lote = $('#lote-titulos');
    const selecionados = () => titulos().filter((tb) => $('.titulo-sel', tb).checked);
    function atualizarLote() {
        const n = selecionados().length;
        lote.hidden = n === 0;
        $('#lote-qtd').textContent = n;
        titulos().forEach((tb) => tb.classList.toggle('selecionado', $('.titulo-sel', tb).checked));
        const todos = $('#selecionar-titulos');
        todos.checked = n > 0 && n === titulos().length;
        todos.indeterminate = n > 0 && n < titulos().length;
    }
    tabelaTitulos.addEventListener('change', (ev) => { if (ev.target.classList.contains('titulo-sel')) atualizarLote(); });
    $('#selecionar-titulos').addEventListener('change', (ev) => { titulos().forEach((tb) => ($('.titulo-sel', tb).checked = ev.target.checked)); atualizarLote(); });
    function aplicarLote(fn) {
        selecionados().forEach((tb) => { fn(tb); travarContaBoleto(tb); atualizarResumoTitulo(tb); });
        recalcular();
    }
    $('#lote-aplicar-pagador').addEventListener('click', () => {
        const nome = $('#lote-pagador').value.trim();
        const doc = $('#lote-documento').value.trim();
        aplicarLote((tb) => { campo(tb, 'emitente_nome').value = nome; campo(tb, 'emitente_documento').value = doc; consultarEmitente(tb); });
        $('#lote-pagador').value = ''; $('#lote-documento').value = '';
    });
    $('#lote-conta').addEventListener('change', (ev) => { if (ev.target.value !== '') aplicarLote((tb) => (campo(tb, 'conta_destino_id').value = ev.target.value === 'nenhuma' ? '' : ev.target.value)); ev.target.value = ''; });
    $('#lote-tipo').addEventListener('change', (ev) => { if (ev.target.value) aplicarLote((tb) => (campo(tb, 'tipo').value = ev.target.value)); ev.target.value = ''; });
    $('#lote-remover').addEventListener('click', () => {
        const n = selecionados().length;
        if (!confirm('Remover ' + n + ' título(s)?')) return;
        selecionados().forEach((tb) => tb.remove());
        if (!titulos().length) adicionarTitulo();
        recalcular(); atualizarLote();
    });
    $('#lote-limpar').addEventListener('click', () => { titulos().forEach((tb) => ($('.titulo-sel', tb).checked = false)); atualizarLote(); });

    // ---------------- Lançar parcelas ----------------
    // Condição "3x" (mensal a partir do 1º vencimento) ou "30 60 90" (dias
    // contados da data base). Dois modos:
    //   total   — divide o valor entre as parcelas; os centavos que sobram
    //             vão na 1ª (3.000,00 em 3x = 1.000,00 cada; 100,00 = 33,34 + 33,33 + 33,33);
    //   líquido — valor de face igual, de modo que a soma dos líquidos dê o
    //             desejado: valor = líquido ÷ Σ(1 − taxa/30 × dias), arredondado para cima.
    const painelParc = $('#painel-parcelas');
    const modalParc = new bootstrap.Modal($('#modal-parcelas'));
    const campoAlvo = $('#parc-alvo');
    let alvoDigitado = false;
    const modoParc = () => $('input[name="parc-modo"]:checked').value;
    // Líquido sugerido: o que falta dos repasses marcados, descontado o que os títulos já lançados cobrem.
    const liquidoSugerido = () => arred(Math.max(0, repassesCorrigidos - ($('#parc-substituir').checked ? 0 : liquidoTitulos)));
    function sugerirLiquido() {
        if (!alvoDigitado && modoParc() === 'liquido') campoAlvo.value = liquidoSugerido() > 0 ? Moeda.formatar(liquidoSugerido()) : '';
    }

    function somarMesesIso(data, meses) {
        const [a, m, d] = data.split('-').map(Number);
        const ultimo = new Date(Date.UTC(a, m - 1 + meses + 1, 0)).getUTCDate();
        return new Date(Date.UTC(a, m - 1 + meses, Math.min(d, ultimo))).toISOString().slice(0, 10);
    }

    /**
     * "3x" → {n: 3}; "30 60 90", "30/60/90", "30,60,90" → {prazos: [30, 60, 90]}.
     * Número sozinho sem x: até 24 é quantidade de parcelas, acima são dias ("45").
     */
    function lerCondicao(texto) {
        const t = texto.trim().toLowerCase();
        const m = t.match(/^(\d{1,3})\s*(x?)$/);
        if (m && (m[2] === 'x' || Number(m[1]) <= 24)) return { n: Number(m[1]) };
        const prazos = t.split(/[\s\/,;+\-]+/).filter(Boolean).map(Number);
        if (prazos.length && prazos.every((d) => Number.isInteger(d) && d >= 0 && d <= 3650)) return { prazos };
        return null;
    }

    function calcularParcelas() {
        const alvo = Moeda.ler(campoAlvo.value);
        const cond = lerCondicao($('#parc-condicao').value);
        const base = $('#data_base').value;
        if (!cond) return { erro: 'Condição: use 3x ou os prazos em dias, como 30 60 90.' };
        const n = cond.n ?? cond.prazos.length;
        if (n < 1 || n > 360) return { erro: 'Parcelas: de 1 a 360.' };
        const primeiro = $('#parc-venc').value;
        if (!alvo || !base || (cond.n && !primeiro)) return { erro: 'Informe o valor' + (cond.n ? ' e o 1º vencimento.' : '.') };
        const vencs = cond.n ? [...Array(n)].map((_, i) => somarMesesIso(primeiro, i)) : cond.prazos.map((d) => somarDias(base, d));

        if (modoParc() === 'total') {
            const cada = Math.floor(alvo / n * 100 + 1e-6) / 100;
            const valores = vencs.map((_, i) => (i === 0 ? arred(alvo - cada * (n - 1)) : cada));
            return { n, valores, vencs, bruto: alvo };
        }

        const taxa = taxaAtual();
        const comp = Math.max(0, parseInt($('#dias_compensacao').value, 10) || 0);
        const passo = Number($('#parc-arred').value);
        const dias = vencs.map((v) => Math.max(0, diasEntre(base, v) + comp));
        const somaFatores = dias.reduce((s, d) => s + (1 - taxa / 100 / 30 * d), 0);
        if (somaFatores <= 0) return { erro: 'Com essa taxa e esses prazos os juros passam do valor do título.' };

        let valor = Math.ceil(arred(alvo / somaFatores) / passo - 1e-9) * passo;
        const liquidoDe = (v) => dias.reduce((s, d) => s + arred(v - juros(v, taxa, d)), 0);
        for (let i = 0; i < 1000 && liquidoDe(valor) < alvo - 0.004; i++) valor = arred(valor + passo); // centavos dos juros
        valor = arred(valor);
        const liquido = arred(liquidoDe(valor));
        return { n, valores: vencs.map(() => valor), vencs, alvo, bruto: arred(valor * n), liquido, sobra: arred(liquido - alvo) };
    }

    const dataBr = (iso) => iso.split('-').reverse().join('/');

    function mostrarPrevia() {
        const total = modoParc() === 'total';
        const cond = lerCondicao($('#parc-condicao').value);
        $('#bloco-parc-venc').style.display = cond && cond.prazos ? 'none' : '';
        $('#bloco-parc-arred').style.display = total ? 'none' : '';
        $('#parc-alvo-rotulo').textContent = total ? 'Valor total (R$)' : 'Líquido desejado (R$)';
        $('#parc-explica').textContent = total
            ? 'O valor é dividido igualmente entre as parcelas (centavos que sobram ficam na 1ª). Os juros de cada prazo saem da tabela, como sempre.'
            : 'Quanto o cliente precisa cobrir (líquido): o sistema acha o valor de cada título, já descontados os juros de cada prazo pela taxa da operação.';
        $('#parc-alvo-ajuda').textContent = total ? '' : (repassesCorrigidos > 0 ? 'Repasses marcados, corrigidos: ' + reais(repassesCorrigidos) + (liquidoTitulos > 0 && !$('#parc-substituir').checked ? ' · já cobertos pelos títulos lançados: ' + reais(liquidoTitulos) + ' · falta ' + reais(liquidoSugerido()) : '') : 'Nenhum repasse marcado: digite o valor.');
        sugerirLiquido();
        const lancados = titulos().filter((tb) => Moeda.ler(campo(tb, 'valor').value) > 0).length;
        $('#bloco-parc-substituir').classList.toggle('d-none', !lancados);
        $('#parc-substitui').innerHTML = `As parcelas são <strong>acrescentadas</strong> aos ${lancados} título(s) já lançados. Marque para <strong>apagar</strong> os já lançados e ficar só com estas.`;
        const r = calcularParcelas();
        $('#parc-vencs').textContent = r.erro ? '' : 'Vencimentos: ' + r.vencs.map(dataBr).join(', ');
        const iguais = !r.erro && r.valores.every((v) => Math.abs(v - r.valores[0]) < 0.005);
        $('#parc-previa').innerHTML = r.erro ? `<span class="text-danger">${escapar(r.erro)}</span>`
            : `<strong>${iguais ? r.n + ' × ' + reais(r.valores[0]) : r.valores.map(reais).join(' + ')}</strong> = ${total ? 'total' : 'bruto'} ${reais(r.bruto)}`
              + (total ? '' : ` · líquido <strong>${reais(r.liquido)}</strong>` + (r.sobra > 0.004 ? ` <span class="text-muted">(${reais(r.sobra)} acima do desejado, pelo arredondamento)</span>` : ''));
        return r;
    }

    // Pagador das parcelas: cada lote pode ser de um pagador diferente (3
    // boletos de um, 10 de outro) — as parcelas entram somadas na tabela.
    const parcPagador = $('#parc-pagador');
    const parcDocumento = $('#parc-documento');
    parcPagador.addEventListener('change', () => {
        parcDocumento.value = '';
        const nome = parcPagador.value.trim();
        if (!nome) return;
        fetch('/pessoas/info.php?' + new URLSearchParams({ nome, papel: 'pagador' }), ajax)
            .then((r) => r.json()).then((d) => { if (d.encontrado && d.documento && !parcDocumento.value) parcDocumento.value = d.documento; }).catch(() => {});
    });

    $('#btn-parcelas').addEventListener('click', () => {
        parcPagador.value = '';
        parcDocumento.value = '';
        $('#parc-substituir').checked = false;
        alvoDigitado = false;
        campoAlvo.value = '';
        if (!$('#parc-venc').value && $('#data_base').value) $('#parc-venc').value = somarMesesIso($('#data_base').value, 1);
        mostrarPrevia();
        modalParc.show();
    });
    painelParc.querySelectorAll('input[name="parc-modo"]').forEach((r) => r.addEventListener('change', () => {
        if (!alvoDigitado) campoAlvo.value = '';
        sugerirLiquido();
    }));
    $('#modal-parcelas').addEventListener('shown.bs.modal', () => campoAlvo.focus());
    campoAlvo.addEventListener('input', () => (alvoDigitado = true));
    painelParc.addEventListener('input', mostrarPrevia);
    painelParc.addEventListener('change', mostrarPrevia);
    painelParc.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); campoAlvo.dispatchEvent(new Event('focusout', { bubbles: true })); $('#parc-gerar').click(); } });

    $('#parc-gerar').addEventListener('click', () => {
        const r = mostrarPrevia();
        if (r.erro) { (Moeda.ler(campoAlvo.value) ? $('#parc-condicao') : campoAlvo).focus(); return; }
        // Acrescenta as parcelas; títulos vazios (sem valor) saem, e os já
        // lançados só saem se marcou para substituir. Banco do pagador vem de
        // outro título dele já na tabela.
        const pagador = parcPagador.value.trim();
        const doMesmo = titulos().find((tb) => Moeda.ler(campo(tb, 'valor').value) > 0 && campo(tb, 'emitente_nome').value.trim().toLowerCase() === pagador.toLowerCase());
        const copiar = { emitente_nome: pagador, emitente_documento: parcDocumento.value.trim() || (doMesmo ? campo(doMesmo, 'emitente_documento').value : ''),
            banco_titulo: doMesmo ? campo(doMesmo, 'banco_titulo').value : '', agencia_titulo: doMesmo ? campo(doMesmo, 'agencia_titulo').value : '' };
        if (doMesmo) copiar.conta_destino_id = campo(doMesmo, 'conta_destino_id').value;
        const substituir = $('#parc-substituir').checked;
        titulos().forEach((tb) => { if (substituir || !(Moeda.ler(campo(tb, 'valor').value) > 0)) tb.remove(); });
        // Nº do documento (o banco exige; em geral o nº do pedido): com mais de uma parcela, 1234-1, 1234-2...
        const numero = $('#parc-numero').value.trim();
        r.vencs.forEach((venc, i) => adicionarTitulo({ ...copiar, tipo: $('#parc-tipo').value, vencimento: venc, valor: r.valores[i],
            numero_titulo: numero ? (r.vencs.length > 1 ? numero + '-' + (i + 1) : numero) : '' }));
        modalParc.hide();
        recalcular();
        $('#tabela-titulos').scrollIntoView({ behavior: 'smooth', block: 'center' });
    });

    // Enter nos campos de cima também não grava sem querer.
    $('#form-operacao').addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' && ev.target.tagName === 'INPUT' && ev.target.type !== 'submit') ev.preventDefault();
    });

    // Estado inicial (tela nova ou voltando com erro).
    (estado.titulos.length ? estado.titulos : [{}]).forEach((t) => adicionarTitulo(t));
    if (campoCliente.value.trim()) consultarCliente(); else listarAdiantamentos(null);
    recalcular();
})();

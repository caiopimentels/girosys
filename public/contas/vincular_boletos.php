<?php
// Boletos emitidos fora do sistema (app/internet banking do Inter): busca no
// banco os do período que ainda não estão em nenhum título, sugere o título
// em aberto que bate (valor, vencimento, pagador ou nosso número) e liga os
// marcados — a partir daí baixam sozinhos como os emitidos pelo sistema.
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

$pdo = getDB();
$contas = array_values(array_filter(contasInter($pdo), fn ($c) => !pendenciasInter($c)));
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? ($contas[0]['id'] ?? 0));
$conta = contaBancaria($pdo, $id);
if (!$conta || !contaTemInter($conta) || pendenciasInter($conta)) {
    flash('danger', 'Configure a API do banco de uma conta do Inter primeiro.');
    redirect('/configuracoes/contas.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    @set_time_limit(300); // muitos boletos de uma vez
    $ligados = [];
    $erros = [];
    // Vem num campo só (JSON com os marcados): com centenas de boletos, um campo
    // por linha passava do max_input_vars do PHP e o excedente sumia sem aviso.
    foreach ((array) json_decode((string) ($_POST['vinculos'] ?? '[]'), true) as $v) {
        $tituloId = (int) ($v['titulo'] ?? 0);
        $codigo = (string) ($v['codigo'] ?? '');
        $cobranca = $v['cobranca'] ?? null;
        if (!$tituloId || $codigo === '') {
            continue;
        }
        $stmt = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id WHERE r.id = ?');
        $stmt->execute([$tituloId]);
        $titulo = $stmt->fetch();
        if (!$titulo || !is_array($cobranca) || ($cobranca['codigo'] ?? '') !== $codigo) {
            continue;
        }
        try {
            interContextoTitulo($tituloId, true);
            $situacao = ligarCobrancaAoTitulo($pdo, $titulo, $conta, $cobranca, false);
            $ligados[] = '#' . $tituloId . ' ' . ($titulo['emitente_nome'] ?? '') . ' ' . formatMoney($titulo['valor']) . ' (' . rotuloSituacaoBoleto($situacao) . ')';
        } catch (InvalidArgumentException | RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $erros[] = '#' . $tituloId . ': ' . $e->getMessage();
        }
    }
    if ($ligados) {
        registrarAtividade('boletos', 'vinculo_boleto', count($ligados) . ' boleto(s) do ' . $conta['nome'] . ' emitidos fora ligados: ' . implode('; ', $ligados));
        flash('success', count($ligados) . ' boleto(s) ligado(s) aos títulos. Agora baixam sozinhos quando forem pagos.');
    }
    if ($erros) {
        flash('danger', 'Não ligados: ' . implode(' · ', $erros));
    }
    if (!$ligados && !$erros) {
        flash('warning', 'Nenhum boleto marcado com título escolhido.');
    }
    redirect('/contas/vincular_boletos.php?' . http_build_query(['id' => $id, 'de' => $_POST['de'] ?? '', 'ate' => $_POST['ate'] ?? '', 'buscar' => 1]));
}

[$de, $ate] = periodoFiltro(date('Y-m-d'), date('Y-m-d', strtotime('+12 months')));
$de = $de ?: date('Y-m-d');
$ate = $ate ?: date('Y-m-d', strtotime($de . ' +12 months'));
$cobrancas = null;
$titulos = [];
$erroBusca = null;
$ligadosAuto = [];
if (isset($_GET['buscar'])) {
    try {
        [$cobrancas, $titulos] = sugerirVinculosInter($pdo, $conta, $de, $ate);
        // Nosso número já anotado no título: liga direto, nem aparece para conferir.
        [$ligadosAuto, $cobrancas] = ligarPeloNossoNumeroInter($pdo, $conta, $cobrancas);
    } catch (Throwable $e) {
        $erroBusca = $e->getMessage();
    }
}

$pageTitle = $conta['nome'];
$pageBreadcrumb = 'Administração · Contas bancárias · Vincular boletos emitidos fora';
$activeMenu = 'configuracoes';
$pageAction = '<a href="/contas/conferir_boletos.php?id=' . $id . '" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Conferir boletos</a>';
require __DIR__ . '/../../includes/layout_header.php';
$abaAtiva = 'contas';
require __DIR__ . '/../../includes/abas_configuracoes.php';
$contaAbaId = $id;
$contaAba = 'conferir';
require __DIR__ . '/../../includes/abas_conta_bancaria.php';
?>

<p class="text-muted small" style="max-width: 900px;">
    Boletos que você emitiu direto no Inter (app ou internet banking) e que ainda não estão ligados a nenhum título. Os que têm o <strong>nosso número já anotado no título</strong>
    (ex.: pela planilha) são ligados sozinhos e nem aparecem. Para os outros, o sistema sugere o título em aberto mais parecido (valor, vencimento e pagador). Confira e clique em <strong>Ligar marcados</strong>.
</p>

<div class="filtros">
    <form method="get">
        <input type="hidden" name="buscar" value="1">
        <select name="id" class="form-select form-select-sm" style="width: 200px;">
            <?php foreach ($contas as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $id ? 'selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?>
        </select>
        <?php $dataInicio = $de; $dataFim = $ate; $periodoRotulo = 'Vencimento'; require __DIR__ . '/../../includes/filtro_periodo.php'; ?>
        <button class="btn btn-sm btn-brand" type="submit"><i class="bi bi-search"></i> Buscar no Inter</button>
    </form>
</div>

<?php if ($ligadosAuto): ?>
    <div class="alert alert-success d-flex align-items-center gap-2"><i class="bi bi-link-45deg fs-5"></i>
        <div><strong><?= count($ligadosAuto) ?> boleto(s) ligado(s) sozinho(s)</strong> pelo nosso número que já estava no título. Não precisam de conferência.</div></div>
<?php endif; ?>
<?php if ($erroBusca): ?>
    <div class="alert alert-danger">Não foi possível buscar no Inter: <?= e($erroBusca) ?></div>
<?php elseif ($cobrancas === null): ?>
    <div class="alert alert-light border small">Escolha a conta e o período de vencimento e clique em <strong>Buscar no Inter</strong>.</div>
<?php elseif (!$cobrancas): ?>
    <div class="alert alert-light border small">Nenhum boleto para conferir nesse período: todos já estão ligados a títulos.</div>
<?php else:
    $comSugestao = count(array_filter(array_column($cobrancas, 'sugestao')));
    // Títulos em aberto para a busca (nome, CPF/CNPJ, valor, vencimento, nº).
    $titulosBusca = array_map(fn ($t) => ['id' => (int) $t['id'], 'nome' => $t['pagador_nome'] ?? 'sem pagador', 'doc' => (string) $t['pagador_documento'],
        'valor' => (float) $t['valor'], 'venc' => formatDate($t['data_vencimento']), 'numero' => (string) ($t['boleto_nosso_numero'] ?: $t['numero_titulo'])], $titulos);
?>
<form method="post" id="form-vinculos">
    <input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="de" value="<?= e($de) ?>"><input type="hidden" name="ate" value="<?= e($ate) ?>">
    <input type="hidden" name="vinculos" id="campo-vinculos">
    <div class="painel-lista">
        <div class="painel-lista-barra">
            <div>
                <div class="fw-semibold"><?= count($cobrancas) ?> boleto(s) do Inter para conferir</div>
                <div class="small text-muted"><?= $comSugestao ?> com título sugerido · <?= count($cobrancas) - $comSugestao ?> sem</div>
            </div>
            <div class="d-flex align-items-center gap-2 ms-auto flex-wrap">
                <nav class="segmentos" id="filtro-sugestao">
                    <button type="button" class="ativo" data-ver="todos">Todos</button>
                    <button type="button" data-ver="com">Com sugestão</button>
                    <button type="button" data-ver="sem">Sem sugestão</button>
                </nav>
                <label class="busca-compacta mb-0"><i class="bi bi-search"></i><input type="search" id="busca-vinculo" placeholder="Procurar pagador ou nº"></label>
            </div>
        </div>
        <div class="vinculos">
        <?php foreach ($cobrancas as $c): $sug = $c['sugestao']; $codigo = $c['codigo']; ?>
            <div class="vinculo <?= $sug ? 'com-sugestao' : '' ?>" data-sugestao="<?= $sug ? 'com' : 'sem' ?>" data-busca="<?= e(mb_strtolower($c['pagador_nome'] . ' ' . $c['nosso_numero'] . ' ' . $c['pagador_documento'])) ?>">
                <input type="checkbox" class="form-check-input marcar-vinculo" value="1" <?= $sug ? 'checked' : '' ?> title="Ligar este"
                    data-codigo="<?= e($codigo) ?>" data-cobranca="<?= e(json_encode(array_diff_key($c, ['sugestao' => 1, 'candidatos' => 1, 'pelo_numero' => 1]), JSON_UNESCAPED_UNICODE)) ?>">
                <div class="vinculo-boleto">
                    <div class="small text-muted"><i class="bi bi-upc"></i> Boleto no Inter · nº <?= e($c['nosso_numero'] ?: '-') ?></div>
                    <div class="fw-semibold text-truncate" title="<?= e($c['pagador_nome']) ?>"><?= e($c['pagador_nome'] ?: '-') ?></div>
                    <div class="small text-muted"><?= $c['pagador_documento'] ? e(documentoFormatado($c['pagador_documento'])) . ' · ' : '' ?>vence <strong class="text-body"><?= formatDate($c['vencimento']) ?></strong> · <strong class="text-body"><?= formatMoney($c['valor']) ?></strong></div>
                </div>
                <i class="bi bi-arrow-right vinculo-seta"></i>
                <div class="vinculo-titulo" data-escolhido="<?= $sug ? (int) $sug['id'] : '' ?>"
                     data-parecidos="<?= e(json_encode(array_map(fn ($x) => (int) $x['titulo']['id'], array_slice($c['candidatos'], 0, 3)))) ?>">
                    <div class="small text-muted mb-1">Título do sistema
                        <?php if ($sug): $cand = current(array_filter($c['candidatos'], fn ($x) => (int) $x['titulo']['id'] === (int) $sug['id'])); ?>
                            <?php foreach ($cand['motivos'] ?? [] as $mot): ?><span class="chip-motivo"><i class="bi bi-check2"></i> <?= e($mot) ?></span><?php endforeach; ?>
                            <?php if (abs((float) $sug['valor'] - $c['valor']) >= 0.005): ?><span class="chip-motivo alerta">título <?= formatMoney($sug['valor']) ?></span><?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php // Montado pelo script do fim da página: o escolhido em cartão, ou a busca. ?>
                    <div class="escolha"></div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="painel-lista-rodape">
            <label class="form-check mb-0"><input type="checkbox" class="form-check-input" id="marcar-sugeridos" checked> Marcar todos os sugeridos</label>
            <span class="ms-auto" id="contagem-marcados"></span>
            <button class="btn btn-brand"><i class="bi bi-link-45deg"></i> Ligar marcados</button>
        </div>
    </div>
</form>
<script>
(function () {
    const form = document.getElementById('form-vinculos');
    const linhas = [...form.querySelectorAll('.vinculo')];
    const TITULOS = <?= json_encode($titulosBusca, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const porId = new Map(TITULOS.map((t) => [String(t.id), t]));
    const reais = (v) => v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const normal = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    // Texto onde a busca procura: nome, CPF/CNPJ (só números), valor (1234,56 e 1.234,56), vencimento, nº e #id.
    TITULOS.forEach((t) => {
        t.busca = normal([t.nome, t.doc, t.valor.toFixed(2).replace('.', ','), reais(t.valor), t.venc, t.numero, '#' + t.id].join(' '));
    });
    const cartao = (t) => `<span class="fw-semibold">${esc(t.nome)}</span> <span class="text-muted">· ${reais(t.valor)} · vence ${esc(t.venc)} · #${t.id}</span>`;

    function desenhar(caixa) {
        const alvo = caixa.querySelector('.escolha');
        const t = porId.get(caixa.dataset.escolhido || '');
        const marcar = caixa.closest('.vinculo').querySelector('.marcar-vinculo');
        if (t) {
            alvo.innerHTML = `<div class="titulo-escolhido"><i class="bi bi-link-45deg"></i><div class="flex-grow-1 min-w-0 text-truncate">${cartao(t)}</div>
                <button type="button" class="btn btn-sm btn-link p-0" data-trocar>trocar</button></div>`;
            alvo.querySelector('[data-trocar]').addEventListener('click', () => { caixa.dataset.escolhido = ''; marcar.checked = false; desenhar(caixa); caixa.querySelector('input').focus(); contar(); });
            return;
        }
        const parecidos = JSON.parse(caixa.dataset.parecidos || '[]').map((id) => porId.get(String(id))).filter(Boolean);
        alvo.innerHTML = `<div class="procura-titulo"><i class="bi bi-search"></i><input type="search" placeholder="Procurar título: nome, CPF/CNPJ, valor ou nº" autocomplete="off"><div class="procura-resultados" hidden></div></div>`
            + (parecidos.length ? `<div class="parecidos"><span class="small text-muted">Parecidos:</span> ${parecidos.map((p) => `<button type="button" class="chip-parecido" data-id="${p.id}">${esc(p.nome.split(' ').slice(0, 2).join(' '))} · ${reais(p.valor)} · ${esc(p.venc)}</button>`).join('')}</div>` : '');
        const campo = alvo.querySelector('input');
        const res = alvo.querySelector('.procura-resultados');
        const escolher = (id) => { caixa.dataset.escolhido = String(id); marcar.checked = true; desenhar(caixa); contar(); };
        alvo.querySelectorAll('.chip-parecido').forEach((b) => b.addEventListener('click', () => escolher(b.dataset.id)));
        campo.addEventListener('input', () => {
            const termos = normal(campo.value).split(/\s+/).filter(Boolean);
            if (!termos.length) { res.hidden = true; return; }
            const achados = TITULOS.filter((t) => termos.every((p) => t.busca.includes(p))).slice(0, 8);
            res.innerHTML = achados.length ? achados.map((t) => `<button type="button" data-id="${t.id}">${cartao(t)}</button>`).join('') : '<div class="text-muted small p-2">Nenhum título em aberto com isso.</div>';
            res.hidden = false;
            res.querySelectorAll('button').forEach((b) => b.addEventListener('mousedown', (ev) => { ev.preventDefault(); escolher(b.dataset.id); }));
        });
        campo.addEventListener('keydown', (ev) => {
            if (ev.key === 'Enter') { ev.preventDefault(); const primeiro = res.querySelector('button'); if (primeiro && !res.hidden) escolher(primeiro.dataset.id); }
            if (ev.key === 'Escape') res.hidden = true;
        });
        campo.addEventListener('blur', () => setTimeout(() => (res.hidden = true), 150));
    }

    let ver = 'todos';
    function filtrar() {
        const termo = document.getElementById('busca-vinculo').value.trim().toLowerCase();
        linhas.forEach((l) => { l.hidden = (ver !== 'todos' && l.dataset.sugestao !== ver) || (termo !== '' && !l.dataset.busca.includes(termo)); });
    }
    function contar() {
        const n = linhas.filter((l) => l.querySelector('.marcar-vinculo').checked && l.querySelector('.vinculo-titulo').dataset.escolhido).length;
        document.getElementById('contagem-marcados').textContent = n + ' para ligar';
    }
    linhas.forEach((l) => desenhar(l.querySelector('.vinculo-titulo')));
    document.querySelectorAll('#filtro-sugestao button').forEach((b) => b.addEventListener('click', () => {
        document.querySelectorAll('#filtro-sugestao button').forEach((x) => x.classList.toggle('ativo', x === b));
        ver = b.dataset.ver; filtrar();
    }));
    document.getElementById('busca-vinculo').addEventListener('input', filtrar);
    document.getElementById('marcar-sugeridos').addEventListener('change', function () {
        linhas.forEach((l) => { if (l.querySelector('.vinculo-titulo').dataset.escolhido) l.querySelector('.marcar-vinculo').checked = this.checked; });
        contar();
    });
    form.addEventListener('change', contar);
    contar();
    // Envia só os marcados com título escolhido, num campo só.
    form.addEventListener('submit', (ev) => {
        const vinculos = linhas.map((l) => ({ c: l.querySelector('.marcar-vinculo'), titulo: l.querySelector('.vinculo-titulo').dataset.escolhido }))
            .filter((x) => x.c.checked && x.titulo)
            .map((x) => ({ codigo: x.c.dataset.codigo, titulo: x.titulo, cobranca: JSON.parse(x.c.dataset.cobranca) }));
        if (!vinculos.length) { ev.preventDefault(); alert('Escolha o título de pelo menos um boleto.'); return; }
        const repetido = vinculos.map((v) => v.titulo).find((id, i, todos) => todos.indexOf(id) !== i);
        if (repetido) { ev.preventDefault(); alert('O título #' + repetido + ' foi escolhido para mais de um boleto. Cada título recebe um boleto só.'); return; }
        document.getElementById('campo-vinculos').value = JSON.stringify(vinculos);
        const botao = form.querySelector('button.btn-brand');
        botao.disabled = true;
        botao.innerHTML = 'Ligando ' + vinculos.length + '...';
    });
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

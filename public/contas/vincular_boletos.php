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
    // Todos os títulos em aberto por nome, para quando o certo não estiver entre os prováveis.
    $porNome = $titulos;
    usort($porNome, fn ($a, $b) => [mb_strtolower($a['pagador_nome'] ?? 'zzz'), $a['data_vencimento']] <=> [mb_strtolower($b['pagador_nome'] ?? 'zzz'), $b['data_vencimento']]);
    $rotuloTitulo = fn (array $t) => ($t['pagador_nome'] ?? 'sem pagador') . ' — ' . formatMoney($t['valor']) . ' — vence ' . formatDate($t['data_vencimento']) . ' (#' . (int) $t['id'] . ')';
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
                <div class="vinculo-titulo">
                    <div class="small text-muted mb-1">Título do sistema
                        <?php if ($sug): $cand = current(array_filter($c['candidatos'], fn ($x) => (int) $x['titulo']['id'] === (int) $sug['id'])); ?>
                            <?php foreach ($cand['motivos'] ?? [] as $mot): ?><span class="chip-motivo"><i class="bi bi-check2"></i> <?= e($mot) ?></span><?php endforeach; ?>
                            <?php if (abs((float) $sug['valor'] - $c['valor']) >= 0.005): ?><span class="chip-motivo alerta">título <?= formatMoney($sug['valor']) ?></span><?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <select class="form-select form-select-sm" onchange="this.closest('.vinculo').querySelector('.marcar-vinculo').checked = this.value !== '';">
                        <option value="">— não ligar —</option>
                        <?php if ($c['candidatos']): ?>
                        <optgroup label="Mais parecidos">
                            <?php foreach ($c['candidatos'] as $cand): $t = $cand['titulo']; ?>
                                <option value="<?= (int) $t['id'] ?>" <?= $sug && (int) $sug['id'] === (int) $t['id'] ? 'selected' : '' ?>><?= e($rotuloTitulo($t)) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                        <optgroup label="Todos os títulos em aberto (por nome)">
                            <?php foreach ($porNome as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($rotuloTitulo($t)) ?></option><?php endforeach; ?>
                        </optgroup>
                    </select>
                    <?php if (!$sug): ?><div class="small text-muted mt-1">Nenhum título bateu. Se for de algum, escolha na lista (os mais parecidos vêm primeiro).</div><?php endif; ?>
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
    let ver = 'todos';
    function filtrar() {
        const termo = document.getElementById('busca-vinculo').value.trim().toLowerCase();
        linhas.forEach((l) => { l.hidden = (ver !== 'todos' && l.dataset.sugestao !== ver) || (termo !== '' && !l.dataset.busca.includes(termo)); });
    }
    function contar() {
        const n = form.querySelectorAll('.marcar-vinculo:checked').length;
        document.getElementById('contagem-marcados').textContent = n + ' marcado(s) para ligar';
    }
    document.querySelectorAll('#filtro-sugestao button').forEach((b) => b.addEventListener('click', () => {
        document.querySelectorAll('#filtro-sugestao button').forEach((x) => x.classList.toggle('ativo', x === b));
        ver = b.dataset.ver; filtrar();
    }));
    document.getElementById('busca-vinculo').addEventListener('input', filtrar);
    document.getElementById('marcar-sugeridos').addEventListener('change', function () {
        linhas.forEach((l) => { if (l.querySelector('select').value) l.querySelector('.marcar-vinculo').checked = this.checked; });
        contar();
    });
    form.addEventListener('change', contar);
    contar();
    // Envia só os marcados com título escolhido, num campo só.
    form.addEventListener('submit', (ev) => {
        const vinculos = linhas.map((l) => ({ c: l.querySelector('.marcar-vinculo'), titulo: l.querySelector('select').value }))
            .filter((x) => x.c.checked && x.titulo)
            .map((x) => ({ codigo: x.c.dataset.codigo, titulo: x.titulo, cobranca: JSON.parse(x.c.dataset.cobranca) }));
        if (!vinculos.length) { ev.preventDefault(); alert('Marque pelo menos um boleto com título escolhido.'); return; }
        document.getElementById('campo-vinculos').value = JSON.stringify(vinculos);
        const botao = form.querySelector('button.btn-brand');
        botao.disabled = true;
        botao.innerHTML = 'Ligando ' + vinculos.length + '...';
    });
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$situacao = $_GET['situacao'] ?? 'abertos';
$busca = trim($_GET['busca'] ?? '');
$contaId = idOuNull($_GET['conta'] ?? null);
$tipo = $_GET['tipo'] ?? '';
$boleto = in_array($_GET['boleto'] ?? '', ['a_registrar', 'registrados'], true) ? $_GET['boleto'] : '';
[$de, $ate] = periodoFiltro();

// Filtros que valem para a lista e para a faixa de totais por situação.
$filtros = ['1=1'];
$params = [];
if ($busca !== '') {
    $filtros[] = '(e.nome LIKE ? OR e.documento LIKE ? OR cl.nome LIKE ? OR r.numero_titulo LIKE ? OR r.boleto_nosso_numero LIKE ? OR r.descricao LIKE ? OR r.boleto_deposito LIKE ?)';
    // CPF/CNPJ digitado com ou sem pontuação (no cadastro fica só número).
    $doc = preg_match('/^[\d.\-\/ ]+$/', $busca) ? preg_replace('/\D/', '', $busca) : $busca;
    array_push($params, "%{$busca}%", "%{$doc}%", "%{$busca}%", "%{$busca}%", "%{$busca}%", "%{$busca}%", "%{$busca}%");
}
if ($contaId) {
    $filtros[] = 'COALESCE(r.conta_recebimento_id, r.conta_destino_id) = ?';
    $params[] = $contaId;
}
if ($tipo !== '' && array_key_exists($tipo, tiposTitulo(true))) {
    $filtros[] = 'r.tipo = ?';
    $params[] = $tipo;
}
if ($boleto === 'a_registrar') {
    $filtros[] = sqlBoletoARegistrar($pdo);
} elseif ($boleto === 'registrados') {
    $filtros[] = "(r.boleto_nosso_numero IS NOT NULL OR (r.boleto_codigo IS NOT NULL AND r.boleto_situacao NOT IN ('CANCELADO', 'EXPIRADO')))";
}
$paramsFiltros = $params;
$where = $filtros;
match ($situacao) {
    'abertos' => $where[] = "r.status IN ('pendente', 'devolvido')",
    'a_vencer' => $where[] = "r.status = 'pendente' AND r.data_vencimento >= CURDATE()",
    'vencidos' => $where[] = "r.status = 'pendente' AND r.data_vencimento < CURDATE()",
    'devolvidos' => $where[] = "r.status = 'devolvido'",
    'recebidos' => $where[] = "r.status = 'recebido'",
    'cancelados' => $where[] = "r.status = 'cancelado'",
    'transferidos' => $where[] = "r.status = 'transferido'",
    'renegociados' => $where[] = "r.status = 'renegociado'",
    default => null,
};
// Imprimir / planilha só dos marcados na tela (ids[]); sem marcação, tudo o que está filtrado.
$idsMarcados = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['ids'] ?? [])))));
if ($idsMarcados && (isset($_GET['imprimir']) || isset($_GET['csv']))) {
    $where[] = 'r.id IN (' . implode(',', $idsMarcados) . ')';
}
$campoData = $situacao === 'recebidos' ? 'r.data_recebimento' : 'r.data_vencimento';
if ($de) {
    $where[] = "{$campoData} >= ?";
    $params[] = $de;
}
if ($ate) {
    $where[] = "{$campoData} <= ?";
    $params[] = $ate;
}

$stmt = $pdo->prepare(
    'SELECT r.*, e.nome AS emitente_nome, e.documento AS emitente_documento, cl.nome AS cliente_nome, cl.taxa_padrao AS cliente_taxa, c.nome AS conta_nome
     FROM contas_receber r
     LEFT JOIN pessoas e ON e.id = r.emitente_id
     LEFT JOIN pessoas cl ON cl.id = r.cliente_id
     LEFT JOIN contas_bancarias c ON c.id = COALESCE(r.conta_recebimento_id, r.conta_destino_id)
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY ' . ($situacao === 'recebidos' ? 'r.data_recebimento DESC' : 'r.data_vencimento ASC') . ', r.id LIMIT 1000'
);
$stmt->execute($params);
$titulos = $stmt->fetchAll();
$total = array_sum(array_map(fn ($t) => (float) ($t['status'] === 'recebido' ? $t['valor_recebido'] : $t['valor']), $titulos));
// Vencidos: valor atualizado até hoje (juros/multa pela regra do tipo — Cadastros › Tipos de recebimento).
$atualizacoes = [];
foreach ($titulos as $t) {
    $atualizacoes[$t['id']] = atualizacaoReceber($pdo, $t);
}
$totalAtualizado = array_sum(array_map(fn ($t) => $t['status'] === 'recebido' ? (float) $t['valor_recebido'] : $atualizacoes[$t['id']]['total'], $titulos));

// Classificação de cada emitente (uma consulta por emitente distinto).
$classificacoes = [];
foreach (array_unique(array_filter(array_column($titulos, 'emitente_id'))) as $eid) {
    $h = historicoEmitente($pdo, (int) $eid);
    $classificacoes[$eid] = [$h['classificacao'], $h['pontos']];
}

// Faixa de totais por situação (como a do Inter): mesmos filtros da tela,
// menos a aba. O período filtra o vencimento; o recebido, a data do
// recebimento (sem período, o recebido é o do mês).
$hoje = date('Y-m-d');
$condData = fn (string $campo, ?string $de, ?string $ate) => ($de ? " AND {$campo} >= " . $pdo->quote($de) : '') . ($ate ? " AND {$campo} <= " . $pdo->quote($ate) : '');
$deRec = $de ?: ($ate ? null : date('Y-m-01'));
$stmt = $pdo->prepare("SELECT
        SUM(r.status = 'pendente' AND r.data_vencimento >= CURDATE()" . $condData('r.data_vencimento', $de, $ate) . ") AS a_vencer_qtd,
        SUM(CASE WHEN r.status = 'pendente' AND r.data_vencimento >= CURDATE()" . $condData('r.data_vencimento', $de, $ate) . " THEN r.valor END) AS a_vencer,
        SUM(r.status = 'pendente' AND r.data_vencimento < CURDATE()" . $condData('r.data_vencimento', $de, $ate) . ") AS vencidos_qtd,
        SUM(CASE WHEN r.status = 'pendente' AND r.data_vencimento < CURDATE()" . $condData('r.data_vencimento', $de, $ate) . " THEN r.valor END) AS vencidos,
        SUM(r.status = 'devolvido'" . $condData('r.data_vencimento', $de, $ate) . ") AS devolvidos_qtd,
        SUM(CASE WHEN r.status = 'devolvido'" . $condData('r.data_vencimento', $de, $ate) . " THEN r.valor END) AS devolvidos,
        SUM(r.status = 'recebido'" . $condData('r.data_recebimento', $deRec, $ate) . ") AS recebidos_qtd,
        SUM(CASE WHEN r.status = 'recebido'" . $condData('r.data_recebimento', $deRec, $ate) . " THEN r.valor_recebido END) AS recebidos
    FROM contas_receber r
    LEFT JOIN pessoas e ON e.id = r.emitente_id
    LEFT JOIN pessoas cl ON cl.id = r.cliente_id
    WHERE " . implode(' AND ', $filtros));
$stmt->execute($paramsFiltros);
$resumoStatus = $stmt->fetch();

// Boleto: só para quem pode emitir e se algum tipo registra boleto (Cadastros › Tipos de recebimento).
$podeBoleto = usuarioTemPermissao('emitir_boleto') && tiposComBoleto($pdo);
$contasBoleto = $podeBoleto ? contasInter($pdo) : [];

// Planilha (CSV para o Excel) com tudo o que está filtrado na tela.
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="contas-a-receber-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // acentos certos no Excel
    // ID e Nosso número permitem devolver a planilha preenchida em
    // /receber/atualizar_planilha.php. O nosso número vai como ="123" para o
    // Excel não virar notação científica nem comer zeros à esquerda.
    fputcsv($out, ['ID', 'Vencimento', 'Tipo', 'Pagador', 'CPF/CNPJ pagador', 'Cliente', 'Nº', 'Nosso número', 'Descrição', 'Valor', 'Atualizado hoje', 'Dias de atraso',
        'Conta', 'Situação', 'Recebido em', 'Valor recebido', 'Operação'], ';', '"', '');
    foreach ($titulos as $t) {
        $at = $atualizacoes[$t['id']];
        fputcsv($out, [
            $t['id'], formatDate($t['data_vencimento']), tipoTituloLabel($t['tipo']), $t['emitente_nome'], documentoFormatado($t['emitente_documento']), $t['cliente_nome'],
            $t['numero_titulo'], $t['boleto_nosso_numero'] ? '="' . $t['boleto_nosso_numero'] . '"' : '', $t['descricao'], formatDecimal($t['valor']), formatDecimal($t['status'] === 'recebido' ? $t['valor_recebido'] : $at['total']),
            $at['dias'] ?: '', $t['conta_nome'], ['vencido' => 'Vencido', 'pendente' => 'Pendente', 'recebido' => 'Recebido', 'devolvido' => 'Devolvido',
                'cancelado' => 'Cancelado', 'renegociado' => 'Renegociado', 'transferido' => 'Devolvido ao cliente'][statusTelaReceber($t)] ?? $t['status'],
            formatDate($t['data_recebimento']) === '-' ? '' : formatDate($t['data_recebimento']), $t['valor_recebido'] !== null ? formatDecimal($t['valor_recebido']) : '',
            $t['operacao_id'] ? '#' . $t['operacao_id'] : '',
        ], ';', '"', '');
    }
    exit;
}

// Relatório para imprimir / salvar em PDF, com os mesmos filtros da tela.
if (isset($_GET['imprimir'])) {
    $agrupado = ($_GET['agrupar'] ?? '') === 'pagador';
    $situacoesRel = ['abertos' => 'Em aberto', 'vencidos' => 'Vencidos', 'devolvidos' => 'Devolvidos', 'recebidos' => 'Recebidos', 'transferidos' => 'Devolvidos ao cliente', 'renegociados' => 'Renegociados', 'cancelados' => 'Cancelados', 'todos' => 'Todos'];
    $filtrosRel = array_filter([
        $idsMarcados ? 'Só os ' . count($idsMarcados) . ' título(s) selecionado(s)' : null,
        'Situação: ' . ($situacoesRel[$situacao] ?? $situacao),
        $tipo ? 'Tipo: ' . tipoTituloLabel($tipo) : null,
        $contaId ? 'Conta: ' . ($pdo->query('SELECT nome FROM contas_bancarias WHERE id = ' . (int) $contaId)->fetchColumn()) : null,
        $busca !== '' ? 'Busca: ' . $busca : null,
        $de || $ate ? ($situacao === 'recebidos' ? 'Recebido' : 'Vencimento') . ': ' . ($de ? formatDate($de) : 'início') . ' a ' . ($ate ? formatDate($ate) : 'fim') : null,
    ]);
    ?>
<!doctype html>
<html lang="pt-br">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Contas a receber · <?= date('d/m/Y') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="<?= e(assetUrl('/assets/css/app.css')) ?>" rel="stylesheet">
    <link href="<?= e(assetUrl('/assets/css/sistema.css')) ?>" rel="stylesheet">
    <style>
        body { background: #fff; font-size: .78rem; }
        .folha { padding: 1rem 1.5rem; }
        table td, table th { padding: .25rem .4rem !important; }
        .linha-total td { font-weight: 700; border-top: 2px solid #555; border-bottom: 0; }
        .linha-grupo td { font-weight: 700; background: #eef2f0 !important; padding-top: .45rem !important; }
        .linha-subtotal td { font-weight: 600; border-bottom: 1.5px solid #999; }
        .grupo-cliente { break-inside: auto; }
        tr { break-inside: avoid; }
        @media print { .nao-imprimir { display: none !important; } .folha { padding: 0; } @page { size: landscape; margin: 10mm; } }
        /* Celular: caixas maiores para tocar e a tabela rola de lado (no papel continua igual). */
        @media screen and (max-width: 768px) {
            .folha { padding: .75rem; }
            #escolha-colunas { gap: .35rem .9rem !important; font-size: .9rem; }
            #escolha-colunas .form-check-input { width: 1.2em; height: 1.2em; }
            #escolha-colunas strong, #escolha-colunas .btn { flex: 1 1 100%; }
            #escolha-colunas .btn { padding: .6rem; font-size: 1rem; }
            .folha table { display: block; overflow-x: auto; white-space: nowrap; }
        }
    </style>
</head>
<body>
<div class="folha">
    <div class="d-flex justify-content-between align-items-start border-bottom pb-2 mb-2">
        <div><div class="fw-bold fs-5"><?= e(nomeSistema()) ?></div><div class="text-muted">Relatório de contas a receber<?= $agrupado ? ' · agrupado por pagador' : '' ?></div></div>
        <div class="text-end small text-muted"><span data-col="filtros"><?= e(implode(' · ', $filtrosRel)) ?><br></span>Emitido em <?= date('d/m/Y H:i') ?></div>
    </div>
    <?php // Escolher as colunas (ex.: relatório para o pagador sem o nome do cliente). Fica lembrado neste computador. ?>
    <div class="nao-imprimir alert alert-light border py-2 small d-flex flex-wrap gap-3 align-items-center" id="escolha-colunas">
        <strong>Colunas:</strong>
        <?php foreach (['vencimento' => 'Vencimento', 'tipo' => 'Tipo', 'pagador' => 'Pagador', 'cliente' => 'Cliente', 'numero' => 'Nº', 'conta' => 'Conta', 'valor' => 'Valor', 'atualizado' => 'Atualizado hoje', 'situacao' => 'Situação', 'filtros' => 'Filtros usados (no topo)'] as $col => $rotulo): ?>
            <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" value="<?= $col ?>" checked> <?= $rotulo ?></label>
        <?php endforeach; ?>
        <span class="text-muted">· desmarque o que não deve sair no papel/PDF</span>
        <button type="button" class="btn btn-sm btn-brand ms-auto" onclick="window.print()"><i class="bi bi-printer"></i> Imprimir / salvar PDF</button>
    </div>
    <?php
    // Uma linha de título no relatório (no agrupado, sem a coluna Pagador: ele é o grupo).
    $linhaRel = function (array $t, bool $comPagador) use ($atualizacoes) {
        $at = $atualizacoes[$t['id']];
        $st = statusTelaReceber($t);
        ?>
            <tr>
                <td data-col="vencimento" class="text-num <?= $st === 'vencido' ? 'valor-negativo' : '' ?>"><?= formatDate($t['data_vencimento']) ?></td>
                <td data-col="tipo"><?= e(tipoTituloLabel($t['tipo'])) ?></td>
                <?php if ($comPagador): ?><td data-col="pagador"><?= e($t['emitente_nome'] ?? $t['descricao'] ?? '-') ?></td><?php endif; ?>
                <td data-col="cliente"><?= e($t['cliente_nome'] ?? '-') ?></td>
                <td data-col="numero"><?= e($t['numero_titulo'] ?: $t['boleto_nosso_numero']) ?: '-' ?></td>
                <td data-col="conta"><?= e($t['conta_nome'] ?? '—') ?></td>
                <td data-col="valor" class="text-end text-num"><?= formatMoney($t['status'] === 'recebido' ? $t['valor_recebido'] : $t['valor']) ?></td>
                <td data-col="atualizado" class="text-end text-num <?= $at['total'] > $t['valor'] + 0.004 ? 'valor-negativo' : '' ?>"><?= $t['status'] === 'recebido' ? '-' : formatMoney($at['total']) ?></td>
                <td data-col="situacao"><?= $st === 'vencido' || $st === 'devolvido' ? ($st === 'vencido' ? 'Vencido' : 'Devolvido') . ($at['dias'] ? ' há ' . $at['dias'] . ' dia' . ($at['dias'] > 1 ? 's' : '') : '')
                    : (['pendente' => 'Pendente', 'recebido' => 'Recebido ' . formatDate($t['data_recebimento']), 'cancelado' => 'Cancelado', 'renegociado' => 'Renegociado', 'transferido' => 'Devolvido ao cliente'][$st] ?? $st) ?></td>
            </tr>
        <?php
    };
    $valorRel = fn ($t) => (float) ($t['status'] === 'recebido' ? $t['valor_recebido'] : $t['valor']);
    $atualRel = fn ($t) => $t['status'] === 'recebido' ? (float) $t['valor_recebido'] : $atualizacoes[$t['id']]['total'];
    // O total vai numa linha do corpo (tfoot o navegador repete em toda página).
    ?>
    <?php if (!$agrupado): ?>
    <table class="table table-sm align-middle">
        <thead><tr><th data-col="vencimento">Vencimento</th><th data-col="tipo">Tipo</th><th data-col="pagador">Pagador</th><th data-col="cliente">Cliente</th><th data-col="numero">Nº</th><th data-col="conta">Conta</th><th data-col="valor" class="text-end">Valor</th><th data-col="atualizado" class="text-end">Atualizado hoje</th><th data-col="situacao">Situação</th></tr></thead>
        <tbody>
        <?php foreach ($titulos as $t) { $linhaRel($t, true); } ?>
        <?php if (!$titulos): ?><tr><td colspan="9" class="text-center text-muted py-3">Nada com esses filtros.</td></tr><?php endif; ?>
        <tr class="linha-total"><td colspan="6" data-junta="vencimento tipo pagador cliente numero conta"><?= count($titulos) ?> título(s)</td><td data-col="valor" class="text-end text-num"><?= formatMoney($total) ?></td><td data-col="atualizado" class="text-end text-num"><?= formatMoney($totalAtualizado) ?></td><td data-col="situacao"></td></tr>
        </tbody>
    </table>
    <?php else:
        $grupos = [];
        // Pelo cadastro do pagador (nomes iguais de pessoas diferentes não se misturam).
        $nomes = [];
        foreach ($titulos as $t) {
            $chave = $t['emitente_id'] ? 'p' . $t['emitente_id'] : 'sem';
            $nomes[$chave] = $t['emitente_nome'] ?? 'Sem pagador';
            $grupos[$chave][] = $t;
        }
        $resumo = [];
        foreach ($grupos as $chave => $ts) {
            $resumo[$chave] = ['nome' => $nomes[$chave], 'documento' => $ts[0]['emitente_documento'] ?? null, 'qtd' => count($ts), 'valor' => array_sum(array_map($valorRel, $ts)), 'atualizado' => array_sum(array_map($atualRel, $ts)),
                'vencidos' => count(array_filter($ts, fn ($t) => in_array(statusTelaReceber($t), ['vencido', 'devolvido'], true)))];
        }
        uasort($resumo, fn ($a, $b) => $b['atualizado'] <=> $a['atualizado']);
    ?>
    <div class="fw-semibold text-uppercase small mb-1" style="letter-spacing: .06em;">Débito por pagador</div>
    <table class="table table-sm align-middle mb-4">
        <thead><tr><th>Pagador</th><th>CPF/CNPJ</th><th class="text-center">Títulos</th><th class="text-center">Vencidos</th><th class="text-end">Valor</th><th class="text-end">Atualizado hoje</th></tr></thead>
        <tbody>
        <?php foreach ($resumo as $r): ?>
            <tr><td><?= e($r['nome']) ?></td><td class="text-num"><?= $r['documento'] ? e(documentoFormatado($r['documento'])) : '-' ?></td><td class="text-center"><?= $r['qtd'] ?></td><td class="text-center <?= $r['vencidos'] ? 'valor-negativo' : '' ?>"><?= $r['vencidos'] ?: '-' ?></td>
                <td class="text-end text-num"><?= formatMoney($r['valor']) ?></td><td class="text-end text-num fw-semibold"><?= formatMoney($r['atualizado']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$resumo): ?><tr><td colspan="6" class="text-center text-muted py-3">Nada com esses filtros.</td></tr><?php endif; ?>
        <tr class="linha-total"><td colspan="2"><?= count($resumo) ?> pagador(es)</td><td class="text-center"><?= count($titulos) ?></td><td></td><td class="text-end text-num"><?= formatMoney($total) ?></td><td class="text-end text-num"><?= formatMoney($totalAtualizado) ?></td></tr>
        </tbody>
    </table>

    <div class="fw-semibold text-uppercase small mb-1" style="letter-spacing: .06em;">Títulos de cada pagador</div>
    <table class="table table-sm align-middle">
        <thead><tr><th data-col="vencimento">Vencimento</th><th data-col="tipo">Tipo</th><th data-col="cliente">Cliente</th><th data-col="numero">Nº</th><th data-col="conta">Conta</th><th data-col="valor" class="text-end">Valor</th><th data-col="atualizado" class="text-end">Atualizado hoje</th><th data-col="situacao">Situação</th></tr></thead>
        <?php foreach ($resumo as $chave => $r): ?>
        <tbody class="grupo-cliente">
            <tr class="linha-grupo"><td colspan="8" data-junta="vencimento tipo cliente numero conta valor atualizado situacao"><?= e($r['nome']) ?><?= $r['documento'] ? ' <span class="fw-normal text-muted">· ' . e(documentoFormatado($r['documento'])) . '</span>' : '' ?></td></tr>
            <?php foreach ($grupos[$chave] as $t) { $linhaRel($t, false); } ?>
            <tr class="linha-subtotal"><td colspan="5" data-junta="vencimento tipo cliente numero conta">Total de <?= e($r['nome']) ?> · <?= $r['qtd'] ?> título(s)</td><td data-col="valor" class="text-end text-num"><?= formatMoney($r['valor']) ?></td><td data-col="atualizado" class="text-end text-num"><?= formatMoney($r['atualizado']) ?></td><td data-col="situacao"></td></tr>
        </tbody>
        <?php endforeach; ?>
        <tbody><tr class="linha-total"><td colspan="5" data-junta="vencimento tipo cliente numero conta">Total geral · <?= count($titulos) ?> título(s)</td><td data-col="valor" class="text-end text-num"><?= formatMoney($total) ?></td><td data-col="atualizado" class="text-end text-num"><?= formatMoney($totalAtualizado) ?></td><td data-col="situacao"></td></tr></tbody>
    </table>
    <?php endif; ?>
    <div class="text-center mt-3 nao-imprimir"><button class="btn btn-brand" onclick="window.print()">Imprimir / salvar PDF</button></div>
</div>
<script>
(function () {
    const chave = 'girosys.receber.colunasOcultas';
    const caixas = [...document.querySelectorAll('#escolha-colunas input')];
    const estilo = document.head.appendChild(document.createElement('style'));
    function aplicar() {
        const ocultas = caixas.filter((c) => !c.checked).map((c) => c.value);
        estilo.textContent = ocultas.map((c) => `[data-col="${c}"]{display:none !important}`).join('');
        // Linhas de total/grupo: a célula que junta colunas encolhe junto.
        document.querySelectorAll('[data-junta]').forEach((td) => {
            const n = td.dataset.junta.split(' ').filter((c) => !ocultas.includes(c)).length;
            td.style.display = n ? '' : 'none';
            td.colSpan = Math.max(1, n);
        });
        localStorage.setItem(chave, JSON.stringify(ocultas));
    }
    const salvas = JSON.parse(localStorage.getItem(chave) || '[]');
    caixas.forEach((c) => { c.checked = !salvas.includes(c.value); c.addEventListener('change', aplicar); });
    aplicar();
})();
</script>
</body>
</html>
    <?php
    exit;
}

$pageTitle = 'Contas a receber';
$pageBreadcrumb = 'Financeiro';
$activeMenu = 'receber';
$qtdChequesConferir = chequesParaConferir($pdo);
$pageAction = '<a href="/receber/cheques_extrato.php" class="btn ' . ($qtdChequesConferir ? 'btn-warning' : 'btn-outline-secondary') . '" title="Cheques baixados pelo extrato do Inter"><i class="bi bi-bank"></i> Cheques do extrato'
        . ($qtdChequesConferir ? ' <span class="badge text-bg-light">' . $qtdChequesConferir . ' para conferir</span>' : '') . '</a>'
    . '<a href="/receber/form.php" class="btn btn-outline-secondary"><i class="bi bi-plus-lg"></i> Lançamento avulso</a>'
    . '<a href="/operacoes/form.php" class="btn btn-brand"><i class="bi bi-calculator"></i> Nova operação</a>';

// Endereço desta tela trocando alguns parâmetros (null tira o parâmetro).
$urlCom = function (array $mudar): string {
    $q = array_diff_key($_GET, ['ids' => 1, 'imprimir' => 1, 'csv' => 1, 'agrupar' => 1]);
    foreach ($mudar as $k => $v) {
        if ($v === null || $v === '') {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return '/receber/listar.php' . ($q ? '?' . http_build_query($q) : '');
};
$abas = ['abertos' => 'Em aberto', 'a_vencer' => 'A vencer', 'vencidos' => 'Vencidos', 'devolvidos' => 'Devolvidos', 'recebidos' => 'Recebidos', 'todos' => 'Todos'];
$abasMais = ['renegociados' => 'Renegociados', 'transferidos' => 'Devolvidos ao cliente', 'cancelados' => 'Cancelados'];
$filtrosAtivos = array_filter([
    'busca' => $busca !== '' ? 'Busca: ' . $busca : null,
    'tipo' => $tipo !== '' ? 'Tipo: ' . tipoTituloLabel($tipo) : null,
    'conta' => $contaId ? 'Conta: ' . $pdo->query('SELECT nome FROM contas_bancarias WHERE id = ' . (int) $contaId)->fetchColumn() : null,
    'boleto' => $boleto ? ($boleto === 'a_registrar' ? 'Boleto a registrar' : 'Boleto registrado') : null,
    'periodo' => $de || $ate ? ($situacao === 'recebidos' ? 'Recebido' : 'Vencimento') . ': ' . ($de ? formatDate($de) : 'início') . ' a ' . ($ate ? formatDate($ate) : 'fim') : null,
]);
$iconesTipo = ['boleto' => 'bi-upc', 'cheque' => 'bi-pen', 'promissoria' => 'bi-file-earmark-text', 'deposito' => 'bi-arrow-down-circle'];
// Situação de cada título em pílula colorida: [cor, texto].
$pilula = function (array $t, int $dias) use ($hoje): array {
    return match (statusTelaReceber($t)) {
        'pendente' => ['azul', $t['data_vencimento'] === $hoje ? 'Vence hoje' : 'A receber'],
        'vencido' => ['amarelo', 'Vencido há ' . $dias . ' dia' . ($dias > 1 ? 's' : '')],
        'devolvido' => ['vermelho', 'Devolvido' . ($dias > 0 ? ' há ' . $dias . ' dia' . ($dias > 1 ? 's' : '') : '')],
        'recebido' => ['verde', 'Recebido'],
        'renegociado' => ['cinza', 'Renegociado'],
        'transferido' => ['cinza', 'Devolvido ao cliente'],
        default => ['cinza', 'Cancelado'],
    };
};
require __DIR__ . '/../../includes/layout_header.php';
?>

<div class="kpi-cartoes">
    <?php foreach ([
        ['a_vencer', 'azul', 'A vencer', 'a_vencer', [], 'bi-calendar-check'],
        ['vencidos', 'amarelo', 'Vencido', 'vencidos', [], 'bi-hourglass-bottom'],
        ['devolvidos', 'vermelho', 'Devolvido', 'devolvidos', [], 'bi-arrow-return-left'],
        ['recebidos', 'verde', $de || $ate ? 'Recebido no período' : 'Recebido no mês', 'recebidos', $de || $ate ? [] : ['de' => $deRec, 'ate' => $hoje], 'bi-check2-circle'],
    ] as [$chave, $cor, $rotulo, $aba, $extra, $icone]): ?>
        <a href="<?= e($urlCom(['situacao' => $aba] + $extra)) ?>" class="kpi-cartao tom-<?= $cor ?> <?= $situacao === $aba ? 'ativo' : '' ?>">
            <span class="kpi-icone"><i class="bi <?= $icone ?>"></i></span>
            <span class="kpi-rotulo-c"><?= e($rotulo) ?></span>
            <span class="kpi-valor-c"><?= formatMoney((float) $resumoStatus[$chave]) ?></span>
            <span class="kpi-qtd-c"><?= (int) $resumoStatus[$chave . '_qtd'] ?> título(s)</span>
        </a>
    <?php endforeach; ?>
</div>

<?php // Colunas mais juntas: a lista cabe sem rolar de lado em telas de ~1280px. ?>
<style>#tabela-receber > :not(caption) > * > * { padding-left: .55rem; padding-right: .55rem; }</style>
<div class="painel-lista">
    <form method="get" id="form-filtros">
        <input type="hidden" name="situacao" value="<?= e($situacao) ?>">
        <div class="painel-lista-barra">
            <nav class="segmentos">
                <?php foreach ($abas as $k => $v): ?>
                    <a href="<?= e($urlCom(['situacao' => $k])) ?>" class="<?= $situacao === $k ? 'ativo' : '' ?>"><?= $v ?></a>
                <?php endforeach; ?>
                <div class="dropdown">
                    <button type="button" class="<?= isset($abasMais[$situacao]) ? 'ativo' : '' ?>" data-bs-toggle="dropdown"><?= e($abasMais[$situacao] ?? 'Mais') ?> <i class="bi bi-chevron-down small"></i></button>
                    <div class="dropdown-menu">
                        <?php foreach ($abasMais as $k => $v): ?><a class="dropdown-item" href="<?= e($urlCom(['situacao' => $k])) ?>"><?= $v ?></a><?php endforeach; ?>
                    </div>
                </div>
            </nav>
            <div class="d-flex align-items-center gap-2 ms-auto flex-wrap">
                <label class="busca-compacta mb-0">
                    <i class="bi bi-search"></i>
                    <input type="search" name="busca" value="<?= e($busca) ?>" placeholder="Pagador, CPF/CNPJ, cliente ou nº">
                </label>
                <button type="button" class="btn-barra <?= array_diff_key($filtrosAtivos, ['busca' => 1]) ? 'ativo' : '' ?>" data-bs-toggle="collapse" data-bs-target="#painel-filtros" title="Filtros">
                    <i class="bi bi-sliders"></i> Filtros<?= ($n = count(array_diff_key($filtrosAtivos, ['busca' => 1]))) ? ' <span class="contador">' . $n . '</span>' : '' ?></button>
                <div class="dropdown">
                    <button type="button" class="btn-barra" data-bs-toggle="dropdown" title="Imprimir / exportar"><i class="bi bi-printer"></i></button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <button type="button" class="dropdown-item" onclick="abrirComSelecao({imprimir: 1}, true)"><i class="bi bi-printer me-2"></i>Imprimir / PDF</button>
                        <button type="button" class="dropdown-item" onclick="abrirComSelecao({imprimir: 1, agrupar: 'pagador'}, true)"><i class="bi bi-people me-2"></i>Imprimir agrupado por pagador</button>
                        <div class="dropdown-divider"></div>
                        <div class="px-2 small text-muted">Com títulos marcados, sai só o que foi marcado.</div>
                    </div>
                </div>
            </div>
        </div>
        <?php if ($filtrosAtivos): ?>
        <div class="filtros-ativos">
            <?php foreach ($filtrosAtivos as $k => $rotulo): ?>
                <a class="chip-filtro" href="<?= e($urlCom($k === 'periodo' ? ['de' => null, 'ate' => null] : [$k => null])) ?>" title="Tirar este filtro"><?= e($rotulo) ?> <i class="bi bi-x"></i></a>
            <?php endforeach; ?>
            <a class="small ms-1" href="<?= e($urlCom(['tipo' => null, 'conta' => null, 'boleto' => null, 'de' => null, 'ate' => null, 'busca' => null])) ?>">limpar tudo</a>
        </div>
        <?php endif; ?>
        <div class="collapse" id="painel-filtros">
            <div class="painel-filtros d-flex flex-wrap align-items-end gap-3">
                <div><label class="form-label">Tipo</label>
                    <select name="tipo" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <?php foreach (tiposTitulo(true) as $k => $v): ?><option value="<?= $k ?>" <?= $tipo === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
                    </select></div>
                <div><label class="form-label">Conta</label><select name="conta" class="form-select form-select-sm"><?= opcoesContas($pdo, $contaId, 'Todas') ?></select></div>
                <div><label class="form-label">Boleto no banco</label>
                    <select name="boleto" class="form-select form-select-sm">
                        <?php foreach (['' => 'Todos', 'a_registrar' => 'A registrar', 'registrados' => 'Registrado'] as $k => $v): ?><option value="<?= $k ?>" <?= $boleto === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
                    </select></div>
                <div><label class="form-label"><?= $situacao === 'recebidos' ? 'Recebido em' : 'Vencimento' ?></label>
                    <?php $dataInicio = $de; $dataFim = $ate; $periodoRotulo = ''; require __DIR__ . '/../../includes/filtro_periodo.php'; ?></div>
                <div class="ms-auto"><button class="btn btn-sm btn-brand">Aplicar filtros</button></div>
            </div>
        </div>
    </form>

<div class="table-responsive">
    <table class="table table-hover tabela-limpa align-middle" id="tabela-receber">
        <thead><tr>
            <th style="width: 32px;"><input type="checkbox" class="form-check-input selecao-todos" title="Marcar todos"></th>
            <th style="width: 50px;"></th>
            <th>Pagador</th><th>Cobrança</th><th style="width: 1%;">Venc.</th><th class="text-end">Valor</th><th class="text-end">Valor pago</th><th>Status</th><th class="text-end" style="width: 60px;">Ações</th>
        </tr></thead>
        <tbody>
        <?php if (!$titulos): ?>
            <tr><td colspan="9" class="text-center text-muted py-5">Nenhum título por aqui.</td></tr>
        <?php endif; ?>
        <?php foreach ($titulos as $t):
            $at = $atualizacoes[$t['id']];
            $st = statusTelaReceber($t);
            $aberto = in_array($t['status'], ['pendente', 'devolvido'], true);
            $boletoOk = $podeBoleto && !motivoNaoRegistrarBoleto($pdo, $t);
            $podeExcluir = in_array($t['status'], ['pendente', 'devolvido', 'cancelado'], true) && (!$t['vezes_devolvido'] || $t['status'] === 'cancelado');
            $pagador = $t['emitente_nome'] ?? $t['descricao'] ?? '-';
            $classif = $classificacoes[$t['emitente_id']] ?? null;
            [$cor, $textoStatus] = $pilula($t, (int) $at['dias']);
            $urlDetalhe = '/receber/baixar.php?id=' . (int) $t['id'];
            $temBoleto = $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO'], true);
        ?>
            <tr class="cursor-pointer" data-detalhe="<?= e($urlDetalhe) ?>">
                <td><input type="checkbox" class="form-check-input selecao-item" value="<?= (int) $t['id'] ?>"
                    data-valor="<?= e((string) ($t['status'] === 'recebido' ? $t['valor_recebido'] : $t['valor'])) ?>"
                    data-atualizado="<?= e((string) ($t['status'] === 'recebido' ? $t['valor_recebido'] : $at['total'])) ?>"
                    data-aberto="<?= $aberto ? 1 : 0 ?>" data-boleto="<?= $boletoOk ? 1 : 0 ?>" data-pdf="<?= $temBoleto ? 1 : 0 ?>"
                    data-nome="<?= e($pagador . ' · ' . formatDate($t['data_vencimento'])) ?>"></td>
                <td><span class="icone-titulo" title="<?= e(tipoTituloLabel($t['tipo'])) ?>"><i class="bi <?= $iconesTipo[$t['tipo']] ?? 'bi-receipt' ?>"></i></span></td>
                <td>
                    <div class="d-flex align-items-center gap-2" style="max-width: 340px;">
                        <span class="nome text-truncate" style="max-width: 250px;" title="<?= e($pagador) ?>"><?= e($pagador) ?></span>
                        <?php if ($classif && !in_array($classif[0], ['bom', 'sem_historico'], true)): ?><?= badgeClassificacao(...$classif) ?><?php endif; ?>
                    </div>
                    <div class="sub text-truncate" style="max-width: 330px;" title="<?= e(($t['emitente_documento'] ? documentoFormatado($t['emitente_documento']) . ' · ' : '') . 'cliente ' . ($t['cliente_nome'] ?? '-')) ?>">
                        <?= $t['emitente_documento'] ? e(documentoFormatado($t['emitente_documento'])) . ' · ' : '' ?>cliente <?= e($t['cliente_nome'] ?? '-') ?>
                    </div>
                </td>
                <td>
                    <?php // Nosso número em cima (é por ele que se procura no banco); embaixo o resto, sem cortar. ?>
                    <div class="text-nowrap"><?= $t['boleto_nosso_numero'] ? 'nosso nº ' . e($t['boleto_nosso_numero']) : e(tipoTituloLabel($t['tipo'])) ?><?php if ($temBoleto): ?> <i class="bi bi-upc-scan text-muted" title="Boleto no banco: <?= e(rotuloSituacaoBoleto($t['boleto_situacao'])) ?>"></i><?php endif; ?>
                        <?php if ($t['boleto_situacao'] === 'EXPIRADO' && in_array($t['status'], ['pendente', 'devolvido'], true)): ?> <span class="badge text-bg-warning" title="O banco baixou o boleto: prorrogue com novo vencimento">boleto expirado</span><?php endif; ?></div>
                    <div class="sub" style="max-width: 250px;">
                        <?= e(implode(' · ', array_filter([
                            $t['boleto_nosso_numero'] ? tipoTituloLabel($t['tipo']) : null,
                            $t['numero_titulo'] && $t['numero_titulo'] !== $t['boleto_nosso_numero'] ? 'nº ' . $t['numero_titulo'] : null,
                            $t['boleto_emitido_em'] ? 'emitido ' . date('d/m/y', strtotime($t['boleto_emitido_em'])) : null,
                            $t['conta_nome'],
                        ])) ?: '—') ?>
                    </div>
                    <?php // Só os 6 últimos dígitos (o número inteiro fica no "title"), para não alargar a coluna. ?>
                    <?php if ($t['boleto_deposito']): ?><div class="sub text-nowrap" title="Boleto de depósito nº <?= e($t['boleto_deposito']) ?>: baixa junto com os outros títulos dele quando o pagamento aparecer no extrato do Inter"><i class="bi bi-collection"></i> boleto de depósito nº <?= strlen($t['boleto_deposito']) > 6 ? '…' : '' ?><?= e(substr($t['boleto_deposito'], -6)) ?></div><?php endif; ?>
                </td>
                <?php // Vencimento curto (dd/mm/aa) para a tabela caber sem rolar de lado. ?>
                <td class="text-num text-nowrap" title="Vencimento <?= formatDate($t['data_vencimento']) ?>"><?= date('d/m/y', strtotime($t['data_vencimento'])) ?></td>
                <td class="text-end text-num">
                    <div class="valor"><?= formatMoney($t['valor']) ?></div>
                    <?php if ($t['status'] !== 'recebido' && $at['dias'] > 0 && $at['total'] > $t['valor']): ?><div class="sub valor-negativo" title="Com juros/multa até hoje"><?= formatMoney($at['total']) ?> hoje</div><?php endif; ?>
                </td>
                <td class="text-end text-num">
                    <?php if ($t['status'] === 'recebido'): ?><div class="valor valor-positivo"><?= formatMoney($t['valor_recebido']) ?></div><div class="sub">em <?= formatDate($t['data_recebimento']) ?></div>
                    <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                </td>
                <td><span class="status-pilula <?= $cor ?>"><?= e($textoStatus) ?></span></td>
                <td class="text-end" onclick="event.stopPropagation()">
                    <div class="dropdown">
                        <button type="button" class="menu-linha" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' title="Ações"><i class="bi bi-three-dots-vertical"></i></button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <button type="button" class="dropdown-item" onclick="abrirDetalhe(<?= e(json_encode($urlDetalhe)) ?>)"><i class="bi bi-eye me-2"></i><?= $aberto ? 'Ver e receber' : 'Ver detalhes' ?></button>
                            <button type="button" class="dropdown-item" onclick="abrirDetalhe(<?= e(json_encode($urlDetalhe . '&editar=1')) ?>)"><i class="bi bi-pencil me-2"></i>Editar</button>
                            <?php if ($aberto): ?><button type="button" class="dropdown-item" onclick="abrirDetalhe(<?= e(json_encode($urlDetalhe . '&prorrogar=1')) ?>)"><i class="bi bi-calendar-plus me-2"></i>Prorrogar / reemitir boleto</button><?php endif; ?>
                            <?php if ($boletoOk): ?><button type="button" class="dropdown-item" onclick="registrarBoletos([<?= (int) $t['id'] ?>])"><i class="bi bi-upc-scan me-2"></i>Registrar boleto no banco</button><?php endif; ?>
                            <?php if ($aberto): ?><button type="button" class="dropdown-item" onclick="location.href='/receber/renegociar.php?ids[]=<?= (int) $t['id'] ?>'"><i class="bi bi-arrow-left-right me-2"></i>Renegociar</button><?php endif; ?>
                            <div class="dropdown-divider"></div>
                            <?php if ($podeExcluir): ?>
                                <button type="button" class="dropdown-item text-danger" onclick="excluirTitulo(<?= (int) $t['id'] ?>, <?= e(json_encode('Excluir este título?' . ($t['operacao_id'] ? ' Os totais da operação serão recalculados.' : ''))) ?>)"><i class="bi bi-trash me-2"></i>Excluir</button>
                            <?php else: ?>
                                <span class="dropdown-item disabled small" style="white-space: normal; max-width: 260px;"><i class="bi bi-trash me-2"></i><?= e(match ($t['status']) {
                                    'recebido' => baixaConfirmadaPeloBanco($t) ? 'Pago e confirmado pelo banco: não pode ser excluído' : 'Excluir: estorne o recebimento antes',
                                    'transferido' => 'Excluir: desfaça a devolução ao cliente antes',
                                    'renegociado' => 'Excluir: desfaça a renegociação antes',
                                    default => 'Já voltou devolvido: fica no histórico do pagador',
                                }) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<div class="painel-lista-rodape">
    <span><?= count($titulos) ?> título(s)<?= count($titulos) >= 1000 ? ' (os 1000 primeiros)' : '' ?></span>
    <span class="ms-auto">Total <strong><?= formatMoney($total) ?></strong></span>
    <?php if ($totalAtualizado > $total + 0.004): ?><span title="Vencidos com juros/multa até hoje">atualizado hoje <strong class="valor-negativo"><?= formatMoney($totalAtualizado) ?></strong></span><?php endif; ?>
</div>
</div><!-- /painel-lista -->

<?php // Aparece embaixo quando há títulos marcados (somas pelo /assets/js/selecao.js). ?>
<div class="barra-selecao" id="barra-selecao" hidden>
    <span class="resumo"><strong id="info-selecionadas">0</strong> marcado(s) · <strong data-soma-selecao="valor">R$ 0,00</strong>
        <span class="text-fraco">· hoje <span data-soma-selecao="atualizado">R$ 0,00</span></span></span>
    <button type="button" class="btn btn-sm btn-brand" onclick="abrirBaixaLote()"><i class="bi bi-check2-all"></i> Receber</button>
    <button type="button" class="btn btn-sm btn-acao" onclick="renegociarSelecionados()"><i class="bi bi-arrow-left-right"></i> Renegociar</button>
    <?php if ($podeBoleto): ?><button type="button" class="btn btn-sm btn-acao" onclick="abrirRegistroBoletos()"><i class="bi bi-upc-scan"></i> Registrar boleto</button><?php endif; ?>
    <?php if (usuarioTemPermissao('baixar_receber')): ?><button type="button" class="btn btn-sm btn-acao" onclick="abrirBoletoDeposito()" title="Vários títulos num boleto de depósito do Inter: baixam juntos quando ele for pago"><i class="bi bi-collection"></i> Boleto de depósito</button><?php endif; ?>
    <button type="button" class="btn btn-sm btn-acao" id="btn-pdfs-boletos" onclick="baixarPdfsBoletos(this)"><i class="bi bi-file-earmark-pdf"></i> PDF dos boletos</button>
    <button type="button" class="btn btn-sm btn-acao" onclick="abrirComSelecao({imprimir: 1}, true)"><i class="bi bi-printer"></i> Imprimir</button>
    <button type="button" class="btn btn-sm btn-acao" title="Desmarcar todos" onclick="document.querySelectorAll('.selecao-item').forEach((c) => (c.checked = false)); document.dispatchEvent(new Event('selecao-mudou'));"><i class="bi bi-x-lg"></i></button>
</div>
<form method="post" id="form-excluir" class="d-none">
    <input type="hidden" name="acao" value="excluir"><input type="hidden" name="voltar" value="<?= e($_SERVER['REQUEST_URI'] ?? '/receber/listar.php') ?>">
</form>

<div class="modal fade" id="modal-lote" tabindex="-1">
    <div class="modal-dialog">
        <form method="post" action="/receber/baixar_lote.php" class="modal-content" id="form-lote">
            <div class="modal-header"><h5 class="modal-title">Receber selecionados</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="alert alert-light border small" id="lote-resumo"></div>
                <input type="hidden" name="voltar" value="<?= e($_SERVER['REQUEST_URI'] ?? '/receber/listar.php') ?>">
                <div class="row g-3">
                    <div class="col-6"><label class="form-label">Data do recebimento</label><input type="date" name="data" class="form-control" required value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-6"><label class="form-label">Entrou na conta</label><select name="conta_id" class="form-select"><?= opcoesContas($pdo, null, 'A conta de cada título') ?></select></div>
                    <div class="col-12">
                        <label class="form-check"><input type="checkbox" class="form-check-input" name="atualizado" value="1" checked> Receber o valor atualizado até a data (juros/multa dos vencidos)</label>
                        <div class="form-text">Desmarcado, recebe o valor original de cada título. Para negociar um valor diferente, receba o título sozinho.</div>
                    </div>
                </div>
                <div id="lote-ids"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-brand"><i class="bi bi-check2-all"></i> Receber todos</button></div>
        </form>
    </div>
</div>
<div class="modal fade" id="modal-deposito" tabindex="-1">
    <div class="modal-dialog">
        <form method="post" action="/receber/boleto_deposito.php" class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Boleto de depósito</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="alert alert-light border small" id="deposito-resumo"></div>
                <input type="hidden" name="voltar" value="<?= e($_SERVER['REQUEST_URI'] ?? '/receber/listar.php') ?>">
                <label class="form-label">Nosso número do boleto de depósito</label>
                <input type="text" name="numero" class="form-control" inputmode="numeric" autocomplete="off" placeholder="em branco = tirar a marcação">
                <div class="form-text">O que aparece no boleto que você gerou no Inter (pode ser só o final, com 6 dígitos ou mais). Quando o pagamento dele aparecer no extrato, os títulos marcados baixam juntos, na data do pagamento, rateando o valor pago. A leitura é a mesma dos cheques (todo dia, ou "Ler extrato agora" em Cheques do extrato).</div>
                <div id="deposito-ids"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-brand"><i class="bi bi-collection"></i> Salvar</button></div>
        </form>
    </div>
</div>
<form method="post" action="/receber/registrar_boletos.php" id="form-boletos" class="d-none">
    <input type="hidden" name="voltar" value="<?= e($_SERVER['REQUEST_URI'] ?? '/receber/listar.php') ?>">
    <input type="hidden" name="conta_id" id="boletos-conta">
    <div id="boletos-ids"></div>
</form>
<div class="modal fade" id="modal-boletos" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Registrar boleto no banco</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="alert alert-light border small" id="boletos-resumo"></div>
                <?php if (!$contasBoleto): ?>
                    <div class="alert alert-warning small mb-0">Nenhuma conta do Inter está pronta para emitir boleto. Configure em Configurações › Contas bancárias › API do banco.</div>
                <?php else: ?>
                    <label class="form-label">Registrar na conta</label>
                    <select class="form-select" id="boletos-conta-escolha">
                        <option value=""><?= count($contasBoleto) === 1 ? e($contasBoleto[0]['nome']) : 'A conta de cada título' ?></option>
                        <?php if (count($contasBoleto) > 1): foreach ($contasBoleto as $cb): ?><option value="<?= (int) $cb['id'] ?>"><?= e($cb['nome']) ?></option><?php endforeach; endif; ?>
                    </select>
                    <div class="form-text">Os que já têm boleto (ou nosso número digitado) e os de tipo que não registra boleto, como cheque, ficam como estão. Multa e juros do boleto saem da regra do tipo.</div>
                <?php endif; ?>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <?php if ($contasBoleto): ?><button type="button" class="btn btn-brand" id="boletos-confirmar"><i class="bi bi-upc-scan"></i> Registrar</button><?php endif; ?></div>
        </div>
    </div>
</div>
<script>
// Barra de ações dos marcados: aparece só com algo marcado.
function mostrarBarraSelecao() {
    document.getElementById('barra-selecao').hidden = !document.querySelector('.selecao-item:checked');
}
document.addEventListener('change', mostrarBarraSelecao);
document.addEventListener('selecao-mudou', mostrarBarraSelecao);
mostrarBarraSelecao();
// PDF dos boletos marcados, num arquivo só (assets/js/boletos-pdf.js).
function baixarPdfsBoletos(botao) {
    const marcados = [...document.querySelectorAll('.selecao-item:checked')];
    const comBoleto = marcados.filter((c) => c.dataset.pdf === '1');
    if (!comBoleto.length) { alert(marcados.length ? 'Nenhum dos marcados tem boleto registrado no banco.' : 'Marque os títulos.'); return; }
    juntarPdfsBoletos(botao, comBoleto.map((c) => ({ id: c.value, nome: c.dataset.nome })),
        marcados.filter((c) => c.dataset.pdf !== '1').map((c) => c.dataset.nome + ': sem boleto no banco'));
}
// Boleto de depósito: o nosso número dele em todos os marcados.
function abrirBoletoDeposito() {
    const marcados = [...document.querySelectorAll('.selecao-item:checked')];
    if (!marcados.length) { alert('Marque os títulos do boleto de depósito.'); return; }
    const soma = marcados.reduce((s, c) => s + Number(c.dataset.valor || 0), 0);
    document.getElementById('deposito-resumo').innerHTML = '<strong>' + marcados.length + '</strong> título(s) marcado(s)' + (soma ? ' · soma <strong>' + Moeda.reais(soma) + '</strong>' : '') + '. Gere no Inter um boleto de depósito com esse total.';
    document.getElementById('deposito-ids').innerHTML = marcados.map((c) => '<input type="hidden" name="ids[]" value="' + c.value + '">').join('');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-deposito')).show();
}
function excluirTitulo(id, pergunta) {
    if (!confirm(pergunta)) return;
    const f = document.getElementById('form-excluir');
    f.action = '/receber/baixar.php?id=' + id;
    f.submit();
}
// Imprimir / Planilha: mesmos filtros da tela; com títulos marcados, só eles (ids[] na URL).
function abrirComSelecao(params, novaAba) {
    const url = new URL(location.href);
    url.searchParams.delete('ids[]');
    Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
    document.querySelectorAll('.selecao-item:checked').forEach((c) => url.searchParams.append('ids[]', c.value));
    if (novaAba) window.open(url.toString(), '_blank'); else location.href = url.toString();
}
// Registrar boleto: um (botão da linha) ou os marcados que precisam de boleto.
function registrarBoletos(ids) {
    const linhas = ids.length === 1 ? 'o boleto deste título' : ids.length + ' boleto(s)';
    document.getElementById('boletos-resumo').innerHTML = 'Registrar <strong>' + linhas + '</strong> no banco. O pagador recebe o boleto com Pix.';
    document.getElementById('boletos-ids').innerHTML = ids.map((id) => '<input type="hidden" name="ids[]" value="' + id + '">').join('');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-boletos')).show();
}
function abrirRegistroBoletos() {
    const marcados = [...document.querySelectorAll('.selecao-item:checked')];
    const validos = marcados.filter((c) => c.dataset.boleto === '1').map((c) => c.value);
    if (!validos.length) { alert(marcados.length ? 'Nenhum dos marcados precisa de boleto (já têm boleto/nosso número, não estão em aberto ou o tipo não registra boleto).' : 'Marque na lista os títulos para registrar o boleto. Dica: filtre por "Boleto a registrar".'); return; }
    if (validos.length > 50) { alert('Marque no máximo 50 por vez.'); return; }
    registrarBoletos(validos);
}
document.getElementById('boletos-confirmar')?.addEventListener('click', (ev) => {
    ev.target.disabled = true;
    ev.target.innerHTML = 'Registrando...';
    document.getElementById('boletos-conta').value = document.getElementById('boletos-conta-escolha')?.value || '';
    document.getElementById('form-boletos').submit();
});
// Baixa em lote: só os marcados que ainda estão em aberto (pendentes/devolvidos).
function abrirBaixaLote() {
    const marcados = [...document.querySelectorAll('.selecao-item:checked')].filter((c) => c.dataset.aberto === '1');
    if (!marcados.length) { alert('Marque na lista os títulos em aberto que quer receber.'); return; }
    const total = marcados.reduce((s, c) => s + parseFloat(c.dataset.atualizado), 0);
    document.getElementById('lote-resumo').innerHTML = '<strong>' + marcados.length + ' título(s)</strong> · ' + total.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' }) + ' atualizado até hoje';
    document.getElementById('lote-ids').innerHTML = marcados.map((c) => '<input type="hidden" name="ids[]" value="' + c.value + '">').join('');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-lote')).show();
}
// Renegociar: abre a tela com os marcados em aberto (um pagador por vez).
function renegociarSelecionados() {
    const marcados = [...document.querySelectorAll('.selecao-item:checked')].filter((c) => c.dataset.aberto === '1');
    if (!marcados.length) { alert('Marque na lista os títulos em aberto que quer renegociar.'); return; }
    location.href = '/receber/renegociar.php?' + marcados.map((c) => 'ids[]=' + encodeURIComponent(c.value)).join('&');
}
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

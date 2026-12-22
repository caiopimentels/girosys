<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$erros = [];

// Estado inicial da tela (o JS monta as linhas a partir dele).
$estado = [
    'cliente_nome' => '',
    'cliente_documento' => '',
    'data_base' => date('Y-m-d'),
    'taxa' => '',
    'dias_compensacao' => '0',
    'conta_padrao_id' => '',
    'observacao' => '',
    'pagamento_cliente' => 'pago',
    'data_pagamento_cliente' => date('Y-m-d'),
    'valor_pago_cliente' => '',
    'resto_cliente' => 'desconto',
    'vencimento_resto_cliente' => '',
    'conta_pagamento_id' => '',
    'residual_modo' => 'receber',
    'residual_vencimento' => date('Y-m-d', strtotime('+30 days')),
    'titulos' => [],
    'adiantamentos' => [], // [{id, valor_usado}] marcados (quando volta com erro)
    'pagamentos_extra' => [], // [{conta_id, valor}] parte paga por outras contas
    'registrar_boletos' => null, // null = padrão das contas (Configurações › API do banco)
];

if (!empty($_GET['cliente'])) {
    $stmt = $pdo->prepare('SELECT nome, taxa_padrao FROM pessoas WHERE id = ?');
    $stmt->execute([(int) $_GET['cliente']]);
    if ($c = $stmt->fetch()) {
        $estado['cliente_nome'] = $c['nome'];
        $estado['taxa'] = $c['taxa_padrao'] !== null ? rtrim(rtrim(formatDecimal($c['taxa_padrao'], 4), '0'), ',') : '';
    }
}

// Orçamento salvo (operação ainda não gravada): volta a tela como estava.
$rascunhoId = (int) ($_POST['rascunho_id'] ?? $_GET['rascunho'] ?? 0) ?: null;
if ($rascunhoId && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $stmt = $pdo->prepare('SELECT * FROM operacoes_rascunhos WHERE id = ?');
    $stmt->execute([$rascunhoId]);
    if ($r = $stmt->fetch()) {
        $estado = array_merge($estado, json_decode($r['dados'], true) ?: []);
    } else {
        flash('warning', 'Orçamento não encontrado (talvez já virou operação).');
        $rascunhoId = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_rascunho') {
    $stmt = $pdo->prepare('SELECT cliente_nome, total FROM operacoes_rascunhos WHERE id = ?');
    $stmt->execute([$rascunhoId]);
    if ($r = $stmt->fetch()) {
        $pdo->prepare('DELETE FROM operacoes_rascunhos WHERE id = ?')->execute([$rascunhoId]);
        registrarAtividade('operacoes', 'exclusao', 'Orçamento #' . $rascunhoId . ' excluído: ' . ($r['cliente_nome'] ?: 'sem cliente') . ' · ' . formatMoney($r['total']));
        flash('success', 'Orçamento excluído.');
    }
    redirect('/operacoes/listar.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titulos = [];
    foreach ((array) ($_POST['titulos'] ?? []) as $t) {
        $titulos[] = [
            'tipo' => (string) ($t['tipo'] ?? 'cheque'),
            'emitente_nome' => trim((string) ($t['emitente_nome'] ?? '')),
            'emitente_documento' => trim((string) ($t['emitente_documento'] ?? '')),
            'banco_titulo' => trim((string) ($t['banco_titulo'] ?? '')),
            'agencia_titulo' => mb_substr(trim((string) ($t['agencia_titulo'] ?? '')), 0, 10),
            'numero_titulo' => trim((string) ($t['numero_titulo'] ?? '')),
            'valor' => paraDecimal($t['valor'] ?? ''),
            'vencimento' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($t['vencimento'] ?? '')) ? $t['vencimento'] : '',
            'conta_destino_id' => (string) ($t['conta_destino_id'] ?? ''),
            'observacao' => trim((string) ($t['observacao'] ?? '')),
        ];
    }
    $adiantamentos = [];
    foreach ((array) ($_POST['adiantamentos'] ?? []) as $a) {
        $adiantamentos[] = ['id' => (int) ($a['id'] ?? 0), 'valor_usado' => paraDecimal($a['valor_usado'] ?? ''), 'quitar_resto' => !empty($a['quitar_resto'])];
    }

    // Parte do pagamento ao cliente feita por outras contas.
    $pagamentosExtra = [];
    foreach ((array) ($_POST['pagamentos_extra'] ?? []) as $x) {
        $pagamentosExtra[] = ['conta_id' => (string) ($x['conta_id'] ?? ''), 'valor' => paraDecimal($x['valor'] ?? '')];
    }

    $estado = [
        'pagamentos_extra' => $pagamentosExtra,
        'registrar_boletos' => isset($_POST['registrar_boletos']),
        'cliente_nome' => input('cliente_nome'),
        'cliente_documento' => input('cliente_documento'),
        'data_base' => dataInput('data_base') ?? '',
        'taxa' => input('taxa'),
        'dias_compensacao' => input('dias_compensacao', '0'),
        'conta_padrao_id' => input('conta_padrao_id'),
        'observacao' => input('observacao'),
        'pagamento_cliente' => in_array(input('pagamento_cliente'), ['agendado', 'abater'], true) ? input('pagamento_cliente') : 'pago',
        'data_pagamento_cliente' => dataInput('data_pagamento_cliente') ?? '',
        'valor_pago_cliente' => input('valor_pago_cliente'),
        'resto_cliente' => input('resto_cliente') === 'agendar' ? 'agendar' : 'desconto',
        'vencimento_resto_cliente' => dataInput('vencimento_resto_cliente') ?? '',
        'conta_pagamento_id' => input('conta_pagamento_id'),
        'residual_modo' => input('residual_modo') === 'adiantamento' ? 'adiantamento' : 'receber',
        'residual_vencimento' => dataInput('residual_vencimento') ?? '',
        'titulos' => $titulos,
        'adiantamentos' => $adiantamentos,
    ];

    // Salvar como orçamento: guarda o que foi digitado, sem gravar nada da operação.
    if (isset($_POST['salvar_rascunho'])) {
        $total = round(array_sum(array_column($titulos, 'valor')), 2);
        $dados = json_encode($estado, JSON_UNESCAPED_UNICODE);
        $existe = $pdo->prepare('SELECT COUNT(*) FROM operacoes_rascunhos WHERE id = ?');
        $existe->execute([$rascunhoId]);
        if ($rascunhoId && $existe->fetchColumn()) {
            $pdo->prepare('UPDATE operacoes_rascunhos SET cliente_nome = ?, total = ?, dados = ?, usuario_id = ? WHERE id = ?')
                ->execute([$estado['cliente_nome'] ?: null, $total, $dados, usuarioAtualId(), $rascunhoId]);
        } else {
            $pdo->prepare('INSERT INTO operacoes_rascunhos (cliente_nome, total, dados, usuario_id) VALUES (?, ?, ?, ?)')
                ->execute([$estado['cliente_nome'] ?: null, $total, $dados, usuarioAtualId()]);
            $rascunhoId = (int) $pdo->lastInsertId();
        }
        flash('success', 'Orçamento salvo (' . ($estado['cliente_nome'] ?: 'sem cliente') . ' · ' . formatMoney($total) . '). Nada foi lançado: quando fechar, é só clicar em "Gravar operação". Ele fica em Operações › Orçamentos salvos.');
        redirect('/operacoes/form.php?rascunho=' . $rascunhoId);
    }

    try {
        if ($estado['cliente_nome'] === '') {
            throw new InvalidArgumentException('Informe o cliente.');
        }
        if ($estado['taxa'] === '') {
            throw new InvalidArgumentException('Informe a taxa.');
        }
        $pdo->beginTransaction();
        $clienteId = obterOuCriarPessoa($pdo, $estado['cliente_nome'], $estado['cliente_documento'], 'cliente');
        // Primeira operação de quem não tinha taxa: guarda essa como a taxa dele.
        $pdo->prepare('UPDATE pessoas SET taxa_padrao = ? WHERE id = ? AND taxa_padrao IS NULL')->execute([paraDecimal($estado['taxa']), $clienteId]);
        $pdo->commit();

        $operacaoId = salvarOperacao($pdo, [
            'cliente_id' => $clienteId,
            'data_base' => $estado['data_base'],
            'taxa' => paraDecimal($estado['taxa']),
            'dias_compensacao' => (int) $estado['dias_compensacao'],
            'observacao' => $estado['observacao'],
            'titulos' => $titulos,
            'adiantamentos' => $adiantamentos,
            'pagamento_cliente' => $estado['pagamento_cliente'],
            'data_pagamento_cliente' => $estado['data_pagamento_cliente'],
            'valor_pago_cliente' => paraDecimal($estado['valor_pago_cliente']),
            'resto_cliente' => $estado['resto_cliente'],
            'vencimento_resto_cliente' => $estado['vencimento_resto_cliente'],
            'conta_pagamento_id' => $estado['conta_pagamento_id'],
            'pagamentos_extra' => $estado['pagamentos_extra'],
            'residual_modo' => $estado['residual_modo'],
            'residual_vencimento' => $estado['residual_vencimento'],
        ]);
        registrarAtividade('operacoes', 'criacao', 'Gravada a ' . resumoOperacaoAuditoria($pdo, $operacaoId) . descricaoPagamentoClienteAuditoria($pdo, $operacaoId));
        if ($rascunhoId) { // o orçamento virou operação
            $pdo->prepare('DELETE FROM operacoes_rascunhos WHERE id = ?')->execute([$rascunhoId]);
        }
        flash('success', 'Operação #' . $operacaoId . ' gravada. Os títulos já estão em Contas a receber.');
        if ($estado['pagamento_cliente'] === 'abater' && ($falta = pagamentoClienteOperacao($pdo, $pdo->query('SELECT * FROM operacoes WHERE id = ' . (int) $operacaoId)->fetch())['falta']) > 0) {
            flash('warning', 'Os repasses em aberto não cobriram toda a diferença: ainda falta lançar ' . formatMoney($falta) . ' ao cliente (aqui na operação).');
        }
        // Boletos no Inter: só dos títulos que caem numa conta do Inter pronta e cujo tipo registra boleto.
        // A operação já está gravada: se o banco recusar algum, ele fica para registrar depois.
        if ($estado['registrar_boletos'] && usuarioTemPermissao('emitir_boleto') && ($contasProntas = array_column(contasInter($pdo), 'id'))) {
            $stmt = $pdo->prepare('SELECT * FROM contas_receber WHERE operacao_id = ? AND juros IS NOT NULL');
            $stmt->execute([$operacaoId]);
            $ids = array_column(array_filter($stmt->fetchAll(), fn ($t) => in_array((int) $t['conta_destino_id'], array_map('intval', $contasProntas), true) && !motivoNaoRegistrarBoleto($pdo, $t)), 'id');
            if ($ids) {
                @set_time_limit(300);
                [$registrados, , $falhas] = registrarBoletosLote($pdo, $ids);
                if ($registrados) {
                    flash('success', count($registrados) . ' boleto(s) registrado(s) no Inter.');
                }
                if ($falhas) {
                    flash('danger', count($falhas) . ' boleto(s) NÃO registrado(s) — veja o motivo de cada um na coluna Situação e registre pelo botão Receber/abrir título: ' . implode(' · ', $falhas));
                }
            }
        }
        redirect('/operacoes/ver.php?id=' . $operacaoId);
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $erros[] = $e->getMessage();
    }
}

$contasJs = array_map(fn ($c) => ['id' => (int) $c['id'], 'nome' => $c['nome'], 'boleto' => isset(contasQueEmitemBoleto($pdo)[$c['id']])], $pdo->query('SELECT id, nome FROM contas_bancarias WHERE ativo = 1 ORDER BY nome')->fetchAll());

$pageTitle = $rascunhoId ? 'Orçamento #' . $rascunhoId . ($estado['cliente_nome'] ? ' · ' . $estado['cliente_nome'] : '') : 'Nova operação de desconto';
if ($rascunhoId) {
    $pageAction = '<form method="post" class="d-inline" onsubmit="return confirm(\'Excluir este orçamento? Nada da operação foi lançado.\');"><input type="hidden" name="acao" value="excluir_rascunho"><input type="hidden" name="rascunho_id" value="' . $rascunhoId . '"><button class="btn btn-outline-danger"><i class="bi bi-trash"></i> Excluir orçamento</button></form>';
}
$pageBreadcrumb = 'Operações';
$activeMenu = 'operacao-nova';
require __DIR__ . '/../../includes/layout_header.php';
?>

<?php if ($erros): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($erros as $erro): ?><li><?= e($erro) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if (!$contasJs): ?>
    <div class="alert alert-warning">Cadastre suas contas bancárias primeiro para escolher onde cada título vai cair. <a href="/contas/form.php">Cadastrar conta</a></div>
<?php endif; ?>

<form method="post" id="form-operacao" autocomplete="off">
<?php if ($rascunhoId): ?><input type="hidden" name="rascunho_id" value="<?= (int) $rascunhoId ?>">
<div class="alert alert-info py-2 small"><i class="bi bi-floppy"></i> Orçamento salvo — ainda <strong>não é operação</strong>: nada foi lançado. Os repasses e o pagamento são conferidos de novo ao gravar.</div><?php endif; ?>
<div class="row g-4">
    <div class="col-xl-8">
        <div class="etapa">
            <div class="etapa-titulo"><span class="etapa-numero">1</span><div><div>Para quem é a operação?</div><div class="etapa-sub">Cliente e a taxa combinada</div></div></div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Cliente *</label>
                    <input type="text" name="cliente_nome" id="cliente_nome" class="form-control" data-busca-pessoa="cliente" autocomplete="off-busca" required placeholder="Digite o nome" value="<?= e($estado['cliente_nome']) ?>" <?= $estado['cliente_nome'] ? '' : 'autofocus' ?>>
                    <div class="small mt-1" id="cliente-info"></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Taxa (% ao mês) *</label>
                    <div class="input-group">
                        <input type="text" name="taxa" id="taxa" class="form-control" inputmode="decimal" required placeholder="2,0" value="<?= e($estado['taxa']) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                    <div class="form-text" id="taxa-origem"></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label">CPF/CNPJ <span class="text-muted small">(se novo)</span></label>
                    <input type="text" name="cliente_documento" class="form-control" inputmode="numeric" autocomplete="off-busca" value="<?= e($estado['cliente_documento']) ?>">
                </div>
            </div>
            <?php // Ajustes que quase nunca mudam ficam recolhidos, com o valor atual à mostra. ?>
            <details class="ajustes-operacao mt-3" <?= $estado['data_base'] !== date('Y-m-d') || (int) $estado['dias_compensacao'] > 0 || $estado['conta_padrao_id'] ? 'open' : '' ?>>
                <summary><i class="bi bi-sliders"></i> <span id="ajustes-resumo">Ajustes</span></summary>
                <div class="row g-3 mt-1">
                    <div class="col-md-4">
                        <label class="form-label">Data base do cálculo *</label>
                        <input type="date" name="data_base" id="data_base" class="form-control" required value="<?= e($estado['data_base']) ?>">
                        <div class="form-text">Títulos trazidos e repasses corrigidos até esta data.</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Dias de compensação</label>
                        <input type="number" name="dias_compensacao" id="dias_compensacao" class="form-control" min="0" max="30" value="<?= e($estado['dias_compensacao']) ?>">
                        <div class="form-text">Somados aos dias de cada título.</div>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">Conta onde os títulos vão cair</label>
                        <select name="conta_padrao_id" id="conta_padrao_id" class="form-select"><?= opcoesContas($pdo, idOuNull($estado['conta_padrao_id']), '— escolher em cada título —') ?></select>
                        <div class="form-text">Para os títulos novos.</div>
                    </div>
                </div>
            </details>
        </div>

        <div class="etapa">
            <div class="etapa-titulo"><span class="etapa-numero">2</span><div><div>Títulos que o cliente trouxe</div><div class="etapa-sub">Cheques, boletos, promissórias, depósitos</div></div>
                <button type="button" class="pilula ms-auto" id="btn-parcelas" title="Ex.: R$ 3.000 em 3x ou 30 60 90"><i class="bi bi-magic"></i> Lançar parcelas</button>
            </div>
            <?php // Cada título é um cartão montado pelo assets/js/operacao.js; clique no pagador para CPF, banco, nº e conta. ?>
            <div class="d-flex align-items-center gap-2 mb-2 px-1">
                <label class="form-check mb-0 small text-muted"><input type="checkbox" class="form-check-input" id="selecionar-titulos"> Selecionar todos</label>
                <span class="small text-muted ms-auto d-none d-md-inline">Clique no nome do pagador para editar · marque vários para alterar de uma vez</span>
            </div>
            <?php // Aparece com títulos marcados: troca pagador, conta ou tipo de todos de uma vez (assets/js/operacao.js). ?>
            <div class="lote-titulos" id="lote-titulos" hidden>
                <div class="lote-titulos-qtd"><strong id="lote-qtd">0</strong> selecionado(s)</div>
                <div class="lote-grupo">
                    <input type="text" id="lote-pagador" class="form-control form-control-sm" placeholder="Novo pagador" data-busca-pessoa="pagador" autocomplete="off-busca">
                    <input type="text" id="lote-documento" class="form-control form-control-sm" placeholder="CPF/CNPJ" inputmode="numeric" autocomplete="off-busca" style="max-width: 150px;">
                    <button type="button" class="btn btn-sm btn-dark" id="lote-aplicar-pagador">Trocar pagador</button>
                </div>
                <select id="lote-conta" class="form-select form-select-sm" style="max-width: 190px;">
                    <option value="">Cai na conta...</option>
                    <?php foreach ($contasJs as $cj): ?><option value="<?= (int) $cj['id'] ?>"><?= e($cj['nome']) ?></option><?php endforeach; ?>
                    <option value="nenhuma">— sem conta —</option>
                </select>
                <select id="lote-tipo" class="form-select form-select-sm" style="max-width: 150px;">
                    <option value="">Tipo...</option>
                    <?php foreach (tiposTitulo() as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-outline-danger" id="lote-remover"><i class="bi bi-trash3"></i></button>
                <button type="button" class="btn-icone ms-auto" id="lote-limpar" title="Desmarcar"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="lista-titulos" id="tabela-titulos"></div>
            <button type="button" class="titulo-novo" id="btn-add-titulo"><i class="bi bi-plus-lg"></i> Adicionar título <span class="text-muted small ms-2">ou <kbd>Enter</kbd> no valor</span></button>
            <div class="titulos-totais">
                <div><span>Total dos títulos</span><strong id="tot-bruto">R$ 0,00</strong></div>
                <div><span>Juros / deságio</span><strong id="tot-juros" class="valor-positivo">R$ 0,00</strong></div>
                <div class="destaque"><span>Líquido</span><strong id="tot-liquido">R$ 0,00</strong></div>
            </div>
        </div>

        <div class="etapa">
            <div class="etapa-titulo"><span class="etapa-numero">3</span><div><div>Descontar repasses?</div><div class="etapa-sub">Marque o que esta operação quita. Nada marcado = o cliente recebe o líquido todo.</div></div>
                <button type="button" class="pilula ms-auto" id="btn-marcar-todos"><i class="bi bi-check2-all"></i> Marcar todos</button>
            </div>
            <div class="etapa-tabela">
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle tabela-titulos">
                        <thead><tr><th style="width: 34px;"></th><th>Data</th><th>Descrição</th><th>Saiu de</th><th class="text-end">Em aberto</th><th style="width: 150px;">Usar nesta operação</th><th class="text-end">Dias</th><th class="text-end">Juros</th><th class="text-end">Corrigido</th></tr></thead>
                        <tbody id="corpo-adiantamentos">
                            <tr><td colspan="9" class="text-center text-muted py-3">Escolha o cliente para ver os repasses dele em aberto.</td></tr>
                        </tbody>
                        <tfoot><tr class="fw-semibold">
                            <td colspan="5" class="text-end">Marcados</td>
                            <td class="calc" id="tot-adiant">R$ 0,00</td>
                            <td></td>
                            <td class="calc text-end" id="tot-adiant-juros">R$ 0,00</td>
                            <td class="calc text-end" id="tot-adiant-corrigido">R$ 0,00</td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>
            <details class="mt-2" id="novo-adiantamento">
                <summary class="small fw-semibold">+ Lançar um repasse que ainda não está no sistema</summary>
                <div class="row g-2 mt-1 align-items-end">
                    <div class="col-md-2"><label class="form-label small">Data</label><input type="date" id="na-data" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-2"><label class="form-label small">Valor (R$)</label><input type="text" id="na-valor" class="form-control form-control-sm" data-moeda inputmode="decimal"></div>
                    <div class="col-md-3"><label class="form-label small">Saiu da conta</label><select id="na-conta" class="form-select form-select-sm"><?= opcoesContaSaida($pdo) ?></select></div>
                    <div class="col-md-3"><label class="form-label small">Descrição</label><input type="text" id="na-descricao" class="form-control form-control-sm" maxlength="200"></div>
                    <div class="col-md-2"><button type="button" class="btn btn-sm btn-outline-secondary w-100" id="na-salvar"><i class="bi bi-plus-lg"></i> Lançar e marcar</button></div>
                    <div class="col-12 small text-danger" id="na-erro"></div>
                </div>
            </details>
        </div>

        <div class="etapa">
            <label class="form-label">Observação <span class="text-muted">(opcional)</span></label>
            <textarea name="observacao" class="form-control" rows="2"><?= e($estado['observacao']) ?></textarea>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card resumo-operacao">
            <div class="card-body">
                <div class="resumo-destaque">
                    <div class="kpi-rotulo" id="r-saldo-rotulo">Pagar ao cliente</div>
                    <div class="saldo-final" id="r-saldo">R$ 0,00</div>
                    <div class="small text-muted" id="r-saldo-ajuda"></div>
                    <div class="resumo-lucro">Seu lucro <span id="r-lucro" class="fw-semibold valor-positivo">R$ 0,00</span></div>
                </div>
                <div class="linha"><span>Valor dos títulos</span><span id="r-bruto">R$ 0,00</span></div>
                <div class="linha"><span>(−) Juros / deságio</span><span id="r-juros" class="valor-positivo">R$ 0,00</span></div>
                <div class="linha total"><span>Líquido dos títulos</span><span id="r-liquido">R$ 0,00</span></div>

                <div class="linha mt-2"><span>Repasses</span><span id="r-adiant">R$ 0,00</span></div>
                <div class="linha"><span>(+) Juros dos repasses</span><span id="r-adiant-juros" class="valor-positivo">R$ 0,00</span></div>
                <div class="linha total"><span>Repasses corrigidos</span><span id="r-adiant-corrigido">R$ 0,00</span></div>


                <div id="bloco-pagar" class="mt-3 pt-3 border-top">
                    <div class="small fw-semibold mb-1">O cliente:</div>
                    <div class="form-check">
                        <input type="radio" class="form-check-input" name="pagamento_cliente" id="pagamento-pago" value="pago" <?= $estado['pagamento_cliente'] === 'pago' ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="pagamento-pago">Já foi pago (sai da conta agora)</label>
                    </div>
                    <div class="form-check">
                        <input type="radio" class="form-check-input" name="pagamento_cliente" id="pagamento-agendado" value="agendado" <?= $estado['pagamento_cliente'] === 'agendado' ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="pagamento-agendado">Agendar para pagar depois (vira conta a pagar)</label>
                    </div>
                    <div class="form-check" id="opcao-abater" style="display: none;">
                        <input type="radio" class="form-check-input" name="pagamento_cliente" id="pagamento-abater" value="abater" <?= $estado['pagamento_cliente'] === 'abater' ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="pagamento-abater">Abater do que ele me deve (repasses em aberto não marcados)</label>
                    </div>
                    <div id="bloco-abater" class="mt-2 p-2 rounded bg-body-tertiary small" style="display: none;"></div>
                    <div id="bloco-pagar-campos">
                    <label class="form-label small mt-2 mb-0" for="data_pagamento_cliente" id="rotulo-data-pagamento">Pago em</label>
                    <input type="date" name="data_pagamento_cliente" id="data_pagamento_cliente" class="form-control form-control-sm" value="<?= e($estado['data_pagamento_cliente']) ?>">
                    <select name="conta_pagamento_id" id="conta_pagamento_id" class="form-select form-select-sm mt-2"><?= opcoesContas($pdo, idOuNull($estado['conta_pagamento_id']), 'Sai de qual conta?') ?></select>
                    <div id="bloco-valor-pago">
                        <label class="form-label small mt-2 mb-0" for="valor_pago_cliente" id="rotulo-valor-pago">Valor pago <span class="text-muted">(se pagou diferente)</span></label>
                        <input type="text" name="valor_pago_cliente" id="valor_pago_cliente" class="form-control form-control-sm text-end" data-moeda inputmode="decimal" value="<?= e($estado['valor_pago_cliente']) ?>">
                        <?php // Pagou uma parte por outra(s) conta(s) (assets/js/operacao.js monta as linhas). ?>
                        <div id="pagamentos-extra"></div>
                        <button type="button" class="btn btn-link btn-sm p-0 mt-1" id="btn-pagamento-extra"><i class="bi bi-plus-lg"></i> Pagar parte por outra conta</button>
                        <div id="bloco-a-mais" class="mt-2 p-2 rounded bg-body-tertiary small" style="display: none;">
                            Pagou <strong id="r-a-mais">R$ 0,00</strong> a mais: esse valor vira um <strong>repasse em aberto</strong> do cliente (sai da conta principal) e entra para descontar na próxima operação.
                            <button type="button" class="btn btn-sm btn-outline-secondary w-100 mt-2" id="btn-perdoar-repasse" style="display: none;">
                                <i class="bi bi-magic"></i> Não: abater <span id="r-a-mais-2">R$ 0,00</span> a menos do repasse marcado e dar o resto dele como quitado</button>
                        </div>
                        <div id="bloco-resto" class="mt-2 p-2 rounded bg-body-tertiary" style="display: none;">
                            <div class="small fw-semibold mb-1">Faltam <span id="r-resto">R$ 0,00</span>:</div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="resto_cliente" id="resto-desconto" value="desconto" <?= $estado['resto_cliente'] !== 'agendar' ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="resto-desconto">Arredondamento: fica para mim (entra no lucro)</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" class="form-check-input" name="resto_cliente" id="resto-agendar" value="agendar" <?= $estado['resto_cliente'] === 'agendar' ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="resto-agendar">Ainda devo ao cliente: pagar em</label>
                            </div>
                            <input type="date" name="vencimento_resto_cliente" id="vencimento_resto_cliente" class="form-control form-control-sm mt-1" value="<?= e($estado['vencimento_resto_cliente']) ?>">
                        </div>
                    </div>
                    </div>
                </div>

                <div id="bloco-residual" class="mt-3 pt-3 border-top">
                    <div class="small fw-semibold mb-1">O residual vira:</div>
                    <div class="form-check">
                        <input type="radio" class="form-check-input" name="residual_modo" id="residual-receber" value="receber" <?= $estado['residual_modo'] === 'receber' ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="residual-receber">Conta a receber do cliente, vencendo em</label>
                    </div>
                    <input type="date" name="residual_vencimento" id="residual_vencimento" class="form-control form-control-sm my-1" value="<?= e($estado['residual_vencimento']) ?>">
                    <div class="form-check">
                        <input type="radio" class="form-check-input" name="residual_modo" id="residual-adiant" value="adiantamento" <?= $estado['residual_modo'] === 'adiantamento' ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="residual-adiant">Saldo devedor para puxar na próxima operação (continua corrigindo pela taxa)</label>
                    </div>
                </div>


                <div id="bloco-limite" class="mt-2 small"></div>

                <?php $contasBoletoOp = usuarioTemPermissao('emitir_boleto') ? contasInter($pdo) : []; ?>
                <?php if ($contasBoletoOp): $boletoPadrao = $estado['registrar_boletos'] ?? (bool) array_filter(array_column($contasBoletoOp, 'inter_boleto_automatico')); ?>
                <label class="opcao-boletos mt-3">
                    <input type="checkbox" class="form-check-input" name="registrar_boletos" value="1" <?= $boletoPadrao ? 'checked' : '' ?>>
                    <span><strong>Registrar os boletos no Inter ao gravar</strong>
                        <span class="d-block small text-muted">Títulos de tipo boleto que caem em <?= e(implode(' ou ', array_column($contasBoletoOp, 'nome'))) ?>. O pagador precisa de cadastro completo (CPF/CNPJ e endereço).</span></span>
                </label>
                <?php endif; ?>
                <button type="submit" class="btn btn-brand btn-lg w-100 mt-3"><i class="bi bi-check-lg"></i> Gravar operação</button>
                <button type="submit" name="salvar_rascunho" value="1" formnovalidate class="btn btn-outline-secondary w-100 mt-2"><i class="bi bi-floppy"></i> <?= $rascunhoId ? 'Atualizar orçamento' : 'Salvar como orçamento' ?></button>
                <div class="form-text text-center">Até gravar, a tela funciona como simulador. O orçamento guarda o que foi digitado sem lançar nada.</div>
            </div>
        </div>
    </div>
</div>
</form>

<?php // Calcular parcelas: divide um total em N títulos ou acha o valor de cada um para os líquidos somarem o desejado (assets/js/operacao.js). ?>
<div class="modal fade" id="modal-parcelas" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-magic"></i> Lançar parcelas</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="painel-parcelas">
                <div class="btn-group w-100 mb-3" role="group">
                    <input type="radio" class="btn-check" name="parc-modo" id="parc-modo-total" value="total" checked><label class="btn btn-outline-secondary" for="parc-modo-total">Dividir o total dos títulos</label>
                    <input type="radio" class="btn-check" name="parc-modo" id="parc-modo-liquido" value="liquido"><label class="btn btn-outline-secondary" for="parc-modo-liquido">Calcular pelo líquido desejado</label>
                </div>
                <p class="small text-muted" id="parc-explica"></p>
                <div class="row g-3">
                    <div class="col-md-8"><label class="form-label">Pagador dos títulos</label>
                        <input type="text" class="form-control" id="parc-pagador" data-busca-pessoa="pagador" autocomplete="off-busca" placeholder="em branco = cheque do próprio cliente"></div>
                    <div class="col-md-4"><label class="form-label">CPF/CNPJ</label>
                        <input type="text" class="form-control" id="parc-documento" inputmode="numeric" autocomplete="off-busca"></div>
                    <div class="col-md-5"><label class="form-label" id="parc-alvo-rotulo">Valor total (R$)</label><input type="text" class="form-control" id="parc-alvo" data-moeda inputmode="decimal"><div class="form-text" id="parc-alvo-ajuda"></div></div>
                    <div class="col-md-3"><label class="form-label">Condição</label><input type="text" class="form-control" id="parc-condicao" value="3x" placeholder="3x ou 30 60 90" autocomplete="off">
                        <div class="form-text"><code>3x</code> = mensal · <code>30 60 90</code> = dias da data base</div></div>
                    <div class="col-md-4" id="bloco-parc-venc"><label class="form-label">1º vencimento</label><input type="date" class="form-control" id="parc-venc"></div>
                    <div class="col-md-4"><label class="form-label">Nº do documento</label>
                        <input type="text" class="form-control" id="parc-numero" maxlength="12" placeholder="nº do pedido" autocomplete="off">
                        <div class="form-text">O banco exige no boleto. Em 3x: 1234-1, 1234-2, 1234-3.</div></div>
                    <div class="col-md-4"><label class="form-label">Tipo</label>
                        <select class="form-select" id="parc-tipo"><?php foreach (tiposTitulo() as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-4" id="bloco-parc-arred"><label class="form-label">Arredondar para cima</label>
                        <select class="form-select" id="parc-arred"><option value="0.01">Centavos</option><option value="1">R$ 1</option><option value="10">R$ 10</option></select></div>
                </div>
                <div class="form-check mt-3 d-none" id="bloco-parc-substituir">
                    <input class="form-check-input" type="checkbox" id="parc-substituir">
                    <label class="form-check-label small" for="parc-substituir" id="parc-substitui"></label>
                </div>
                <div class="mt-3 p-2 rounded bg-body-tertiary small" id="parc-previa"></div>
                <div class="small text-muted mt-2" id="parc-vencs"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-brand" id="parc-gerar"><i class="bi bi-check-lg"></i> Gerar títulos</button>
            </div>
        </div>
    </div>
</div>

<?= buscaPessoas($pdo) ?>

<script>
window.OPERACAO = <?= json_encode([
    'estado' => $estado,
    'contas' => $contasJs,
    'tipos' => tiposTitulo(),
    'tiposBoleto' => tiposComBoleto($pdo), // trava: estes tipos só caem em conta que emite boleto
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= e(assetUrl('/assets/js/operacao.js')) ?>" defer></script>
<script>
// Texto do "Ajustes" recolhido: mostra a data base, a compensação e a conta atuais.
(function () {
    const base = document.getElementById('data_base'), comp = document.getElementById('dias_compensacao'), conta = document.getElementById('conta_padrao_id');
    function resumir() {
        const partes = ['Data base ' + (base.value ? base.value.split('-').reverse().join('/') : '—')];
        partes.push((parseInt(comp.value, 10) || 0) + ' dia(s) de compensação');
        partes.push(conta.value ? 'cai em ' + conta.options[conta.selectedIndex].text : 'conta em cada título');
        document.getElementById('ajustes-resumo').textContent = partes.join(' · ');
    }
    [base, comp, conta].forEach((el) => { el.addEventListener('input', resumir); el.addEventListener('change', resumir); });
    resumir();
})();
</script>

<?php // Gravando: cobre a tela com o aviso (registrar boletos no Inter leva alguns segundos por boleto). ?>
<div id="gravando-operacao" class="position-fixed top-0 start-0 w-100 h-100 d-none align-items-center justify-content-center" style="z-index: 2000; background: rgba(255,255,255,.85);">
    <div class="text-center p-4 rounded-4 shadow bg-body" style="max-width: 420px;">
        <div class="spinner-border text-success mb-3" role="status"></div>
        <div class="fw-semibold fs-5" id="gravando-titulo">Gravando a operação...</div>
        <div class="small text-muted mt-1" id="gravando-detalhe">Não feche nem atualize a página.</div>
    </div>
</div>
<script>
document.getElementById('form-operacao').addEventListener('submit', (ev) => {
    if (ev.defaultPrevented || ev.submitter?.name === 'salvar_rascunho') return;
    const boletos = document.querySelector('input[name=registrar_boletos]')?.checked;
    const qtd = [...document.querySelectorAll('[data-campo=tipo]')].filter((s) => (window.OPERACAO.tiposBoleto || []).includes(s.value)).length;
    if (boletos && qtd) {
        document.getElementById('gravando-titulo').textContent = 'Gravando a operação e registrando ' + qtd + ' boleto(s) no Inter...';
        document.getElementById('gravando-detalhe').textContent = 'Leva alguns segundos por boleto. Não feche nem atualize a página; no fim aparece o que foi registrado e o que deu erro.';
    }
    const aviso = document.getElementById('gravando-operacao');
    aviso.classList.remove('d-none'); aviso.classList.add('d-flex');
    ev.submitter && (ev.submitter.disabled = true);
});
// Voltou pelo "Voltar" do navegador: a página volta da memória com o aviso aberto.
window.addEventListener('pageshow', () => {
    const aviso = document.getElementById('gravando-operacao');
    aviso.classList.add('d-none'); aviso.classList.remove('d-flex');
    document.querySelectorAll('#form-operacao button[type=submit]').forEach((bt) => (bt.disabled = false));
});
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

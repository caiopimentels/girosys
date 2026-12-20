<?php
// Título a receber: ver, receber, marcar devolvido, estornar, editar e excluir.
// Abre também dentro do modal das listas (?modal=1).
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

function carregarTitulo(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT r.*, e.nome AS emitente_nome, e.documento AS emitente_documento, cl.nome AS cliente_nome,
                cd.nome AS conta_destino_nome, cr.nome AS conta_recebimento_nome, cat.nome AS categoria_nome
         FROM contas_receber r
         LEFT JOIN pessoas e ON e.id = r.emitente_id
         LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         LEFT JOIN contas_bancarias cd ON cd.id = r.conta_destino_id
         LEFT JOIN contas_bancarias cr ON cr.id = r.conta_recebimento_id
         LEFT JOIN categorias cat ON cat.id = r.categoria_id
         WHERE r.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

$t = carregarTitulo($pdo, $id);
if (!$t) {
    flash('danger', 'Título não encontrado.');
    redirecionarAposAcao('/receber/listar.php');
}
$ehResidual = $t['operacao_id'] && $t['juros'] === null;
$podeMexer = in_array($t['status'], ['pendente', 'devolvido', 'cancelado'], true);
// Recebido ou que já voltou devolvido fica no histórico do pagador: não sai.
$podeExcluir = $podeMexer && (!$t['vezes_devolvido'] || $t['status'] === 'cancelado');

// Como o título aparece na auditoria.
$rotuloTitulo = 'título #' . $id . ' (' . tipoTituloLabel($t['tipo']) . ' ' . formatMoney($t['valor']) . ', vence ' . formatDate($t['data_vencimento'])
    . ($t['emitente_nome'] ? ', pagador ' . $t['emitente_nome'] : '') . ($t['cliente_nome'] ? ', cliente ' . $t['cliente_nome'] : '') . ')';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    if (in_array($acao, ['receber', 'devolver', 'estornar', 'devolver_cliente', 'desfazer_cliente'], true)) {
        exigirPermissaoAcao('baixar_receber', 'Seu perfil não pode dar baixa nem estornar recebimentos.');
    } elseif ($acao === 'prorrogar') {
        exigirPermissaoAcao('baixar_receber', 'Seu perfil não pode prorrogar títulos.');
        if (isset($_POST['emitir_novo'])) {
            exigirPermissaoAcao('emitir_boleto', 'Seu perfil não pode emitir nem cancelar boletos.');
        }
    } elseif (in_array($acao, ['emitir_boleto', 'cancelar_boleto', 'vincular_boleto'], true)) {
        exigirPermissaoAcao('emitir_boleto', 'Seu perfil não pode emitir nem cancelar boletos.');
    }
    $pdo->beginTransaction();
    try {
        if ($acao === 'receber' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
            $data = dataInput('data') ?? throw new InvalidArgumentException('Informe a data do recebimento.');
            $valor = decimalInput('valor');
            $conta = idOuNull($_POST['conta_id'] ?? null) ?? throw new InvalidArgumentException('Escolha a conta onde o dinheiro entrou.');
            if ($valor <= 0) {
                throw new InvalidArgumentException('Informe o valor recebido.');
            }
            // Recebeu menos que o atualizado na data: a diferença segue a escolha da tela.
            $diferenca = round(atualizacaoReceber($pdo, $t, $data)['total'] - $valor, 2);
            $modo = in_array($_POST['diferenca_modo'] ?? '', ['baixar', 'aberto', 'pagador', 'cliente'], true) ? $_POST['diferenca_modo'] : 'baixar';
            $nota = tratarDiferencaRecebimento($pdo, $t, $data, $diferenca, $modo, dataInput('diferenca_vencimento'));
            baixarReceber($pdo, $t, $data, $valor, $conta);
            registrarAtividade('contas_receber', 'baixa', 'Recebido ' . formatMoney($valor) . ' em ' . formatDate($data) . ' do ' . $rotuloTitulo . ($diferenca > 0.004 ? ' · diferença ' . formatMoney($diferenca) . ' (' . $modo . ')' : ''));
            flash('success', 'Recebimento de ' . formatMoney($valor) . ' lançado na conta.' . $nota);
        } elseif ($acao === 'devolver' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
            devolverReceber($pdo, $t, dataInput('data') ?? date('Y-m-d'), input('motivo'));
            registrarAtividade('contas_receber', 'devolucao', 'Marcado como devolvido (' . (input('motivo') ?: 'sem motivo') . '): ' . $rotuloTitulo);
            flash('warning', 'Título marcado como devolvido. Fica no histórico do pagador.');
        } elseif ($acao === 'estornar' && $t['status'] === 'recebido') {
            estornarReceber($pdo, $t);
            registrarAtividade('contas_receber', 'estorno', 'Recebimento estornado (' . formatMoney($t['valor_recebido']) . ' de ' . formatDate($t['data_recebimento']) . '): ' . $rotuloTitulo);
            flash('success', 'Recebimento estornado (saiu do extrato da conta).');
        } elseif ($acao === 'emitir_boleto') {
            $contaBoleto = contaBancaria($pdo, (int) ($_POST['boleto_conta_id'] ?? 0));
            if (!$contaBoleto || pendenciasInter($contaBoleto)) {
                throw new InvalidArgumentException('Escolha uma conta com a integração do Inter configurada.');
            }
            $pdo->commit(); // a emissão grava por conta própria (a chamada ao banco não pode ser desfeita)
            emitirBoletoInter($pdo, $t, $contaBoleto);
            registrarAtividade('boletos', 'emissao_boleto', 'Boleto emitido no ' . $contaBoleto['nome'] . ' para o ' . $rotuloTitulo);
            flash('success', 'Boleto emitido no Banco Inter.');
            redirecionarAposAcao('/receber/baixar.php?id=' . $id);
        } elseif ($acao === 'vincular_boleto') {
            $contaBoleto = contaBancaria($pdo, (int) ($_POST['boleto_conta_id'] ?? 0));
            if (!$contaBoleto || pendenciasInter($contaBoleto)) {
                throw new InvalidArgumentException('Escolha uma conta com a integração do Inter configurada.');
            }
            $pdo->commit();
            $situacao = vincularBoletoInter($pdo, $t, $contaBoleto, input('nosso_numero'));
            registrarAtividade('boletos', 'vinculo_boleto', 'Boleto já emitido no ' . $contaBoleto['nome'] . ' ligado ao ' . $rotuloTitulo . ' (' . rotuloSituacaoBoleto($situacao) . ')');
            flash('success', 'Boleto do Inter ligado ao título · ' . rotuloSituacaoBoleto($situacao) . ($situacao === 'RECEBIDO' ? ' — já estava pago, baixa lançada.' : '. Agora ele baixa sozinho quando for pago.'));
            redirecionarAposAcao('/receber/baixar.php?id=' . $id);
        } elseif ($acao === 'consultar_boleto') {
            $pdo->commit();
            $situacao = consultarBoletoInter($pdo, $id);
            registrarAtividade('boletos', 'consulta_boleto', 'Boleto consultado (' . rotuloSituacaoBoleto($situacao) . '): ' . $rotuloTitulo);
            flash('success', 'Situação no Inter: ' . rotuloSituacaoBoleto($situacao) . ($situacao === 'RECEBIDO' ? ' — baixa lançada.' : '.'));
            redirecionarAposAcao('/receber/baixar.php?id=' . $id);
        } elseif ($acao === 'cancelar_boleto') {
            $pdo->commit();
            cancelarBoletoInter($pdo, $t, input('motivo'));
            registrarAtividade('boletos', 'cancelamento_boleto', 'Boleto cancelado no banco (' . (input('motivo') ?: 'sem motivo') . '): ' . $rotuloTitulo);
            flash('success', 'Boleto cancelado no Inter.');
            redirecionarAposAcao('/receber/baixar.php?id=' . $id);
        } elseif ($acao === 'prorrogar' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
            // Novo título com o novo vencimento (o antigo fica "renegociado" no histórico).
            $novoVenc = dataInput('novo_vencimento') ?? throw new InvalidArgumentException('Informe o novo vencimento.');
            $encargos = isset($_POST['sem_juros']) ? 0.0 : decimalInput('encargos');
            [$novoId, $renegId] = prorrogarTitulo($pdo, $t, $novoVenc, $encargos);
            $novoValor = round((float) $t['valor'] + max(0, $encargos), 2);
            registrarAtividade('contas_receber', 'renegociacao', 'Prorrogado o ' . $rotuloTitulo . ' para ' . formatDate($novoVenc) . ': novo título #' . $novoId . ' de ' . formatMoney($novoValor)
                . ($encargos > 0 ? ' (' . formatMoney($encargos) . ' de juros/multa)' : ' (sem juros)') . ' · renegociação #' . $renegId);
            $pdo->commit();

            // Banco: cancela o boleto antigo que ainda vale e emite o novo (chamadas fora da transação).
            $notas = [];
            $boletoVivo = $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true);
            if ($boletoVivo) {
                try {
                    cancelarBoletoInter($pdo, $t, 'Prorrogado: novo boleto emitido');
                    registrarAtividade('boletos', 'cancelamento_boleto', 'Boleto cancelado no banco (prorrogado para o título #' . $novoId . '): ' . $rotuloTitulo);
                    $notas[] = 'Boleto antigo cancelado no Inter.';
                } catch (Throwable $e) {
                    $notas[] = 'Não consegui cancelar o boleto antigo no Inter (' . $e->getMessage() . ') — cancele lá para o pagador não pagar o antigo.';
                }
            } elseif (!$t['boleto_codigo'] && $t['boleto_nosso_numero']) {
                $notas[] = 'O boleto antigo (nosso nº ' . $t['boleto_nosso_numero'] . ') foi emitido fora do sistema: se ainda vale, cancele no banco.';
            }
            if (isset($_POST['emitir_novo'])) {
                try {
                    [$ok, $pulados, $falhas] = registrarBoletosLote($pdo, [$novoId], idOuNull($_POST['boleto_conta_id'] ?? null));
                    $notas[] = $ok ? 'Novo boleto emitido no Inter.' : 'O novo boleto não foi emitido: ' . implode('; ', array_map(fn ($x) => preg_replace('/^[^:]*: /', '', $x), array_merge($pulados, $falhas))) . '.';
                } catch (Throwable $e) {
                    $notas[] = 'O novo boleto não foi emitido: ' . $e->getMessage();
                }
            }
            flash('success', 'Prorrogado para ' . formatDate($novoVenc) . ': novo título de ' . formatMoney($novoValor) . '. ' . implode(' ', $notas));
            redirecionarAposAcao('/receber/baixar.php?id=' . $novoId);
        } elseif ($acao === 'devolver_cliente' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
            transferirParaCliente($pdo, $t, dataInput('data') ?? date('Y-m-d'), decimalInput('valor'));
            registrarAtividade('contas_receber', 'devolucao', 'Devolvido para o cliente (vira repasse de ' . formatMoney(decimalInput('valor')) . '): ' . $rotuloTitulo);
            $pdo->commit();

            // Quem cobra agora é o cliente: o boleto no banco tem que sair, senão o pagador ainda paga a mim.
            $nota = '';
            $boletoVivo = $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true);
            if ($boletoVivo && isset($_POST['cancelar_boleto']) && usuarioTemPermissao('emitir_boleto')) {
                try {
                    cancelarBoletoInter($pdo, $t, 'Devolvido ao cliente');
                    registrarAtividade('boletos', 'cancelamento_boleto', 'Boleto baixado no banco (título devolvido ao cliente): ' . $rotuloTitulo);
                    $nota = ' Boleto baixado no Inter.';
                } catch (Throwable $e) {
                    $nota = ' Não consegui baixar o boleto no Inter (' . $e->getMessage() . '): baixe lá para o pagador não pagar a você.';
                }
            } elseif ($boletoVivo) {
                $nota = ' O boleto continua valendo no Inter: baixe lá se o pagador não deve mais pagar a você.';
            } elseif (!$t['boleto_codigo'] && $t['boleto_nosso_numero']) {
                $nota = ' O boleto (nosso nº ' . $t['boleto_nosso_numero'] . ') foi emitido fora do sistema: baixe no banco.';
            }
            flash($nota && !str_contains($nota, 'baixado no Inter') ? 'warning' : 'success', 'Devolvido para ' . $t['cliente_nome'] . ': saiu do contas a receber e virou um repasse em aberto dele.' . $nota);
            redirecionarAposAcao('/receber/baixar.php?id=' . $id);
        } elseif ($acao === 'desfazer_cliente' && $t['status'] === 'transferido') {
            desfazerTransferencia($pdo, $t);
            registrarAtividade('contas_receber', 'estorno', 'Desfeita a devolução para o cliente: ' . $rotuloTitulo);
            flash('success', 'Desfeito: o título voltou para o contas a receber e o repasse saiu.');
        } elseif ($acao === 'reabrir' && $t['status'] === 'cancelado') {
            $pdo->prepare("UPDATE contas_receber SET status = 'pendente' WHERE id = ?")->execute([$id]);
            registrarAtividade('contas_receber', 'reabertura', 'Lançamento reaberto: ' . $rotuloTitulo);
            flash('success', 'Lançamento reaberto.');
        } elseif ($acao === 'alterar' && $podeMexer) {
            $venc = dataInput('data_vencimento') ?? throw new InvalidArgumentException('Vencimento inválido.');
            $valor = decimalInput('valor');
            if ($valor <= 0) {
                throw new InvalidArgumentException('Informe o valor.');
            }
            $tipo = array_key_exists(input('tipo'), tiposParaCampo($t['tipo'])) ? input('tipo') : $t['tipo'];
            // Trava: boleto só em conta que emite boleto (vale só se mudou o tipo ou a conta; boleto já registrado fica onde está).
            if (($tipo !== $t['tipo'] || idOuNull($_POST['conta_destino_id'] ?? null) !== idOuNull($t['conta_destino_id'])) && ($erroConta = erroContaBoleto($pdo, $tipo, $_POST['conta_destino_id'] ?? null))) {
                throw new InvalidArgumentException($erroConta);
            }
            $pagadorId = input('pagador_nome') !== '' ? obterOuCriarPessoa($pdo, input('pagador_nome'), input('pagador_documento'), 'pagador') : $t['emitente_id'];
            $pdo->prepare(
                'UPDATE contas_receber SET tipo = ?, emitente_id = ?, valor = ?, data_vencimento = ?, conta_destino_id = ?, banco_titulo = ?, agencia_titulo = ?, numero_titulo = ?, descricao = ?, observacao = ? WHERE id = ?'
            )->execute([$tipo, $pagadorId, $valor, $venc, idOuNull($_POST['conta_destino_id'] ?? null), input('banco_titulo') ?: null, mb_substr(input('agencia_titulo'), 0, 10) ?: null,
                input('numero_titulo') ?: null, input('descricao') ?: null, input('observacao') ?: null, $id]);
            if (!$t['boleto_codigo'] && array_key_exists('boleto_nosso_numero', $_POST)) {
                $nossoNumero = apenasDigitos(input('boleto_nosso_numero')) ?: null;
                if ($nossoNumero) {
                    $dup = $pdo->prepare("SELECT id FROM contas_receber WHERE boleto_nosso_numero = ? AND id <> ? AND status <> 'renegociado' LIMIT 1");
                    $dup->execute([$nossoNumero, $id]);
                    if ($outro = $dup->fetchColumn()) {
                        throw new InvalidArgumentException('O nosso número ' . $nossoNumero . ' já está no título #' . $outro . '.');
                    }
                }
                $pdo->prepare('UPDATE contas_receber SET boleto_nosso_numero = ? WHERE id = ?')->execute([$nossoNumero, $id]);
            }
            registrarAtividade('contas_receber', 'edicao', 'Alterado o ' . $rotuloTitulo . ': ' . descreverAlteracoes(
                ['tipo' => tipoTituloLabel($t['tipo']), 'pagador' => $t['emitente_nome'], 'valor' => formatMoney($t['valor']), 'vencimento' => formatDate($t['data_vencimento']), 'numero' => $t['numero_titulo'], 'nosso' => $t['boleto_nosso_numero'], 'descricao' => $t['descricao'], 'conta' => $t['conta_destino_id']],
                ['tipo' => tipoTituloLabel($tipo), 'pagador' => $pagadorId == $t['emitente_id'] ? $t['emitente_nome'] : input('pagador_nome'), 'valor' => formatMoney($valor), 'vencimento' => formatDate($venc), 'numero' => input('numero_titulo') ?: null, 'nosso' => $t['boleto_codigo'] ? $t['boleto_nosso_numero'] : (apenasDigitos(input('boleto_nosso_numero')) ?: null), 'descricao' => input('descricao') ?: null, 'conta' => idOuNull($_POST['conta_destino_id'] ?? null)],
                ['tipo' => 'Tipo', 'pagador' => 'Pagador', 'valor' => 'Valor', 'vencimento' => 'Vencimento', 'numero' => 'Nº', 'nosso' => 'Nosso número', 'descricao' => 'Descrição', 'conta' => 'Conta de destino']));
            $mudouCalculo = $t['operacao_id'] && !$ehResidual && ((float) $valor !== (float) $t['valor'] || $venc !== $t['data_vencimento']);
            if ($mudouCalculo) {
                recalcularTituloOperacao($pdo, $id);
                recalcularTotaisOperacao($pdo, (int) $t['operacao_id']);
            }
            flash('success', 'Título alterado.' . ($mudouCalculo ? ' Juros do título e totais da operação #' . $t['operacao_id'] . ' recalculados — a diferença já paga ao cliente não muda.' : ''));
        } elseif ($acao === 'excluir' && $podeExcluir) {
            if ($t['operacao_id'] && !$ehResidual) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM contas_receber WHERE operacao_id = ? AND juros IS NOT NULL');
                $stmt->execute([$t['operacao_id']]);
                if ((int) $stmt->fetchColumn() <= 1) {
                    throw new InvalidArgumentException('Este é o único título da operação #' . $t['operacao_id'] . '. Para tirar, exclua a operação inteira.');
                }
            }
            $pdo->prepare('DELETE FROM contas_receber WHERE id = ?')->execute([$id]);
            registrarAtividade('contas_receber', 'exclusao', 'Excluído o ' . $rotuloTitulo . ($t['operacao_id'] ? ' da operação #' . $t['operacao_id'] : ''));
            if ($t['operacao_id'] && !$ehResidual) {
                recalcularTotaisOperacao($pdo, (int) $t['operacao_id']);
            }
            $pdo->commit();
            flash('success', 'Título excluído.' . ($t['operacao_id'] && !$ehResidual ? ' Totais da operação #' . $t['operacao_id'] . ' recalculados.' : ''));
            redirecionarAposAcao('/receber/listar.php');
        } elseif ($acao === 'excluir') {
            throw new InvalidArgumentException('Título já recebido ou que já voltou devolvido não pode ser excluído (fica no histórico). Estorne o recebimento antes, se for o caso.');
        }
        $pdo->commit();
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('danger', $e->getMessage());
        redirecionarAposAcao('/receber/baixar.php?id=' . $id, true);
    }
    redirecionarAposAcao('/receber/baixar.php?id=' . $id);
}

$historico = $t['emitente_id'] ? historicoEmitente($pdo, (int) $t['emitente_id']) : null;
$atualizacao = atualizacaoReceber($pdo, $t);
$stmt = $pdo->prepare('SELECT * FROM contas_receber WHERE restante_de_id = ?');
$stmt->execute([$id]);
$restantes = $stmt->fetchAll();
$status = statusTelaReceber($t);

$pageTitle = ($ehResidual ? 'Residual' : tipoTituloLabel($t['tipo'])) . ' · vence ' . formatDate($t['data_vencimento']);
$pageBreadcrumb = 'Contas a receber' . ($t['operacao_id'] ? ' · operação #' . $t['operacao_id'] : '');
$activeMenu = 'receber';
$pageAction = '<a href="/receber/listar.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Voltar</a>'
    . ($t['operacao_id'] ? '<a href="/operacoes/ver.php?id=' . (int) $t['operacao_id'] . '" class="btn btn-outline-secondary">Operação #' . (int) $t['operacao_id'] . '</a>' : '');
require __DIR__ . '/../../includes/layout_header.php';
?>

<?php // Dois modos: ver (padrão) e editar (botão Editar ou ?editar=1) — editando, só o formulário aparece. ?>
<style>
    #detalhe-titulo:not(.editando) .so-editar, #detalhe-titulo.editando .so-ver { display: none !important; }
</style>
<script>
function modoEdicaoTitulo(editar) {
    const box = document.getElementById('detalhe-titulo');
    box.classList.toggle('editando', editar);
    if (editar) { box.querySelector('#editar-titulo [name=valor]').focus(); } else { box.querySelector('#editar-titulo form').reset(); }
}
</script>
<div style="max-width: 900px;" id="detalhe-titulo" class="<?= !empty($_GET['editar']) && $podeMexer ? 'editando' : '' ?>">
    <?php // Em cima: valor grande, situação e o menu com editar/excluir (no estilo do app do banco). ?>
    <?php [$corStatus, $textoStatus] = match ($status) {
        'pendente' => ['azul', $t['data_vencimento'] === date('Y-m-d') ? 'Vence hoje' : 'A receber'],
        'vencido' => ['amarelo', 'Vencido há ' . $atualizacao['dias'] . ' dia' . ($atualizacao['dias'] > 1 ? 's' : '')],
        'devolvido' => ['vermelho', 'Devolvido' . ($atualizacao['dias'] > 0 ? ' há ' . $atualizacao['dias'] . ' dia' . ($atualizacao['dias'] > 1 ? 's' : '') : '')],
        'recebido' => ['verde', 'Recebido'],
        'renegociado' => ['cinza', 'Renegociado'],
        'transferido' => ['cinza', 'Devolvido ao cliente'],
        default => ['cinza', 'Cancelado'],
    }; ?>
    <?php $diasTxt = fn (int $d) => $d . ' dia' . ($d > 1 ? 's' : ''); ?>
    <div class="titulo-hero tom-<?= $corStatus ?> so-ver">
        <div class="d-flex align-items-start gap-2">
            <span class="titulo-hero-tipo"><i class="bi <?= ['boleto' => 'bi-upc', 'cheque' => 'bi-pen', 'promissoria' => 'bi-file-earmark-text', 'deposito' => 'bi-arrow-down-circle'][$t['tipo']] ?? 'bi-receipt' ?>"></i>
                <?= e($ehResidual ? 'Residual' : tipoTituloLabel($t['tipo'])) ?><?= $t['numero_titulo'] ? ' · nº ' . e($t['numero_titulo']) : '' ?></span>
            <span class="status-pilula <?= $corStatus ?> ms-auto"><?= e($textoStatus) ?></span>
            <?php if ($podeMexer || $podeExcluir): ?>
            <div class="dropdown">
                <button type="button" class="menu-linha" data-bs-toggle="dropdown" title="Mais opções"><i class="bi bi-three-dots-vertical"></i></button>
                <div class="dropdown-menu dropdown-menu-end">
                    <?php if ($podeMexer): ?><button type="button" class="dropdown-item" onclick="modoEdicaoTitulo(true)"><i class="bi bi-pencil me-2"></i>Editar título</button><?php endif; ?>
                    <?php if (in_array($t['status'], ['pendente', 'devolvido'], true)): ?><button type="button" class="dropdown-item" onclick="abrirProrrogar()"><i class="bi bi-calendar-plus me-2"></i>Prorrogar / reemitir boleto</button><?php endif; ?>
                    <?php if ($t['operacao_id']): ?><a class="dropdown-item" href="/operacoes/ver.php?id=<?= (int) $t['operacao_id'] ?>"><i class="bi bi-calculator me-2"></i>Ver operação #<?= (int) $t['operacao_id'] ?></a><?php endif; ?>
                    <?php if ($podeExcluir): ?>
                        <div class="dropdown-divider"></div>
                        <form method="post" onsubmit="return confirm('Excluir este título?<?= $t['operacao_id'] && !$ehResidual ? ' Os totais da operação serão recalculados.' : '' ?>');"><input type="hidden" name="acao" value="excluir"><button class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i>Excluir</button></form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php $temAtualizacao = $atualizacao['dias'] > 0 && $atualizacao['total'] > $t['valor']; ?>
        <div class="titulo-hero-valor"><?= formatMoney($t['status'] === 'recebido' ? $t['valor_recebido'] : ($temAtualizacao ? $atualizacao['total'] : $t['valor'])) ?></div>
        <div class="titulo-hero-sub">
            <?php if ($t['status'] === 'recebido'): ?>
                Recebido em <?= formatDate($t['data_recebimento']) ?> · <?= e($t['conta_recebimento_nome']) ?><?= $t['acrescimo'] > 0 ? ' · inclui ' . formatMoney($t['acrescimo']) . ' de juros/multa' : '' ?>
            <?php elseif ($temAtualizacao): ?>
                Valor para receber hoje
            <?php else: ?>
                Vence em <?= formatDate($t['data_vencimento']) ?>
            <?php endif; ?>
        </div>
        <?php if ($temAtualizacao && $t['status'] !== 'recebido'): ?>
        <div class="titulo-hero-conta" id="memorial-calculo" data-origem="<?= e($atualizacao['origem']) ?>" title="<?= e($atualizacao['origem']) ?>">
            <div><span>Original</span><strong><?= formatMoney($t['valor']) ?></strong></div>
            <?php if ($atualizacao['multa'] > 0): ?><div><span>Multa</span><strong>+ <?= formatMoney($atualizacao['multa']) ?></strong></div><?php endif; ?>
            <?php if ($atualizacao['juros'] > 0): ?><div><span>Juros · <?= $diasTxt((int) $atualizacao['dias']) ?></span><strong>+ <?= formatMoney($atualizacao['juros']) ?></strong></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="so-editar d-flex align-items-center gap-2 mb-3">
        <span class="fw-semibold"><i class="bi bi-pencil"></i> Editando o título</span>
        <span class="status-pilula <?= $corStatus ?> ms-auto"><?= e($textoStatus) ?></span>
    </div>

    <div class="so-ver">
    <?php // Pagador em destaque, com a pontuação dele. ?>
    <?php if ($t['emitente_id']): ?>
    <a class="pessoa-cartao" href="/pessoas/form.php?id=<?= (int) $t['emitente_id'] ?>&tab=titulos">
        <span class="pessoa-avatar"><?= e(mb_strtoupper(mb_substr(trim($t['emitente_nome']), 0, 1))) ?></span>
        <div class="flex-grow-1 min-w-0">
            <div class="small text-muted">Pagador</div>
            <div class="fw-semibold text-truncate"><?= e($t['emitente_nome']) ?></div>
            <div class="small text-muted"><?= $t['emitente_documento'] ? e(documentoFormatado($t['emitente_documento'])) : 'sem CPF/CNPJ' ?>
                <?php if ($historico && $historico['total'] > 0): ?> · <?= $historico['total'] ?> título(s), <?= $historico['em_dia'] ?> em dia<?= $historico['com_atraso'] ? ', ' . $historico['com_atraso'] . ' com atraso' : '' ?><?= $historico['devolvidos'] ? ', ' . $historico['devolvidos'] . ' devolvido(s)' : '' ?><?php endif; ?></div>
        </div>
        <?php if ($historico && $historico['classificacao'] !== 'sem_historico'): $pts = (float) $historico['pontos']; ?>
        <div class="pontos-medidor" title="Pontuação de 0 a 100: começa em 100; perde por atraso e devolução, recupera pagando">
            <div class="pontos-numero"><?= formatarPontos($pts) ?><small> pts</small></div>
            <div class="pontos-barra"><span class="<?= $historico['classificacao'] ?>" style="width: <?= max(4, min(100, $pts)) ?>%"></span></div>
            <div class="pontos-rotulo"><?= e(classificacaoLabel($historico['classificacao'])[0]) ?></div>
        </div>
        <?php endif; ?>
    </a>
    <?php endif; ?>

    <div class="info-grade">
        <div><span>Vencimento</span><strong class="<?= $status === 'vencido' ? 'valor-negativo' : '' ?>"><?= formatDate($t['data_vencimento']) ?></strong></div>
        <div><span>Cai na conta</span><strong><?= e($t['conta_destino_nome'] ?? 'não definida') ?></strong></div>
        <div><span>Cliente</span><strong><?php if ($t['cliente_nome']): ?><a href="/pessoas/form.php?id=<?= (int) $t['cliente_id'] ?>" class="text-reset"><?= e($t['cliente_nome']) ?></a><?php else: ?>-<?php endif; ?></strong></div>
        <?php if ($t['boleto_nosso_numero']): ?><div><span>Nosso número</span><strong class="text-num"><?= e($t['boleto_nosso_numero']) ?></strong></div><?php endif; ?>
        <?php if ($t['banco_titulo'] || $t['agencia_titulo']): ?><div><span>Banco<?= $t['agencia_titulo'] ? ' / agência' : '' ?></span><strong><?= e(implode(' · ag ', array_filter([$t['banco_titulo'], $t['agencia_titulo']]))) ?></strong></div><?php endif; ?>
        <?php if ($t['descricao']): ?><div><span>Descrição</span><strong><?= e($t['descricao']) ?></strong></div><?php endif; ?>
        <?php if ($t['devolvido_em']): ?><div><span>Devolução</span><strong class="valor-negativo"><?= e($t['motivo_devolucao'] ?: formatDate($t['devolvido_em'])) ?></strong></div><?php endif; ?>
        <div><span>Lançado em</span><strong><?= formatDateTime($t['criado_em']) ?></strong></div>
        <?php if ($t['boleto_emitido_em']): ?><div><span>Boleto emitido em</span><strong><?= formatDate($t['boleto_emitido_em']) ?></strong></div><?php endif; ?>
        <?php if ($t['observacao']): ?><div class="largo"><span>Observação</span><strong class="fw-normal"><?= nl2br(e($t['observacao'])) ?></strong></div><?php endif; ?>
    </div>
    <div class="small mb-3">
        <?php if ($t['renegociado_em_id']): ?><div class="fw-semibold mt-1">Renegociado — substituído pelos títulos da <a href="/receber/renegociar.php?id=<?= (int) $t['renegociado_em_id'] ?>">renegociação #<?= (int) $t['renegociado_em_id'] ?></a></div><?php endif; ?>
        <?php if ($t['renegociacao_id']): ?><div class="mt-1">Veio da <a href="/receber/renegociar.php?id=<?= (int) $t['renegociacao_id'] ?>">renegociação #<?= (int) $t['renegociacao_id'] ?></a></div><?php endif; ?>
        <?php if ($t['status'] === 'transferido'): ?><div class="fw-semibold mt-1">Devolvido para o cliente em <?= formatDate($t['data_recebimento']) ?> · virou repasse de <?= formatMoney($t['valor_recebido']) ?> em aberto de <?= e($t['cliente_nome']) ?></div>
            <?php if ($t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true)): ?><div class="text-warning-emphasis small mt-1"><i class="bi bi-exclamation-triangle"></i> O boleto ainda vale no Inter: use "Cancelar boleto" abaixo para o pagador não pagar a você.</div><?php endif; ?><?php endif; ?>
        <?php if ($t['restante_de_id']): ?><div class="mt-1"><i class="bi bi-link-45deg"></i> Restante do <a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $t['restante_de_id'] ?>')">título #<?= (int) $t['restante_de_id'] ?></a></div><?php endif; ?>
        <?php foreach ($restantes as $rest): ?><div class="mt-1"><i class="bi bi-link-45deg"></i> Restante de <?= formatMoney($rest['valor']) ?> no <a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $rest['id'] ?>')">título #<?= (int) $rest['id'] ?></a> · <?= e(statusTelaReceber($rest) === 'recebido' ? 'recebido' : 'em aberto') ?></div><?php endforeach; ?>
    </div>

    <?php // Histórico: de onde veio o título e tudo o que aconteceu com ele (financeiro.php › historicoTitulo). ?>
    <?php $historicoTitulo = historicoTitulo($pdo, $t); ?>
    <details class="historico-titulo mb-3" <?= count($historicoTitulo) <= 4 ? 'open' : '' ?>>
        <summary><i class="bi bi-clock-history"></i> Histórico do título <span class="text-muted fw-normal">· <?= count($historicoTitulo) ?> registro(s)</span></summary>
        <ol class="linha-tempo">
            <?php foreach ($historicoTitulo as [$quando, $icone, $texto, $quem]): ?>
                <li><span class="linha-tempo-icone"><i class="bi <?= e($icone) ?>"></i></span>
                    <div><div class="small"><?= $texto ?></div>
                        <div class="text-muted" style="font-size: .74rem;"><?= formatDateTime($quando) ?><?= $quem ? ' · ' . e($quem) : '' ?></div></div></li>
            <?php endforeach; ?>
        </ol>
    </details>

    <?php if ($t['boleto_deposito'] && in_array($t['status'], ['pendente', 'devolvido'], true)): ?>
        <div class="alert alert-light border small"><i class="bi bi-collection"></i> Está no <strong>boleto de depósito nº <?= e($t['boleto_deposito']) ?></strong>: baixa junto com os outros títulos dele quando o pagamento aparecer no extrato do Inter. Para tirar, marque o título em Contas a receber › Boleto de depósito e salve em branco.</div>
    <?php endif; ?>
    <?php // Boleto pelo Banco Inter (com Pix): emitir, linha digitável, PDF, consultar, cancelar. ?>
    <?php $contasBoleto = contasInter($pdo); $temBoleto = $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO'], true); ?>
    <?php // Cheque e outros tipos que não registram boleto: sem a parte de boleto (a não ser que já tenha um). ?>
    <?php if ($temBoleto || ($contasBoleto && in_array($t['status'], ['pendente', 'devolvido'], true) && in_array($t['tipo'], tiposComBoleto($pdo), true))): ?>
    <div class="card mb-3"><div class="card-body">
        <div class="secao-titulo mb-2"><i class="bi bi-upc-scan"></i> Boleto
            <?php if ($t['boleto_codigo']): ?><span class="badge <?= $t['boleto_situacao'] === 'RECEBIDO' ? 'text-bg-success' : (in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO'], true) ? 'text-bg-secondary' : 'text-bg-info') ?> ms-2"><?= e(rotuloSituacaoBoleto($t['boleto_situacao'])) ?></span><?php endif; ?>
        </div>
        <?php if ($temBoleto): ?>
            <?php if ($t['boleto_linha_digitavel']): ?>
                <div class="small text-muted">Linha digitável</div>
                <div class="input-group input-group-sm mb-2"><input type="text" class="form-control text-num" readonly value="<?= e($t['boleto_linha_digitavel']) ?>" id="linha-digitavel">
                    <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('linha-digitavel').value); this.textContent = 'Copiado';">Copiar</button></div>
            <?php else: ?>
                <div class="small text-muted mb-2">O Inter ainda está registrando o boleto — clique em "Consultar no Inter" em instantes para ver a linha digitável.</div>
            <?php endif; ?>
            <?php if ($t['boleto_pix']): ?>
                <div class="small text-muted">Pix copia e cola</div>
                <div class="input-group input-group-sm mb-2"><input type="text" class="form-control" readonly value="<?= e($t['boleto_pix']) ?>" id="pix-copia">
                    <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard.writeText(document.getElementById('pix-copia').value); this.textContent = 'Copiado';">Copiar</button></div>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <?php if ($t['boleto_linha_digitavel']): ?><a href="/receber/boleto_pdf.php?id=<?= (int) $t['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="bi bi-file-earmark-pdf"></i> PDF do boleto</a><?php endif; ?>
                <form method="post" class="d-inline"><input type="hidden" name="acao" value="consultar_boleto"><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat"></i> Consultar no Inter</button></form>
                <?php if (usuarioEhAdmin()): ?><a href="/contas/auditoria.php?id=<?= (int) $t['boleto_conta_id'] ?>&titulo=<?= (int) $t['id'] ?>&de=" class="btn btn-sm btn-outline-secondary" title="Tudo o que foi trocado com o banco sobre este boleto"><i class="bi bi-journal-text"></i> Auditoria do banco</a><?php endif; ?>
                <?php if ($t['boleto_situacao'] !== 'RECEBIDO'): ?>
                <form method="post" class="d-inline" onsubmit="return confirm('Cancelar o boleto no Banco Inter?');"><input type="hidden" name="acao" value="cancelar_boleto"><input type="hidden" name="motivo" value="Cancelado pelo beneficiário"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle"></i> Cancelar boleto</button></form>
                <?php endif; ?>
                <span class="small text-muted ms-auto">nº <?= e($t['boleto_nosso_numero'] ?: '-') ?> · emitido <?= formatDateTime($t['boleto_emitido_em']) ?></span>
            </div>
        <?php else: ?>
            <?php $pagadorBoleto = null; if ($t['emitente_id']) { $st = $pdo->prepare('SELECT * FROM pessoas WHERE id = ?'); $st->execute([$t['emitente_id']]); $pagadorBoleto = $st->fetch(); } ?>
            <?php $faltaBoleto = $pagadorBoleto ? faltandoParaBoleto($pagadorBoleto) : ['pagador']; ?>
            <?php if ($t['boleto_codigo']): ?><div class="small text-muted mb-2">O boleto anterior está <?= e(mb_strtolower(rotuloSituacaoBoleto($t['boleto_situacao']))) ?>; dá para emitir outro<?= in_array($t['status'], ['pendente', 'devolvido'], true) ? ' — ou <a href="#" onclick="abrirProrrogar(); return false;">prorrogar com novo vencimento (com ou sem juros)</a>' : '' ?>.</div><?php endif; ?>
            <?php if ($faltaBoleto): ?>
                <div class="small">Para emitir, complete o cadastro do pagador: falta <strong><?= e(implode(', ', $faltaBoleto)) ?></strong>.
                    <?php if ($t['emitente_id']): ?><a href="/pessoas/form.php?id=<?= (int) $t['emitente_id'] ?>" target="_blank">abrir cadastro</a><?php endif; ?></div>
            <?php else: ?>
                <form method="post" class="d-flex flex-wrap gap-2 align-items-end" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = 'Emitindo...';">
                    <input type="hidden" name="acao" value="emitir_boleto">
                    <div><label class="form-label small mb-1">Conta do Inter</label><select name="boleto_conta_id" class="form-select form-select-sm">
                        <?php foreach ($contasBoleto as $cb): ?><option value="<?= (int) $cb['id'] ?>" <?= (int) $cb['id'] === (int) $t['conta_destino_id'] ? 'selected' : '' ?>><?= e($cb['nome']) ?></option><?php endforeach; ?></select></div>
                    <button class="btn btn-sm btn-brand"><i class="bi bi-upc-scan"></i> Emitir boleto (<?= formatMoney($t['valor']) ?> · vence <?= formatDate($t['data_vencimento']) ?>)</button>
                    <?php [$mBol, $jBol] = regraAtualizacao($pdo, $t); ?>
                    <span class="small text-muted">Multa <?= $mBol > 0 ? e(rtrim(rtrim(formatDecimal($mBol, 2), '0'), ',')) . '%' : 'não' ?> · juros <?= $jBol > 0 ? e(rtrim(rtrim(formatDecimal($jBol, 2), '0'), ',')) . '% a.m.' : 'não' ?> (regra do tipo)</span>
                </form>
            <?php endif; ?>
            <?php if ($contasBoleto && in_array($t['status'], ['pendente', 'devolvido'], true)): ?>
            <details class="mt-3" <?= $t['boleto_nosso_numero'] ? 'open' : '' ?>>
                <summary class="small">Este boleto já foi emitido no Inter (pelo app ou internet banking)? Ligar ao título</summary>
                <form method="post" class="d-flex flex-wrap gap-2 align-items-end mt-2" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = 'Procurando no Inter...';">
                    <input type="hidden" name="acao" value="vincular_boleto">
                    <div><label class="form-label small mb-1">Conta do Inter</label><select name="boleto_conta_id" class="form-select form-select-sm">
                        <?php foreach ($contasBoleto as $cb): ?><option value="<?= (int) $cb['id'] ?>" <?= (int) $cb['id'] === (int) $t['conta_destino_id'] ? 'selected' : '' ?>><?= e($cb['nome']) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label small mb-1">Nosso número</label><input type="text" name="nosso_numero" class="form-control form-control-sm" style="width: 200px;" inputmode="numeric"
                        placeholder="em branco = procurar" value="<?= e((string) ($t['boleto_nosso_numero'] ?: ($t['tipo'] === 'boleto' ? $t['numero_titulo'] : ''))) ?>"></div>
                    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-link-45deg"></i> Procurar e ligar</button>
                    <div class="form-text w-100 mt-0">Sem o nosso número, o sistema procura no Inter um boleto de <?= formatMoney($t['valor']) ?> vencendo em <?= formatDate($t['data_vencimento']) ?>. Ligado, ele baixa sozinho quando for pago (webhook e conferência), como os emitidos pelo sistema.
                        Muitos de uma vez: <?= usuarioEhAdmin() ? '<a href="/contas/vincular_boletos.php">Vincular boletos emitidos fora do sistema</a>' : 'peça ao administrador (Contas bancárias › Conferir boletos)' ?>.</div>
                </form>
            </details>
            <?php endif; ?>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>

    </div><?php // fim .so-ver de cima ?>

    <?php if ($podeMexer): ?>
    <div class="card mb-3 so-editar" id="editar-titulo">
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="acao" value="alterar">
                <div class="row g-2">
                    <div class="col-md-3"><label class="form-label small">Tipo</label><select name="tipo" class="form-select"><?php foreach (tiposParaCampo($t['tipo']) as $k => $v): ?><option value="<?= $k ?>" <?= $t['tipo'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-3"><label class="form-label small">Valor (R$)</label><input type="text" name="valor" class="form-control" data-moeda inputmode="decimal" value="<?= formatDecimal($t['valor']) ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Vencimento</label><input type="date" name="data_vencimento" class="form-control" value="<?= e($t['data_vencimento']) ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Cai na conta</label><select name="conta_destino_id" class="form-select" data-tipos-boleto="<?= e(json_encode(tiposComBoleto($pdo))) ?>"><?= opcoesContas($pdo, idOuNull($t['conta_destino_id']), '—') ?></select></div>
                    <?php if ($t['emitente_id']): ?>
                    <?php // O pagador não se troca aqui: é dele o título. Nome e CPF errados se corrigem no cadastro. ?>
                    <div class="col-12">
                        <div class="pagador-fixo">
                            <i class="bi bi-person"></i>
                            <div class="flex-grow-1"><div class="small text-muted">Pagador</div><strong><?= e($t['emitente_nome']) ?></strong><?= $t['emitente_documento'] ? ' <span class="text-muted small">· ' . e(documentoFormatado($t['emitente_documento'])) . '</span>' : '' ?></div>
                            <a href="/pessoas/form.php?id=<?= (int) $t['emitente_id'] ?>" target="_blank" class="small">Corrigir no cadastro <i class="bi bi-box-arrow-up-right"></i></a>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="col-md-6"><label class="form-label small">Pagador <span class="text-muted">(título sem pagador)</span></label><input type="text" name="pagador_nome" class="form-control" data-busca-pessoa="pagador" autocomplete="off-busca" value=""></div>
                    <div class="col-md-6"><label class="form-label small">CPF/CNPJ do pagador <span class="text-muted">(se for novo)</span></label><input type="text" name="pagador_documento" class="form-control" inputmode="numeric" value=""></div>
                    <?php endif; ?>
                    <div class="col-md-2"><label class="form-label small">Banco</label><input type="text" name="banco_titulo" class="form-control" value="<?= e($t['banco_titulo']) ?>"></div>
                    <div class="col-md-2"><label class="form-label small">Agência</label><input type="text" name="agencia_titulo" class="form-control" inputmode="numeric" maxlength="10" value="<?= e((string) $t['agencia_titulo']) ?>"></div>
                    <div class="col-md-2"><label class="form-label small">Nº / referência</label><input type="text" name="numero_titulo" class="form-control" value="<?= e($t['numero_titulo']) ?>"></div>
                    <?php if (in_array($t['tipo'], tiposComBoleto($pdo), true) || $t['boleto_nosso_numero']): ?>
                    <div class="col-md-6"><label class="form-label small">Nosso número do boleto <span class="text-muted">(o "identificador" do Inter)</span></label>
                        <input type="text" name="boleto_nosso_numero" class="form-control" inputmode="numeric" maxlength="30" value="<?= e($t['boleto_nosso_numero']) ?>" <?= $t['boleto_codigo'] ? 'readonly title="Veio do banco"' : '' ?>>
                        <div class="form-text">É por ele que a planilha de boletos do banco acha este título para dar a baixa.</div></div>
                    <?php endif; ?>
                    <div class="col-12"><label class="form-label small">Descrição</label><input type="text" name="descricao" class="form-control" maxlength="200" value="<?= e($t['descricao']) ?>"></div>
                    <div class="col-12"><label class="form-label small">Observação</label><textarea name="observacao" class="form-control" rows="2"><?= e($t['observacao']) ?></textarea></div>
                    <?php if ($t['operacao_id'] && !$ehResidual): ?><div class="col-12 form-text">Mudando valor ou vencimento, os juros deste título e os totais da operação são recalculados.</div><?php endif; ?>
                    <div class="col-12 d-flex justify-content-end gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" onclick="modoEdicaoTitulo(false)">Cancelar</button><button class="btn btn-sm btn-brand"><i class="bi bi-check-lg"></i> Salvar alterações</button></div>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="so-ver">
    <?php // Embaixo: o recebimento. ?>
    <?php if (in_array($t['status'], ['pendente', 'devolvido'], true)): ?>
    <div class="secao">
        <div class="card caixa-receber"><div class="card-body">
            <div class="caixa-receber-titulo"><i class="bi bi-wallet2"></i> Receber este título</div>
            <?php // Valor sugerido = atualizado até a data do recebimento (muda junto com a data). ?>
            <form method="post" id="form-receber" data-hoje="<?= date('Y-m-d') ?>" data-valor="<?= e((string) $t['valor']) ?>" data-vencimento="<?= e($t['data_vencimento']) ?>"
                  data-multa="<?= e((string) $atualizacao['multa_percent']) ?>" data-juros="<?= e((string) $atualizacao['juros_mes']) ?>">
                <input type="hidden" name="acao" value="receber">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3"><label class="form-label small">Data</label><input type="date" name="data" class="form-control" required value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Valor (R$)</label><input type="text" name="valor" class="form-control" data-moeda inputmode="decimal" required value="<?= formatDecimal($atualizacao['total']) ?>"></div>
                    <div class="col-md-4"><label class="form-label small">Entrou na conta</label><select name="conta_id" class="form-select" required><?= opcoesContas($pdo, idOuNull($t['conta_destino_id']), 'Escolha...') ?></select></div>
                    <div class="col-md-2"><button class="btn btn-brand w-100"><i class="bi bi-check-lg"></i> Receber</button></div>
                </div>
                <?php // Recebendo menos que o atualizado: o que fazer com a diferença. ?>
                <div class="mt-3 p-2 rounded border d-none" id="bloco-diferenca">
                    <div class="small fw-semibold mb-1">Faltam <span id="diferenca-valor"></span> para o atualizado. O que fazer com a diferença?</div>
                    <label class="form-check small"><input type="radio" class="form-check-input" name="diferenca_modo" value="baixar" checked> Baixar assim mesmo (a diferença fica de desconto)</label>
                    <label class="form-check small"><input type="radio" class="form-check-input" name="diferenca_modo" value="aberto"> Deixar o restante em aberto (novo título do mesmo pagador, vencendo na data do recebimento)</label>
                    <label class="form-check small d-flex align-items-center gap-2 flex-wrap"><input type="radio" class="form-check-input" name="diferenca_modo" value="pagador"> Lançar a diferença para o pagador, vencendo em
                        <input type="date" name="diferenca_vencimento" class="form-control form-control-sm" style="width: 160px;" value="<?= date('Y-m-d', strtotime('+30 days')) ?>"></label>
                    <?php if ($t['cliente_id']): ?>
                    <label class="form-check small"><input type="radio" class="form-check-input" name="diferenca_modo" value="cliente"> Lançar a diferença para o cliente <?= e($t['cliente_nome']) ?> (vira repasse em aberto)</label>
                    <?php endif; ?>
                </div>
            </form>
            <script>
            (function () {
                const form = document.getElementById('form-receber');
                const data = form.querySelector('[name="data"]');
                const campo = form.querySelector('[name="valor"]');
                const d = form.dataset;
                function dias(de, ate) {
                    const [a1, m1, d1] = de.split('-').map(Number), [a2, m2, d2] = ate.split('-').map(Number);
                    return Math.round((Date.UTC(a2, m2 - 1, d2) - Date.UTC(a1, m1 - 1, d1)) / 86400000);
                }
                // Mesma conta de atualizacaoReceber() no PHP.
                function atualizar() {
                    const valor = Number(d.valor), n = Math.max(0, dias(d.vencimento, data.value || d.vencimento));
                    const juros = n > 0 ? Math.round(valor * Number(d.juros) / 100 / 30 * n * 100) / 100 : 0;
                    const multa = n > 0 ? Math.round(valor * Number(d.multa) / 100 * 100) / 100 : 0;
                    const fmt = (v) => v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    devido = Math.round((valor + juros + multa) * 100) / 100;
                    campo.value = fmt(devido);
                    // Memorial de cálculo na data escolhida.
                    const memorial = document.getElementById('memorial-calculo');
                    if (memorial && n > 0) {
                        const hoje = data.value === d.hoje; // data do servidor (horário do Brasil)
                        const tile = (r, v) => '<div><span>' + r + '</span><strong>' + v + '</strong></div>';
                        memorial.innerHTML = tile('Original', 'R$ ' + fmt(valor))
                            + (multa ? tile('Multa', '+ R$ ' + fmt(multa)) : '')
                            + (juros ? tile('Juros · ' + n + ' dia' + (n > 1 ? 's' : ''), '+ R$ ' + fmt(juros)) : '')
                            + (hoje ? '' : tile('Em ' + data.value.split('-').reverse().join('/'), 'R$ ' + fmt(devido)));
                    }
                    mostrarDiferenca();
                }
                // Valor menor que o atualizado na data: mostra as opções para a diferença.
                let devido = 0;
                function mostrarDiferenca() {
                    // Leitura local de "1.000,00" (o moeda.js só carrega no rodapé da página).
                    let t = String(campo.value || '').replace(/[^\d,.-]/g, '');
                    if (t.includes(',')) t = t.replace(/\./g, '').replace(',', '.');
                    const falta = Math.round((devido - (parseFloat(t) || 0)) * 100) / 100;
                    document.getElementById('bloco-diferenca').classList.toggle('d-none', !(falta > 0.004));
                    document.getElementById('diferenca-valor').textContent = 'R$ ' + falta.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                }
                campo.addEventListener('input', mostrarDiferenca);
                data.addEventListener('change', atualizar);
                atualizar();
            })();
            </script>
            <?php // Não pagou: marcar devolvido (de novo, se reapresentado) ou devolver para o cliente. ?>
            <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top">
                <span class="small text-muted align-self-center me-1">Não pagou?</span>
                <button type="button" class="pilula py-0" style="height: 34px; font-size: .82rem;" onclick="abrirProrrogar()">
                    <i class="bi bi-calendar-plus"></i> Prorrogar / reemitir boleto</button>
                <button type="button" class="pilula py-0" style="height: 34px; font-size: .82rem;" onclick="this.closest('.card-body').querySelector('.bloco-devolver').classList.toggle('d-none');">
                    <i class="bi bi-x-octagon text-danger"></i> <?= $t['status'] === 'devolvido' ? 'Voltou de novo (reapresentado)' : 'Voltou / devolvido' ?></button>
                <?php if ($t['cliente_id']): ?>
                <button type="button" class="pilula py-0" style="height: 34px; font-size: .82rem;" onclick="this.closest('.card-body').querySelector('.bloco-cliente').classList.toggle('d-none');">
                    <i class="bi bi-arrow-return-left"></i> Devolver para o cliente</button>
                <?php endif; ?>
            </div>
            <?php
            // Prorrogar: novo vencimento, juros do vencimento antigo até o novo (pode zerar).
            $contasProrrogar = contasInter($pdo);
            $contaBoletoAtual = (int) ($t['boleto_conta_id'] ?: $t['conta_destino_id']);
            $boletoVivo = $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true);
            $registraBoleto = in_array($t['tipo'], tiposComBoleto($pdo), true);
            $sugestaoVenc = max(date('Y-m-d', strtotime('+7 days')), $t['data_vencimento']);
            $atProrrogar = atualizacaoReceber($pdo, $t, $sugestaoVenc);
            ?>
            <form method="post" class="mt-2 bloco-prorrogar d-none" id="form-prorrogar" data-valor="<?= e((string) $t['valor']) ?>" data-vencimento="<?= e($t['data_vencimento']) ?>"
                  data-multa="<?= e((string) $atualizacao['multa_percent']) ?>" data-juros="<?= e((string) $atualizacao['juros_mes']) ?>"
                  onsubmit="this.querySelector('button[type=submit]').disabled = true; this.querySelector('button[type=submit]').innerHTML = 'Prorrogando...';">
                <input type="hidden" name="acao" value="prorrogar">
                <div class="small text-muted mb-2">Gera um título novo com o novo vencimento e o valor com os juros do vencimento antigo (<?= formatDate($t['data_vencimento']) ?>) até o novo
                    (<?= e($atualizacao['origem']) ?>). Este fica como <strong>renegociado</strong> no histórico.
                    <?php if ($boletoVivo): ?> O boleto atual é <strong>cancelado no Inter</strong>.<?php endif; ?></div>
                <div class="row g-2 align-items-end">
                    <div class="col-md-3"><label class="form-label small">Novo vencimento</label><input type="date" name="novo_vencimento" class="form-control" required min="<?= date('Y-m-d') ?>" value="<?= e($sugestaoVenc) ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Juros / multa (R$)</label><input type="text" name="encargos" class="form-control" data-moeda inputmode="decimal" value="<?= formatDecimal($atProrrogar['juros'] + $atProrrogar['multa']) ?>"></div>
                    <div class="col-md-3"><label class="form-check small mb-2"><input type="checkbox" class="form-check-input" name="sem_juros"> Prorrogar sem juros</label></div>
                    <div class="col-md-3 text-md-end"><div class="small text-muted">Novo valor</div><div class="fs-5 fw-semibold text-num" data-novo-valor><?= formatMoney($atProrrogar['total']) ?></div></div>
                </div>
                <div class="d-flex flex-wrap gap-3 align-items-center mt-2">
                    <?php if ($contasProrrogar && $registraBoleto): ?>
                    <label class="form-check small mb-0"><input type="checkbox" class="form-check-input" name="emitir_novo" checked> Emitir o novo boleto no Inter</label>
                    <select name="boleto_conta_id" class="form-select form-select-sm" style="width: auto; min-width: 200px;">
                        <?php foreach ($contasProrrogar as $cb): ?><option value="<?= (int) $cb['id'] ?>" <?= (int) $cb['id'] === $contaBoletoAtual ? 'selected' : '' ?>><?= e($cb['nome']) ?></option><?php endforeach; ?></select>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-brand ms-auto"><i class="bi bi-calendar-check"></i> Prorrogar</button>
                </div>
            </form>
            <script>
            function abrirProrrogar() {
                const f = document.getElementById('form-prorrogar');
                f.classList.remove('d-none');
                f.scrollIntoView({ behavior: 'smooth', block: 'center' });
                f.querySelector('[name="novo_vencimento"]').focus();
            }
            (function () {
                const f = document.getElementById('form-prorrogar');
                const d = f.dataset, venc = f.querySelector('[name="novo_vencimento"]'), enc = f.querySelector('[name="encargos"]'), sem = f.querySelector('[name="sem_juros"]');
                const fmt = (v) => v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                const ler = (t) => { t = String(t || '').replace(/[^\d,.-]/g, ''); if (t.includes(',')) t = t.replace(/\./g, '').replace(',', '.'); return parseFloat(t) || 0; };
                function dias(de, ate) {
                    const [a1, m1, d1] = de.split('-').map(Number), [a2, m2, d2] = ate.split('-').map(Number);
                    return Math.round((Date.UTC(a2, m2 - 1, d2) - Date.UTC(a1, m1 - 1, d1)) / 86400000);
                }
                // Mesma conta de atualizacaoReceber() no PHP, até o novo vencimento.
                function calcular() {
                    const valor = Number(d.valor), n = Math.max(0, dias(d.vencimento, venc.value || d.vencimento));
                    const juros = n > 0 ? Math.round(valor * Number(d.juros) / 100 / 30 * n * 100) / 100 : 0;
                    const multa = n > 0 ? Math.round(valor * Number(d.multa) / 100 * 100) / 100 : 0;
                    enc.value = fmt(juros + multa);
                    mostrar();
                }
                function mostrar() {
                    enc.disabled = sem.checked;
                    f.querySelector('[data-novo-valor]').textContent = 'R$ ' + fmt(Number(d.valor) + (sem.checked ? 0 : ler(enc.value)));
                }
                venc.addEventListener('change', calcular);
                enc.addEventListener('input', mostrar);
                sem.addEventListener('change', mostrar);
                if (location.hash === '#prorrogar' || new URLSearchParams(location.search).has('prorrogar')) abrirProrrogar();
            })();
            </script>
            <form method="post" class="mt-2 bloco-devolver d-none" onsubmit="return confirm('Marcar como devolvido?');">
                <input type="hidden" name="acao" value="devolver">
                <div class="row g-2 align-items-end">
                    <div class="col-md-3"><label class="form-label small">Data</label><input type="date" name="data" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-6"><label class="form-label small">Motivo (alínea)</label>
                        <input type="text" name="motivo" class="form-control" list="lista-alineas" maxlength="120" value="<?= $t['vezes_devolvido'] > 0 ? '12 - Sem fundos – 2ª apresentação' : '' ?>" placeholder="Ex.: 11 - Sem fundos">
                        <datalist id="lista-alineas"><?php foreach (alineasDevolucao() as $n => $texto): ?><option value="<?= e($n . ' - ' . $texto) ?>"></option><?php endforeach; ?></datalist>
                    </div>
                    <div class="col-md-3"><button class="btn btn-outline-danger w-100">Marcar devolvido</button></div>
                </div>
            </form>
            <?php if ($t['cliente_id']): ?>
            <form method="post" class="mt-2 bloco-cliente d-none" onsubmit="return confirm('Devolver para <?= e($t['cliente_nome']) ?>? Sai do contas a receber e vira repasse em aberto dele.');">
                <input type="hidden" name="acao" value="devolver_cliente">
                <div class="small text-muted mb-2">Sai do seu contas a receber e vira um <strong>repasse em aberto</strong> de <?= e($t['cliente_nome']) ?> (sem sair dinheiro de conta) — corrige pela taxa dele e entra na próxima operação.</div>
                <div class="row g-2 align-items-end">
                    <div class="col-md-3"><label class="form-label small">Data</label><input type="date" name="data" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-4"><label class="form-label small">Valor que fica com ele (R$)</label><input type="text" name="valor" class="form-control" data-moeda inputmode="decimal" value="<?= formatDecimal($atualizacao['total']) ?>"></div>
                    <div class="col-md-5"><button class="btn btn-outline-secondary w-100"><i class="bi bi-arrow-return-left"></i> Devolver para o cliente</button></div>
                </div>
                <?php if ($t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true) && usuarioTemPermissao('emitir_boleto')): ?>
                <label class="form-check small mt-2"><input type="checkbox" class="form-check-input" name="cancelar_boleto" checked> Baixar (cancelar) o boleto no Inter — o pagador não paga mais a você</label>
                <?php elseif (!$t['boleto_codigo'] && $t['boleto_nosso_numero']): ?>
                <div class="small text-warning-emphasis mt-2"><i class="bi bi-exclamation-triangle"></i> Boleto emitido fora do sistema (nosso nº <?= e($t['boleto_nosso_numero']) ?>): lembre de baixar no banco.</div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div></div>
    </div>
    <?php elseif (baixaConfirmadaPeloBanco($t)): ?>
        <div class="small text-muted"><i class="bi bi-lock"></i> Pago por boleto/Pix e confirmado pelo banco: a baixa não pode ser estornada.</div>
    <?php elseif ($t['status'] === 'recebido'): ?>
        <form method="post" onsubmit="return confirm('Estornar o recebimento? O valor sai do extrato da conta.');">
            <input type="hidden" name="acao" value="estornar">
            <button class="btn btn-outline-danger"><i class="bi bi-arrow-counterclockwise"></i> Estornar recebimento</button>
        </form>
    <?php elseif ($t['status'] === 'transferido'): ?>
        <form method="post" onsubmit="return confirm('Desfazer? O título volta para o contas a receber e o repasse do cliente sai.');">
            <input type="hidden" name="acao" value="desfazer_cliente">
            <button class="btn btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i> Desfazer devolução para o cliente</button>
        </form>
    <?php elseif ($t['status'] === 'cancelado'): ?>
        <form method="post"><input type="hidden" name="acao" value="reabrir"><button class="btn btn-outline-secondary">Reabrir lançamento</button></form>
    <?php endif; ?>
    </div><?php // fim .so-ver de baixo ?>
</div>
<?php if ($podeMexer): ?><?= buscaPessoas($pdo) ?><?php endif; ?>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

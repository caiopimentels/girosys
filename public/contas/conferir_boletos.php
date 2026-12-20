<?php
// Aba "Conferir boletos" da conta: os boletos em aberto no banco e a
// conferência na hora (a mesma que o cron faz), para quando um aviso do
// webhook não chegou.
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

$pdo = getDB();
$id = (int) ($_GET['id'] ?? 0);
$conta = contaBancaria($pdo, $id);
if (!$conta) {
    flash('danger', 'Conta não encontrada.');
    redirect('/configuracoes/contas.php');
}
$pronta = contaTemInter($conta) && !pendenciasInter($conta);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'horario') {
    // Conferência diária: horário (vazio = desligada). A rotina do cron roda a cada 5 minutos.
    $horario = preg_match('/^\d{2}:\d{2}$/', input('conferencia_horario')) ? input('conferencia_horario') . ':00' : null;
    $pdo->prepare('UPDATE contas_bancarias SET conferencia_horario = ? WHERE id = ?')->execute([$horario, $id]);
    registrarAtividade('contas_bancarias', 'integracao', 'Conferência diária dos boletos do ' . $conta['nome'] . ': ' . ($horario ? 'todo dia às ' . substr($horario, 0, 5) : 'desligada'));
    flash('success', $horario ? 'Conferência diária às ' . substr($horario, 0, 5) . '.' : 'Conferência diária desligada.');
    redirect('/contas/conferir_boletos.php?id=' . $id);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'horario_cheques') {
    // Cheques pelo extrato: horário (vazio = desligado). Padrão 09:00, hora da compensação.
    $horario = preg_match('/^\d{2}:\d{2}$/', input('cheques_horario')) ? input('cheques_horario') . ':00' : null;
    $pdo->prepare('UPDATE contas_bancarias SET cheques_horario = ? WHERE id = ?')->execute([$horario, $id]);
    registrarAtividade('contas_bancarias', 'integracao', 'Cheques pelo extrato do ' . $conta['nome'] . ': ' . ($horario ? 'todo dia às ' . substr($horario, 0, 5) : 'desligado'));
    flash('success', $horario ? 'Cheques pelo extrato todo dia às ' . substr($horario, 0, 5) . '.' : 'Cheques pelo extrato desligado.');
    redirect('/contas/conferir_boletos.php?id=' . $id);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pronta && contaEmiteBoletos($conta)) {
    $tituloId = (int) ($_POST['titulo'] ?? 0);
    @set_time_limit(300);
    try {
        if ($tituloId) {
            $situacao = consultarBoletoInter($pdo, $tituloId);
            registrarAtividade('boletos', 'consulta_boleto', 'Boleto do título #' . $tituloId . ' conferido no ' . $conta['nome'] . ': ' . rotuloSituacaoBoleto($situacao));
            flash('success', 'Título #' . $tituloId . ': ' . rotuloSituacaoBoleto($situacao) . ($situacao === 'RECEBIDO' ? ' — baixa lançada.' : '.'));
        } else {
            $resumo = conferirContaInter($pdo, $conta);
            registrarAtividade('boletos', 'conferencia', 'Conferência dos boletos do ' . $conta['nome'] . ': ' . $resumo);
            flash(str_contains($resumo, 'com erro') ? 'warning' : 'success', ucfirst($resumo));
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('danger', $e->getMessage());
    }
    redirect('/contas/conferir_boletos.php?id=' . $id);
}

$boletos = boletosEmAberto($pdo, $id);
$totalAberto = array_sum(array_column($boletos, 'valor'));

$pageTitle = $conta['nome'];
$pageBreadcrumb = 'Administração · Contas bancárias · Conferir boletos';
$activeMenu = 'configuracoes';
$pageAction = '<a href="/configuracoes/contas.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Contas bancárias</a>';
require __DIR__ . '/../../includes/layout_header.php';
$abaAtiva = 'contas';
require __DIR__ . '/../../includes/abas_configuracoes.php';
$contaAbaId = $id;
$contaAba = 'conferir';
require __DIR__ . '/../../includes/abas_conta_bancaria.php';
?>

<?php if (!$pronta): ?>
    <div class="alert alert-light border small" style="max-width: 900px;">Esta conta ainda não tem a API do banco configurada. Configure em <a href="/contas/inter.php?id=<?= (int) $id ?>">API do banco</a>.</div>
<?php else: ?>
<div class="secao" style="max-width: 900px;">
    <div class="secao-titulo"><i class="bi bi-arrow-repeat"></i> Conferência</div>
    <?php if (!contaEmiteBoletos($conta)): ?>
    <p class="small text-muted mb-2">Esta conta está como <strong>só extrato</strong> (não emite boletos): aqui fica só a baixa dos cheques. Para mudar, veja <a href="/contas/inter.php?id=<?= (int) $id ?>">API do banco</a>.</p>
    <?php else: ?>
    <p class="small text-muted mb-2">
        Pergunta ao Inter a situação de todos os boletos, dá a baixa nos pagos e liga os boletos cujo nosso número já está no título,
        para nada ficar sem baixar se um aviso do webhook não chegar.
    </p>
    <form method="post" class="d-flex flex-wrap align-items-end gap-2 mb-3 p-3 rounded-3" style="background: var(--hover-bg);">
        <input type="hidden" name="acao" value="horario">
        <div><label class="form-label mb-1">Conferir sozinho todo dia às</label>
            <input type="time" name="conferencia_horario" class="form-control form-control-sm" style="width: 130px;" value="<?= e(substr((string) $conta['conferencia_horario'], 0, 5)) ?>"></div>
        <button class="btn btn-sm btn-outline-secondary">Salvar horário</button>
        <div class="small text-muted ms-2">
            <?php if ($conta['conferencia_horario']): ?>Ligada.<?php else: ?><strong>Desligada</strong> (horário vazio).<?php endif; ?>
            <?= $conta['conferencia_ultima_em'] ? ' Última: ' . formatDateTime($conta['conferencia_ultima_em']) . ' · ' . e((string) $conta['conferencia_ultima_resumo']) : ' Ainda não rodou. Confira se o cron está ligado no servidor.' ?>
        </div>
    </form>
    <?php endif; ?>
    <?php if (!contaLeExtrato($conta)): ?>
    <p class="small text-muted mb-3">Esta conta não baixa cheques nem boletos de depósito pelo extrato (marque em <a href="/contas/inter.php?id=<?= (int) $id ?>">API do banco</a>).</p>
    <?php else: ?>
    <form method="post" class="d-flex flex-wrap align-items-end gap-2 mb-3 p-3 rounded-3" style="background: var(--hover-bg);">
        <input type="hidden" name="acao" value="horario_cheques">
        <div><label class="form-label mb-1">Ler o extrato (<?= e(implode(' e ', array_keys(array_filter(['cheques' => $conta['inter_cheques'], 'boletos de depósito' => $conta['inter_depositos']])))) ?>) todo dia às</label>
            <input type="time" name="cheques_horario" class="form-control form-control-sm" style="width: 130px;" value="<?= e(substr((string) $conta['cheques_horario'], 0, 5)) ?>"></div>
        <button class="btn btn-sm btn-outline-secondary">Salvar horário</button>
        <div class="small text-muted ms-2" style="max-width: 420px;">
            <?php if ($conta['cheques_horario']): ?>Ligado.<?php else: ?><strong>Desligado</strong> (horário vazio).<?php endif; ?>
            <?= $conta['cheques_ultima_em'] ? ' Última: ' . formatDateTime($conta['cheques_ultima_em']) . ' · ' . e((string) $conta['cheques_ultima_resumo']) : '' ?>
            Precisa da permissão "Consultar extrato e saldo" na integração do Inter. <a href="/receber/cheques_extrato.php">Ver cheques do extrato</a>
        </div>
    </form>
    <?php endif; ?>
    <?php if (contaEmiteBoletos($conta)): ?>
    <form method="post" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = '<span class=&quot;spinner-border spinner-border-sm&quot;></span> Conferindo...';">
        <button class="btn btn-brand"><i class="bi bi-arrow-repeat"></i> Conferir tudo agora</button>
        <a href="/contas/vincular_boletos.php?id=<?= (int) $id ?>" class="btn btn-outline-secondary ms-2"><i class="bi bi-link-45deg"></i> Vincular boletos emitidos fora do sistema</a>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead><tr><th>Vencimento</th><th>Pagador</th><th>Título</th><th>Nosso número</th><th>Situação no banco</th><th>Emitido em</th><th class="text-end">Valor</th><th></th></tr></thead>
            <tbody>
            <?php if (!$boletos): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">Nenhum boleto em aberto nesta conta.</td></tr>
            <?php endif; ?>
            <?php foreach ($boletos as $b): ?>
                <tr>
                    <td class="text-num"><?= formatDate($b['data_vencimento']) ?><?php if ($b['data_vencimento'] < date('Y-m-d')): ?> <span class="small text-danger">vencido</span><?php endif; ?></td>
                    <td><?= e($b['pagador_nome'] ?? '-') ?></td>
                    <td class="small"><a href="/receber/baixar.php?id=<?= (int) $b['id'] ?>">#<?= (int) $b['id'] ?></a> <?= e($b['descricao']) ?></td>
                    <td class="small font-monospace"><?= e($b['boleto_nosso_numero'] ?? '-') ?></td>
                    <td><?= e(rotuloSituacaoBoleto($b['boleto_situacao'])) ?></td>
                    <td class="small text-num"><?= $b['boleto_emitido_em'] ? formatDateTime($b['boleto_emitido_em']) : '-' ?></td>
                    <td class="text-end text-num"><?= formatMoney($b['valor']) ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($pronta): ?>
                            <form method="post" class="d-inline"><input type="hidden" name="titulo" value="<?= (int) $b['id'] ?>"><button class="btn btn-sm btn-outline-secondary" title="Consultar este boleto no banco"><i class="bi bi-search"></i></button></form>
                        <?php endif; ?>
                        <a href="/contas/auditoria.php?id=<?= (int) $id ?>&titulo=<?= (int) $b['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Chamadas ao banco deste título"><i class="bi bi-journal-text"></i></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($boletos): ?>
            <tfoot><tr class="fw-semibold"><td colspan="6"><?= count($boletos) ?> boleto(s) em aberto</td><td class="text-end text-num"><?= formatMoney($totalAberto) ?></td><td></td></tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

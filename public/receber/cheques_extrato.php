<?php
// Cheques pelo extrato do Inter: o que a rotina das 09:00 fez sozinha e o
// que ficou para conferir (mais de um cheque com o mesmo valor, depósito de
// vários cheques juntos, devolução sem cheque certo). Ver includes/cheques_extrato.php.
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$contasInter = array_values(array_filter($pdo->query("SELECT * FROM contas_bancarias WHERE integracao = 'inter' AND ativo = 1 ORDER BY nome")->fetchAll(), fn ($c) => contaLeExtrato($c) && !pendenciasInter($c)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirPermissaoAcao('baixar_receber', 'Seu perfil não pode dar baixa em títulos.');
    $acao = $_POST['acao'] ?? '';
    try {
        if ($acao === 'ler') {
            // Na hora: últimos dias de todas as contas do Inter (o que já foi visto não repete).
            @set_time_limit(300);
            $dias = max(1, min(60, (int) ($_POST['dias'] ?? 5)));
            $resumos = [];
            foreach ($contasInter as $c) {
                try {
                    $resumos[] = $c['nome'] . ': ' . lerChequesExtrato($pdo, $c, date('Y-m-d', strtotime("-{$dias} days")), date('Y-m-d'));
                } catch (Throwable $e) {
                    $resumos[] = $c['nome'] . ': ' . $e->getMessage();
                }
            }
            registrarAtividade('contas_receber', 'conferencia', 'Cheques pelo extrato (últimos ' . $dias . ' dias), na hora: ' . implode(' · ', $resumos));
            flash('info', implode(' · ', $resumos) ?: 'Nenhuma conta do Inter configurada.');
        } else {
            $stmt = $pdo->prepare("SELECT x.*, c.nome AS conta_nome FROM extrato_cheques x JOIN contas_bancarias c ON c.id = x.conta_id WHERE x.id = ? AND x.situacao = 'conferir'");
            $stmt->execute([(int) ($_POST['id'] ?? 0)]);
            $l = $stmt->fetch() ?: throw new InvalidArgumentException('Lançamento não encontrado ou já resolvido.');
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['titulos'] ?? [])))));
            $pdo->beginTransaction();
            $buscar = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id WHERE r.id = ?');
            if ($acao === 'ignorar') {
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'ignorado', observacao = ?, resolvido_por = ? WHERE id = ?")
                    ->execute([mb_substr(input('motivo') ?: 'Não é de cheque do sistema', 0, 255), usuarioAtualId(), $l['id']]);
                registrarAtividade('contas_receber', 'conferencia', 'Lançamento de cheque do extrato ignorado: ' . $l['conta_nome'] . ' ' . formatDate($l['data']) . ' ' . formatMoney($l['valor']) . ' (' . $l['texto'] . ')');
                flash('success', 'Lançamento marcado como ignorado.');
            } elseif ($acao === 'baixar' && $l['operacao'] === 'C') {
                // Um ou mais cheques que somam o depósito: cada um baixa pelo próprio valor.
                $titulos = [];
                foreach ($ids as $id) {
                    $buscar->execute([$id]);
                    $t = $buscar->fetch();
                    if (!$t || $t['tipo'] !== 'cheque' || !in_array($t['status'], ['pendente', 'devolvido'], true)) {
                        throw new InvalidArgumentException('O título #' . $id . ' não é um cheque em aberto.');
                    }
                    $titulos[] = $t;
                }
                $soma = round(array_sum(array_column($titulos, 'valor')), 2);
                if (!$titulos || abs($soma - (float) $l['valor']) > 0.009) {
                    throw new InvalidArgumentException('Os cheques marcados somam ' . formatMoney($soma) . ', mas o depósito foi de ' . formatMoney($l['valor']) . '.');
                }
                if (!$l['compensado_em']) {
                    // Ainda bloqueado no banco: os cheques ficam reservados e baixam quando o saldo mostrar a compensação.
                    $pdo->prepare("UPDATE extrato_cheques SET situacao = 'compensando', titulos = ?, resolvido_por = ? WHERE id = ?")->execute([implode(',', $ids), usuarioAtualId(), $l['id']]);
                    registrarAtividade('contas_receber', 'conferencia', 'Depósito do extrato ' . $l['conta_nome'] . ' ' . formatDate($l['data']) . ' ligado a ' . implode(', ', array_map('rotuloChequeExtrato', $titulos)) . ' (aguardando compensação)');
                    flash('success', count($titulos) . ' cheque(s) ligado(s) ao depósito: baixam quando o banco compensar.');
                } else {
                    foreach ($titulos as $t) {
                        baixarReceber($pdo, $t, $l['compensado_em'], (float) $t['valor'], (int) $l['conta_id']);
                    }
                    $pdo->prepare("UPDATE extrato_cheques SET situacao = 'baixado', titulos = ?, resolvido_por = ? WHERE id = ?")->execute([implode(',', $ids), usuarioAtualId(), $l['id']]);
                    registrarAtividade('contas_receber', 'baixa', 'Cheque(s) compensado(s) no ' . $l['conta_nome'] . ' (extrato, conferido): ' . implode(', ', array_map('rotuloChequeExtrato', $titulos)) . ' em ' . formatDate($l['compensado_em']));
                    flash('success', count($titulos) . ' cheque(s) baixado(s) em ' . formatDate($l['compensado_em']) . '.');
                }
            } elseif ($acao === 'conciliar' && $l['operacao'] === 'C') {
                // O cheque já tinha sido recebido à mão: só liga o lançamento a ele, sem mexer no título.
                $buscar->execute([(int) ($_POST['ja_recebido'] ?? 0)]);
                $t = $buscar->fetch();
                if (!$t || $t['tipo'] !== 'cheque' || $t['status'] !== 'recebido') {
                    throw new InvalidArgumentException('Escolha um cheque já recebido.');
                }
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'conciliado', titulos = ?, observacao = ?, resolvido_por = ? WHERE id = ?")
                    ->execute([(string) $t['id'], 'Já estava recebido (baixa à mão em ' . formatDate($t['data_recebimento']) . ')', usuarioAtualId(), $l['id']]);
                registrarAtividade('contas_receber', 'conferencia', 'Depósito do extrato ' . $l['conta_nome'] . ' ' . formatDate($l['data']) . ' ' . formatMoney($l['valor']) . ' conciliado com ' . rotuloChequeExtrato($t) . ' (já recebido)');
                flash('success', 'Conciliado com o cheque #' . $t['id'] . ' (já estava recebido).');
            } elseif ($acao === 'baixar_deposito' && $l['operacao'] === 'C' && $l['titulos']) {
                // Boleto de depósito pago a menos: baixa os títulos dele rateando o valor pago.
                $titulos = [];
                foreach (array_filter(explode(',', $l['titulos'])) as $id) {
                    $buscar->execute([(int) $id]);
                    $t = $buscar->fetch();
                    if ($t && in_array($t['status'], ['pendente', 'devolvido'], true)) {
                        $titulos[] = $t;
                    }
                }
                if (!$titulos) {
                    throw new InvalidArgumentException('Os títulos deste boleto de depósito não estão mais em aberto.');
                }
                baixarBoletoDeposito($pdo, $titulos, $l['data'], (float) $l['valor'], (int) $l['conta_id']);
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'baixado', titulos = ?, resolvido_por = ? WHERE id = ?")->execute([implode(',', array_column($titulos, 'id')), usuarioAtualId(), $l['id']]);
                registrarAtividade('contas_receber', 'baixa', 'Boleto de depósito pago no ' . $l['conta_nome'] . ' (extrato, conferido) em ' . formatDate($l['data']) . ' ' . formatMoney($l['valor']) . ', rateado: ' . implode(', ', array_map('rotuloTituloExtrato', $titulos)));
                flash('success', count($titulos) . ' título(s) baixado(s), rateando ' . formatMoney($l['valor']) . '.');
            } elseif ($acao === 'devolver' && $l['operacao'] === 'D' && count($ids) === 1) {
                $buscar->execute([$ids[0]]);
                $t = $buscar->fetch();
                $aguardando = $t && in_array((int) $t['id'], array_map('intval', array_column(candidatosDevolucaoCheque($pdo, (int) $l['conta_id'], $l['data'], (float) $l['valor']), 'id')), true) && $t['status'] !== 'recebido';
                if (!$t || $t['tipo'] !== 'cheque' || ($t['status'] !== 'recebido' && !$aguardando)) {
                    throw new InvalidArgumentException('Escolha um cheque recebido ou aguardando compensação.');
                }
                devolverChequeExtrato($pdo, $t, $l['data'], $l['conta_nome']);
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'devolvido', titulos = ?, resolvido_por = ? WHERE id = ?")->execute([(string) $t['id'], usuarioAtualId(), $l['id']]);
                registrarAtividade('contas_receber', 'devolucao', 'Cheque devolvido no ' . $l['conta_nome'] . ' (extrato, conferido): ' . rotuloChequeExtrato($t) . ' em ' . formatDate($l['data']) . ($aguardando ? ' · voltou antes de compensar' : ' · baixa estornada'));
                flash('warning', $aguardando ? 'Cheque marcado como devolvido (não tinha compensado).' : 'Cheque marcado como devolvido; a baixa foi estornada.');
            } else {
                throw new InvalidArgumentException('Escolha ' . ($l['operacao'] === 'C' ? 'os cheques do depósito.' : 'o cheque que voltou.'));
            }
            $pdo->commit();
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('danger', $e->getMessage());
    }
    redirect('/receber/cheques_extrato.php');
}

$conferir = $pdo->query("SELECT x.*, c.nome AS conta_nome FROM extrato_cheques x JOIN contas_bancarias c ON c.id = x.conta_id WHERE x.situacao = 'conferir' ORDER BY x.data, x.id")->fetchAll();
$historico = $pdo->query("SELECT x.*, c.nome AS conta_nome, u.nome AS usuario_nome FROM extrato_cheques x JOIN contas_bancarias c ON c.id = x.conta_id LEFT JOIN usuarios u ON u.id = x.resolvido_por
    WHERE x.situacao <> 'conferir' AND x.data >= DATE_SUB(CURDATE(), INTERVAL 60 DAY) ORDER BY x.data DESC, x.id DESC")->fetchAll();
$podeBaixar = usuarioTemPermissao('baixar_receber');

$pageTitle = 'Cheques pelo extrato';
$pageBreadcrumb = 'Financeiro · Contas a receber';
$activeMenu = 'receber';
$pageAction = '<a href="/receber/listar.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Contas a receber</a>';
require __DIR__ . '/../../includes/layout_header.php';
?>

<p class="small text-muted" style="max-width: 900px;">
    Todo dia, no horário de compensação (09:00, em Contas bancárias › Conferir boletos), o sistema lê o extrato das contas do Inter:
    depósito de cheque com <strong>um só</strong> cheque em aberto do mesmo valor fica <strong>aguardando compensação</strong>
    e é baixado quando o saldo do Inter mostra que o valor saiu do bloqueio de cheque; devolução com um só cheque recebido do mesmo valor
    estorna a baixa e marca devolvido; cheque que já tinha sido recebido à mão só é <strong>conciliado</strong>.
    <strong>Boleto de depósito</strong>: quando o boleto com o nosso número marcado nos títulos é pago, todos baixam juntos. O que não der para decidir sozinho fica aqui.
</p>

<?php if (!$contasInter): ?>
    <div class="alert alert-light border small">Nenhuma conta do Inter com a API configurada.</div>
<?php elseif ($podeBaixar): ?>
<form method="post" class="d-flex flex-wrap gap-2 align-items-end mb-4" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = '<span class=&quot;spinner-border spinner-border-sm&quot;></span> Lendo o extrato...';">
    <input type="hidden" name="acao" value="ler">
    <div><label class="form-label small mb-1">Ler agora os últimos</label>
        <div class="input-group input-group-sm" style="width: 140px;"><input type="number" name="dias" class="form-control" min="1" max="60" value="5"><span class="input-group-text">dias</span></div></div>
    <button class="btn btn-sm btn-brand"><i class="bi bi-arrow-repeat"></i> Ler extrato agora</button>
    <span class="small text-muted ms-2"><?php foreach ($contasInter as $c): ?><?= e($c['nome']) ?>: <?= $c['cheques_ultima_em'] ? 'última leitura ' . formatDateTime($c['cheques_ultima_em']) . ' · ' . e((string) $c['cheques_ultima_resumo']) : 'ainda não leu' ?><br><?php endforeach; ?></span>
</form>
<?php endif; ?>

<div class="secao">
    <div class="secao-titulo"><i class="bi bi-exclamation-circle"></i> Para conferir <span class="badge text-bg-<?= $conferir ? 'warning' : 'light' ?>"><?= count($conferir) ?></span></div>
    <?php if (!$conferir): ?><div class="text-muted small">Nada para conferir.</div><?php endif; ?>
    <?php foreach ($conferir as $l):
        $deposito = $l['operacao'] === 'C';
        // Boleto de depósito pago a menos: os títulos dele já vêm ligados.
        $doBoleto = [];
        foreach ($deposito && $l['titulos'] ? array_filter(explode(',', $l['titulos'])) : [] as $tid) {
            $st = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id WHERE r.id = ?');
            $st->execute([(int) $tid]);
            if ($row = $st->fetch()) {
                $doBoleto[] = $row;
            }
        }
        // Depósito: cheques em aberto até o valor dele (os de valor igual primeiro); devolução: recebidos do mesmo valor.
        $cands = $doBoleto ? [] : ($deposito ? candidatosDepositoCheque($pdo, (int) $l['conta_id'], $l['data'], (float) $l['valor'], (float) $l['valor'])
                           : candidatosDevolucaoCheque($pdo, (int) $l['conta_id'], $l['data'], (float) $l['valor']));
        // Cheques do mesmo valor que já foram recebidos à mão: dá para só conciliar.
        $jaRecebidos = $deposito && !$doBoleto ? chequesJaRecebidos($pdo, $l['data'], (float) $l['valor']) : [];
        // Selo de cada cheque: nº, banco e agência batem com o extrato?
        $lx = ['titulo' => (string) $l['texto'], 'descricao' => '', 'detalhes' => [], 'data' => $l['data']];
        $selo = fn (array $t) => ['certo' => '<span class="badge text-bg-success" title="Nº, banco e agência batem com o extrato">confere</span>',
            'diferente' => '<span class="badge text-bg-danger" title="Nº, banco ou agência diferente do extrato">não bate</span>', 'sem_dados' => ''][conferenciaCheque($t, $lx)]; ?>
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap gap-3 align-items-baseline mb-2">
            <span class="badge <?= $deposito ? 'text-bg-success' : 'text-bg-danger' ?>"><?= $deposito ? 'Depósito' : 'Devolução' ?></span>
            <strong class="text-num"><?= formatMoney($l['valor']) ?></strong>
            <span class="text-num"><?= formatDate($l['data']) ?></span>
            <span><?= e($l['conta_nome']) ?></span>
            <span class="small text-muted"><?= e($l['texto']) ?></span>
        </div>
        <div class="small text-warning-emphasis mb-2"><?= e((string) $l['observacao']) ?></div>
        <form method="post" class="form-cheque" data-valor="<?= e((string) $l['valor']) ?>">
            <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
            <?php if ($doBoleto): ?>
            <table class="table table-sm align-middle mb-2">
                <thead><tr><th>Título</th><th>Pagador</th><th>Cliente</th><th>Vencimento</th><th class="text-end">Valor</th><th>Situação</th></tr></thead>
                <tbody>
                <?php foreach ($doBoleto as $t): ?>
                    <tr><td><a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $t['id'] ?>')">#<?= (int) $t['id'] ?></a></td><td><?= e($t['emitente_nome'] ?? '-') ?></td><td><?= e($t['cliente_nome'] ?? '-') ?></td>
                        <td class="text-num"><?= formatDate($t['data_vencimento']) ?></td><td class="text-end text-num"><?= formatMoney($t['valor']) ?></td><td><?= badgeStatus(statusTelaReceber($t)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            <?php if ($cands): ?>
            <table class="table table-sm align-middle mb-2">
                <thead><tr><th style="width: 32px;"></th><th>Cheque</th><th>Banco / ag.</th><th>Emitente</th><th>Cliente</th><th><?= $deposito ? 'Vencimento' : 'Recebido em' ?></th><th class="text-end">Valor</th></tr></thead>
                <tbody>
                <?php foreach ($cands as $t): ?>
                    <tr>
                        <td><input type="<?= $deposito ? 'checkbox' : 'radio' ?>" class="form-check-input" name="titulos[]" value="<?= (int) $t['id'] ?>" data-valor="<?= e((string) ($deposito ? $t['valor'] : $t['valor_recebido'])) ?>"></td>
                        <td><a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $t['id'] ?>')">#<?= (int) $t['id'] ?></a> <?= $t['numero_titulo'] ? 'nº ' . e($t['numero_titulo']) : '' ?><?= $t['status'] === 'devolvido' ? ' <span class="badge text-bg-warning">reapresentado</span>' : '' ?></td>
                        <td><?= e(implode(' · ag ', array_filter([$t['banco_titulo'], $t['agencia_titulo']])) ?: '-') ?> <?= $selo($t) ?></td>
                        <td><?= e($t['emitente_nome'] ?? '-') ?></td>
                        <td><?= e($t['cliente_nome'] ?? '-') ?></td>
                        <td class="text-num"><?= formatDate($deposito ? $t['data_vencimento'] : $t['data_recebimento']) ?></td>
                        <td class="text-end text-num"><?= formatMoney($deposito ? $t['valor'] : $t['valor_recebido']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php elseif (!$doBoleto): ?><div class="small text-muted mb-2">Nenhum cheque <?= $deposito ? 'em aberto' : 'recebido nesta conta' ?> que caiba neste valor.</div><?php endif; ?>
            <?php if ($jaRecebidos): ?>
            <div class="small fw-semibold mb-1">Ou já foi recebido à mão? Marque o cheque para só conciliar (o título não muda):</div>
            <table class="table table-sm align-middle mb-2">
                <tbody>
                <?php foreach ($jaRecebidos as $t): ?>
                    <tr>
                        <td style="width: 32px;"><input type="radio" class="form-check-input" name="ja_recebido" value="<?= (int) $t['id'] ?>"></td>
                        <td><a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $t['id'] ?>')">#<?= (int) $t['id'] ?></a> <?= $t['numero_titulo'] ? 'nº ' . e($t['numero_titulo']) : '' ?></td>
                        <td><?= e(implode(' · ag ', array_filter([$t['banco_titulo'], $t['agencia_titulo']])) ?: '-') ?> <?= $selo($t) ?></td>
                        <td><?= e($t['emitente_nome'] ?? '-') ?></td>
                        <td><?= e($t['cliente_nome'] ?? '-') ?></td>
                        <td class="text-num">recebido em <?= formatDate($t['data_recebimento']) ?></td>
                        <td class="text-end text-num"><?= formatMoney($t['valor_recebido']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            <?php if ($podeBaixar): ?>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <?php if ($doBoleto): ?><button name="acao" value="baixar_deposito" class="btn btn-sm btn-brand" onclick="return confirm('Baixar estes títulos rateando <?= e(formatMoney($l['valor'])) ?> pelo valor de cada um?')"><i class="bi bi-check2-all"></i> Baixar rateando o valor pago</button><?php endif; ?>
                <?php if ($jaRecebidos): ?><button name="acao" value="conciliar" class="btn btn-sm btn-outline-success" onclick="const r = this.form.querySelector('input[name=ja_recebido]:checked'); if (!r) { alert('Marque o cheque já recebido.'); return false; }"><i class="bi bi-link-45deg"></i> Conciliar com o já recebido</button><?php endif; ?>
                <?php if ($cands): ?><button name="acao" value="<?= $deposito ? 'baixar' : 'devolver' ?>" class="btn btn-sm <?= $deposito ? 'btn-brand' : 'btn-outline-danger' ?>"><?= $deposito ? '<i class="bi bi-check2-all"></i> Baixar os marcados' : '<i class="bi bi-arrow-return-left"></i> Marcar como devolvido' ?></button><?php endif; ?>
                <?php if ($deposito && $cands): ?><span class="small text-muted soma-marcados">Marcados: R$ 0,00 de <?= formatMoney($l['valor']) ?></span><?php endif; ?>
                <button name="acao" value="ignorar" class="btn btn-sm btn-link text-muted ms-auto" formnovalidate onclick="return confirm('Ignorar este lançamento? (não é de cheque cadastrado no sistema)')">Não é de cheque do sistema: ignorar</button>
            </div>
            <?php endif; ?>
        </form>
    </div></div>
    <?php endforeach; ?>
</div>

<div class="secao">
    <div class="secao-titulo"><i class="bi bi-clock-history"></i> Feito nos últimos 60 dias</div>
    <div class="card"><div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
            <thead><tr><th>Data</th><th>Conta</th><th></th><th class="text-end">Valor</th><th>Extrato</th><th>Resultado</th><th>Títulos</th><th>Por</th></tr></thead>
            <tbody>
            <?php if (!$historico): ?><tr><td colspan="8" class="text-center text-muted py-3">Nada ainda.</td></tr><?php endif; ?>
            <?php foreach ($historico as $h): ?>
                <tr>
                    <td class="text-num"><?= formatDate($h['data']) ?></td>
                    <td><?= e($h['conta_nome']) ?></td>
                    <td><?= $h['operacao'] === 'C' ? 'Depósito' : 'Devolução' ?></td>
                    <td class="text-end text-num"><?= formatMoney($h['valor']) ?></td>
                    <td class="small text-muted"><?= e((string) $h['texto']) ?></td>
                    <td><?= ['baixado' => '<span class="badge text-bg-success">Baixado</span>', 'devolvido' => '<span class="badge text-bg-danger">Devolvido</span>', 'ignorado' => '<span class="badge text-bg-secondary">Ignorado</span>', 'conciliado' => '<span class="badge text-bg-info">Conciliado</span>', 'compensando' => '<span class="badge text-bg-warning">Aguardando compensação</span>'][$h['situacao']] ?? e($h['situacao']) ?><?= $h['observacao'] && $h['situacao'] !== 'ignorado' ? '<div class="small text-muted">' . e($h['observacao']) . '</div>' : '' ?></td>
                    <td class="small"><?php foreach (array_filter(explode(',', (string) $h['titulos'])) as $tid): ?><a href="#" onclick="event.preventDefault(); abrirDetalhe('/receber/baixar.php?id=<?= (int) $tid ?>')">#<?= (int) $tid ?></a> <?php endforeach; ?></td>
                    <td class="small"><?= e($h['usuario_nome'] ?? 'Sistema') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div>
</div>

<script>
// Depósito com vários cheques: mostra a soma dos marcados contra o valor do depósito.
document.querySelectorAll('.form-cheque').forEach((f) => {
    const alvo = Number(f.dataset.valor), saida = f.querySelector('.soma-marcados');
    if (!saida) return;
    f.addEventListener('change', () => {
        const soma = [...f.querySelectorAll('input[name="titulos[]"]:checked')].reduce((s, c) => s + Number(c.dataset.valor), 0);
        const ok = Math.abs(soma - alvo) < 0.009;
        saida.innerHTML = 'Marcados: <strong class="' + (ok ? 'valor-positivo' : '') + '">' + Moeda.reais(soma) + '</strong> de ' + Moeda.reais(alvo) + (ok ? ' ✓' : '');
    });
});
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

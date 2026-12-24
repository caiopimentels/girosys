<?php
// Prévia da renegociação para imprimir / mandar ao cliente, sem gravar nada.
// Incluído pelo renegociar.php com $titulos, $dados, $original e $dataBase.
if (!isset($dados)) {
    exit;
}
$destino = array_key_exists($dados['destino'] ?? '', destinosEncargos()) ? $dados['destino'] : 'isento';
$encargosPrevia = round(max(0, (float) $dados['encargos']), 2);
$taxaPrevia = round(max(0, (float) $dados['taxa']), 4);
$baseReneg = round($original + ($destino === 'pagador' ? $encargosPrevia : 0), 2);
$linhasPrevia = [];
foreach ($dados['parcelas'] as $p) {
    if (!$p['vencimento'] || $p['valor'] <= 0) {
        continue;
    }
    $principal = $taxaPrevia > 0 ? principalDaParcela((float) $p['valor'], $taxaPrevia, $dataBase, $p['vencimento']) : (float) $p['valor'];
    $linhasPrevia[] = $p + ['dias' => max(0, (int) ((strtotime($p['vencimento']) - strtotime($dataBase)) / 86400)), 'juros' => round($p['valor'] - $principal, 2)];
}
$totalPrevia = round(array_sum(array_column($linhasPrevia, 'valor')), 2);
$jurosPrevia = round(array_sum(array_column($linhasPrevia, 'juros')), 2);
$pagadorNome = $titulos[0]['emitente_nome'] ?? '-';
// Multa e juros de atraso só aparecem para o pagador quando ele é quem paga.
$mostraAtraso = $destino === 'pagador' && $encargosPrevia > 0;
?>
<!doctype html>
<html lang="pt-br">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Proposta de renegociação · <?= e($pagadorNome) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="<?= e(assetUrl('/assets/css/app.css')) ?>" rel="stylesheet">
    <link href="<?= e(assetUrl('/assets/css/sistema.css')) ?>" rel="stylesheet">
    <style>
        body { background: #fff; font-size: .9rem; }
        .folha { max-width: 900px; margin: 0 auto; padding: 1.5rem; }
        @media screen and (max-width: 768px) { .folha { padding: .75rem; } .folha table { display: block; overflow-x: auto; white-space: nowrap; } }
        @media print { .nao-imprimir { display: none !important; } .folha { padding: 0; } @page { margin: 14mm; } }
    </style>
</head>
<body>
<div class="folha">
    <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
        <div>
            <div class="fw-bold fs-5"><?= e(nomeSistema()) ?></div>
            <div class="text-muted">Proposta de renegociação</div>
        </div>
        <div class="text-end">
            <div class="fw-semibold"><?= e($pagadorNome) ?></div>
            <div class="small text-muted">Valores calculados até <?= formatDate($dataBase) ?></div>
            <div class="small text-muted">Emitida em <?= date('d/m/Y H:i') ?></div>
        </div>
    </div>

    <div class="alert alert-warning py-2 small">Prévia sem valor de cobrança: os boletos só são gerados depois da aprovação.</div>

    <h6 class="fw-semibold mt-3">Títulos em aberto</h6>
    <table class="table table-sm align-middle">
        <thead><tr><th>Vencimento</th><th>Nº do documento</th><th class="text-end">Valor</th><?php if ($mostraAtraso): ?><th class="text-end">Atraso</th><th class="text-end">Multa + juros</th><th class="text-end">Atualizado</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($titulos as $t): $a = $t['atualizacao']; ?>
            <tr><td class="text-num"><?= formatDate($t['data_vencimento']) ?></td><td><?= e($t['numero_titulo'] ?: '-') ?></td>
                <td class="text-end text-num"><?= formatMoney($t['valor']) ?></td>
                <?php if ($mostraAtraso): ?><td class="text-end"><?= $a['dias'] ? $a['dias'] . ' dia(s)' : '-' ?></td>
                <td class="text-end text-num"><?= $a['multa'] + $a['juros'] ? formatMoney($a['multa'] + $a['juros']) : '-' ?></td><td class="text-end text-num"><?= formatMoney($a['total']) ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="fw-semibold"><td colspan="2"><?= count($titulos) ?> título(s)</td><td class="text-end text-num"><?= formatMoney($original) ?></td><?php if ($mostraAtraso): ?><td colspan="3"></td><?php endif; ?></tr></tfoot>
    </table>

    <table class="table table-sm w-auto ms-auto mb-4">
        <tr><td>Valor original</td><td class="text-end text-num"><?= formatMoney($original) ?></td></tr>
        <?php if ($mostraAtraso): ?><tr><td>Multa e juros de atraso</td><td class="text-end text-num"><?= formatMoney($encargosPrevia) ?></td></tr><?php endif; ?>
        <?php if ($taxaPrevia > 0): ?><tr><td>Juros do parcelamento (<?= formatDecimal($taxaPrevia) ?>% a.m.)</td><td class="text-end text-num"><?= formatMoney($jurosPrevia) ?></td></tr><?php endif; ?>
        <tr class="fw-bold"><td>Total renegociado</td><td class="text-end text-num"><?= formatMoney($totalPrevia) ?></td></tr>
    </table>

    <h6 class="fw-semibold">Novas parcelas</h6>
    <?php if (!$linhasPrevia): ?>
        <div class="alert alert-danger">Nenhuma parcela informada.</div>
    <?php else: ?>
    <table class="table table-sm align-middle">
        <thead><tr><th>#</th><th>Vencimento</th><?php if ($taxaPrevia > 0): ?><th class="text-end">Juros</th><?php endif; ?><th class="text-end">Valor</th></tr></thead>
        <tbody>
        <?php foreach ($linhasPrevia as $i => $p): ?>
            <tr><td><?= $i + 1 ?>/<?= count($linhasPrevia) ?></td><td class="text-num"><?= formatDate($p['vencimento']) ?></td>
                <?php if ($taxaPrevia > 0): ?><td class="text-end text-num"><?= formatMoney($p['juros']) ?></td><?php endif; ?>
                <td class="text-end text-num fw-semibold"><?= formatMoney($p['valor']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="fw-semibold"><td colspan="2"><?= count($linhasPrevia) ?> parcela(s)</td><?php if ($taxaPrevia > 0): ?><td class="text-end text-num"><?= formatMoney($jurosPrevia) ?></td><?php endif; ?><td class="text-end text-num"><?= formatMoney($totalPrevia) ?></td></tr></tfoot>
    </table>
    <?php endif; ?>
    <?php if (abs(($taxaPrevia > 0 ? $totalPrevia - $jurosPrevia : $totalPrevia) - $baseReneg) > 0.01 + 0.005 * count($linhasPrevia)): ?>
        <div class="alert alert-danger nao-imprimir small">Atenção: as parcelas não fecham com o total a renegociar (<?= formatMoney($baseReneg) ?>). Ajuste antes de gravar.</div>
    <?php endif; ?>

    <div class="text-center mt-4 nao-imprimir">
        <button class="btn btn-brand" onclick="window.print()"><i class="bi bi-printer"></i> Imprimir / salvar PDF</button>
    </div>
</div>
</body>
</html>

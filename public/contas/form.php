<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;
$conta = ['nome' => '', 'banco' => '', 'saldo_inicial' => 0, 'data_saldo_inicial' => date('Y-m-d'), 'cor' => '#16a34a', 'ativo' => 1, 'logo' => null,
    'rendimento_tipo' => 'nenhum', 'rendimento_percentual' => null, 'rendimento_credito' => 'diario', 'rendimento_desde' => null, 'rendimento_ate' => null];

if ($id) {
    $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$id]);
    $conta = $stmt->fetch();
    if (!$conta) {
        flash('danger', 'Conta não encontrada.');
        redirect('/contas/listar.php');
    }
}

$erros = [];
// Refazer os rendimentos a partir de uma data (ex.: depois de lançar algo retroativo).
if ($id && ($_POST['acao'] ?? '') === 'refazer_rendimento') {
    $desde = dataInput('refazer_desde') ?? $conta['rendimento_desde'];
    if ($conta['rendimento_tipo'] === 'nenhum' || !$desde) {
        flash('danger', 'Esta conta não está configurada para render.');
    } else {
        refazerRendimentos($pdo, $id, $desde);
        $novos = processarRendimentos($pdo, $id);
        registrarAtividade('contas_bancarias', 'edicao', 'Rendimentos refeitos desde ' . formatDate($desde) . ' (' . $conta['nome'] . '): ' . formatMoney(array_sum($novos)));
        flash('success', 'Rendimentos refeitos desde ' . formatDate($desde) . ': ' . formatMoney(array_sum($novos)) . ' lançados.');
    }
    redirect('/contas/form.php?id=' . $id . '#rendimento');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $antes = $conta;
    $conta = [
        'nome' => input('nome'),
        'banco' => input('banco'),
        'saldo_inicial' => decimalInput('saldo_inicial'),
        'data_saldo_inicial' => dataInput('data_saldo_inicial') ?? date('Y-m-d'),
        'cor' => preg_match('/^#[0-9a-fA-F]{6}$/', input('cor')) ? input('cor') : '#16a34a',
        'ativo' => isset($_POST['ativo']) ? 1 : 0,
        'rendimento_tipo' => array_key_exists($_POST['rendimento_tipo'] ?? '', tiposRendimento()) ? $_POST['rendimento_tipo'] : 'nenhum',
        'rendimento_percentual' => input('rendimento_percentual') === '' ? null : decimalInput('rendimento_percentual'),
        'rendimento_credito' => ($_POST['rendimento_credito'] ?? '') === 'mensal' ? 'mensal' : 'diario',
        'rendimento_desde' => dataInput('rendimento_desde'),
        'logo' => isset($_POST['remover_logo']) ? null : ($antes['logo'] ?? null),
    ];
    try {
        $conta['logo'] = salvarLogoEnviada('logo', 'banco') ?? $conta['logo'];
    } catch (InvalidArgumentException $e) {
        $erros[] = $e->getMessage();
    }
    if ($conta['nome'] === '') {
        $erros[] = 'Informe o nome da conta.';
    }
    if ($conta['rendimento_tipo'] !== 'nenhum') {
        if (!($conta['rendimento_percentual'] > 0)) {
            $erros[] = 'Informe o percentual do rendimento.';
        }
        $conta['rendimento_desde'] ??= date('Y-m-d');
    } else {
        $conta['rendimento_percentual'] = $conta['rendimento_desde'] = null;
    }
    if (!$erros) {
        $valores = [$conta['nome'], $conta['banco'] ?: null, $conta['saldo_inicial'], $conta['data_saldo_inicial'], $conta['cor'], $conta['ativo'],
            $conta['rendimento_tipo'], $conta['rendimento_percentual'], $conta['rendimento_credito'], $conta['rendimento_desde'], $conta['logo']];
        if ($id) {
            $pdo->prepare('UPDATE contas_bancarias SET nome = ?, banco = ?, saldo_inicial = ?, data_saldo_inicial = ?, cor = ?, ativo = ?,
                    rendimento_tipo = ?, rendimento_percentual = ?, rendimento_credito = ?, rendimento_desde = ?, logo = ? WHERE id = ?')
                ->execute([...$valores, $id]);
        } else {
            $pdo->prepare('INSERT INTO contas_bancarias (nome, banco, saldo_inicial, data_saldo_inicial, cor, ativo, rendimento_tipo, rendimento_percentual, rendimento_credito, rendimento_desde, logo)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute($valores);
            $id = (int) $pdo->lastInsertId();
            $criada = true;
        }
        $rendeuAgora = [];
        if ($conta['rendimento_tipo'] !== 'nenhum') {
            try {
                $rendeuAgora = processarRendimentos($pdo, $id);
            } catch (Throwable $e) {
                error_log('Rendimento conta ' . $id . ': ' . $e->getMessage());
            }
        }
        registrarAtividade('contas_bancarias', empty($criada) ? 'edicao' : 'criacao', (empty($criada) ? 'Conta alterada: ' : 'Conta criada: ') . $conta['nome'] . ' · saldo inicial ' . formatMoney($conta['saldo_inicial']) . ' em ' . formatDate($conta['data_saldo_inicial'])
            . ($conta['rendimento_tipo'] !== 'nenhum' ? ' · rende ' . descricaoRendimento($conta) . ' (' . ($conta['rendimento_credito'] === 'mensal' ? 'crédito mensal' : 'crédito diário') . ') desde ' . formatDate($conta['rendimento_desde']) : '')
            . (!$conta['ativo'] ? ' · inativa' : ''));
        flash('success', 'Conta salva.' . ($rendeuAgora ? ' Rendimento lançado: ' . formatMoney(array_sum($rendeuAgora)) . '.' : ''));
        redirect(isset($_POST['salvar_outra']) ? '/contas/form.php' : '/contas/listar.php');
    }
}

$pageTitle = $id ? $conta['nome'] : 'Nova conta bancária';
$pageBreadcrumb = 'Contas bancárias';
$activeMenu = 'contas';
$pageAction = '<a href="/contas/listar.php" class="btn btn-outline-secondary">Cancelar</a>'
    . (!$id ? '<button type="submit" form="form-conta" name="salvar_outra" value="1" class="btn btn-outline-secondary">Salvar e cadastrar outra</button>' : '')
    . '<button type="submit" form="form-conta" class="btn btn-brand"><i class="bi bi-check-lg"></i> Salvar</button>';
require __DIR__ . '/../../includes/layout_header.php';
if ($id) {
    $contaAbaId = $id;
    $contaAba = 'dados';
    require __DIR__ . '/../../includes/abas_conta_bancaria.php';
}
?>

<?php if (isset($_GET['primeira'])): ?>
    <div class="alert alert-success">Acesso criado! Comece cadastrando suas contas (Banco Inter, Mercado Pago, Bradesco...) com o saldo de hoje.</div>
<?php endif; ?>
<?php if ($erros): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($erros as $erro): ?><li><?= e($erro) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" id="form-conta" enctype="multipart/form-data" style="max-width: 760px;">
    <div class="secao">
        <div class="secao-titulo"><i class="bi bi-bank"></i> Dados da conta</div>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label">Nome da conta *</label><input type="text" name="nome" class="form-control" required autofocus placeholder="Ex.: Banco Inter" value="<?= e($conta['nome']) ?>"></div>
            <div class="col-md-4"><label class="form-label">Banco / detalhes</label><input type="text" name="banco" class="form-control" placeholder="Ag. / conta" value="<?= e($conta['banco']) ?>"></div>
            <div class="col-md-2"><label class="form-label">Cor</label><input type="color" name="cor" class="form-control form-control-color w-100" value="<?= e($conta['cor']) ?>"></div>
            <div class="col-md-4"><label class="form-label">Saldo inicial (R$)</label><input type="text" name="saldo_inicial" class="form-control" data-moeda inputmode="decimal" value="<?= formatDecimal($conta['saldo_inicial']) ?>"></div>
            <div class="col-md-4"><label class="form-label">Saldo inicial em</label><input type="date" name="data_saldo_inicial" class="form-control" value="<?= e($conta['data_saldo_inicial']) ?>"></div>
            <div class="col-md-4 d-flex align-items-end">
                <div class="form-check mb-2"><input type="checkbox" name="ativo" class="form-check-input" id="ativo" <?= $conta['ativo'] ? 'checked' : '' ?>><label class="form-check-label" for="ativo">Conta ativa</label></div>
            </div>
            <div class="col-12 d-flex align-items-center gap-3">
                <?= marcaLogo($conta['logo'], null, 'grande') ?: '<span class="logo-marca grande d-inline-flex align-items-center justify-content-center text-muted"><i class="bi bi-image"></i></span>' ?>
                <div class="flex-grow-1"><label class="form-label mb-1">Logo</label>
                    <input type="file" name="logo" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp">
                    <div class="form-text">PNG, JPG ou WEBP, até 1 MB. Quadrada fica melhor.<?php if ($conta['logo']): ?> <label class="ms-2"><input type="checkbox" name="remover_logo" class="form-check-input"> remover a logo</label><?php endif; ?></div></div>
            </div>
            <div class="col-12 form-text">O saldo da conta é o saldo inicial + entradas − saídas lançadas no sistema a partir daí.</div>
        </div>
    </div>

    <div class="secao" id="rendimento">
        <div class="secao-titulo"><i class="bi bi-piggy-bank"></i> Rendimento</div>
        <div class="row g-3">
            <div class="col-md-4"><label class="form-label">A conta rende?</label>
                <select name="rendimento_tipo" class="form-select" id="rendimento-tipo">
                    <?php foreach (tiposRendimento() as $k => $rotulo): ?><option value="<?= $k ?>" <?= $conta['rendimento_tipo'] === $k ? 'selected' : '' ?>><?= e($rotulo) ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-md-2 campo-rendimento"><label class="form-label" id="rendimento-rotulo"><?= $conta['rendimento_tipo'] === 'prefixado' ? '% ao mês' : '% do CDI' ?></label>
                <input type="text" name="rendimento_percentual" class="form-control" inputmode="decimal" placeholder="<?= $conta['rendimento_tipo'] === 'prefixado' ? '1,00' : '120' ?>" value="<?= $conta['rendimento_percentual'] !== null ? formatDecimal((float) $conta['rendimento_percentual']) : '' ?>"></div>
            <div class="col-md-3 campo-rendimento"><label class="form-label">Crédito</label>
                <select name="rendimento_credito" class="form-select">
                    <option value="diario" <?= $conta['rendimento_credito'] !== 'mensal' ? 'selected' : '' ?>>Todo dia útil</option>
                    <option value="mensal" <?= $conta['rendimento_credito'] === 'mensal' ? 'selected' : '' ?>>No fim do mês</option>
                </select></div>
            <div class="col-md-3 campo-rendimento"><label class="form-label">Rende desde</label><input type="date" name="rendimento_desde" class="form-control" value="<?= e((string) ($conta['rendimento_desde'] ?? date('Y-m-d'))) ?>"></div>
            <div class="col-12 form-text campo-rendimento">O sistema lança o rendimento no extrato sozinho, com o saldo do fim de cada dia (CDI do Banco Central). Valores brutos, antes do imposto de renda.
                <?php if (!empty($conta['rendimento_ate'])): ?><br>Calculado até <?= formatDate($conta['rendimento_ate']) ?>.<?php endif; ?></div>
        </div>
    </div>
</form>

<?php if ($id && $conta['rendimento_tipo'] !== 'nenhum'): ?>
<form method="post" class="d-flex flex-wrap align-items-end gap-2 mb-4" style="max-width: 760px;" onsubmit="return confirm('Apagar os rendimentos lançados a partir dessa data e calcular de novo?');">
    <input type="hidden" name="acao" value="refazer_rendimento">
    <div><label class="form-label small text-muted mb-1">Lançou algo com data antiga? Refazer os rendimentos desde</label>
        <input type="date" name="refazer_desde" class="form-control form-control-sm" value="<?= e((string) $conta['rendimento_desde']) ?>"></div>
    <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat"></i> Refazer rendimentos</button>
</form>
<?php endif; ?>
<script>
(() => {
    const tipo = document.getElementById('rendimento-tipo');
    const mostrar = () => {
        document.querySelectorAll('.campo-rendimento').forEach((el) => el.classList.toggle('d-none', tipo.value === 'nenhum'));
        document.getElementById('rendimento-rotulo').textContent = tipo.value === 'prefixado' ? '% ao mês' : '% do CDI';
    };
    tipo.addEventListener('change', mostrar);
    mostrar();
})();
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

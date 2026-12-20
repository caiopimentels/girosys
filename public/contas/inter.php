<?php
// Aba "API do banco" da conta: integração com o Banco Inter (credenciais,
// certificado e teste de conexão). O webhook fica na aba própria.
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirAdmin();

$pdo = getDB();
$id = (int) ($_GET['id'] ?? 0);
$conta = contaBancaria($pdo, $id);
if (!$conta) {
    flash('danger', 'Conta não encontrada.');
    redirect('/contas/listar.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? 'salvar';
    try {
        if ($acao === 'salvar') {
            $ativa = isset($_POST['ativa']);
            $segredo = input('client_secret');
            $antes = ['integracao' => $conta['integracao'], 'inter_ambiente' => $conta['inter_ambiente'], 'inter_client_id' => $conta['inter_client_id'], 'inter_conta_corrente' => $conta['inter_conta_corrente'], 'funcoes' => funcoesContaInter($conta), 'inter_boleto_automatico' => $conta['inter_boleto_automatico'] ? 'sim' : 'não', 'inter_dias_expiracao' => (int) $conta['inter_dias_expiracao']];
            $boletos = isset($_POST['fz_boletos']);
            $funcoes = ['inter_boletos' => $boletos ? 1 : 0, 'inter_cheques' => isset($_POST['fz_cheques']) ? 1 : 0, 'inter_depositos' => isset($_POST['fz_depositos']) ? 1 : 0];
            $diasExpiracao = max(0, min(60, (int) ($_POST['dias_expiracao'] ?? 60)));
            $pdo->prepare('UPDATE contas_bancarias SET integracao = ?, inter_ambiente = ?, inter_client_id = ?, inter_conta_corrente = ?, inter_boletos = ?, inter_cheques = ?, inter_depositos = ?, inter_boleto_automatico = ?, inter_dias_expiracao = ?, inter_token = NULL, inter_token_extrato = NULL' . ($segredo !== '' ? ', inter_client_secret = ?' : '') . ' WHERE id = ?')
                ->execute(array_merge([$ativa ? 'inter' : 'nenhuma', input('ambiente') === 'sandbox' ? 'sandbox' : 'producao', input('client_id') ?: null, input('conta_corrente') ?: null, ...array_values($funcoes), $boletos && isset($_POST['boleto_automatico']) ? 1 : 0, $diasExpiracao],
                    $segredo !== '' ? [criptografar($segredo)] : [], [$id]));
            salvarCertificadoInter($pdo, $id, $_FILES['certificado'] ?? [], $_FILES['chave'] ?? []);
            $depois = ['integracao' => $ativa ? 'inter' : 'nenhuma', 'inter_ambiente' => input('ambiente') === 'sandbox' ? 'sandbox' : 'producao', 'inter_client_id' => input('client_id'), 'inter_conta_corrente' => input('conta_corrente'), 'funcoes' => funcoesContaInter($funcoes + ['integracao' => 'inter']), 'inter_boleto_automatico' => $boletos && isset($_POST['boleto_automatico']) ? 'sim' : 'não', 'inter_dias_expiracao' => $diasExpiracao];
            $enviados = array_filter(['client secret' => $segredo !== '', 'certificado' => ($_FILES['certificado']['error'] ?? 4) === UPLOAD_ERR_OK, 'chave' => ($_FILES['chave']['error'] ?? 4) === UPLOAD_ERR_OK]);
            registrarAtividade('contas_bancarias', 'integracao', 'API do Inter da conta ' . $conta['nome'] . ': ' . descreverAlteracoes($antes, $depois, ['integracao' => 'Integração', 'inter_ambiente' => 'Ambiente', 'inter_client_id' => 'Client ID', 'inter_conta_corrente' => 'Conta corrente', 'funcoes' => 'Faz', 'inter_boleto_automatico' => 'Boleto automático nas operações', 'inter_dias_expiracao' => 'Dias para expirar o boleto'])
                . ($enviados ? ' · novo(s): ' . implode(', ', array_keys($enviados)) : ''));
            flash('success', 'Integração salva.' . (($falta = pendenciasInter(contaBancaria($pdo, $id))) ? ' Ainda falta: ' . implode(', ', $falta) . '.' : ' Agora teste a conexão.'));
        } elseif ($acao === 'testar') {
            $passos = testarApiInter($pdo, $conta);
            $_SESSION['teste_api_' . $id] = ['quando' => date('Y-m-d H:i:s'), 'passos' => $passos];
            $falhou = in_array(false, array_column($passos, 1), true);
            registrarAtividade('contas_bancarias', 'integracao', 'Teste da API do Inter na conta ' . $conta['nome'] . ': ' . ($falhou ? 'com falha' : 'ok')
                . ' · ' . implode('; ', array_map(fn ($p) => $p[0] . ' ' . ($p[1] === true ? 'ok' : ($p[1] === false ? 'FALHOU' : 'aviso')), $passos)));
            if ($falhou) {
                redirect('/contas/inter.php?id=' . $id . '#teste-api');
            }
            flash('success', 'Teste da API concluído — veja o resultado de cada passo abaixo.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('/contas/inter.php?id=' . $id);
}

$falta = pendenciasInter($conta);

$pageTitle = $conta['nome'];
$pageBreadcrumb = 'Administração · Contas bancárias · API do banco';
$activeMenu = 'configuracoes';
$pageAction = '<a href="/configuracoes/contas.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Contas bancárias</a>'
    . '<button type="submit" form="form-inter" class="btn btn-brand"><i class="bi bi-check-lg"></i> Salvar</button>';
require __DIR__ . '/../../includes/layout_header.php';
$abaAtiva = 'contas';
require __DIR__ . '/../../includes/abas_configuracoes.php';
$contaAbaId = $id;
$contaAba = 'api';
require __DIR__ . '/../../includes/abas_conta_bancaria.php';
?>

<div style="max-width: 900px;">
    <div class="alert <?= contaTemInter($conta) && !$falta ? 'alert-success' : 'alert-light border' ?> small">
        <?php if (!contaTemInter($conta)): ?>
            Integração desligada. Para emitir boleto (com Pix) ou ler o extrato dos cheques por esta conta, ative e preencha os dados abaixo.
        <?php elseif ($falta): ?>
            Falta configurar: <strong><?= e(implode(', ', $falta)) ?></strong>.
        <?php elseif (!contaEmiteBoletos($conta)): ?>
            <i class="bi bi-check-circle"></i> Integração ligada para: <strong><?= e(funcoesContaInter($conta)) ?></strong> · não emite boletos. Teste a conexão abaixo.
        <?php else: ?>
            <i class="bi bi-check-circle"></i> Ligada para: <strong><?= e(funcoesContaInter($conta)) ?></strong>. Pronta para emitir boletos (<?= $conta['inter_ambiente'] === 'sandbox' ? 'sandbox — teste' : 'produção' ?>).
            <?= $conta['webhook_registrado_em'] ? 'Webhook registrado em ' . formatDateTime($conta['webhook_registrado_em']) . '.' : 'Falta <a href="/contas/webhook.php?id=' . (int) $id . '">registrar o webhook</a> para a baixa automática.' ?>
        <?php endif; ?>
    </div>

    <form method="post" id="form-inter" enctype="multipart/form-data" autocomplete="off">
        <input type="hidden" name="acao" value="salvar">
        <div class="secao">
            <div class="secao-titulo"><i class="bi bi-key"></i> Credenciais</div>
            <p class="small text-muted">No Internet Banking do Inter: <strong>Integrar › Nova integração</strong>. Para boletos, marque a API de <strong>Cobrança (boleto com Pix)</strong> com leitura e escrita; para os cheques, <strong>Consultar extrato e saldo</strong>. Baixe a chave (.key) e o certificado (.crt).</p>
            <div class="row g-3">
                <div class="col-12"><label class="form-check"><input type="checkbox" class="form-check-input" name="ativa" <?= contaTemInter($conta) ? 'checked' : '' ?>> Ligar a integração com o Banco Inter nesta conta</label>
                    <div class="mt-2 ms-4">
                        <div class="small fw-semibold mb-1">O que esta conta faz pelo Inter:</div>
                        <label class="form-check"><input type="checkbox" class="form-check-input" name="fz_boletos" <?= $conta['inter_boletos'] ? 'checked' : '' ?>> <strong>Emitir e baixar boletos</strong> <span class="text-muted">(cobrança com Pix; permissão de boletos no Inter)</span></label>
                        <label class="form-check"><input type="checkbox" class="form-check-input" name="fz_cheques" <?= $conta['inter_cheques'] ? 'checked' : '' ?>> <strong>Baixar cheques</strong> pelo extrato <span class="text-muted">(permissão "Consultar extrato e saldo")</span></label>
                        <label class="form-check"><input type="checkbox" class="form-check-input" name="fz_depositos" <?= $conta['inter_depositos'] ? 'checked' : '' ?>> <strong>Baixar boletos de depósito</strong> pelo extrato <span class="text-muted">(vários títulos num boleto só; mesma permissão do extrato)</span></label>
                        <div class="form-text mt-0">O extrato é lido uma vez por dia, no horário da aba Conferir boletos (padrão 09:00).</div>
                    </div>
                    <div class="so-boleto">
                    <label class="form-check mt-1"><input type="checkbox" class="form-check-input" name="boleto_automatico" <?= $conta['inter_boleto_automatico'] ? 'checked' : '' ?>> Ao gravar uma operação, <strong>registrar sozinho os boletos</strong> dos títulos que caem nesta conta
                        <span class="form-text d-block mt-0">Só tipos que registram boleto (Cadastros › Tipos de recebimento) e com o cadastro do pagador completo. Dá para desmarcar na hora, na tela da operação.</span></label></div></div>
                <div class="col-md-4 so-boleto"><label class="form-label">Expiração do boleto</label>
                    <div class="input-group"><input type="number" name="dias_expiracao" class="form-control" min="0" max="60" required value="<?= (int) $conta['inter_dias_expiracao'] ?>"><span class="input-group-text">dias após o vencimento</span></div></div>
                <div class="col-md-8 align-self-end so-boleto"><div class="form-text">Até quando o boleto ainda pode ser pago depois de vencido (de 0 a 60). Passado isso, o Inter dá baixa sozinho e ele aparece como <strong>expirado</strong> — aí use <strong>Prorrogar</strong> no título para gerar outro. Vale para os boletos emitidos daqui para frente.</div></div>
                <div class="col-md-4"><label class="form-label">Ambiente</label>
                    <select name="ambiente" class="form-select"><option value="producao" <?= $conta['inter_ambiente'] === 'producao' ? 'selected' : '' ?>>Produção</option><option value="sandbox" <?= $conta['inter_ambiente'] === 'sandbox' ? 'selected' : '' ?>>Sandbox (teste)</option></select></div>
                <div class="col-md-8"><label class="form-label">Client ID</label><input type="text" name="client_id" class="form-control" value="<?= e($conta['inter_client_id']) ?>"></div>
                <div class="col-md-8"><label class="form-label">Client Secret</label><input type="password" name="client_secret" class="form-control" autocomplete="new-password" placeholder="<?= $conta['inter_client_secret'] ? '•••••••• guardado (deixe vazio para manter)' : '' ?>"></div>
                <div class="col-md-4"><label class="form-label">Conta corrente <span class="text-muted small">(se tiver mais de uma)</span></label><input type="text" name="conta_corrente" class="form-control" inputmode="numeric" value="<?= e($conta['inter_conta_corrente']) ?>"></div>
            </div>
        </div>
        <div class="secao">
            <div class="secao-titulo"><i class="bi bi-shield-lock"></i> Certificado</div>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label">Certificado (.crt)</label><input type="file" name="certificado" class="form-control" accept=".crt,.pem">
                    <div class="form-text"><?= $conta['inter_certificado'] && is_file($conta['inter_certificado']) ? '<i class="bi bi-check-circle valor-positivo"></i> enviado' : 'não enviado' ?></div></div>
                <div class="col-md-6"><label class="form-label">Chave (.key)</label><input type="file" name="chave" class="form-control" accept=".key,.pem">
                    <div class="form-text"><?= $conta['inter_chave'] && is_file($conta['inter_chave']) ? '<i class="bi bi-check-circle valor-positivo"></i> enviada' : 'não enviada' ?></div></div>
                <div class="col-12 form-text">Os arquivos ficam em <code>storage/</code>, fora da pasta pública; o Client Secret fica criptografado.</div>
            </div>
        </div>
    </form>

    <?php $teste = $_SESSION['teste_api_' . $id] ?? null; ?>
    <div class="secao" id="teste-api">
        <div class="secao-titulo"><i class="bi bi-plug"></i> Testar a API</div>
        <form method="post" class="d-flex flex-wrap align-items-center gap-2 mb-2" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = '<span class=&quot;spinner-border spinner-border-sm&quot;></span> Testando...';">
            <input type="hidden" name="acao" value="testar">
            <button class="btn btn-brand" <?= contaTemInter($conta) && !$falta ? '' : 'disabled' ?>><i class="bi bi-plug"></i> Testar API</button>
            <span class="small text-muted">
                <?php if (!contaTemInter($conta) || $falta): ?>
                    Salve antes a integração completa (ativar, Client ID, Client Secret, certificado e chave).
                <?php else: ?>
                    <?= contaEmiteBoletos($conta) ? 'Confere certificado e chave, pede um token, lê os boletos e o webhook — não emite nada.' : 'Confere certificado e chave, pede um token do extrato e lê os últimos 7 dias — não baixa nada.' ?> Tudo fica na <a href="/contas/auditoria.php?id=<?= (int) $id ?>">Auditoria do banco</a>.
                <?php endif; ?>
            </span>
        </form>
        <?php if ($teste): ?>
            <div class="small text-muted mb-1">Último teste: <?= formatDateTime($teste['quando']) ?></div>
            <ul class="list-group">
                <?php foreach ($teste['passos'] as [$tituloPasso, $ok, $detalhe]): ?>
                    <li class="list-group-item d-flex gap-2 align-items-start">
                        <i class="bi <?= $ok === true ? 'bi-check-circle-fill text-success' : ($ok === false ? 'bi-x-circle-fill text-danger' : 'bi-exclamation-circle-fill text-warning') ?> mt-1"></i>
                        <div><div class="fw-semibold"><?= e($tituloPasso) ?></div><div class="small <?= $ok === false ? 'text-danger' : 'text-muted' ?>"><?= e($detalhe) ?></div></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<script>
// Sem "Emitir e baixar boletos": esconde o que é de boleto.
function mostrarOpcoesBoleto() {
    const soExtrato = !document.querySelector('input[name=fz_boletos]').checked;
    document.querySelectorAll('.so-boleto').forEach((el) => (el.hidden = soExtrato));
}
document.querySelector('input[name=fz_boletos]').addEventListener('change', mostrarOpcoesBoleto);
mostrarOpcoesBoleto();
</script>

<?php require __DIR__ . '/../../includes/layout_footer.php'; ?>

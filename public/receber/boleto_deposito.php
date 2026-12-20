<?php
// Boleto de depósito: um boleto do Inter que junta vários títulos. O nosso
// número dele fica em cada título marcado; quando o pagamento aparece no
// extrato (rotina das 09:00 ou "Ler extrato agora"), todos baixam juntos.
// Número em branco tira a marcação. Ver includes/cheques_extrato.php.
require_once __DIR__ . '/../../includes/bootstrap.php';
exigirLogin();
exigirPermissaoAcao('baixar_receber', 'Seu perfil não pode dar baixa em títulos.');

$voltar = str_starts_with((string) input('voltar'), '/receber/') ? input('voltar') : '/receber/listar.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($voltar);
}
$pdo = getDB();
$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
$numero = apenasDigitos(input('numero'));
if (!$ids) {
    flash('danger', 'Marque ao menos um título.');
    redirect($voltar);
}
if ($numero !== '' && strlen(ltrim($numero, '0')) < 6) {
    flash('danger', 'Digite o nosso número do boleto de depósito (pelo menos 6 dígitos).');
    redirect($voltar);
}

$buscar = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id WHERE r.id = ?');
$marcados = $pulados = [];
foreach ($ids as $id) {
    $buscar->execute([$id]);
    $t = $buscar->fetch();
    if (!$t) {
        continue;
    }
    if (!in_array($t['status'], ['pendente', 'devolvido'], true)) {
        $pulados[] = '#' . $t['id'] . ' não está em aberto';
        continue;
    }
    $pdo->prepare('UPDATE contas_receber SET boleto_deposito = ? WHERE id = ?')->execute([$numero ?: null, $t['id']]);
    $marcados[] = $t;
}
if ($marcados) {
    $soma = array_sum(array_map(fn ($t) => (float) $t['valor'], $marcados));
    registrarAtividade('contas_receber', 'edicao', ($numero ? 'Boleto de depósito nº ' . $numero . ' marcado em ' : 'Boleto de depósito tirado de ')
        . count($marcados) . ' título(s) (' . formatMoney($soma) . '): ' . implode(', ', array_map(fn ($t) => '#' . $t['id'] . ' ' . ($t['emitente_nome'] ?? ''), $marcados)));
    flash('success', $numero
        ? count($marcados) . ' título(s) no boleto de depósito nº ' . $numero . ' (soma ' . formatMoney($soma) . '). Quando o pagamento aparecer no extrato do Inter, eles baixam juntos.'
        : 'Boleto de depósito tirado de ' . count($marcados) . ' título(s).');
}
// Título com boleto próprio ainda valendo no banco: o pagador pode pagar os dois.
$comBoleto = array_filter($marcados, fn ($t) => $numero && $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true));
if ($comBoleto) {
    flash('warning', count($comBoleto) . ' destes título(s) ainda têm o boleto próprio registrado no Inter (' . implode(', ', array_map(fn ($t) => '#' . $t['id'], $comBoleto)) . '): cancele no título, para o pagador não pagar duas vezes.');
}
if ($pulados) {
    flash('warning', 'Ficaram de fora: ' . implode(' · ', $pulados));
}
redirect($voltar);

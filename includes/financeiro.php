<?php

/** Lança entrada/saída no extrato da conta. Devolve o id do lançamento. */
function lancarMovimentacao(PDO $pdo, int $contaId, string $data, string $tipo, float $valor, string $descricao, string $origem, ?int $origemId = null): int
{
    $pdo->prepare(
        'INSERT INTO movimentacoes (conta_id, data, tipo, valor, descricao, origem, origem_id) VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$contaId, $data, $tipo, round($valor, 2), mb_substr($descricao, 0, 255), $origem, $origemId]);
    return (int) $pdo->lastInsertId();
}

/** Apaga os lançamentos de extrato de uma origem (estorno). */
function removerMovimentacoes(PDO $pdo, string $origem, int $origemId): void
{
    $pdo->prepare('DELETE FROM movimentacoes WHERE origem = ? AND origem_id = ?')->execute([$origem, $origemId]);
}

/**
 * Contas com saldo. $ate = considera só lançamentos até essa data (inclusive);
 * sem ela, o saldo de hoje incluindo lançamentos com data futura.
 */
function contasComSaldo(PDO $pdo, bool $somenteAtivas = true, ?string $ate = null): array
{
    $filtroData = $ate ? 'AND m.data <= ' . $pdo->quote($ate) : '';
    $sql = "SELECT c.*,
                   c.saldo_inicial
                   + COALESCE(SUM(CASE WHEN m.tipo = 'entrada' THEN m.valor END), 0)
                   - COALESCE(SUM(CASE WHEN m.tipo = 'saida' THEN m.valor END), 0) AS saldo
            FROM contas_bancarias c
            LEFT JOIN movimentacoes m ON m.conta_id = c.id {$filtroData}
            " . ($somenteAtivas ? 'WHERE c.ativo = 1' : '') . '
            GROUP BY c.id
            ORDER BY c.ativo DESC, c.nome';
    return $pdo->query($sql)->fetchAll();
}

function saldoGlobal(PDO $pdo): float
{
    return array_sum(array_map(fn ($c) => (float) $c['saldo'], contasComSaldo($pdo)));
}

/** Tipos de recebimento (Cadastros › Tipos de recebimento): chave => nome. Sem $todos, só os ativos. */
function tiposTitulo(bool $todos = false): array
{
    static $cache = null;
    $cache ??= getDB()->query('SELECT tipo, nome, ativo FROM tipos_recebimento ORDER BY ordem, nome')->fetchAll();
    $tipos = [];
    foreach ($cache as $t) {
        if ($todos || $t['ativo']) {
            $tipos[$t['tipo']] = $t['nome'];
        }
    }
    return $tipos;
}

/** Tipos que registram boleto no banco (Cadastros › Tipos de recebimento › "Registra boleto"). */
function tiposComBoleto(PDO $pdo): array
{
    return array_keys(array_filter(configRecebimento($pdo), fn ($c) => !empty($c['gera_boleto'])));
}

function tipoTituloLabel(string $tipo): string
{
    return tiposTitulo(true)[$tipo] ?? ucfirst($tipo);
}

/** Tipos ativos + o do título (se foi desativado depois), para os campos de edição. */
function tiposParaCampo(?string $atual = null): array
{
    $tipos = tiposTitulo();
    if ($atual !== null && !isset($tipos[$atual])) {
        $tipos[$atual] = tipoTituloLabel($atual) . ' (inativo)';
    }
    return $tipos;
}

/** Status para mostrar: pendente com vencimento passado vira "vencido". */
function statusTelaReceber(array $c): string
{
    if ($c['status'] === 'pendente' && $c['data_vencimento'] < date('Y-m-d')) {
        return 'vencido';
    }
    return $c['status'];
}

function statusTelaPagar(array $c): string
{
    if ($c['status'] === 'pendente' && $c['data_vencimento'] < date('Y-m-d')) {
        return 'vencido';
    }
    if ($c['status'] === 'pendente' && (float) ($c['valor_pago'] ?? 0) > 0) {
        return 'parcial';
    }
    return $c['status'];
}

/** Situação com os dias de atraso: "Vencido há 32 dias", "Devolvido há 32 dias". */
function badgeStatusAtraso(string $status, int $dias): string
{
    if ($dias > 0 && in_array($status, ['vencido', 'devolvido'], true)) {
        return '<span class="badge text-bg-danger">' . ($status === 'vencido' ? 'Vencido' : 'Devolvido') . ' há ' . $dias . ' dia' . ($dias > 1 ? 's' : '') . '</span>';
    }
    return badgeStatus($status);
}

function badgeStatus(string $status): string
{
    [$classe, $rotulo] = match ($status) {
        'pendente' => ['text-bg-warning', 'Pendente'],
        'vencido' => ['text-bg-danger', 'Vencido'],
        'recebido' => ['text-bg-success', 'Recebido'],
        'pago', 'paga' => ['text-bg-success', 'Pago'],
        'devolvido' => ['text-bg-danger', 'Devolvido'],
        'cancelado' => ['text-bg-secondary', 'Cancelado'],
        'renegociado' => ['text-bg-secondary', 'Renegociado'],
        'transferido' => ['text-bg-secondary', 'Devolvido ao cliente'],
        'aberta' => ['text-bg-warning', 'Em aberto'],
        'parcial' => ['text-bg-info', 'Pago em parte'],
        default => ['text-bg-light', ucfirst($status)],
    };
    return '<span class="badge ' . $classe . '">' . $rotulo . '</span>';
}

// ---------------------------------------------------------------
// Baixas de contas a receber e a pagar
// ---------------------------------------------------------------

/**
 * Boleto lançado com o nosso número no campo Nº (só dígitos): copia para o
 * campo próprio, que é por onde a planilha/API do banco acha o título.
 */
function copiarNossoNumero(PDO $pdo, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids) {
        $pdo->prepare("UPDATE contas_receber SET boleto_nosso_numero = numero_titulo
            WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND tipo = 'boleto' AND boleto_nosso_numero IS NULL AND numero_titulo REGEXP '^[0-9]{6,}$'")
            ->execute($ids);
    }
}

function baixarReceber(PDO $pdo, array $titulo, string $data, float $valor, int $contaId): void
{
    $pdo->prepare(
        "UPDATE contas_receber SET status = 'recebido', data_recebimento = ?, valor_recebido = ?, acrescimo = ?, conta_recebimento_id = ? WHERE id = ?"
    )->execute([$data, $valor, $valor > $titulo['valor'] ? round($valor - $titulo['valor'], 2) : null, $contaId, $titulo['id']]);
    lancarMovimentacao($pdo, $contaId, $data, 'entrada', $valor, 'Recebimento: ' . descricaoReceber($pdo, $titulo), 'receber', (int) $titulo['id']);
}

/** Pago por boleto/Pix e confirmado pelo banco: a baixa é imutável (como no UniPHD). */
function baixaConfirmadaPeloBanco(array $titulo): bool
{
    return $titulo['status'] === 'recebido' && ($titulo['boleto_situacao'] ?? null) === 'RECEBIDO';
}

/** Volta o título para pendente (ou devolvido, se já tinha voltado antes) e tira do extrato. */
function estornarReceber(PDO $pdo, array $titulo): void
{
    if (baixaConfirmadaPeloBanco($titulo)) {
        throw new InvalidArgumentException('Este título foi pago por boleto/Pix e confirmado pelo banco: a baixa não pode ser estornada.');
    }
    removerMovimentacoes($pdo, 'receber', (int) $titulo['id']);
    $pdo->prepare(
        'UPDATE contas_receber SET status = ?, data_recebimento = NULL, valor_recebido = NULL, acrescimo = NULL, conta_recebimento_id = NULL WHERE id = ?'
    )->execute([$titulo['vezes_devolvido'] > 0 ? 'devolvido' : 'pendente', $titulo['id']]);
}

/**
 * Marca devolvido — de novo também (cheque reapresentado que volta, alínea
 * 12): cada devolução fica no motivo com a data ("11 em 31/12/2026; 12 em ...").
 */
function devolverReceber(PDO $pdo, array $titulo, string $data, string $motivo): void
{
    $registro = trim(($motivo ?: 'sem motivo') . ' em ' . formatDate($data));
    $historico = $titulo['motivo_devolucao'] ? $titulo['motivo_devolucao'] . '; ' . $registro : $registro;
    $pdo->prepare(
        "UPDATE contas_receber SET status = 'devolvido', devolvido_em = ?, motivo_devolucao = ?, vezes_devolvido = vezes_devolvido + 1 WHERE id = ?"
    )->execute([$data, mb_substr($historico, 0, 200), $titulo['id']]);
}

/** Alíneas de devolução de cheque mais comuns (para a lista do campo motivo). */
function alineasDevolucao(): array
{
    return [
        '11' => 'Sem fundos – 1ª apresentação', '12' => 'Sem fundos – 2ª apresentação', '13' => 'Conta encerrada', '14' => 'Prática espúria',
        '20' => 'Folha cancelada por solicitação do correntista', '21' => 'Contra-ordem / oposição ao pagamento', '22' => 'Divergência ou insuficiência de assinatura',
        '28' => 'Contra-ordem por furto ou roubo', '31' => 'Erro formal de preenchimento', '35' => 'Cheque fraudado', '43' => 'Cheque devolvido anteriormente (21, 22, 23...)',
        '44' => 'Cheque prescrito', '48' => 'Cheque acima de R$ 100 sem nominal', '49' => 'Remessa nula',
    ];
}

/**
 * Devolve o título para o cliente: sai do contas a receber (transferido) e
 * vira um repasse em aberto dele, sem dinheiro saindo de conta — como se eu
 * tivesse passado esse valor a ele. Corrige pela taxa e entra na próxima operação.
 */
function transferirParaCliente(PDO $pdo, array $titulo, string $data, float $valor): int
{
    if (empty($titulo['cliente_id'])) {
        throw new InvalidArgumentException('Este título não tem cliente para quem devolver.');
    }
    if ($valor <= 0) {
        throw new InvalidArgumentException('Informe o valor que fica com o cliente.');
    }
    $descricao = tipoTituloLabel($titulo['tipo']) . ' devolvido' . ($titulo['numero_titulo'] ? ' nº ' . $titulo['numero_titulo'] : '')
        . (!empty($titulo['emitente_nome']) ? ' · ' . $titulo['emitente_nome'] : '');
    $repasseId = registrarAdiantamento($pdo, (int) $titulo['cliente_id'], $data, $valor, null, $descricao);
    $pdo->prepare('UPDATE adiantamentos SET titulo_origem_id = ? WHERE id = ?')->execute([$titulo['id'], $repasseId]);
    $pdo->prepare("UPDATE contas_receber SET status = 'transferido', data_recebimento = ?, valor_recebido = ? WHERE id = ?")
        ->execute([$data, round($valor, 2), $titulo['id']]);
    return $repasseId;
}

/** Desfaz a devolução para o cliente, enquanto o repasse não entrou numa operação. */
function desfazerTransferencia(PDO $pdo, array $titulo): void
{
    $stmt = $pdo->prepare('SELECT * FROM adiantamentos WHERE titulo_origem_id = ?');
    $stmt->execute([$titulo['id']]);
    $repasse = $stmt->fetch();
    if ($repasse && (float) $repasse['valor_utilizado'] > 0) {
        throw new InvalidArgumentException('O repasse gerado já entrou numa operação. Exclua aquela operação primeiro.');
    }
    if ($repasse) {
        $pdo->prepare('DELETE FROM adiantamentos WHERE id = ?')->execute([$repasse['id']]);
    }
    $pdo->prepare('UPDATE contas_receber SET status = ?, data_recebimento = NULL, valor_recebido = NULL WHERE id = ?')
        ->execute([$titulo['vezes_devolvido'] > 0 ? 'devolvido' : 'pendente', $titulo['id']]);
}

function descricaoReceber(PDO $pdo, array $titulo): string
{
    $partes = [tipoTituloLabel($titulo['tipo'])];
    if (!empty($titulo['numero_titulo'])) {
        $partes[] = 'nº ' . $titulo['numero_titulo'];
    }
    if (!empty($titulo['emitente_id'])) {
        $stmt = $pdo->prepare('SELECT nome FROM pessoas WHERE id = ?');
        $stmt->execute([$titulo['emitente_id']]);
        $partes[] = (string) $stmt->fetchColumn();
    }
    if (!empty($titulo['descricao'])) {
        $partes[] = $titulo['descricao'];
    }
    return implode(' · ', $partes);
}

// ---------------------------------------------------------------
// Pagamentos de despesas (origem 'pagar') e faturas de cartão ('fatura').
// Cada parte paga é uma saída no extrato da conta de onde saiu: dá para
// pagar em partes, de contas diferentes, e estornar cada parte sozinha.
// O "pago" é sempre a soma dessas saídas.
// ---------------------------------------------------------------

/** Valor total devido: o valor da despesa ou a soma das parcelas da fatura. */
function totalDevido(PDO $pdo, string $origem, int $id): float
{
    if ($origem === 'fatura') {
        return totalFatura($pdo, $id);
    }
    $stmt = $pdo->prepare('SELECT valor FROM contas_pagar WHERE id = ?');
    $stmt->execute([$id]);
    return (float) $stmt->fetchColumn();
}

/** Partes já pagas (lançamentos no extrato), com o nome da conta. */
function pagamentosFeitos(PDO $pdo, string $origem, int $id): array
{
    $stmt = $pdo->prepare(
        'SELECT m.*, c.nome AS conta_nome FROM movimentacoes m JOIN contas_bancarias c ON c.id = m.conta_id
         WHERE m.origem = ? AND m.origem_id = ? ORDER BY m.data, m.id'
    );
    $stmt->execute([$origem, $id]);
    return $stmt->fetchAll();
}

/**
 * Lança as partes pagas agora. $partes: [['conta_id' => int, 'valor' => float], ...].
 * $quitar = dá como pago mesmo se a soma ficou menor (desconto/negociação).
 */
function registrarPagamentos(PDO $pdo, string $origem, int $id, string $descricao, string $data, array $partes, bool $quitar = false): void
{
    foreach ($partes as $p) {
        if ($p['valor'] > 0 && empty($p['conta_id'])) {
            throw new InvalidArgumentException('Escolha de qual conta sai cada parte do pagamento (' . formatMoney($p['valor']) . ' está sem conta).');
        }
    }
    $partes = array_filter($partes, fn ($p) => !empty($p['conta_id']) && $p['valor'] > 0);
    if (!$partes && !$quitar) {
        throw new InvalidArgumentException('Informe pelo menos uma conta e um valor.');
    }
    foreach ($partes as $p) {
        lancarMovimentacao($pdo, (int) $p['conta_id'], $data, 'saida', round($p['valor'], 2), 'Pagamento: ' . $descricao, $origem, $id);
    }
    atualizarSituacaoPagamento($pdo, $origem, $id, $quitar);
}

/** Recalcula pago/pendente a partir das partes lançadas no extrato. */
function atualizarSituacaoPagamento(PDO $pdo, string $origem, int $id, bool $quitar = false): void
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(valor), 0) AS pago, MAX(data) AS ultima,
                (SELECT conta_id FROM movimentacoes WHERE origem = ? AND origem_id = ? ORDER BY data DESC, id DESC LIMIT 1) AS ultima_conta
         FROM movimentacoes WHERE origem = ? AND origem_id = ?"
    );
    $stmt->execute([$origem, $id, $origem, $id]);
    $r = $stmt->fetch();
    $pago = round((float) $r['pago'], 2);
    $quitado = $quitar || ($pago > 0 && $pago >= totalDevido($pdo, $origem, $id) - 0.004);

    if ($origem === 'fatura') {
        $pdo->prepare('UPDATE cartao_faturas SET status = ?, valor_pago = ?, data_pagamento = ?, conta_id = ? WHERE id = ?')
            ->execute([$quitado ? 'paga' : 'aberta', $pago ?: null, $quitado ? ($r['ultima'] ?? date('Y-m-d')) : null, $r['ultima_conta'], $id]);
    } else {
        $pdo->prepare('UPDATE contas_pagar SET status = ?, valor_pago = ?, data_pagamento = ? WHERE id = ?')
            ->execute([$quitado ? 'pago' : 'pendente', $pago ?: null, $quitado ? ($r['ultima'] ?? date('Y-m-d')) : null, $id]);
    }
}

/** Estorna uma parte paga (um lançamento) de uma despesa/fatura. */
function estornarParte(PDO $pdo, string $origem, int $id, int $movimentacaoId): void
{
    $pdo->prepare('DELETE FROM movimentacoes WHERE id = ? AND origem = ? AND origem_id = ?')->execute([$movimentacaoId, $origem, $id]);
    atualizarSituacaoPagamento($pdo, $origem, $id);
}

/** Despesa já paga de uma vez (ex.: "já está paga" no lançamento). */
function pagarConta(PDO $pdo, array $conta, string $data, float $valor, int $contaBancariaId): void
{
    registrarPagamentos($pdo, 'pagar', (int) $conta['id'], $conta['descricao'], $data, [['conta_id' => $contaBancariaId, 'valor' => $valor]]);
}

/** Partes de pagamento enviadas pelo formulário (campos partes[i][conta_id] / partes[i][valor]). */
function partesPagamentoInput(): array
{
    $partes = [];
    foreach ((array) ($_POST['partes'] ?? []) as $p) {
        $partes[] = ['conta_id' => idOuNull($p['conta_id'] ?? null), 'valor' => paraDecimal($p['valor'] ?? '')];
    }
    return $partes;
}

// ---------------------------------------------------------------
// Histórico do emitente (o terceiro dono do cheque/título)
// ---------------------------------------------------------------

/**
 * Resumo de como a pessoa paga os títulos em que ela é a emitente.
 * classificacao: sem_historico | bom | atencao | risco
 */
function historicoEmitente(PDO $pdo, int $pessoaId): array
{
    $tolerancia = toleranciaCompensacaoDias();
    $stmt = $pdo->prepare(
        "SELECT
            SUM(status <> 'renegociado') AS total,
            COALESCE(SUM(CASE WHEN status <> 'renegociado' THEN valor END), 0) AS valor_total,
            SUM(status = 'renegociado') AS renegociados,
            SUM(status = 'recebido' AND vezes_devolvido = 0 AND data_recebimento <= data_vencimento + INTERVAL {$tolerancia} DAY) AS em_dia,
            SUM(status = 'recebido' AND vezes_devolvido = 0 AND data_recebimento > data_vencimento + INTERVAL {$tolerancia} DAY) AS com_atraso,
            SUM(vezes_devolvido > 0) AS devolvidos,
            SUM(status = 'devolvido') AS devolvidos_em_aberto,
            SUM(status = 'pendente' AND data_vencimento < CURDATE()) AS vencidos,
            SUM(status = 'pendente' AND data_vencimento >= CURDATE()) AS a_vencer,
            COALESCE(SUM(CASE WHEN status IN ('pendente', 'devolvido') THEN valor END), 0) AS valor_em_aberto
         FROM contas_receber
         WHERE emitente_id = ? AND status <> 'cancelado'"
    );
    $stmt->execute([$pessoaId]);
    $h = [];
    foreach ($stmt->fetch() as $k => $v) {
        $h[$k] = in_array($k, ['valor_total', 'valor_em_aberto'], true) ? (float) $v : (int) $v;
    }

    // Classificação pela pontuação (includes/pontuacao.php). Com título vencido
    // ou devolvido ainda em aberto, no máximo "atenção".
    $pontuacao = pontuacaoPessoa($pdo, $pessoaId);
    $h['pontos'] = $pontuacao['pontos'];
    $h['adiantados'] = $pontuacao['adiantados'];
    $h['classificacao'] = classificacaoPorPontos($pontuacao['pontos'], $pontuacao['liquidados']);
    if ($h['classificacao'] === 'bom' && ($h['vencidos'] > 0 || $h['devolvidos_em_aberto'] > 0)) {
        $h['classificacao'] = 'atencao';
    }
    return $h;
}

function classificacaoLabel(string $c): array
{
    return match ($c) {
        'bom' => ['Bom pagador', 'text-bg-success', 'bi-hand-thumbs-up'],
        'atencao' => ['Atenção', 'text-bg-warning', 'bi-exclamation-circle'],
        'risco' => ['Risco', 'text-bg-danger', 'bi-exclamation-octagon'],
        default => ['Sem histórico', 'text-bg-secondary', 'bi-dash-circle'],
    };
}

function badgeClassificacao(string $c, ?float $pontos = null): string
{
    [$rotulo, $classe, $icone] = classificacaoLabel($c);
    $comPontos = $pontos !== null && $c !== 'sem_historico';
    return '<span class="badge ' . $classe . '"' . ($comPontos ? ' title="Pontuação de 0 a 100: começa em 100; perde por atraso e devolução, recupera pagando"' : '') . '><i class="bi ' . $icone . '"></i> '
        . $rotulo . ($comPontos ? ' · ' . formatarPontos($pontos) . ' pts' : '') . '</span>';
}

// ---------------------------------------------------------------
// Atualização de título vencido (juros/multa por atraso)
// ---------------------------------------------------------------

/** Regra de cada tipo de recebimento: tipo => [modo, multa_percent, juros_mes]. */
function configRecebimento(PDO $pdo): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach ($pdo->query('SELECT * FROM tipos_recebimento')->fetchAll() as $c) {
            $cache[$c['tipo']] = $c;
        }
    }
    return $cache;
}

function modosAtualizacao(): array
{
    return ['cliente' => 'Taxa do cliente', 'proprio' => 'Juros e multa próprios', 'nenhum' => 'Não atualizar'];
}

/**
 * Parâmetros que valem para este título: [multa %, juros % ao mês, de onde veio].
 * Modo "cliente" (ou tipo sem regra) usa a taxa do cliente da operação; sem
 * taxa no cliente, não atualiza.
 */
function regraAtualizacao(PDO $pdo, array $t): array
{
    $c = configRecebimento($pdo)[$t['tipo']] ?? ['modo' => 'cliente', 'multa_percent' => null, 'juros_mes' => null];
    if ($c['modo'] === 'nenhum') {
        return [0.0, 0.0, 'não atualiza'];
    }
    if ($c['modo'] === 'proprio') {
        return [(float) $c['multa_percent'], (float) $c['juros_mes'], 'regra do ' . mb_strtolower(tipoTituloLabel($t['tipo']))];
    }
    $taxa = $t['cliente_taxa'] ?? null;
    if (!array_key_exists('cliente_taxa', $t) && !empty($t['cliente_id'])) {
        $stmt = $pdo->prepare('SELECT taxa_padrao FROM pessoas WHERE id = ?');
        $stmt->execute([$t['cliente_id']]);
        $taxa = $stmt->fetchColumn();
    }
    return $taxa !== null && $taxa !== false ? [0.0, (float) $taxa, 'taxa do cliente'] : [0.0, 0.0, 'cliente sem taxa'];
}

/**
 * Valor do título atualizado até $data (hoje, se vazio): juros simples por
 * dia de atraso (mês de 30 dias, como no desconto) + multa uma vez.
 * Só para pendente/devolvido vencido; senão devolve o valor como está.
 */
function atualizacaoReceber(PDO $pdo, array $t, ?string $data = null): array
{
    $data ??= date('Y-m-d');
    $valor = (float) $t['valor'];
    $dias = in_array($t['status'], ['pendente', 'devolvido'], true) ? max(0, diasEntre($t['data_vencimento'], $data)) : 0;
    [$multaPct, $jurosMes, $origem] = regraAtualizacao($pdo, $t);
    $juros = jurosSimples($valor, $jurosMes, $dias);
    $multa = $dias > 0 ? round($valor * $multaPct / 100, 2) : 0.0;
    return [
        'dias' => $dias, 'juros' => $juros, 'multa' => $multa, 'total' => round($valor + $juros + $multa, 2),
        'multa_percent' => $multaPct, 'juros_mes' => $jurosMes, 'origem' => $origem,
    ];
}

/**
 * Recebimento a menor: o que fazer com a diferença entre o atualizado na
 * data e o que entrou. $modo:
 *   'baixar'  — quita assim mesmo (a diferença fica de desconto);
 *   'aberto'  — o restante vira um título novo do mesmo pagador, vencendo na
 *               data do recebimento (volta a correr juros dali);
 *   'pagador' — idem, como cobrança separada, no vencimento escolhido;
 *   'cliente' — o restante vira repasse em aberto do cliente da operação.
 * Devolve uma frase para a mensagem de confirmação.
 */
function tratarDiferencaRecebimento(PDO $pdo, array $titulo, string $data, float $diferenca, string $modo, ?string $vencimento = null): string
{
    $diferenca = round($diferenca, 2);
    if ($diferenca <= 0.004 || $modo === 'baixar') {
        return $diferenca > 0.004 ? ' Diferença de ' . formatMoney($diferenca) . ' dada como desconto.' : '';
    }
    $nome = descricaoReceber($pdo, $titulo);
    if ($modo === 'cliente') {
        if (empty($titulo['cliente_id'])) {
            throw new InvalidArgumentException('Este título não tem cliente para lançar a diferença.');
        }
        registrarAdiantamento($pdo, (int) $titulo['cliente_id'], $data, $diferenca, null, 'Diferença do recebimento · ' . $nome);
        return ' Diferença de ' . formatMoney($diferenca) . ' lançada como repasse do cliente.';
    }
    $venc = $modo === 'pagador' && $vencimento ? $vencimento : $data;
    $pdo->prepare(
        'INSERT INTO contas_receber (restante_de_id, tipo, emitente_id, cliente_id, descricao, categoria_id, banco_titulo, numero_titulo, valor, data_vencimento, conta_destino_id, observacao)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $titulo['id'], $titulo['tipo'], $titulo['emitente_id'], $titulo['cliente_id'],
        ($modo === 'pagador' ? 'Diferença de juros/multa · ' : 'Restante · ') . mb_substr($nome, 0, 150),
        $titulo['categoria_id'], $titulo['banco_titulo'], $titulo['numero_titulo'], $diferenca, $venc, $titulo['conta_destino_id'],
        'Recebido a menor em ' . formatDate($data) . ' (título #' . $titulo['id'] . ')',
    ]);
    return ' Restante de ' . formatMoney($diferenca) . ' ficou em aberto, vencendo em ' . formatDate($venc) . '.';
}

/**
 * Dá como paga sem tirar dinheiro de conta (lançamento antigo, que o saldo
 * inicial da conta já considera): pago = total, sem lançamento no extrato.
 */
function quitarSemMovimentar(PDO $pdo, string $origem, int $id, string $data): void
{
    $total = totalDevido($pdo, $origem, $id);
    if ($origem === 'fatura') {
        $pdo->prepare("UPDATE cartao_faturas SET status = 'paga', valor_pago = ?, data_pagamento = ? WHERE id = ?")->execute([$total, $data, $id]);
    } else {
        $pdo->prepare("UPDATE contas_pagar SET status = 'pago', valor_pago = ?, data_pagamento = ? WHERE id = ?")->execute([$total, $data, $id]);
    }
}

/** Memorial de cálculo da atualização: "R$ 960,77 + multa R$ 28,82 (3%) + juros R$ 1,92 (2% a.m. · 3 dias) = R$ 991,51". */
function memorialAtualizacao(array $titulo, array $at, string $quando = 'hoje'): string
{
    $pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $partes = ['Atualizado até ' . e($quando) . ': ' . formatMoney($titulo['valor'])];
    if ($at['multa'] > 0) {
        $partes[] = 'multa ' . formatMoney($at['multa']) . ' (' . $pct($at['multa_percent']) . '%)';
    }
    if ($at['juros'] > 0) {
        $partes[] = 'juros ' . formatMoney($at['juros']) . ' (' . $pct($at['juros_mes']) . '% a.m. · ' . $at['dias'] . ' dia' . ($at['dias'] > 1 ? 's' : '') . ')';
    }
    return implode(' + ', $partes) . ' = <strong>' . formatMoney($at['total']) . '</strong> <span class="text-muted">(' . e($at['origem']) . ')</span>';
}

// ---------------------------------------------------------------
// Histórico do título (de onde veio e tudo o que aconteceu com ele)
// ---------------------------------------------------------------

/**
 * Linha do tempo do título, do mais antigo ao mais novo: a origem (operação,
 * renegociação, lançamento avulso), o que ficou na auditoria do sistema
 * (edição, boleto, recebimento, devolução...), as recusas do banco e os
 * avisos do webhook. Cada item: [quando, ícone, texto, quem].
 */
function historicoTitulo(PDO $pdo, array $t): array
{
    $id = (int) $t['id'];
    $itens = [];

    // De onde veio.
    if ($t['operacao_id']) {
        $stmt = $pdo->prepare('SELECT o.data_base, o.criado_em, u.nome FROM operacoes o LEFT JOIN usuarios u ON u.id = o.usuario_id WHERE o.id = ?');
        $stmt->execute([$t['operacao_id']]);
        $op = $stmt->fetch();
        $itens[] = [$op['criado_em'] ?? $t['criado_em'], 'bi-calculator', 'Entrou pela <a href="/operacoes/ver.php?id=' . (int) $t['operacao_id'] . '">operação #' . (int) $t['operacao_id'] . '</a>'
            . ($op ? ' (borderô de ' . formatDate($op['data_base']) . ')' : ''), $op['nome'] ?? null];
    } elseif ($t['renegociacao_id']) {
        $itens[] = [$t['criado_em'], 'bi-arrow-left-right', 'Criado na <a href="/receber/renegociar.php?id=' . (int) $t['renegociacao_id'] . '">renegociação #' . (int) $t['renegociacao_id'] . '</a>', null];
    } elseif ($t['restante_de_id']) {
        $itens[] = [$t['criado_em'], 'bi-link-45deg', 'Criado com o restante do título #' . (int) $t['restante_de_id'], null];
    } else {
        $itens[] = [$t['criado_em'], 'bi-plus-circle', 'Lançado em Contas a receber (lançamento avulso)', null];
    }

    // Auditoria do sistema: tudo que cita "#<id>" (menos operação, renegociação etc. com o mesmo número).
    $stmt = $pdo->prepare("SELECT criado_em, usuario_nome, operacao, descricao FROM log_atividades
        WHERE modulo IN ('contas_receber', 'boletos') AND descricao LIKE ? ORDER BY id LIMIT 300");
    $stmt->execute(['%#' . $id . '%']);
    $icones = ['criacao' => 'bi-plus-circle', 'edicao' => 'bi-pencil', 'baixa' => 'bi-check2-circle', 'baixa_automatica' => 'bi-check2-circle', 'devolucao' => 'bi-arrow-return-left',
        'estorno' => 'bi-arrow-counterclockwise', 'emissao_boleto' => 'bi-upc-scan', 'vinculo_boleto' => 'bi-link-45deg', 'consulta_boleto' => 'bi-search',
        'cancelamento_boleto' => 'bi-x-circle', 'renegociacao' => 'bi-arrow-left-right', 'reabertura' => 'bi-arrow-counterclockwise'];
    $temEmissao = false;
    foreach ($stmt->fetchAll() as $l) {
        if (!preg_match('/(?<![Oo]pera[çc][ãa]o |[Rr]enegocia[çc][ãa]o |webhook |pagar |aviso )#' . $id . '(?!\d)/u', $l['descricao'])) {
            continue;
        }
        $temEmissao = $temEmissao || in_array($l['operacao'], ['emissao_boleto', 'vinculo_boleto'], true);
        $itens[] = [$l['criado_em'], $icones[$l['operacao']] ?? 'bi-dot', e($l['descricao']), $l['usuario_nome']];
    }

    // Boleto: quando foi emitido no banco (se não ficou na auditoria, ex.: ligado antes de ela existir).
    if ($t['boleto_emitido_em'] && !$temEmissao) {
        $itens[] = [$t['boleto_emitido_em'], 'bi-upc-scan', 'Boleto emitido no banco' . ($t['boleto_nosso_numero'] ? ' · nosso nº ' . e($t['boleto_nosso_numero']) : ''), null];
    }
    // O banco recusou (emissão ou cancelamento).
    $stmt = $pdo->prepare("SELECT criado_em, operacao, mensagem, usuario_id FROM banco_chamadas WHERE conta_receber_id = ? AND sucesso = 0 AND operacao IN ('emitir_boleto', 'cancelar_boleto') ORDER BY id");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $c) {
        $itens[] = [$c['criado_em'], 'bi-exclamation-triangle', ($c['operacao'] === 'emitir_boleto' ? 'O banco recusou a emissão do boleto' : 'O banco recusou o cancelamento') . ($c['mensagem'] ? ': ' . e($c['mensagem']) : ''), null];
    }
    // Avisos do banco (webhook) sobre este boleto.
    if ($t['boleto_codigo']) {
        $stmt = $pdo->prepare('SELECT recebido_em, situacao FROM webhook_eventos WHERE codigo = ? AND aceito = 1 ORDER BY id');
        $stmt->execute([$t['boleto_codigo']]);
        foreach ($stmt->fetchAll() as $w) {
            $itens[] = [$w['recebido_em'], 'bi-broadcast', 'Aviso do banco: boleto ' . e(mb_strtolower(rotuloSituacaoBoleto($w['situacao']))), 'Banco Inter'];
        }
    }

    usort($itens, fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));
    return $itens;
}

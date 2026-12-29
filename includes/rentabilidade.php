<?php

// Rentabilidade: quanto ganhei no período. Fontes de ganho:
//   deságio        — juros descontados dos títulos nas operações (pela data base);
//   repasses       — juros cobrados sobre os repasses quitados nas operações;
//   atraso         — juros e multa por atraso recebidos (acréscimo na baixa, pela data do recebimento);
//   renegociação   — juros/multa levados para os novos títulos ou para o cliente + juros da taxa ao pagador (pela data da renegociação);
//   arredondamento — parte da diferença da operação que não paguei ao cliente (pela data base);
//   rendimento     — rendimento das contas (CDI etc.), lançado no extrato.

/** Linhas de ganho no período, cada uma com data, cliente e componente. */
function ganhosPeriodo(PDO $pdo, string $de, string $ate): array
{
    $linhas = [];

    $stmt = $pdo->prepare('SELECT o.id, o.data_base, o.cliente_id, p.nome AS cliente_nome, o.total_bruto, o.total_liquido, o.total_juros, o.juros_emprestimo, o.desconto_pagamento,
            (SELECT COALESCE(SUM(r.juros), 0) FROM contas_receber r WHERE r.operacao_id = o.id AND r.status = \'recebido\') AS desagio_realizado
        FROM operacoes o JOIN pessoas p ON p.id = o.cliente_id WHERE o.data_base BETWEEN ? AND ?');
    $stmt->execute([$de, $ate]);
    foreach ($stmt->fetchAll() as $o) {
        $linhas[] = ['data' => $o['data_base'], 'cliente_id' => (int) $o['cliente_id'], 'cliente_nome' => $o['cliente_nome'], 'componente' => 'desagio',
            'valor' => (float) $o['total_juros'], 'realizado' => (float) $o['desagio_realizado'], 'operacao' => $o];
        if ($o['desconto_pagamento'] > 0) {
            $linhas[] = ['data' => $o['data_base'], 'cliente_id' => (int) $o['cliente_id'], 'cliente_nome' => $o['cliente_nome'], 'componente' => 'arredondamento',
                'valor' => (float) $o['desconto_pagamento']];
        }
        if ($o['juros_emprestimo'] > 0) {
            $linhas[] = ['data' => $o['data_base'], 'cliente_id' => (int) $o['cliente_id'], 'cliente_nome' => $o['cliente_nome'], 'componente' => 'repasses',
                'valor' => (float) $o['juros_emprestimo']];
        }
    }

    foreach (jurosMultaRecebidos($pdo, $de, $ate) as $t) {
        $linhas[] = ['data' => $t['data_recebimento'], 'cliente_id' => (int) $t['cliente_id'], 'cliente_nome' => $t['cliente_nome'], 'componente' => 'atraso',
            'valor' => (float) $t['acrescimo'], 'multa' => $t['multa_parte'], 'juros' => $t['juros_parte']];
    }

    $stmt = $pdo->prepare("SELECT rn.*, cl.nome AS cliente_nome FROM renegociacoes rn LEFT JOIN pessoas cl ON cl.id = rn.cliente_id
        WHERE rn.desfeita_em IS NULL AND rn.data BETWEEN ? AND ? AND (rn.encargos > 0 OR rn.juros_taxa > 0)");
    $stmt->execute([$de, $ate]);
    foreach ($stmt->fetchAll() as $r) {
        // Encargos isentos não são ganho; os juros da taxa ao pagador sempre são.
        $isento = $r['destino_encargos'] === 'isento';
        $base = ['data' => $r['data'], 'cliente_id' => (int) $r['cliente_id'], 'cliente_nome' => $r['cliente_nome']];
        if ($isento && $r['encargos'] > 0) {
            $linhas[] = $base + ['componente' => 'isento', 'valor' => (float) $r['encargos']];
        }
        $ganho = (float) $r['juros_taxa'] + ($isento ? 0 : (float) $r['encargos']);
        if ($ganho > 0) {
            $linhas[] = $base + ['componente' => 'renegociacao', 'valor' => $ganho];
        }
    }
    // Rendimento das contas (lançado sozinho no extrato).
    $stmt = $pdo->prepare("SELECT data, SUM(valor) AS valor FROM movimentacoes WHERE origem = 'rendimento' AND tipo = 'entrada' AND data BETWEEN ? AND ? GROUP BY data");
    $stmt->execute([$de, $ate]);
    foreach ($stmt->fetchAll() as $r) {
        $linhas[] = ['data' => $r['data'], 'cliente_id' => 0, 'cliente_nome' => 'Rendimento das contas', 'componente' => 'rendimento', 'valor' => (float) $r['valor']];
    }
    return $linhas;
}

/**
 * Títulos recebidos no período com juros/multa por atraso. O acréscimo é
 * guardado junto; a multa sai pela regra do tipo (% sobre o valor, até o
 * acréscimo) e o resto é juros.
 */
function jurosMultaRecebidos(PDO $pdo, string $de, string $ate): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome, cl.taxa_padrao AS cliente_taxa
         FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         WHERE r.status = 'recebido' AND r.acrescimo > 0 AND r.data_recebimento BETWEEN ? AND ?
         ORDER BY r.data_recebimento DESC, r.id DESC"
    );
    $stmt->execute([$de, $ate]);
    $titulos = $stmt->fetchAll();
    foreach ($titulos as &$t) {
        [$multaPct] = regraAtualizacao($pdo, $t);
        $multa = $multaPct > 0 ? min((float) $t['acrescimo'], round((float) $t['valor'] * $multaPct / 100, 2)) : 0.0;
        $t['multa_parte'] = $multa;
        $t['juros_parte'] = round((float) $t['acrescimo'] - $multa, 2);
        $t['dias_atraso'] = max(0, diasEntre($t['data_vencimento'], $t['data_recebimento']));
    }
    unset($t);
    return $titulos;
}

function componentesGanho(): array
{
    return [
        'desagio' => 'Deságio das operações',
        'repasses' => 'Juros dos repasses',
        'atraso' => 'Juros e multa por atraso',
        'renegociacao' => 'Juros/multa de renegociação',
        'arredondamento' => 'Arredondamentos',
        'rendimento' => 'Rendimento das contas',
    ];
}

/** Soma por chave (mês ou cliente) e componente. */
function agruparGanhos(array $linhas, callable $chave): array
{
    $grupos = [];
    foreach ($linhas as $l) {
        $k = $chave($l);
        $grupos[$k] ??= array_fill_keys([...array_keys(componentesGanho()), 'isento', 'total', 'bruto', 'liquido', 'operacoes'], 0.0);
        $grupos[$k][$l['componente']] += $l['valor'];
        if ($l['componente'] !== 'isento') {
            $grupos[$k]['total'] += $l['valor'];
        }
        if ($l['componente'] === 'desagio') {
            $grupos[$k]['bruto'] += (float) $l['operacao']['total_bruto'];
            $grupos[$k]['liquido'] += (float) $l['operacao']['total_liquido'];
            $grupos[$k]['operacoes']++;
        }
    }
    return $grupos;
}

/**
 * Despesas pagas por mês (AAAA-MM => valor), pela data de cada pagamento no
 * extrato: contas a pagar e faturas de cartão. O pagamento a cliente de uma
 * operação não é despesa (é o líquido da operação) e fica de fora.
 */
function despesasPagasPorMes(PDO $pdo, string $de, string $ate): array
{
    // Levantamento de capital (categoria marcada) não é despesa: é dívida que já
    // está no patrimônio; pagar só troca dinheiro por dívida. Fatura: conta só a
    // parte das compras que são despesa de verdade (proporcional ao pago).
    $stmt = $pdo->prepare(
        "SELECT DATE_FORMAT(m.data, '%Y-%m') AS mes,
                SUM(CASE WHEN m.origem = 'pagar' THEN m.valor
                    ELSE m.valor * COALESCE((SELECT SUM(IF(COALESCE(cat.levantamento_capital, 0) = 1, 0, p.valor)) / NULLIF(SUM(p.valor), 0)
                        FROM cartao_parcelas p JOIN cartao_compras cc ON cc.id = p.compra_id LEFT JOIN categorias cat ON cat.id = cc.categoria_id
                        WHERE p.fatura_id = m.origem_id), 1) END)
         FROM movimentacoes m
         LEFT JOIN contas_pagar cp ON m.origem = 'pagar' AND cp.id = m.origem_id
         LEFT JOIN categorias catp ON catp.id = cp.categoria_id
         WHERE m.tipo = 'saida' AND m.data BETWEEN ? AND ?
           AND (m.origem = 'fatura' OR (m.origem = 'pagar' AND cp.operacao_id IS NULL AND COALESCE(catp.levantamento_capital, 0) = 0))
         GROUP BY mes"
    );
    $stmt->execute([$de, $ate]);
    return array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * Resultado dos últimos $meses meses (o atual incluído, parcial), mês a mês:
 * ganho − despesas pagas.
 * [['mes' => 'AAAA-MM', 'total' => resultado, 'ganho' => float, 'despesas' => float, 'bruto' => float, 'operacoes' => int, 'parcial' => bool], ...].
 */
function serieGanhosMensais(PDO $pdo, int $meses = 12): array
{
    $inicio = date('Y-m-01', strtotime('-' . ($meses - 1) . ' months', strtotime(date('Y-m-01'))));
    $porMes = agruparGanhos(ganhosPeriodo($pdo, $inicio, date('Y-m-d')), fn ($l) => substr($l['data'], 0, 7));
    $despesas = despesasPagasPorMes($pdo, $inicio, date('Y-m-d'));
    $serie = [];
    for ($i = 0; $i < $meses; $i++) {
        $mes = date('Y-m', strtotime("+{$i} months", strtotime($inicio)));
        $g = $porMes[$mes] ?? null;
        $ganho = round((float) ($g['total'] ?? 0), 2);
        $desp = round($despesas[$mes] ?? 0, 2);
        $serie[] = ['mes' => $mes, 'total' => round($ganho - $desp, 2), 'ganho' => $ganho, 'despesas' => $desp, 'bruto' => round((float) ($g['bruto'] ?? 0), 2),
            'operacoes' => (int) ($g['operacoes'] ?? 0), 'parcial' => $mes === date('Y-m')];
    }
    return $serie;
}

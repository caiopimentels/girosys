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
    $stmt = $pdo->prepare(
        "SELECT DATE_FORMAT(m.data, '%Y-%m') AS mes, SUM(m.valor) FROM movimentacoes m
         LEFT JOIN contas_pagar cp ON m.origem = 'pagar' AND cp.id = m.origem_id
         WHERE m.tipo = 'saida' AND m.data BETWEEN ? AND ? AND (m.origem = 'fatura' OR (m.origem = 'pagar' AND cp.operacao_id IS NULL))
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

/**
 * Projeção dos próximos $n meses pela tendência (reta dos mínimos quadrados)
 * dos últimos 6 meses fechados — o mês atual, parcial, fica de fora. Só
 * conta a partir do primeiro mês com movimento; com menos de 3 meses, usa a
 * média. O resultado pode ser negativo.
 */
function projecaoGanhos(array $serie, int $n = 6): array
{
    $fechados = array_values(array_filter($serie, fn ($m) => !$m['parcial']));
    while ($fechados && abs($fechados[0]['total']) < 0.01) {
        array_shift($fechados);
    }
    $base = array_slice(array_column($fechados, 'total'), -6);
    $k = count($base);
    $media = $k ? array_sum($base) / $k : 0.0;
    $inclinacao = 0.0;
    if ($k >= 3) {
        $mx = ($k - 1) / 2;
        $num = $den = 0.0;
        foreach ($base as $x => $y) {
            $num += ($x - $mx) * ($y - $media);
            $den += ($x - $mx) ** 2;
        }
        $inclinacao = $den > 0 ? $num / $den : 0.0;
    }
    $ultimoMes = end($serie)['mes'] ?? date('Y-m');
    $proj = [];
    for ($i = 1; $i <= $n; $i++) {
        // Base nos índices 0..k-1, o mês atual em k, o projetado em k + i.
        $valor = $k >= 3 ? $media + $inclinacao * ($k + $i - ($k - 1) / 2) : $media;
        $proj[] = ['mes' => date('Y-m', strtotime("+{$i} months", strtotime($ultimoMes . '-01'))), 'total' => round($valor, 2)];
    }
    return ['meses' => $proj, 'base_meses' => $k, 'inclinacao' => round($inclinacao, 2), 'media' => round($media, 2)];
}

/**
 * Patrimônio num dia que já passou, remontado pelas datas gravadas: saldo das
 * contas até o dia + repasses em aberto (descontado o que as operações até o
 * dia quitaram) + títulos que já existiam e ainda não tinham sido recebidos,
 * devolvidos ao cliente ou renegociados − contas e faturas que ainda não
 * tinham sido pagas. Título cancelado sem renegociação fica de fora.
 */
function patrimonioEm(PDO $pdo, string $data): array
{
    $saldo = array_sum(array_map(fn ($c) => (float) $c['saldo'], contasComSaldo($pdo, false, $data)));

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(IF(a.credito = 1, -1, 1) * (a.valor - COALESCE((SELECT SUM(oa.valor_usado + oa.valor_perdoado) FROM operacao_adiantamentos oa
            JOIN operacoes o ON o.id = oa.operacao_id WHERE oa.adiantamento_id = a.id AND o.data_base <= ?), 0))), 0)
         FROM adiantamentos a WHERE a.data <= ?"
    );
    $stmt->execute([$data, $data]);
    $repasses = (float) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(r.valor), 0) FROM contas_receber r
         LEFT JOIN operacoes o ON o.id = r.operacao_id
         LEFT JOIN renegociacoes rn ON rn.id = r.renegociacao_id
         LEFT JOIN renegociacoes rs ON rs.id = r.renegociado_em_id
         WHERE COALESCE(o.data_base, rn.data, DATE(r.criado_em)) <= ?
           AND (r.status IN ('pendente', 'devolvido')
             OR (r.status IN ('recebido', 'transferido') AND r.data_recebimento > ?)
             OR (r.status = 'cancelado' AND rs.data > ?))"
    );
    $stmt->execute([$data, $data, $data]);
    $receber = (float) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(IF(status = 'pago', valor, valor - COALESCE(valor_pago, 0))), 0) FROM contas_pagar
         WHERE LEAST(DATE(criado_em), data_vencimento) <= ? AND (status = 'pendente' OR (status = 'pago' AND data_pagamento > ?))"
    );
    $stmt->execute([$data, $data]);
    $pagar = (float) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(falta), 0) FROM (
            SELECT SUM(p.valor) - IF(f.status = 'aberta', COALESCE(f.valor_pago, 0), 0) AS falta
            FROM cartao_faturas f JOIN cartao_parcelas p ON p.fatura_id = f.id JOIN cartao_compras c ON c.id = p.compra_id
            WHERE c.data_compra <= ? AND (f.status = 'aberta' OR f.data_pagamento > ?) GROUP BY f.id) x"
    );
    $stmt->execute([$data, $data]);
    $faturas = (float) $stmt->fetchColumn();

    return ['data' => $data, 'saldo' => round($saldo, 2), 'repasses' => round($repasses, 2), 'receber' => round($receber, 2),
        'despesas' => round($pagar + $faturas, 2), 'total' => round($saldo + $repasses + $receber - $pagar - $faturas, 2)];
}

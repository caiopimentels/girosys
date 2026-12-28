<?php

// Rendimento automático das contas (ex.: Mercado Pago 120% do CDI, pago todo
// dia útil). Cada dia que rende usa o saldo do fim do dia; o crédito entra
// no extrato no dia seguinte, como o banco mostra. Crédito mensal: soma os
// dias do mês e lança tudo no último dia. Valores brutos (sem IR).

function tiposRendimento(): array
{
    return ['nenhum' => 'Não rende', 'cdi' => '% do CDI', 'prefixado' => '% ao mês (fixo)'];
}

function descricaoRendimento(array $conta): string
{
    $pct = rtrim(rtrim(formatDecimal((float) $conta['rendimento_percentual']), '0'), ',');
    return $conta['rendimento_tipo'] === 'cdi' ? "{$pct}% do CDI" : "{$pct}% a.m.";
}

/**
 * Busca no Banco Central (SGS, série 12) o CDI dos dias que faltam até hoje.
 * Consulta no máximo uma vez por hora quando não veio nada novo.
 */
function atualizarCdi(PDO $pdo, string $desde): void
{
    $ultimo = $pdo->query('SELECT MAX(data) FROM cdi_diario')->fetchColumn();
    $inicio = $ultimo && $ultimo >= $desde ? date('Y-m-d', strtotime($ultimo . ' +1 day')) : $desde;
    if ($inicio > date('Y-m-d')) {
        return;
    }
    $marca = __DIR__ . '/../storage/cdi_ultima_consulta';
    if ($ultimo >= $desde && is_file($marca) && time() - filemtime($marca) < 3600) {
        return;
    }
    @touch($marca);
    $url = 'https://api.bcb.gov.br/dados/serie/bcdata.sgs.12/dados?formato=json&dataInicial=' . date('d/m/Y', strtotime($inicio)) . '&dataFinal=' . date('d/m/Y');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $resposta = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $dados = $status === 200 ? json_decode((string) $resposta, true) : null;
    if (!is_array($dados)) {
        return;
    }
    $ins = $pdo->prepare('INSERT INTO cdi_diario (data, taxa) VALUES (?, ?) ON DUPLICATE KEY UPDATE taxa = VALUES(taxa)');
    foreach ($dados as $d) {
        $data = DateTime::createFromFormat('d/m/Y', (string) ($d['data'] ?? ''));
        if ($data && is_numeric($d['valor'] ?? null)) {
            $ins->execute([$data->format('Y-m-d'), (float) $d['valor']]);
        }
    }
}

/**
 * Lança os rendimentos que faltam. $contaId = só essa conta. Devolve
 * [nome da conta => total lançado agora].
 */
function processarRendimentos(PDO $pdo, ?int $contaId = null): array
{
    $sql = "SELECT * FROM contas_bancarias WHERE ativo = 1 AND rendimento_tipo <> 'nenhum' AND rendimento_percentual > 0 AND rendimento_desde IS NOT NULL"
        . ($contaId ? ' AND id = ' . (int) $contaId : '');
    $contas = $pdo->query($sql)->fetchAll();
    if (!$contas) {
        return [];
    }
    $ontem = date('Y-m-d', strtotime('-1 day'));
    if (array_filter($contas, fn ($c) => $c['rendimento_tipo'] === 'cdi')) {
        atualizarCdi($pdo, min(array_column($contas, 'rendimento_desde')));
    }
    $resumo = [];
    foreach ($contas as $c) {
        $inicio = max($c['rendimento_desde'], $c['rendimento_ate'] ? date('Y-m-d', strtotime($c['rendimento_ate'] . ' +1 day')) : $c['rendimento_desde']);
        $fim = $ontem;
        $taxas = [];
        if ($c['rendimento_tipo'] === 'cdi') {
            // Só até o último dia que o Banco Central já publicou.
            $stmt = $pdo->prepare('SELECT data, taxa FROM cdi_diario WHERE data BETWEEN ? AND ? ORDER BY data');
            $stmt->execute([$inicio, $fim]);
            $taxas = array_map(fn ($t) => (float) $t * (float) $c['rendimento_percentual'] / 100, $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
            $fim = $taxas ? array_key_last($taxas) : null;
        } else {
            // Taxa fixa ao mês, composta dia a dia corrido.
            $diaria = ((1 + (float) $c['rendimento_percentual'] / 100) ** (1 / 30) - 1) * 100;
            for ($d = $inicio; $d <= $fim; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                $taxas[$d] = $diaria;
            }
        }
        if (!$fim || $fim < $inicio) {
            continue;
        }
        $mensal = $c['rendimento_credito'] === 'mensal';
        if ($mensal) {
            // Mensal: só fecha meses inteiros.
            $fim = date('Y-m-t', strtotime($fim)) === $fim ? $fim : date('Y-m-t', strtotime(substr($fim, 0, 7) . '-01 -1 month'));
            if ($fim < $inicio) {
                continue;
            }
        }
        $total = 0.0;
        $acumuladoMes = 0.0;
        $pdo->beginTransaction();
        try {
            for ($d = $inicio; $d <= $fim; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                if (isset($taxas[$d])) {
                    $saldo = saldoContaEm($pdo, (int) $c['id'], $d) + $acumuladoMes;
                    $rend = $saldo > 0 ? $saldo * $taxas[$d] / 100 : 0.0;
                    if ($mensal) {
                        $acumuladoMes += $rend;
                    } elseif (round($rend, 2) >= 0.01) {
                        lancarMovimentacao($pdo, (int) $c['id'], date('Y-m-d', strtotime($d . ' +1 day')), 'entrada', round($rend, 2),
                            'Rendimento ' . descricaoRendimento($c) . ' de ' . formatDate($d), 'rendimento', (int) $c['id']);
                        $total += round($rend, 2);
                    }
                }
                if ($mensal && $d === date('Y-m-t', strtotime($d))) {
                    if (round($acumuladoMes, 2) >= 0.01) {
                        lancarMovimentacao($pdo, (int) $c['id'], $d, 'entrada', round($acumuladoMes, 2),
                            'Rendimento ' . descricaoRendimento($c) . ' de ' . nomeMes(substr($d, 0, 7)), 'rendimento', (int) $c['id']);
                        $total += round($acumuladoMes, 2);
                    }
                    $acumuladoMes = 0.0;
                }
            }
            $pdo->prepare('UPDATE contas_bancarias SET rendimento_ate = ? WHERE id = ?')->execute([$fim, $c['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if ($total > 0) {
            $resumo[$c['nome']] = $total;
        }
    }
    return $resumo;
}

/** Saldo da conta no fim do dia. */
function saldoContaEm(PDO $pdo, int $contaId, string $data): float
{
    $stmt = $pdo->prepare(
        "SELECT c.saldo_inicial + COALESCE((SELECT SUM(IF(m.tipo = 'entrada', m.valor, -m.valor)) FROM movimentacoes m WHERE m.conta_id = c.id AND m.data <= ?), 0)
         FROM contas_bancarias c WHERE c.id = ?"
    );
    $stmt->execute([$data, $contaId]);
    return (float) $stmt->fetchColumn();
}

/** Apaga os rendimentos lançados a partir de $desde e volta o cálculo para lá. */
function refazerRendimentos(PDO $pdo, int $contaId, string $desde): void
{
    $pdo->prepare("DELETE FROM movimentacoes WHERE origem = 'rendimento' AND conta_id = ? AND data > ?")->execute([$contaId, $desde]);
    $pdo->prepare('UPDATE contas_bancarias SET rendimento_ate = NULL, rendimento_desde = ? WHERE id = ?')->execute([$desde, $contaId]);
}

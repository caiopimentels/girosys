<?php

// Cheques baixados pelo extrato do Inter. Uma vez por dia (09:00, horário de
// compensação; em Contas bancárias › Conferir boletos), a rotina do cron lê
// o extrato da conta e, para cada lançamento de cheque ainda não visto:
//   - depósito (crédito): um só cheque em aberto com esse valor → baixa na
//     data e valor do extrato; mais de um ou nenhum → "para conferir";
//   - devolução (débito): um só cheque recebido com esse valor → estorna a
//     baixa e marca devolvido; senão → "para conferir".
// Cheque não tem nosso número: o casamento é por valor e data (e pelo nº
// do cheque, se o texto do extrato trouxer). Cada lançamento é tratado uma
// vez só (extrato_cheques), então ler o mesmo período de novo não duplica.

/** O lançamento do extrato é de cheque? (pelo tipo ou pelo texto) */
function lancamentoEhCheque(array $l): bool
{
    $texto = textoSemAcento($l['tipo'] . ' ' . $l['titulo'] . ' ' . $l['descricao']);
    return (bool) preg_match('/\bCHEQUES?\b|\bCHQ\b/', $texto);
}

function textoSemAcento(string $s): string
{
    return strtoupper(strtr($s, ['á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c',
        'Á' => 'A', 'À' => 'A', 'Ã' => 'A', 'Â' => 'A', 'É' => 'E', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ú' => 'U', 'Ç' => 'C']));
}

/** Texto do lançamento para as telas. */
function textoLancamentoExtrato(array $l): string
{
    return mb_substr(implode(' · ', array_unique(array_filter([$l['titulo'], $l['descricao'], $l['tipo']]))), 0, 255);
}

/**
 * Cheques que podem ser deste depósito: em aberto, mesmo valor, desta conta
 * (ou sem conta definida), vencendo até 5 dias depois do depósito.
 */
function candidatosDepositoCheque(PDO $pdo, int $contaId, string $data, float $valor, ?float $ate = null): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r
         LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         WHERE r.tipo = 'cheque' AND r.status IN ('pendente', 'devolvido') AND (r.conta_destino_id = ? OR r.conta_destino_id IS NULL)
           AND r.data_vencimento <= DATE_ADD(?, INTERVAL 5 DAY) AND r.data_vencimento >= DATE_SUB(?, INTERVAL 180 DAY)"
        . ($ate === null ? ' AND ABS(r.valor - ?) < 0.005' : ' AND r.valor <= ? + 0.005')
        . ' ORDER BY ABS(r.valor - ?), r.data_vencimento, r.id LIMIT 60'
    );
    $stmt->execute([$contaId, $data, $data, $ate ?? $valor, $valor]);
    return $stmt->fetchAll();
}

/** Cheques recebidos que podem ter voltado nesta devolução (mesmo valor, recebidos nesta conta até 45 dias antes). */
function candidatosDevolucaoCheque(PDO $pdo, int $contaId, string $data, float $valor): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r
         LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         WHERE r.tipo = 'cheque' AND r.status = 'recebido' AND r.conta_recebimento_id = ? AND ABS(r.valor_recebido - ?) < 0.005
           AND r.data_recebimento BETWEEN DATE_SUB(?, INTERVAL 45 DAY) AND ?
         ORDER BY r.data_recebimento DESC, r.id"
    );
    $stmt->execute([$contaId, $valor, $data, $data]);
    return $stmt->fetchAll();
}

/** Se o texto do extrato trouxer o nº do cheque, fica só o cheque com esse número. */
function filtrarPeloNumeroCheque(array $candidatos, array $l): array
{
    $digitos = preg_replace('/\D+/', ' ', $l['titulo'] . ' ' . $l['descricao'] . ' ' . json_encode($l['detalhes']));
    $numeros = array_filter(explode(' ', $digitos), fn ($n) => strlen(ltrim($n, '0')) >= 3);
    $numeros = array_map(fn ($n) => ltrim($n, '0'), $numeros);
    $comNumero = array_filter($candidatos, fn ($t) => $t['numero_titulo'] && in_array(ltrim(preg_replace('/\D/', '', $t['numero_titulo']), '0'), $numeros, true));
    return $comNumero ? array_values($comNumero) : $candidatos;
}

function rotuloChequeExtrato(array $t): string
{
    return 'cheque #' . $t['id'] . ($t['numero_titulo'] ? ' nº ' . $t['numero_titulo'] : '') . ' ' . ($t['emitente_nome'] ?? '') . ' ' . formatMoney($t['valor']);
}

/**
 * Lê o extrato da conta no período e trata os lançamentos de cheque novos.
 * Devolve o resumo em texto.
 */
function lerChequesExtrato(PDO $pdo, array $conta, string $de, string $ate): string
{
    if ($problema = problemaIntegracaoBancaria()) {
        throw new RuntimeException($problema);
    }
    if (!function_exists('interListarExtrato')) {
        throw new RuntimeException('A integração bancária instalada não lê extrato: atualize a pasta integracao_bancaria no servidor (versão 1.8 ou mais nova).');
    }
    $r = interListarExtrato(contaParaIntegracao($conta), $de, $ate, contextoInter($pdo, $conta, 'extrato'));
    if (!$r['ok']) {
        throw new RuntimeException($r['mensagem'] ?: 'O Inter recusou o extrato.');
    }
    $ja = $pdo->prepare('SELECT 1 FROM extrato_cheques WHERE conta_id = ? AND id_banco = ?');
    $grava = $pdo->prepare('INSERT INTO extrato_cheques (conta_id, id_banco, data, operacao, valor, texto, situacao, titulos, observacao) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $conta_ = (int) $conta['id'];
    $n = ['baixado' => 0, 'devolvido' => 0, 'conferir' => 0];
    foreach ($r['lancamentos'] as $l) {
        if (!lancamentoEhCheque($l) || $l['valor'] <= 0 || !$l['data']) {
            continue;
        }
        $ja->execute([$conta_, $l['id']]);
        if ($ja->fetchColumn()) {
            continue;
        }
        $texto = textoLancamentoExtrato($l);
        $devolucao = $l['operacao'] === 'D';
        $pdo->beginTransaction();
        try {
            if (!$devolucao) {
                $cands = filtrarPeloNumeroCheque(candidatosDepositoCheque($pdo, $conta_, $l['data'], $l['valor']), $l);
                if (count($cands) === 1) {
                    $t = $cands[0];
                    baixarReceber($pdo, $t, $l['data'], $l['valor'], $conta_);
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'baixado', (string) $t['id'], null]);
                    registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'baixa', 'Cheque compensado no ' . $conta['nome'] . ' (extrato): ' . rotuloChequeExtrato($t) . ' recebido em ' . formatDate($l['data']));
                    $n['baixado']++;
                } else {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'conferir', null,
                        $cands ? count($cands) . ' cheques em aberto com este valor: escolha qual' : 'Nenhum cheque em aberto com este valor (pode ser mais de um cheque no mesmo depósito)']);
                    $n['conferir']++;
                }
            } else {
                $cands = filtrarPeloNumeroCheque(candidatosDevolucaoCheque($pdo, $conta_, $l['data'], $l['valor']), $l);
                if (count($cands) === 1) {
                    $t = $cands[0];
                    estornarReceber($pdo, $t);
                    $stmt = $pdo->prepare('SELECT * FROM contas_receber WHERE id = ?');
                    $stmt->execute([$t['id']]);
                    devolverReceber($pdo, $stmt->fetch(), $l['data'], 'Devolvido pelo banco (extrato ' . $conta['nome'] . ')');
                    $grava->execute([$conta_, $l['id'], $l['data'], 'D', $l['valor'], $texto, 'devolvido', (string) $t['id'], null]);
                    registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'devolucao', 'Cheque devolvido no ' . $conta['nome'] . ' (extrato): ' . rotuloChequeExtrato($t) . ' em ' . formatDate($l['data']) . ' · baixa estornada');
                    $n['devolvido']++;
                } else {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'D', $l['valor'], $texto, 'conferir', null,
                        $cands ? count($cands) . ' cheques recebidos com este valor: escolha qual voltou' : 'Nenhum cheque recebido nesta conta com este valor']);
                    $n['conferir']++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    return $n['baixado'] . ' cheque(s) baixado(s), ' . $n['devolvido'] . ' devolvido(s), ' . $n['conferir'] . ' para conferir';
}

/**
 * Rotina diária (cron): cada conta do Inter com horário de cheques marcado,
 * uma vez por dia a partir do horário. Lê desde 3 dias antes da última vez
 * (ou os últimos 5 dias), para pegar compensação lançada com atraso.
 */
function chequesAutomaticos(PDO $pdo, bool $agora = false): array
{
    $contas = $pdo->query("SELECT * FROM contas_bancarias WHERE integracao = 'inter' AND ativo = 1"
        . ($agora ? '' : ' AND cheques_horario IS NOT NULL AND NOW() >= TIMESTAMP(CURDATE(), cheques_horario)
            AND (cheques_ultima_em IS NULL OR cheques_ultima_em < TIMESTAMP(CURDATE(), cheques_horario))'))->fetchAll();
    $feitas = [];
    foreach ($contas as $conta) {
        if (pendenciasInter($conta)) {
            continue;
        }
        // Marca antes de começar: duas rotinas ao mesmo tempo não leem a mesma conta.
        $reserva = $pdo->prepare('UPDATE contas_bancarias SET cheques_ultima_em = NOW() WHERE id = ?'
            . ($agora ? '' : ' AND (cheques_ultima_em IS NULL OR cheques_ultima_em < TIMESTAMP(CURDATE(), cheques_horario))'));
        $reserva->execute([$conta['id']]);
        if ($reserva->rowCount() !== 1) {
            continue;
        }
        $de = $conta['cheques_ultima_em'] ? date('Y-m-d', strtotime($conta['cheques_ultima_em'] . ' -3 days')) : date('Y-m-d', strtotime('-5 days'));
        try {
            $resumo = lerChequesExtrato($pdo, $conta, $de, date('Y-m-d'));
        } catch (Throwable $e) {
            $resumo = 'Não leu o extrato: ' . $e->getMessage();
        }
        $pdo->prepare('UPDATE contas_bancarias SET cheques_ultima_resumo = ? WHERE id = ?')->execute([mb_substr($resumo, 0, 255), $conta['id']]);
        registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'conferencia', 'Cheques pelo extrato do ' . $conta['nome'] . ': ' . $resumo);
        $feitas[$conta['nome']] = $resumo;
    }
    return $feitas;
}

/** Quantos lançamentos de cheque esperam alguém conferir. */
function chequesParaConferir(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM extrato_cheques WHERE situacao = 'conferir'")->fetchColumn();
}

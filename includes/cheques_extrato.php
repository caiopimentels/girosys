<?php

// Cheques baixados pelo extrato do Inter. Uma vez por dia (09:00, horário de
// compensação; em Contas bancárias › Conferir boletos), a rotina do cron lê
// o extrato da conta e, para cada lançamento de cheque ainda não visto:
//   - depósito (crédito): um só cheque em aberto com esse valor → baixa na
//     data e valor do extrato; mais de um ou nenhum → "para conferir";
//   - devolução (débito): um só cheque recebido com esse valor → estorna a
//     baixa e marca devolvido; senão → "para conferir".
// Cheque não tem nosso número: o casamento é por valor; o extrato do Inter
// traz o nº do cheque, o banco e a agência, que têm de bater com o cadastro
// (banco/agência no campo "Banco do cheque", quando preenchido). Empate:
// fica o que venceu até 3 dias úteis antes do crédito (prazo de compensação). Cheque que já estava recebido
// (baixa feita à mão) só é conciliado: o título não muda. Cada lançamento é
// tratado uma vez só (extrato_cheques), então ler o mesmo período de novo não
// duplica; os que ficaram "para conferir" são tentados de novo a cada leitura.
// "Cheque recebido" no extrato é só o depósito: o valor fica bloqueado no
// banco até compensar. O lançamento fica "aguardando compensação" (o cheque
// continua em aberto) e, a cada leitura, o saldo do Inter diz quanto ainda
// está bloqueado em cheque (bloqueadoCheque): os depósitos mais novos que
// cabem nesse valor seguem bloqueados, os outros compensaram e são baixados
// na data em que o saldo mostrou isso. Devolução ("Cheque devolvido") de um
// cheque ainda bloqueado só marca devolvido, sem baixa para estornar.
// Boleto de depósito (um boleto do Inter que junta vários títulos): o nosso
// número dele fica nos títulos (boleto_deposito); pago, baixa todos juntos.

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

/** Texto do lançamento para as telas (com nº, banco e agência do cheque, que a revisão lê de volta). */
function textoLancamentoExtrato(array $l): string
{
    $c = dadosChequeLancamento($l);
    return mb_substr(implode(' · ', array_unique(array_filter([$l['titulo'], $l['descricao'], $l['tipo'],
        $c['numero'] !== '' ? 'cheque nº ' . $c['numero'] : null,
        $c['banco'] !== '' ? trim('banco ' . $c['banco'] . ' ' . $c['nome']) : null,
        $c['agencia'] !== '' ? 'ag ' . $c['agencia'] : null]))), 0, 255);
}

/**
 * Nº, banco (código e nome) e agência do cheque no extrato do Inter
 * (detalhes.numeroChequeBancario, codigoAfiliado, nomeEmpresa, agencia).
 * Sem os detalhes (revisão de um lançamento gravado), lê do texto gravado.
 */
function dadosChequeLancamento(array $l): array
{
    $d = $l['detalhes'] ?? [];
    $so = fn ($v) => ltrim(preg_replace('/\D/', '', (string) $v), '0');
    $c = ['numero' => $so($d['numeroChequeBancario'] ?? ''), 'banco' => $so($d['codigoAfiliado'] ?? ''), 'nome' => trim((string) ($d['nomeEmpresa'] ?? '')), 'agencia' => $so($d['agencia'] ?? '')];
    $texto = $l['titulo'] . ' · ' . $l['descricao'];
    if ($c['numero'] === '' && preg_match('/cheque nº (\d+)/i', $texto, $m)) {
        $c['numero'] = ltrim($m[1], '0');
    }
    if ($c['banco'] === '' && preg_match('/banco (\d+)([^·]*)/i', $texto, $m)) {
        [$c['banco'], $c['nome']] = [ltrim($m[1], '0'), trim($m[2])];
    }
    if ($c['agencia'] === '' && preg_match('/\bag (\d+)/i', $texto, $m)) {
        $c['agencia'] = ltrim($m[1], '0');
    }
    return $c;
}

/**
 * O banco e a agência cadastrados no cheque batem com os do extrato? null = sem
 * dado para comparar. Banco: código ou nome ("756", "Sicoob"); agência no campo
 * próprio (ou, nos cheques antigos, junto do banco: "Sicoob 3144").
 */
function bancoChequeBate(array $t, array $c): ?bool
{
    $agCadastro = ltrim(preg_replace('/\D/', '', (string) ($t['agencia_titulo'] ?? '')), '0');
    if ($agCadastro !== '' && $c['agencia'] !== '' && $agCadastro !== $c['agencia']) {
        return false; // agência diferente: não é este cheque
    }
    $cadastro = textoSemAcento(trim(($t['banco_titulo'] ?? '') . ' ' . ($t['agencia_titulo'] ?? '')));
    if (trim($cadastro) === '' || ($c['banco'] === '' && $c['agencia'] === '' && $c['nome'] === '')) {
        return null;
    }
    $numeros = array_map(fn ($n) => ltrim($n, '0'), array_values(array_filter(preg_split('/\D+/', $cadastro), 'strlen')));
    $palavras = array_filter(preg_split('/[^A-Z]+/', textoSemAcento($c['nome'])), fn ($w) => strlen($w) >= 3 && !in_array($w, ['BANCO', 'BCO', 'DOS', 'DAS'], true));
    $banco = ($c['banco'] !== '' && in_array($c['banco'], $numeros, true)) || (bool) array_filter($palavras, fn ($w) => preg_match('/\b' . $w . '\b/', $cadastro));
    $agencia = $c['agencia'] !== '' && in_array($c['agencia'], $numeros, true);
    // Só o nome do banco cadastrado: tem de bater o nome. Com números: o banco ou a agência.
    return $numeros ? ($banco || $agencia) : $banco;
}

/** Dias úteis (sem fim de semana e feriados nacionais fixos) de $de até $ate. */
function diasUteisEntre(string $de, string $ate): int
{
    $fixos = ['01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25'];
    $n = 0;
    for ($d = strtotime($de . ' +1 day'), $fim = strtotime($ate); $d <= $fim; $d = strtotime('+1 day', $d)) {
        if (date('N', $d) < 6 && !in_array(date('m-d', $d), $fixos, true)) {
            $n++;
        }
    }
    return $n;
}

/** O crédito caiu no prazo de compensação deste cheque (do vencimento até 3 dias úteis depois)? */
function noPrazoDeCompensacao(array $t, string $dataCredito): bool
{
    return $t['data_vencimento'] <= $dataCredito && diasUteisEntre($t['data_vencimento'], $dataCredito) <= 3;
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
           AND r.data_vencimento <= DATE_ADD(?, INTERVAL 5 DAY) AND r.data_vencimento >= DATE_SUB(?, INTERVAL 180 DAY)
           AND NOT EXISTS (SELECT 1 FROM extrato_cheques x WHERE x.situacao = 'compensando' AND FIND_IN_SET(r.id, x.titulos))"
        . ($ate === null ? ' AND ABS(r.valor - ?) < 0.005' : ' AND r.valor <= ? + 0.005')
        . ' ORDER BY ABS(r.valor - ?), r.data_vencimento, r.id LIMIT 60'
    );
    $stmt->execute([$contaId, $data, $data, $ate ?? $valor, $valor]);
    return $stmt->fetchAll();
}

/**
 * Cheques que podem ter voltado nesta devolução: recebidos nesta conta até 45
 * dias antes, ou depositados nela e ainda aguardando compensação (mesmo valor).
 */
function candidatosDevolucaoCheque(PDO $pdo, int $contaId, string $data, float $valor): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r
         LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         WHERE r.tipo = 'cheque' AND (
               (r.status = 'recebido' AND r.conta_recebimento_id = ? AND ABS(r.valor_recebido - ?) < 0.005 AND r.data_recebimento BETWEEN DATE_SUB(?, INTERVAL 45 DAY) AND ?)
            OR (r.status IN ('pendente', 'devolvido') AND ABS(r.valor - ?) < 0.005 AND EXISTS (SELECT 1 FROM extrato_cheques x
                WHERE x.situacao = 'compensando' AND x.conta_id = ? AND FIND_IN_SET(r.id, x.titulos))))
         ORDER BY r.data_recebimento DESC, r.id"
    );
    $stmt->execute([$contaId, $valor, $data, $data, $valor, $contaId]);
    return $stmt->fetchAll();
}

/**
 * Cheque voltou: estorna a baixa (se já tinha compensado) e marca devolvido.
 * Se ainda aguardava compensação, o depósito dele sai da espera.
 */
function devolverChequeExtrato(PDO $pdo, array $t, string $data, string $contaNome): void
{
    if ($t['status'] === 'recebido') {
        estornarReceber($pdo, $t);
    }
    $stmt = $pdo->prepare('SELECT * FROM contas_receber WHERE id = ?');
    $stmt->execute([$t['id']]);
    devolverReceber($pdo, $stmt->fetch(), $data, 'Devolvido pelo banco (extrato ' . $contaNome . ')');
    $pdo->prepare("UPDATE extrato_cheques SET situacao = 'devolvido', compensado_em = ?, observacao = 'Voltou antes de compensar' WHERE situacao = 'compensando' AND FIND_IN_SET(?, titulos)")
        ->execute([$data, $t['id']]);
}

/** Números (3+ dígitos, sem zeros à esquerda) que aparecem no texto do lançamento. */
function numerosNoLancamento(array $l): array
{
    $digitos = preg_replace('/\D+/', ' ', $l['titulo'] . ' ' . $l['descricao'] . ' ' . json_encode($l['detalhes'] ?? []));
    return array_map(fn ($n) => ltrim($n, '0'), array_filter(explode(' ', $digitos), fn ($n) => strlen(ltrim($n, '0')) >= 3));
}

/** O nº do cheque é o do extrato? (o dos detalhes do Inter; sem ele, algum número do texto) */
function numeroChequeNoLancamento(array $t, array $l): bool
{
    $n = ltrim(preg_replace('/\D/', '', (string) $t['numero_titulo']), '0');
    if ($n === '') {
        return false;
    }
    $doExtrato = dadosChequeLancamento($l)['numero'];
    return $doExtrato !== '' ? $n === $doExtrato : in_array($n, numerosNoLancamento($l), true);
}

/** 'certo' (nº bate e banco/agência não contradizem), 'diferente' (nº ou banco/agência não batem) ou 'sem_dados'. */
function conferenciaCheque(array $t, array $l): string
{
    if (bancoChequeBate($t, dadosChequeLancamento($l)) === false) {
        return 'diferente';
    }
    $extratoTemNumero = dadosChequeLancamento($l)['numero'] !== '' || numerosNoLancamento($l);
    if (!trim((string) $t['numero_titulo']) || !$extratoTemNumero) {
        return 'sem_dados';
    }
    return numeroChequeNoLancamento($t, $l) ? 'certo' : 'diferente';
}

/**
 * Entre os cheques do mesmo valor, o deste lançamento: [cheque, null] ou
 * [null, motivo]. Vale o de nº/banco/agência certos; sem esses dados, só se
 * for o único. Empate: o que está no prazo de compensação (3 dias úteis).
 */
function escolherCheque(array $cands, array $l): array
{
    $por = ['certo' => [], 'sem_dados' => [], 'diferente' => []];
    foreach ($cands as $t) {
        $por[conferenciaCheque($t, $l)][] = $t;
    }
    $noPrazo = fn (array $lista) => array_values(array_filter($lista, fn ($t) => noPrazoDeCompensacao($t, $l['data'])));
    if ($por['certo']) {
        $certos = count($por['certo']) > 1 && count($noPrazo($por['certo'])) === 1 ? $noPrazo($por['certo']) : $por['certo'];
        return count($certos) === 1 ? [$certos[0], null] : [null, count($certos) . ' cheques com o mesmo nº, banco e agência: escolha qual'];
    }
    if (count($por['sem_dados']) === 1 && !$por['diferente']) {
        return [$por['sem_dados'][0], null];
    }
    if (count($por['sem_dados']) > 1 && count($noPrazo($por['sem_dados'])) === 1 && !$por['diferente']) {
        return [$noPrazo($por['sem_dados'])[0], null];
    }
    if (!$cands) {
        return [null, null];
    }
    return [null, $por['diferente'] && !$por['sem_dados']
        ? 'Há cheque com este valor, mas o nº, banco ou agência não bate com o do extrato: confira'
        : count($cands) . ' cheques com este valor: escolha qual'];
}

/**
 * Cheques do mesmo valor que já foram recebidos à mão perto da data do
 * depósito e ainda não estão ligados a nenhum lançamento do extrato.
 */
function chequesJaRecebidos(PDO $pdo, string $data, float $valor): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r
         LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
         WHERE r.tipo = 'cheque' AND r.status = 'recebido' AND (ABS(r.valor - ?) < 0.005 OR ABS(r.valor_recebido - ?) < 0.005)
           AND r.data_recebimento BETWEEN DATE_SUB(?, INTERVAL 15 DAY) AND DATE_ADD(?, INTERVAL 30 DAY)
           AND NOT EXISTS (SELECT 1 FROM extrato_cheques x WHERE x.situacao IN ('baixado', 'conciliado') AND FIND_IN_SET(r.id, x.titulos))
         ORDER BY ABS(DATEDIFF(r.data_recebimento, ?)), r.id LIMIT 20"
    );
    $stmt->execute([$valor, $valor, $data, $data, $data]);
    return $stmt->fetchAll();
}

/**
 * O que fazer com um depósito de cheque: ['baixar', título] (um só em aberto),
 * ['conciliar', título] (nenhum em aberto e um só já recebido à mão — com o
 * mesmo nº, se o extrato trouxer) ou ['conferir', motivo].
 */
function casarDepositoCheque(PDO $pdo, int $contaId, array $l): array
{
    $abertos = candidatosDepositoCheque($pdo, $contaId, $l['data'], $l['valor']);
    [$cheque, $motivo] = escolherCheque($abertos, $l);
    if ($cheque) {
        return ['baixar', $cheque];
    }
    // Nenhum em aberto que sirva: pode já ter sido recebido à mão.
    [$recebido] = escolherCheque(chequesJaRecebidos($pdo, $l['data'], $l['valor']), $l);
    if ($recebido) {
        return ['conciliar', $recebido];
    }
    return ['conferir', $motivo ?? 'Nenhum cheque em aberto com este valor (pode ser mais de um cheque no mesmo depósito)'];
}

// ---------------------------------------------------------------
// Boleto de depósito (vários títulos num boleto só)
// ---------------------------------------------------------------

function numeroBoletoDeposito(?string $s): string
{
    return ltrim(preg_replace('/\D/', '', (string) $s), '0');
}

/** O nosso número digitado no título é o deste boleto? (o Inter manda o número completo; vale digitar só o fim) */
function boletoDepositoBate(string $digitado, string $nossoNumero): bool
{
    $d = numeroBoletoDeposito($digitado);
    $n = numeroBoletoDeposito($nossoNumero);
    return strlen($d) >= 6 && strlen($n) >= 6 && ($d === $n || str_ends_with($n, $d) || str_ends_with($d, $n));
}

/** Títulos em aberto marcados com o boleto de depósito deste crédito do extrato. */
function titulosBoletoDeposito(PDO $pdo, array $l): array
{
    $nosso = (string) ($l['detalhes']['nossoNumero'] ?? '');
    if ($l['operacao'] !== 'C' || $nosso === '') {
        return [];
    }
    $stmt = $pdo->query("SELECT r.*, e.nome AS emitente_nome, cl.nome AS cliente_nome FROM contas_receber r
        LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id
        WHERE r.boleto_deposito IS NOT NULL AND r.status IN ('pendente', 'devolvido') ORDER BY r.data_vencimento, r.id");
    return array_values(array_filter($stmt->fetchAll(), fn ($t) => boletoDepositoBate($t['boleto_deposito'], $nosso)));
}

/** Baixa os títulos do boleto de depósito, rateando o valor pago pelo valor de cada um. */
function baixarBoletoDeposito(PDO $pdo, array $titulos, string $data, float $pago, int $contaId): void
{
    $soma = array_sum(array_map(fn ($t) => (float) $t['valor'], $titulos));
    $resto = $pago;
    foreach (array_values($titulos) as $i => $t) {
        $v = $i === count($titulos) - 1 ? round($resto, 2) : round($t['valor'] * $pago / $soma, 2);
        $resto -= $v;
        baixarReceber($pdo, $t, $data, $v, $contaId);
    }
}

function rotuloTituloExtrato(array $t): string
{
    return '#' . $t['id'] . ' ' . ($t['emitente_nome'] ?? '') . ' ' . formatMoney($t['valor']);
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
    // A leitura do extrato não é de nenhum título: sem isso a auditoria herdava o último boleto consultado.
    interContextoTitulo(null, true);
    $r = interListarExtrato(contaParaIntegracao($conta), $de, $ate, contextoInter($pdo, $conta, 'extrato'));
    if (!$r['ok']) {
        throw new RuntimeException($r['mensagem'] ?: 'O Inter recusou o extrato.');
    }
    $ja = $pdo->prepare('SELECT 1 FROM extrato_cheques WHERE conta_id = ? AND id_banco = ?');
    // Depósito de cheque entra sem compensado_em (ainda bloqueado); o resto já vale na data.
    $grava = $pdo->prepare('INSERT INTO extrato_cheques (conta_id, id_banco, data, operacao, valor, texto, situacao, titulos, observacao, compensado_em)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $conta_ = (int) $conta['id'];
    $n = ['baixado' => 0, 'conciliado' => 0, 'devolvido' => 0, 'boletos' => 0, 'conferir' => 0, 'compensando' => 0];
    $lancamentos = [];
    foreach ($r['lancamentos'] as $l) {
        if ($l['valor'] <= 0 || !$l['data']) {
            continue;
        }
        // Cada conta faz só o que está marcado na aba API do banco (cheques / boletos de depósito).
        $doDeposito = (int) ($conta['inter_depositos'] ?? 1) === 1 ? titulosBoletoDeposito($pdo, $l) : [];
        if (!$doDeposito && ((int) ($conta['inter_cheques'] ?? 1) !== 1 || !lancamentoEhCheque($l))) {
            continue;
        }
        $lancamentos[] = [$l, $doDeposito];
    }
    // Em ordem de data, depósitos antes das devoluções do mesmo dia (o cheque entra antes de voltar).
    usort($lancamentos, fn ($a, $b) => [$a[0]['data'], $a[0]['operacao'] === 'D'] <=> [$b[0]['data'], $b[0]['operacao'] === 'D']);
    foreach ($lancamentos as [$l, $doDeposito]) {
        $ja->execute([$conta_, $l['id']]);
        if ($ja->fetchColumn()) {
            continue;
        }
        $devolucao = $l['operacao'] === 'D';
        $texto = textoLancamentoExtrato($l);
        $pdo->beginTransaction();
        try {
            if ($doDeposito) {
                // Pago o total (ou mais, com juros): baixa todos, rateando. Pago menos: para conferir.
                $soma = round(array_sum(array_map(fn ($t) => (float) $t['valor'], $doDeposito)), 2);
                $ids = implode(',', array_column($doDeposito, 'id'));
                $rotulo = 'Boleto de depósito nº ' . $l['detalhes']['nossoNumero'];
                if ($l['valor'] >= $soma - 0.05) {
                    baixarBoletoDeposito($pdo, $doDeposito, $l['data'], $l['valor'], $conta_);
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'baixado', $ids, $rotulo, $l['data']]);
                    registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'baixa', $rotulo . ' pago no ' . $conta['nome'] . ' (extrato) em ' . formatDate($l['data']) . ' ' . formatMoney($l['valor']) . ': ' . implode(', ', array_map('rotuloTituloExtrato', $doDeposito)));
                    $n['boletos'] += count($doDeposito);
                } else {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'conferir', $ids,
                        $rotulo . ': pago ' . formatMoney($l['valor']) . ', mas os títulos somam ' . formatMoney($soma), $l['data']]);
                    $n['conferir']++;
                }
            } elseif (!$devolucao) {
                [$faz, $alvo] = casarDepositoCheque($pdo, $conta_, $l);
                if ($faz === 'baixar') {
                    // Só reserva o cheque: a baixa vem quando o saldo mostrar que compensou.
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'compensando', (string) $alvo['id'], null, null]);
                    $n['compensando']++;
                } elseif ($faz === 'conciliar') {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'conciliado', (string) $alvo['id'], 'Já estava recebido (baixa à mão em ' . formatDate($alvo['data_recebimento']) . ')', null]);
                    $n['conciliado']++;
                } else {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'C', $l['valor'], $texto, 'conferir', null, $alvo, null]);
                    $n['conferir']++;
                }
            } else {
                $cands = candidatosDevolucaoCheque($pdo, $conta_, $l['data'], $l['valor']);
                [$t, $motivo] = escolherCheque($cands, $l);
                if ($t) {
                    devolverChequeExtrato($pdo, $t, $l['data'], $conta['nome']);
                    $grava->execute([$conta_, $l['id'], $l['data'], 'D', $l['valor'], $texto, 'devolvido', (string) $t['id'], null, $l['data']]);
                    registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'devolucao', 'Cheque devolvido no ' . $conta['nome'] . ' (extrato): ' . rotuloChequeExtrato($t) . ' em ' . formatDate($l['data'])
                        . ($t['status'] === 'recebido' ? ' · baixa estornada' : ' · voltou antes de compensar'));
                    $n['devolvido']++;
                } else {
                    $grava->execute([$conta_, $l['id'], $l['data'], 'D', $l['valor'], $texto, 'conferir', null,
                        $motivo ? $motivo . ' (qual voltou)' : 'Nenhum cheque recebido nesta conta com este valor', $l['data']]);
                    $n['conferir']++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    $revistos = (int) ($conta['inter_cheques'] ?? 1) === 1 ? reverChequesParaConferir($pdo, $conta) : ['baixado' => 0, 'conciliado' => 0];
    $n['baixado'] += $revistos['baixado'];
    $n['conciliado'] += $revistos['conciliado'];
    $saldo = compensarChequesPeloSaldo($pdo, $conta);
    $n['baixado'] += $saldo['baixado'];
    $aguardando = $pdo->prepare("SELECT COUNT(*) FROM extrato_cheques WHERE conta_id = ? AND situacao = 'compensando'");
    $aguardando->execute([$conta_]);
    $aguardando = (int) $aguardando->fetchColumn();
    return $n['baixado'] . ' cheque(s) compensado(s) e baixado(s), ' . $n['conciliado'] . ' já recebido(s) conciliado(s), ' . $n['devolvido'] . ' devolvido(s), '
        . ($n['boletos'] ? $n['boletos'] . ' título(s) de boleto de depósito baixado(s), ' : '')
        . ($aguardando ? $aguardando . ' depositado(s) aguardando compensação, ' : '')
        . ($saldo['erro'] ? 'saldo não consultado (' . $saldo['erro'] . '), ' : '')
        . (chequesParaConferir($pdo, (int) $conta['id'])) . ' para conferir';
}

/**
 * Consulta o saldo do Inter e baixa os depósitos de cheque que saíram do
 * bloqueio. bloqueadoCheque é um total: os depósitos mais novos que cabem
 * nele seguem bloqueados (compensa primeiro o mais antigo); os demais
 * compensaram hoje. Sem resposta do saldo, nada muda (espera a próxima leitura).
 */
function compensarChequesPeloSaldo(PDO $pdo, array $conta): array
{
    $res = ['baixado' => 0, 'erro' => null];
    $stmt = $pdo->prepare("SELECT * FROM extrato_cheques WHERE conta_id = ? AND operacao = 'C' AND compensado_em IS NULL ORDER BY data DESC, id DESC");
    $stmt->execute([$conta['id']]);
    $depositos = $stmt->fetchAll();
    if (!$depositos) {
        return $res;
    }
    interContextoTitulo(null, true);
    $r = interChamarApi(contaParaIntegracao($conta), 'GET', '/banking/v2/saldo', null, contextoInter($pdo, $conta, 'extrato'));
    if (!$r['ok'] || !is_numeric($r['resposta']['bloqueadoCheque'] ?? null)) {
        $res['erro'] = $r['ok'] ? 'resposta sem bloqueadoCheque' : ($r['mensagem'] ?: 'HTTP ' . $r['status']);
        return $res;
    }
    $bloqueado = (float) $r['resposta']['bloqueadoCheque'];
    $hoje = date('Y-m-d');
    $buscar = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id WHERE r.id = ?');
    $somaBloqueada = 0.0;
    foreach ($depositos as $x) {
        if ($somaBloqueada + (float) $x['valor'] <= $bloqueado + 0.009) {
            $somaBloqueada += (float) $x['valor']; // ainda bloqueado
            continue;
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE extrato_cheques SET compensado_em = ? WHERE id = ?')->execute([$hoje, $x['id']]);
            if ($x['situacao'] === 'compensando') {
                $baixados = [];
                foreach (array_filter(explode(',', (string) $x['titulos'])) as $id) {
                    $buscar->execute([(int) $id]);
                    $t = $buscar->fetch();
                    if ($t && in_array($t['status'], ['pendente', 'devolvido'], true)) {
                        // Um depósito com vários cheques: cada um pelo próprio valor; um só: pelo valor depositado.
                        baixarReceber($pdo, $t, $hoje, str_contains((string) $x['titulos'], ',') ? (float) $t['valor'] : (float) $x['valor'], (int) $conta['id']);
                        $baixados[] = $t;
                    }
                }
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'baixado', observacao = ? WHERE id = ?")
                    ->execute(['Depositado em ' . formatDate($x['data']) . ', compensado em ' . formatDate($hoje), $x['id']]);
                if ($baixados) {
                    registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'baixa', 'Cheque compensado no ' . $conta['nome'] . ' (saldo do Inter sem bloqueio): '
                        . implode(', ', array_map('rotuloChequeExtrato', $baixados)) . ' depositado em ' . formatDate($x['data']) . ', recebido em ' . formatDate($hoje));
                    $res['baixado'] += count($baixados);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    return $res;
}

/**
 * Tenta de novo os depósitos de cheque que ficaram para conferir (o cheque
 * pode ter sido cadastrado ou recebido à mão depois da leitura).
 */
function reverChequesParaConferir(PDO $pdo, array $conta): array
{
    $n = ['baixado' => 0, 'conciliado' => 0];
    $stmt = $pdo->prepare("SELECT * FROM extrato_cheques WHERE conta_id = ? AND situacao = 'conferir' AND operacao = 'C' AND (titulos IS NULL OR titulos = '')");
    $stmt->execute([$conta['id']]);
    foreach ($stmt->fetchAll() as $x) {
        $l = ['titulo' => (string) $x['texto'], 'descricao' => '', 'detalhes' => [], 'data' => $x['data'], 'valor' => (float) $x['valor']];
        $pdo->beginTransaction();
        try {
            [$faz, $alvo] = casarDepositoCheque($pdo, (int) $conta['id'], $l);
            if ($faz === 'baixar' && !$x['compensado_em']) {
                // Ainda bloqueado no banco: espera a compensação (o saldo decide).
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'compensando', titulos = ?, observacao = NULL WHERE id = ?")->execute([(string) $alvo['id'], $x['id']]);
            } elseif ($faz === 'baixar') {
                baixarReceber($pdo, $alvo, $x['compensado_em'], (float) $x['valor'], (int) $conta['id']);
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'baixado', titulos = ?, observacao = NULL WHERE id = ?")->execute([(string) $alvo['id'], $x['id']]);
                registrarAtividadeUsuario(null, 'Sistema', 'contas_receber', 'baixa', 'Cheque compensado no ' . $conta['nome'] . ' (extrato, revisto): ' . rotuloChequeExtrato($alvo) . ' recebido em ' . formatDate($x['compensado_em']));
                $n['baixado']++;
            } elseif ($faz === 'conciliar') {
                $pdo->prepare("UPDATE extrato_cheques SET situacao = 'conciliado', titulos = ?, observacao = ? WHERE id = ?")
                    ->execute([(string) $alvo['id'], 'Já estava recebido (baixa à mão em ' . formatDate($alvo['data_recebimento']) . ')', $x['id']]);
                $n['conciliado']++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    return $n;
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
        if (pendenciasInter($conta) || !contaLeExtrato($conta)) {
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

/** Quantos lançamentos do extrato esperam alguém conferir (de uma conta ou de todas). */
function chequesParaConferir(PDO $pdo, ?int $contaId = null): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM extrato_cheques WHERE situacao = 'conferir'" . ($contaId ? ' AND conta_id = ?' : ''));
    $stmt->execute($contaId ? [$contaId] : []);
    return (int) $stmt->fetchColumn();
}

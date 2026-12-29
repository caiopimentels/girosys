<?php

// Banco Inter — a parte DESTE sistema: credenciais e certificado da conta,
// cache do token, auditoria (banco_chamadas) e o que acontece com os títulos
// (emitir, baixar, ligar boletos emitidos fora). A conversa com o banco
// (endereços, formato dos pedidos, leitura das respostas) fica na pasta
// integracao_bancaria/bancos/inter, ligada em includes/integracao_bancaria.php.
// O .crt e o .key da integração ficam em storage/inter/<conta>/, fora do public/.

function contaTemInter(array $conta): bool
{
    return ($conta['integracao'] ?? '') === 'inter';
}

/** A conta emite boletos? (0 = a integração do Inter só lê o extrato, para os cheques). */
function contaEmiteBoletos(array $conta): bool
{
    return contaTemInter($conta) && (int) ($conta['inter_boletos'] ?? 1) === 1;
}

/** Ids => nomes das contas que emitem boleto agora (integração pronta e "Emitir e baixar boletos" marcado). */
function contasQueEmitemBoleto(PDO $pdo): array
{
    static $cache = null;
    return $cache ??= array_column(contasInter($pdo), 'nome', 'id');
}

/**
 * Trava: título de tipo que registra boleto só pode cair numa conta que
 * emite boletos (havendo alguma). Sem conta definida, passa. null = ok.
 */
function erroContaBoleto(PDO $pdo, string $tipo, $contaId): ?string
{
    $contaId = idOuNull($contaId);
    $boleto = contasQueEmitemBoleto($pdo);
    if (!$contaId || !$boleto || isset($boleto[$contaId]) || !in_array($tipo, tiposComBoleto($pdo), true)) {
        return null;
    }
    return 'Título do tipo ' . tipoTituloLabel($tipo) . ' só pode cair numa conta que emite boletos: ' . implode(', ', $boleto) . '.';
}

/** A conta lê o extrato do Inter (baixa de cheques e/ou de boletos de depósito)? */
function contaLeExtrato(array $conta): bool
{
    return contaTemInter($conta) && ((int) ($conta['inter_cheques'] ?? 1) === 1 || (int) ($conta['inter_depositos'] ?? 1) === 1);
}

/** O que a integração faz na conta, para as telas: "boletos · cheques · boletos de depósito". */
function funcoesContaInter(array $conta): string
{
    return implode(' · ', array_keys(array_filter(['boletos' => contaEmiteBoletos($conta), 'cheques' => (int) ($conta['inter_cheques'] ?? 1) === 1,
        'boletos de depósito' => (int) ($conta['inter_depositos'] ?? 1) === 1]))) ?: 'nada marcado';
}

/** O que falta configurar para a conta emitir boleto (vazio = pronta). */
function pendenciasInter(array $conta): array
{
    $falta = [];
    if (!contaTemInter($conta)) {
        return ['integração com o Inter não está ativada nesta conta'];
    }
    if ($problema = problemaIntegracaoBancaria()) {
        return [$problema];
    }
    if (empty($conta['inter_client_id'])) {
        $falta[] = 'Client ID';
    }
    if (!descriptografar($conta['inter_client_secret'] ?? null)) {
        $falta[] = 'Client Secret';
    }
    if (empty($conta['inter_certificado']) || !is_file($conta['inter_certificado'])) {
        $falta[] = 'certificado (.crt)';
    }
    if (empty($conta['inter_chave']) || !is_file($conta['inter_chave'])) {
        $falta[] = 'chave do certificado (.key)';
    }
    return $falta;
}

/** Contas ativas com o Inter configurado (para escolher onde emitir). */
function contasInter(PDO $pdo): array
{
    return array_values(array_filter(
        $pdo->query("SELECT * FROM contas_bancarias WHERE ativo = 1 AND integracao = 'inter' ORDER BY nome")->fetchAll(),
        fn ($c) => contaEmiteBoletos($c) && !pendenciasInter($c)
    ));
}

function contaBancaria(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Guarda o .crt e o .key enviados em storage/inter/<conta>/. */
function salvarCertificadoInter(PDO $pdo, int $contaId, array $arquivoCrt, array $arquivoKey): void
{
    $pasta = caminhoStorage('inter/' . $contaId);
    if (!is_dir($pasta) && !mkdir($pasta, 0700, true) && !is_dir($pasta)) {
        throw new RuntimeException('Não foi possível criar ' . $pasta . ' (permissão da pasta storage/).');
    }
    $destinos = [];
    foreach (['crt' => $arquivoCrt, 'key' => $arquivoKey] as $ext => $arq) {
        if (($arq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }
        $conteudo = (string) file_get_contents($arq['tmp_name']);
        $esperado = $ext === 'crt' ? 'CERTIFICATE' : 'PRIVATE KEY';
        if (!str_contains($conteudo, $esperado)) {
            throw new InvalidArgumentException('O arquivo .' . $ext . ' não parece ' . ($ext === 'crt' ? 'um certificado' : 'uma chave privada') . ' (formato PEM).');
        }
        $destino = $pasta . '/inter.' . $ext;
        file_put_contents($destino, $conteudo);
        chmod($destino, 0600);
        $destinos[$ext] = $destino;
    }
    if (isset($destinos['crt'])) {
        $pdo->prepare('UPDATE contas_bancarias SET inter_certificado = ?, inter_token = NULL, inter_token_extrato = NULL WHERE id = ?')->execute([$destinos['crt'], $contaId]);
    }
    if (isset($destinos['key'])) {
        $pdo->prepare('UPDATE contas_bancarias SET inter_chave = ?, inter_token = NULL, inter_token_extrato = NULL WHERE id = ?')->execute([$destinos['key'], $contaId]);
    }
}

/**
 * Título a que as próximas chamadas ao banco se referem (vai para a
 * auditoria do banco). null = chamada da conta (token, webhook...).
 */
function interContextoTitulo(?int $tituloId = null, bool $definir = false): ?int
{
    static $atual = null;
    if ($definir) {
        $atual = $tituloId;
    }
    return $atual;
}

function rotulosOperacaoBanco(): array
{
    return [
        'token' => 'Autenticação (token)',
        'emitir_boleto' => 'Emissão de boleto',
        'consultar_boleto' => 'Consulta de boleto',
        'listar_boletos' => 'Busca de boletos emitidos',
        'pdf_boleto' => 'PDF do boleto',
        'cancelar_boleto' => 'Cancelamento de boleto',
        'registrar_webhook' => 'Registro do webhook',
        'consultar_webhook' => 'Consulta do webhook',
        'excluir_webhook' => 'Exclusão do webhook',
        'reenviar_webhook' => 'Avisos enviados pelo banco',
    ];
}

/**
 * Guarda a chamada na auditoria do banco (banco_chamadas). A integração já
 * manda sem segredo (client_secret, token e PDF mascarados). Nunca derruba a chamada.
 */
function registrarChamadaBanco(int $contaId, string $operacao, string $metodo, string $url, $requisicao, ?int $status, $resposta, string $mensagem, int $duracaoMs): void
{
    try {
        $texto = fn ($v) => $v === null ? null : mb_substr(is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 0, 60000);
        $sucesso = $status !== null && $status >= 200 && $status < 300;
        getDB()->prepare(
            'INSERT INTO banco_chamadas (conta_bancaria_id, operacao, conta_receber_id, usuario_id, origem, metodo, url, status_http, sucesso, requisicao, resposta, mensagem, duracao_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $contaId, $operacao, interContextoTitulo(), usuarioAtualId(), usuarioAtualId() ? 'sistema' : 'automatico',
            $metodo, mb_substr($url, 0, 255), $status ?: null, $sucesso ? 1 : 0,
            $texto($requisicao), $texto($resposta), $mensagem !== '' ? mb_substr($mensagem, 0, 255) : null, $duracaoMs,
        ]);
    } catch (Throwable $e) {
        error_log('Falha ao registrar chamada ao banco: ' . $e->getMessage());
    }
}

/** Access token (guardado criptografado até perto de vencer). */
// $escopo 'extrato': token à parte (permissão própria no Inter), guardado em inter_token_extrato.
function interToken(PDO $pdo, array $conta, bool $renovar = false, string $escopo = 'cobranca'): string
{
    $col = $escopo === 'extrato' ? 'inter_token_extrato' : 'inter_token';
    if (!$renovar && $conta[$col] && $conta[$col . '_expira'] && strtotime($conta[$col . '_expira']) > time() + 60) {
        $token = descriptografar($conta[$col]);
        if ($token) {
            return $token;
        }
    }
    if ($falta = pendenciasInter($conta)) {
        throw new InvalidArgumentException('Configure a integração com o Inter: falta ' . implode(', ', $falta) . '.');
    }
    $r = interPedirToken(contaParaIntegracao($conta), (string) descriptografar($conta['inter_client_secret']), contextoInter($pdo, $conta, $escopo),
        $escopo === 'extrato' ? INTER_ESCOPOS_EXTRATO : INTER_ESCOPOS_COBRANCA);
    if (!$r['ok']) {
        throw new RuntimeException($escopo === 'extrato'
            ? 'O Inter não liberou o extrato desta conta (' . $r['mensagem'] . '). Marque a permissão "Consultar extrato e saldo" na integração (Internet Banking do Inter › Integrações).'
            : $r['mensagem'] . (stripos($r['mensagem'], 'scope') !== false
                ? ' — esta integração do Inter não tem a permissão de boletos. Na integração (Internet Banking do Inter › Integrar), marque "Emitir, cancelar e consultar boletos" (e "Consultar extrato e saldo" para os cheques).'
                : ''));
    }
    $expira = date('Y-m-d H:i:s', time() + (int) ($r['json']['expires_in'] ?? 3600));
    $pdo->prepare("UPDATE contas_bancarias SET {$col} = ?, {$col}_expira = ? WHERE id = ?")
        ->execute([criptografar($r['json']['access_token']), $expira, $conta['id']]);
    return $r['json']['access_token'];
}

/**
 * Chama uma função da integração para a conta (ex.: 'interConsultarBoleto')
 * e devolve o resultado; recusa do banco vira RuntimeException.
 */
function inter(PDO $pdo, array $conta, string $funcao, ...$argumentos): array
{
    if ($problema = problemaIntegracaoBancaria()) {
        throw new RuntimeException($problema);
    }
    $r = $funcao(contaParaIntegracao($conta), ...[...$argumentos, contextoInter($pdo, $conta)]);
    if (!$r['ok']) {
        throw new RuntimeException($r['mensagem'] ?: 'O Inter recusou.');
    }
    return $r;
}

// ---------------------------------------------------------------
// Boleto
// ---------------------------------------------------------------

/**
 * Corpo da emissão: valor, vencimento, pagador (cadastro completo) e
 * multa/juros pela regra do tipo de recebimento (Cadastros › Tipos de recebimento).
 */
function corpoBoletoInter(PDO $pdo, array $titulo, array $pagador, ?array $conta = null): array
{
    if ($falta = faltandoParaBoleto($pagador)) {
        throw new InvalidArgumentException('Complete o cadastro do pagador para emitir boleto: falta ' . implode(', ', $falta) . '.');
    }
    [$multaPct, $jurosMes] = regraAtualizacao($pdo, $titulo);
    return interMontarBoleto([
        // Nº do documento: o que foi digitado no título (em geral o nº do pedido); sem ele, o nº do título no sistema.
        'seu_numero' => trim((string) $titulo['numero_titulo']) !== '' ? trim((string) $titulo['numero_titulo']) : (string) $titulo['id'],
        'valor' => (float) $titulo['valor'],
        'vencimento' => $titulo['data_vencimento'],
        'pagador' => [
            'documento' => (string) $pagador['documento'], 'nome' => $pagador['nome'], 'logradouro' => $pagador['logradouro'], 'numero' => $pagador['numero'],
            'complemento' => $pagador['complemento'], 'bairro' => $pagador['bairro'], 'cidade' => $pagador['cidade'], 'uf' => $pagador['uf'],
            'cep' => $pagador['cep'], 'email' => $pagador['email'], 'telefone' => $pagador['celular'] ?: $pagador['telefone'],
        ],
        'multa_percentual' => $multaPct,
        'juros_mes' => $jurosMes,
        'mensagem' => $titulo['descricao'] ?? '',
        // Expiração: dias depois do vencimento em que ainda aceita pagamento (configuração da conta).
        'dias_agenda' => max(0, min(60, (int) ($conta['inter_dias_expiracao'] ?? 60))),
    ]);
}

/** Emite o boleto do título na conta do Inter e guarda linha digitável e Pix. */
function emitirBoletoInter(PDO $pdo, array $titulo, array $conta): void
{
    if (!in_array($titulo['status'], ['pendente', 'devolvido'], true)) {
        throw new InvalidArgumentException('Só dá para emitir boleto de título em aberto.');
    }
    if ($titulo['boleto_codigo'] && !in_array($titulo['boleto_situacao'], ['CANCELADO', 'EXPIRADO'], true)) {
        throw new InvalidArgumentException('Este título já tem boleto emitido.');
    }
    $stmt = $pdo->prepare('SELECT * FROM pessoas WHERE id = ?');
    $stmt->execute([(int) $titulo['emitente_id']]);
    $pagador = $stmt->fetch();
    if (!$pagador) {
        throw new InvalidArgumentException('Informe o pagador do título antes de emitir o boleto.');
    }
    interContextoTitulo((int) $titulo['id'], true);
    $codigo = inter($pdo, $conta, 'interEmitirBoleto', corpoBoletoInter($pdo, $titulo, $pagador, $conta))['codigo'];
    $pdo->prepare("UPDATE contas_receber SET boleto_conta_id = ?, boleto_codigo = ?, boleto_situacao = 'EMITIDO', boleto_emitido_em = NOW(),
                   boleto_nosso_numero = NULL, boleto_linha_digitavel = NULL, boleto_codigo_barras = NULL, boleto_pix = NULL, conta_destino_id = ? WHERE id = ?")
        ->execute([$conta['id'], $codigo, $conta['id'], $titulo['id']]);
    // A linha digitável sai na consulta (o Inter registra o boleto em seguida).
    try {
        consultarBoletoInter($pdo, (int) $titulo['id']);
    } catch (Throwable $e) {
        // fica para a próxima consulta (webhook ou conferência)
    }
}

/**
 * Consulta a cobrança no Inter e atualiza o título; se estiver paga e o
 * título ainda em aberto, dá baixa na conta do Inter. Devolve a situação.
 */
function consultarBoletoInter(PDO $pdo, int $tituloId): string
{
    $stmt = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome, cl.taxa_padrao AS cliente_taxa FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id WHERE r.id = ?');
    $stmt->execute([$tituloId]);
    $t = $stmt->fetch();
    if (!$t || !$t['boleto_codigo']) {
        throw new InvalidArgumentException('Este título não tem boleto do Inter.');
    }
    $conta = contaBancaria($pdo, (int) $t['boleto_conta_id']);
    interContextoTitulo($tituloId, true);
    $cob = inter($pdo, $conta, 'interConsultarBoleto', (string) $t['boleto_codigo'])['cobranca'];
    $situacao = $cob['situacao'] ?: 'DESCONHECIDA';
    $pdo->prepare('UPDATE contas_receber SET boleto_situacao = ?, boleto_nosso_numero = COALESCE(?, boleto_nosso_numero), boleto_linha_digitavel = COALESCE(?, boleto_linha_digitavel),
                   boleto_codigo_barras = COALESCE(?, boleto_codigo_barras), boleto_pix = COALESCE(?, boleto_pix) WHERE id = ?')
        ->execute([$situacao, $cob['nosso_numero'] ?: null, $cob['linha'], $cob['barras'], $cob['pix'], $tituloId]);

    // Expirado: o banco baixou e não aceita mais. Limpa o nosso número e a
    // linha digitável (ninguém manda o boleto morto) e o título fica pronto
    // para prorrogar com boleto novo.
    if ($situacao === 'EXPIRADO' && in_array($t['status'], ['pendente', 'devolvido'], true) && $t['boleto_situacao'] !== 'EXPIRADO') {
        $pdo->prepare('UPDATE contas_receber SET boleto_nosso_numero = NULL, boleto_linha_digitavel = NULL, boleto_codigo_barras = NULL, boleto_pix = NULL WHERE id = ?')->execute([$tituloId]);
        registrarAtividade('boletos', 'cancelamento_boleto', 'Boleto expirado no ' . $conta['nome'] . ' (nosso nº ' . ($cob['nosso_numero'] ?: $t['boleto_nosso_numero'] ?: '-') . '): título #' . $tituloId
            . ' (' . ($t['emitente_nome'] ?? '-') . ') ficou sem boleto, pronto para prorrogar');
    }

    if ($situacao === 'RECEBIDO' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
        $valor = (float) ($cob['valor_recebido'] ?? $cob['valor'] ?: $t['valor']);
        $data = $cob['data_situacao'] ?: date('Y-m-d');
        $pdo->beginTransaction();
        baixarReceber($pdo, $t, $data, $valor, (int) $conta['id']);
        $pdo->commit();
        registrarAtividade('boletos', 'baixa_automatica', 'Boleto pago no ' . $conta['nome'] . ': título #' . $tituloId . ' (' . ($t['emitente_nome'] ?? '-') . ') recebido ' . formatMoney($valor) . ' em ' . formatDate($data));
    }
    return $situacao;
}

/** PDF do boleto (binário). */
function pdfBoletoInter(PDO $pdo, array $titulo): string
{
    $conta = contaBancaria($pdo, (int) $titulo['boleto_conta_id']);
    interContextoTitulo((int) $titulo['id'], true);
    return inter($pdo, $conta, 'interPdfBoleto', (string) $titulo['boleto_codigo'])['pdf'];
}

function cancelarBoletoInter(PDO $pdo, array $titulo, string $motivo): void
{
    $conta = contaBancaria($pdo, (int) $titulo['boleto_conta_id']);
    interContextoTitulo((int) $titulo['id'], true);
    inter($pdo, $conta, 'interCancelarBoleto', (string) $titulo['boleto_codigo'], $motivo);
    $pdo->prepare("UPDATE contas_receber SET boleto_situacao = 'CANCELADO' WHERE id = ?")->execute([$titulo['id']]);
}

function rotuloSituacaoBoleto(?string $s): string
{
    return function_exists('interRotuloSituacao') ? interRotuloSituacao($s) : ($s ?: '-');
}

// ---------------------------------------------------------------
// Webhook (o Inter avisa quando o boleto/Pix é pago, cancelado...)
// ---------------------------------------------------------------

/** URL que o Inter chama: /webhook/inter.php?conta=<id>&s=<segredo>. */
function urlWebhookInter(PDO $pdo, array $conta): string
{
    if (empty($conta['webhook_segredo'])) {
        $conta['webhook_segredo'] = bin2hex(random_bytes(20));
        $pdo->prepare('UPDATE contas_bancarias SET webhook_segredo = ? WHERE id = ?')->execute([$conta['webhook_segredo'], $conta['id']]);
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = (defined('URL_SISTEMA') && URL_SISTEMA) ? rtrim(URL_SISTEMA, '/') : ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return $host . '/webhook/inter.php?conta=' . (int) $conta['id'] . '&s=' . $conta['webhook_segredo'];
}

function registrarWebhookInter(PDO $pdo, array $conta): string
{
    $url = urlWebhookInter($pdo, $conta);
    if (!str_starts_with($url, 'https://')) {
        throw new InvalidArgumentException('O Inter só aceita webhook em endereço https:// — acesse o sistema pelo endereço com https (ou defina URL_SISTEMA no config.php).');
    }
    interContextoTitulo(null, true);
    inter($pdo, $conta, 'interCadastrarWebhook', $url);
    $pdo->prepare('UPDATE contas_bancarias SET webhook_registrado_em = NOW() WHERE id = ?')->execute([$conta['id']]);
    return $url;
}

/** Webhook cadastrado hoje no banco (endereço e data), ou null se não houver. */
function consultarWebhookInter(PDO $pdo, array $conta): ?array
{
    interContextoTitulo(null, true);
    return inter($pdo, $conta, 'interConsultarWebhook')['webhook'];
}

function excluirWebhookInter(PDO $pdo, array $conta): void
{
    interContextoTitulo(null, true);
    inter($pdo, $conta, 'interExcluirWebhook');
    $pdo->prepare('UPDATE contas_bancarias SET webhook_registrado_em = NULL WHERE id = ?')->execute([$conta['id']]);
}

/**
 * Processa os avisos do Inter (lista de cobranças). Não confia só no aviso:
 * para cada cobrança conhecida, consulta a API e só então dá a baixa.
 * Devolve quantos títulos foram atualizados.
 */
function processarWebhookInter(PDO $pdo, int $contaId, array $avisos): int
{
    $atualizados = 0;
    // $avisos: já lidos pela integração (interLerAvisos): codigo, situacao, bruto.
    foreach ($avisos as $aviso) {
        $codigo = $aviso['codigo'];
        $pdo->prepare('INSERT INTO webhook_eventos (conta_id, codigo, situacao, payload, ip) VALUES (?, ?, ?, ?, ?)')
            ->execute([$contaId, $codigo ?: null, $aviso['situacao'], json_encode($aviso['bruto'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), $_SERVER['REMOTE_ADDR'] ?? null]);
        $eventoId = (int) $pdo->lastInsertId();
        $stmt = $pdo->prepare('SELECT id FROM contas_receber WHERE boleto_codigo = ? AND boleto_conta_id = ?');
        $stmt->execute([$codigo, $contaId]);
        $tituloId = $stmt->fetchColumn();
        try {
            $resultado = $tituloId ? 'Título #' . $tituloId . ': ' . rotuloSituacaoBoleto(consultarBoletoInter($pdo, (int) $tituloId)) : 'cobrança não encontrada no sistema';
            $pdo->prepare('UPDATE webhook_eventos SET processado = ?, resultado = ? WHERE id = ?')->execute([$tituloId ? 1 : 0, $resultado, $eventoId]);
            $atualizados += $tituloId ? 1 : 0;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->prepare('UPDATE webhook_eventos SET resultado = ? WHERE id = ?')->execute([mb_substr($e->getMessage(), 0, 250), $eventoId]);
        }
    }
    return $atualizados;
}

/** Processa de novo um aviso já recebido (ex.: deu erro na primeira vez). */
function reprocessarEventoWebhook(PDO $pdo, int $eventoId): string
{
    $stmt = $pdo->prepare('SELECT * FROM webhook_eventos WHERE id = ? AND aceito = 1');
    $stmt->execute([$eventoId]);
    $ev = $stmt->fetch();
    if (!$ev || !$ev['codigo']) {
        throw new InvalidArgumentException('Aviso sem cobrança para processar.');
    }
    $stmt = $pdo->prepare('SELECT id FROM contas_receber WHERE boleto_codigo = ? AND boleto_conta_id = ?');
    $stmt->execute([$ev['codigo'], $ev['conta_id']]);
    $tituloId = (int) $stmt->fetchColumn();
    if (!$tituloId) {
        throw new InvalidArgumentException('A cobrança ' . $ev['codigo'] . ' não está em nenhum título do sistema.');
    }
    $resultado = 'Título #' . $tituloId . ': ' . rotuloSituacaoBoleto(consultarBoletoInter($pdo, $tituloId)) . ' (reprocessado)';
    $pdo->prepare('UPDATE webhook_eventos SET processado = 1, resultado = ? WHERE id = ?')->execute([$resultado, $eventoId]);
    return $resultado;
}

/** Títulos com boleto em aberto (de uma conta, ou de todas). */
function boletosEmAberto(PDO $pdo, ?int $contaId = null): array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, e.nome AS pagador_nome FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id
         WHERE r.boleto_codigo IS NOT NULL AND r.status IN ('pendente', 'devolvido')
           AND (r.boleto_situacao IS NULL OR r.boleto_situacao NOT IN ('CANCELADO', 'EXPIRADO'))" . ($contaId ? ' AND r.boleto_conta_id = ?' : '') . '
         ORDER BY r.data_vencimento, r.id'
    );
    $stmt->execute($contaId ? [$contaId] : []);
    return $stmt->fetchAll();
}

/**
 * Conferência completa de uma conta, sem depender do webhook: busca no Inter
 * a lista de boletos (de 100 em 100, poucas chamadas), dá baixa nos títulos
 * cujo boleto foi pago (consulta só esses), atualiza a situação dos outros e
 * liga os boletos cujo nosso número já está anotado no título.
 * Devolve o resumo em texto.
 */
function conferirContaInter(PDO $pdo, array $conta): string
{
    if ($falta = pendenciasInter($conta)) {
        throw new RuntimeException('API do Inter não configurada: ' . implode(', ', $falta) . '.');
    }
    // Período: dos títulos em aberto que têm (ou podem ter) boleto, no máximo 1 ano para trás.
    $stmt = $pdo->prepare("SELECT MIN(data_vencimento), MAX(data_vencimento) FROM contas_receber
        WHERE status IN ('pendente', 'devolvido') AND (boleto_codigo IS NOT NULL OR boleto_nosso_numero IS NOT NULL OR numero_titulo IS NOT NULL)");
    $stmt->execute();
    [$min, $max] = $stmt->fetch(PDO::FETCH_NUM);
    if (!$min) {
        return 'nenhum título em aberto com boleto.';
    }
    $de = max($min, date('Y-m-d', strtotime('-1 year')));
    $ate = max($max, date('Y-m-d'));
    $cobrancas = buscarCobrancasInter($pdo, $conta, $de, $ate);
    $porCodigo = array_column($cobrancas, null, 'codigo');

    $pagos = $atualizados = 0;
    $erros = [];
    foreach (boletosEmAberto($pdo, (int) $conta['id']) as $b) {
        $c = $porCodigo[$b['boleto_codigo']] ?? null;
        try {
            if (!$c || !interSituacaoEmAberto($c['situacao'])) {
                // Pago, cancelado ou fora da lista: a consulta confirma e dá a baixa.
                $pagos += consultarBoletoInter($pdo, (int) $b['id']) === 'RECEBIDO' ? 1 : 0;
            } elseif ($c['situacao'] !== $b['boleto_situacao']) {
                $pdo->prepare('UPDATE contas_receber SET boleto_situacao = ? WHERE id = ?')->execute([$c['situacao'], $b['id']]);
                $atualizados++;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $erros[] = '#' . $b['id'] . ': ' . $e->getMessage();
        }
    }
    [$sobram] = sugerirVinculosInter($pdo, $conta, $de, $ate, $cobrancas);
    [$ligados] = ligarPeloNossoNumeroInter($pdo, $conta, $sobram);
    return count($cobrancas) . ' boleto(s) no Inter conferido(s): ' . $pagos . ' pago(s) baixado(s), ' . count($ligados) . ' ligado(s) pelo nosso número'
        . ($atualizados ? ', ' . $atualizados . ' com situação atualizada' : '') . ($erros ? ', ' . count($erros) . ' com erro (' . mb_substr($erros[0], 0, 80) . ')' : '') . '.';
}

/**
 * A rotina do cron (scripts/rotinas.php boletos, a cada 5 minutos): confere
 * cada conta do Inter uma vez por dia, no horário marcado em Conferir boletos.
 * $agora = confere já, sem olhar o horário. Devolve [nome da conta => resumo].
 */
function conferenciaAutomaticaBoletos(PDO $pdo, bool $agora = false): array
{
    $contas = $pdo->query("SELECT * FROM contas_bancarias WHERE integracao = 'inter' AND inter_boletos = 1 AND ativo = 1"
        . ($agora ? '' : ' AND conferencia_horario IS NOT NULL AND NOW() >= TIMESTAMP(CURDATE(), conferencia_horario)
            AND (conferencia_ultima_em IS NULL OR conferencia_ultima_em < TIMESTAMP(CURDATE(), conferencia_horario))'))->fetchAll();
    $feitas = [];
    foreach ($contas as $conta) {
        // Marca antes de começar: duas rotinas ao mesmo tempo não conferem a mesma conta.
        $reserva = $pdo->prepare('UPDATE contas_bancarias SET conferencia_ultima_em = NOW() WHERE id = ?'
            . ($agora ? '' : ' AND (conferencia_ultima_em IS NULL OR conferencia_ultima_em < TIMESTAMP(CURDATE(), conferencia_horario))'));
        $reserva->execute([$conta['id']]);
        if ($reserva->rowCount() !== 1) {
            continue;
        }
        try {
            $resumo = conferirContaInter($pdo, $conta);
        } catch (Throwable $e) {
            $resumo = 'Não conferiu: ' . $e->getMessage();
        }
        interContextoTitulo(null, true); // o que vier depois (outra conta, o extrato) não é deste título
        $pdo->prepare('UPDATE contas_bancarias SET conferencia_ultima_resumo = ? WHERE id = ?')->execute([mb_substr($resumo, 0, 255), $conta['id']]);
        registrarAtividadeUsuario(null, 'Sistema', 'boletos', 'conferencia', 'Conferência ' . ($agora ? '' : 'diária ') . 'dos boletos do ' . $conta['nome'] . ': ' . $resumo);
        $feitas[$conta['nome']] = $resumo;
    }
    return $feitas;
}

// ---------------------------------------------------------------
// Boletos emitidos fora do sistema (no app/internet banking do Inter)
// ---------------------------------------------------------------

/**
 * Cobranças do Inter com vencimento no período (todas as páginas, até 2.000).
 * Cada item: codigo, nosso_numero, situacao, valor, vencimento, emissao, pagador_nome, pagador_documento, linha, barras, pix.
 */
function buscarCobrancasInter(PDO $pdo, array $conta, string $de, string $ate, ?string $documentoPagador = null): array
{
    interContextoTitulo(null, true);
    return inter($pdo, $conta, 'interListarBoletos', $de, $ate, $documentoPagador)['cobrancas'];
}

/** Liga ao título uma cobrança que já existe no Inter e atualiza a situação (dá baixa, se já paga). */
function ligarCobrancaAoTitulo(PDO $pdo, array $titulo, array $conta, array $cobranca, bool $consultar = true): string
{
    if (!in_array($titulo['status'], ['pendente', 'devolvido'], true)) {
        throw new InvalidArgumentException('O título #' . $titulo['id'] . ' não está em aberto.');
    }
    $stmt = $pdo->prepare('SELECT id FROM contas_receber WHERE boleto_codigo = ? AND id <> ?');
    $stmt->execute([$cobranca['codigo'], $titulo['id']]);
    if ($outro = $stmt->fetchColumn()) {
        throw new InvalidArgumentException('Este boleto do Inter já está ligado ao título #' . $outro . '.');
    }
    $pdo->prepare('UPDATE contas_receber SET boleto_conta_id = ?, boleto_codigo = ?, boleto_situacao = ?, boleto_emitido_em = ?, boleto_nosso_numero = ?,
                   boleto_linha_digitavel = ?, boleto_codigo_barras = ?, boleto_pix = ?, conta_destino_id = ? WHERE id = ?')
        ->execute([$conta['id'], $cobranca['codigo'], $cobranca['situacao'] ?: null, $cobranca['emissao'] ? $cobranca['emissao'] . ' 00:00:00' : date('Y-m-d H:i:s'),
            $cobranca['nosso_numero'] ?: null, $cobranca['linha'] ?? null, $cobranca['barras'] ?? null, $cobranca['pix'] ?? null, $conta['id'], $titulo['id']]);
    // Em lote, os dados acabaram de vir da busca no Inter: só consulta de novo
    // o que já foi pago (a consulta é que dá a baixa no título).
    if (!$consultar && in_array($cobranca['situacao'] ?? '', ['A_RECEBER', 'ATRASADO', 'EM_ABERTO'], true)) {
        return $cobranca['situacao'];
    }
    try {
        return consultarBoletoInter($pdo, (int) $titulo['id']);
    } catch (Throwable $e) {
        // O Inter não confirmou a cobrança: o título volta como estava.
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->prepare('UPDATE contas_receber SET boleto_conta_id = ?, boleto_codigo = ?, boleto_situacao = ?, boleto_emitido_em = ?, boleto_nosso_numero = ?,
                       boleto_linha_digitavel = ?, boleto_codigo_barras = ?, boleto_pix = ?, conta_destino_id = ? WHERE id = ?')
            ->execute([$titulo['boleto_conta_id'], $titulo['boleto_codigo'], $titulo['boleto_situacao'], $titulo['boleto_emitido_em'], $titulo['boleto_nosso_numero'],
                $titulo['boleto_linha_digitavel'], $titulo['boleto_codigo_barras'], $titulo['boleto_pix'], $titulo['conta_destino_id'], $titulo['id']]);
        throw $e;
    }
}

/**
 * Acha no Inter o boleto deste título e liga. Com nosso número (ou o código
 * da cobrança), procura por ele; sem, pelo vencimento e valor do título —
 * precisa ser um só. Devolve a situação.
 */
function vincularBoletoInter(PDO $pdo, array $titulo, array $conta, string $numero): string
{
    $numero = trim($numero);
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f-]{27,}$/i', $numero)) {
        // Código da cobrança (UUID): consulta direto.
        interContextoTitulo((int) $titulo['id'], true);
        $achada = inter($pdo, $conta, 'interConsultarBoleto', $numero)['cobranca'];
        $achada['codigo'] = $numero;
        return ligarCobrancaAoTitulo($pdo, $titulo, $conta, $achada);
    }
    // Procura em volta do vencimento (o boleto pode ter sido emitido com outra data).
    $de = date('Y-m-d', strtotime($titulo['data_vencimento'] . ($numero !== '' ? ' -45 days' : '')));
    $ate = date('Y-m-d', strtotime($titulo['data_vencimento'] . ($numero !== '' ? ' +45 days' : '')));
    $cobrancas = array_filter(buscarCobrancasInter($pdo, $conta, $de, $ate), fn ($c) => !in_array($c['situacao'], ['CANCELADO', 'EXPIRADO'], true));
    $digitos = apenasDigitos($numero);
    if ($digitos !== '') {
        $achadas = array_values(array_filter($cobrancas, fn ($c) => ltrim(apenasDigitos($c['nosso_numero']), '0') === ltrim($digitos, '0')
            || ($c['linha'] && str_contains(apenasDigitos((string) $c['linha']), $digitos) && strlen($digitos) >= 20)));
        if (!$achadas) {
            throw new InvalidArgumentException('Não achei no ' . $conta['nome'] . ' um boleto com o nosso número ' . $numero . ' vencendo entre ' . formatDate($de) . ' e ' . formatDate($ate) . '. Confira o número e a conta.');
        }
    } else {
        $achadas = array_values(array_filter($cobrancas, fn ($c) => abs($c['valor'] - (float) $titulo['valor']) < 0.005 && $c['vencimento'] === $titulo['data_vencimento']));
        if (count($achadas) !== 1) {
            throw new InvalidArgumentException(!$achadas
                ? 'Não achei no ' . $conta['nome'] . ' boleto de ' . formatMoney($titulo['valor']) . ' vencendo em ' . formatDate($titulo['data_vencimento']) . '. Informe o nosso número.'
                : 'Há ' . count($achadas) . ' boletos de ' . formatMoney($titulo['valor']) . ' vencendo em ' . formatDate($titulo['data_vencimento']) . ' no Inter. Informe o nosso número para escolher.');
        }
    }
    interContextoTitulo((int) $titulo['id'], true);
    return ligarCobrancaAoTitulo($pdo, $titulo, $conta, $achadas[0]);
}

/**
 * Para a vinculação em lote: cobranças do período que ainda não estão em
 * nenhum título, cada uma com o título em aberto (sem boleto) que bate em
 * valor e vencimento — e, se houver, pelo documento ou nome do pagador.
 */
function sugerirVinculosInter(PDO $pdo, array $conta, string $de, string $ate, ?array $cobrancas = null): array
{
    $cobrancas ??= buscarCobrancasInter($pdo, $conta, $de, $ate);
    $conhecidos = array_flip($pdo->query('SELECT boleto_codigo FROM contas_receber WHERE boleto_codigo IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
    // Nosso número anotado num título que já não está em aberto (recebido,
    // renegociado...): esse boleto já foi tratado, não precisa aparecer.
    $tratados = array_flip(array_map(fn ($n) => ltrim(apenasDigitos((string) $n), '0'), $pdo->query(
        "SELECT boleto_nosso_numero FROM contas_receber WHERE boleto_nosso_numero IS NOT NULL AND status NOT IN ('pendente', 'devolvido')"
    )->fetchAll(PDO::FETCH_COLUMN)));
    $cobrancas = array_values(array_filter($cobrancas, fn ($c) => !isset($conhecidos[$c['codigo']])
        && !in_array($c['situacao'], ['CANCELADO', 'EXPIRADO'], true)
        && !($c['nosso_numero'] && isset($tratados[ltrim($c['nosso_numero'], '0')]))));

    $stmt = $pdo->prepare("SELECT r.id, r.valor, r.data_vencimento, r.descricao, r.numero_titulo, r.boleto_nosso_numero, e.nome AS pagador_nome, e.documento AS pagador_documento
        FROM contas_receber r LEFT JOIN pessoas e ON e.id = r.emitente_id
        WHERE r.status IN ('pendente', 'devolvido') AND (r.boleto_codigo IS NULL OR r.boleto_situacao IN ('CANCELADO', 'EXPIRADO'))
          AND r.data_vencimento BETWEEN ? AND ? ORDER BY r.data_vencimento, r.id");
    $stmt->execute([date('Y-m-d', strtotime($de . ' -45 days')), date('Y-m-d', strtotime($ate . ' +45 days'))]);
    $titulos = $stmt->fetchAll();
    $normal = fn ($n) => mb_strtolower(trim(preg_replace('/[^a-z0-9 ]+/i', '', preg_replace('/\s+/', ' ', (string) iconv('UTF-8', 'ASCII//TRANSLIT', (string) $n)))));
    // Nome sem números (o Inter às vezes põe o CPF/CNPJ no nome: "04.825.418 MARLENE ...").
    $palavras = fn ($n) => array_values(array_filter(explode(' ', preg_replace('/\d+/', '', $normal($n)))));

    // Quanto um título "parece" o boleto: [pontos, motivos, bate pelo nosso número?].
    $comparar = function (array $c, array $t) use ($normal, $palavras): array {
        $pontos = 0;
        $motivos = [];
        $numeroTitulo = $t['boleto_nosso_numero'] ?: $t['numero_titulo'];
        $peloNumero = $numeroTitulo && $c['nosso_numero'] && ltrim(apenasDigitos($numeroTitulo), '0') === ltrim($c['nosso_numero'], '0');
        if ($peloNumero) {
            $pontos += 20;
            $motivos[] = 'nosso número';
        }
        $difValor = abs((float) $t['valor'] - $c['valor']);
        $ptValor = $difValor < 0.005 ? 3 : ($difValor <= max(1.0, $c['valor'] * 0.005) ? 2 : 0);
        $difDias = abs((int) round((strtotime($t['data_vencimento']) - strtotime($c['vencimento'])) / 86400));
        $ptVenc = $difDias === 0 ? 3 : ($difDias <= 5 ? 1 : 0);
        $ptPagador = 0;
        if ($c['pagador_documento'] && $t['pagador_documento'] === $c['pagador_documento']) {
            $ptPagador = 4;
        } elseif ($c['pagador_nome'] && $t['pagador_nome']) {
            [$a, $b] = [$palavras($c['pagador_nome']), $palavras($t['pagador_nome'])];
            $ptPagador = $a && $a === $b ? 3 : (count(array_intersect(array_slice($a, 0, 2), array_slice($b, 0, 2))) === 2 ? 2 : (($a[0] ?? '') !== '' && ($a[0] ?? '') === ($b[0] ?? '') ? 1 : 0));
        }
        $pontos += $ptValor + $ptVenc + $ptPagador;
        if ($ptValor) { $motivos[] = $ptValor === 3 ? 'valor' : 'valor quase igual'; }
        if ($ptVenc) { $motivos[] = $ptVenc === 3 ? 'vencimento' : 'vencimento perto'; }
        if ($ptPagador) { $motivos[] = 'pagador'; }
        // Sugestão: nosso número, ou valor + vencimento + pagador.
        $sugere = $peloNumero || ($ptValor && $ptVenc && $ptPagador >= 2 && $pontos >= 7);
        return [$pontos, $motivos, $peloNumero, $sugere];
    };

    $usados = [];
    foreach ($cobrancas as &$c) {
        $candidatos = [];
        foreach ($titulos as $t) {
            [$pontos, $motivos, $peloNumero, $sugere] = $comparar($c, $t);
            if ($pontos > 0) {
                $candidatos[] = ['titulo' => $t, 'pontos' => $pontos, 'motivos' => $motivos, 'pelo_numero' => $peloNumero, 'sugere' => $sugere,
                    'dias' => abs((int) round((strtotime($t['data_vencimento']) - strtotime($c['vencimento'])) / 86400))];
            }
        }
        // Mais parecidos primeiro; empate: vencimento mais perto.
        usort($candidatos, fn ($x, $y) => [$y['pontos'], $x['dias']] <=> [$x['pontos'], $y['dias']]);
        $c['candidatos'] = array_slice($candidatos, 0, 8);
        $c['sugestao'] = null;
        $c['pelo_numero'] = false;
        foreach ($candidatos as $cand) {
            if ($cand['sugere'] && !isset($usados[$cand['titulo']['id']])) {
                $c['sugestao'] = $cand['titulo'];
                $c['pelo_numero'] = $cand['pelo_numero'];
                $usados[$cand['titulo']['id']] = true;
                break;
            }
        }
    }
    unset($c);
    return [$cobrancas, $titulos];
}

/**
 * Liga sem perguntar os boletos cujo nosso número já está anotado num título
 * em aberto (ex.: preenchido pela planilha): é o mesmo boleto, sem dúvida.
 * Usa os dados que a busca já trouxe do Inter (sem nova chamada por boleto).
 * Devolve [ligados, cobranças que sobraram para conferir].
 */
function ligarPeloNossoNumeroInter(PDO $pdo, array $conta, array $cobrancas): array
{
    $ligados = [];
    $sobram = [];
    $upd = $pdo->prepare('UPDATE contas_receber SET boleto_conta_id = ?, boleto_codigo = ?, boleto_situacao = ?, boleto_emitido_em = ?, boleto_nosso_numero = ?,
            boleto_linha_digitavel = COALESCE(?, boleto_linha_digitavel), boleto_codigo_barras = COALESCE(?, boleto_codigo_barras), boleto_pix = COALESCE(?, boleto_pix), conta_destino_id = ?
        WHERE id = ? AND boleto_codigo IS NULL AND status IN (\'pendente\', \'devolvido\')');
    foreach ($cobrancas as $c) {
        if (!$c['pelo_numero'] || !$c['sugestao']) {
            $sobram[] = $c;
            continue;
        }
        $upd->execute([$conta['id'], $c['codigo'], $c['situacao'] ?: null, $c['emissao'] ? $c['emissao'] . ' 00:00:00' : date('Y-m-d H:i:s'), $c['nosso_numero'] ?: null,
            $c['linha'] ?? null, $c['barras'] ?? null, $c['pix'] ?? null, $conta['id'], $c['sugestao']['id']]);
        if ($upd->rowCount()) {
            $ligados[] = '#' . $c['sugestao']['id'] . ' ' . ($c['sugestao']['pagador_nome'] ?? '') . ' nº ' . $c['nosso_numero'];
            // Já pago no Inter: a consulta dá a baixa no título, como no webhook.
            if (!in_array($c['situacao'], ['A_RECEBER', 'ATRASADO', 'EM_ABERTO', ''], true)) {
                try {
                    interContextoTitulo((int) $c['sugestao']['id'], true);
                    consultarBoletoInter($pdo, (int) $c['sugestao']['id']);
                } catch (Throwable $e) {
                    // Fica ligado; a próxima conferência tenta de novo.
                }
            }
        } else {
            $sobram[] = $c;
        }
    }
    if ($ligados) {
        registrarAtividade('boletos', 'vinculo_boleto', count($ligados) . ' boleto(s) do ' . $conta['nome'] . ' ligados pelo nosso número: ' . implode('; ', $ligados));
    }
    return [$ligados, $sobram];
}

/**
 * Teste da integração, passo a passo: certificado e chave, token, leitura de
 * cobranças e webhook. Cada passo: [titulo, ok (true/false/null = aviso), detalhe].
 * Não emite nada (a permissão de escrita só se vê ao emitir o primeiro boleto).
 */
function testarApiInter(PDO $pdo, array $conta): array
{
    $passos = [];
    interContextoTitulo(null, true); // o teste não é de nenhum título
    if ($falta = pendenciasInter($conta)) {
        return [['Configuração', false, 'Falta: ' . implode(', ', $falta) . '.']];
    }

    // 1. Certificado e chave
    $crt = @file_get_contents((string) $conta['inter_certificado']);
    $key = @file_get_contents((string) $conta['inter_chave']);
    $x509 = $crt ? @openssl_x509_read($crt) : false;
    if (!$x509 || !$key) {
        $passos[] = ['Certificado e chave', false, 'Não consegui ler o .crt ou o .key no servidor. Envie de novo os dois arquivos.'];
        return $passos;
    }
    $info = openssl_x509_parse($x509);
    $vence = (int) ($info['validTo_time_t'] ?? 0);
    $par = @openssl_x509_check_private_key($x509, $key);
    $dias = $vence ? (int) floor(($vence - time()) / 86400) : null;
    $detalhe = 'Válido até ' . ($vence ? date('d/m/Y', $vence) : '?') . ($dias !== null ? ' (' . ($dias >= 0 ? 'faltam ' . $dias . ' dias' : 'VENCIDO') . ')' : '')
        . ($par ? ' · a chave é deste certificado' : ' · a chave NÃO é deste certificado')
        // Para conferir se é o certificado da mesma integração do Client ID: emissão e código (OU) do Inter.
        . (!empty($info['validFrom_time_t']) ? ' · emitido em ' . date('d/m/Y H:i', (int) $info['validFrom_time_t']) : '')
        . (!empty($info['subject']['OU']) ? ' · código ' . substr((string) (is_array($info['subject']['OU']) ? end($info['subject']['OU']) : $info['subject']['OU']), 0, 8) . '…' : '');
    $passos[] = ['Certificado e chave', $par && $dias !== null && $dias >= 0 ? ($dias < 30 ? null : true) : false, $detalhe . ($dias !== null && $dias >= 0 && $dias < 30 ? ' — renove no Inter antes de vencer.' : '')];
    if (!$par || ($dias !== null && $dias < 0)) {
        return $passos;
    }

    // 2. Token (credenciais + certificado). Conta só de extrato: pede o token do extrato.
    $soExtrato = !contaEmiteBoletos($conta);
    $inicio = microtime(true);
    try {
        interToken($pdo, $conta, true, $soExtrato ? 'extrato' : 'cobranca');
        $passos[] = ['Autenticação (token)', true, 'Client ID, Client Secret e certificado aceitos pelo Inter (' . (int) round((microtime(true) - $inicio) * 1000) . ' ms) · ambiente ' . ($conta['inter_ambiente'] === 'sandbox' ? 'sandbox' : 'produção') . '.'];
    } catch (Throwable $e) {
        // Só o tamanho e o fim do secret gravado, para conferir com o do Inter sem expor o valor.
        $segredo = (string) descriptografar($conta['inter_client_secret']);
        $conferir = $segredo === '' ? ' · o Client Secret gravado não abre: digite de novo.'
            : ' · Client Secret gravado: ' . mb_strlen($segredo) . ' caracteres, termina em "' . mb_substr($segredo, -4) . '"' . (preg_match('/\s/', $segredo) ? ' (TEM ESPAÇO no meio)' : '') . '.';
        $passos[] = ['Autenticação (token)', false, $e->getMessage() . $conferir . ' Confira Client ID/Secret, se o certificado é da mesma integração e o ambiente (produção/sandbox).'];
        return $passos;
    }
    $conta = contaBancaria($pdo, (int) $conta['id']);

    // Leitura do extrato (cheques / boletos de depósito marcados): só lê, não baixa nada.
    $testarExtrato = function () use ($pdo, $conta, &$passos) {
        try {
            if (!function_exists('interListarExtrato')) {
                throw new RuntimeException('A integração bancária instalada não lê extrato: atualize a pasta integracao_bancaria no servidor (versão 1.8 ou mais nova).');
            }
            $r = interListarExtrato(contaParaIntegracao($conta), date('Y-m-d', strtotime('-7 days')), date('Y-m-d'), contextoInter($pdo, $conta, 'extrato'));
            if (!$r['ok']) {
                throw new RuntimeException($r['mensagem'] ?: 'O Inter recusou o extrato.');
            }
            $cheques = count(array_filter($r['lancamentos'], 'lancamentoEhCheque'));
            $passos[] = ['Leitura do extrato', true, 'Permissão OK · ' . count($r['lancamentos']) . ' lançamento(s) nos últimos 7 dias (' . $cheques . ' de cheque).'];
        } catch (Throwable $e) {
            $passos[] = ['Leitura do extrato', false, $e->getMessage() . ' Se esta conta não vai baixar cheques nem boletos de depósito, desmarque essas opções.'];
        }
        if ((int) ($conta['inter_cheques'] ?? 1) !== 1) {
            return;
        }
        // Saldo: o bloqueado em cheque é o que diz quando o depósito compensou.
        $r = interChamarApi(contaParaIntegracao($conta), 'GET', '/banking/v2/saldo', null, contextoInter($pdo, $conta, 'extrato'));
        if (!$r['ok']) {
            $passos[] = ['Consulta do saldo', false, ($r['mensagem'] ?: 'HTTP ' . $r['status']) . ' — sem o saldo, os cheques depositados ficam aguardando compensação e não baixam. Marque "Consultar extrato e saldo" na integração do Inter.'];
        } elseif (!is_numeric($r['resposta']['bloqueadoCheque'] ?? null)) {
            $passos[] = ['Consulta do saldo', false, 'O Inter respondeu sem o campo bloqueadoCheque: os cheques depositados não conseguem ser dados como compensados.'];
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(valor), 0) FROM extrato_cheques WHERE conta_id = ? AND situacao = 'compensando'");
            $stmt->execute([$conta['id']]);
            [$qtd, $soma] = $stmt->fetch(PDO::FETCH_NUM);
            $passos[] = ['Consulta do saldo', true, 'Permissão OK · bloqueado em cheque no Inter: ' . formatMoney((float) $r['resposta']['bloqueadoCheque'])
                . ' · no sistema, ' . (int) $qtd . ' depósito(s) aguardando compensação (' . formatMoney((float) $soma) . ').'];
        }
    };

    if ($soExtrato) {
        if (contaLeExtrato($conta)) {
            $testarExtrato();
        }
        $passos[] = ['Boletos', null, 'Esta conta está marcada para não emitir boletos: o teste não pede a permissão de boletos nem confere o webhook.'];
        return $passos;
    }

    // 3. Leitura de cobranças (permissão de leitura)
    try {
        $lista = buscarCobrancasInter($pdo, $conta, date('Y-m-d'), date('Y-m-d', strtotime('+30 days')));
        $abertos = count(array_filter($lista, fn ($c) => !in_array($c['situacao'], ['CANCELADO', 'EXPIRADO', 'RECEBIDO'], true)));
        $passos[] = ['Leitura de boletos', true, 'Permissão de leitura OK · ' . count($lista) . ' boleto(s) no Inter vencendo nos próximos 30 dias (' . $abertos . ' em aberto).'];
    } catch (Throwable $e) {
        $passos[] = ['Leitura de boletos', false, $e->getMessage() . ' — na integração do Inter, marque a API de Cobrança com leitura (boleto-cobranca.read).'];
    }

    // 4. Webhook
    try {
        $wh = consultarWebhookInter($pdo, $conta);
        $url = urlWebhookInter($pdo, $conta);
        if (!$wh) {
            $passos[] = ['Webhook', null, 'Nenhum webhook cadastrado no Inter: os pagamentos só baixam pela conferência (cron). Registre na aba Webhook de pagamento.'];
        } elseif ($wh['webhookUrl'] === $url) {
            $passos[] = ['Webhook', true, 'Cadastrado no Inter com o endereço deste sistema.'];
        } else {
            $passos[] = ['Webhook', null, 'O Inter tem outro endereço (' . $wh['webhookUrl'] . '). Registre de novo na aba Webhook de pagamento.'];
        }
    } catch (Throwable $e) {
        $passos[] = ['Webhook', false, $e->getMessage()];
    }

    $passos[] = ['Emissão (escrita)', null, 'Só dá para confirmar emitindo um boleto. Se der "403" ao emitir, falta a permissão de escrita (boleto-cobranca.write) na integração.'];
    if (contaLeExtrato($conta)) {
        $testarExtrato();
    }
    return $passos;
}

// ---------------------------------------------------------------
// Registrar boletos a partir do contas a receber (um ou vários)
// ---------------------------------------------------------------

/**
 * Título que ainda precisa de boleto: em aberto, de tipo que registra
 * boleto, sem boleto ativo e sem nosso número (já emitido fora do sistema).
 */
function sqlBoletoARegistrar(PDO $pdo, string $a = 'r'): string
{
    $tipos = tiposComBoleto($pdo);
    if (!$tipos) {
        return '0 = 1';
    }
    return "{$a}.status IN ('pendente', 'devolvido') AND {$a}.tipo IN (" . implode(', ', array_map([$pdo, 'quote'], $tipos)) . ")
        AND (({$a}.boleto_codigo IS NULL AND {$a}.boleto_nosso_numero IS NULL) OR {$a}.boleto_situacao IN ('CANCELADO', 'EXPIRADO'))";
}

/** Por que este título não registra boleto agora (null = pode registrar). */
function motivoNaoRegistrarBoleto(PDO $pdo, array $t): ?string
{
    return match (true) {
        !in_array($t['status'], ['pendente', 'devolvido'], true) => 'não está em aberto',
        !in_array($t['tipo'], tiposComBoleto($pdo), true) => 'o tipo ' . tipoTituloLabel($t['tipo']) . ' não registra boleto',
        $t['boleto_codigo'] && !in_array($t['boleto_situacao'], ['CANCELADO', 'EXPIRADO'], true) => 'já tem boleto registrado',
        !$t['boleto_codigo'] && (bool) $t['boleto_nosso_numero'] => 'já tem nosso número (boleto emitido fora do sistema)',
        default => null,
    };
}

/**
 * Registra o boleto de cada título no Inter. Conta: a escolhida ou, sem
 * escolha, a conta do título (se for do Inter) ou a única conta do Inter.
 * Devolve [registrados[], pulados[], falhas[]] — cada um "#id pagador: motivo".
 */
function registrarBoletosLote(PDO $pdo, array $ids, ?int $contaId = null): array
{
    $contas = array_column(contasInter($pdo), null, 'id');
    if (!$contas) {
        throw new InvalidArgumentException('Nenhuma conta do Inter está pronta para emitir boleto (Configurações › Contas bancárias › API do banco).');
    }
    if ($contaId && !isset($contas[$contaId])) {
        throw new InvalidArgumentException('A conta escolhida não está pronta para emitir boleto no Inter.');
    }
    $buscar = $pdo->prepare('SELECT r.*, e.nome AS emitente_nome, cl.taxa_padrao AS cliente_taxa FROM contas_receber r
        LEFT JOIN pessoas e ON e.id = r.emitente_id LEFT JOIN pessoas cl ON cl.id = r.cliente_id WHERE r.id = ?');
    $registrados = $pulados = $falhas = [];
    foreach ($ids as $id) {
        $buscar->execute([(int) $id]);
        $t = $buscar->fetch();
        if (!$t) {
            continue;
        }
        $rotulo = '#' . $t['id'] . ' ' . ($t['emitente_nome'] ?? 'sem pagador') . ' ' . formatMoney($t['valor']);
        if ($motivo = motivoNaoRegistrarBoleto($pdo, $t)) {
            $pulados[] = $rotulo . ': ' . $motivo;
            continue;
        }
        // Conta: a escolhida; senão a do título; título sem conta e uma só conta de boleto: ela.
        // Título numa conta que não emite boleto não vai sozinho para outra (escolha a conta no registro).
        $conta = $contaId ? $contas[$contaId] : ($contas[(int) $t['conta_destino_id']] ?? (!$t['conta_destino_id'] && count($contas) === 1 ? reset($contas) : null));
        if (!$conta) {
            registrarAtividade('boletos', 'emissao_boleto', 'Boleto NÃO emitido para o título ' . $rotulo . ': ' . ($t['conta_destino_id'] ? 'a conta do título não emite boleto' : 'sem conta do Inter definida'));
            $falhas[] = $rotulo . ($t['conta_destino_id'] ? ': a conta do título não emite boleto — escolha a conta do Inter no registro ou mude a conta do título' : ': escolha em qual conta do Inter registrar');
            continue;
        }
        try {
            emitirBoletoInter($pdo, $t, $conta);
            registrarAtividade('boletos', 'emissao_boleto', 'Boleto emitido no ' . $conta['nome'] . ' (registro em lote) para o título ' . $rotulo . ', vence ' . formatDate($t['data_vencimento']));
            $registrados[] = $rotulo;
        } catch (Throwable $e) {
            registrarAtividade('boletos', 'emissao_boleto', 'Boleto NÃO emitido no ' . $conta['nome'] . ' para o título ' . $rotulo . ': ' . $e->getMessage());
            $falhas[] = $rotulo . ': ' . $e->getMessage();
        }
    }
    return [$registrados, $pulados, $falhas];
}


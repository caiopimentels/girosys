<?php

// Banco Inter — API de Cobrança v3 (boleto com Pix) e webhook de pagamento.
// Autenticação: OAuth2 client_credentials com certificado do Inter (mTLS):
// o .crt e o .key gerados em Internet Banking › Soluções para sua empresa ›
// Nova integração ficam em storage/inter/<conta>/, fora do public/.
// Documentação: https://developers.inter.co/references/cobranca-bolepix

const INTER_ESCOPOS = 'boleto-cobranca.read boleto-cobranca.write';

/** Endereço base da API (INTER_URL_BASE no config.php sobrepõe — só para testes). */
function interUrlBase(array $conta): string
{
    if (defined('INTER_URL_BASE') && INTER_URL_BASE) {
        return rtrim(INTER_URL_BASE, '/');
    }
    return $conta['inter_ambiente'] === 'sandbox'
        ? 'https://cdpj-sandbox.partners.uatinter.co'
        : 'https://cdpj.partners.bancointer.com.br';
}

function contaTemInter(array $conta): bool
{
    return ($conta['integracao'] ?? '') === 'inter';
}

/** O que falta configurar para a conta emitir boleto (vazio = pronta). */
function pendenciasInter(array $conta): array
{
    $falta = [];
    if (!contaTemInter($conta)) {
        return ['integração com o Inter não está ativada nesta conta'];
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
        fn ($c) => !pendenciasInter($c)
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
        $pdo->prepare('UPDATE contas_bancarias SET inter_certificado = ?, inter_token = NULL WHERE id = ?')->execute([$destinos['crt'], $contaId]);
    }
    if (isset($destinos['key'])) {
        $pdo->prepare('UPDATE contas_bancarias SET inter_chave = ?, inter_token = NULL WHERE id = ?')->execute([$destinos['key'], $contaId]);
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

/** Nome da operação para a auditoria do banco, pelo método e caminho. */
function interOperacaoChamada(string $metodo, string $caminho): string
{
    return match (true) {
        str_contains($caminho, '/oauth/') => 'token',
        str_ends_with($caminho, '/webhook') => match ($metodo) { 'PUT' => 'registrar_webhook', 'DELETE' => 'excluir_webhook', default => 'consultar_webhook' },
        str_contains($caminho, '/webhook/callbacks') => 'reenviar_webhook',
        str_contains($caminho, '/cobrancas?') => 'listar_boletos',
        str_ends_with($caminho, '/pdf') => 'pdf_boleto',
        str_ends_with($caminho, '/cancelar') => 'cancelar_boleto',
        $metodo === 'POST' => 'emitir_boleto',
        default => 'consultar_boleto',
    };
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
 * Guarda a chamada na auditoria do banco (banco_chamadas). Segredos saem
 * mascarados e o PDF não é guardado. Nunca derruba a chamada.
 */
function registrarChamadaBanco(array $conta, string $metodo, string $caminho, $corpo, int $status, $resposta, ?string $erro, int $duracaoMs): void
{
    try {
        $operacao = interOperacaoChamada($metodo, $caminho);
        if (is_array($corpo) && isset($corpo['client_secret'])) {
            $corpo['client_secret'] = '••••••';
        }
        if (is_array($resposta) && isset($resposta['access_token'])) {
            $resposta['access_token'] = '••••••';
        }
        if (is_array($resposta) && isset($resposta['pdf'])) {
            $resposta['pdf'] = '[PDF em base64, ' . strlen((string) $resposta['pdf']) . ' caracteres — não guardado]';
        }
        $texto = fn ($v) => $v === null ? null : mb_substr(is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 0, 60000);
        $sucesso = $erro === null && $status >= 200 && $status < 300;
        $mensagem = $erro ?? ($sucesso ? null : interMensagemErro($status, $resposta));
        getDB()->prepare(
            'INSERT INTO banco_chamadas (conta_bancaria_id, operacao, conta_receber_id, usuario_id, origem, metodo, url, status_http, sucesso, requisicao, resposta, mensagem, duracao_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $conta['id'] ?? null, $operacao, interContextoTitulo(), usuarioAtualId(), usuarioAtualId() ? 'sistema' : 'automatico',
            $metodo, mb_substr(interUrlBase($conta) . $caminho, 0, 255), $status ?: null, $sucesso ? 1 : 0,
            $texto($corpo), $texto($resposta), $mensagem !== null ? mb_substr($mensagem, 0, 255) : null, $duracaoMs,
        ]);
    } catch (Throwable $e) {
        error_log('Falha ao registrar chamada ao banco: ' . $e->getMessage());
    }
}

/**
 * Chamada HTTP à API com o certificado da conta. Devolve [status, corpo decodificado].
 * $form = true manda application/x-www-form-urlencoded (só o token).
 * Toda chamada fica na auditoria do banco.
 */
function interHttp(array $conta, string $metodo, string $caminho, $corpo = null, ?string $token = null, bool $form = false): array
{
    $ch = curl_init(interUrlBase($conta) . $caminho);
    $headers = ['Accept: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if (!empty($conta['inter_conta_corrente'])) {
        $headers[] = 'x-conta-corrente: ' . preg_replace('/\D/', '', $conta['inter_conta_corrente']);
    }
    if ($corpo !== null) {
        $headers[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $form ? http_build_query($corpo) : json_encode($corpo, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSLCERT => $conta['inter_certificado'],
        CURLOPT_SSLKEY => $conta['inter_chave'],
    ]);
    $inicio = microtime(true);
    $resposta = curl_exec($ch);
    $duracao = (int) round((microtime(true) - $inicio) * 1000);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erroCurl = curl_error($ch);
    curl_close($ch);
    if ($resposta === false) {
        $erro = 'Sem resposta do Banco Inter: ' . $erroCurl;
        registrarChamadaBanco($conta, $metodo, $caminho, $corpo, $status, null, $erro, $duracao);
        throw new RuntimeException($erro);
    }
    $decodificada = json_decode((string) $resposta, true) ?? $resposta;
    registrarChamadaBanco($conta, $metodo, $caminho, $corpo, $status, $decodificada, null, $duracao);
    return [$status, $decodificada];
}

/** Mensagem legível de um erro da API ("title", "detail", "violacoes"...). */
function interMensagemErro(int $status, $corpo): string
{
    if (is_array($corpo)) {
        $partes = array_filter([$corpo['title'] ?? null, $corpo['detail'] ?? null, $corpo['message'] ?? null, $corpo['error_description'] ?? null]);
        foreach ((array) ($corpo['violacoes'] ?? []) as $v) {
            $partes[] = trim(($v['propriedade'] ?? '') . ': ' . ($v['razao'] ?? ''), ': ');
        }
        if ($partes) {
            return 'Inter (' . $status . '): ' . implode(' · ', $partes);
        }
    }
    return 'Inter respondeu ' . $status . (is_string($corpo) && $corpo !== '' ? ': ' . mb_substr(strip_tags($corpo), 0, 200) : '');
}

/** Access token (guardado criptografado até perto de vencer). */
function interToken(PDO $pdo, array $conta, bool $renovar = false): string
{
    if (!$renovar && $conta['inter_token'] && $conta['inter_token_expira'] && strtotime($conta['inter_token_expira']) > time() + 60) {
        $token = descriptografar($conta['inter_token']);
        if ($token) {
            return $token;
        }
    }
    if ($falta = pendenciasInter($conta)) {
        throw new InvalidArgumentException('Configure a integração com o Inter: falta ' . implode(', ', $falta) . '.');
    }
    [$status, $corpo] = interHttp($conta, 'POST', '/oauth/v2/token', [
        'client_id' => $conta['inter_client_id'],
        'client_secret' => descriptografar($conta['inter_client_secret']),
        'grant_type' => 'client_credentials',
        'scope' => INTER_ESCOPOS,
    ], null, true);
    if ($status !== 200 || empty($corpo['access_token'])) {
        throw new RuntimeException(interMensagemErro($status, $corpo));
    }
    $expira = date('Y-m-d H:i:s', time() + (int) ($corpo['expires_in'] ?? 3600));
    $pdo->prepare('UPDATE contas_bancarias SET inter_token = ?, inter_token_expira = ? WHERE id = ?')
        ->execute([criptografar($corpo['access_token']), $expira, $conta['id']]);
    return $corpo['access_token'];
}

/** Chamada autenticada; renova o token uma vez se o Inter responder 401. */
function interApi(PDO $pdo, array $conta, string $metodo, string $caminho, ?array $corpo = null): array
{
    [$status, $resposta] = interHttp($conta, $metodo, $caminho, $corpo, interToken($pdo, $conta));
    if ($status === 401) {
        [$status, $resposta] = interHttp($conta, $metodo, $caminho, $corpo, interToken($pdo, $conta, true));
    }
    if ($status >= 400) {
        throw new RuntimeException(interMensagemErro($status, $resposta));
    }
    return is_array($resposta) ? $resposta : [];
}

// ---------------------------------------------------------------
// Boleto
// ---------------------------------------------------------------

/**
 * Corpo da emissão: valor, vencimento, pagador (cadastro completo) e
 * multa/juros pela regra do tipo de recebimento (Cadastros › Tipos de recebimento).
 */
function corpoBoletoInter(PDO $pdo, array $titulo, array $pagador): array
{
    if ($falta = faltandoParaBoleto($pagador)) {
        throw new InvalidArgumentException('Complete o cadastro do pagador para emitir boleto: falta ' . implode(', ', $falta) . '.');
    }
    $doc = apenasDigitos((string) $pagador['documento']);
    $fone = apenasDigitos((string) ($pagador['celular'] ?: $pagador['telefone']));
    $corpo = [
        'seuNumero' => (string) $titulo['id'],
        'valorNominal' => round((float) $titulo['valor'], 2),
        'dataVencimento' => $titulo['data_vencimento'],
        'numDiasAgenda' => 60,
        'pagador' => array_filter([
            'cpfCnpj' => $doc,
            'tipoPessoa' => strlen($doc) === 14 ? 'JURIDICA' : 'FISICA',
            'nome' => mb_substr($pagador['nome'], 0, 100),
            'endereco' => mb_substr((string) $pagador['logradouro'], 0, 90),
            'numero' => mb_substr((string) $pagador['numero'], 0, 10),
            'complemento' => mb_substr((string) $pagador['complemento'], 0, 30),
            'bairro' => mb_substr((string) $pagador['bairro'], 0, 60),
            'cidade' => mb_substr((string) $pagador['cidade'], 0, 60),
            'uf' => $pagador['uf'],
            'cep' => apenasDigitos((string) $pagador['cep']),
            'email' => $pagador['email'] ?: null,
            'ddd' => strlen($fone) >= 10 ? substr($fone, 0, 2) : null,
            'telefone' => strlen($fone) >= 10 ? substr($fone, 2) : null,
        ], fn ($v) => $v !== null && $v !== ''),
    ];
    [$multaPct, $jurosMes] = regraAtualizacao($pdo, $titulo);
    if ($multaPct > 0) {
        $corpo['multa'] = ['codigo' => 'PERCENTUAL', 'taxa' => round($multaPct, 2)];
    }
    if ($jurosMes > 0) {
        $corpo['mora'] = ['codigo' => 'TAXAMENSAL', 'taxa' => round($jurosMes, 2)];
    }
    if (!empty($titulo['descricao'])) {
        $corpo['mensagem'] = ['linha1' => mb_substr($titulo['descricao'], 0, 78)];
    }
    return $corpo;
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
    $resposta = interApi($pdo, $conta, 'POST', '/cobranca/v3/cobrancas', corpoBoletoInter($pdo, $titulo, $pagador));
    $codigo = $resposta['codigoSolicitacao'] ?? null;
    if (!$codigo) {
        throw new RuntimeException('O Inter não devolveu o código da cobrança.');
    }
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
    $r = interApi($pdo, $conta, 'GET', '/cobranca/v3/cobrancas/' . rawurlencode($t['boleto_codigo']));
    $cob = $r['cobranca'] ?? [];
    $situacao = (string) ($cob['situacao'] ?? 'DESCONHECIDA');
    $pdo->prepare('UPDATE contas_receber SET boleto_situacao = ?, boleto_nosso_numero = COALESCE(?, boleto_nosso_numero), boleto_linha_digitavel = COALESCE(?, boleto_linha_digitavel),
                   boleto_codigo_barras = COALESCE(?, boleto_codigo_barras), boleto_pix = COALESCE(?, boleto_pix) WHERE id = ?')
        ->execute([$situacao, $r['boleto']['nossoNumero'] ?? null, $r['boleto']['linhaDigitavel'] ?? null, $r['boleto']['codigoBarras'] ?? null,
            $r['pix']['pixCopiaECola'] ?? null, $tituloId]);

    if ($situacao === 'RECEBIDO' && in_array($t['status'], ['pendente', 'devolvido'], true)) {
        $valor = (float) ($cob['valorTotalRecebido'] ?? $cob['valorNominal'] ?? $t['valor']);
        $data = substr((string) ($cob['dataSituacao'] ?? date('Y-m-d')), 0, 10) ?: date('Y-m-d');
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
    $r = interApi($pdo, $conta, 'GET', '/cobranca/v3/cobrancas/' . rawurlencode($titulo['boleto_codigo']) . '/pdf');
    $pdf = base64_decode((string) ($r['pdf'] ?? ''), true);
    if (!$pdf) {
        throw new RuntimeException('O Inter não devolveu o PDF do boleto.');
    }
    return $pdf;
}

function cancelarBoletoInter(PDO $pdo, array $titulo, string $motivo): void
{
    $conta = contaBancaria($pdo, (int) $titulo['boleto_conta_id']);
    interContextoTitulo((int) $titulo['id'], true);
    interApi($pdo, $conta, 'POST', '/cobranca/v3/cobrancas/' . rawurlencode($titulo['boleto_codigo']) . '/cancelar', ['motivoCancelamento' => mb_substr($motivo ?: 'Cancelado pelo beneficiário', 0, 50)]);
    $pdo->prepare("UPDATE contas_receber SET boleto_situacao = 'CANCELADO' WHERE id = ?")->execute([$titulo['id']]);
}

function rotuloSituacaoBoleto(?string $s): string
{
    return [
        'EMITIDO' => 'Emitido', 'A_RECEBER' => 'A receber', 'ATRASADO' => 'Atrasado', 'RECEBIDO' => 'Pago', 'MARCADO_RECEBIDO' => 'Marcado como pago',
        'CANCELADO' => 'Cancelado', 'EXPIRADO' => 'Expirado', 'FALHA_EMISSAO' => 'Falha na emissão', 'EM_PROCESSAMENTO' => 'Em processamento', 'PROTESTO' => 'Em protesto',
    ][$s ?? ''] ?? ($s ?: '-');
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
    interApi($pdo, $conta, 'PUT', '/cobranca/v3/cobrancas/webhook', ['webhookUrl' => $url]);
    $pdo->prepare('UPDATE contas_bancarias SET webhook_registrado_em = NOW() WHERE id = ?')->execute([$conta['id']]);
    return $url;
}

/** Webhook cadastrado hoje no banco (endereço e data), ou null se não houver. */
function consultarWebhookInter(PDO $pdo, array $conta): ?array
{
    interContextoTitulo(null, true);
    try {
        $r = interApi($pdo, $conta, 'GET', '/cobranca/v3/cobrancas/webhook');
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), '(404)') || str_contains($e->getMessage(), ' 404')) {
            return null;
        }
        throw $e;
    }
    return !empty($r['webhookUrl']) ? $r : null;
}

function excluirWebhookInter(PDO $pdo, array $conta): void
{
    interContextoTitulo(null, true);
    interApi($pdo, $conta, 'DELETE', '/cobranca/v3/cobrancas/webhook');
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
    foreach ($avisos as $aviso) {
        $codigo = (string) ($aviso['codigoSolicitacao'] ?? '');
        $pdo->prepare('INSERT INTO webhook_eventos (conta_id, codigo, situacao, payload, ip) VALUES (?, ?, ?, ?, ?)')
            ->execute([$contaId, $codigo ?: null, $aviso['situacao'] ?? null, json_encode($aviso, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), $_SERVER['REMOTE_ADDR'] ?? null]);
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
 * Consulta no banco os boletos em aberto e dá baixa nos pagos (cron e a aba
 * Conferir boletos). Devolve [conferidos, pagos, erros[id => mensagem], situacoes[id => situação]].
 */
function conferirBoletosInter(PDO $pdo, ?int $contaId = null): array
{
    $boletos = boletosEmAberto($pdo, $contaId);
    $pagos = 0;
    $erros = [];
    $situacoes = [];
    foreach ($boletos as $b) {
        try {
            $situacoes[$b['id']] = consultarBoletoInter($pdo, (int) $b['id']);
            $pagos += $situacoes[$b['id']] === 'RECEBIDO' ? 1 : 0;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $erros[$b['id']] = $e->getMessage();
        }
    }
    return [count($boletos), $pagos, $erros, $situacoes];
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
    $itens = [];
    for ($pagina = 0; $pagina < 50; $pagina++) {
        // Na v3 a paginação vai como "paginacao.paginaAtual" / "paginacao.itensPorPagina";
        // sem o prefixo o Inter ignora e devolve sempre a 1ª página (boletos faltando e repetidos).
        $query = array_filter([
            'dataInicial' => $de, 'dataFinal' => $ate, 'filtrarDataPor' => 'VENCIMENTO',
            'cpfCnpjPessoaPagadora' => $documentoPagador ? apenasDigitos($documentoPagador) : null,
            'paginacao.itensPorPagina' => 100, 'paginacao.paginaAtual' => $pagina,
            'itensPorPagina' => 100, 'paginaAtual' => $pagina, // forma antiga, que o Inter aceitava sem erro
        ], fn ($v) => $v !== null);
        $r = interApi($pdo, $conta, 'GET', '/cobranca/v3/cobrancas?' . http_build_query($query));
        $novos = 0;
        foreach ((array) ($r['cobrancas'] ?? $r['content'] ?? []) as $item) {
            $c = $item['cobranca'] ?? $item;
            $codigo = (string) ($c['codigoSolicitacao'] ?? '');
            if ($codigo === '' || isset($itens[$codigo])) {
                continue; // mesma cobrança de novo: não duplica
            }
            $novos++;
            $itens[$codigo] = [
                'codigo' => (string) ($c['codigoSolicitacao'] ?? ''),
                'seu_numero' => (string) ($c['seuNumero'] ?? ''),
                'nosso_numero' => (string) ($item['boleto']['nossoNumero'] ?? $c['nossoNumero'] ?? ''),
                'situacao' => (string) ($c['situacao'] ?? ''),
                'valor' => (float) ($c['valorNominal'] ?? 0),
                'vencimento' => substr((string) ($c['dataVencimento'] ?? ''), 0, 10),
                'emissao' => substr((string) ($c['dataEmissao'] ?? ''), 0, 10),
                'pagador_nome' => (string) ($c['pagador']['nome'] ?? ''),
                'pagador_documento' => apenasDigitos((string) ($c['pagador']['cpfCnpj'] ?? '')),
                'linha' => $item['boleto']['linhaDigitavel'] ?? null,
                'barras' => $item['boleto']['codigoBarras'] ?? null,
                'pix' => $item['pix']['pixCopiaECola'] ?? null,
            ];
        }
        $totalPaginas = (int) ($r['totalPaginas'] ?? 1);
        // Página sem nada novo: o banco repetiu a anterior; para aqui em vez de rodar à toa.
        if ($pagina + 1 >= $totalPaginas || !$novos) {
            break;
        }
    }
    return array_values($itens);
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
        $r = interApi($pdo, $conta, 'GET', '/cobranca/v3/cobrancas/' . rawurlencode($numero));
        $c = $r['cobranca'] ?? [];
        $achada = ['codigo' => $numero, 'situacao' => (string) ($c['situacao'] ?? ''), 'emissao' => substr((string) ($c['dataEmissao'] ?? ''), 0, 10),
            'nosso_numero' => (string) ($r['boleto']['nossoNumero'] ?? ''), 'linha' => $r['boleto']['linhaDigitavel'] ?? null, 'barras' => $r['boleto']['codigoBarras'] ?? null, 'pix' => $r['pix']['pixCopiaECola'] ?? null];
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
function sugerirVinculosInter(PDO $pdo, array $conta, string $de, string $ate): array
{
    $cobrancas = buscarCobrancasInter($pdo, $conta, $de, $ate);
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

    // 2. Token (credenciais + certificado)
    $inicio = microtime(true);
    try {
        interToken($pdo, $conta, true);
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
        $conta = $contaId ? $contas[$contaId] : ($contas[(int) $t['conta_destino_id']] ?? (count($contas) === 1 ? reset($contas) : null));
        if (!$conta) {
            $falhas[] = $rotulo . ': escolha em qual conta do Inter registrar';
            continue;
        }
        try {
            emitirBoletoInter($pdo, $t, $conta);
            registrarAtividade('boletos', 'emissao_boleto', 'Boleto emitido no ' . $conta['nome'] . ' (registro em lote) para o título ' . $rotulo . ', vence ' . formatDate($t['data_vencimento']));
            $registrados[] = $rotulo;
        } catch (Throwable $e) {
            $falhas[] = $rotulo . ': ' . $e->getMessage();
        }
    }
    return [$registrados, $pulados, $falhas];
}


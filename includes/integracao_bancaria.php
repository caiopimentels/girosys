<?php

// Liga o sistema à integração bancária, a peça única do banco (usada também
// pelo UniPHD), que fica FORA da pasta do sistema:
//   servidor: /var/www/integracao_bancaria  (ao lado de /var/www/girosys)
//   local:    Programcao/integracao_bancaria (ao lado de meu_sistema)
// Em outro lugar: define('INTEGRACAO_BANCARIA_DIR', '/caminho') no config.php.
//
// Lá fica a conversa com o banco (endereços, formatos, leitura das
// respostas e dos avisos). Aqui ficam o que é deste sistema: credenciais e
// certificados (contas_bancarias), cache do token, auditoria
// (banco_chamadas) e as regras dos títulos (includes/inter.php).

// Menor versão da integração com que este sistema funciona (a 1.6 trouxe o Inter).
const INTEGRACAO_BANCARIA_VERSAO_MINIMA = '1.6';

// Integrações que este sistema já sabe usar.
const INTEGRACOES_DO_SISTEMA = ['inter'];

(function () {
    $pasta = defined('INTEGRACAO_BANCARIA_DIR') ? INTEGRACAO_BANCARIA_DIR : dirname(__DIR__, 2) . '/integracao_bancaria';
    if (!is_file($pasta . '/carregar.php')) {
        define('INTEGRACAO_BANCARIA_PROBLEMA', 'A pasta da integração bancária não foi encontrada em ' . $pasta
            . '. Boletos e avisos do banco não funcionam até ela ser instalada.');
        error_log('[Integração bancária] ' . INTEGRACAO_BANCARIA_PROBLEMA);
        return;
    }
    require_once $pasta . '/carregar.php';
    if (version_compare(INTEGRACAO_BANCARIA_VERSAO, INTEGRACAO_BANCARIA_VERSAO_MINIMA, '<')
        || (int) INTEGRACAO_BANCARIA_VERSAO !== (int) INTEGRACAO_BANCARIA_VERSAO_MINIMA
        || !function_exists('interChamarApi')) {
        define('INTEGRACAO_BANCARIA_PROBLEMA', 'A integração bancária instalada é a versão ' . INTEGRACAO_BANCARIA_VERSAO
            . ', e este sistema precisa da ' . INTEGRACAO_BANCARIA_VERSAO_MINIMA . ' ou mais nova (com o Banco Inter). Atualize a pasta integracao_bancaria no servidor.');
        error_log('[Integração bancária] ' . INTEGRACAO_BANCARIA_PROBLEMA);
    }
})();

// Problema na instalação da integração, ou null.
function problemaIntegracaoBancaria(): ?string
{
    return defined('INTEGRACAO_BANCARIA_PROBLEMA') ? INTEGRACAO_BANCARIA_PROBLEMA : null;
}

/**
 * A conta como a integração espera (nomes da pasta compartilhada): as
 * colunas inter_* daqui viram api_*.
 */
function contaParaIntegracao(array $conta): array
{
    return [
        'id' => (int) $conta['id'],
        'api_ambiente' => $conta['inter_ambiente'] === 'sandbox' ? 'sandbox' : 'producao',
        'api_client_id' => (string) $conta['inter_client_id'],
        'conta_corrente' => (string) ($conta['inter_conta_corrente'] ?? ''),
    ];
}

/**
 * O "contato" do sistema que a integração usa em cada chamada: token (com
 * cache na conta), auditoria (banco_chamadas) e certificado. $escopo
 * 'extrato' usa o token do extrato (permissão à parte no Inter).
 */
function contextoInter(PDO $pdo, array $linha, string $escopo = 'cobranca'): array
{
    $conta = ['_id' => (int) $linha['id']];
    return [
        'token' => function (bool $forcarNovo) use ($pdo, $conta, $escopo): array {
            try {
                return ['ok' => true, 'token' => interToken($pdo, contaBancaria($pdo, $conta['_id']), $forcarNovo, $escopo), 'mensagem' => ''];
            } catch (Throwable $e) {
                return ['ok' => false, 'token' => null, 'mensagem' => $e->getMessage()];
            }
        },
        'registrar' => function ($operacao, $metodo, $url, $requisicao, ?int $status, $resposta, ?string $correlacao, int $ms, string $mensagem) use ($conta): void {
            registrarChamadaBanco($conta['_id'], (string) $operacao, (string) $metodo, (string) $url, $requisicao, $status, $resposta, $mensagem, $ms);
        },
        'certificado' => ['arquivo' => (string) $linha['inter_certificado'], 'chave' => (string) $linha['inter_chave'], 'senha' => null],
        'user_agent' => 'GiroSys/1.0',
        'url_base' => defined('INTER_URL_BASE') && INTER_URL_BASE ? INTER_URL_BASE : null, // só para testes
    ];
}

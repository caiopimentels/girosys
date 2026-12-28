<?php
// Rotinas automáticas, chamadas pelo cron do servidor (fora do site), como no UniPHD:
//
//   php scripts/rotinas.php boletos        → a cada 5 minutos: no horário marcado em
//                                            cada conta do Inter (Contas bancárias ›
//                                            Conferir boletos), uma vez por dia, confere
//                                            todos os boletos, baixa os pagos e liga os
//                                            que têm o nosso número no título
//   php scripts/rotinas.php boletos-agora  → a mesma conferência, já, em todas as contas
//   (a passada "boletos" também lê o extrato e baixa os cheques, no horário
//    de cheques de cada conta — padrão 09:00)
//   php scripts/rotinas.php cheques-agora  → lê o extrato e trata os cheques, já
//   (e lança o rendimento das contas que rendem, ex.: 120% do CDI)
//
// Não precisa de cron próprio: o despertador único da integração bancária
// (/var/www/integracao_bancaria/rotinas.php) chama scripts/rotinas_banco.php a cada 5 minutos.
require __DIR__ . '/../includes/bootstrap_webhook.php';
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
@set_time_limit(0);

$pdo = getDB();
switch ($argv[1] ?? '') {
    case 'boletos':
    case 'boletos-agora':
        foreach (conferenciaAutomaticaBoletos($pdo, ($argv[1] ?? '') === 'boletos-agora') as $conta => $resumo) {
            echo date('Y-m-d H:i:s') . " {$conta}: {$resumo}\n";
        }
        // Na mesma passada: os cheques pelo extrato, no horário deles (09:00).
        if (($argv[1] ?? '') === 'boletos') {
            foreach (chequesAutomaticos($pdo) as $conta => $resumo) {
                echo date('Y-m-d H:i:s') . " {$conta} (cheques): {$resumo}\n";
            }
            // E o rendimento das contas que rendem (CDI do Banco Central).
            foreach (processarRendimentos($pdo) as $conta => $total) {
                echo date('Y-m-d H:i:s') . " {$conta} (rendimento): " . formatMoney($total) . "\n";
            }
        }
        break;

    case 'cheques-agora':
        foreach (chequesAutomaticos($pdo, true) as $conta => $resumo) {
            echo date('Y-m-d H:i:s') . " {$conta} (cheques): {$resumo}\n";
        }
        break;

    default:
        fwrite(STDERR, "Uso: php scripts/rotinas.php boletos|boletos-agora|cheques-agora\n");
        exit(1);
}

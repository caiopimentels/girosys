<?php
// Chamado pelo despertador único da integração bancária
// (/var/www/integracao_bancaria/rotinas.php, a cada 5 minutos — ver o README de lá).
// Aqui é o GiroSys que decide: cada conta do Inter é conferida uma vez por dia,
// no horário marcado em Contas bancárias › Conferir boletos.
$argv = [$argv[0] ?? '', 'boletos'];
require __DIR__ . '/rotinas.php';

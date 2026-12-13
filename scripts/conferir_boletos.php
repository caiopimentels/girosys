<?php
// Mantido para o cron antigo: faz a conferência completa já, em todas as
// contas do Inter. O novo é scripts/rotinas.php (ver o comentário de lá).
$argv = [$argv[0] ?? '', 'boletos-agora'];
require __DIR__ . '/rotinas.php';

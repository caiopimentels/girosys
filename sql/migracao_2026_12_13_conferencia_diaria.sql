-- migracao_2026_12_13_conferencia_diaria.sql
-- Conferência diária dos boletos (igual ao UniPHD): uma vez por dia, no
-- horário escolhido em Contas bancárias › Conferir boletos, a rotina do cron
-- (scripts/rotinas.php boletos) pergunta ao Inter a situação de tudo, baixa
-- o que foi pago e liga os boletos cujo nosso número já está no título.
-- Horário vazio = desligada. As contas do Inter já começam às 07:00.
ALTER TABLE contas_bancarias
    ADD COLUMN conferencia_horario TIME DEFAULT NULL AFTER inter_boleto_automatico,
    ADD COLUMN conferencia_ultima_em DATETIME DEFAULT NULL AFTER conferencia_horario,
    ADD COLUMN conferencia_ultima_resumo VARCHAR(255) DEFAULT NULL AFTER conferencia_ultima_em;
UPDATE contas_bancarias SET conferencia_horario = '07:00:00' WHERE integracao = 'inter';

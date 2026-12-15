-- migracao_2026_12_14_expiracao_boleto.sql
-- Expiração do boleto no Inter (numDiasAgenda): por quantos dias depois do
-- vencimento o boleto ainda aceita pagamento; passado isso o banco dá baixa
-- sozinho. De 0 a 60 (60 era o que o sistema já mandava).
ALTER TABLE contas_bancarias
    ADD COLUMN inter_dias_expiracao TINYINT UNSIGNED NOT NULL DEFAULT 60 COMMENT 'dias após o vencimento para o Inter baixar o boleto (0 a 60)' AFTER inter_boleto_automatico;

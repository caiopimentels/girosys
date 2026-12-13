-- migracao_2026_12_13_boleto_automatico.sql
-- Conta do Inter que registra sozinha os boletos dos títulos de uma operação
-- ao gravar (tipos que registram boleto e que caem nesta conta).
ALTER TABLE contas_bancarias
    ADD COLUMN inter_boleto_automatico TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'registrar boletos ao gravar a operação' AFTER inter_conta_corrente;

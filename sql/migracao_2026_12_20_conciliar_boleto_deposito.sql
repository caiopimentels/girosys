-- Extrato: "conciliado" = o lançamento bateu com um título que já estava
-- recebido (baixa feita à mão); nada é alterado no título.
ALTER TABLE extrato_cheques
    MODIFY situacao ENUM('baixado', 'devolvido', 'conferir', 'ignorado', 'conciliado') NOT NULL;

-- Boleto de depósito do Inter que junta vários títulos: o nosso número dele
-- fica em cada título; quando o pagamento aparece no extrato, todos baixam.
ALTER TABLE contas_receber
    ADD COLUMN boleto_deposito VARCHAR(40) NULL AFTER boleto_nosso_numero,
    ADD KEY idx_boleto_deposito (boleto_deposito);

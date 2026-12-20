-- O que a integração do Inter faz em cada conta (marcado na aba API do banco):
-- inter_boletos (já existe) = emite e baixa boletos; inter_cheques = baixa os
-- cheques pelo extrato; inter_depositos = baixa os boletos de depósito pelo extrato.
ALTER TABLE contas_bancarias
    ADD COLUMN inter_cheques TINYINT(1) NOT NULL DEFAULT 1 AFTER inter_boletos,
    ADD COLUMN inter_depositos TINYINT(1) NOT NULL DEFAULT 1 AFTER inter_cheques;

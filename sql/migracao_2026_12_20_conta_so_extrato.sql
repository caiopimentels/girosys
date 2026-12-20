-- Conta do Inter só para o extrato (cheques), sem emitir boletos.
-- 1 = emite boletos (como antes); 0 = a integração só lê o extrato.
ALTER TABLE contas_bancarias
    ADD COLUMN inter_boletos TINYINT(1) NOT NULL DEFAULT 1 AFTER inter_boleto_automatico;

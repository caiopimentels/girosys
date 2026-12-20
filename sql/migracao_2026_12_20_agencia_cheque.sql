-- Agência do cheque (o extrato do Inter traz banco, agência e nº do cheque
-- compensado; os três são conferidos para dar a baixa sozinho).
ALTER TABLE contas_receber
    ADD COLUMN agencia_titulo VARCHAR(10) NULL AFTER banco_titulo;

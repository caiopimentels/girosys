-- Depósito de cheque só baixa quando compensa (saldo do Inter sem bloqueio).
-- compensado_em NULL = ainda bloqueado no banco. Os lançamentos que já existiam ficam como compensados.
ALTER TABLE extrato_cheques
    MODIFY situacao ENUM('baixado','devolvido','conferir','ignorado','conciliado','compensando') NOT NULL,
    ADD COLUMN compensado_em DATE NULL AFTER observacao;
UPDATE extrato_cheques SET compensado_em = data;

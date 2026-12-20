-- Cheques baixados pelo extrato do Inter: uma vez por dia (09:00), lê o
-- extrato da conta, dá baixa nos cheques depositados e marca os devolvidos.

-- Token do extrato (permissão própria no Inter) e o horário da rotina.
ALTER TABLE contas_bancarias
    ADD COLUMN inter_token_extrato TEXT NULL AFTER inter_token_expira,
    ADD COLUMN inter_token_extrato_expira DATETIME NULL AFTER inter_token_extrato,
    ADD COLUMN cheques_horario TIME DEFAULT NULL AFTER conferencia_ultima_resumo,
    ADD COLUMN cheques_ultima_em DATETIME DEFAULT NULL AFTER cheques_horario,
    ADD COLUMN cheques_ultima_resumo VARCHAR(255) DEFAULT NULL AFTER cheques_ultima_em;
UPDATE contas_bancarias SET cheques_horario = '09:00:00' WHERE integracao = 'inter';

-- Lançamentos de cheque lidos do extrato (cada um uma vez só) e o que foi feito.
CREATE TABLE extrato_cheques (
    id INT AUTO_INCREMENT PRIMARY KEY,
    conta_id INT NOT NULL,
    id_banco VARCHAR(80) NOT NULL,
    data DATE NOT NULL,
    operacao CHAR(1) NOT NULL,            -- C = depósito (crédito), D = devolução (débito)
    valor DECIMAL(14,2) NOT NULL,
    texto VARCHAR(255) NULL,
    situacao ENUM('baixado', 'devolvido', 'conferir', 'ignorado') NOT NULL,
    titulos VARCHAR(255) NULL,            -- ids dos títulos (separados por vírgula)
    observacao VARCHAR(255) NULL,
    resolvido_por INT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY (conta_id, id_banco),
    FOREIGN KEY (conta_id) REFERENCES contas_bancarias(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

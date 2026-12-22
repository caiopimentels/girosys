-- Operação gravada é imutável: o borderô (títulos como foram descontados)
-- fica guardado aqui. Mexer depois no título em Contas a receber (pagador,
-- valor, vencimento, nº...) não muda mais a operação.
CREATE TABLE IF NOT EXISTS operacao_titulos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    operacao_id INT NOT NULL,
    conta_receber_id INT NULL COMMENT 'o título em Contas a receber (situação, boleto, recebimento)',
    tipo VARCHAR(30) NOT NULL,
    emitente_nome VARCHAR(255) NULL,
    emitente_documento VARCHAR(20) NULL,
    banco_titulo VARCHAR(60) NULL,
    agencia_titulo VARCHAR(10) NULL,
    numero_titulo VARCHAR(60) NULL,
    valor DECIMAL(14,2) NOT NULL,
    data_vencimento DATE NOT NULL,
    dias INT NOT NULL DEFAULT 0,
    juros DECIMAL(14,2) NOT NULL DEFAULT 0,
    valor_liquido DECIMAL(14,2) NOT NULL,
    conta_nome VARCHAR(100) NULL,
    KEY idx_operacao (operacao_id),
    KEY idx_titulo (conta_receber_id),
    FOREIGN KEY (operacao_id) REFERENCES operacoes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Operações que já existem: guarda como os títulos estão hoje.
INSERT INTO operacao_titulos (operacao_id, conta_receber_id, tipo, emitente_nome, emitente_documento, banco_titulo, agencia_titulo, numero_titulo,
                              valor, data_vencimento, dias, juros, valor_liquido, conta_nome)
SELECT r.operacao_id, r.id, r.tipo, e.nome, e.documento, r.banco_titulo, r.agencia_titulo, r.numero_titulo,
       r.valor, r.data_vencimento, COALESCE(r.dias, 0), r.juros, COALESCE(r.valor_liquido, r.valor - r.juros), c.nome
FROM contas_receber r
LEFT JOIN pessoas e ON e.id = r.emitente_id
LEFT JOIN contas_bancarias c ON c.id = r.conta_destino_id
WHERE r.operacao_id IS NOT NULL AND r.juros IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM operacao_titulos x WHERE x.conta_receber_id = r.id)
ORDER BY r.operacao_id, r.data_vencimento, r.id;

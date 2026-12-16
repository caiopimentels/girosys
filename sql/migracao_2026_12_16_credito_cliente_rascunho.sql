-- Crédito ao cliente: lançamento a favor dele (não sai dinheiro, não corrige
-- pela taxa); entra na próxima operação aumentando o que ele recebe.
ALTER TABLE adiantamentos ADD COLUMN credito TINYINT(1) NOT NULL DEFAULT 0 AFTER valor_utilizado;

-- Operação salva sem concluir (orçamento / rascunho): guarda o que foi digitado.
CREATE TABLE operacoes_rascunhos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cliente_nome VARCHAR(150) NULL,
    total DECIMAL(14,2) NOT NULL DEFAULT 0,
    dados JSON NOT NULL,
    usuario_id INT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

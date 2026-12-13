-- migracao_2026_12_13_renda_pessoal.sql
-- Minha renda (CLT): receita e despesa de cada mês, de cada usuário, só para
-- acompanhar a evolução. Não mistura com contas, caixa nem relatórios do sistema.
CREATE TABLE IF NOT EXISTS renda_pessoal (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    mes DATE NOT NULL COMMENT 'sempre o dia 1 do mês',
    receita DECIMAL(14,2) NOT NULL DEFAULT 0,
    despesa DECIMAL(14,2) NOT NULL DEFAULT 0,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_renda_usuario_mes (usuario_id, mes),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

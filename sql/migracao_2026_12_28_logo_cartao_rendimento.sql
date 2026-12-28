-- Logo do cartão e do banco da conta (imagem enviada no cadastro).
ALTER TABLE cartoes
    ADD COLUMN logo VARCHAR(200) NULL AFTER bandeira;
ALTER TABLE contas_bancarias
    ADD COLUMN logo VARCHAR(200) NULL AFTER cor;

-- Rendimento automático da conta: % do CDI (ex.: 120% do CDI) ou taxa fixa
-- ao mês, creditado todo dia útil ou uma vez no fim do mês. O sistema lança
-- o rendimento no extrato sozinho; rendimento_ate = último dia já calculado.
ALTER TABLE contas_bancarias
    ADD COLUMN rendimento_tipo ENUM('nenhum', 'cdi', 'prefixado') NOT NULL DEFAULT 'nenhum' AFTER ativo,
    ADD COLUMN rendimento_percentual DECIMAL(8,4) NULL COMMENT '% do CDI ou % ao mês' AFTER rendimento_tipo,
    ADD COLUMN rendimento_credito ENUM('diario', 'mensal') NOT NULL DEFAULT 'diario' AFTER rendimento_percentual,
    ADD COLUMN rendimento_desde DATE NULL COMMENT 'primeiro dia que rende' AFTER rendimento_credito,
    ADD COLUMN rendimento_ate DATE NULL COMMENT 'último dia já calculado' AFTER rendimento_desde;

-- CDI diário (% ao dia útil), série 12 do Banco Central.
CREATE TABLE IF NOT EXISTS cdi_diario (
    data DATE PRIMARY KEY,
    taxa DECIMAL(12,8) NOT NULL COMMENT '% ao dia'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

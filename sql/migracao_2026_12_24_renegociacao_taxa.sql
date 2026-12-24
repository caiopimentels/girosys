-- Renegociação com taxa ao pagador: % a.m. (juros simples do dia base até
-- cada vencimento) cobrados nas novas parcelas.
ALTER TABLE renegociacoes
    ADD COLUMN taxa DECIMAL(7,4) NULL COMMENT '% a.m. cobrada do pagador nas novas parcelas (juros simples até cada vencimento)' AFTER destino_encargos,
    ADD COLUMN juros_taxa DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'juros dessa taxa, já dentro do total_novo' AFTER taxa;

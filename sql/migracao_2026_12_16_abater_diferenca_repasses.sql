-- Diferença a favor do cliente abatida do que ele me deve: o uso do repasse
-- entra na operação marcado como abatimento (pode ser desfeito na tela da operação).
ALTER TABLE operacao_adiantamentos ADD COLUMN abatimento TINYINT(1) NOT NULL DEFAULT 0 AFTER valor_perdoado;

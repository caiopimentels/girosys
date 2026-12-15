-- Repasse usado em parte numa operação pode ter o resto dado como quitado
-- (ex.: faltaram R$ 5,00 e você perdoa). Guarda quanto foi perdoado para
-- devolver ao repasse se a operação for excluída.
ALTER TABLE operacao_adiantamentos ADD COLUMN valor_perdoado DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER valor_usado;

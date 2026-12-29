-- Categoria de levantamento de capital: compra no cartão / conta a pagar dela não é despesa
-- (é dívida que se devolve). A categoria "Cartão de crédito" já começa marcada; confira em Categorias.
ALTER TABLE categorias ADD COLUMN levantamento_capital TINYINT(1) NOT NULL DEFAULT 0 AFTER tipo;
UPDATE categorias SET levantamento_capital = 1 WHERE nome = 'Cartão de crédito' AND tipo = 'despesa';

-- Boleto expirado (o banco baixou e não aceita mais): o título em aberto
-- fica sem nosso número, pronto para prorrogar com boleto novo.
UPDATE contas_receber
   SET boleto_nosso_numero = NULL, boleto_linha_digitavel = NULL, boleto_codigo_barras = NULL, boleto_pix = NULL
 WHERE boleto_situacao = 'EXPIRADO' AND status IN ('pendente', 'devolvido');

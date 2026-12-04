-- live.sql - Tabela da tela Live (vendas e condições feitas na live)
-- O sistema cria esta tabela sozinho na primeira vez que abre a Nova venda ou a tela Live.
-- Rode este arquivo no phpMyAdmin só se preferir criar antes (com o banco selecionado). Pode rodar mais de uma vez.
-- Uma linha por venda/condição marcada como "Venda da live", com a data da live escolhida na Nova venda.

CREATE TABLE IF NOT EXISTS `LIVE_VENDA` (
    `CODIGO_VENDA` INT      NOT NULL PRIMARY KEY,   -- VENDAS.CODIGO_VENDA
    `DATA_LIVE`    DATE     NOT NULL,               -- dia da live (não é a data da nota)
    `CRIADO_EM`    DATETIME NOT NULL,
    KEY `IDX_LIVE_DATA` (`DATA_LIVE`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

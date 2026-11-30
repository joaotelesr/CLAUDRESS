-- melhorenvio.sql - Tabelas do envio pelo Melhor Envio (etiquetas dos Correios).
-- O sistema cria estas tabelas sozinho na primeira vez que abre a tela Envios; este arquivo é só referência.

CREATE TABLE IF NOT EXISTS MELHORENVIO_CONFIG (
    CHAVE VARCHAR(60) NOT NULL PRIMARY KEY,   -- ambiente, token_teste, token_producao, remetente, pacotes...
    VALOR TEXT        NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ENVIO_MELHORENVIO (
    ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    CODIGO_VENDA      INT           NOT NULL,
    CODIGO_CLIENTE    INT           NULL,
    AMBIENTE          VARCHAR(10)   NOT NULL,   -- teste | producao
    ORDEM_ID          VARCHAR(60)   NULL,       -- id do envio no Melhor Envio
    PROTOCOLO         VARCHAR(60)   NULL,
    SERVICO_ID        INT           NOT NULL,   -- 1 PAC, 2 SEDEX, 17 Mini Envios
    SERVICO_NOME      VARCHAR(60)   NOT NULL,
    PRECO             DECIMAL(12,2) NOT NULL DEFAULT 0,
    PRAZO_DIAS        INT           NULL,
    PESO              DECIMAL(8,3)  NOT NULL,   -- kg
    ALTURA            INT           NOT NULL,   -- cm
    LARGURA           INT           NOT NULL,
    COMPRIMENTO       INT           NOT NULL,
    VALOR_DECLARADO   DECIMAL(12,2) NOT NULL DEFAULT 0,
    STATUS            VARCHAR(20)   NOT NULL,   -- Carrinho, Pago, Etiqueta pronta, Postado, Entregue, Não entregue, Cancelado, Expirado
    RASTREIO          VARCHAR(60)   NULL,
    URL_ETIQUETA      VARCHAR(500)  NULL,
    ULTIMO_ERRO       TEXT          NULL,
    DATA_CRIACAO      DATETIME      NOT NULL,
    DATA_ATUALIZACAO  DATETIME      NULL,
    DATA_POSTAGEM     DATETIME      NULL,
    DATA_ENTREGA      DATETIME      NULL,
    DATA_CANCELAMENTO DATETIME      NULL,
    WHATSAPP_ENVIADO  DATETIME      NULL,
    INDEX IDX_ENVIO_ME_VENDA (CODIGO_VENDA)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Frete escolhido na Nova venda (cartão Entrega): a tela da etiqueta já abre com este serviço e pacote
CREATE TABLE IF NOT EXISTS FRETE_COTACAO_VENDA (
    CODIGO_VENDA  INT           NOT NULL PRIMARY KEY,
    SERVICO_ID    INT           NOT NULL,
    SERVICO_NOME  VARCHAR(60)   NOT NULL,
    PRECO         DECIMAL(12,2) NOT NULL DEFAULT 0,
    PRAZO_DIAS    INT           NULL,
    PESO          DECIMAL(8,3)  NOT NULL,
    ALTURA        INT           NOT NULL,
    LARGURA       INT           NOT NULL,
    COMPRIMENTO   INT           NOT NULL,
    DATA          DATETIME      NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Outro endereço de entrega escolhido na Nova venda (quando não é o do cadastro da cliente); a etiqueta usa este
CREATE TABLE IF NOT EXISTS ENTREGA_VENDA (
    CODIGO_VENDA INT          NOT NULL PRIMARY KEY,
    CEP          VARCHAR(9)   NOT NULL,
    ENDERECO     VARCHAR(120) NOT NULL,
    NUMERO       VARCHAR(20)  NOT NULL,
    COMPLEMENTO  VARCHAR(60)  NULL,
    BAIRRO       VARCHAR(60)  NOT NULL,
    CIDADE       VARCHAR(60)  NOT NULL,
    UF           CHAR(2)      NOT NULL,
    DATA         DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

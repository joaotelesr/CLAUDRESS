<?php
/**
 * melhorenvio_funcoes.php - Envios pelos Correios e transportadoras usando a API do Melhor Envio.
 *
 * Fluxo de uma etiqueta (tudo pela API v2 do Melhor Envio):
 *   1. Cotação      POST /api/v2/me/shipment/calculate  → preço e prazo de PAC, SEDEX, Mini Envios...
 *   2. Carrinho     POST /api/v2/me/cart                → devolve o id (UUID) do envio
 *   3. Compra       POST /api/v2/me/shipment/checkout   → paga com o saldo da carteira do Melhor Envio
 *   4. Gerar        POST /api/v2/me/shipment/generate   → cria a etiqueta
 *   5. Imprimir     POST /api/v2/me/shipment/print      → link da etiqueta
 *   6. Rastreio     POST /api/v2/me/shipment/tracking   → código de rastreio e situação (postado, entregue)
 *   Cancelar        POST /api/v2/me/shipment/cancel     → o valor volta para o saldo
 *
 * Cada passo grava a situação na tabela ENVIO_MELHORENVIO. Se algo falhar no meio (internet caiu, saldo
 * acabou), o botão "Continuar" retoma de onde parou, sem comprar a etiqueta duas vezes.
 *
 * Configurações (token, remetente, pacotes padrão) ficam na tabela MELHORENVIO_CONFIG, editadas na tela
 * admin/envio_config.php. Nada disso vai para o GitHub.
 *
 * O sistema usa só a conta real (melhorenvio.com.br), que gasta dinheiro de verdade. O ambiente de teste
 * (sandbox) saiu da tela em 2026-12-11 para não confundir; envios antigos feitos nele continuam funcionando.
 */

require_once __DIR__ . '/vendas_funcoes.php';   // buscarVenda, itensDaVenda, clientes

const ME_AMBIENTE_TESTE    = 'teste';
const ME_AMBIENTE_PRODUCAO = 'producao';

const ME_URLS = [
    ME_AMBIENTE_TESTE    => 'https://sandbox.melhorenvio.com.br',
    ME_AMBIENTE_PRODUCAO => 'https://melhorenvio.com.br',
];

// Serviços mais comuns (ids do Melhor Envio). A lista completa vem da API (listarServicosMelhorEnvio);
// esta só é usada quando a API não responde.
const ME_SERVICOS = [
    1  => 'PAC',
    2  => 'SEDEX',
    17 => 'Mini Envios',
];

// Explicação curta de cada serviço (aparece nas configurações)
const ME_SERVICOS_DICA = [
    1  => 'mais barato, entrega mais lenta',
    2  => 'mais rápido, custa mais',
    17 => 'pacotes pequenos, até 300 g',
];

// Transportadoras que pedem a agência de postagem escolhida à mão: ficam de fora da cotação
const ME_EMPRESAS_COM_AGENCIA = ['azul', 'latam', 'buslog'];

// Valor antigo da configuração (só Correios); hoje vazio = todas as transportadoras da conta
const ME_SERVICOS_JADLOG = [3, 4];

const ME_SERVICOS_ANTIGO = '1,2,17';

// Situações do envio, gravadas em ENVIO_MELHORENVIO.STATUS
const ENVIO_CARRINHO  = 'Carrinho';     // está no carrinho do Melhor Envio, ainda não foi pago
const ENVIO_PAGO      = 'Pago';         // pago, falta gerar a etiqueta
const ENVIO_GERADO    = 'Etiqueta pronta';
const ENVIO_POSTADO   = 'Postado';
const ENVIO_ENTREGUE  = 'Entregue';
const ENVIO_NAO_ENTREGUE = 'Não entregue';
const ENVIO_CANCELADO = 'Cancelado';
const ENVIO_EXPIRADO  = 'Expirado';

// Situação no Melhor Envio → situação no sistema
const ME_STATUS = [
    'pending'     => ENVIO_CARRINHO,
    'released'    => ENVIO_PAGO,
    'generated'   => ENVIO_GERADO,
    'posted'      => ENVIO_POSTADO,
    'delivered'   => ENVIO_ENTREGUE,
    'undelivered' => ENVIO_NAO_ENTREGUE,
    'canceled'    => ENVIO_CANCELADO,
    'expired'     => ENVIO_EXPIRADO,
];

// Envios que ainda "contam" para a venda (não dá para comprar outra etiqueta por cima)
const ENVIOS_ATIVOS = [ENVIO_CARRINHO, ENVIO_PAGO, ENVIO_GERADO, ENVIO_POSTADO, ENVIO_ENTREGUE, ENVIO_NAO_ENTREGUE];

// Tamanho máximo das observações do envio (tela da etiqueta)
const ME_OBS_MAX = 200;

// Pacotes que aparecem como atalho na primeira vez (dá para mudar em Melhor Envio)
const ME_PACOTES_INICIAIS = [
    ['nome' => 'Pequeno', 'peso' => 0.3, 'altura' => 4,  'largura' => 16, 'comprimento' => 24],
    ['nome' => 'Médio',   'peso' => 0.8, 'altura' => 10, 'largura' => 20, 'comprimento' => 30],
    ['nome' => 'Grande',  'peso' => 1.5, 'altura' => 15, 'largura' => 30, 'comprimento' => 40],
];

class MelhorEnvioErro extends RuntimeException
{
}

/* =====================================================================
 * Tabelas
 * ===================================================================== */

/** Cria as tabelas do Melhor Envio se ainda não existirem. Chame ANTES de abrir uma transação. */
function garantirTabelasMelhorEnvio(): void
{
    static $pronto = false;
    if ($pronto) {
        return;
    }

    $sqlite = conectar()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $id     = $sqlite ? 'ID INTEGER PRIMARY KEY AUTOINCREMENT' : 'ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $fim    = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    conectar()->exec(
        "CREATE TABLE IF NOT EXISTS MELHORENVIO_CONFIG (
            CHAVE VARCHAR(60) NOT NULL PRIMARY KEY,
            VALOR TEXT        NULL
        )$fim"
    );

    conectar()->exec(
        "CREATE TABLE IF NOT EXISTS ENVIO_MELHORENVIO (
            $id,
            CODIGO_VENDA      INT           NOT NULL,
            CODIGO_CLIENTE    INT           NULL,
            AMBIENTE          VARCHAR(10)   NOT NULL,
            ORDEM_ID          VARCHAR(60)   NULL,
            PROTOCOLO         VARCHAR(60)   NULL,
            SERVICO_ID        INT           NOT NULL,
            SERVICO_NOME      VARCHAR(60)   NOT NULL,
            PRECO             DECIMAL(12,2) NOT NULL DEFAULT 0,
            PRAZO_DIAS        INT           NULL,
            PESO              DECIMAL(8,3)  NOT NULL,
            ALTURA            INT           NOT NULL,
            LARGURA           INT           NOT NULL,
            COMPRIMENTO       INT           NOT NULL,
            VALOR_DECLARADO   DECIMAL(12,2) NOT NULL DEFAULT 0,
            STATUS            VARCHAR(20)   NOT NULL,
            RASTREIO          VARCHAR(60)   NULL,
            URL_ETIQUETA      VARCHAR(500)  NULL,
            ULTIMO_ERRO       TEXT          NULL,
            DATA_CRIACAO      DATETIME      NOT NULL,
            DATA_ATUALIZACAO  DATETIME      NULL,
            DATA_POSTAGEM     DATETIME      NULL,
            DATA_ENTREGA      DATETIME      NULL,
            DATA_CANCELAMENTO DATETIME      NULL,
            WHATSAPP_ENVIADO  DATETIME      NULL
        )$fim"
    );

    // Frete escolhido na Nova venda (serviço e pacote), usado depois para preencher a tela da etiqueta
    conectar()->exec(
        "CREATE TABLE IF NOT EXISTS FRETE_COTACAO_VENDA (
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
        )$fim"
    );

    // Endereço de entrega diferente do cadastro, escolhido na Nova venda ("Outro endereço")
    conectar()->exec(
        "CREATE TABLE IF NOT EXISTS ENTREGA_VENDA (
            CODIGO_VENDA INT          NOT NULL PRIMARY KEY,
            CEP          VARCHAR(9)   NOT NULL,
            ENDERECO     VARCHAR(120) NOT NULL,
            NUMERO       VARCHAR(20)  NOT NULL,
            COMPLEMENTO  VARCHAR(60)  NULL,
            BAIRRO       VARCHAR(60)  NOT NULL,
            CIDADE       VARCHAR(60)  NOT NULL,
            UF           CHAR(2)      NOT NULL,
            DATA         DATETIME     NOT NULL
        )$fim"
    );

    if ($sqlite) {
        conectar()->exec('CREATE INDEX IF NOT EXISTS IDX_ENVIO_ME_VENDA ON ENVIO_MELHORENVIO (CODIGO_VENDA)');
    } else {
        $existe = consultarValor(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ENVIO_MELHORENVIO' AND INDEX_NAME = 'IDX_ENVIO_ME_VENDA'"
        );
        if ((int) $existe === 0) {
            conectar()->exec('CREATE INDEX IDX_ENVIO_ME_VENDA ON ENVIO_MELHORENVIO (CODIGO_VENDA)');
        }
    }

    $pronto = true;
}

/* =====================================================================
 * Configurações
 * ===================================================================== */

/** Todas as configurações salvas, já com os valores padrão. */
function configMelhorEnvio(): array
{
    garantirTabelasMelhorEnvio();

    $padrao = [
        'ambiente' => ME_AMBIENTE_PRODUCAO, 'token_teste' => '', 'token_producao' => '', 'email_contato' => '',
        'nome' => NOME_LOJA, 'documento' => '', 'telefone' => '', 'email' => '',
        'cep' => '', 'endereco' => '', 'numero' => '', 'complemento' => '', 'bairro' => '', 'cidade' => '', 'uf' => '',
        'documento_fiscal' => 'declaracao', 'aviso_recebimento' => '0', 'mao_propria' => '0',
        'agencia_jadlog' => '',   // número da agência Jadlog onde a loja deixa os pacotes (o Melhor Envio pode pedir)
        'servicos' => '',   // vazio = todos os serviços da conta
        'pacotes' => json_encode(ME_PACOTES_INICIAIS, JSON_UNESCAPED_UNICODE),
    ];

    $salvo = [];
    foreach (consultar('SELECT CHAVE, VALOR FROM MELHORENVIO_CONFIG') as $l) {
        $salvo[$l['CHAVE']] = (string) $l['VALOR'];
    }
    $c = array_merge($padrao, $salvo);
    // Só a conta real: o ambiente de teste não aparece mais (o token de teste fica guardado só para envios antigos)
    $c['ambiente'] = ME_AMBIENTE_PRODUCAO;
    return $c;
}

function salvarConfigMelhorEnvio(array $valores): void
{
    garantirTabelasMelhorEnvio();
    emTransacao(function () use ($valores) {
        foreach ($valores as $chave => $valor) {
            executar('DELETE FROM MELHORENVIO_CONFIG WHERE CHAVE = :c', [':c' => $chave]);
            executar('INSERT INTO MELHORENVIO_CONFIG (CHAVE, VALOR) VALUES (:c, :v)', [':c' => $chave, ':v' => (string) $valor]);
        }
    });
}

/** Valida o formulário de configurações. Devolve [valores para salvar, erros]. */
function validarConfigMelhorEnvio(array $post, array $atual): array
{
    $erros = [];
    $t = fn(string $k, int $max = 120): string => mb_substr(trim((string) ($post[$k] ?? '')), 0, $max);

    $v = [
        'ambiente'         => ME_AMBIENTE_PRODUCAO,
        'email_contato'    => $t('email_contato'),
        'nome'             => $t('nome', 60),
        'documento'        => somenteDigitos($post['documento'] ?? ''),
        'telefone'         => somenteDigitos($post['telefone'] ?? ''),
        'email'            => $t('email_contato'),
        'cep'              => somenteDigitos($post['cep'] ?? ''),
        'endereco'         => $t('endereco'),
        'numero'           => $t('numero', 20),
        'complemento'      => $t('complemento', 60),
        'bairro'           => $t('bairro', 60),
        'cidade'           => $t('cidade', 60),
        'uf'               => strtoupper($t('uf', 2)),
        'documento_fiscal' => ($post['documento_fiscal'] ?? '') === 'nfe' ? 'nfe' : 'declaracao',
        'aviso_recebimento' => !empty($post['aviso_recebimento']) ? '1' : '0',
        'mao_propria'      => !empty($post['mao_propria']) ? '1' : '0',
        'agencia_jadlog'   => preg_replace('/\D/', '', (string) ($post['agencia_jadlog'] ?? '')),
    ];

    // Token: o campo vem vazio quando a pessoa não quer trocar (o token salvo não aparece na tela)
    foreach ([ME_AMBIENTE_PRODUCAO] as $amb) {
        $novo = trim((string) ($post['token_' . $amb] ?? ''));
        $novo = preg_replace('/^Bearer\s+/i', '', $novo);
        if (!empty($post['apagar_token_' . $amb])) {
            $v['token_' . $amb] = '';
        } elseif ($novo !== '') {
            if (preg_match('/\s/', $novo) || strlen($novo) < 20) {
                $erros['token_' . $amb] = 'O token parece incompleto. Copie de novo no painel do Melhor Envio.';
            }
            $v['token_' . $amb] = $novo;
        }
    }

    // Serviços: a tela manda os marcados e a lista de todos que apareceram; todos marcados = vazio (pega os novos também)
    $marcados = array_values(array_unique(array_filter(array_map('intval', (array) ($post['servicos'] ?? [])))));
    $todos    = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($post['servicos_lista'] ?? ''))))));
    if (!empty($todos)) {
        if (empty($marcados)) {
            $erros['servicos'] = 'Marque pelo menos um serviço.';
        }
        sort($marcados);
        sort($todos);
        $v['servicos'] = $marcados === $todos ? '' : implode(',', $marcados);
    }

    // Pacotes padrão: linhas com nome; as vazias são ignoradas
    $pacotes = [];
    foreach ((array) ($post['pacote_nome'] ?? []) as $i => $nome) {
        $nome = mb_substr(trim((string) $nome), 0, 30);
        if ($nome === '') {
            continue;
        }
        $p = [
            'nome'        => $nome,
            'peso'        => round(paraDecimal($post['pacote_peso'][$i] ?? ''), 3),
            'altura'      => (int) round(paraDecimal($post['pacote_altura'][$i] ?? '')),
            'largura'     => (int) round(paraDecimal($post['pacote_largura'][$i] ?? '')),
            'comprimento' => (int) round(paraDecimal($post['pacote_comprimento'][$i] ?? '')),
        ];
        if ($p['peso'] <= 0 || $p['altura'] <= 0 || $p['largura'] <= 0 || $p['comprimento'] <= 0) {
            $erros['pacotes'] = 'Preencha peso e as três medidas de cada pacote (ou apague o nome para tirar a linha).';
        }
        $pacotes[] = $p;
    }
    $v['pacotes'] = json_encode($pacotes, JSON_UNESCAPED_UNICODE);

    if ($v['email_contato'] !== '' && !filter_var($v['email_contato'], FILTER_VALIDATE_EMAIL)) {
        $erros['email_contato'] = 'E-mail inválido.';
    }
    if ($v['documento'] !== '' && !in_array(strlen($v['documento']), [11, 14], true)) {
        $erros['documento'] = 'Informe um CPF (11 números) ou CNPJ (14 números).';
    }
    if ($v['cep'] !== '' && strlen($v['cep']) !== 8) {
        $erros['cep'] = 'O CEP tem 8 números.';
    }
    if ($v['uf'] !== '' && !preg_match('/^[A-Z]{2}$/', $v['uf'])) {
        $erros['uf'] = 'Use a sigla do estado, ex.: SP.';
    }

    return [$v, $erros];
}

/** Pacotes padrão salvos (lista de [nome, peso, altura, largura, comprimento]). */
function pacotesPadrao(array $config): array
{
    $lista = json_decode((string) $config['pacotes'], true);
    return is_array($lista) ? $lista : [];
}

/** Ids dos serviços marcados na configuração (lista vazia = todos os da conta). */
function servicosConfigurados(array $config): array
{
    $valor = trim((string) $config['servicos']);
    if ($valor === '' || $valor === ME_SERVICOS_ANTIGO) {
        return [];
    }
    return array_values(array_filter(array_map('intval', explode(',', $valor))));
}

/** A transportadora pede agência escolhida à mão (Azul, LATAM, Buslog)? */
function empresaPedeAgencia(string $empresa): bool
{
    $nome = mb_strtolower($empresa);
    foreach (ME_EMPRESAS_COM_AGENCIA as $trecho) {
        if (str_contains($nome, $trecho)) {
            return true;
        }
    }
    return false;
}

/**
 * Serviços disponíveis na conta (Correios, Jadlog, Loggi, J&T...), agrupados por transportadora:
 * ['Correios' => [['id' => 1, 'nome' => 'PAC'], ...], ...]. Lança MelhorEnvioErro se a API não responder.
 */
function listarServicosMelhorEnvio(array $config): array
{
    $lista = chamarMelhorEnvio($config, 'GET', '/me/shipment/services');
    $grupos = [];
    foreach ($lista as $s) {
        if (!is_array($s) || empty($s['id'])) {
            continue;
        }
        $empresa = trim((string) ($s['company']['name'] ?? 'Outros'));
        if (empresaPedeAgencia($empresa)) {
            continue;
        }
        $grupos[$empresa][] = ['id' => (int) $s['id'], 'nome' => trim((string) ($s['name'] ?? 'Serviço ' . $s['id']))];
    }
    ksort($grupos);
    if (isset($grupos['Correios'])) {   // Correios primeiro, que é o mais usado
        $grupos = ['Correios' => $grupos['Correios']] + $grupos;
    }
    return $grupos;
}

function tokenAtual(array $config): string
{
    return (string) $config['token_' . $config['ambiente']];
}

/** O que ainda falta configurar para conseguir comprar etiquetas (lista de textos; vazia = tudo certo). */
function pendenciasConfigMelhorEnvio(array $config): array
{
    $falta = [];
    if (tokenAtual($config) === '') {
        $falta[] = 'o token do Melhor Envio';
    }
    if ($config['email_contato'] === '') {
        $falta[] = 'o e-mail de contato';
    }
    $rotulos = ['nome' => 'o nome do remetente', 'documento' => 'o CPF ou CNPJ do remetente', 'telefone' => 'o telefone do remetente',
                'cep' => 'o CEP de onde sai o pacote', 'endereco' => 'o endereço do remetente', 'numero' => 'o número do endereço',
                'bairro' => 'o bairro do remetente', 'cidade' => 'a cidade do remetente', 'uf' => 'o estado do remetente'];
    foreach ($rotulos as $campo => $rotulo) {
        if (trim((string) $config[$campo]) === '') {
            $falta[] = $rotulo;
        }
    }
    return $falta;
}

function rotuloAmbiente(string $ambiente): string
{
    return $ambiente === ME_AMBIENTE_PRODUCAO ? 'conta real' : 'ambiente de teste';
}

/** Número no formato brasileiro sem zeros sobrando: 0.800 → "0,8", 10 → "10", '' → ''. */
function numeroCurto($valor, int $casas = 3): string
{
    if ($valor === '' || $valor === null) {
        return '';
    }
    $t = number_format((float) $valor, $casas, ',', '');
    return str_contains($t, ',') ? rtrim(rtrim($t, '0'), ',') : $t;
}

/** Mostra só o fim do token salvo, ex.: "••••••a1b2". */
function tokenMascarado(string $token): string
{
    return $token === '' ? '' : '••••••' . substr($token, -6);
}

/* =====================================================================
 * Conversa com a API
 * ===================================================================== */

/** Endereço base da API. CLAUDRESS_MELHORENVIO_URL troca o servidor (só nos testes automatizados). */
function urlBaseMelhorEnvio(string $ambiente): string
{
    $teste = getenv('CLAUDRESS_MELHORENVIO_URL');
    if ($teste !== false && $teste !== '') {
        return rtrim($teste, '/');
    }
    return ME_URLS[$ambiente] ?? ME_URLS[ME_AMBIENTE_TESTE];
}

/**
 * Chama a API do Melhor Envio e devolve a resposta (JSON) como array.
 * Lança MelhorEnvioErro com uma mensagem em português se der erro.
 */
function chamarMelhorEnvio(array $config, string $metodo, string $caminho, ?array $corpo = null): array
{
    $token = tokenAtual($config);
    if ($token === '') {
        throw new MelhorEnvioErro('Falta colar o token do Melhor Envio em Melhor Envio (menu lateral).');
    }

    $url = urlBaseMelhorEnvio($config['ambiente']) . '/api/v2' . $caminho;
    $cabecalhos = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        // O Melhor Envio exige o nome do sistema e um e-mail de contato aqui
        'User-Agent: ' . NOME_LOJA . ' (' . ($config['email_contato'] !== '' ? $config['email_contato'] : 'sem-email') . ')',
    ];
    $json = $corpo === null ? null : json_encode($corpo, JSON_UNESCAPED_UNICODE);

    [$codigo, $texto] = requisicaoHttp($metodo, $url, $cabecalhos, $json);

    $dados = json_decode($texto, true);
    if ($codigo >= 200 && $codigo < 300) {
        return is_array($dados) ? $dados : [];
    }

    throw new MelhorEnvioErro(mensagemErroMelhorEnvio($codigo, is_array($dados) ? $dados : [], $texto));
}

/**
 * Faz a requisição HTTP. Usa o cURL se estiver ligado no PHP; se não, usa as funções de arquivo do PHP
 * (precisam do extension=openssl, que o XAMPP da loja já tem). Devolve [código HTTP, corpo].
 */
function requisicaoHttp(string $metodo, string $url, array $cabecalhos, ?string $corpo): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_HTTPHEADER     => $cabecalhos,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 45,
        ]);
        if ($corpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
        }
        $texto = curl_exec($ch);
        if ($texto === false) {
            $erro = curl_error($ch);
            curl_close($ch);
            throw new MelhorEnvioErro('Não foi possível falar com o Melhor Envio (sem internet?). Detalhe: ' . $erro);
        }
        $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$codigo, (string) $texto];
    }

    $contexto = stream_context_create(['http' => [
        'method'        => $metodo,
        'header'        => implode("\r\n", $cabecalhos),
        'content'       => $corpo ?? '',
        'timeout'       => 45,
        'ignore_errors' => true,   // lê o corpo mesmo quando a resposta é erro (4xx/5xx)
    ]]);
    $texto = @file_get_contents($url, false, $contexto);
    if ($texto === false) {
        throw new MelhorEnvioErro('Não foi possível falar com o Melhor Envio (sem internet, ou falta extension=openssl no php.ini).');
    }
    $codigo = 0;
    foreach ($http_response_header ?? [] as $linha) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linha, $m)) {
            $codigo = (int) $m[1];   // fica o último (depois de redirecionamentos)
        }
    }
    return [$codigo, (string) $texto];
}

/** Transforma o erro da API em uma frase para a tela. */
function mensagemErroMelhorEnvio(int $codigo, array $dados, string $texto): string
{
    if ($codigo === 401) {
        return 'O Melhor Envio recusou o token (vencido ou de outro ambiente). Gere um novo token e cole em Melhor Envio (menu lateral).';
    }
    if ($codigo === 403) {
        return 'O token não tem permissão para isso. Ao gerar o token no Melhor Envio, marque todas as permissões.';
    }

    $partes = [];
    if (!empty($dados['message']) && is_string($dados['message'])) {
        $partes[] = $dados['message'];
    }
    if (!empty($dados['error']) && is_string($dados['error'])) {
        $partes[] = $dados['error'];
    }
    if (!empty($dados['errors']) && is_array($dados['errors'])) {
        array_walk_recursive($dados['errors'], function ($msg) use (&$partes) {
            if (is_string($msg) && $msg !== '') {
                $partes[] = $msg;
            }
        });
    }
    $partes = array_values(array_unique($partes));

    if (empty($partes)) {
        return 'O Melhor Envio respondeu com erro ' . $codigo . '.' . ($texto !== '' ? ' ' . mb_substr(strip_tags($texto), 0, 200) : '');
    }
    $msg = 'Melhor Envio: ' . implode(' ', $partes);
    if (isset($dados['errors']['agency']) || stripos($msg, 'agenc') !== false || stripos($msg, 'agênc') !== false) {
        $msg .= ' Para Jadlog, coloque o número da agência em Melhor Envio.';
    }
    return $msg;
}

/** Saldo da carteira do Melhor Envio (null se não conseguir ler). */
function saldoMelhorEnvio(array $config): ?float
{
    $r = chamarMelhorEnvio($config, 'GET', '/me/balance');
    return isset($r['balance']) ? (float) $r['balance'] : null;
}

/** Dados da conta (nome e e-mail), usado no "Testar conexão". */
function contaMelhorEnvio(array $config): array
{
    return chamarMelhorEnvio($config, 'GET', '/me');
}

/* =====================================================================
 * Dados da venda e do pacote
 * ===================================================================== */

/** Endereço e contatos da cliente da venda, no formato do Melhor Envio. */
function destinatarioDaVenda(array $venda): ?array
{
    $clienteId = (int) ($venda['CODIGO_CLIENTE'] ?? 0);
    if ($clienteId <= 0) {
        return null;
    }
    $c = buscarCliente($clienteId);
    if ($c === null) {
        return null;
    }
    $contatos = contatosDoCliente($clienteId);
    $celular  = $contatos[CONTATO_WHATSAPP] ?? ($contatos[CONTATO_CELULAR] ?? '');

    $d = [
        'id'          => $clienteId,
        'nome'        => trim((string) $c['NOME']),
        'documento'   => somenteDigitos($c['CPF'] ?? ''),
        'telefone'    => somenteDigitos($celular),
        'whatsapp'    => somenteDigitos($contatos[CONTATO_WHATSAPP] ?? ($contatos[CONTATO_CELULAR] ?? '')),
        'email'       => trim((string) ($contatos[CONTATO_EMAIL] ?? '')),
        'cep'         => somenteDigitos($c['CEP'] ?? ''),
        'endereco'    => trim((string) ($c['ENDERECO'] ?? '')),
        'numero'      => trim((string) ($c['NUMERO'] ?? '')),
        'complemento' => trim((string) ($c['COMPLEMENTO'] ?? '')),
        'bairro'      => trim((string) ($c['BAIRRO'] ?? '')),
        'cidade'      => trim((string) ($c['CIDADE'] ?? '')),
        'uf'          => strtoupper(trim((string) ($c['UF'] ?? ''))),
        'obs'         => trim((string) ($c['OBS'] ?? '')),   // observações do cadastro (sugestão para a etiqueta)
        'outro_endereco' => false,
    ];

    // A venda foi para outro endereço (escolhido na Nova venda): a etiqueta usa esse
    $vendaId = (int) ($venda['CODIGO_VENDA'] ?? 0);
    $entrega = $vendaId > 0 ? entregaDaVenda($vendaId) : null;
    if ($entrega !== null) {
        $d = array_merge($d, [
            'cep' => somenteDigitos($entrega['CEP']), 'endereco' => trim((string) $entrega['ENDERECO']),
            'numero' => trim((string) $entrega['NUMERO']), 'complemento' => trim((string) $entrega['COMPLEMENTO']),
            'bairro' => trim((string) $entrega['BAIRRO']), 'cidade' => trim((string) $entrega['CIDADE']),
            'uf' => strtoupper(trim((string) $entrega['UF'])), 'outro_endereco' => true,
        ]);
    }
    return $d;
}

/** O que falta no cadastro da cliente para gerar a etiqueta (lista de textos). */
function pendenciasDestinatario(?array $d): array
{
    if ($d === null) {
        return ['a venda não tem cliente cadastrada'];
    }
    $falta = [];
    if (strlen($d['cep']) !== 8) {
        $falta[] = 'CEP';
    }
    foreach (['endereco' => 'endereço', 'numero' => 'número', 'bairro' => 'bairro', 'cidade' => 'cidade'] as $campo => $rotulo) {
        if ($d[$campo] === '') {
            $falta[] = $rotulo;
        }
    }
    if (!preg_match('/^[A-Z]{2}$/', $d['uf'])) {
        $falta[] = 'estado (UF)';
    }
    if (strlen($d['documento']) !== 11 && strlen($d['documento']) !== 14) {
        $falta[] = 'CPF';
    }
    return $falta;
}

/** Lê e confere peso, medidas e valor declarado digitados na tela. Devolve [pacote, erros]. */
function lerPacote(array $post, float $valorPadrao): array
{
    $p = [
        'peso'            => round(paraDecimal($post['peso'] ?? ''), 3),
        'altura'          => (int) round(paraDecimal($post['altura'] ?? '')),
        'largura'         => (int) round(paraDecimal($post['largura'] ?? '')),
        'comprimento'     => (int) round(paraDecimal($post['comprimento'] ?? '')),
        'valor_declarado' => isset($post['valor_declarado']) && trim((string) $post['valor_declarado']) !== ''
                                ? round(paraDecimal($post['valor_declarado']), 2) : round($valorPadrao, 2),
        'nfe'             => somenteDigitos($post['nfe'] ?? ''),
        // Observações do envio (vêm do cadastro da cliente e podem ser editadas na tela da etiqueta)
        'observacao'      => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($post['observacao'] ?? ''))), 0, ME_OBS_MAX),
        'obs_complemento' => !empty($post['obs_complemento']),
    ];

    $erros = [];
    if ($p['peso'] <= 0) {
        $erros['peso'] = 'Informe o peso em kg (ex.: 0,5).';
    } elseif ($p['peso'] > 30) {
        $erros['peso'] = 'O limite é 30 kg por pacote.';
    }
    foreach (['altura' => 'a altura', 'largura' => 'a largura', 'comprimento' => 'o comprimento'] as $campo => $rotulo) {
        if ($p[$campo] <= 0) {
            $erros[$campo] = 'Informe ' . $rotulo . ' em cm.';
        } elseif ($p[$campo] > 100) {
            $erros[$campo] = 'O limite é 100 cm em cada lado.';
        }
    }
    if ($p['valor_declarado'] < 0) {
        $erros['valor_declarado'] = 'O valor declarado não pode ser negativo.';
    }
    return [$p, $erros];
}

/* =====================================================================
 * Cotação
 * ===================================================================== */

/**
 * Pergunta ao Melhor Envio os preços para o pacote. Devolve a lista de opções:
 * [id, nome, empresa, preco, prazo, erro] (erro preenchido quando o serviço não atende aquele CEP/tamanho).
 */
function cotarEnvio(array $config, array $destinatario, array $pacote): array
{
    $corpo = [
        'from'     => ['postal_code' => somenteDigitos($config['cep'])],
        'to'       => ['postal_code' => $destinatario['cep']],
        'products' => [[
            'id'              => 'pacote',
            'width'           => $pacote['largura'],
            'height'          => $pacote['altura'],
            'length'          => $pacote['comprimento'],
            'weight'          => $pacote['peso'],
            'insurance_value' => $pacote['valor_declarado'],
            'quantity'        => 1,
        ]],
        'options'  => [
            'receipt'  => $config['aviso_recebimento'] === '1',
            'own_hand' => $config['mao_propria'] === '1',
        ],
    ];
    $servicos = servicosConfigurados($config);
    if (!empty($servicos)) {
        $corpo['services'] = implode(',', $servicos);   // sem filtro: o Melhor Envio devolve todos os da conta
    }

    $resposta = chamarMelhorEnvio($config, 'POST', '/me/shipment/calculate', $corpo);
    if (isset($resposta['id'])) {
        $resposta = [$resposta];   // quando pede um serviço só, a API pode devolver um objeto em vez de lista
    }

    $opcoes = [];
    foreach ($resposta as $s) {
        if (!is_array($s) || !isset($s['id'])) {
            continue;
        }
        $empresa = (string) ($s['company']['name'] ?? 'Correios');
        if (empresaPedeAgencia($empresa)) {
            continue;
        }
        $preco = $s['custom_price'] ?? ($s['price'] ?? null);
        $prazo = $s['custom_delivery_time'] ?? ($s['delivery_time'] ?? null);
        $opcoes[] = [
            'id'      => (int) $s['id'],
            'nome'    => (string) ($s['name'] ?? (ME_SERVICOS[(int) $s['id']] ?? 'Serviço ' . $s['id'])),
            'empresa' => $empresa,
            'rotulo'  => trim($empresa . ' ' . (string) ($s['name'] ?? '')),   // ex.: "Correios PAC", "Jadlog .Package"
            'preco'   => $preco !== null ? (float) $preco : null,
            'prazo'   => $prazo !== null ? (int) $prazo : null,
            'erro'    => !empty($s['error']) ? (string) $s['error'] : ($preco === null ? 'Indisponível para este envio.' : ''),
        ];
    }

    // As disponíveis primeiro, da mais barata para a mais cara
    usort($opcoes, function ($a, $b) {
        if (($a['erro'] === '') !== ($b['erro'] === '')) {
            return $a['erro'] === '' ? -1 : 1;
        }
        return ($a['preco'] ?? INF) <=> ($b['preco'] ?? INF);
    });

    return $opcoes;
}

/* =====================================================================
 * Compra da etiqueta
 * ===================================================================== */

/** Monta o pedido do carrinho (remetente, destinatário, produtos, volume e opções). */
function montarPedidoCarrinho(array $config, array $venda, array $destinatario, array $pacote, int $servicoId): array
{
    $docRemetente = somenteDigitos($config['documento']);
    $remetente = [
        'name'        => $config['nome'],
        'phone'       => somenteDigitos($config['telefone']),
        'email'       => $config['email'] !== '' ? $config['email'] : $config['email_contato'],
        'address'     => $config['endereco'],
        'complement'  => $config['complemento'],
        'number'      => $config['numero'],
        'district'    => $config['bairro'],
        'city'        => $config['cidade'],
        'state_abbr'  => $config['uf'],
        'country_id'  => 'BR',
        'postal_code' => somenteDigitos($config['cep']),
    ];
    if (strlen($docRemetente) === 14) {
        $remetente['company_document'] = $docRemetente;   // loja com CNPJ
        $remetente['state_register']   = 'ISENTO';
    } else {
        $remetente['document'] = $docRemetente;           // CPF
    }

    $destino = [
        'name'        => $destinatario['nome'],
        'phone'       => $destinatario['telefone'],
        'email'       => $destinatario['email'],
        'address'     => $destinatario['endereco'],
        'complement'  => $destinatario['complemento'],
        'number'      => $destinatario['numero'],
        'district'    => $destinatario['bairro'],
        'city'        => $destinatario['cidade'],
        'state_abbr'  => $destinatario['uf'],
        'country_id'  => 'BR',
        'postal_code' => $destinatario['cep'],
    ];
    // Observação no complemento: sai no endereço da etiqueta, à vista do entregador
    if (($pacote['observacao'] ?? '') !== '' && !empty($pacote['obs_complemento'])) {
        $destino['complement'] = trim($destinatario['complemento'] . ($destinatario['complemento'] !== '' ? ' - ' : '') . $pacote['observacao']);
    }
    if ($destinatario['email'] === '') {
        unset($destino['email']);   // e-mail da cliente é opcional
    }
    if (strlen($destinatario['documento']) === 14) {
        $destino['company_document'] = $destinatario['documento'];
    } else {
        $destino['document'] = $destinatario['documento'];
    }

    // Produtos da venda (vão na declaração de conteúdo)
    $produtos = [];
    foreach (itensDaVenda((int) $venda['CODIGO_VENDA']) as $i) {
        $qtd = (float) $i['QUANT'];
        if ($qtd <= 0) {
            continue;
        }
        $produtos[] = [
            'name'          => mb_substr(trim((string) $i['DESCRICAO']) . (trim((string) ($i['TAMANHO'] ?? '')) !== '' ? ' ' . trim((string) $i['TAMANHO']) : ''), 0, 60),
            'quantity'      => (string) (int) max(1, round($qtd)),
            'unitary_value' => number_format((float) $i['PRECO_UNIT'], 2, '.', ''),
        ];
    }
    if (empty($produtos)) {
        $produtos[] = ['name' => 'Roupas', 'quantity' => '1', 'unitary_value' => number_format($pacote['valor_declarado'], 2, '.', '')];
    }

    $comNota = $config['documento_fiscal'] === 'nfe';
    $opcoes = [
        'insurance_value' => $pacote['valor_declarado'],
        'receipt'         => $config['aviso_recebimento'] === '1',
        'own_hand'        => $config['mao_propria'] === '1',
        'reverse'         => false,
        'non_commercial'  => !$comNota,   // sem nota = vai com declaração de conteúdo
        'platform'        => NOME_LOJA,
        'tags'            => [['tag' => 'Venda #' . (int) $venda['CODIGO_VENDA'], 'url' => null]],
    ];
    if (($pacote['observacao'] ?? '') !== '') {
        $opcoes['reminder'] = $pacote['observacao'];   // "anotação" do Melhor Envio: sai impressa junto com a etiqueta
    }
    if ($comNota) {
        $opcoes['invoice'] = ['key' => $pacote['nfe']];
    }

    $pedido = [
        'service'  => $servicoId,
        'from'     => $remetente,
        'to'       => $destino,
        'products' => $produtos,
        'volumes'  => [[
            'height' => $pacote['altura'],
            'width'  => $pacote['largura'],
            'length' => $pacote['comprimento'],
            'weight' => $pacote['peso'],
        ]],
        'options'  => $opcoes,
    ];
    // Jadlog (.Package e .Com): manda a agência onde a loja deixa o pacote, se estiver configurada
    if (in_array($servicoId, ME_SERVICOS_JADLOG, true) && $config['agencia_jadlog'] !== '') {
        $pedido['agency'] = (int) $config['agencia_jadlog'];
    }
    return $pedido;
}

/**
 * Compra a etiqueta da venda: coloca no carrinho, paga com o saldo, gera e pega o link da etiqueta.
 * Devolve o id do envio (ENVIO_MELHORENVIO.ID). Se der erro no meio, o envio fica gravado com o erro
 * e pode ser retomado com continuarEnvio().
 */
function comprarEtiqueta(array $config, array $venda, array $destinatario, array $pacote, int $servicoId, string $servicoNome, ?int $prazo): int
{
    garantirTabelasMelhorEnvio();

    $vendaId = (int) $venda['CODIGO_VENDA'];
    $ativo = envioAtivoDaVenda($vendaId);
    if ($ativo !== null) {
        throw new MelhorEnvioErro('Esta venda já tem um envio (' . $ativo['STATUS'] . '). Cancele o envio antes de comprar outra etiqueta.');
    }

    $pedido = montarPedidoCarrinho($config, $venda, $destinatario, $pacote, $servicoId);

    // Grava o envio ANTES de chamar o Melhor Envio: assim um segundo clique em "Comprar" já encontra
    // este envio e não compra outra etiqueta para a mesma venda.
    $agora = date('Y-m-d H:i:s');
    executar(
        'INSERT INTO ENVIO_MELHORENVIO
            (CODIGO_VENDA, CODIGO_CLIENTE, AMBIENTE, SERVICO_ID, SERVICO_NOME, PRAZO_DIAS,
             PESO, ALTURA, LARGURA, COMPRIMENTO, VALOR_DECLARADO, STATUS, DATA_CRIACAO, DATA_ATUALIZACAO)
         VALUES (:venda, :cliente, :amb, :serv, :nome, :prazo,
                 :peso, :alt, :larg, :comp, :valor, :status, :agora, :agora2)',
        [
            ':venda' => $vendaId, ':cliente' => $destinatario['id'], ':amb' => $config['ambiente'],
            ':serv' => $servicoId, ':nome' => mb_substr($servicoNome, 0, 60), ':prazo' => $prazo,
            ':peso' => (string) $pacote['peso'], ':alt' => $pacote['altura'], ':larg' => $pacote['largura'],
            ':comp' => $pacote['comprimento'], ':valor' => number_format($pacote['valor_declarado'], 2, '.', ''),
            ':status' => ENVIO_CARRINHO, ':agora' => $agora, ':agora2' => $agora,
        ]
    );
    $envioId = ultimoId();

    // 1) Carrinho: se falhar aqui, nada foi cobrado; o registro é apagado para poder tentar de novo
    try {
        $carrinho = chamarMelhorEnvio($config, 'POST', '/me/cart', $pedido);
        if (empty($carrinho['id'])) {
            throw new MelhorEnvioErro('O Melhor Envio não devolveu o número do envio. Nada foi cobrado; tente de novo.');
        }
    } catch (Throwable $e) {
        executar('DELETE FROM ENVIO_MELHORENVIO WHERE ID = :id', [':id' => $envioId]);
        throw $e;
    }
    atualizarEnvio($envioId, [
        'ORDEM_ID'  => (string) $carrinho['id'],
        'PROTOCOLO' => (string) ($carrinho['protocol'] ?? ''),
        'PRECO'     => number_format((float) ($carrinho['price'] ?? 0), 2, '.', ''),
    ]);

    // 2) a 5) Pagar, gerar, imprimir e pegar o rastreio
    continuarEnvio($config, $envioId);
    return $envioId;
}

/**
 * Retoma um envio do ponto em que parou: paga (se ainda está no carrinho), gera a etiqueta,
 * pega o link e o rastreio. Erros ficam gravados em ULTIMO_ERRO e são relançados.
 */
function continuarEnvio(array $config, int $envioId): array
{
    $envio = buscarEnvio($envioId);
    if ($envio === null) {
        throw new MelhorEnvioErro('Envio não encontrado.');
    }
    if (empty($envio['ORDEM_ID'])) {
        throw new MelhorEnvioErro('Este envio não chegou ao Melhor Envio (a compra foi interrompida). Cancele e faça de novo.');
    }
    $config = configDoEnvio($config, $envio);
    $ordem  = ['orders' => [$envio['ORDEM_ID']]];

    try {
        if ($envio['STATUS'] === ENVIO_CARRINHO) {
            chamarMelhorEnvio($config, 'POST', '/me/shipment/checkout', $ordem);
            atualizarEnvio($envioId, ['STATUS' => ENVIO_PAGO, 'ULTIMO_ERRO' => null]);
            $envio['STATUS'] = ENVIO_PAGO;
        }

        if ($envio['STATUS'] === ENVIO_PAGO) {
            $r = chamarMelhorEnvio($config, 'POST', '/me/shipment/generate', $ordem);
            $res = $r[$envio['ORDEM_ID']] ?? null;
            if (is_array($res) && isset($res['status']) && $res['status'] === false) {
                throw new MelhorEnvioErro('Melhor Envio: ' . ($res['message'] ?? 'não foi possível gerar a etiqueta.'));
            }
            atualizarEnvio($envioId, ['STATUS' => ENVIO_GERADO, 'ULTIMO_ERRO' => null]);
            $envio['STATUS'] = ENVIO_GERADO;
        }

        if (in_array($envio['STATUS'], [ENVIO_GERADO, ENVIO_POSTADO], true) && empty($envio['URL_ETIQUETA'])) {
            $r = chamarMelhorEnvio($config, 'POST', '/me/shipment/print', $ordem + ['mode' => 'public']);
            if (!empty($r['url'])) {
                atualizarEnvio($envioId, ['URL_ETIQUETA' => (string) $r['url'], 'ULTIMO_ERRO' => null]);
            }
        }
    } catch (MelhorEnvioErro $e) {
        atualizarEnvio($envioId, ['ULTIMO_ERRO' => $e->getMessage()]);
        throw $e;
    }

    // O rastreio é um extra: se falhar, a etiqueta continua valendo
    try {
        atualizarRastreio($config, [$envioId]);
    } catch (MelhorEnvioErro $e) {
        // tenta de novo depois, pelo botão "Atualizar rastreio"
    }

    return buscarEnvio($envioId);
}

/** O envio usa o ambiente em que foi comprado, mesmo que a configuração tenha mudado depois. */
function configDoEnvio(array $config, array $envio): array
{
    $config['ambiente'] = $envio['AMBIENTE'];
    return $config;
}

/**
 * Pergunta ao Melhor Envio a situação dos envios (código de rastreio, postado, entregue).
 * Recebe ids de ENVIO_MELHORENVIO. Devolve quantos mudaram.
 */
function atualizarRastreio(array $config, array $envioIds): int
{
    $porAmbiente = [];
    foreach ($envioIds as $id) {
        $e = buscarEnvio((int) $id);
        if ($e !== null && $e['ORDEM_ID'] && $e['STATUS'] !== ENVIO_CARRINHO) {
            $porAmbiente[$e['AMBIENTE']][$e['ORDEM_ID']] = $e;
        }
    }

    $mudaram = 0;
    foreach ($porAmbiente as $ambiente => $envios) {
        foreach (array_chunk($envios, 50, true) as $lote) {
            $r = chamarMelhorEnvio(array_merge($config, ['ambiente' => $ambiente]), 'POST', '/me/shipment/tracking',
                                   ['orders' => array_keys($lote)]);
            foreach ($lote as $ordemId => $e) {
                $info = $r[$ordemId] ?? null;
                if (!is_array($info)) {
                    continue;
                }
                $novo = [];
                $codigo = trim((string) ($info['tracking'] ?? '')) ?: trim((string) ($info['melhorenvio_tracking'] ?? ''));
                if ($codigo !== '' && $codigo !== (string) $e['RASTREIO']) {
                    $novo['RASTREIO'] = $codigo;
                }
                $status = ME_STATUS[$info['status'] ?? ''] ?? null;
                if ($status !== null && $status !== $e['STATUS']) {
                    $novo['STATUS'] = $status;
                }
                if (!empty($info['posted_at']) && empty($e['DATA_POSTAGEM'])) {
                    $novo['DATA_POSTAGEM'] = date('Y-m-d H:i:s', strtotime((string) $info['posted_at']));
                }
                if (!empty($info['delivered_at']) && empty($e['DATA_ENTREGA'])) {
                    $novo['DATA_ENTREGA'] = date('Y-m-d H:i:s', strtotime((string) $info['delivered_at']));
                }
                if (!empty($info['canceled_at']) && empty($e['DATA_CANCELAMENTO'])) {
                    $novo['DATA_CANCELAMENTO'] = date('Y-m-d H:i:s', strtotime((string) $info['canceled_at']));
                }
                if (!empty($novo)) {
                    atualizarEnvio((int) $e['ID'], $novo);
                    $mudaram++;
                }
            }
        }
    }
    return $mudaram;
}

/** Atualiza o rastreio de todos os envios que ainda não foram entregues nem cancelados. */
function atualizarRastreioEmAberto(array $config): int
{
    garantirTabelasMelhorEnvio();
    $ids = array_map('intval', array_column(consultar(
        'SELECT ID FROM ENVIO_MELHORENVIO WHERE STATUS IN (:a, :b, :c, :d) ORDER BY ID DESC',
        [':a' => ENVIO_PAGO, ':b' => ENVIO_GERADO, ':c' => ENVIO_POSTADO, ':d' => ENVIO_NAO_ENTREGUE]
    ), 'ID'));
    return empty($ids) ? 0 : atualizarRastreio($config, $ids);
}

/** Cancela o envio. Se já foi pago, o Melhor Envio devolve o valor ao saldo (em até 12 h, segundo eles). */
function cancelarEnvio(array $config, int $envioId, string $motivo = ''): void
{
    $envio = buscarEnvio($envioId);
    if ($envio === null) {
        throw new MelhorEnvioErro('Envio não encontrado.');
    }
    if (!envioPodeCancelar($envio)) {
        throw new MelhorEnvioErro('Este envio não pode mais ser cancelado (' . $envio['STATUS'] . ').');
    }
    $config = configDoEnvio($config, $envio);

    if (empty($envio['ORDEM_ID'])) {
        // Nunca chegou ao Melhor Envio: só marca como cancelado
    } elseif ($envio['STATUS'] === ENVIO_CARRINHO) {
        // Ainda não pago: só tira do carrinho
        try {
            chamarMelhorEnvio($config, 'DELETE', '/me/cart/' . rawurlencode((string) $envio['ORDEM_ID']));
        } catch (MelhorEnvioErro $e) {
            // se já não estiver no carrinho, segue e marca como cancelado
        }
    } else {
        chamarMelhorEnvio($config, 'POST', '/me/shipment/cancel', ['order' => [
            'id'          => $envio['ORDEM_ID'],
            'reason_id'   => '2',
            'description' => mb_substr(trim($motivo) !== '' ? trim($motivo) : 'Cancelado pela loja', 0, 255),
        ]]);
    }

    atualizarEnvio($envioId, ['STATUS' => ENVIO_CANCELADO, 'DATA_CANCELAMENTO' => date('Y-m-d H:i:s'), 'ULTIMO_ERRO' => null]);
}

function envioPodeCancelar(array $envio): bool
{
    return in_array($envio['STATUS'], [ENVIO_CARRINHO, ENVIO_PAGO, ENVIO_GERADO], true);
}

/* =====================================================================
 * Consultas
 * ===================================================================== */

function buscarEnvio(int $id): ?array
{
    garantirTabelasMelhorEnvio();
    return consultarUma(
        'SELECT e.*, c.NOME AS CLIENTE_NOME
           FROM ENVIO_MELHORENVIO e
           LEFT JOIN CLIENTE c ON c.CODIGO = e.CODIGO_CLIENTE
          WHERE e.ID = :id',
        [':id' => $id]
    );
}

/** Envios da venda, do mais novo para o mais antigo. */
function enviosDaVenda(int $vendaId): array
{
    garantirTabelasMelhorEnvio();
    return consultar('SELECT * FROM ENVIO_MELHORENVIO WHERE CODIGO_VENDA = :v ORDER BY ID DESC', [':v' => $vendaId]);
}

/** O envio que ainda vale para a venda (não cancelado nem expirado), ou null. */
function envioAtivoDaVenda(int $vendaId): ?array
{
    foreach (enviosDaVenda($vendaId) as $e) {
        if (in_array($e['STATUS'], ENVIOS_ATIVOS, true)) {
            return $e;
        }
    }
    return null;
}

function atualizarEnvio(int $id, array $campos): void
{
    $campos['DATA_ATUALIZACAO'] = date('Y-m-d H:i:s');
    $sets = [];
    $params = [':id' => $id];
    foreach ($campos as $coluna => $valor) {
        if (!preg_match('/^[A-Z_]+$/', $coluna)) {
            throw new InvalidArgumentException('Coluna inválida: ' . $coluna);
        }
        $sets[] = "$coluna = :$coluna";
        $params[":$coluna"] = $valor;
    }
    executar('UPDATE ENVIO_MELHORENVIO SET ' . implode(', ', $sets) . ' WHERE ID = :id', $params);
}

function filtrosEnvios(array $get): array
{
    $situacoes = ['', 'abertos', ENVIO_CARRINHO, ENVIO_PAGO, ENVIO_GERADO, ENVIO_POSTADO, ENVIO_ENTREGUE, ENVIO_NAO_ENTREGUE, ENVIO_CANCELADO, ENVIO_EXPIRADO];
    $situacao = (string) ($get['situacao'] ?? '');
    return [
        'busca'    => mb_substr(trim((string) ($get['busca'] ?? '')), 0, 60),
        'situacao' => in_array($situacao, $situacoes, true) ? $situacao : '',
    ];
}

function condicoesEnvios(array $f): array
{
    $cond = [];
    $params = [];
    if ($f['busca'] !== '') {
        $cond[] = '(c.NOME LIKE :busca OR e.RASTREIO LIKE :busca OR CAST(e.CODIGO_VENDA AS CHAR) = :num)';
        $params[':busca'] = '%' . $f['busca'] . '%';
        $params[':num']   = ltrim($f['busca'], '#');
    }
    if ($f['situacao'] === 'abertos') {
        $cond[] = 'e.STATUS IN (:s1, :s2, :s3, :s4)';
        $params += [':s1' => ENVIO_CARRINHO, ':s2' => ENVIO_PAGO, ':s3' => ENVIO_GERADO, ':s4' => ENVIO_POSTADO];
    } elseif ($f['situacao'] !== '') {
        $cond[] = 'e.STATUS = :situacao';
        $params[':situacao'] = $f['situacao'];
    }
    return [$cond ? 'WHERE ' . implode(' AND ', $cond) : '', $params];
}

function contarEnvios(array $f): int
{
    garantirTabelasMelhorEnvio();
    [$where, $params] = condicoesEnvios($f);
    return (int) consultarValor(
        "SELECT COUNT(*) FROM ENVIO_MELHORENVIO e LEFT JOIN CLIENTE c ON c.CODIGO = e.CODIGO_CLIENTE $where",
        $params
    );
}

function listarEnvios(array $f, int $limite, int $offset): array
{
    garantirTabelasMelhorEnvio();
    [$where, $params] = condicoesEnvios($f);
    $limite = max(1, $limite);
    $offset = max(0, $offset);
    return consultar(
        "SELECT e.*, c.NOME AS CLIENTE_NOME
           FROM ENVIO_MELHORENVIO e
           LEFT JOIN CLIENTE c ON c.CODIGO = e.CODIGO_CLIENTE
           $where
          ORDER BY e.ID DESC
          LIMIT $limite OFFSET $offset",
        $params
    );
}

/** Quantos envios há em cada situação (para os indicadores do topo da tela Envios). */
function resumoEnvios(): array
{
    garantirTabelasMelhorEnvio();
    $r = [];
    foreach (consultar('SELECT STATUS, COUNT(*) AS QTD FROM ENVIO_MELHORENVIO GROUP BY STATUS') as $l) {
        $r[$l['STATUS']] = (int) $l['QTD'];
    }
    return $r;
}

/* =====================================================================
 * Rastreio e WhatsApp
 * ===================================================================== */

/** Nome do serviço para mostrar: envios antigos guardaram só "PAC"/"SEDEX", então ganha o "Correios" na frente. */
function nomeServicoEnvio(string $nome): string
{
    $nome = trim($nome);
    return in_array($nome, ME_SERVICOS, true) ? 'Correios ' . $nome : $nome;
}

/** Página pública de rastreio (funciona com o código dos Correios e com o do Melhor Envio). */
function urlRastreio(string $codigo): string
{
    return $codigo === '' ? '' : 'https://www.melhorrastreio.com.br/rastreio/' . rawurlencode($codigo);
}

/** Celular/WhatsApp da cliente do envio (só números, vazio se não tiver). */
function whatsappDoCliente(?int $clienteId): string
{
    if (!$clienteId) {
        return '';
    }
    $contatos = contatosDoCliente($clienteId);
    return somenteDigitos($contatos[CONTATO_WHATSAPP] ?? ($contatos[CONTATO_CELULAR] ?? ''));
}

/** Link do WhatsApp com o código de rastreio (vazio se a cliente não tem celular ou o envio não tem rastreio). */
function linkWhatsappRastreio(array $envio, string $telefone, string $nome): string
{
    $numero = somenteDigitos($telefone);
    $codigo = trim((string) $envio['RASTREIO']);
    if (strlen($numero) < 10 || $codigo === '') {
        return '';
    }
    if (strlen($numero) <= 11) {
        $numero = '55' . $numero;
    }
    $primeiro = trim(explode(' ', trim($nome))[0] ?? '');
    $texto = 'Olá' . ($primeiro !== '' ? ', ' . mb_convert_case(mb_strtolower($primeiro), MB_CASE_TITLE) : '') . '! '
           . 'Aqui é da ' . NOME_LOJA . '. Seu pedido já foi enviado (' . nomeServicoEnvio((string) $envio['SERVICO_NOME']) . ').' . "\n"
           . 'Código de rastreio: ' . $codigo . "\n"
           . 'Acompanhe aqui: ' . urlRastreio($codigo) . "\n"
           . 'Qualquer dúvida estamos à disposição!';
    if (function_exists('moldurarMensagem')) {
        $texto = moldurarMensagem($texto);   // "Paz" no começo e "Deus abençoe" no fim, como as outras mensagens
    }
    return 'https://api.whatsapp.com/send?phone=' . $numero . '&text=' . rawurlencode($texto);
}

/** Classe do selo (badge) de cada situação. */
function badgeEnvio(string $status): string
{
    $mapa = [
        ENVIO_CARRINHO => 'badge-aviso', ENVIO_PAGO => 'badge-aviso', ENVIO_GERADO => 'badge-info',
        ENVIO_POSTADO => 'badge-info', ENVIO_ENTREGUE => 'badge-sucesso', ENVIO_NAO_ENTREGUE => 'badge-erro',
        ENVIO_CANCELADO => 'badge-erro', ENVIO_EXPIRADO => 'badge-erro',
    ];
    return '<span class="badge ' . ($mapa[$status] ?? 'badge-info') . '">' . e($status) . '</span>';
}

/* =====================================================================
 * Frete na Nova venda
 * ===================================================================== */

/** O mínimo para cotar (token, e-mail e CEP de origem). Devolve o que falta (vazio = pode cotar). */
function pendenciasCotacao(array $config): array
{
    $falta = [];
    if (tokenAtual($config) === '') {
        $falta[] = 'o token do Melhor Envio';
    }
    if ($config['email_contato'] === '') {
        $falta[] = 'o e-mail da loja';
    }
    if (strlen(somenteDigitos($config['cep'])) !== 8) {
        $falta[] = 'o CEP da loja';
    }
    return $falta;
}

/** Cotação para a Nova venda, a partir da cliente. Devolve o array que vira JSON. */
function cotarFreteCliente(array $config, int $clienteId, array $pacote, string $cepOutro = ''): array
{
    $falta = pendenciasCotacao($config);
    if (!empty($falta)) {
        return ['ok' => false, 'configurar' => true, 'erro' => 'Para calcular o frete, falta configurar ' . implode(', ', $falta) . ' em Melhor Envio (menu lateral).'];
    }
    $d = destinatarioDaVenda(['CODIGO_CLIENTE' => $clienteId]);
    if ($d === null) {
        return ['ok' => false, 'erro' => 'Escolha a cliente para calcular o frete.'];
    }
    $cepOutro = somenteDigitos($cepOutro);
    if ($cepOutro !== '') {
        // "Outro endereço": calcula para o CEP digitado na venda
        if (strlen($cepOutro) !== 8) {
            return ['ok' => false, 'erro' => 'Digite o CEP do outro endereço (8 números).'];
        }
        $d['cep'] = $cepOutro;
        $d['cidade'] = '';
        $d['uf'] = '';
    }
    $destino = ['cep' => $d['cep'], 'cidade' => $d['cidade'], 'uf' => $d['uf'], 'cliente' => $d['id']];
    if (strlen($d['cep']) !== 8) {
        return ['ok' => false, 'sem_cep' => true, 'destino' => $destino, 'erro' => 'A cliente não tem CEP no cadastro.'];
    }
    $opcoes = cotarEnvio($config, $d, $pacote);
    return ['ok' => true, 'destino' => $destino + ['cep_formatado' => formatarCep($d['cep'])], 'opcoes' => $opcoes];
}

/** Guarda o serviço e o pacote escolhidos na Nova venda (para a tela da etiqueta já vir preenchida). */
function salvarFreteEscolhido(int $vendaId, array $post): void
{
    $servico = (int) ($post['frete_servico'] ?? 0);
    if ($vendaId <= 0 || $servico <= 0) {
        return;
    }
    [$pacote, $erros] = lerPacote([
        'peso' => $post['frete_peso'] ?? '', 'altura' => $post['frete_altura'] ?? '',
        'largura' => $post['frete_largura'] ?? '', 'comprimento' => $post['frete_comprimento'] ?? '',
    ], 0);
    if (!empty($erros)) {
        return;
    }
    garantirTabelasMelhorEnvio();
    executar('DELETE FROM FRETE_COTACAO_VENDA WHERE CODIGO_VENDA = :v', [':v' => $vendaId]);
    executar(
        'INSERT INTO FRETE_COTACAO_VENDA (CODIGO_VENDA, SERVICO_ID, SERVICO_NOME, PRECO, PRAZO_DIAS, PESO, ALTURA, LARGURA, COMPRIMENTO, DATA)
         VALUES (:v, :s, :n, :p, :pr, :peso, :a, :l, :c, :d)',
        [
            ':v' => $vendaId, ':s' => $servico,
            ':n' => mb_substr(trim((string) ($post['frete_servico_nome'] ?? '')), 0, 60) ?: (ME_SERVICOS[$servico] ?? 'Serviço ' . $servico),
            ':p' => number_format(paraDecimal($post['frete_preco'] ?? ''), 2, '.', ''),
            ':pr' => ($post['frete_prazo'] ?? '') !== '' ? (int) $post['frete_prazo'] : null,
            ':peso' => (string) $pacote['peso'], ':a' => $pacote['altura'], ':l' => $pacote['largura'], ':c' => $pacote['comprimento'],
            ':d' => date('Y-m-d H:i:s'),
        ]
    );
}

/** Frete escolhido na Nova venda para esta venda (ou null). */
function freteEscolhidoDaVenda(int $vendaId): ?array
{
    garantirTabelasMelhorEnvio();
    return consultarUma('SELECT * FROM FRETE_COTACAO_VENDA WHERE CODIGO_VENDA = :v', [':v' => $vendaId]);
}

/* =====================================================================
 * Outro endereço de entrega (Nova venda)
 * ===================================================================== */

/** Lê o "Outro endereço" da Nova venda (campos entrega_*). Devolve [endereço, erros]. */
function lerEnderecoEntrega(array $post): array
{
    $t = fn(string $k, int $max): string => mb_substr(trim((string) ($post['entrega_' . $k] ?? '')), 0, $max);
    $e = [
        'cep' => somenteDigitos($post['entrega_cep'] ?? ''), 'endereco' => $t('endereco', 120), 'numero' => $t('numero', 20),
        'complemento' => $t('complemento', 60), 'bairro' => $t('bairro', 60), 'cidade' => $t('cidade', 60),
        'uf' => strtoupper($t('uf', 2)),
    ];
    $falta = [];
    if (strlen($e['cep']) !== 8) {
        $falta[] = 'CEP';
    }
    foreach (['endereco' => 'endereço', 'numero' => 'número', 'bairro' => 'bairro', 'cidade' => 'cidade'] as $campo => $rotulo) {
        if ($e[$campo] === '') {
            $falta[] = $rotulo;
        }
    }
    if (!preg_match('/^[A-Z]{2}$/', $e['uf'])) {
        $falta[] = 'estado (UF)';
    }
    return [$e, empty($falta) ? [] : ['Outro endereço de entrega: falta ' . implode(', ', $falta) . '.']];
}

function salvarEntregaVenda(int $vendaId, array $e): void
{
    garantirTabelasMelhorEnvio();
    executar('DELETE FROM ENTREGA_VENDA WHERE CODIGO_VENDA = :v', [':v' => $vendaId]);
    executar(
        'INSERT INTO ENTREGA_VENDA (CODIGO_VENDA, CEP, ENDERECO, NUMERO, COMPLEMENTO, BAIRRO, CIDADE, UF, DATA)
         VALUES (:v, :cep, :end, :num, :comp, :bairro, :cidade, :uf, :d)',
        [
            ':v' => $vendaId, ':cep' => formatarCep($e['cep']), ':end' => $e['endereco'], ':num' => $e['numero'],
            ':comp' => $e['complemento'] !== '' ? $e['complemento'] : null, ':bairro' => $e['bairro'],
            ':cidade' => $e['cidade'], ':uf' => $e['uf'], ':d' => date('Y-m-d H:i:s'),
        ]
    );
}

/** Endereço de entrega da venda quando é diferente do cadastro (ou null). */
function entregaDaVenda(int $vendaId): ?array
{
    garantirTabelasMelhorEnvio();
    return consultarUma('SELECT * FROM ENTREGA_VENDA WHERE CODIGO_VENDA = :v', [':v' => $vendaId]);
}

/**
 * Troca o endereço do cadastro da cliente pelo novo. O número no cadastro só aceita algarismos:
 * se vier "12A" ou "s/n", o número vai para o começo do complemento.
 */
function atualizarEnderecoCliente(int $clienteId, array $e): void
{
    // NUMERO do cadastro é só número: "10 fundos" vira 10 e o "fundos" vai para o complemento; "s/n" vai todo para o complemento
    $numero = null;
    $sobra  = trim($e['numero']);
    if (preg_match('/^(\d{1,9})\s*(.*)$/u', $sobra, $m)) {
        $numero = (int) $m[1];
        $sobra  = trim($m[2], " \t-,/");
    }
    $complemento = trim($sobra . ($sobra !== '' && $e['complemento'] !== '' ? ' · ' : '') . $e['complemento']);
    executar(
        'UPDATE CLIENTE SET CEP = :cep, ENDERECO = :end, NUMERO = :num, COMPLEMENTO = :comp, BAIRRO = :bairro, CIDADE = :cidade, UF = :uf
          WHERE CODIGO = :id',
        [
            ':cep' => formatarCep($e['cep']), ':end' => $e['endereco'], ':num' => $numero,
            ':comp' => $complemento !== '' ? mb_substr($complemento, 0, 60) : null, ':bairro' => $e['bairro'],
            ':cidade' => $e['cidade'], ':uf' => $e['uf'], ':id' => $clienteId,
        ]
    );
}

<?php
/**
 * buscar.php - JSON para o autocomplete da nova venda: ?tipo=produto|cliente&q=texto
 * ?tipo=credito&id=CLIENTE devolve o saldo de crédito na loja da cliente: {"id": 1, "credito": 45.5}
 * ?tipo=fretes&id=CLIENTE devolve os fretes das compras anteriores da cliente (ver fretesAnterioresCliente)
 * (produto: procura no nome, referência, código e nome do fornecedor)
 * ?tipo=pecas&nome=&codigo=&fornecedor=&fornecedor_nome=&estoque=com|sem&pagina=1 é a busca da Nova venda com campos separados
 *   (todos opcionais; sem "estoque" vêm também as peças sem estoque). Devolve {"itens": [...], "total": N, "mais": bool}
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/produtos_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/clientes_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/devolucoes_funcoes.php';

header('Content-Type: application/json; charset=utf-8');

// Saldo de crédito na loja de uma cliente
if (($_GET['tipo'] ?? '') === 'credito') {
    $id = (int) ($_GET['id'] ?? 0);
    echo json_encode(['id' => $id, 'credito' => saldoCredito($id)], JSON_UNESCAPED_UNICODE);
    exit;
}

// Fretes cobrados nas compras anteriores da cliente (referência na Nova venda)
if (($_GET['tipo'] ?? '') === 'fretes') {
    require_once RAIZ_PROJETO . '/funcoes/vendas_funcoes.php';
    $id = (int) ($_GET['id'] ?? 0);
    if (!function_exists('fretesAnterioresCliente')) {
        http_response_code(500);
        echo json_encode(['erro' => 'O arquivo funcoes/vendas_funcoes.php do servidor está desatualizado. Envie a versão nova.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['id' => $id] + fretesAnterioresCliente($id, 10), JSON_UNESCAPED_UNICODE);
    exit;
}

// Busca de peças da Nova venda: campos separados (nome, código, fornecedor e estoque)
if (($_GET['tipo'] ?? '') === 'pecas') {
    if (!function_exists('buscarProdutosVenda')) {
        http_response_code(500);
        echo json_encode(['erro' => 'O arquivo funcoes/produtos_funcoes.php do servidor está desatualizado. Envie a versão nova.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $porPagina = 30;
    $pagina    = max(1, min(1000, (int) ($_GET['pagina'] ?? 1)));
    $filtros   = [
        'nome'       => mb_substr(trim((string) ($_GET['nome'] ?? '')), 0, 80),
        'codigo'     => mb_substr(trim((string) ($_GET['codigo'] ?? '')), 0, 40),
        'fornecedor' => (int) ($_GET['fornecedor'] ?? 0),
        'fornecedor_nome' => mb_substr(trim((string) ($_GET['fornecedor_nome'] ?? '')), 0, 80),
        'estoque'    => (string) ($_GET['estoque'] ?? ''),
    ];
    $res   = buscarProdutosVenda($filtros, $porPagina, ($pagina - 1) * $porPagina);
    $itens = [];
    foreach ($res['itens'] as $p) {
        $itens[] = [
            'id' => (int) $p['CODIGO'], 'nome' => trim((string) $p['DESCRICAO']), 'tamanho' => trim((string) $p['TAMANHO']),
            'referencia' => trim((string) ($p['REFERENCIA'] ?? '')),
            'preco' => (float) $p['PRE_VEN'], 'estoque' => (float) $p['QUANT'],
            'fornecedor' => trim((string) ($p['FORNECEDOR'] ?? '')),
        ];
    }
    echo json_encode(['itens' => $itens, 'total' => $res['total'], 'mais' => $pagina * $porPagina < $res['total']], JSON_UNESCAPED_UNICODE);
    exit;
}

$tipo = $_GET['tipo'] ?? '';
$q    = trim((string) ($_GET['q'] ?? ''));
$out  = [];

if (mb_strlen($q) >= 2) {
    if ($tipo === 'produto') {
        $f = ['busca' => $q, 'grupo' => 0, 'estoque' => 'com', 'status' => 'Ativo'];
        foreach (listarProdutos($f, 10, 0) as $p) {
            $out[] = [
                'id' => (int) $p['CODIGO'], 'nome' => trim((string) $p['DESCRICAO']), 'tamanho' => trim((string) $p['TAMANHO']),
                'preco' => (float) $p['PRE_VEN'], 'estoque' => (float) $p['QUANT'],
                'fornecedor' => trim((string) ($p['FORNECEDOR'] ?? '')),
            ];
        }
    } elseif ($tipo === 'cliente') {
        // Mostra todas as clientes que têm o texto no nome (até 300); quem COMEÇA com o texto vem primeiro
        $comeca = [];
        $outras = [];
        foreach (listarClientes(['busca' => $q, 'status' => 'Ativo'], 300, 0) as $c) {
            $nome  = trim((string) $c['NOME']);
            $linha = ['id' => (int) $c['CODIGO'], 'nome' => $nome, 'cpf' => $c['CPF'] ? formatarCpf($c['CPF']) : ''];
            if (mb_stripos($nome, $q) === 0) {
                $comeca[] = $linha;
            } else {
                $outras[] = $linha;
            }
        }
        $out = array_merge($comeca, $outras);
    }
}

echo json_encode($out, JSON_UNESCAPED_UNICODE);

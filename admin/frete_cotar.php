<?php
/**
 * frete_cotar.php - JSON com o frete do Melhor Envio para a Nova venda.
 * ?cliente=ID&peso=0,5&altura=10&largura=20&comprimento=30&valor=199,90
 * &cep=00000000 calcula para outro endereço em vez do CEP do cadastro.
 * Resposta: {"ok": true, "destino": {...}, "opcoes": [{id, nome, empresa, rotulo, preco, prazo, erro}]}
 * ?cliente=ID&so_endereco=1 devolve só o endereço do cadastro: {"ok": true, "texto": "...", "completo": true}
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';

header('Content-Type: application/json; charset=utf-8');

$clienteId = (int) ($_GET['cliente'] ?? 0);

if (!empty($_GET['so_endereco'])) {
    $d = $clienteId > 0 ? destinatarioDaVenda(['CODIGO_CLIENTE' => $clienteId]) : null;
    if ($d === null) {
        echo json_encode(['ok' => false, 'texto' => 'Escolha a cliente para ver o endereço.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $falta = array_values(array_diff(pendenciasDestinatario($d), ['CPF']));
    $texto = $d['endereco'] !== ''
        ? $d['endereco'] . ', ' . ($d['numero'] ?: 's/n') . ($d['complemento'] ? ' · ' . $d['complemento'] : '')
          . ' · ' . $d['bairro'] . ' · ' . $d['cidade'] . '/' . $d['uf'] . ($d['cep'] ? ' · CEP ' . formatarCep($d['cep']) : '')
        : 'Sem endereço no cadastro.';
    echo json_encode(['ok' => true, 'texto' => $texto, 'completo' => empty($falta), 'falta' => $falta, 'cliente' => $d['id']], JSON_UNESCAPED_UNICODE);
    exit;
}
[$pacote, $erros] = lerPacote($_GET, max(0, paraDecimal($_GET['valor'] ?? '')));

try {
    if (!empty($erros)) {
        $r = ['ok' => false, 'erro' => reset($erros)];
    } else {
        $r = cotarFreteCliente(configMelhorEnvio(), $clienteId, $pacote, (string) ($_GET['cep'] ?? ''));
    }
} catch (MelhorEnvioErro $e) {
    $r = ['ok' => false, 'erro' => $e->getMessage()];
}

echo json_encode($r, JSON_UNESCAPED_UNICODE);

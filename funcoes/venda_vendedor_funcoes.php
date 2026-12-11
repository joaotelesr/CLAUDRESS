<?php
/**
 * venda_vendedor_funcoes.php
 * Trocar o vendedor de uma venda já gravada (Finalizado) ou de uma condição em aberto (Condicao).
 * O vendedor fica gravado em cada peça (ITENS_VENDA.CODIGO_VENDEDOR), por isso a troca muda todas as peças da venda.
 * Telas: venda_detalhe.php (quadro "Vendedor") e condicao_editar.php (campo Vendedor no Resumo).
 */

require_once __DIR__ . '/vendas_funcoes.php';

/** Situações em que dá para trocar o vendedor. */
function podeTrocarVendedor(array $venda): bool
{
    $status = trim((string) $venda['STATUS_VENDA']);
    return $status === STATUS_VENDA_FINALIZADA || $status === STATUS_CONDICAO;
}

/** Vendedor atual da venda (o que aparece em mais peças; 0 quando nenhuma peça tem vendedor). */
function vendedorDaVenda(int $vendaId): int
{
    $linha = consultarUma(
        'SELECT CODIGO_VENDEDOR, COUNT(*) AS QTD FROM ITENS_VENDA
          WHERE CODIGO_VENDA = :id AND CODIGO_VENDEDOR > 0
          GROUP BY CODIGO_VENDEDOR ORDER BY QTD DESC, CODIGO_VENDEDOR DESC LIMIT 1',
        [':id' => $vendaId]
    );
    return $linha ? (int) $linha['CODIGO_VENDEDOR'] : 0;
}

/** Lista de vendedores ativos para o select; se o vendedor atual estiver inativo, ele entra também. */
function opcoesVendedores(int $atual): array
{
    $lista = listarVendedores();
    if ($atual > 0 && !in_array($atual, array_map(fn($v) => (int) $v['CODIGO'], $lista), true)) {
        $v = consultarUma('SELECT CODIGO, TRIM(NOME_FUN) AS NOME FROM FUNCIONARIOS_USUARIOS WHERE CODIGO = :id', [':id' => $atual]);
        if ($v) {
            $v['NOME'] = trim((string) $v['NOME']) . ' (inativo)';
            $lista[] = $v;
        }
    }
    return $lista;
}

/**
 * Troca o vendedor de todas as peças da venda. Devolve o nome do novo vendedor.
 * Lança RuntimeException com a mensagem para a tela quando não pode trocar.
 */
function trocarVendedorVenda(int $vendaId, int $vendedorId): string
{
    if ($vendedorId <= 0) {
        throw new RuntimeException('Selecione o vendedor.');
    }
    $nome = consultarValor('SELECT TRIM(NOME_FUN) FROM FUNCIONARIOS_USUARIOS WHERE CODIGO = :id', [':id' => $vendedorId]);
    if ($nome === null || $nome === false) {
        throw new RuntimeException('Vendedor não encontrado.');
    }
    return emTransacao(function () use ($vendaId, $vendedorId, $nome) {
        $venda = consultarUma('SELECT CODIGO_VENDA, STATUS_VENDA FROM VENDAS WHERE CODIGO_VENDA = :id FOR UPDATE', [':id' => $vendaId]);
        if ($venda === null) {
            throw new RuntimeException('Venda não encontrada.');
        }
        if (!podeTrocarVendedor($venda)) {
            throw new RuntimeException('Só dá para trocar o vendedor de venda finalizada ou de condição em aberto.');
        }
        executar('UPDATE ITENS_VENDA SET CODIGO_VENDEDOR = :v WHERE CODIGO_VENDA = :id', [':v' => $vendedorId, ':id' => $vendaId]);
        return (string) $nome;
    });
}

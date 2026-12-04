<?php
/**
 * condicao_editar_funcoes.php
 * Editar uma condição em aberto (peças separadas, sem pagamento): adicionar outras peças, mudar a quantidade
 * ou tirar peças, e ajustar desconto e frete. Tela: admin/condicao_editar.php?id=N (botão "Editar peças" em condicoes.php).
 *
 * Regras (as mesmas da condição criada na Nova venda, ver vendas_funcoes.php):
 *   - Peça nova ou quantidade maior: sai do estoque na hora (baixa protegida, nunca deixa o estoque negativo).
 *   - Peça tirada ou quantidade menor: volta ao estoque.
 *   - Peças que já estavam na condição mantêm o preço gravado; peças novas entram com o preço atual do cadastro.
 *   - VALOR, NUM_PECAS, DESCONTO, TOTAL e VALOR_FRETE da condição são recalculados (TOTAL = VALOR - DESCONTO,
 *     frete à parte, como no resto do sistema). Tudo numa única transação.
 */

require_once __DIR__ . '/vendas_funcoes.php';

/**
 * Peças atuais da condição, uma linha por produto: id, nome, tamanho, referencia, preco (gravado), qtd,
 * estoque (disponível para esta condição = estoque da loja + o que ela já reservou) e original (qtd gravada).
 */
function pecasDaCondicao(int $id): array
{
    $linhas = consultar(
        "SELECT i.CODIGO_PRODUTO, MAX(i.DESCRICAO) AS DESCRICAO, SUM(i.QUANT) AS QTD,
                MAX(i.PRECO_UNIT) AS PRECO, MIN(i.CODIGO_ITEM_VENDA) AS PRIMEIRO,
                p.TAMANHO, p.REFERENCIA, p.QUANT AS ESTOQUE
           FROM ITENS_VENDA i
           LEFT JOIN PRODUTOS p ON p.CODIGO = i.CODIGO_PRODUTO
          WHERE i.CODIGO_VENDA = :id AND i.STATUS_ITENS_VENDA = 'Ativo'
          GROUP BY i.CODIGO_PRODUTO, p.TAMANHO, p.REFERENCIA, p.QUANT
          ORDER BY PRIMEIRO",
        [':id' => (string) $id]
    );
    $pecas = [];
    foreach ($linhas as $l) {
        $qtd = (float) $l['QTD'];
        $pecas[] = [
            'id' => (int) $l['CODIGO_PRODUTO'], 'nome' => trim((string) $l['DESCRICAO']),
            'tamanho' => trim((string) ($l['TAMANHO'] ?? '')), 'referencia' => trim((string) ($l['REFERENCIA'] ?? '')),
            'preco' => round((float) $l['PRECO'], 2), 'qtd' => (int) round($qtd),
            'estoque' => (float) ($l['ESTOQUE'] ?? 0) + $qtd, 'original' => (int) round($qtd),
        ];
    }
    return $pecas;
}

/** Estado inicial da tela de edição: a condição, as peças dela, desconto e frete gravados. */
function estadoEdicaoCondicao(array $cond): array
{
    return [
        'itens'    => pecasDaCondicao((int) $cond['CODIGO_VENDA']),
        'desconto' => round((float) $cond['DESCONTO'], 2),
        'frete'    => round((float) $cond['VALOR_FRETE'], 2),
    ];
}

/**
 * Lê e confere o formulário de edição. Preços e estoque vêm sempre do banco.
 * Retorna ['erros' => [...], 'dados' => [produto => qtd, desconto_cent, frete_cent], 'estado' => para repovoar a tela].
 */
function prepararEdicaoCondicao(array $cond, array $post): array
{
    $id     = (int) $cond['CODIGO_VENDA'];
    $erros  = [];
    $atuais = [];
    foreach (pecasDaCondicao($id) as $p) {
        $atuais[$p['id']] = $p;
    }

    // Quantidades pedidas (o mesmo produto duas vezes soma)
    $pedidos = [];
    $ids  = is_array($post['produto_id'] ?? null) ? $post['produto_id'] : [];
    $qtds = is_array($post['quantidade'] ?? null) ? $post['quantidade'] : [];
    foreach ($ids as $i => $pid) {
        $pid = (int) $pid;
        if ($pid > 0) {
            $pedidos[$pid] = ($pedidos[$pid] ?? 0) + (int) ($qtds[$i] ?? 0);
        }
    }

    $estadoItens = [];
    $final       = [];
    $valorCent   = 0;
    foreach ($pedidos as $pid => $qtd) {
        $original = $atuais[$pid]['original'] ?? 0;
        $p = buscarProduto($pid);
        if ($p === null) {
            $erros[] = "O produto #$pid não existe mais.";
            continue;
        }
        $nome       = trim((string) ($atuais[$pid]['nome'] ?? $p['DESCRICAO']));
        $precoCent  = isset($atuais[$pid]) ? (int) round($atuais[$pid]['preco'] * 100) : (int) round((float) $p['PRE_VEN'] * 100);
        $disponivel = (float) $p['QUANT'] + $original;
        $estadoItens[] = [
            'id' => $pid, 'nome' => $nome, 'tamanho' => trim((string) $p['TAMANHO']),
            'referencia' => trim((string) $p['REFERENCIA']),
            'preco' => $precoCent / 100, 'qtd' => max(0, $qtd), 'estoque' => $disponivel, 'original' => $original,
        ];

        if ($qtd < 0 || $qtd > 9999) {
            $erros[] = "Quantidade inválida para \"$nome\".";
            continue;
        }
        if ($qtd === 0) {
            continue;   // tirada da condição
        }
        if ($original === 0 && $p['STATUS_PRODUTO'] !== 'Ativo') {
            $erros[] = "O produto \"$nome\" não está ativo para venda.";
            continue;
        }
        if ($qtd > $original && $disponivel < $qtd) {
            $erros[] = "Estoque insuficiente para \"$nome\" (disponível: " . formatarQuantidade($disponivel) . ').';
            continue;
        }
        $final[$pid] = $qtd;
        $valorCent  += $precoCent * $qtd;
    }

    if (empty($final) && empty($erros)) {
        $erros[] = 'A condição precisa ter ao menos uma peça. Para devolver todas as peças ao estoque, use "Cancelar" na lista de condições.';
    }

    $descontoCent = (int) round(paraDecimal($post['desconto'] ?? '') * 100);
    $freteCent    = (int) round(paraDecimal($post['frete'] ?? '') * 100);
    if ($descontoCent < 0 || $descontoCent > $valorCent) {
        $erros[] = 'O desconto não pode ser negativo nem maior que o valor das peças (' . formatarMoeda($valorCent / 100) . ').';
    }
    if ($freteCent < 0) {
        $erros[] = 'O frete não pode ser negativo.';
    }

    return [
        'erros'  => $erros,
        'dados'  => ['itens' => $final, 'desconto_cent' => $descontoCent, 'frete_cent' => $freteCent],
        'estado' => ['itens' => $estadoItens, 'desconto' => $descontoCent / 100, 'frete' => $freteCent / 100],
    ];
}

/**
 * Grava a edição numa transação: ajusta o estoque pela diferença de cada peça, regrava as linhas de ITENS_VENDA
 * e recalcula os totais da condição. Devolve ['adicionadas' => n, 'devolvidas' => n] (peças).
 * Lança RuntimeException se a condição já não estiver em aberto ou faltar estoque.
 */
function salvarEdicaoCondicao(int $id, array $d): array
{
    return emTransacao(function () use ($id, $d) {
        // Trava a condição: ninguém finaliza/cancela/edita ao mesmo tempo
        $cond = consultarUma(
            'SELECT CODIGO_VENDA, CODIGO_CLIENTE FROM VENDAS WHERE CODIGO_VENDA = :id AND STATUS_VENDA = :status FOR UPDATE',
            [':id' => $id, ':status' => STATUS_CONDICAO]
        );
        if ($cond === null) {
            throw new RuntimeException('A condição #' . $id . ' não está mais em aberto (já foi finalizada ou cancelada).');
        }

        // Linhas atuais, por produto
        $linhas = [];
        $vendedor = 0;
        foreach (consultar(
            "SELECT CODIGO_ITEM_VENDA, CODIGO_PRODUTO, QUANT, PRECO_UNIT, CODIGO_VENDEDOR
               FROM ITENS_VENDA
              WHERE CODIGO_VENDA = :id AND STATUS_ITENS_VENDA = 'Ativo'
              ORDER BY CODIGO_ITEM_VENDA",
            [':id' => (string) $id]
        ) as $l) {
            $linhas[(int) $l['CODIGO_PRODUTO']][] = $l;
            if ((int) $l['CODIGO_VENDEDOR'] > 0) {
                $vendedor = (int) $l['CODIGO_VENDEDOR'];
            }
        }
        $vendedor = $vendedor > 0 ? $vendedor : CODIGO_USUARIO_PADRAO;

        $hoje = date('Y-m-d');
        $adicionadas = 0;
        $devolvidas  = 0;
        $produtos = array_unique(array_merge(array_keys($linhas), array_keys($d['itens'])));

        foreach ($produtos as $pid) {
            $antes = 0.0;
            foreach ($linhas[$pid] ?? [] as $l) {
                $antes += (float) $l['QUANT'];
            }
            $depois = (float) ($d['itens'][$pid] ?? 0);
            $delta  = $depois - $antes;
            if (abs($delta) < 0.0005) {
                continue;
            }

            if ($delta > 0) {
                // Baixa protegida: só baixa se ainda houver saldo
                $p = buscarProduto($pid);
                $baixou = executar(
                    'UPDATE PRODUTOS SET QUANT = QUANT - :qtd, DAT_ULT_SAID = :data WHERE CODIGO = :id AND QUANT >= :minimo',
                    [':qtd' => paraBanco($delta, 3), ':data' => $hoje, ':id' => $pid, ':minimo' => paraBanco($delta, 3)]
                );
                if ($baixou !== 1 || $p === null) {
                    $nome = $p ? trim((string) $p['DESCRICAO']) : '#' . $pid;
                    throw new RuntimeException('Estoque insuficiente para "' . $nome . '". Nada foi alterado na condição.');
                }
                $adicionadas += $delta;
            } else {
                executar('UPDATE PRODUTOS SET QUANT = QUANT + :qtd WHERE CODIGO = :id', [':qtd' => paraBanco(-$delta, 3), ':id' => $pid]);
                $devolvidas += -$delta;
            }

            if ($depois <= 0) {
                // Tirada da condição
                executar(
                    "DELETE FROM ITENS_VENDA WHERE CODIGO_VENDA = :id AND CODIGO_PRODUTO = :produto AND STATUS_ITENS_VENDA = 'Ativo'",
                    [':id' => (string) $id, ':produto' => $pid]
                );
            } elseif (!empty($linhas[$pid])) {
                // Já estava: a primeira linha fica com a quantidade nova (mesmo preço), as outras saem
                $primeira = $linhas[$pid][0];
                $unit     = (float) $primeira['PRECO_UNIT'];
                executar(
                    'UPDATE ITENS_VENDA SET QUANT = :qtd, PRECO_TOTAL = :total WHERE CODIGO_ITEM_VENDA = :item',
                    [':qtd' => paraBanco($depois, 3), ':total' => paraBanco(round($unit * $depois, 2)), ':item' => (int) $primeira['CODIGO_ITEM_VENDA']]
                );
                foreach (array_slice($linhas[$pid], 1) as $extra) {
                    executar('DELETE FROM ITENS_VENDA WHERE CODIGO_ITEM_VENDA = :item', [':item' => (int) $extra['CODIGO_ITEM_VENDA']]);
                }
            } else {
                // Peça nova, com o preço atual do cadastro
                $p    = buscarProduto($pid);
                $unit = round((float) $p['PRE_VEN'], 2);
                executar(
                    "INSERT INTO ITENS_VENDA
                        (LOJA, CODIGO_VENDA, CODIGO_PRODUTO, TAMANHO, CODIGO_BARRAS, QUANT, PRECO_UNIT, PRECO_TOTAL, DESCRICAO,
                         STATUS_ITENS_VENDA, CODIGO_VENDEDOR, REFERENCIA, PORC_DESC, VALOR_DESC)
                     VALUES
                        (:loja, :venda, :produto, :tam, :cb, :qtd, :unit, :total, :desc, 'Ativo', :vendedor, :ref, 0, 0)",
                    [
                        ':loja' => CODIGO_LOJA, ':venda' => (string) $id, ':produto' => $pid,
                        ':tam' => mb_substr(trim((string) $p['TAMANHO']), 0, 10),
                        ':cb' => $p['COD_BARRAS_FORN'], ':qtd' => paraBanco($depois, 3),
                        ':unit' => paraBanco($unit), ':total' => paraBanco(round($unit * $depois, 2)),
                        ':desc' => trim((string) $p['DESCRICAO']), ':vendedor' => $vendedor, ':ref' => $p['REFERENCIA'],
                    ]
                );
            }
        }

        // Totais recalculados a partir das linhas gravadas
        $soma = consultarUma(
            "SELECT COALESCE(SUM(PRECO_TOTAL), 0) AS VALOR, COALESCE(SUM(QUANT), 0) AS PECAS
               FROM ITENS_VENDA WHERE CODIGO_VENDA = :id AND STATUS_ITENS_VENDA = 'Ativo'",
            [':id' => (string) $id]
        );
        $valorCent = (int) round((float) $soma['VALOR'] * 100);
        if ((float) $soma['PECAS'] <= 0) {
            throw new RuntimeException('A condição precisa ter ao menos uma peça.');
        }
        $descCent = min(max(0, (int) $d['desconto_cent']), $valorCent);
        $porc     = $valorCent > 0 ? round($descCent * 100 / $valorCent, 3) : 0;
        executar(
            'UPDATE VENDAS SET VALOR = :valor, DESCONTO = :desc, PORC_DESC = :porc, TOTAL = :total, NUM_PECAS = :pecas,
                    VALOR_FRETE = :frete, FRETE_PAGO_CLIENTE = :fretepago
              WHERE CODIGO_VENDA = :id',
            [
                ':valor' => paraBanco($valorCent / 100), ':desc' => paraBanco($descCent / 100), ':porc' => paraBanco((float) $porc, 3),
                ':total' => paraBanco(($valorCent - $descCent) / 100), ':pecas' => paraBanco((float) $soma['PECAS'], 3),
                ':frete' => paraBanco(max(0, (int) $d['frete_cent']) / 100), ':fretepago' => (int) $d['frete_cent'] > 0 ? 1 : 0,
                ':id' => $id,
            ]
        );

        return ['adicionadas' => (int) round($adicionadas), 'devolvidas' => (int) round($devolvidas)];
    });
}

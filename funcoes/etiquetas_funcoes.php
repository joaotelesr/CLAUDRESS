<?php
/**
 * etiquetas_funcoes.php - Etiquetas de produto (admin/etiquetas.php).
 * O sistema antigo imprimia na ELGIN L42Pro, modelo "Zebra50x75_2Colunas": código de barras (código do
 * produto com 6 dígitos, ex. 025699), descrição, referência, tamanho, preço e marca.
 * Aqui a etiqueta é uma página HTML impressa pelo navegador; o código de barras é Code 128 desenhado em SVG.
 */

const ETIQUETA_MAX_POR_PRODUTO = 500;   // trava contra digitar 5000 por engano
const ETIQUETA_MAX_PRODUTOS    = 200;

/**
 * Lê as quantidades pedidas: q[ID]=N (lista de produtos) e/ou id=ID (um produto só, quantidade 1).
 * Devolve [codigoProduto => quantidade] só com quantidades de 1 a ETIQUETA_MAX_POR_PRODUTO.
 */
function quantidadesEtiquetas(array $get): array
{
    $qtd = [];
    if (isset($get['q']) && is_array($get['q'])) {
        foreach ($get['q'] as $id => $n) {
            $id = (int) $id;
            $n  = (int) $n;
            if ($id > 0 && $n > 0) {
                $qtd[$id] = min($n, ETIQUETA_MAX_POR_PRODUTO);
            }
        }
    }
    $um = (int) ($get['id'] ?? 0);
    if ($um > 0 && !isset($qtd[$um])) {
        $qtd[$um] = 1;
    }
    return array_slice($qtd, 0, ETIQUETA_MAX_PRODUTOS, true);
}

/** Acha o produto pelo que foi digitado no campo "Adicionar": código, código de barras ou referência. */
function acharProdutoEtiqueta(string $busca): ?array
{
    $busca = trim($busca);
    if ($busca === '') {
        return null;
    }
    $sql = 'SELECT CODIGO, DESCRICAO FROM PRODUTOS WHERE ';
    if (ctype_digit($busca)) {
        $linha = consultarUma($sql . 'CODIGO = :cod', [':cod' => (int) $busca]);
        if ($linha) {
            return $linha;
        }
    }
    return consultarUma(
        $sql . '(COD_BARRAS_FORN = :cb OR REFERENCIA = :ref) ORDER BY CODIGO DESC LIMIT 1',
        [':cb' => $busca, ':ref' => $busca]
    );
}

/** Produtos das etiquetas, na ordem pedida. Cada um ganha 'qtd' e 'barras' (texto do código de barras). */
function produtosParaEtiquetas(array $quantidades): array
{
    if (empty($quantidades)) {
        return [];
    }
    $params = [];
    $marcas = [];
    foreach (array_keys($quantidades) as $i => $id) {
        $params[':p' . $i] = (int) $id;
        $marcas[] = ':p' . $i;
    }
    $linhas = consultar(
        'SELECT CODIGO, DESCRICAO, REFERENCIA, TAMANHO, PRE_VEN, MARCA, COD_BARRAS_FORN, QUANT, STATUS_PRODUTO
           FROM PRODUTOS WHERE CODIGO IN (' . implode(', ', $marcas) . ')',
        $params
    );
    $porId = [];
    foreach ($linhas as $l) {
        $l['qtd']    = $quantidades[(int) $l['CODIGO']];
        $l['barras'] = codigoBarrasProduto($l);
        $porId[(int) $l['CODIGO']] = $l;
    }
    $saida = [];
    foreach (array_keys($quantidades) as $id) {
        if (isset($porId[$id])) {
            $saida[] = $porId[$id];
        }
    }
    return $saida;
}

/** Prazo de troca em dias (CONFIGURACAO.PRAZO_TROCA do sistema antigo; 7 se não achar). */
function prazoTrocaDias(): int
{
    try {
        $v = consultarValor("SELECT VALOR FROM CONFIGURACAO WHERE NOME = 'PRAZO_TROCA'");
        $n = (int) $v;
        return $n > 0 ? $n : 7;
    } catch (Throwable $e) {
        return 7;
    }
}

/** Texto do código de barras: o COD_BARRAS_FORN do produto ou, se vazio, o código com 6 dígitos (padrão do sistema). */
function codigoBarrasProduto(array $p): string
{
    $cb = trim((string) ($p['COD_BARRAS_FORN'] ?? ''));
    if ($cb === '' || preg_match('/[^\x20-\x7E]/', $cb)) {
        $cb = str_pad((string) (int) $p['CODIGO'], 6, '0', STR_PAD_LEFT);
    }
    return $cb;
}

/**
 * Código de barras Code 128 em SVG. Só números com quantidade par de dígitos usa o conjunto C (mais curto);
 * o resto usa o conjunto B. $modulo = largura da barra mais fina em mm (0,5 mm = 4 pontos na L42Pro, 203 dpi).
 */
function svgCode128(string $texto, float $modulo = 0.5, float $alturaMm = 9.0): string
{
    static $padroes = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    $valores = [];
    if ($texto !== '' && ctype_digit($texto) && strlen($texto) % 2 === 0) {
        $valores[] = 105;                                  // Start C
        foreach (str_split($texto, 2) as $par) {
            $valores[] = (int) $par;
        }
    } else {
        $valores[] = 104;                                  // Start B
        foreach (str_split($texto) as $c) {
            $o = ord($c);
            $valores[] = ($o >= 32 && $o <= 126) ? $o - 32 : 0;
        }
    }
    $soma = $valores[0];
    for ($i = 1, $n = count($valores); $i < $n; $i++) {
        $soma += $i * $valores[$i];
    }
    $valores[] = $soma % 103;                              // dígito verificador
    $valores[] = 106;                                      // Stop

    $quieta = 4;                                           // margem branca (a borda da etiqueta completa o resto)
    $x = $quieta;
    $barras = '';
    foreach ($valores as $v) {
        $larguras = $padroes[$v];
        for ($i = 0, $n = strlen($larguras); $i < $n; $i++) {
            $w = (int) $larguras[$i];
            if ($i % 2 === 0) {                            // posições pares são barras; ímpares, espaços
                $barras .= 'M' . $x . ' 0h' . $w . 'v1h-' . $w . 'z';
            }
            $x += $w;
        }
    }
    $total = $x + $quieta;
    $larguraMm = round($total * $modulo, 3);

    return '<svg class="etiqueta-barras" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' 1"'
        . ' preserveAspectRatio="none" shape-rendering="crispEdges"'
        . ' style="width:' . $larguraMm . 'mm;height:' . $alturaMm . 'mm" role="img" aria-label="Código de barras ' . e($texto) . '">'
        . '<path d="' . $barras . '" fill="#000"/></svg>';
}

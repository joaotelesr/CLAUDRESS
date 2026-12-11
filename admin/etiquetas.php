<?php
/**
 * etiquetas.php - Impressão de etiquetas de produto pelo navegador (impressora de etiquetas, ex. ELGIN L42Pro).
 *   etiquetas.php?id=ID               uma etiqueta do produto ID (vem do botão no cadastro do produto)
 *   etiquetas.php?q[ID]=N&q[ID2]=M    N etiquetas do produto ID, M do ID2 (vem da seleção na lista de produtos)
 *   &add=codigo                        acrescenta um produto pelo código, código de barras ou referência
 * Medidas da etiqueta, colunas e campos impressos ficam salvos no navegador (localStorage), no próprio computador.
 * Sempre preto no branco: esta página não carrega o tema escuro.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/etiquetas_funcoes.php';

$qtd    = quantidadesEtiquetas($_GET);
$origem = (int) ($_GET['produto'] ?? 0);   // aberto pelo cadastro do produto: "Voltar" volta para ele

// "Adicionar": acha o produto, soma 1 etiqueta e recarrega com o endereço limpo (atualizar a página não soma de novo)
if (isset($_GET['add'])) {
    $busca = trim((string) $_GET['add']);
    $extra = [];
    if ($busca !== '') {
        $achado = acharProdutoEtiqueta($busca);
        if ($achado) {
            $id = (int) $achado['CODIGO'];
            $qtd[$id] = min(($qtd[$id] ?? 0) + 1, ETIQUETA_MAX_POR_PRODUTO);
        } else {
            $extra['naoachei'] = mb_substr($busca, 0, 40);
        }
    }
    redirecionar('etiquetas.php?' . http_build_query(array_filter(['q' => $qtd, 'produto' => $origem ?: null]) + $extra));
}

$produtos = produtosParaEtiquetas($qtd);
$totalEtiquetas = array_sum(array_column($produtos, 'qtd'));
$naoAchei = trim((string) ($_GET['naoachei'] ?? ''));
$prazoTroca = prazoTrocaDias();
$voltar   = $origem > 0 ? 'produto_form.php?id=' . $origem : 'produtos.php';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Etiquetas · <?= e(NOME_LOJA) ?></title>
    <link rel="icon" href="../IMG/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" href="../IMG/logo-192.png">
    <link rel="apple-touch-icon" href="../IMG/apple-touch-icon.png">
    <link rel="stylesheet" href="../CSS/etiquetas.css?v=<?= (int) @filemtime(RAIZ_PROJETO . '/CSS/etiquetas.css') ?>">
    <style id="etiqueta-pagina">@page { size: 103mm 70mm; margin: 0; }</style>
</head>
<body>

<div class="et-barra" role="toolbar">
    <button type="button" class="et-botao et-botao-primario" id="et-imprimir" <?= $totalEtiquetas ? '' : 'disabled' ?>>
        Imprimir <?= $totalEtiquetas ?> etiqueta<?= $totalEtiquetas === 1 ? '' : 's' ?>
    </button>
    <a href="<?= e($voltar) ?>" class="et-botao">Voltar</a>
    <button type="button" class="et-botao" id="et-abrir-config" aria-expanded="false">Medidas e campos</button>
    <small>Na janela de impressão escolha a impressora de etiquetas (ELGIN L42Pro), margens "Nenhuma" e escala 100%.</small>
</div>

<section class="et-config" id="et-config" hidden>
    <div class="et-config-grade">
        <label>Largura da etiqueta (mm) <input type="number" step="0.5" min="10" max="200" data-config="largura"></label>
        <label>Altura da etiqueta (mm) <input type="number" step="0.5" min="10" max="300" data-config="altura"></label>
        <label>Etiquetas lado a lado <input type="number" step="1" min="1" max="4" data-config="colunas"></label>
        <label>Espaço entre colunas (mm) <input type="number" step="0.5" min="0" max="20" data-config="espaco"></label>
        <label>Margem esquerda (mm) <input type="number" step="0.5" min="0" max="30" data-config="margem"></label>
        <label>Tamanho das letras (%) <input type="number" step="5" min="50" max="200" data-config="fonte"></label>
        <label>Altura até o picote (mm) <input type="number" step="0.5" min="5" max="290" data-config="picote"></label>
    </div>
    <div class="et-config-campos">
        <span>Imprimir:</span>
        <label><input type="checkbox" data-campo="loja"> Nome da loja</label>
        <label><input type="checkbox" data-campo="barras"> Código de barras</label>
        <label><input type="checkbox" data-campo="desc"> Descrição</label>
        <label><input type="checkbox" data-campo="preco"> Preço</label>
        <label><input type="checkbox" data-campo="tam"> Tamanho</label>
        <label><input type="checkbox" data-campo="ref"> Referência</label>
        <label><input type="checkbox" data-campo="marca"> Marca</label>
        <label><input type="checkbox" data-campo="troca"> Prazo de troca</label>
    </div>
    <p class="et-config-dica">Fica salvo neste computador. <button type="button" class="et-link" id="et-padrao">Voltar ao padrão</button></p>
</section>

<form method="get" action="etiquetas.php" class="et-lista" id="et-form">
    <?php if ($origem > 0): ?><input type="hidden" name="produto" value="<?= $origem ?>"><?php endif; ?>

    <?php if ($naoAchei !== ''): ?>
        <p class="et-aviso">Nenhum produto com o código "<?= e($naoAchei) ?>".</p>
    <?php endif; ?>

    <?php if (empty($produtos)): ?>
        <p class="et-vazio">Nenhum produto escolhido. Digite o código abaixo ou marque os produtos na lista de produtos.</p>
    <?php else: ?>
        <table class="et-tabela">
            <thead>
                <tr><th>Cód.</th><th>Produto</th><th>Tam.</th><th>Preço</th><th>Estoque</th><th>Etiquetas</th><th></th></tr>
            </thead>
            <tbody>
                <?php foreach ($produtos as $p): ?>
                    <tr>
                        <td><?= e($p['barras']) ?></td>
                        <td>
                            <?= e(trim((string) $p['DESCRICAO'])) ?>
                            <?php if (($p['STATUS_PRODUTO'] ?? 'Ativo') !== 'Ativo'): ?><em>(<?= e($p['STATUS_PRODUTO']) ?>)</em><?php endif; ?>
                        </td>
                        <td><?= e(trim((string) $p['TAMANHO']) ?: '-') ?></td>
                        <td><?= e(formatarMoeda($p['PRE_VEN'])) ?></td>
                        <td><?= e(rtrim(rtrim(number_format((float) $p['QUANT'], 3, ',', ''), '0'), ',')) ?></td>
                        <td>
                            <input type="number" class="et-qtd" name="q[<?= (int) $p['CODIGO'] ?>]" value="<?= (int) $p['qtd'] ?>"
                                   min="0" max="<?= ETIQUETA_MAX_POR_PRODUTO ?>" data-estoque="<?= max(0, (int) floor((float) $p['QUANT'])) ?>">
                        </td>
                        <td><button type="button" class="et-link et-remover" title="Tirar da lista">Tirar</button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="et-lista-acoes">
        <label class="et-adicionar">Adicionar produto
            <input type="text" name="add" placeholder="Código ou cód. de barras" autocomplete="off" <?= empty($produtos) ? 'autofocus' : '' ?>>
        </label>
        <button type="submit" class="et-botao">Adicionar / atualizar</button>
        <?php if (!empty($produtos)): ?>
            <button type="button" class="et-botao" id="et-estoque" title="Uma etiqueta para cada peça em estoque">Quantidade = estoque</button>
        <?php endif; ?>
    </div>
</form>

<?php if (!empty($produtos)): ?>
    <p class="et-previa-titulo">Prévia (as linhas tracejadas não saem na impressão)</p>
<?php endif; ?>

<main class="et-folha" id="et-folha">
    <?php foreach ($produtos as $p): ?>
        <?php
        $desc  = trim((string) $p['DESCRICAO']);
        $ref   = trim((string) $p['REFERENCIA']);
        $tam   = trim((string) $p['TAMANHO']);
        $marca = trim((string) $p['MARCA']);
        ob_start();
        ?>
        <div class="etiqueta">
            <div class="et-cima">
                <div class="et-loja"><?= e(mb_strtoupper(NOME_LOJA)) ?></div>
                <div class="et-codigo-barras"><?= svgCode128($p['barras']) ?></div>
                <div class="et-numero"><?= e($p['barras']) ?></div>
                <div class="et-desc"><?= e($desc) ?></div>
                <div class="et-preco"><?= e(formatarMoeda($p['PRE_VEN'])) ?></div>
            </div>
            <div class="et-baixo">
                <?php if ($tam !== ''): ?><div class="et-tam"><?= e($tam) ?></div><?php endif; ?>
                <div class="et-ref">Ref:<?= e($ref !== '' ? $ref : $p['barras']) ?></div>
                <?php if ($marca !== ''): ?><div class="et-marca"><?= e($marca) ?></div><?php endif; ?>
                <div class="et-troca">Prazo de troca: <?= $prazoTroca ?> dia<?= $prazoTroca === 1 ? '' : 's' ?></div>
            </div>
        </div>
        <?php
        $html = ob_get_clean();
        echo str_repeat($html, (int) $p['qtd']);
        ?>
    <?php endforeach; ?>
</main>

<script src="../JS/etiquetas.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/etiquetas.js') ?>"></script>
</body>
</html>

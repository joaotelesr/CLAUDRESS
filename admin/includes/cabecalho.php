<?php
/**
 * cabecalho.php - Abre a página (head, menu lateral e topo).
 * Variáveis opcionais definidas pela página antes do require:
 *   $tituloPagina (string) | $cssPagina (array de arquivos em CSS/)
 *   $modoJanela (bool): página aberta dentro de uma janela de outra tela (sem menu lateral e sem topo)
 */
$tituloPagina = $tituloPagina ?? 'Painel';
$cssPagina    = $cssPagina ?? [];
$modoJanela   = !empty($modoJanela);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($tituloPagina) ?> · <?= e(NOME_LOJA) ?></title>
    <link rel="icon" href="../IMG/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" href="../IMG/logo-192.png">
    <link rel="apple-touch-icon" href="../IMG/apple-touch-icon.png">
    <script>
        /* Aplica o tema salvo (claro/escuro) antes de desenhar a página, para não piscar. */
        (function () {
            try {
                if (localStorage.getItem('claudress-tema') === 'escuro') {
                    document.documentElement.setAttribute('data-tema', 'escuro');
                }
            } catch (e) { /* navegador sem localStorage: fica no tema claro */ }
        })();
    </script>
    <link rel="stylesheet" href="../CSS/base.css">
    <link rel="stylesheet" href="../CSS/layout.css">
    <link rel="stylesheet" href="../CSS/componentes.css">
    <?php foreach ($cssPagina as $arquivo): ?>
        <link rel="stylesheet" href="../CSS/<?= e($arquivo) ?>?v=<?= (int) @filemtime(RAIZ_PROJETO . '/CSS/' . $arquivo) ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="../CSS/tema.css">
    <?php if ($modoJanela): ?>
        <style>.modo-janela .conteudo { padding: 16px 20px 24px; } .modo-janela .cartao-formulario { box-shadow: none; }</style>
    <?php endif; ?>
</head>
<body<?= $modoJanela ? ' class="modo-janela"' : '' ?>>
<div class="app">
    <?php if (!$modoJanela) { require __DIR__ . '/sidebar.php'; } ?>
    <div class="conteudo-area">
        <?php if (!$modoJanela) { require __DIR__ . '/topo.php'; } ?>
        <main class="conteudo">
            <?php exibirMensagem(); ?>

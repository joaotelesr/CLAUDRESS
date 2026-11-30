<?php
/**
 * envio_acoes.php - Botões de um envio do Melhor Envio (usado na lista de Envios e no detalhe da venda).
 * Variáveis definidas antes do require:
 *   $en (array)          linha de ENVIO_MELHORENVIO
 *   $whats (string)      link do WhatsApp com o rastreio (vazio = sem celular ou sem rastreio)
 *   $incompleto (bool)   a compra parou no meio (mostra "Continuar")
 *   $voltarVenda (bool)  opcional: depois da ação, volta para o detalhe da venda
 */
$voltarVenda = $voltarVenda ?? false;
?>
<div class="acoes acoes-envio">
    <?php if ($en['URL_ETIQUETA'] && !in_array($en['STATUS'], [ENVIO_CANCELADO, ENVIO_EXPIRADO], true)): ?>
        <a href="<?= e($en['URL_ETIQUETA']) ?>" target="_blank" rel="noopener" class="botao botao-primario botao-pequeno"><?= icone('imprimir', 14) ?> Imprimir etiqueta</a>
    <?php endif; ?>

    <?php if ($whats !== '' && $en['STATUS'] !== ENVIO_CANCELADO): ?>
        <a href="envios.php?acao=whatsapp&amp;id=<?= (int) $en['ID'] ?>" target="_blank" rel="noopener" class="botao botao-whatsapp botao-pequeno"
           title="Abre o WhatsApp com a mensagem do rastreio pronta"><?= icone('whatsapp', 14) ?> Enviar rastreio</a>
    <?php elseif ($en['RASTREIO'] && $en['STATUS'] !== ENVIO_CANCELADO): ?>
        <span class="texto-suave texto-pequeno" title="Cadastre o celular ou WhatsApp da cliente">sem celular</span>
    <?php endif; ?>

    <form method="post" action="envios.php" class="form-inline">
        <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">
        <input type="hidden" name="id" value="<?= (int) $en['ID'] ?>">
        <?php if ($voltarVenda): ?>
            <input type="hidden" name="voltar" value="venda">
            <input type="hidden" name="venda" value="<?= (int) $en['CODIGO_VENDA'] ?>">
        <?php endif; ?>
        <?php if ($incompleto): ?>
            <button type="submit" name="acao" value="continuar" class="botao botao-primario botao-pequeno">Continuar</button>
        <?php elseif (in_array($en['STATUS'], [ENVIO_GERADO, ENVIO_POSTADO, ENVIO_NAO_ENTREGUE], true)): ?>
            <button type="submit" name="acao" value="atualizar_um" class="botao botao-secundario botao-pequeno" title="Perguntar ao Melhor Envio se já foi postado ou entregue">Atualizar</button>
        <?php endif; ?>
    </form>

    <?php if (envioPodeCancelar($en)): ?>
        <form method="post" action="envios.php" class="form-inline"
              data-confirmar="Cancelar este envio? A etiqueta deixa de valer<?= $en['STATUS'] === ENVIO_CARRINHO ? '' : ' e o Melhor Envio devolve o valor ao saldo' ?>.">
            <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">
            <input type="hidden" name="id" value="<?= (int) $en['ID'] ?>">
            <input type="hidden" name="acao" value="cancelar">
            <?php if ($voltarVenda): ?>
                <input type="hidden" name="voltar" value="venda">
                <input type="hidden" name="venda" value="<?= (int) $en['CODIGO_VENDA'] ?>">
            <?php endif; ?>
            <button type="submit" class="botao botao-perigo botao-pequeno">Cancelar</button>
        </form>
    <?php endif; ?>
</div>

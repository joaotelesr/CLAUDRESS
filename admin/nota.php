<?php
/**
 * nota.php - Cupom NÃO fiscal para impressora térmica (bobina de 80 mm), impresso pelo navegador.
 *   nota.php?venda=ID    nota da venda (itens, totais, pagamentos e parcelas do crediário)
 *   nota.php?parcela=ID  comprovante de pagamento de uma parcela do crediário (baixa)
 *   &auto=1              já abre a janela de impressão (e fecha a aba depois, quando foi aberta pelo sistema)
 * A página não usa o tema escuro: o cupom é sempre preto no branco. Dados da loja: funcoes/notas_funcoes.php.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/notas_funcoes.php';

$vendaId   = (int) ($_GET['venda'] ?? 0);
$parcelaId = (int) ($_GET['parcela'] ?? 0);
$auto      = !empty($_GET['auto']);

$nota = $baixa = null;
if ($vendaId > 0) {
    $nota = dadosNotaVenda($vendaId);
} elseif ($parcelaId > 0) {
    $baixa = dadosComprovanteBaixa($parcelaId);
}
if ($nota === null && $baixa === null) {
    definirMensagem('erro', $parcelaId > 0 ? 'Parcela não encontrada.' : 'Venda não encontrada.');
    redirecionar($parcelaId > 0 ? 'crediario.php' : 'vendas.php');
}
if ($baixa !== null && !$baixa['paga']) {
    definirMensagem('erro', 'Esta parcela não está paga: não há comprovante para imprimir.');
    redirecionar('crediario_baixa.php?id=' . $parcelaId);
}

$voltar = $nota !== null ? 'venda_detalhe.php?id=' . $vendaId : 'crediario_baixa.php?id=' . $parcelaId;
$titulo = $nota !== null ? 'Nota da venda #' . $vendaId : 'Comprovante parcela ' . (int) $baixa['parcela']['NUMERO'] . '/' . (int) $baixa['parcela']['TOTAL_PARCELAS'];

/** Linha "rótulo ........ valor" do cupom. */
function linhaCupom(string $rotulo, string $valor, string $classe = ''): string
{
    return '<div class="cupom-linha' . ($classe !== '' ? ' ' . $classe : '') . '"><span>' . e($rotulo) . '</span><span>' . e($valor) . '</span></div>';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?> · <?= e(NOME_LOJA) ?></title>
    <link rel="icon" href="../IMG/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" href="../IMG/logo-192.png">
    <link rel="apple-touch-icon" href="../IMG/apple-touch-icon.png">
    <link rel="stylesheet" href="../CSS/nota.css">
</head>
<body>

<div class="nota-barra" role="toolbar">
    <button type="button" class="nota-botao nota-botao-primario" id="nota-imprimir">Imprimir</button>
    <a href="<?= e($voltar) ?>" class="nota-botao" id="nota-fechar">Voltar</a>
    <small>Cupom de 80 mm. Na janela de impressão, escolha a impressora térmica e margens "Nenhuma".</small>
</div>

<main class="cupom">
    <header class="cupom-topo">
        <strong class="cupom-loja"><?= e(mb_strtoupper(NOME_LOJA)) ?></strong>
        <?php foreach (NOTA_LOJA_LINHAS as $linha): ?>
            <span><?= e($linha) ?></span>
        <?php endforeach; ?>
    </header>

    <div class="cupom-divisor"></div>

<?php if ($nota !== null): ?>
    <?php $v = $nota['venda']; ?>
    <p class="cupom-titulo"><?= e($nota['titulo']) ?></p>
    <p class="cupom-aviso"><?= e(NOTA_AVISO_FISCAL) ?></p>
    <?php if ($nota['cancelada']): ?>
        <p class="cupom-carimbo">VENDA CANCELADA</p>
    <?php endif; ?>

    <div class="cupom-divisor"></div>
    <?= linhaCupom('Venda nº', (string) $vendaId) ?>
    <?= linhaCupom('Data', formatarData($v['DATA']) . ' ' . formatarHora($v['HORA'])) ?>
    <?php if ($nota['cliente']): ?>
        <div class="cupom-bloco">
            <span>Cliente: <strong><?= e($nota['cliente']['nome']) ?></strong></span>
            <?php if ($nota['cliente']['cpf'] !== ''): ?><span>CPF: <?= e($nota['cliente']['cpf']) ?></span><?php endif; ?>
            <?php if ($nota['cliente']['telefone'] !== ''): ?><span>Tel.: <?= e($nota['cliente']['telefone']) ?></span><?php endif; ?>
            <?php if (!empty($nota['cliente']['endereco']) && !($nota['entrega'] && !$nota['entrega']['outro'])): ?>
                <span>Endereço:</span>
                <?php foreach ($nota['cliente']['endereco'] as $l): ?><span><?= e($l) ?></span><?php endforeach; ?>
            <?php endif; ?>
            <?php if ($nota['cliente']['obs'] !== ''): ?><span>Obs.: <?= e($nota['cliente']['obs']) ?></span><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($nota['vendedor'] !== ''): ?>
        <?= linhaCupom('Vendedor', $nota['vendedor']) ?>
    <?php endif; ?>
    <?php if ($nota['entrega']): ?>
        <div class="cupom-bloco">
            <span>Entrega<?= $nota['entrega']['servico'] !== '' ? ' (' . e($nota['entrega']['servico']) . ')' : '' ?>:</span>
            <?php foreach ($nota['entrega']['linhas'] as $l): ?><span><?= e($l) ?></span><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="cupom-divisor"></div>
    <div class="cupom-linha cupom-cabecalho-itens"><span>Produto (qtd x unitário)</span><span>Total</span></div>
    <?php foreach ($nota['itens'] as $i): ?>
        <?php
        $tam = trim((string) $i['TAMANHO']);
        $ref = trim((string) $i['REFERENCIA']);
        $extra = trim(($ref !== '' ? 'Ref. ' . $ref : '') . ($tam !== '' ? ($ref !== '' ? ' · ' : '') . 'Tam. ' . $tam : ''));
        ?>
        <div class="cupom-item">
            <span class="cupom-item-nome"><?= e(trim((string) $i['DESCRICAO'])) ?></span>
            <?php if ($extra !== ''): ?><span class="cupom-item-extra"><?= e($extra) ?></span><?php endif; ?>
            <div class="cupom-linha">
                <span><?= e(formatarQuantidade($i['QUANT'])) ?> x <?= e(formatarMoeda($i['PRECO_UNIT'])) ?></span>
                <span><?= e(formatarMoeda($i['PRECO_TOTAL'])) ?></span>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (empty($nota['itens'])): ?>
        <p class="cupom-centro">Sem itens registrados.</p>
    <?php endif; ?>

    <div class="cupom-divisor"></div>
    <?= linhaCupom('Peças', formatarQuantidade($v['NUM_PECAS'])) ?>
    <?= linhaCupom('Subtotal', formatarMoeda($v['VALOR'])) ?>
    <?php if ($nota['desconto'] > 0): ?>
        <?= linhaCupom('Desconto', '- ' . formatarMoeda($nota['desconto'])) ?>
    <?php endif; ?>
    <?php if ($nota['credito'] > 0): ?>
        <?= linhaCupom('Crédito da loja', '- ' . formatarMoeda($nota['credito'])) ?>
    <?php endif; ?>
    <?php if ($nota['frete_incluso']): ?>
        <?= linhaCupom('Frete', formatarMoeda($nota['frete'])) ?>
        <?= linhaCupom('TOTAL', formatarMoeda((float) $v['TOTAL'] + $nota['frete']), 'cupom-total') ?>
    <?php else: ?>
        <?= linhaCupom('TOTAL', formatarMoeda($v['TOTAL']), 'cupom-total') ?>
        <?php if ($nota['frete'] > 0): ?>
            <?= linhaCupom('Frete (à parte)', formatarMoeda($nota['frete'])) ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($nota['pagamentos'])): ?>
        <div class="cupom-divisor"></div>
        <p class="cupom-subtitulo">Pagamento</p>
        <?php foreach ($nota['pagamentos'] as $p): ?>
            <?= linhaCupom($p['rotulo'], formatarMoeda($p['valor'])) ?>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!empty($nota['parcelas'])): ?>
        <div class="cupom-divisor"></div>
        <p class="cupom-subtitulo">Crediário: parcelas</p>
        <?php foreach ($nota['parcelas'] as $p): ?>
            <?php
            $situacao = $p['STATUS'] === PARCELA_PAGA ? ' (paga)' : ($p['STATUS'] === PARCELA_ABERTA ? '' : ' (' . mb_strtolower($p['STATUS']) . ')');
            $valorParcela = $p['STATUS'] === PARCELA_ABERTA ? saldoParcela($p) : (float) $p['VALOR'];
            ?>
            <?= linhaCupom((int) $p['NUMERO'] . '/' . (int) $p['TOTAL_PARCELAS'] . ' venc. ' . formatarData($p['VENCIMENTO']) . $situacao, formatarMoeda($valorParcela)) ?>
        <?php endforeach; ?>
        <div class="cupom-assinatura">
            <span>Assinatura da cliente</span>
        </div>
    <?php endif; ?>

<?php else: ?>
    <?php $p = $baixa['parcela']; $vb = $baixa['venda']; ?>
    <p class="cupom-titulo">COMPROVANTE DE PAGAMENTO</p>
    <p class="cupom-titulo cupom-titulo-menor">CREDIÁRIO</p>
    <p class="cupom-aviso"><?= e(NOTA_AVISO_FISCAL) ?></p>

    <div class="cupom-divisor"></div>
    <?php if ($baixa['cliente']): ?>
        <div class="cupom-bloco">
            <span>Cliente: <strong><?= e($baixa['cliente']['nome']) ?></strong></span>
            <?php if ($baixa['cliente']['cpf'] !== ''): ?><span>CPF: <?= e($baixa['cliente']['cpf']) ?></span><?php endif; ?>
            <?php if ($baixa['cliente']['telefone'] !== ''): ?><span>Tel.: <?= e($baixa['cliente']['telefone']) ?></span><?php endif; ?>
            <?php if (!empty($baixa['cliente']['endereco'])): ?>
                <span>Endereço:</span>
                <?php foreach ($baixa['cliente']['endereco'] as $l): ?><span><?= e($l) ?></span><?php endforeach; ?>
            <?php endif; ?>
            <?php if ($baixa['cliente']['obs'] !== ''): ?><span>Obs.: <?= e($baixa['cliente']['obs']) ?></span><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (carneDeAcordo((int) $p['CODIGO_VENDA'])): ?>
        <?= linhaCupom('Acordo nº', (string) -(int) $p['CODIGO_VENDA']) ?>
    <?php else: ?>
        <?= linhaCupom('Venda nº', (int) $p['CODIGO_VENDA'] . ($vb ? ' de ' . formatarData($vb['DATA']) : '')) ?>
    <?php endif; ?>
    <?= linhaCupom('Parcela', (int) $p['NUMERO'] . '/' . (int) $p['TOTAL_PARCELAS']) ?>
    <?= linhaCupom('Vencimento', formatarData($p['VENCIMENTO'])) ?>
    <?= linhaCupom('Valor da parcela', formatarMoeda($baixa['devido'])) ?>

    <div class="cupom-divisor"></div>
    <?= linhaCupom('Pago em', formatarData($p['DATA_PAGAMENTO'])) ?>
    <?= linhaCupom('Forma', (string) $p['FORMA_RECEBIMENTO']) ?>
    <?= linhaCupom('VALOR PAGO', formatarMoeda($baixa['pago']), 'cupom-total') ?>
    <?php if ($baixa['ajuste'] !== ''): ?>
        <p class="cupom-obs"><?= e($baixa['ajuste']) ?></p>
    <?php endif; ?>
    <?php if (trim((string) $p['OBSERVACAO']) !== ''): ?>
        <p class="cupom-obs">Obs.: <?= e(trim((string) $p['OBSERVACAO'])) ?></p>
    <?php endif; ?>

    <div class="cupom-divisor"></div>
    <?php if (empty($baixa['restantes'])): ?>
        <p class="cupom-centro"><strong>CARNÊ QUITADO</strong></p>
    <?php else: ?>
        <p class="cupom-subtitulo">Parcelas em aberto</p>
        <?php foreach ($baixa['restantes'] as $r): ?>
            <?= linhaCupom((int) $r['NUMERO'] . '/' . (int) $r['TOTAL_PARCELAS'] . ' venc. ' . formatarData($r['VENCIMENTO']), formatarMoeda(saldoParcela($r))) ?>
        <?php endforeach; ?>
        <?= linhaCupom('Falta pagar', formatarMoeda($baixa['saldo']), 'cupom-total') ?>
    <?php endif; ?>

    <div class="cupom-assinatura">
        <span>Recebido por</span>
    </div>
<?php endif; ?>

    <div class="cupom-divisor"></div>
    <footer class="cupom-rodape">
        <?php if (NOTA_MENSAGEM_FINAL !== ''): ?><span><?= e(NOTA_MENSAGEM_FINAL) ?></span><?php endif; ?>
        <small>Impresso em <?= date('d/m/Y H:i') ?></small>
    </footer>
</main>

<script>
    /* Imprimir: abre a janela de impressão do navegador. Com &auto=1 já abre sozinha ao carregar. */
    (function () {
        var abertaPeloSistema = !!window.opener;
        var fechar = document.getElementById('nota-fechar');

        // Aberta numa aba/janela nova pelo sistema: "Fechar" fecha a aba em vez de voltar
        if (abertaPeloSistema) {
            fechar.textContent = 'Fechar';
            fechar.addEventListener('click', function (ev) { ev.preventDefault(); window.close(); });
        }

        document.getElementById('nota-imprimir').addEventListener('click', function () { window.print(); });

        <?php if ($auto): ?>
        window.addEventListener('load', function () {
            setTimeout(function () {
                window.print();
                if (abertaPeloSistema) { setTimeout(function () { window.close(); }, 300); }
            }, 250);
        });
        <?php endif; ?>
    })();
</script>
</body>
</html>

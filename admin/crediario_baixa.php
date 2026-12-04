<?php
/**
 * crediario_baixa.php - Detalhe da baixa de uma parcela do crediário, com o comprovante para imprimir.
 * Abre sozinho depois de "Dar baixa" na tela do crediário (?imprimir=1 pergunta se quer imprimir o comprovante).
 * Também é aberto pelo link "Ver comprovante" das parcelas pagas (crediario.php e venda_detalhe.php).
 * "Desfazer baixa" usa a mesma ação da tela do crediário.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/notas_funcoes.php';

$id    = (int) ($_GET['id'] ?? 0);
$baixa = dadosComprovanteBaixa($id);
if ($baixa === null) {
    definirMensagem('erro', 'Parcela não encontrada.');
    redirecionar('crediario.php');
}

$p       = $baixa['parcela'];
$venda   = $baixa['venda'];
$vendaId = (int) $p['CODIGO_VENDA'];
$rotuloBaixa  = 'Parcela ' . (int) $p['NUMERO'] . '/' . (int) $p['TOTAL_PARCELAS'] . ' do ' . rotuloCarne($vendaId);
$temVenda     = !carneDeAcordo($vendaId);

$urlNota            = urlNota('parcela', $id);
$perguntarImpressao = !empty($_GET['imprimir']) && $baixa['paga'];
$textoPergunta      = 'Baixa feita. Deseja imprimir o comprovante?';

$tituloPagina = 'Baixa do crediário';
$cssPagina    = ['cadastros.css', 'vendas.css', 'dashboard.css', 'crediario.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <p><?= e($rotuloBaixa) ?> <?= $baixa['paga'] ? '<span class="badge badge-sucesso">Paga</span>' : '<span class="badge">' . e($p['STATUS']) . '</span>' ?></p>
    <div class="acoes-condicao">
        <?php if ($baixa['paga']): ?>
            <a href="<?= e($urlNota . '&auto=1') ?>" class="botao botao-primario" data-nota><?= icone('imprimir', 16) ?> Imprimir comprovante</a>
        <?php endif; ?>
        <?php if ($temVenda): ?>
            <a href="venda_detalhe.php?id=<?= $vendaId ?>" class="botao botao-secundario">Ver a venda</a>
        <?php endif; ?>
        <a href="crediario.php?busca=<?= abs($vendaId) ?>&amp;situacao=todos#carne-<?= $vendaId ?>" class="botao botao-secundario">Voltar ao crediário</a>
    </div>
</div>

<?php if (!$baixa['paga']): ?>
    <div class="alerta alerta-aviso" role="status">
        Esta parcela não está paga<?= $p['STATUS'] === PARCELA_ABERTA ? ' (a baixa foi desfeita ou ainda não foi feita)' : '' ?>, então não há comprovante.
        <a href="crediario.php?busca=<?= abs($vendaId) ?>&amp;situacao=todos#carne-<?= $vendaId ?>">Dar baixa no crediário</a>
    </div>
<?php endif; ?>

<div class="venda-layout">
    <section class="cartao">
        <div class="cartao-titulo"><h2>Pagamento da parcela</h2></div>
        <dl class="lista-resumo">
            <div><dt>Cliente</dt><dd><?= $baixa['cliente'] ? e($baixa['cliente']['nome']) : 'Sem cadastro' ?></dd></div>
            <?php if ($temVenda): ?>
                <div><dt>Venda</dt><dd><a href="venda_detalhe.php?id=<?= $vendaId ?>">#<?= $vendaId ?></a><?= $venda ? ' de ' . formatarData($venda['DATA']) : '' ?></dd></div>
            <?php else: ?>
                <div><dt>Acordo</dt><dd>nº <?= -$vendaId ?> (sistema antigo)</dd></div>
            <?php endif; ?>
            <div><dt>Parcela</dt><dd><?= (int) $p['NUMERO'] ?>/<?= (int) $p['TOTAL_PARCELAS'] ?></dd></div>
            <div><dt>Vencimento</dt><dd><?= formatarData($p['VENCIMENTO']) ?></dd></div>
            <?php if ($baixa['paga']): ?>
                <div><dt>Valor da parcela</dt><dd><?= formatarMoeda($baixa['devido']) ?></dd></div>
                <div><dt>Pago em</dt><dd><?= formatarData($p['DATA_PAGAMENTO']) ?></dd></div>
                <div><dt>Forma</dt><dd><?= e($p['FORMA_RECEBIMENTO']) ?></dd></div>
                <div class="total"><dt>Valor pago</dt><dd><?= formatarMoeda($baixa['pago']) ?></dd></div>
                <?php if ($baixa['ajuste'] !== ''): ?>
                    <div><dt>Recálculo</dt><dd class="dd-texto"><?= e($baixa['ajuste']) ?></dd></div>
                <?php endif; ?>
                <?php if (trim((string) $p['OBSERVACAO']) !== ''): ?>
                    <div><dt>Observação</dt><dd class="dd-texto"><?= e($p['OBSERVACAO']) ?></dd></div>
                <?php endif; ?>
                <?php if ($p['BAIXADO_EM']): ?>
                    <div><dt>Baixa registrada</dt><dd><?= formatarData($p['BAIXADO_EM']) ?> às <?= e(substr((string) $p['BAIXADO_EM'], 11, 5)) ?></dd></div>
                <?php endif; ?>
            <?php else: ?>
                <div class="total"><dt>Valor</dt><dd><?= formatarMoeda($p['STATUS'] === PARCELA_ABERTA ? saldoParcela($p) : $p['VALOR']) ?></dd></div>
            <?php endif; ?>
        </dl>

        <?php if ($baixa['paga']): ?>
            <form method="post" action="crediario.php" class="form-inline acoes-baixa"
                  data-confirmar="Desfazer a baixa da parcela <?= (int) $p['NUMERO'] ?>/<?= (int) $p['TOTAL_PARCELAS'] ?> do <?= e(rotuloCarne($vendaId)) ?>? Ela volta a ficar em aberto.">
                <input type="hidden" name="acao" value="desfazer">
                <input type="hidden" name="id" value="<?= (int) $p['ID'] ?>">
                <input type="hidden" name="busca" value="<?= abs($vendaId) ?>">
                <input type="hidden" name="situacao" value="todos">
                <button type="submit" class="botao botao-secundario botao-pequeno">Desfazer baixa</button>
            </form>
        <?php endif; ?>
    </section>

    <aside class="coluna-pilha">
        <section class="cartao">
            <div class="cartao-titulo">
                <h2>Carnê do <?= e(rotuloCarne($vendaId)) ?></h2>
                <strong><?= $baixa['saldo'] > 0 ? 'Falta ' . formatarMoeda($baixa['saldo']) : 'Quitado' ?></strong>
            </div>
            <ul class="lista-recentes">
                <?php foreach ($baixa['carne'] as $c): ?>
                    <?php $atraso = diasDeAtraso($c); $estaParcela = (int) $c['ID'] === $id; ?>
                    <li class="<?= $atraso > 0 ? 'parcela-atrasada' : '' ?><?= $estaParcela ? ' parcela-destaque' : '' ?>">
                        <div>
                            <strong>Parcela <?= (int) $c['NUMERO'] ?>/<?= (int) $c['TOTAL_PARCELAS'] ?><?= $estaParcela ? ' (esta)' : '' ?></strong>
                            <small>
                                venc. <?= formatarData($c['VENCIMENTO']) ?> ·
                                <?php if ($c['STATUS'] === PARCELA_PAGA): ?>
                                    paga em <?= formatarData($c['DATA_PAGAMENTO']) ?> (<?= e($c['FORMA_RECEBIMENTO']) ?>)
                                    <?php if (!$estaParcela): ?>· <a href="crediario_baixa.php?id=<?= (int) $c['ID'] ?>">comprovante</a><?php endif; ?>
                                <?php elseif ($c['STATUS'] === PARCELA_ABATIDA): ?>
                                    abatida por devolução
                                <?php elseif ($c['STATUS'] === PARCELA_CANCELADA): ?>
                                    cancelada com a venda
                                <?php elseif ($atraso > 0): ?>
                                    atrasada há <?= $atraso ?> dia(s)
                                <?php else: ?>
                                    em aberto
                                <?php endif; ?>
                            </small>
                        </div>
                        <strong><?= formatarMoeda($c['STATUS'] === PARCELA_ABERTA ? saldoParcela($c) : ($c['STATUS'] === PARCELA_PAGA ? $c['VALOR_PAGO'] : $c['VALOR'])) ?></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    </aside>
</div>

<?php require __DIR__ . '/includes/impressao_nota.php'; ?>
<?php require __DIR__ . '/includes/rodape.php'; ?>

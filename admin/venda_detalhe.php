<?php
/**
 * venda_detalhe.php - Detalhe de uma venda: itens, pagamentos, parcelas do crediário, devoluções/trocas
 * e, se foi cancelada, os dados do cancelamento. Botão "Cancelar venda" abre a confirmação (venda_cancelar.php).
 * Botão "Imprimir nota" abre o cupom não fiscal (nota.php). Vindo da Nova venda (?imprimir=1), pergunta se quer imprimir.
 * Botão "Enviar pelo Melhor Envio" gera a etiqueta (Correios ou transportadora) (envio_etiqueta.php); o cartão "Envio" mostra
 * a etiqueta, o rastreio e o botão para mandar o rastreio no WhatsApp da cliente.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/cancelamento_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/notas_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/venda_vendedor_funcoes.php';

$id    = (int) ($_GET['id'] ?? 0);
$venda = buscarVenda($id);
if ($venda === null) {
    definirMensagem('erro', 'Venda não encontrada.');
    redirecionar('vendas.php');
}

$itens      = itensDaVenda($id);
$pagamentos = pagamentosDaVenda($id);
$devolucoes = devolucoesDaVenda($id);
$creditoUsado = creditoUsadoNaVenda($id);   // crédito na loja usado como pagamento (está dentro do desconto)
$parcelas   = parcelasDaVenda($id);   // vazio quando a venda não é no crediário
$realizada  = trim((string) $venda['STATUS_VENDA']) === STATUS_VENDA_FINALIZADA;
$cancelada  = trim((string) $venda['STATUS_VENDA']) === STATUS_VENDA_CANCELADA;
$cancelamento = $cancelada ? cancelamentoDaVenda($id) : null;   // vendas canceladas no sistema antigo não têm registro
$enviosVenda  = enviosDaVenda($id);                              // etiquetas do Melhor Envio (a mais nova primeiro)
$envioAtivo   = envioAtivoDaVenda($id);
// Vendedor da venda: dá para trocar em venda finalizada e em condição em aberto (venda_vendedor.php)
$vendedorAtual   = vendedorDaVenda($id);
$podeTrocarVend  = podeTrocarVendedor($venda);
$opcoesVendedor  = $podeTrocarVend ? opcoesVendedores($vendedorAtual) : [];
$nomeVendedorAtual = '';
foreach ($itens as $iv) {
    if ((int) $iv['CODIGO_VENDEDOR'] === $vendedorAtual && $iv['VENDEDOR']) { $nomeVendedorAtual = trim((string) $iv['VENDEDOR']); break; }
}

// Impressão da nota (cupom não fiscal). A Nova venda manda para cá com ?imprimir=1 logo depois de finalizar.
$urlNota            = urlNota('venda', $id);
$emCondicao         = trim((string) $venda['STATUS_VENDA']) === STATUS_CONDICAO;
$perguntarImpressao = !empty($_GET['imprimir']) && ($realizada || $emCondicao);
$textoPergunta      = $emCondicao ? 'Condição #' . $id . ' salva. O que deseja fazer?' : 'Venda #' . $id . ' finalizada. Deseja imprimir a nota?';
$botaoMsgJanela     = '';   // botão "Mandar mensagem" dentro da janela (só para condição)

// Botão "Mensagem" (WhatsApp com texto pronto) quando a venda tem cliente cadastrada
$botaoMsg = '';
if ((int) $venda['CODIGO_CLIENTE'] > 0) {
    $foneVenda = whatsappDoCliente((int) $venda['CODIGO_CLIENTE']);
    if ($emCondicao) {
        $modelosLive = modelosLive($itens, (float) $venda['TOTAL'], (float) ($venda['VALOR_FRETE'] ?? 0), (float) $venda['DESCONTO']);
        $modelosMsg  = modelosCondicao($itens, (float) $venda['TOTAL'], (string) (($venda['DATA_INICIO_CONDICAO'] ?? '') ?: $venda['DATA']));
        // na janela de quando acabou de salvar vem primeiro a mensagem da live; no botão do topo, o lembrete
        $botaoMsgJanela = botaoMensagem($foneVenda, (string) $venda['CLIENTE_NOME'], $modelosLive + $modelosMsg, false, 'Mandar mensagem');
        $modelosMsg     = array_slice($modelosMsg, 0, 1, true) + $modelosLive + $modelosMsg;
    } elseif ($realizada) {
        $totalMsg   = (float) $venda['TOTAL'] + (freteIncluidoNoPagamento($venda) ? (float) ($venda['VALOR_FRETE'] ?? 0) : 0);
        $modelosMsg = modelosVenda($id, $totalMsg, (string) $venda['DATA']);
    } else {
        $modelosMsg = modelosGerais();
    }
    $botaoMsg = botaoMensagem($foneVenda, (string) $venda['CLIENTE_NOME'], $modelosMsg, false);
}

$tituloPagina = 'Venda #' . $id;
$cssPagina    = ['cadastros.css', 'vendas.css', 'dashboard.css', 'crediario.css', 'envios.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <p>Venda #<?= $id ?> <?= badgeStatus($venda['STATUS_VENDA']) ?></p>
    <div class="acoes-condicao">
        <?php if (trim((string) $venda['STATUS_VENDA']) === STATUS_CONDICAO): ?>
            <a href="nova_venda.php?condicao=<?= $id ?>" class="botao botao-primario">Finalizar venda</a>
            <form method="post" action="condicoes.php" class="form-inline"
                  data-confirmar="Cancelar esta condição? As peças voltam ao estoque.">
                <input type="hidden" name="acao" value="cancelar">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="botao botao-perigo">Cancelar condição</button>
            </form>
            <a href="<?= e($urlNota . '&auto=1') ?>" class="botao botao-secundario" data-nota><?= icone('imprimir', 16) ?> Imprimir</a>
            <?= $botaoMsg ?>
            <a href="condicoes.php" class="botao botao-secundario">Voltar às condições</a>
        <?php else: ?>
            <a href="<?= e($urlNota . '&auto=1') ?>" class="botao botao-primario" data-nota><?= icone('imprimir', 16) ?> Imprimir nota</a>
            <?= $botaoMsg ?>
            <?php if ($realizada && $envioAtivo === null): ?>
                <a href="envio_etiqueta.php?venda=<?= $id ?>" class="botao botao-secundario"><?= icone('envio', 16) ?> Enviar pelo Melhor Envio</a>
            <?php endif; ?>
            <?php if ($realizada): ?>
                <a href="devolucoes.php?venda=<?= $id ?>" class="botao botao-secundario"><?= icone('conciliacao', 16) ?> Devolver / trocar</a>
                <a href="venda_cancelar.php?id=<?= $id ?>" class="botao botao-perigo">Cancelar venda</a>
            <?php endif; ?>
            <a href="vendas.php" class="botao botao-secundario">Voltar ao histórico</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($cancelada): ?>
    <div class="alerta alerta-erro aviso-cancelada" role="status">
        <strong>Venda cancelada<?= $cancelamento ? ' em ' . formatarData($cancelamento['DATA']) . ' às ' . e(substr((string) $cancelamento['DATA'], 11, 5)) : '' ?>.</strong>
        <?php if ($cancelamento): ?>
            Motivo: <?= e($cancelamento['MOTIVO']) ?><?= $cancelamento['OBSERVACAO'] ? ' (' . e($cancelamento['OBSERVACAO']) . ')' : '' ?>.
            As peças voltaram ao estoque e a venda não conta nos relatórios.
            <?php if ((float) $cancelamento['VALOR_PAGO'] > 0): ?>
                Valor que a cliente tinha pago: <?= formatarMoeda($cancelamento['VALOR_PAGO']) ?>, devolvido em: <?= e((string) $cancelamento['REEMBOLSO']) ?>.
            <?php endif; ?>
            <?php if ((float) $cancelamento['CREDITO_DEVOLVIDO'] > 0): ?>
                Crédito na loja devolvido ao saldo: <?= formatarMoeda($cancelamento['CREDITO_DEVOLVIDO']) ?>.
            <?php endif; ?>
            <?php if ((int) $cancelamento['PARCELAS_CANCELADAS'] > 0): ?>
                Parcelas do crediário canceladas: <?= (int) $cancelamento['PARCELAS_CANCELADAS'] ?> (<?= formatarMoeda($cancelamento['VALOR_PARCELAS']) ?>).
            <?php endif; ?>
        <?php else: ?>
            A venda não conta nos relatórios.
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="venda-layout">
    <section class="cartao">
        <div class="cartao-titulo"><h2>Itens</h2></div>
        <div class="tabela-container">
            <table class="tabela">
                <thead><tr><th>Produto</th><th>Tam.</th><th>Qtd.</th><th>Unitário</th><th class="texto-direita">Total</th></tr></thead>
                <tbody>
                    <?php foreach ($itens as $i): ?>
                        <tr>
                            <td class="celula-nome">
                                <strong><?= e(trim((string) $i['DESCRICAO'])) ?></strong>
                                <small><?= $i['VENDEDOR'] ? 'Vendedor: ' . e(trim($i['VENDEDOR'])) : '' ?></small>
                            </td>
                            <td><?= e(trim((string) $i['TAMANHO']) ?: '-') ?></td>
                            <td><?= e(formatarQuantidade($i['QUANT'])) ?></td>
                            <td><?= formatarMoeda($i['PRECO_UNIT']) ?></td>
                            <td class="texto-direita"><strong><?= formatarMoeda($i['PRECO_TOTAL']) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($itens)): ?>
                        <tr><td colspan="5" class="estado-vazio">Sem itens registrados.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <aside class="coluna-pilha">
        <section class="cartao">
            <div class="cartao-titulo"><h2>Resumo</h2></div>
            <dl class="lista-resumo">
                <div><dt>Data</dt><dd><?= formatarData($venda['DATA']) ?> <?= e(formatarHora($venda['HORA'])) ?></dd></div>
                <div><dt>Cliente</dt><dd><?= $venda['CLIENTE_NOME'] ? e(trim($venda['CLIENTE_NOME'])) : 'Sem cadastro' ?></dd></div>
                <div><dt>Peças</dt><dd><?= e(formatarQuantidade($venda['NUM_PECAS'])) ?></dd></div>
                <div><dt>Subtotal</dt><dd><?= formatarMoeda($venda['VALOR']) ?></dd></div>
                <?php if ($creditoUsado > 0): ?>
                    <div><dt>Desconto</dt><dd><?= formatarMoeda(max(0, (float) $venda['DESCONTO'] - $creditoUsado)) ?></dd></div>
                    <div><dt>Crédito da loja</dt><dd><?= formatarMoeda($creditoUsado) ?></dd></div>
                <?php else: ?>
                    <div><dt>Desconto</dt><dd><?= formatarMoeda($venda['DESCONTO']) ?></dd></div>
                <?php endif; ?>
                <?php $freteVenda = (float) ($venda['VALOR_FRETE'] ?? 0); $freteJunto = freteIncluidoNoPagamento($venda); ?>
                <?php if ($freteVenda > 0 && $freteJunto): ?>
                    <div><dt>Frete</dt><dd><?= formatarMoeda($freteVenda) ?></dd></div>
                    <div class="total"><dt>Total</dt><dd><?= formatarMoeda((float) $venda['TOTAL'] + $freteVenda) ?></dd></div>
                <?php else: ?>
                    <div class="total"><dt>Total</dt><dd><?= formatarMoeda($venda['TOTAL']) ?></dd></div>
                    <?php if ($freteVenda > 0): ?><div><dt>Frete (à parte)</dt><dd><?= formatarMoeda($freteVenda) ?></dd></div><?php endif; ?>
                <?php endif; ?>
            </dl>
            <?php if ($podeTrocarVend): ?>
                <form method="post" action="venda_vendedor.php" class="form-trocar-vendedor" style="margin-top:14px;padding-top:12px;border-top:1px solid var(--cor-borda)">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">
                    <div class="campo">
                        <label for="trocar-vendedor">Vendedor</label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <select id="trocar-vendedor" name="vendedor_id" required style="flex:1;min-width:0">
                                <?php if ($vendedorAtual <= 0): ?><option value="" selected>Selecione...</option><?php endif; ?>
                                <?php foreach ($opcoesVendedor as $ov): ?>
                                    <option value="<?= (int) $ov['CODIGO'] ?>" <?= (int) $ov['CODIGO'] === $vendedorAtual ? 'selected' : '' ?>><?= e($ov['NOME']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="botao botao-secundario botao-pequeno" id="trocar-vendedor-botao" disabled>Trocar</button>
                        </div>
                        <small class="texto-suave">Muda o vendedor de todas as peças desta <?= $emCondicao ? 'condição' : 'venda' ?>.</small>
                    </div>
                </form>
                <script>
                    (function () {
                        var s = document.getElementById('trocar-vendedor'), b = document.getElementById('trocar-vendedor-botao'), inicial = s.value;
                        s.addEventListener('change', function () { b.disabled = !s.value || s.value === inicial; });
                    })();
                </script>
            <?php elseif ($nomeVendedorAtual !== ''): ?>
                <p class="texto-suave" style="margin:10px 0 0">Vendedor: <?= e($nomeVendedorAtual) ?></p>
            <?php endif; ?>
        </section>

        <?php if (!empty($enviosVenda)): ?>
            <section class="cartao cartao-envio">
                <div class="cartao-titulo">
                    <h2>Envio</h2>
                    <a href="envios.php?busca=<?= $id ?>" class="botao botao-secundario botao-pequeno">Ver em Envios</a>
                </div>
                <ul class="lista-recentes">
                    <?php foreach ($enviosVenda as $en): ?>
                        <?php
                            $whats = linkWhatsappRastreio($en, whatsappDoCliente((int) $en['CODIGO_CLIENTE']), (string) $venda['CLIENTE_NOME']);
                            $incompleto = in_array($en['STATUS'], [ENVIO_CARRINHO, ENVIO_PAGO], true)
                                || ($en['STATUS'] === ENVIO_GERADO && empty($en['URL_ETIQUETA']));
                            $voltarVenda = true;
                        ?>
                        <li class="item-envio">
                            <div>
                                <strong><?= e(nomeServicoEnvio($en['SERVICO_NOME'])) ?> <?= badgeEnvio($en['STATUS']) ?></strong>
                                <small>
                                    <?= formatarData($en['DATA_CRIACAO']) ?> · <?= formatarMoeda($en['PRECO']) ?>
                                    <?= $en['PRAZO_DIAS'] ? ' · até ' . (int) $en['PRAZO_DIAS'] . ' dia(s) úteis' : '' ?>
                                    <?= $en['AMBIENTE'] === ME_AMBIENTE_TESTE ? ' · teste' : '' ?>
                                </small>
                                <?php if ($en['RASTREIO']): ?>
                                    <small>Rastreio: <a href="<?= e(urlRastreio($en['RASTREIO'])) ?>" target="_blank" rel="noopener" class="codigo-rastreio"><?= e($en['RASTREIO']) ?></a>
                                        <?= $en['WHATSAPP_ENVIADO'] ? ' · enviado no WhatsApp ' . formatarData($en['WHATSAPP_ENVIADO']) : '' ?></small>
                                <?php endif; ?>
                                <?php if ($en['ULTIMO_ERRO']): ?>
                                    <small class="erro-envio"><?= e($en['ULTIMO_ERRO']) ?></small>
                                <?php endif; ?>
                                <?php if (in_array($en['STATUS'], ENVIOS_ATIVOS, true)): ?>
                                    <?php require __DIR__ . '/includes/envio_acoes.php'; ?>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (!empty($parcelas)): ?>
            <section class="cartao">
                <div class="cartao-titulo">
                    <h2>Crediário</h2>
                    <?php if (!$cancelada): ?>
                        <a href="crediario.php?busca=<?= $id ?>&amp;situacao=todos" class="botao botao-secundario botao-pequeno">Dar baixa</a>
                    <?php endif; ?>
                </div>
                <ul class="lista-recentes">
                    <?php foreach ($parcelas as $p): ?>
                        <?php $atraso = diasDeAtraso($p); ?>
                        <li class="<?= $atraso > 0 ? 'parcela-atrasada' : '' ?>">
                            <div>
                                <strong>Parcela <?= (int) $p['NUMERO'] ?>/<?= (int) $p['TOTAL_PARCELAS'] ?></strong>
                                <small>
                                    venc. <?= formatarData($p['VENCIMENTO']) ?> ·
                                    <?php if ($p['STATUS'] === PARCELA_PAGA): ?>
                                        paga em <?= formatarData($p['DATA_PAGAMENTO']) ?> (<?= e($p['FORMA_RECEBIMENTO']) ?>)
                                        · <a href="crediario_baixa.php?id=<?= (int) $p['ID'] ?>">comprovante</a>
                                    <?php elseif ($p['STATUS'] === PARCELA_ABATIDA): ?>
                                        abatida por devolução
                                    <?php elseif ($p['STATUS'] === PARCELA_CANCELADA): ?>
                                        cancelada com a venda
                                    <?php elseif ($atraso > 0): ?>
                                        atrasada há <?= $atraso ?> dia(s)
                                    <?php else: ?>
                                        em aberto
                                    <?php endif; ?>
                                </small>
                            </div>
                            <strong><?= formatarMoeda($p['STATUS'] === PARCELA_ABERTA ? saldoParcela($p) : $p['VALOR']) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (!empty($devolucoes)): ?>
            <section class="cartao">
                <div class="cartao-titulo"><h2>Devoluções e trocas</h2></div>
                <ul class="lista-recentes">
                    <?php foreach ($devolucoes as $d): ?>
                        <li>
                            <div>
                                <strong><?= e(rotuloTipoDevolucao($d['TIPO'])) ?> #<?= (int) $d['ID'] ?></strong>
                                <small>
                                    <?= formatarData($d['DATA']) ?> · <?= e(formatarQuantidade($d['PECAS'])) ?> peça(s)
                                    <?php foreach ($d['ITENS'] as $p): ?>
                                        · <?= e(formatarQuantidade($p['QUANT'])) ?>× <?= e(trim((string) $p['DESCRICAO'])) ?>
                                    <?php endforeach; ?>
                                    <?php if ($d['TIPO'] === TIPO_TROCA && $d['CODIGO_VENDA_TROCA']): ?>
                                        · crédito usado na <a href="venda_detalhe.php?id=<?= (int) $d['CODIGO_VENDA_TROCA'] ?>">venda #<?= (int) $d['CODIGO_VENDA_TROCA'] ?></a>
                                    <?php elseif ($d['TIPO'] === TIPO_TROCA || $d['TIPO'] === TIPO_CREDITO): ?>
                                        · <?= e($d['REEMBOLSO'] === REEMBOLSO_ABATIDO_CREDIARIO ? 'abatido no crediário' : 'foi para o crédito na loja') ?>
                                    <?php else: ?>
                                        · reembolso: <?= e($d['REEMBOLSO'] ?: '-') ?>
                                    <?php endif; ?>
                                </small>
                            </div>
                            <strong><?= formatarMoeda($d['VALOR']) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <section class="cartao">
            <div class="cartao-titulo"><h2>Pagamentos</h2></div>
            <?php if (empty($pagamentos)): ?>
                <p class="estado-vazio">Sem pagamentos registrados.</p>
            <?php else: ?>
                <ul class="lista-recentes">
                    <?php foreach ($pagamentos as $p): ?>
                        <li>
                            <div>
                                <strong><?= e(rotuloFormaPagamento($p['TIPO_FORMA_PGTO'])) ?></strong>
                                <small><?= e(trim((string) $p['BANDEIRA'])) ?> <?= $p['DAT_VENC'] ? '· venc. ' . formatarData($p['DAT_VENC']) : '' ?></small>
                            </div>
                            <strong><?= formatarMoeda($p['VALOR']) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </aside>
</div>

<?php require __DIR__ . '/includes/impressao_nota.php'; ?>
<?php require __DIR__ . '/includes/rodape.php'; ?>

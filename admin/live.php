<?php
/**
 * live.php - Vendas e condições feitas na live, separadas pela data da live escolhida na Nova venda
 * (não pela data da nota). Filtro por dia ou por mês e por cliente; botão "Baixar Excel" com o que está filtrado:
 * A nome da cliente, B total se o vendedor for "Cliente Novo", C total se for "Cliente", D peças.
 * Em cada linha dá para mudar a data da live ou tirar a venda da live (marcada por engano).
 * Regras em funcoes/live_funcoes.php.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/vendas_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/live_funcoes.php';

garantirTabelaLive();

// Mudar a data da live de uma venda ou tirar da live (somente via POST)
if (ehPost()) {
    $id    = (int) ($_POST['id'] ?? 0);
    $volta = 'live.php' . (($_POST['volta'] ?? '') !== '' ? '?' . preg_replace('/[^A-Za-z0-9_=&%.+\-]/', '', (string) $_POST['volta']) : '');
    try {
        if (dataLiveDaVenda($id) === null) {
            definirMensagem('erro', 'Essa venda não está na live.');
        } elseif (($_POST['acao'] ?? '') === 'tirar') {
            desmarcarVendaLive($id);
            definirMensagem('sucesso', 'Venda #' . $id . ' tirada da live. Ela continua normal no histórico de vendas.');
        } elseif (($_POST['acao'] ?? '') === 'data') {
            [$data, $erro] = lerLiveDoPost(['live' => 1, 'live_data' => $_POST['live_data'] ?? '']);
            if ($erro !== null) {
                definirMensagem('erro', $erro);
            } else {
                marcarVendaLive($id, $data);
                definirMensagem('sucesso', 'Venda #' . $id . ' agora está na live de ' . formatarData($data) . '.');
            }
        }
    } catch (PDOException $ex) {
        definirMensagem('erro', 'Não foi possível alterar a live.' . (DB_MOSTRAR_ERROS ? ' ' . $ex->getMessage() : ''));
    }
    redirecionar($volta);
}

$f      = filtrosLive($_GET);
$linhas = listarVendasLive($f);

if (($_GET['exportar'] ?? '') === 'excel') {
    exportarLiveExcel($linhas, $f);
}

$totais  = totaisLive($linhas);
$atalhos = ultimasDatasLive(8);
$query   = http_build_query(array_filter(['dia' => $f['dia'], 'mes' => $f['dia'] === '' ? $f['mes'] : '', 'busca' => $f['busca']], fn($v) => $v !== ''));
if ($f['dia'] === '' && $f['mes'] === '') {
    $query = ltrim($query . '&mes=', '&');   // "todos os meses" precisa do mes= vazio
}
$urlExcel = 'live.php?' . ltrim($query . '&exportar=excel', '&');

// Agrupa por data da live (a lista já vem ordenada)
$porDia = [];
foreach ($linhas as $l) {
    $porDia[$l['DATA_LIVE']][] = $l;
}

$diasSemana   = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
$tituloPagina = 'Live';
$cssPagina    = ['cadastros.css', 'vendas.css', 'dashboard.css', 'live.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <div>
        <h2><?= e(descricaoFiltroLive($f)) ?><?= $f['busca'] !== '' ? ' · "' . e($f['busca']) . '"' : '' ?></h2>
        <p class="texto-suave">Separadas pela data da live marcada na Nova venda. Vendas finalizadas e condições em aberto; canceladas ficam fora.</p>
    </div>
    <?php if (!empty($linhas)): ?>
        <a href="<?= e($urlExcel) ?>" class="botao botao-primario"><?= icone('extrato', 18) ?> Baixar Excel</a>
    <?php endif; ?>
</div>

<div class="cartao">
    <?php if (!empty($atalhos)): ?>
        <div class="atalhos-live">
            <span class="texto-suave">Últimas lives:</span>
            <?php foreach ($atalhos as $a): ?>
                <?php $d = substr((string) $a['DATA_LIVE'], 0, 10); ?>
                <a href="live.php?dia=<?= e($d) ?>" class="botao botao-pequeno <?= $f['dia'] === $d ? 'botao-primario' : 'botao-secundario' ?>">
                    <?= e(formatarData($d)) ?> <small>(<?= (int) $a['QTD'] ?>)</small>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="get" class="barra-filtros">
        <div class="campo">
            <label for="dia">Dia da live</label>
            <input type="date" id="dia" name="dia" value="<?= e($f['dia']) ?>" onchange="if (this.value) { document.getElementById('mes').value = this.value.slice(0, 7); }">
        </div>
        <div class="campo">
            <label for="mes">Mês</label>
            <input type="month" id="mes" name="mes" value="<?= e($f['mes']) ?>" onchange="document.getElementById('dia').value = '';">
        </div>
        <div class="campo">
            <label for="busca">Cliente ou nº da venda</label>
            <input type="search" id="busca" name="busca" value="<?= e($f['busca']) ?>">
        </div>
        <div class="barra-filtros-botoes">
            <button type="submit" class="botao botao-primario"><?= icone('busca', 16) ?> Filtrar</button>
            <a href="live.php" class="botao botao-secundario">Mês atual</a>
            <a href="live.php?mes=" class="botao botao-secundario">Todas</a>
        </div>
    </form>

    <?php if (empty($linhas)): ?>
        <p class="estado-vazio">
            Nenhuma venda ou condição da live <?= $f['dia'] !== '' ? 'nesse dia' : ($f['mes'] !== '' ? 'nesse mês' : '') ?>.
            Na <a href="nova_venda.php">Nova venda</a>, marque "Venda da live" e escolha a data da live antes de finalizar ou deixar em condição.
        </p>
    <?php else: ?>
        <div class="grade-indicadores grade-live">
            <div class="indicador"><div>
                <span class="indicador-rotulo">Clientes · vendas · condições</span>
                <span class="indicador-valor"><?= (int) $totais['clientes'] ?> · <?= (int) $totais['vendas'] ?> · <?= (int) $totais['condicoes'] ?></span>
            </div></div>
            <div class="indicador"><div>
                <span class="indicador-rotulo">Cliente Novo (coluna B)</span>
                <span class="indicador-valor"><?= formatarMoeda($totais['novo']) ?></span>
            </div></div>
            <div class="indicador"><div>
                <span class="indicador-rotulo">Cliente (coluna C)</span>
                <span class="indicador-valor"><?= formatarMoeda($totais['cliente']) ?></span>
            </div></div>
            <div class="indicador"><div>
                <span class="indicador-rotulo">Peças (coluna D)</span>
                <span class="indicador-valor"><?= e(formatarQuantidade($totais['pecas'])) ?></span>
            </div></div>
        </div>
        <?php if ($totais['outro'] > 0): ?>
            <p class="alerta alerta-aviso aviso-live">
                <?= formatarMoeda($totais['outro']) ?> foram vendidos por outro vendedor (nem "Cliente Novo" nem "Cliente").
                No Excel esses valores vão para a coluna E, "Outro vendedor".
            </p>
        <?php endif; ?>

        <div class="tabela-container">
            <table class="tabela tabela-live">
                <thead>
                    <tr>
                        <th>Nº</th><th>Cliente</th><th>Tipo</th><th>Vendedor</th>
                        <th class="texto-direita">Cliente Novo</th><th class="texto-direita">Cliente</th>
                        <th class="texto-direita">Peças</th><th>Nota</th><th></th>
                    </tr>
                </thead>
                <?php foreach ($porDia as $dia => $doDia): ?>
                    <?php $tDia = totaisLive($doDia); ?>
                    <tbody>
                        <tr class="linha-dia-live">
                            <th colspan="4">
                                Live de <?= e(formatarData($dia)) ?>
                                <small><?= e($diasSemana[(int) date('w', strtotime($dia))]) ?> · <?= count($doDia) ?> venda(s)/condição(ões)</small>
                            </th>
                            <th class="texto-direita"><?= formatarMoeda($tDia['novo']) ?></th>
                            <th class="texto-direita"><?= formatarMoeda($tDia['cliente']) ?></th>
                            <th class="texto-direita"><?= e(formatarQuantidade($tDia['pecas'])) ?></th>
                            <th colspan="2"><?php if ($f['dia'] !== $dia): ?><a href="live.php?dia=<?= e($dia) ?>">só este dia</a><?php endif; ?></th>
                        </tr>
                        <?php foreach ($doDia as $l): ?>
                            <?php $cond = $l['STATUS_VENDA'] === 'Condicao'; ?>
                            <tr>
                                <td><a href="venda_detalhe.php?id=<?= (int) $l['CODIGO_VENDA'] ?>">#<?= (int) $l['CODIGO_VENDA'] ?></a></td>
                                <td class="celula-nome"><strong><?= e($l['CLIENTE_NOME']) ?></strong></td>
                                <td><span class="badge <?= $cond ? 'badge-aviso' : 'badge-sucesso' ?>"><?= $cond ? 'Condição' : 'Venda' ?></span></td>
                                <td><?= e($l['VENDEDOR_NOME'] !== '' ? $l['VENDEDOR_NOME'] : '—') ?></td>
                                <td class="texto-direita"><?= $l['GRUPO'] === 'novo' ? formatarMoeda($l['TOTAL']) : '' ?></td>
                                <td class="texto-direita"><?= $l['GRUPO'] === 'cliente' ? formatarMoeda($l['TOTAL']) : '' ?></td>
                                <td class="texto-direita"><?= e(formatarQuantidade($l['NUM_PECAS'])) ?></td>
                                <td><?= e(formatarData($l['DATA'])) ?></td>
                                <td>
                                    <details class="alterar-live">
                                        <summary>Alterar</summary>
                                        <div class="alterar-live-painel">
                                            <form method="post" class="alterar-live-form">
                                                <input type="hidden" name="id" value="<?= (int) $l['CODIGO_VENDA'] ?>">
                                                <input type="hidden" name="volta" value="<?= e($query) ?>">
                                                <label>Data da live
                                                    <input type="date" name="live_data" value="<?= e($l['DATA_LIVE']) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                                                </label>
                                                <button type="submit" name="acao" value="data" class="botao botao-primario botao-pequeno">Salvar data</button>
                                            </form>
                                            <form method="post" onsubmit="return confirm('Tirar a venda #<?= (int) $l['CODIGO_VENDA'] ?> da live? Ela continua normal no histórico de vendas.');">
                                                <input type="hidden" name="id" value="<?= (int) $l['CODIGO_VENDA'] ?>">
                                                <input type="hidden" name="volta" value="<?= e($query) ?>">
                                                <button type="submit" name="acao" value="tirar" class="botao botao-secundario botao-pequeno">Tirar da live</button>
                                            </form>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                            <?php if ($l['GRUPO'] === 'outro'): ?>
                                <tr class="linha-outro-live"><td></td><td colspan="8"><small>Outro vendedor: <?= formatarMoeda($l['TOTAL']) ?> (coluna E do Excel)</small></td></tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <tfoot>
                    <tr>
                        <th colspan="4">Total</th>
                        <th class="texto-direita"><?= formatarMoeda($totais['novo']) ?></th>
                        <th class="texto-direita"><?= formatarMoeda($totais['cliente']) ?></th>
                        <th class="texto-direita"><?= e(formatarQuantidade($totais['pecas'])) ?></th>
                        <th colspan="2"></th>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="texto-suave dica-live">Valores com o frete (produtos menos desconto, mais o frete). O Excel sai com uma linha por venda/condição, na ordem desta lista.</p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/rodape.php'; ?>

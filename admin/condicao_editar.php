<?php
/**
 * condicao_editar.php?id=N - Editar uma condição em aberto: adicionar outras peças (saem do estoque na hora),
 * mudar quantidades ou tirar peças (voltam ao estoque) e ajustar desconto e frete.
 * Regras em funcoes/condicao_editar_funcoes.php. A busca de peças usa buscar.php?tipo=pecas (a mesma da Nova venda).
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/condicao_editar_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/venda_vendedor_funcoes.php';

$id   = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$cond = $id > 0 ? buscarCondicao($id) : null;
if ($cond === null) {
    definirMensagem('erro', 'Condição não encontrada ou já encerrada (finalizada ou cancelada).');
    redirecionar('condicoes.php');
}

$erros  = [];
$estado = estadoEdicaoCondicao($cond);
$vendedorAtual   = vendedorDaVenda($id);
$vendedorEscolha = ehPost() ? (int) ($_POST['vendedor_id'] ?? 0) : $vendedorAtual;
$opcoesVendedor  = opcoesVendedores($vendedorAtual);

if (ehPost()) {
    $r      = prepararEdicaoCondicao($cond, $_POST);
    $erros  = $r['erros'];
    $estado = $r['estado'];
    if (!in_array($vendedorEscolha, array_map(fn($v) => (int) $v['CODIGO'], $opcoesVendedor), true)) {
        $erros[] = 'Selecione o vendedor.';
    }
    if (empty($erros)) {
        try {
            $res = salvarEdicaoCondicao($id, $r['dados']);
            $partes = [];
            if ($vendedorEscolha !== $vendedorAtual) {
                $partes[] = 'vendedor trocado para ' . trocarVendedorVenda($id, $vendedorEscolha);
            }
            if ($res['adicionadas'] > 0) {
                $partes[] = $res['adicionadas'] . ' peça(s) a mais saíram do estoque';
            }
            if ($res['devolvidas'] > 0) {
                $partes[] = $res['devolvidas'] . ' peça(s) voltaram ao estoque';
            }
            definirMensagem('sucesso', 'Condição #' . $id . ' atualizada' . ($partes ? ': ' . implode(' e ', $partes) : '') . '.');
            redirecionar('condicoes.php');
        } catch (RuntimeException $ex) {
            $erros[] = $ex->getMessage();
        } catch (PDOException $ex) {
            $erros[] = 'Não foi possível salvar a condição. Nada foi alterado.' . (DB_MOSTRAR_ERROS ? ' ' . $ex->getMessage() : '');
        }
    }
}

$nomeCliente  = $cond['CLIENTE_NOME'] ? trim((string) $cond['CLIENTE_NOME']) : 'Sem cadastro';
$inicio       = $cond['DATA_INICIO_CONDICAO'] ?: $cond['DATA'];
$tituloPagina = 'Editar condição #' . $id;
$cssPagina    = ['cadastros.css', 'vendas.css', 'condicao_editar.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<?php if (!empty($erros)): ?>
    <div class="alerta alerta-erro" role="alert">
        <ul class="lista-erros">
            <?php foreach ($erros as $m): ?><li><?= e($m) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="cabecalho-pagina">
    <p>
        Condição <strong>#<?= $id ?></strong> de <strong><?= e($nomeCliente) ?></strong> · desde <?= formatarData($inicio) ?>.
        Peças novas saem do estoque ao salvar; peças tiradas voltam ao estoque.
    </p>
    <a href="condicoes.php" class="botao botao-secundario">Voltar às condições</a>
</div>

<form method="post" id="form-condicao" autocomplete="off">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="venda-layout">

        <div class="coluna-pilha">
            <section class="cartao">
                <div class="cartao-titulo"><h2>Adicionar peças</h2></div>
                <div class="busca-pecas">
                    <div class="busca-pecas-campos busca-pecas-campos-2">
                        <div class="campo">
                            <label for="busca-nome">Nome</label>
                            <input type="search" id="busca-nome" placeholder="Ex.: vestido azul" maxlength="80">
                        </div>
                        <div class="campo">
                            <label for="busca-codigo">Código</label>
                            <input type="search" id="busca-codigo" placeholder="Código ou referência" title="Código da peça, referência ou código de barras" maxlength="40">
                        </div>
                    </div>
                    <div class="busca-pecas-rodape">
                        <small class="texto-suave" id="busca-info">Digite o nome ou o código da peça. Só aparecem peças com estoque.</small>
                    </div>
                    <div class="busca-pecas-resultados" id="busca-resultados" hidden>
                        <table class="tabela tabela-pecas">
                            <thead><tr><th>Peça</th><th>Fornecedor</th><th class="texto-direita">Preço</th><th class="texto-direita">Estoque</th><th></th></tr></thead>
                            <tbody id="busca-lista"></tbody>
                        </table>
                        <button type="button" class="botao botao-secundario botao-pequeno botao-mais" id="busca-mais" hidden>Mostrar mais peças</button>
                    </div>
                </div>
            </section>

            <section class="cartao">
                <div class="cartao-titulo"><h2>Peças da condição</h2></div>
                <div class="tabela-container itens-rolagem">
                    <table class="tabela">
                        <thead><tr><th>Peça</th><th>Preço</th><th>Qtd.</th><th class="texto-direita">Subtotal</th><th></th></tr></thead>
                        <tbody id="itens"></tbody>
                    </table>
                </div>
                <p class="estado-vazio" id="itens-vazio" hidden>Nenhuma peça. A condição precisa ter ao menos uma peça.</p>
            </section>
        </div>

        <aside class="coluna-pilha">
            <section class="cartao">
                <div class="cartao-titulo"><h2>Resumo</h2></div>
                <div class="formulario-grade">
                    <div class="campo campo-largo">
                        <label for="vendedor_id">Vendedor *</label>
                        <select id="vendedor_id" name="vendedor_id" required>
                            <option value="" <?= $vendedorEscolha > 0 ? '' : 'selected' ?>>Selecione...</option>
                            <?php foreach ($opcoesVendedor as $ov): ?>
                                <option value="<?= (int) $ov['CODIGO'] ?>" <?= (int) $ov['CODIGO'] === $vendedorEscolha ? 'selected' : '' ?>><?= e($ov['NOME']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="campo">
                        <label for="desconto">Desconto (R$)</label>
                        <input type="text" id="desconto" name="desconto" inputmode="decimal" value="<?= e(number_format((float) $estado['desconto'], 2, ',', '')) ?>">
                    </div>
                    <div class="campo">
                        <label for="frete">Frete (R$)</label>
                        <input type="text" id="frete" name="frete" inputmode="decimal" value="<?= e(number_format((float) $estado['frete'], 2, ',', '')) ?>">
                    </div>
                </div>
                <dl class="lista-resumo">
                    <div><dt>Peças</dt><dd id="r-pecas">0</dd></div>
                    <div><dt>Subtotal</dt><dd id="r-subtotal">R$ 0,00</dd></div>
                    <div><dt>Desconto</dt><dd id="r-desconto">R$ 0,00</dd></div>
                    <div><dt>Frete</dt><dd id="r-frete">R$ 0,00</dd></div>
                    <div class="total"><dt>Total a pagar</dt><dd id="r-total">R$ 0,00</dd></div>
                </dl>
                <p class="texto-suave resumo-mudancas" id="r-mudancas"></p>
                <button type="submit" class="botao botao-primario botao-bloco" id="salvar">Salvar condição</button>
                <a href="condicoes.php" class="botao botao-secundario botao-bloco">Cancelar edição</a>
            </section>
        </aside>
    </div>
</form>

<script>window.CONDICAO_EDITAR = <?= json_encode(['itens' => $estado['itens']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="../JS/condicao_editar.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/condicao_editar.js') ?>"></script>
<?php require __DIR__ . '/includes/rodape.php'; ?>

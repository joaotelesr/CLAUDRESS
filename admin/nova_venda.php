<?php
/**
 * nova_venda.php - Registro de venda (VENDAS + ITENS_VENDA + FORMA_PAGAMENTO_VENDA + baixa de estoque)
 * O navegador só envia ids e quantidades; preços e estoque são sempre relidos do banco.
 * Botão "Condição": grava as peças separadas para a cliente, sem pagamento (ver condicoes.php).
 * nova_venda.php?condicao=ID abre a tela preenchida com uma condição, para receber o pagamento.
 * nova_venda.php?troca=ID abre a tela com a cliente da troca e o crédito pronto para usar (ver devolucoes.php).
 * nova_venda.php?cliente=ID abre a tela já com a cliente escolhida.
 * Crédito na loja: quando a cliente tem saldo, aparece "Pagar com crédito da loja" no quadro de pagamento.
 * Forma "Crediário": escolhe nº de parcelas e 1º vencimento; as parcelas aparecem em crediario.php para dar baixa.
 * Abaixo do campo Frete: fretes cobrados nas compras anteriores da cliente, com o valor de cada compra
 * (buscar.php?tipo=fretes), para servir de referência ao digitar o frete. "Usar" põe o valor no campo.
 * Quadro "Entrega": "Não envia", "Só calcular o frete" ou "Calcular e gerar etiqueta". Nos dois últimos: endereço do
 * cadastro ou outro endereço (pergunta se atualiza o cadastro), peso e medidas do pacote, e o frete calculado no Melhor
 * Envio (Correios e transportadoras, frete_cotar.php) vai para o campo Frete. Serviço, pacote e endereço ficam guardados
 * para a tela da etiqueta (envio_etiqueta.php). "Calcular e gerar etiqueta" abre a tela da etiqueta depois de finalizar;
 * na Condição a etiqueta NUNCA é gerada (o frete fica só como cálculo).
 * Quadro "Venda da live": marcado, pede a data da live; a venda ou condição aparece na tela Live (live.php)
 * nessa data. Ao finalizar uma condição da live, a venda nova já vem marcada com a mesma data.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/vendas_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';
require_once RAIZ_PROJETO . '/funcoes/live_funcoes.php';

garantirTabelasCrediario();   // cria a tabela de parcelas na primeira vez (fora da transação da venda)
garantirTabelasDevolucao();   // e a do crédito na loja
garantirVendedoresPadrao();   // vendedores "Cliente Novo" e "Cliente"
garantirTabelaLive();         // marcação "Venda da live" (LIVE_VENDA)

$erros  = [];
$estado = [
    'cliente' => null, 'vendedor_id' => 0, 'itens' => [],   // vendedor começa sem nenhum escolhido
    'pagamentos' => [], 'desconto' => 0, 'frete' => 0, 'condicao_id' => null,
    'credito_usar' => 0, 'troca_id' => null,
];

// Abrir já com a cliente escolhida (ex.: botão "Usar crédito" da tela de devoluções)
if (!ehPost() && (int) ($_GET['cliente'] ?? 0) > 0) {
    $estado = estadoComCliente((int) $_GET['cliente']) ?? $estado;
}

// Finalizar uma condição: abre a tela já com a cliente e as peças separadas
if (!ehPost() && (int) ($_GET['condicao'] ?? 0) > 0) {
    $estadoCondicao = estadoDaCondicao((int) $_GET['condicao']);
    if ($estadoCondicao === null) {
        definirMensagem('erro', 'Condição não encontrada ou já encerrada.');
        redirecionar('condicoes.php');
    }
    $estado = $estadoCondicao;
    $liveCondicao = dataLiveDaVenda((int) $_GET['condicao']);   // condição da live: a venda continua da live
}

// Troca: abre a tela com a cliente e o crédito da troca pronto para usar
if (!ehPost() && (int) ($_GET['troca'] ?? 0) > 0) {
    $estadoTroca = estadoDaTroca((int) $_GET['troca']);
    if ($estadoTroca === null) {
        definirMensagem('erro', 'A cliente não tem mais crédito na loja para esta troca (já foi usado) ou a troca não existe.');
        redirecionar('devolucoes.php');
    }
    $estado = $estadoTroca;
}

// Quadro Entrega: '' = não envia, 'calcular' = só calcula o frete, 'etiqueta' = calcula e gera a etiqueta ao finalizar
$freteModo   = in_array($_POST['frete_modo'] ?? '', ['calcular', 'etiqueta'], true) ? $_POST['frete_modo'] : '';
$freteLigado = $freteModo !== '';

if (ehPost()) {
    $r      = prepararNovaVenda($_POST);
    $erros  = $r['erros'];
    $estado = $r['estado'];

    // Entrega em outro endereço: confere antes de gravar a venda
    $outroEndereco = null;
    if ($freteLigado && ($_POST['entrega_tipo'] ?? '') === 'outro' && ($_POST['acao'] ?? '') !== 'condicao') {
        [$outroEndereco, $errosEntrega] = lerEnderecoEntrega($_POST);
        $erros = array_merge($erros, $errosEntrega);
    }

    // Venda da live: data obrigatória quando a caixa está marcada
    [$liveData, $erroLive] = lerLiveDoPost($_POST);
    if ($erroLive !== null) {
        $erros[] = $erroLive;
    }
    $r['venda']['live_data'] = $liveData;

    if (empty($erros)) {
        try {
            $codigo = registrarVenda($r['venda']);
            if ($r['venda']['status'] === STATUS_CONDICAO) {
                definirMensagem('sucesso', 'Condição #' . $codigo . ' gravada para ' . $r['estado']['cliente']['nome'] . '. As peças ficaram reservadas.'
                    . ($liveData !== null ? ' Está na live de ' . formatarData($liveData) . '.' : ''));
                redirecionar('venda_detalhe.php?id=' . $codigo . '&imprimir=1');   // janela: imprimir nota e/ou mandar mensagem
            }
            // A partir daqui é venda (a Condição já saiu acima): só venda pode gerar etiqueta
            if ($freteLigado) {
                try {
                    salvarFreteEscolhido((int) $codigo, $_POST);   // a etiqueta já abre com este serviço e pacote
                    if ($outroEndereco !== null) {
                        salvarEntregaVenda((int) $codigo, $outroEndereco);   // a etiqueta vai para este endereço
                        if (($_POST['entrega_atualizar'] ?? '') === 'sim') {
                            atualizarEnderecoCliente((int) $r['venda']['cliente_id'], $outroEndereco);
                        }
                    }
                } catch (Throwable $ex) {
                    // a venda já foi gravada; sem isso a tela da etiqueta só não vem preenchida
                }
            }
            $msg = 'Venda #' . $codigo . ' registrada com sucesso.';
            if ($liveData !== null) {
                $msg .= ' Está na live de ' . formatarData($liveData) . '.';
            }
            if ($r['venda']['condicao_id']) {
                $msg .= ' A condição #' . $r['venda']['condicao_id'] . ' foi encerrada.';
            }
            if ($r['venda']['credito_cent'] > 0) {
                $msg .= ' Crédito da loja usado: ' . formatarMoeda($r['venda']['credito_cent'] / 100)
                      . ' (saldo restante: ' . formatarMoeda(saldoCredito((int) $r['venda']['cliente_id'])) . ').';
            }
            foreach ($r['venda']['pagamentos'] as $pg) {
                if (!empty($pg['parcelas'])) {
                    $msg .= ' Crediário: ' . count($pg['parcelas']) . ' parcela(s), 1º vencimento em '
                          . formatarData($pg['parcelas'][0]['vencimento']) . '.';
                }
            }
            definirMensagem('sucesso', $msg);
            if ($freteModo === 'etiqueta') {
                redirecionar('envio_etiqueta.php?venda=' . $codigo . '&da_venda=1');   // gera a etiqueta; depois volta ao detalhe (nota)
            }
            redirecionar('venda_detalhe.php?id=' . $codigo . '&imprimir=1');   // o detalhe pergunta se quer imprimir a nota
        } catch (RuntimeException $ex) {
            $erros[] = $ex->getMessage();
        } catch (PDOException $ex) {
            $erros[] = 'Não foi possível gravar a venda.' . (DB_MOSTRAR_ERROS ? ' ' . $ex->getMessage() : '');
        }
    }
}

$formas    = formasNovaVenda();
$vendedores   = listarVendedores();
$fornecedores = array_map(fn ($f) => ['id' => (int) $f['CODIGO'], 'nome' => trim((string) $f['NOME'])], listarFornecedores());   // sugestões do campo "Fornecedor" da busca de peças

$config = [
    'formas' => array_values($formas),
    'estado' => $estado,
    'crediario' => [
        'max'     => CREDIARIO_MAX_PARCELAS,
        'primeiro' => primeiroVencimentoPadrao(),
        'min'     => date('Y-m-d'),
        'limite'  => date('Y-m-d', strtotime('+' . CREDIARIO_MAX_DIAS_1VENC . ' days')),
    ],
];

// Entrega pelo Melhor Envio: pacotes padrão, se dá para cotar e o que já foi preenchido (página voltou com erro)
$configEnvio = configMelhorEnvio();
$freteVenda  = [
    'pacotes'     => pacotesPadrao($configEnvio),
    'configurado' => empty(pendenciasCotacao($configEnvio)),
    'modo'        => $freteModo,
    'entrega_tipo' => ($_POST['entrega_tipo'] ?? '') === 'outro' ? 'outro' : 'cadastro',
    'entrega_atualizar' => in_array($_POST['entrega_atualizar'] ?? '', ['sim', 'nao'], true) ? $_POST['entrega_atualizar'] : '',
    'entrega'     => lerEnderecoEntrega($_POST)[0],
    'escolhido'   => [
        'servico' => (int) ($_POST['frete_servico'] ?? 0), 'peso' => (string) ($_POST['frete_peso'] ?? ''),
        'altura' => (string) ($_POST['frete_altura'] ?? ''), 'largura' => (string) ($_POST['frete_largura'] ?? ''),
        'comprimento' => (string) ($_POST['frete_comprimento'] ?? ''),
    ],
];

// Quadro "Venda da live": repete o que veio no formulário (página voltou com erro) ou a live da condição
$liveMarcada = ehPost() ? !empty($_POST['live']) : !empty($liveCondicao);
$liveDataTela = ehPost() ? dataValida((string) ($_POST['live_data'] ?? '')) : (string) ($liveCondicao ?? '');

$emCondicao   = !empty($estado['condicao_id']);
$emTroca      = !empty($estado['troca_id']);
$tituloPagina = $emCondicao ? 'Finalizar condição #' . (int) $estado['condicao_id'] : ($emTroca ? 'Troca #' . (int) $estado['troca_id'] . ': peças novas' : 'Nova venda');
$valorCredito = (float) ($estado['credito_usar'] ?? 0);
$cssPagina    = ['cadastros.css', 'vendas.css', 'crediario.css', 'envios.css', 'live.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<?php if (!empty($erros)): ?>
    <div class="alerta alerta-erro" role="alert">
        <ul class="lista-erros">
            <?php foreach ($erros as $m): ?><li><?= e($m) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($emCondicao): ?>
    <div class="alerta alerta-aviso">
        Recebendo o pagamento da condição #<?= (int) $estado['condicao_id'] ?>. Tire da lista as peças que a cliente devolveu:
        elas voltam ao estoque quando a venda for finalizada.
        <a href="condicoes.php">Voltar às condições</a>
    </div>
<?php endif; ?>

<?php if ($emTroca): ?>
    <div class="alerta alerta-aviso">
        Troca #<?= (int) $estado['troca_id'] ?>: <strong><?= formatarMoeda($valorCredito) ?></strong> de crédito já está em
        "Pagar com crédito da loja". Adicione as peças novas: se custarem mais, a cliente paga só a diferença;
        se custarem o mesmo, a venda fecha sem pagamento; se custarem menos, a sobra continua como crédito para a próxima compra.
        <a href="devolucoes.php">Voltar às devoluções</a>
    </div>
<?php endif; ?>

<form method="post" id="form-venda" autocomplete="off">
    <?php if ($emCondicao): ?><input type="hidden" name="condicao_id" value="<?= (int) $estado['condicao_id'] ?>"><?php endif; ?>
    <div class="venda-layout">

        <div class="coluna-pilha">
            <section class="cartao">
                <div class="cartao-titulo"><h2>Cliente e vendedor</h2></div>
                <div class="formulario-grade">
                    <div class="campo campo-largo campo-busca">
                        <label for="cliente-busca">Cliente *</label>
                        <input type="hidden" name="cliente_id" id="cliente-id" value="">
                        <input type="search" id="cliente-busca" placeholder="Digite o nome ou CPF...">
                        <ul class="sugestoes" id="cliente-sugestoes" hidden></ul>
                        <button type="button" class="botao botao-secundario botao-pequeno" id="editar-cliente" hidden
                                style="margin-top:6px;align-self:flex-start" title="Abre o cadastro da cliente numa janela, sem sair da venda">Editar dados da cliente</button>
                    </div>
                    <div class="campo">
                        <label for="vendedor_id">Vendedor *</label>
                        <select id="vendedor_id" name="vendedor_id" required>
                            <option value="" <?= (int) $estado['vendedor_id'] > 0 ? '' : 'selected' ?>>Selecione...</option>
                            <?php foreach ($vendedores as $v): ?>
                                <option value="<?= (int) $v['CODIGO'] ?>" <?= (int) $v['CODIGO'] === (int) $estado['vendedor_id'] ? 'selected' : '' ?>><?= e($v['NOME']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Venda da live: a venda/condição vai para a tela Live na data escolhida (não na data da nota) -->
                <div class="bloco-live<?= $liveMarcada ? ' ativo' : '' ?>" id="bloco-live">
                    <label class="linha-check">
                        <input type="checkbox" name="live" id="live" value="1" <?= $liveMarcada ? 'checked' : '' ?>>
                        Venda da live
                    </label>
                    <div class="live-data" id="live-painel" <?= $liveMarcada ? '' : 'hidden' ?>>
                        <div class="campo">
                            <label for="live_data">Data da live *</label>
                            <input type="date" id="live_data" name="live_data" value="<?= e($liveDataTela) ?>" max="<?= e(date('Y-m-d')) ?>">
                        </div>
                        <div class="live-atalhos">
                            <button type="button" class="botao botao-secundario botao-pequeno" data-live-dias="0">Hoje</button>
                            <button type="button" class="botao botao-secundario botao-pequeno" data-live-dias="1">Ontem</button>
                            <button type="button" class="botao botao-secundario botao-pequeno" data-live-dias="2">Anteontem</button>
                        </div>
                    </div>
                </div>
            </section>

            <section class="cartao">
                <div class="cartao-titulo">
                    <h2>Produtos</h2>
                    <button type="button" class="botao botao-secundario botao-pequeno" id="novo-produto" title="Cadastrar uma peça nova sem sair da venda">+ Novo produto</button>
                </div>
                <!-- Busca de peças: campos separados, todos opcionais e combináveis; resultados aparecem enquanto digita -->
                <div class="busca-pecas" id="busca-pecas">
                    <div class="busca-pecas-campos">
                        <div class="campo">
                            <label for="busca-nome">Nome</label>
                            <input type="search" id="busca-nome" placeholder="Ex.: vestido azul" maxlength="80">
                        </div>
                        <div class="campo">
                            <label for="busca-codigo">Código</label>
                            <input type="search" id="busca-codigo" placeholder="Código ou referência" title="Código da peça, referência ou código de barras" maxlength="40">
                        </div>
                        <div class="campo campo-busca">
                            <label for="busca-fornecedor">Fornecedor</label>
                            <input type="search" id="busca-fornecedor" placeholder="Digite o fornecedor" maxlength="80" autocomplete="off">
                            <input type="hidden" id="busca-fornecedor-id" value="">
                            <ul class="sugestoes" id="fornecedor-sugestoes" hidden></ul>
                        </div>
                        <div class="campo">
                            <label for="busca-estoque">Estoque</label>
                            <select id="busca-estoque">
                                <option value="">Todas</option>
                                <option value="com">Só com estoque</option>
                                <option value="sem">Só sem estoque</option>
                            </select>
                        </div>
                    </div>
                    <div class="busca-pecas-rodape">
                        <small class="texto-suave" id="busca-info">Digite em qualquer campo ou escolha um fornecedor para ver as peças.</small>
                        <button type="button" class="botao botao-secundario botao-pequeno" id="busca-limpar" hidden>Limpar busca</button>
                    </div>
                    <div class="busca-pecas-resultados" id="busca-resultados" hidden>
                        <table class="tabela tabela-pecas">
                            <thead><tr><th>Peça</th><th>Fornecedor</th><th class="texto-direita">Preço</th><th class="texto-direita">Estoque</th><th></th></tr></thead>
                            <tbody id="busca-lista"></tbody>
                        </table>
                        <button type="button" class="botao botao-secundario botao-pequeno botao-mais" id="busca-mais" hidden>Mostrar mais peças</button>
                    </div>
                </div>
                <div class="tabela-container itens-rolagem">
                    <table class="tabela" id="tabela-itens">
                        <thead><tr><th>Produto</th><th>Preço</th><th>Qtd.</th><th class="texto-direita">Subtotal</th><th></th></tr></thead>
                        <tbody id="itens"></tbody>
                    </table>
                </div>
                <p class="estado-vazio" id="itens-vazio">Nenhum produto adicionado.</p>
            </section>

            <!-- Entrega: frete pelo Melhor Envio (Correios e transportadoras) com o endereço do cadastro ou outro -->
            <section class="cartao cartao-entrega" id="bloco-frete">
                <div class="cartao-titulo"><h2>Entrega</h2></div>
                <div class="frete-modos" role="radiogroup" aria-label="Entrega">
                    <label class="frete-modo">
                        <input type="radio" name="frete_modo" value="" <?= $freteVenda['modo'] === '' ? 'checked' : '' ?>>
                        <span><strong>Não envia</strong><small>venda no balcão</small></span>
                    </label>
                    <label class="frete-modo">
                        <input type="radio" name="frete_modo" value="calcular" <?= $freteVenda['modo'] === 'calcular' ? 'checked' : '' ?>>
                        <span><strong>Só calcular o frete</strong><small>calculadora: preenche o Frete, não gera etiqueta</small></span>
                    </label>
                    <label class="frete-modo" id="frete-modo-etiqueta">
                        <input type="radio" name="frete_modo" value="etiqueta" <?= $freteVenda['modo'] === 'etiqueta' ? 'checked' : '' ?>>
                        <span><strong>Calcular e gerar etiqueta</strong><small>ao finalizar a venda, abre a etiqueta do Melhor Envio</small></span>
                    </label>
                </div>
                <?php if (!$emCondicao && !$emTroca): ?>
                    <p class="texto-suave frete-modo-aviso" id="frete-modo-aviso">Em <strong>Condição</strong> a etiqueta não é gerada: o frete fica só como cálculo. A etiqueta sai quando a condição virar venda.</p>
                <?php endif; ?>

                <div id="frete-painel" hidden>
                    <?php if (!$freteVenda['configurado']): ?>
                        <p class="frete-aviso">Para calcular, configure o Melhor Envio em <a href="envio_config.php">Melhor Envio</a> (menu lateral). Dá para digitar o frete à mão no quadro Pagamento.</p>
                    <?php else: ?>
                        <div class="entrega-passo">
                            <h3>1. Para onde vai</h3>
                            <label class="opcao-endereco">
                                <input type="radio" name="entrega_tipo" value="cadastro" <?= $freteVenda['entrega_tipo'] !== 'outro' ? 'checked' : '' ?>>
                                <span><strong>Endereço do cadastro</strong><small id="endereco-cadastro">Escolha a cliente para ver o endereço.</small></span>
                            </label>
                            <label class="opcao-endereco">
                                <input type="radio" name="entrega_tipo" value="outro" <?= $freteVenda['entrega_tipo'] === 'outro' ? 'checked' : '' ?>>
                                <span><strong>Outro endereço</strong><small>a cliente pediu para entregar em outro lugar</small></span>
                            </label>

                            <div class="outro-endereco" id="outro-endereco" hidden>
                                <?php $en = $freteVenda['entrega']; ?>
                                <div class="grade-endereco">
                                    <div class="campo"><label for="entrega-cep">CEP</label>
                                        <input type="text" id="entrega-cep" name="entrega_cep" inputmode="numeric" maxlength="9" value="<?= e($en['cep']) ?>" placeholder="00000-000">
                                        <small class="texto-suave" id="entrega-cep-situacao"></small></div>
                                    <div class="campo campo-largo"><label for="entrega-endereco">Endereço</label>
                                        <input type="text" id="entrega-endereco" name="entrega_endereco" maxlength="120" value="<?= e($en['endereco']) ?>"></div>
                                    <div class="campo"><label for="entrega-numero">Número</label>
                                        <input type="text" id="entrega-numero" name="entrega_numero" maxlength="20" value="<?= e($en['numero']) ?>"></div>
                                    <div class="campo"><label for="entrega-complemento">Complemento</label>
                                        <input type="text" id="entrega-complemento" name="entrega_complemento" maxlength="60" value="<?= e($en['complemento']) ?>"></div>
                                    <div class="campo"><label for="entrega-bairro">Bairro</label>
                                        <input type="text" id="entrega-bairro" name="entrega_bairro" maxlength="60" value="<?= e($en['bairro']) ?>"></div>
                                    <div class="campo"><label for="entrega-cidade">Cidade</label>
                                        <input type="text" id="entrega-cidade" name="entrega_cidade" maxlength="60" value="<?= e($en['cidade']) ?>"></div>
                                    <div class="campo"><label for="entrega-uf">UF</label>
                                        <input type="text" id="entrega-uf" name="entrega_uf" maxlength="2" value="<?= e($en['uf']) ?>"></div>
                                </div>
                                <fieldset class="pergunta-cadastro">
                                    <legend>Atualizar o cadastro da cliente com este endereço?</legend>
                                    <label class="linha-check"><input type="radio" name="entrega_atualizar" value="sim" <?= $freteVenda['entrega_atualizar'] === 'sim' ? 'checked' : '' ?>> Sim, passa a ser o endereço dela</label>
                                    <label class="linha-check"><input type="radio" name="entrega_atualizar" value="nao" <?= $freteVenda['entrega_atualizar'] === 'nao' ? 'checked' : '' ?>> Não, só para esta entrega</label>
                                </fieldset>
                            </div>
                        </div>

                        <div class="entrega-passo pacote-destaque">
                            <h3>2. Pacote <small>o frete muda com o peso e o tamanho</small></h3>
                            <?php if (!empty($freteVenda['pacotes'])): ?>
                                <div class="frete-pacotes">
                                    <span class="texto-suave">Atalhos:</span>
                                    <?php foreach ($freteVenda['pacotes'] as $i => $p): ?>
                                        <button type="button" class="botao botao-secundario botao-pequeno" data-frete-pacote="<?= $i ?>"><?= e($p['nome']) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <div class="frete-medidas">
                                <label>Peso (kg)<input type="text" name="frete_peso" id="frete-peso" inputmode="decimal" placeholder="0,5"></label>
                                <label>Altura (cm)<input type="text" name="frete_altura" id="frete-altura" inputmode="numeric" placeholder="10"></label>
                                <label>Largura (cm)<input type="text" name="frete_largura" id="frete-largura" inputmode="numeric" placeholder="20"></label>
                                <label>Comprimento (cm)<input type="text" name="frete_comprimento" id="frete-comprimento" inputmode="numeric" placeholder="30"></label>
                            </div>
                        </div>

                        <div class="entrega-passo">
                            <div class="entrega-passo-titulo">
                                <h3>3. Frete</h3>
                                <button type="button" class="botao botao-primario botao-pequeno" id="frete-calcular"><?= icone('busca', 14) ?> Calcular frete</button>
                            </div>
                            <p class="frete-destino" id="frete-destino"></p>
                            <div class="frete-opcoes" id="frete-opcoes" aria-live="polite"><p class="frete-aviso">Preencha o pacote e clique em "Calcular frete".</p></div>
                        </div>
                        <input type="hidden" name="frete_servico" id="frete-servico">
                        <input type="hidden" name="frete_servico_nome" id="frete-servico-nome">
                        <input type="hidden" name="frete_preco" id="frete-preco">
                        <input type="hidden" name="frete_prazo" id="frete-prazo">
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <aside class="coluna-pilha">
            <section class="cartao">
                <div class="cartao-titulo"><h2>Pagamento</h2></div>
                <div class="formulario-grade">
                    <div class="campo">
                        <label for="desconto">Desconto (R$)</label>
                        <input type="text" id="desconto" name="desconto" inputmode="decimal" value="<?= $estado['desconto'] > 0 ? e(number_format($estado['desconto'], 2, ',', '')) : '' ?>" placeholder="0,00">
                    </div>
                    <div class="campo">
                        <label for="frete">Frete (R$)</label>
                        <input type="text" id="frete" name="frete" inputmode="decimal" value="<?= $estado['frete'] > 0 ? e(number_format($estado['frete'], 2, ',', '')) : '' ?>" placeholder="0,00">
                        <small class="texto-suave" id="frete-escolhido"></small>
                    </div>
                </div>

                <!-- Fretes cobrados nas compras anteriores da cliente (aparece quando a cliente é escolhida) -->
                <div class="fretes-anteriores" id="fretes-anteriores" hidden>
                    <p class="fretes-resumo" id="fretes-resumo"></p>
                    <div class="fretes-lista" id="fretes-lista" hidden>
                        <table class="tabela tabela-fretes">
                            <thead><tr><th>Data</th><th class="texto-direita">Compra</th><th class="texto-direita">Frete</th><th></th></tr></thead>
                            <tbody id="fretes-linhas"></tbody>
                        </table>
                        <small class="texto-suave" id="fretes-rodape"></small>
                    </div>
                    <button type="button" class="botao botao-secundario botao-pequeno" id="fretes-ver" hidden>Ver fretes anteriores</button>
                </div>

                <!-- Crédito na loja da cliente (aparece quando a cliente é escolhida) -->
                <div class="bloco-credito" id="bloco-credito" hidden>
                    <p class="credito-saldo" id="credito-info"></p>
                    <div class="campo" id="campo-credito" hidden>
                        <label for="credito_usar">Pagar com crédito da loja (R$)</label>
                        <div class="linha-credito">
                            <input type="text" id="credito_usar" name="credito_usar" inputmode="decimal" placeholder="0,00"
                                   value="<?= $valorCredito > 0 ? e(number_format($valorCredito, 2, ',', '')) : '' ?>">
                            <button type="button" class="botao botao-secundario botao-pequeno" id="credito-maximo">Usar o máximo</button>
                        </div>
                        <small class="campo-erro" id="credito-aviso" hidden></small>
                    </div>
                </div>

                <div id="pagamentos"></div>
                <button type="button" class="botao botao-secundario botao-pequeno" id="add-pagamento"><?= icone('mais', 16) ?> Dividir pagamento</button>

                <dl class="lista-resumo">
                    <div><dt>Subtotal</dt><dd id="r-subtotal">R$ 0,00</dd></div>
                    <div><dt>Desconto</dt><dd id="r-desconto">R$ 0,00</dd></div>
                    <div id="linha-credito" hidden><dt>Crédito da loja</dt><dd id="r-credito">R$ 0,00</dd></div>
                    <div id="linha-frete" hidden><dt>Frete</dt><dd id="r-frete">R$ 0,00</dd></div>
                    <div class="total"><dt>Total a pagar</dt><dd id="r-total">R$ 0,00</dd></div>
                    <div><dt>Pagamentos</dt><dd id="r-pago">R$ 0,00</dd></div>
                    <div><dt>Diferença</dt><dd id="r-dif">R$ 0,00</dd></div>
                </dl>

                <button type="submit" name="acao" value="finalizar" class="botao botao-primario botao-bloco" id="finalizar">Finalizar venda</button>
                <?php if (!$emCondicao && !$emTroca): ?>
                    <button type="submit" name="acao" value="condicao" class="botao botao-secundario botao-bloco" id="condicao"
                            title="A cliente separou as peças e vai pagar depois: as peças saem do estoque e a venda fica em Condição">Condição</button>
                    <small class="texto-suave dica-botoes">Condição: separa as peças para a cliente sem pagamento.</small>
                    <small class="texto-suave dica-botoes">Crediário: escolha "Crediário" na forma de pagamento (pode dividir com uma entrada).</small>
                <?php endif; ?>
                <small class="campo-erro dica-botoes" id="aviso-cliente" hidden>Selecione a cliente e o vendedor para continuar.</small>
            </section>
        </aside>
    </div>
</form>

<script>window.NOVA_VENDA = <?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script>window.FORNECEDORES_VENDA = <?= json_encode($fornecedores, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script>window.FRETE_VENDA = <?= json_encode($freteVenda, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<!-- Janela para editar uma peça (abre a mesma tela de Produtos dentro da Nova venda) -->
<div class="janela-fundo" id="janela-produto" hidden>
    <div class="janela" role="dialog" aria-modal="true" aria-labelledby="janela-produto-titulo">
        <div class="janela-topo">
            <h2 id="janela-produto-titulo">Editar peça</h2>
            <button type="button" class="janela-fechar" id="janela-produto-fechar" title="Fechar" aria-label="Fechar">&times;</button>
        </div>
        <iframe id="janela-produto-quadro" title="Editar peça" src="about:blank"></iframe>
    </div>
</div>

<!-- Janela para editar os dados da cliente escolhida (abre o cadastro de clientes dentro da Nova venda) -->
<div class="janela-fundo" id="janela-cliente" hidden>
    <div class="janela" role="dialog" aria-modal="true" aria-labelledby="janela-cliente-titulo">
        <div class="janela-topo">
            <h2 id="janela-cliente-titulo">Editar cliente</h2>
            <button type="button" class="janela-fechar" id="janela-cliente-fechar" title="Fechar" aria-label="Fechar">&times;</button>
        </div>
        <iframe id="janela-cliente-quadro" title="Editar cliente" src="about:blank"></iframe>
    </div>
</div>

<?php // ?v= muda quando o arquivo muda: o navegador não usa uma cópia antiga guardada (cache) ?>
<script src="../JS/frete_venda.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/frete_venda.js') ?>"></script>
<script src="../JS/cliente_janela.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/cliente_janela.js') ?>"></script>
<script src="../JS/venda.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/venda.js') ?>"></script>
<script src="../JS/live_venda.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/live_venda.js') ?>"></script>
<?php require __DIR__ . '/includes/rodape.php'; ?>

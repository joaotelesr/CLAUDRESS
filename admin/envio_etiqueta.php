<?php
/**
 * envio_etiqueta.php - Gera a etiqueta do Melhor Envio para uma venda (botão "Enviar pelo Melhor Envio"
 * no detalhe da venda).
 *
 * 1. Mostra o endereço da cliente (avisa o que falta no cadastro).
 * 2. A pessoa digita o peso e as medidas do pacote (ou clica num pacote padrão para preencher).
 * 3. "Ver preços": cotação de PAC, SEDEX e Mini Envios, com o frete que a cliente pagou ao lado.
 * 4. Observações do envio: vêm do cadastro da cliente (campo Observações) e dá para editar ou apagar.
 *    Saem impressas junto com a etiqueta (e, se marcar, no complemento do endereço).
 * 5. "Comprar e gerar etiqueta": paga com o saldo do Melhor Envio, gera a etiqueta e guarda o rastreio.
 * ?da_venda=1: veio da Nova venda ("Calcular e gerar etiqueta"); depois volta ao detalhe perguntando da nota.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';

$vendaId = (int) ($_GET['venda'] ?? $_POST['venda'] ?? 0);
$daVenda = !empty($_GET['da_venda']) || !empty($_POST['da_venda']);
$voltar  = 'venda_detalhe.php?id=' . $vendaId . ($daVenda ? '&imprimir=1' : '');   // da Nova venda: o detalhe pergunta da nota
$venda   = buscarVenda($vendaId);
if ($venda === null) {
    definirMensagem('erro', 'Venda não encontrada.');
    redirecionar('vendas.php');
}
if (trim((string) $venda['STATUS_VENDA']) !== STATUS_VENDA_FINALIZADA) {
    definirMensagem('erro', 'Só dá para enviar vendas finalizadas.');
    redirecionar('venda_detalhe.php?id=' . $vendaId);
}

$config = configMelhorEnvio();
$ativo  = envioAtivoDaVenda($vendaId);
if ($ativo !== null) {
    definirMensagem('erro', 'Esta venda já tem um envio (' . $ativo['STATUS'] . '). Para fazer outro, cancele o atual em Envios.');
    redirecionar('venda_detalhe.php?id=' . $vendaId);
}

$destinatario   = destinatarioDaVenda($venda);
$faltaCliente   = pendenciasDestinatario($destinatario);
$faltaConfig    = pendenciasConfigMelhorEnvio($config);
$pacotes        = pacotesPadrao($config);
$comNota        = $config['documento_fiscal'] === 'nfe';
$valorPadrao    = (float) $venda['TOTAL'];
$freteCobrado   = (float) ($venda['VALOR_FRETE'] ?? 0);

// Observações: começa com as do cadastro da cliente; a pessoa apaga o que não for do envio
$pacote  = ['peso' => '', 'altura' => '', 'largura' => '', 'comprimento' => '', 'valor_declarado' => $valorPadrao, 'nfe' => '',
            'observacao' => mb_substr((string) ($destinatario['obs'] ?? ''), 0, ME_OBS_MAX), 'obs_complemento' => false];
$freteSalvo = freteEscolhidoDaVenda($vendaId);   // serviço e pacote escolhidos na Nova venda
$servicoPreferido = $freteSalvo ? (int) $freteSalvo['SERVICO_ID'] : 0;
$erros   = [];
$opcoes  = null;    // null = ainda não cotou
$saldo   = null;
$erroApi = '';

// Veio da Nova venda com o frete escolhido: já preenche o pacote e mostra os preços
if (!ehPost() && $freteSalvo !== null && empty($faltaCliente) && empty($faltaConfig)) {
    $pacote = array_merge($pacote, [
        'peso' => (float) $freteSalvo['PESO'], 'altura' => (int) $freteSalvo['ALTURA'],
        'largura' => (int) $freteSalvo['LARGURA'], 'comprimento' => (int) $freteSalvo['COMPRIMENTO'],
    ]);
    if (!$comNota) {
        try {
            $opcoes = cotarEnvio($config, $destinatario, $pacote);
            try {
                $saldo = saldoMelhorEnvio($config);
            } catch (MelhorEnvioErro $e) {
                $saldo = null;
            }
        } catch (MelhorEnvioErro $e) {
            $erroApi = $e->getMessage();
        }
    }
}

if (ehPost()) {
    if (!hash_equals(tokenLogin(), (string) ($_POST['token'] ?? ''))) {
        definirMensagem('erro', 'A página ficou aberta muito tempo. Tente de novo.');
        redirecionar('envio_etiqueta.php?venda=' . $vendaId . ($daVenda ? '&da_venda=1' : ''));
    }

    [$pacote, $erros] = lerPacote($_POST, $valorPadrao);
    if ($comNota && strlen($pacote['nfe']) !== 44) {
        $erros['nfe'] = 'A chave da nota fiscal tem 44 números.';
    }
    $acao = $_POST['acao'] ?? 'cotar';

    if (empty($erros) && empty($faltaCliente) && empty($faltaConfig)) {
        try {
            if ($acao === 'comprar') {
                $servicoId = (int) ($_POST['servico'] ?? 0);
                if ($servicoId <= 0) {
                    throw new MelhorEnvioErro('Escolha uma das opções de envio.');
                }
                $nome  = mb_substr(trim((string) ($_POST['servico_nome'][$servicoId] ?? (ME_SERVICOS[$servicoId] ?? 'Serviço ' . $servicoId))), 0, 60);
                $prazo = isset($_POST['servico_prazo'][$servicoId]) && $_POST['servico_prazo'][$servicoId] !== ''
                           ? (int) $_POST['servico_prazo'][$servicoId] : null;

                $envioId = comprarEtiqueta($config, $venda, $destinatario, $pacote, $servicoId, $nome, $prazo);
                $envio   = buscarEnvio($envioId);
                definirMensagem('sucesso', 'Etiqueta ' . $nome . ' gerada' . ($envio['RASTREIO'] ? ', rastreio ' . $envio['RASTREIO'] : '') . '. Clique em "Imprimir etiqueta".');
                redirecionar($voltar);
            }

            $opcoes = cotarEnvio($config, $destinatario, $pacote);
            try {
                $saldo = saldoMelhorEnvio($config);
            } catch (MelhorEnvioErro $e) {
                $saldo = null;   // sem permissão para ver o saldo: a compra avisa se faltar
            }
        } catch (MelhorEnvioErro $e) {
            $erroApi = $e->getMessage();
            // Se a compra parou no meio, o envio já está gravado: leva para o detalhe com o botão "Continuar"
            $ativo = envioAtivoDaVenda($vendaId);
            if ($ativo !== null) {
                definirMensagem('erro', $erroApi . ' O envio ficou salvo; abra Envios e clique em "Continuar" quando resolver.');
                redirecionar($voltar);
            }
        }
    }
}

$numero = fn($v, int $casas = 0): string => $casas === 2 ? ($v === '' || $v === null ? '' : number_format((float) $v, 2, ',', '')) : numeroCurto($v, $casas);

$tituloPagina = 'Enviar venda #' . $vendaId;
$cssPagina    = ['cadastros.css', 'vendas.css', 'envios.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <p>Etiqueta pelo Melhor Envio (Correios ou transportadora) · venda #<?= $vendaId ?> de <?= formatarData($venda['DATA']) ?></p>
    <div class="acoes-condicao">
        <a href="envio_config.php" class="botao botao-secundario">Configurar</a>
        <a href="<?= e($voltar) ?>" class="botao botao-secundario"><?= $daVenda ? 'Gerar depois' : 'Voltar à venda' ?></a>
    </div>
</div>

<?php if ($daVenda): ?>
    <p class="texto-suave dica-pacote">Confira o pacote e as observações e gere a etiqueta desta venda, ou clique em "Gerar depois" (o botão fica no detalhe da venda).</p>
<?php endif; ?>

<?php if (!empty($faltaConfig)): ?>
    <div class="alerta alerta-erro">
        Antes de gerar etiquetas, falta configurar: <?= e(implode(', ', $faltaConfig)) ?>.
        <a href="envio_config.php">Abrir configurações</a>
    </div>
<?php endif; ?>

<?php if ($erroApi !== ''): ?>
    <div class="alerta alerta-erro"><?= e($erroApi) ?></div>
<?php endif; ?>

<form method="post" class="envio-layout" id="form-envio">
    <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">
    <input type="hidden" name="venda" value="<?= $vendaId ?>">
    <?php if ($daVenda): ?><input type="hidden" name="da_venda" value="1"><?php endif; ?>

    <div class="coluna-pilha">
        <section class="cartao">
            <div class="cartao-titulo"><h2>1. Pacote</h2></div>

            <?php if (!empty($pacotes)): ?>
                <p class="texto-suave dica-pacote">Clique num pacote para preencher, ou digite as medidas deste envio.</p>
                <div class="pacotes-atalho">
                    <?php foreach ($pacotes as $p): ?>
                        <button type="button" class="botao botao-secundario botao-pequeno" data-pacote
                                data-peso="<?= e($numero($p['peso'], 3)) ?>" data-altura="<?= (int) $p['altura'] ?>"
                                data-largura="<?= (int) $p['largura'] ?>" data-comprimento="<?= (int) $p['comprimento'] ?>">
                            <?= e($p['nome']) ?>
                            <small><?= e($numero($p['peso'], 3)) ?> kg · <?= (int) $p['altura'] ?>×<?= (int) $p['largura'] ?>×<?= (int) $p['comprimento'] ?> cm</small>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="formulario-grade grade-pacote">
                <div class="campo">
                    <label for="peso">Peso (kg)</label>
                    <input type="text" id="peso" name="peso" inputmode="decimal" placeholder="0,5" required
                           value="<?= e($numero($pacote['peso'], 3)) ?>">
                    <?= erroCampo($erros, 'peso') ?>
                </div>
                <div class="campo">
                    <label for="altura">Altura (cm)</label>
                    <input type="text" id="altura" name="altura" inputmode="numeric" placeholder="10" required value="<?= e($numero($pacote['altura'])) ?>">
                    <?= erroCampo($erros, 'altura') ?>
                </div>
                <div class="campo">
                    <label for="largura">Largura (cm)</label>
                    <input type="text" id="largura" name="largura" inputmode="numeric" placeholder="20" required value="<?= e($numero($pacote['largura'])) ?>">
                    <?= erroCampo($erros, 'largura') ?>
                </div>
                <div class="campo">
                    <label for="comprimento">Comprimento (cm)</label>
                    <input type="text" id="comprimento" name="comprimento" inputmode="numeric" placeholder="30" required value="<?= e($numero($pacote['comprimento'])) ?>">
                    <?= erroCampo($erros, 'comprimento') ?>
                </div>
                <div class="campo">
                    <label for="valor_declarado">Valor declarado (R$)</label>
                    <input type="text" id="valor_declarado" name="valor_declarado" inputmode="decimal" value="<?= e($numero($pacote['valor_declarado'], 2)) ?>">
                    <small class="texto-suave">Seguro do envio. Começa com o total da venda.</small>
                    <?= erroCampo($erros, 'valor_declarado') ?>
                </div>
                <?php if ($comNota): ?>
                    <div class="campo campo-largo">
                        <label for="nfe">Chave da nota fiscal (NF-e)</label>
                        <input type="text" id="nfe" name="nfe" inputmode="numeric" maxlength="60" value="<?= e($pacote['nfe']) ?>" placeholder="44 números">
                        <?= erroCampo($erros, 'nfe') ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="campo campo-obs-envio">
                <label for="observacao">Observações do envio</label>
                <textarea id="observacao" name="observacao" rows="3" maxlength="<?= ME_OBS_MAX ?>"
                          placeholder="Ex.: casa de esquina, deixar com o porteiro"><?= e($pacote['observacao']) ?></textarea>
                <small class="texto-suave">
                    <?php if (($destinatario['obs'] ?? '') !== ''): ?>Veio das observações do cadastro da cliente. Apague o que não for sobre a entrega.<?php else: ?>O cadastro da cliente não tem observações.<?php endif; ?>
                    Sai impressa junto com a etiqueta. <span id="obs-contador"></span>
                </small>
                <label class="linha-check">
                    <input type="checkbox" name="obs_complemento" value="1" <?= $pacote['obs_complemento'] ? 'checked' : '' ?>>
                    Colocar também no complemento do endereço (aparece para o entregador)
                </label>
            </div>

            <div class="formulario-acoes">
                <button type="submit" name="acao" value="cotar" class="botao <?= $opcoes === null ? 'botao-primario' : 'botao-secundario' ?>"
                    <?= !empty($faltaCliente) || !empty($faltaConfig) ? 'disabled' : '' ?>><?= icone('busca', 16) ?> <?= $opcoes === null ? 'Ver preços' : 'Ver preços de novo' ?></button>
            </div>
        </section>

        <?php if ($opcoes !== null): ?>
            <section class="cartao" id="opcoes">
                <div class="cartao-titulo">
                    <h2>2. Escolha o envio</h2>
                    <?php if ($saldo !== null): ?>
                        <span class="saldo-me">Saldo no Melhor Envio: <strong><?= formatarMoeda($saldo) ?></strong></span>
                    <?php endif; ?>
                </div>

                <?php $disponiveis = array_filter($opcoes, fn($o) => $o['erro'] === ''); ?>
                <?php if (empty($opcoes)): ?>
                    <p class="estado-vazio">O Melhor Envio não devolveu nenhuma opção para este CEP.</p>
                <?php else: ?>
                    <div class="opcoes-frete">
                        <?php foreach ($opcoes as $i => $o): ?>
                            <?php
                                $idsDisponiveis = array_column($disponiveis, 'id');
                                $marcar = in_array($servicoPreferido, $idsDisponiveis, true) ? $servicoPreferido : ($idsDisponiveis[0] ?? 0);
                                $primeira = $o['erro'] === '' && $o['id'] === $marcar;
                            ?>
                            <label class="opcao-frete<?= $o['erro'] !== '' ? ' opcao-indisponivel' : '' ?>">
                                <input type="radio" name="servico" value="<?= (int) $o['id'] ?>" <?= $o['erro'] !== '' ? 'disabled' : '' ?> <?= $primeira ? 'checked' : '' ?>
                                       data-preco="<?= e(formatarMoeda($o['preco'])) ?>" data-nome="<?= e($o['rotulo']) ?>">
                                <input type="hidden" name="servico_nome[<?= (int) $o['id'] ?>]" value="<?= e($o['rotulo']) ?>">
                                <input type="hidden" name="servico_prazo[<?= (int) $o['id'] ?>]" value="<?= e((string) $o['prazo']) ?>">
                                <span class="opcao-nome">
                                    <strong><?= e($o['empresa']) ?> <?= e($o['nome']) ?></strong>
                                    <small><?= $o['erro'] !== '' ? e($o['erro']) : ($o['prazo'] ? 'até ' . (int) $o['prazo'] . ' dia(s) úteis' : 'prazo não informado') ?></small>
                                </span>
                                <span class="opcao-preco"><?= $o['erro'] === '' ? formatarMoeda($o['preco']) : '—' ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <p class="frete-cobrado">
                        Frete que a cliente pagou na venda: <strong><?= formatarMoeda($freteCobrado) ?></strong>
                        <?php if ($freteSalvo): ?>
                            · escolhido na venda: <strong><?= e(nomeServicoEnvio($freteSalvo['SERVICO_NOME'])) ?></strong>
                        <?php endif; ?>
                    </p>

                    <div class="formulario-acoes">
                        <button type="submit" name="acao" value="comprar" class="botao botao-primario" id="botao-comprar"
                                <?= empty($disponiveis) ? 'disabled' : '' ?>>
                            Comprar e gerar etiqueta
                        </button>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>

    <aside class="coluna-pilha">
        <section class="cartao">
            <div class="cartao-titulo">
                <h2>Para quem vai</h2>
                <?php if ($destinatario !== null): ?>
                    <a href="cliente_form.php?id=<?= (int) $destinatario['id'] ?>" class="botao botao-secundario botao-pequeno">Editar cadastro</a>
                <?php endif; ?>
            </div>
            <?php if ($destinatario === null): ?>
                <p class="estado-vazio">Esta venda não tem cliente cadastrada, então não dá para gerar a etiqueta.</p>
            <?php else: ?>
                <?php if (!empty($destinatario['outro_endereco'])): ?>
                    <p class="aviso-endereco-venda"><strong>Outro endereço</strong>, escolhido na venda só para esta entrega.</p>
                <?php endif; ?>
                <address class="endereco-envio">
                    <strong><?= e($destinatario['nome']) ?></strong>
                    <?= e($destinatario['endereco'] ?: '(sem endereço)') ?>, <?= e($destinatario['numero'] ?: 's/n') ?><?= $destinatario['complemento'] ? ' · ' . e($destinatario['complemento']) : '' ?><br>
                    <?= e($destinatario['bairro']) ?> · <?= e($destinatario['cidade']) ?>/<?= e($destinatario['uf']) ?><br>
                    CEP <?= e(formatarCep($destinatario['cep'])) ?><br>
                    <span class="texto-suave">CPF <?= e($destinatario['documento'] ?: '-') ?> · Cel. <?= e($destinatario['telefone'] ?: '-') ?></span>
                </address>
                <?php if (!empty($faltaCliente)): ?>
                    <div class="alerta alerta-erro alerta-compacto">
                        Falta <?= !empty($destinatario['outro_endereco']) ? 'no endereço ou cadastro' : 'no cadastro da cliente' ?>: <?= e(implode(', ', $faltaCliente)) ?>.
                        <a href="cliente_form.php?id=<?= (int) $destinatario['id'] ?>">Completar cadastro</a>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="cartao">
            <div class="cartao-titulo"><h2>De onde sai</h2></div>
            <?php if ($config['cep'] === ''): ?>
                <p class="texto-suave">Endereço da loja ainda não configurado.</p>
            <?php else: ?>
                <address class="endereco-envio">
                    <strong><?= e($config['nome']) ?></strong>
                    <?= e($config['endereco']) ?>, <?= e($config['numero']) ?><br>
                    <?= e($config['bairro']) ?> · <?= e($config['cidade']) ?>/<?= e($config['uf']) ?> · CEP <?= e(formatarCep($config['cep'])) ?>
                </address>
            <?php endif; ?>
            <p class="texto-suave texto-pequeno"><?= $comNota ? 'Envio com nota fiscal (NF-e).' : 'Envio com declaração de conteúdo (sem nota fiscal).' ?></p>
        </section>
    </aside>
</form>

<script>
    (function () {
        var form = document.getElementById('form-envio');

        // Pacote padrão: preenche peso e medidas
        document.querySelectorAll('[data-pacote]').forEach(function (b) {
            b.addEventListener('click', function () {
                ['peso', 'altura', 'largura', 'comprimento'].forEach(function (campo) {
                    form.elements[campo].value = b.getAttribute('data-' + campo);
                });
            });
        });

        // Confirma a compra e evita dois cliques (duas etiquetas)
        var enviando = false;
        form.addEventListener('submit', function (ev) {
            var botao = ev.submitter;
            if (enviando) { ev.preventDefault(); return; }
            if (botao && botao.value === 'comprar') {
                var escolhida = form.querySelector('input[name="servico"]:checked');
                if (!escolhida) { ev.preventDefault(); alert('Escolha uma das opções de envio.'); return; }
                var texto = 'Comprar a etiqueta ' + escolhida.getAttribute('data-nome') + ' por ' + escolhida.getAttribute('data-preco') + '?';
                var obs = form.elements['observacao'] ? form.elements['observacao'].value.trim() : '';
                texto += obs !== '' ? '\n\nObservações: ' + obs : '\n\n(Sem observações.)';
                texto += '\n\nO valor será descontado do saldo do Melhor Envio.';
                if (!window.confirm(texto)) { ev.preventDefault(); return; }
                botao.textContent = 'Comprando...';
            }
            enviando = true;
            // o valor do botão clicado (acao) precisa ir junto mesmo com o botão desligado
            if (botao) {
                var h = document.createElement('input');
                h.type = 'hidden'; h.name = botao.name; h.value = botao.value;
                form.appendChild(h);
            }
            form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
        });

        // Contador de letras das observações
        var obsCampo = form.elements['observacao'], obsContador = document.getElementById('obs-contador');
        if (obsCampo && obsContador) {
            var contar = function () { obsContador.textContent = '(' + obsCampo.value.length + '/' + obsCampo.maxLength + ')'; };
            obsCampo.addEventListener('input', contar);
            contar();
        }

        var opcoes = document.getElementById('opcoes');
        if (opcoes) { opcoes.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    })();
</script>

<?php require __DIR__ . '/includes/rodape.php'; ?>

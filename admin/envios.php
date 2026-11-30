<?php
/**
 * envios.php - Lista dos envios feitos pelo Melhor Envio: etiqueta, código de rastreio, situação
 * (postado, entregue), botão para mandar o rastreio no WhatsApp da cliente e cancelamento.
 * A etiqueta de cada venda é gerada no detalhe da venda (envio_etiqueta.php).
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';

$config = configMelhorEnvio();

// WhatsApp: guarda que o rastreio foi enviado e abre a conversa com a mensagem pronta
if (($_GET['acao'] ?? '') === 'whatsapp') {
    $envio = buscarEnvio((int) ($_GET['id'] ?? 0));
    $link  = $envio ? linkWhatsappRastreio($envio, whatsappDoCliente((int) $envio['CODIGO_CLIENTE']), (string) $envio['CLIENTE_NOME']) : '';
    if ($link === '') {
        definirMensagem('erro', 'Não dá para mandar no WhatsApp: falta o celular da cliente ou o código de rastreio.');
        redirecionar('envios.php');
    }
    atualizarEnvio((int) $envio['ID'], ['WHATSAPP_ENVIADO' => date('Y-m-d H:i:s')]);
    redirecionar($link);
}

if (ehPost()) {
    $voltar = ($_POST['voltar'] ?? '') === 'venda' && !empty($_POST['venda'])
        ? 'venda_detalhe.php?id=' . (int) $_POST['venda'] : 'envios.php';

    if (!hash_equals(tokenLogin(), (string) ($_POST['token'] ?? ''))) {
        definirMensagem('erro', 'A página ficou aberta muito tempo. Tente de novo.');
        redirecionar($voltar);
    }

    $id = (int) ($_POST['id'] ?? 0);
    try {
        switch ($_POST['acao'] ?? '') {
            case 'atualizar':
                $n = atualizarRastreioEmAberto($config);
                definirMensagem('sucesso', $n > 0 ? $n . ' envio(s) atualizado(s).' : 'Nenhuma novidade nos rastreios.');
                break;
            case 'atualizar_um':
                $n = atualizarRastreio($config, [$id]);
                definirMensagem('sucesso', $n > 0 ? 'Rastreio atualizado.' : 'Nenhuma novidade neste rastreio.');
                break;
            case 'continuar':
                $e = continuarEnvio($config, $id);
                definirMensagem('sucesso', 'Pronto: ' . $e['STATUS'] . ($e['RASTREIO'] ? ', rastreio ' . $e['RASTREIO'] : '') . '.');
                break;
            case 'cancelar':
                cancelarEnvio($config, $id, (string) ($_POST['motivo'] ?? ''));
                definirMensagem('sucesso', 'Envio cancelado. Se já estava pago, o Melhor Envio devolve o valor ao saldo.');
                break;
        }
    } catch (MelhorEnvioErro $e) {
        definirMensagem('erro', $e->getMessage());
    }
    redirecionar($voltar);
}

$filtros = filtrosEnvios($_GET);
$total   = contarEnvios($filtros);
$pg      = paginar($total, ITENS_POR_PAGINA, (int) ($_GET['pagina'] ?? 1));
$envios  = listarEnvios($filtros, $pg['por_pagina'], $pg['offset']);
$resumo  = resumoEnvios();
$faltaConfig = pendenciasConfigMelhorEnvio($config);

$saldo = null;
if (tokenAtual($config) !== '' && $config['email_contato'] !== '') {
    try {
        $saldo = saldoMelhorEnvio($config);
    } catch (MelhorEnvioErro $e) {
        $saldo = null;
    }
}

$situacoes = ['abertos' => 'Em andamento', ENVIO_GERADO => ENVIO_GERADO, ENVIO_POSTADO => ENVIO_POSTADO,
              ENVIO_ENTREGUE => ENVIO_ENTREGUE, ENVIO_NAO_ENTREGUE => ENVIO_NAO_ENTREGUE, ENVIO_CANCELADO => ENVIO_CANCELADO];

$tituloPagina = 'Envios';
$cssPagina    = ['cadastros.css', 'paginacao.css', 'vendas.css', 'dashboard.css', 'envios.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <p>Etiquetas compradas pelo Melhor Envio (Correios e transportadoras) · <?= e(rotuloAmbiente($config['ambiente'])) ?></p>
    <div class="acoes-condicao">
        <form method="post" class="form-inline">
            <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">
            <button type="submit" name="acao" value="atualizar" class="botao botao-secundario" <?= tokenAtual($config) === '' ? 'disabled' : '' ?>><?= icone('historico', 16) ?> Atualizar rastreios</button>
        </form>
        <a href="envio_config.php" class="botao botao-secundario">Configurar</a>
    </div>
</div>

<?php if (!empty($faltaConfig)): ?>
    <div class="alerta alerta-erro">
        Para gerar etiquetas, falta configurar: <?= e(implode(', ', $faltaConfig)) ?>.
        <a href="envio_config.php">Abrir configurações</a>
    </div>
<?php endif; ?>

<div class="grade-indicadores indicadores-compactos">
    <div class="indicador indicador-envio">
        <span class="indicador-rotulo">Saldo no Melhor Envio</span>
        <strong class="indicador-valor"><?= $saldo !== null ? formatarMoeda($saldo) : '—' ?></strong>
        <span class="indicador-detalhe"><?= $config['ambiente'] === ME_AMBIENTE_PRODUCAO ? 'conta real' : 'teste (de mentira)' ?></span>
    </div>
    <a class="indicador indicador-envio" href="envios.php?situacao=<?= urlencode(ENVIO_GERADO) ?>">
        <span class="indicador-rotulo">Esperando postar</span>
        <strong class="indicador-valor"><?= (int) ($resumo[ENVIO_GERADO] ?? 0) ?></strong>
        <span class="indicador-detalhe">etiqueta pronta, falta postar</span>
    </a>
    <a class="indicador indicador-envio" href="envios.php?situacao=<?= urlencode(ENVIO_POSTADO) ?>">
        <span class="indicador-rotulo">A caminho</span>
        <strong class="indicador-valor"><?= (int) ($resumo[ENVIO_POSTADO] ?? 0) ?></strong>
        <span class="indicador-detalhe">postados</span>
    </a>
    <a class="indicador indicador-envio" href="envios.php?situacao=<?= urlencode(ENVIO_ENTREGUE) ?>">
        <span class="indicador-rotulo">Entregues</span>
        <strong class="indicador-valor"><?= (int) ($resumo[ENVIO_ENTREGUE] ?? 0) ?></strong>
        <span class="indicador-detalhe">no total</span>
    </a>
</div>

<div class="cartao">
    <form method="get" class="barra-filtros">
        <div class="campo">
            <label for="busca">Cliente, nº da venda ou rastreio</label>
            <input type="search" id="busca" name="busca" value="<?= e($filtros['busca']) ?>">
        </div>
        <div class="campo">
            <label for="situacao">Situação</label>
            <select id="situacao" name="situacao">
                <option value="">Todas</option>
                <?php foreach ($situacoes as $valor => $rotulo): ?>
                    <option value="<?= e($valor) ?>" <?= $filtros['situacao'] === $valor ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="barra-filtros-botoes">
            <button type="submit" class="botao botao-primario"><?= icone('busca', 16) ?> Filtrar</button>
            <a href="envios.php" class="botao botao-secundario">Limpar</a>
        </div>
    </form>

    <?php if (empty($envios)): ?>
        <p class="estado-vazio">
            Nenhum envio ainda. Para gerar uma etiqueta, abra a venda no
            <a href="vendas.php">Histórico de vendas</a> e clique em "Enviar pelo Melhor Envio".
        </p>
    <?php else: ?>
        <div class="tabela-container">
            <table class="tabela tabela-envios">
                <thead>
                    <tr><th>Venda</th><th>Data</th><th>Cliente</th><th>Envio</th><th>Rastreio</th><th>Situação</th><th></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($envios as $en): ?>
                        <?php
                            $whats = linkWhatsappRastreio($en, whatsappDoCliente((int) $en['CODIGO_CLIENTE']), (string) $en['CLIENTE_NOME']);
                            $incompleto = in_array($en['STATUS'], [ENVIO_CARRINHO, ENVIO_PAGO], true)
                                || ($en['STATUS'] === ENVIO_GERADO && empty($en['URL_ETIQUETA']));
                        ?>
                        <tr class="<?= $en['STATUS'] === ENVIO_CANCELADO ? 'linha-cancelada' : '' ?>">
                            <td><a href="venda_detalhe.php?id=<?= (int) $en['CODIGO_VENDA'] ?>">#<?= (int) $en['CODIGO_VENDA'] ?></a></td>
                            <td><?= formatarData($en['DATA_CRIACAO']) ?></td>
                            <td><?= e(trim((string) $en['CLIENTE_NOME']) ?: '-') ?></td>
                            <td class="celula-nome">
                                <strong><?= e(nomeServicoEnvio($en['SERVICO_NOME'])) ?> · <?= formatarMoeda($en['PRECO']) ?></strong>
                                <small>
                                    <?= e(numeroCurto($en['PESO'])) ?> kg ·
                                    <?= (int) $en['ALTURA'] ?>×<?= (int) $en['LARGURA'] ?>×<?= (int) $en['COMPRIMENTO'] ?> cm
                                    <?= $en['AMBIENTE'] === ME_AMBIENTE_TESTE ? ' · <span class="badge">teste</span>' : '' ?>
                                </small>
                            </td>
                            <td>
                                <?php if ($en['RASTREIO']): ?>
                                    <a href="<?= e(urlRastreio($en['RASTREIO'])) ?>" target="_blank" rel="noopener" class="codigo-rastreio"><?= e($en['RASTREIO']) ?></a>
                                    <?php if ($en['WHATSAPP_ENVIADO']): ?>
                                        <small class="texto-suave bloco">enviado no WhatsApp <?= formatarData($en['WHATSAPP_ENVIADO']) ?></small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="texto-suave">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= badgeEnvio($en['STATUS']) ?>
                                <?php if ($en['ULTIMO_ERRO']): ?>
                                    <small class="erro-envio"><?= e($en['ULTIMO_ERRO']) ?></small>
                                <?php elseif ($en['DATA_ENTREGA']): ?>
                                    <small class="texto-suave bloco">em <?= formatarData($en['DATA_ENTREGA']) ?></small>
                                <?php elseif ($en['DATA_POSTAGEM']): ?>
                                    <small class="texto-suave bloco">postado <?= formatarData($en['DATA_POSTAGEM']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="texto-direita">
                                <?php require __DIR__ . '/includes/envio_acoes.php'; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php renderPaginacao($pg, $filtros); ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/rodape.php'; ?>

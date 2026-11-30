<?php
/**
 * envio_config.php - Configurações do Melhor Envio: ambiente (teste ou conta real), token de acesso,
 * dados do remetente (a loja), nota fiscal ou declaração de conteúdo, serviços e pacotes padrão.
 * Tudo fica na tabela MELHORENVIO_CONFIG do banco (nada vai para o GitHub).
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/melhorenvio_funcoes.php';

$config = configMelhorEnvio();
$erros  = [];
$teste  = null;   // resultado do "Testar conexão"

if (ehPost()) {
    if (!hash_equals(tokenLogin(), (string) ($_POST['token'] ?? ''))) {
        definirMensagem('erro', 'A página ficou aberta muito tempo. Tente de novo.');
        redirecionar('envio_config.php');
    }

    [$valores, $erros] = validarConfigMelhorEnvio($_POST, $config);
    if (empty($erros)) {
        salvarConfigMelhorEnvio($valores);
        $config = configMelhorEnvio();

        if (($_POST['acao'] ?? '') === 'testar') {
            try {
                $conta = contaMelhorEnvio($config);
                $saldo = null;
                try {
                    $saldo = saldoMelhorEnvio($config);
                } catch (MelhorEnvioErro $e) {
                    $saldo = null;
                }
                $nome  = trim(($conta['firstname'] ?? '') . ' ' . ($conta['lastname'] ?? '')) ?: ($conta['email'] ?? 'conta sem nome');
                definirMensagem('sucesso', 'Conexão OK (' . rotuloAmbiente($config['ambiente']) . '): conta ' . $nome
                    . ($saldo !== null ? ', saldo ' . formatarMoeda($saldo) : '') . '.');
            } catch (MelhorEnvioErro $e) {
                definirMensagem('erro', 'Configurações salvas, mas o teste falhou. ' . $e->getMessage());
            }
        } else {
            definirMensagem('sucesso', 'Configurações do Melhor Envio salvas.');
        }
        redirecionar('envio_config.php');
    }
    // Com erro: mostra o que a pessoa digitou (menos os tokens)
    $config = array_merge($config, array_diff_key($valores, ['token_teste' => 1, 'token_producao' => 1]));
}

$pacotes   = pacotesPadrao($config);
$pacotes[] = ['nome' => '', 'peso' => '', 'altura' => '', 'largura' => '', 'comprimento' => ''];   // linha vazia para um pacote novo
$servicos  = servicosConfigurados($config);
$todosMarcados = empty($servicos);   // nada salvo = todos (inclusive transportadoras novas)

// Lista de serviços vem do Melhor Envio (Correios, Jadlog, Loggi...); sem token ou sem internet, mostra só os Correios
$gruposServicos = [];
$avisoServicos  = '';
if (tokenAtual($config) !== '') {
    try {
        $gruposServicos = listarServicosMelhorEnvio($config);
    } catch (Throwable $ex) {
        $avisoServicos = 'Não deu para buscar as transportadoras agora (' . $ex->getMessage() . '). Mostrando só os Correios.';
    }
} else {
    $avisoServicos = 'Cole o token acima e salve para ver as outras transportadoras (Jadlog, Loggi...).';
}
if (empty($gruposServicos)) {
    foreach (ME_SERVICOS as $id => $nome) {
        $gruposServicos['Correios'][] = ['id' => $id, 'nome' => $nome];
    }
}
$idsServicos = [];
foreach ($gruposServicos as $lista) {
    foreach ($lista as $s) {
        $idsServicos[] = $s['id'];
    }
}
$num = fn($v, int $casas = 0): string => numeroCurto($v, $casas);

$tituloPagina = 'Configurar Melhor Envio';
$cssPagina    = ['cadastros.css', 'envios.css'];

require __DIR__ . '/includes/cabecalho.php';
?>

<div class="cabecalho-pagina">
    <p>Dados que o sistema usa para cotar e comprar as etiquetas no Melhor Envio.</p>
    <div class="acoes-condicao">
        <a href="envios.php" class="botao botao-secundario">Voltar aos envios</a>
    </div>
</div>

<form method="post" class="coluna-pilha" autocomplete="off">
    <input type="hidden" name="token" value="<?= e(tokenLogin()) ?>">

    <section class="cartao">
        <div class="cartao-titulo"><h2>Conta do Melhor Envio</h2></div>

        <div class="escolha-ambiente">
            <label class="opcao-frete">
                <input type="radio" name="ambiente" value="<?= ME_AMBIENTE_TESTE ?>" <?= $config['ambiente'] === ME_AMBIENTE_TESTE ? 'checked' : '' ?>>
                <span class="opcao-nome"><strong>Ambiente de teste</strong><small>sandbox.melhorenvio.com.br · saldo de mentira, para treinar</small></span>
            </label>
            <label class="opcao-frete">
                <input type="radio" name="ambiente" value="<?= ME_AMBIENTE_PRODUCAO ?>" <?= $config['ambiente'] === ME_AMBIENTE_PRODUCAO ? 'checked' : '' ?>>
                <span class="opcao-nome"><strong>Conta real</strong><small>melhorenvio.com.br · gasta o saldo de verdade</small></span>
            </label>
        </div>

        <div class="formulario-grade">
            <?php foreach ([ME_AMBIENTE_TESTE => 'Token do ambiente de teste', ME_AMBIENTE_PRODUCAO => 'Token da conta real'] as $amb => $rotulo): ?>
                <div class="campo campo-largo">
                    <label for="token_<?= $amb ?>"><?= e($rotulo) ?></label>
                    <input type="password" id="token_<?= $amb ?>" name="token_<?= $amb ?>" autocomplete="new-password"
                           placeholder="<?= $config['token_' . $amb] !== '' ? 'Salvo (' . e(tokenMascarado($config['token_' . $amb])) . '). Cole outro só para trocar.' : 'Cole aqui o token gerado no painel' ?>">
                    <?php if ($config['token_' . $amb] !== ''): ?>
                        <label class="checkbox-linha"><input type="checkbox" name="apagar_token_<?= $amb ?>" value="1"> apagar este token</label>
                    <?php endif; ?>
                    <?= erroCampo($erros, 'token_' . $amb) ?>
                </div>
            <?php endforeach; ?>
            <div class="campo">
                <label for="email_contato">E-mail da loja</label>
                <input type="email" id="email_contato" name="email_contato" value="<?= e($config['email_contato']) ?>">
                <small class="texto-suave">O Melhor Envio pede um e-mail de contato.</small>
                <?= erroCampo($erros, 'email_contato') ?>
            </div>
        </div>

        <details class="ajuda-token">
            <summary>Como pegar o token</summary>
            <ol>
                <li>Entre no Melhor Envio (para testar: <strong>sandbox.melhorenvio.com.br</strong>, que tem cadastro separado; para valer: <strong>melhorenvio.com.br</strong>).</li>
                <li>No menu, abra <strong>Integrações</strong> → <strong>Permissões de acesso</strong> (ou "Tokens").</li>
                <li>Clique em <strong>Gerar novo token</strong>, dê um nome (ex.: "Sistema Clau Dress") e marque <strong>todas as permissões</strong>.</li>
                <li>Copie o token (é um texto bem comprido) e cole no campo do ambiente certo aqui em cima.</li>
                <li>Clique em <strong>Salvar e testar conexão</strong>.</li>
            </ol>
        </details>
    </section>

    <section class="cartao">
        <div class="cartao-titulo"><h2>Remetente (de onde sai o pacote)</h2></div>
        <div class="formulario-grade">
            <div class="campo campo-largo">
                <label for="nome">Nome</label>
                <input type="text" id="nome" name="nome" maxlength="60" value="<?= e($config['nome']) ?>">
            </div>
            <div class="campo">
                <label for="documento">CPF ou CNPJ</label>
                <input type="text" id="documento" name="documento" inputmode="numeric" value="<?= e($config['documento']) ?>">
                <?= erroCampo($erros, 'documento') ?>
            </div>
            <div class="campo">
                <label for="telefone">Telefone</label>
                <input type="text" id="telefone" name="telefone" inputmode="tel" value="<?= e($config['telefone']) ?>">
            </div>
            <div class="campo">
                <label for="cep">CEP</label>
                <input type="text" id="cep" name="cep" inputmode="numeric" maxlength="9" value="<?= e(formatarCep($config['cep'])) ?>">
                <?= erroCampo($erros, 'cep') ?>
            </div>
            <div class="campo campo-largo">
                <label for="endereco">Endereço</label>
                <input type="text" id="endereco" name="endereco" value="<?= e($config['endereco']) ?>">
            </div>
            <div class="campo">
                <label for="numero">Número</label>
                <input type="text" id="numero" name="numero" maxlength="20" value="<?= e($config['numero']) ?>">
            </div>
            <div class="campo">
                <label for="complemento">Complemento</label>
                <input type="text" id="complemento" name="complemento" maxlength="60" value="<?= e($config['complemento']) ?>">
            </div>
            <div class="campo">
                <label for="bairro">Bairro</label>
                <input type="text" id="bairro" name="bairro" maxlength="60" value="<?= e($config['bairro']) ?>">
            </div>
            <div class="campo">
                <label for="cidade">Cidade</label>
                <input type="text" id="cidade" name="cidade" maxlength="60" value="<?= e($config['cidade']) ?>">
            </div>
            <div class="campo">
                <label for="uf">Estado (UF)</label>
                <input type="text" id="uf" name="uf" maxlength="2" value="<?= e($config['uf']) ?>">
                <?= erroCampo($erros, 'uf') ?>
            </div>
        </div>
    </section>

    <section class="cartao">
        <div class="cartao-titulo"><h2>Como envia</h2></div>
        <div class="grupo-lista">
            <label class="rotulo-grupo" for="documento_fiscal">Documento do pacote</label>
            <select id="documento_fiscal" name="documento_fiscal" class="select-curto">
                <option value="declaracao" <?= $config['documento_fiscal'] !== 'nfe' ? 'selected' : '' ?>>Declaração de conteúdo (sem nota)</option>
                <option value="nfe" <?= $config['documento_fiscal'] === 'nfe' ? 'selected' : '' ?>>Nota fiscal (NF-e)</option>
            </select>
            <small class="texto-suave">Com NF-e, a tela da etiqueta pede a chave da nota.</small>
        </div>

        <fieldset class="grupo-lista">
            <legend class="rotulo-grupo">Serviços que aparecem na cotação</legend>
            <input type="hidden" name="servicos_lista" value="<?= e(implode(',', $idsServicos)) ?>">
            <?php foreach ($gruposServicos as $empresa => $lista): ?>
                <span class="rotulo-empresa"><?= e($empresa) ?></span>
                <?php foreach ($lista as $s): ?>
                    <label class="linha-check">
                        <input type="checkbox" name="servicos[]" value="<?= (int) $s['id'] ?>" <?= $todosMarcados || in_array($s['id'], $servicos, true) ? 'checked' : '' ?>>
                        <?= e($s['nome']) ?><?php if (isset(ME_SERVICOS_DICA[$s['id']]) && $empresa === 'Correios'): ?> <small>— <?= e(ME_SERVICOS_DICA[$s['id']]) ?></small><?php endif; ?>
                    </label>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <?php if ($avisoServicos !== ''): ?><small class="texto-suave"><?= e($avisoServicos) ?></small><?php endif; ?>
            <small class="texto-suave">Azul, LATAM e Buslog não aparecem porque pedem para levar o pacote numa agência escolhida.</small>
            <?= erroCampo($erros, 'servicos') ?>
        </fieldset>

        <fieldset class="grupo-lista">
            <legend class="rotulo-grupo">Serviços extras (custam a mais)</legend>
            <label class="linha-check">
                <input type="checkbox" name="aviso_recebimento" value="1" <?= $config['aviso_recebimento'] === '1' ? 'checked' : '' ?>>
                Aviso de recebimento <small>— a loja recebe o comprovante da entrega</small>
            </label>
            <label class="linha-check">
                <input type="checkbox" name="mao_propria" value="1" <?= $config['mao_propria'] === '1' ? 'checked' : '' ?>>
                Mão própria <small>— só a própria cliente pode receber</small>
            </label>
        </fieldset>

        <div class="grupo-lista">
            <label class="rotulo-grupo" for="agencia_jadlog">Agência Jadlog (opcional)</label>
            <input type="text" id="agencia_jadlog" name="agencia_jadlog" class="select-curto" inputmode="numeric" maxlength="10" value="<?= e($config['agencia_jadlog']) ?>" placeholder="ex.: 12345">
            <small class="texto-suave">Só se for usar Jadlog e o Melhor Envio pedir a agência onde você deixa os pacotes. O número aparece no site do Melhor Envio ao escolher a agência.</small>
        </div>
    </section>

    <section class="cartao">
        <div class="cartao-titulo"><h2>Pacotes padrão (atalhos)</h2></div>
        <p class="texto-suave dica-pacote">Aparecem como botões na tela da etiqueta para preencher o peso e as medidas. Dá para mudar os valores em cada envio. Apague o nome para tirar um pacote.</p>
        <?= erroCampo($erros, 'pacotes') ?>
        <div class="tabela-container">
            <table class="tabela tabela-pacotes">
                <thead><tr><th>Nome</th><th>Peso (kg)</th><th>Altura (cm)</th><th>Largura (cm)</th><th>Comprimento (cm)</th></tr></thead>
                <tbody>
                    <?php foreach ($pacotes as $i => $p): ?>
                        <tr>
                            <td><input type="text" name="pacote_nome[<?= $i ?>]" maxlength="30" value="<?= e($p['nome']) ?>" placeholder="<?= $p['nome'] === '' ? 'Novo pacote' : '' ?>" aria-label="Nome do pacote"></td>
                            <td><input type="text" name="pacote_peso[<?= $i ?>]" inputmode="decimal" value="<?= e($num($p['peso'], 3)) ?>" aria-label="Peso"></td>
                            <td><input type="text" name="pacote_altura[<?= $i ?>]" inputmode="numeric" value="<?= e($num($p['altura'])) ?>" aria-label="Altura"></td>
                            <td><input type="text" name="pacote_largura[<?= $i ?>]" inputmode="numeric" value="<?= e($num($p['largura'])) ?>" aria-label="Largura"></td>
                            <td><input type="text" name="pacote_comprimento[<?= $i ?>]" inputmode="numeric" value="<?= e($num($p['comprimento'])) ?>" aria-label="Comprimento"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="formulario-acoes">
            <button type="submit" name="acao" value="salvar" class="botao botao-secundario">Salvar</button>
            <button type="submit" name="acao" value="testar" class="botao botao-primario">Salvar e testar conexão</button>
        </div>
    </section>
</form>

<?php require __DIR__ . '/includes/rodape.php'; ?>

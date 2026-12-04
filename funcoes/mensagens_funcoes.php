<?php
/**
 * mensagens_funcoes.php - Botão "Mensagem" (WhatsApp com o texto já pronto).
 *
 * O botão abre uma janelinha (JS/mensagem.js) onde dá para escolher a mensagem pronta,
 * mexer no texto se quiser e abrir o WhatsApp da cliente com tudo escrito.
 * Para mudar os textos prontos, edite as funções modelos...() abaixo.
 * Nos textos, {nome} vira o primeiro nome da cliente e {loja} vira o nome da loja.
 * Toda mensagem começa com "Paz" e termina com "Deus abençoe" (moldurarMensagem(), pedido do Teles em 2026-12-04).
 */

const MENSAGEM_ABERTURA = 'Paz';
const MENSAGEM_FECHO    = 'Deus abençoe!';

/** "Olá, Maria! ..." → "Paz, Maria! ..." e acrescenta o "Deus abençoe" no fim. Usado em todas as mensagens prontas. */
function moldurarMensagem(string $texto): string
{
    // Sem emojis: no WhatsApp eles chegavam como losango com "?" (pedido do Teles em 2026-12-04)
    $texto = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $texto);
    $texto = preg_replace('/ +([.!?,\n])/', '$1', rtrim($texto));
    if (str_starts_with($texto, 'Olá')) {
        $texto = MENSAGEM_ABERTURA . substr($texto, strlen('Olá'));
    } elseif (!str_starts_with($texto, MENSAGEM_ABERTURA)) {
        $texto = MENSAGEM_ABERTURA . '! ' . $texto;
    }
    if (!str_ends_with($texto, MENSAGEM_FECHO)) {
        $texto .= "\n\n" . MENSAGEM_FECHO;
    }
    return $texto;
}

/** Número para o link do WhatsApp: só dígitos e com o 55 do Brasil (vazio se não parecer um celular). */
function numeroWhatsapp(?string $telefone): string
{
    $numero = somenteDigitos($telefone);
    if (strlen($numero) < 10) {
        return '';
    }
    return strlen($numero) <= 11 ? '55' . $numero : $numero;
}

/** "MARIA DA SILVA" → "Maria". */
function primeiroNome(?string $nome): string
{
    $primeiro = trim(explode(' ', trim((string) $nome))[0] ?? '');
    return $primeiro === '' ? '' : mb_convert_case(mb_strtolower($primeiro), MB_CASE_TITLE);
}

/** Troca {nome} e {loja} no texto. Sem nome, "Olá, {nome}!" vira só "Olá!". */
function preencherMensagem(string $texto, string $nome): string
{
    $primeiro = primeiroNome($nome);
    if ($primeiro === '') {
        $texto = str_replace([', {nome}', ' {nome}'], '', $texto);
    }
    return moldurarMensagem(strtr($texto, ['{nome}' => $primeiro, '{loja}' => NOME_LOJA]));
}

/** Mensagens que servem para qualquer cliente (aparecem no fim da lista em todas as telas). */
function modelosGerais(): array
{
    return [
        'Novidades na loja'  => "Olá, {nome}! Aqui é da {loja}.\nChegaram peças novas que são a sua cara! Quer que eu te mande umas fotos?",
        'Agradecimento'      => "Olá, {nome}! Aqui é da {loja}. Obrigada pela preferência! Qualquer coisa que precisar, é só chamar!",
        'Escrever do zero'   => "Olá, {nome}! Aqui é da {loja}. ",
    ];
}

function modelosAniversario(): array
{
    return [
        'Parabéns' => "Olá, {nome}! Toda a equipe da {loja} deseja um feliz aniversário! "
                    . "Que seu dia seja lindo e cheio de alegrias!\n\n"
                    . "Você já faz parte do nosso grupo VIP? Se ainda não, é só me avisar que eu te coloco!\n"
                    . "E continue acompanhando a gente no Instagram: somos uma loja só on-line e é lá que mostramos todas as novidades.",
    ] + modelosGerais();
}

/** Lembrete das peças que a cliente levou em condição. */
function modelosCondicao(array $pecas, float $total, string $desde): array
{
    $lista = [];
    foreach ($pecas as $p) {
        $tam     = trim((string) ($p['TAMANHO'] ?? ''));
        $lista[] = '• ' . formatarQuantidade($p['QUANT']) . 'x ' . trim((string) $p['DESCRICAO']) . ($tam !== '' ? ' (tam. ' . $tam . ')' : '');
    }
    $pecasTexto = $lista ? "\n" . implode("\n", $lista) . "\n" : ' ';

    return [
        'Lembrete da condição' => "Olá, {nome}! Aqui é da {loja}. Passando para lembrar das peças que você levou em condição"
                                . ($desde !== '' ? ' no dia ' . formatarData($desde) : '') . ':' . $pecasTexto
                                . 'Total: ' . formatarMoeda($total) . ".\nVai ficar com elas? Qualquer dúvida estou à disposição.",
    ] + modelosGerais();
}

/**
 * Compra na live (condição): peças com o valor de cada uma, total já com o frete e pergunta Pix ou cartão.
 * O frete entra no total, mas o valor dele não aparece (texto aprovado pelo Teles em 2026-12-03).
 */
function modelosLive(array $itens, float $totalProdutos, float $frete, float $desconto = 0): array
{
    $lista = [];
    foreach ($itens as $p) {
        $tam     = trim((string) ($p['TAMANHO'] ?? ''));
        $lista[] = '• ' . formatarQuantidade($p['QUANT']) . 'x ' . trim((string) $p['DESCRICAO']) . ($tam !== '' ? ' (tam. ' . $tam . ')' : '')
                 . ': ' . formatarMoeda($p['PRECO_TOTAL'] ?? 0);
    }
    $texto = "Olá, {nome}! Aqui é da {loja}.\nObrigada pela sua compra na nossa live!\n\n";
    if ($lista) {
        $texto .= "Suas peças:\n" . implode("\n", $lista) . "\n";
    }
    if ($desconto > 0.004) {
        $texto .= 'Desconto: ' . formatarMoeda($desconto) . "\n";
    }
    $texto .= 'Total: ' . formatarMoeda($totalProdutos + $frete) . ($frete > 0.004 ? ' (frete já incluso)' : '') . "\n\n"
            . 'Como você prefere pagar: Pix ou cartão?';

    return ['Compra na live (Pix ou cartão)' => $texto];
}

/** Agradecimento pela compra (detalhe da venda). */
function modelosVenda(int $codigoVenda, float $total, string $data): array
{
    return [
        'Obrigada pela compra' => "Olá, {nome}! Aqui é da {loja}. Muito obrigada pela sua compra"
                                . ($data !== '' ? ' do dia ' . formatarData($data) : '') . ' (' . formatarMoeda($total) . ")!\n"
                                . 'Esperamos que você ame as peças. Qualquer coisa, é só chamar!',
    ] + modelosGerais();
}

/** Lembrete do crediário (mesmo texto que já existia no botão "Lembrar no WhatsApp"). */
function modelosCrediario(float $valor, int $atraso, ?string $proximoVencimento): array
{
    $proximo = $proximoVencimento ? ' (vence em ' . formatarData($proximoVencimento) . ')' : '';
    $modelos = [];
    if ($atraso > 0) {
        $modelos['Parcela em atraso'] = 'Olá, {nome}! Aqui é da {loja}. Passando para lembrar que há ' . formatarMoeda($valor)
                                      . ' do seu crediário em atraso. Qualquer dúvida estamos à disposição.';
    }
    $modelos['Próxima parcela'] = 'Olá, {nome}! Aqui é da {loja}. Passando para lembrar da próxima parcela do seu crediário'
                                . $proximo . '. Qualquer dúvida estamos à disposição.';
    return $modelos + modelosGerais();
}

/**
 * Botão que abre a janela da mensagem.
 * $modelos = ['Título' => 'texto com {nome}', ...] (o primeiro já vem escolhido).
 * Sem celular no cadastro o botão continua funcionando: o WhatsApp pede para escolher o contato.
 */
function botaoMensagem(?string $telefone, ?string $nome, array $modelos, bool $pequeno = true, string $rotulo = 'Mensagem'): string
{
    $nome  = trim((string) $nome);
    $dados = [
        'nome'     => $nome,
        'numero'   => numeroWhatsapp($telefone),
        'telefone' => $telefone ? formatarTelefone($telefone) : '',
        'modelos'  => [],
    ];
    foreach ($modelos as $titulo => $texto) {
        $dados['modelos'][] = ['titulo' => $titulo, 'texto' => preencherMensagem($texto, $nome)];
    }

    $titulo = $dados['numero'] !== ''
        ? 'Mandar mensagem pronta no WhatsApp'
        : 'Sem celular no cadastro: o WhatsApp vai pedir para escolher o contato';

    return '<button type="button" class="botao botao-whatsapp' . ($pequeno ? ' botao-pequeno' : '') . '"'
         . ' data-mensagem="' . e(json_encode($dados, JSON_UNESCAPED_UNICODE)) . '" title="' . e($titulo) . '">'
         . icone('whatsapp', $pequeno ? 14 : 16) . ($rotulo !== '' ? ' ' . e($rotulo) : '') . '</button>';
}

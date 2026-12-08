<?php
/**
 * notas_funcoes.php
 * Nota de venda NÃO fiscal (cupom para impressora térmica de 80 mm) e comprovante de baixa do crediário.
 *
 * A impressão é feita pelo navegador (admin/nota.php), no formato de bobina de 80 mm, sempre em preto no branco
 * (mesmo com o tema escuro ligado). Os dados da loja que aparecem no topo do cupom ficam nas constantes abaixo:
 * preencha o que quiser mostrar e deixe '' no que não quiser.
 */

require_once __DIR__ . '/vendas_funcoes.php';
require_once __DIR__ . '/crediario_funcoes.php';
require_once __DIR__ . '/cancelamento_funcoes.php';

// ---------- Dados da loja no topo do cupom (edite à vontade) ----------
const NOTA_LOJA_LINHAS = [
    // 'Rua Exemplo, 123 - Centro',
    // 'Cidade - UF',
    // 'Tel/WhatsApp: (00) 00000-0000',
    // 'Instagram: @claudress',
];
const NOTA_MENSAGEM_FINAL = 'Obrigada pela preferência!';
const NOTA_AVISO_FISCAL   = 'DOCUMENTO SEM VALOR FISCAL';

// ---------- Leitura dos dados ----------

/** Nome e CPF da cliente (CPF formatado) ou null quando a venda não tem cliente. */
function clienteParaNota(?int $clienteId): ?array
{
    if (!$clienteId) {
        return null;
    }
    $c = buscarCliente($clienteId);
    if ($c === null) {
        return null;
    }
    $contatos = contatosDoCliente($clienteId);
    $telefone = $contatos[CONTATO_WHATSAPP] ?? ($contatos[CONTATO_CELULAR] ?? '');
    return [
        'nome'     => trim((string) $c['NOME']),
        'cpf'      => trim((string) $c['CPF']) !== '' ? formatarCpf((string) $c['CPF']) : '',
        'telefone' => trim($telefone) !== '' ? formatarTelefone($telefone) : '',
        'endereco' => linhasEnderecoNota(
            (string) ($c['ENDERECO'] ?? ''),
            $c['NUMERO'] === null ? '' : (string) $c['NUMERO'],
            (string) ($c['COMPLEMENTO'] ?? ''),
            (string) ($c['BAIRRO'] ?? ''),
            (string) ($c['CIDADE'] ?? ''),
            (string) ($c['UF'] ?? ''),
            (string) ($c['CEP'] ?? '')
        ),
        // Observação do cadastro (no sistema antigo era usada para ponto de referência da entrega)
        'obs'      => trim((string) preg_replace('/\s+/u', ' ', (string) ($c['OBS'] ?? ''))),
    ];
}

/**
 * Endereço em até 3 linhas para o cupom: "Rua, nº - complemento" / "Bairro - Cidade/UF" / "CEP 00000-000".
 * Só entra o que estiver preenchido; sem rua nem CEP devolve [].
 */
function linhasEnderecoNota(string $rua, string $numero, string $complemento, string $bairro, string $cidade, string $uf, string $cep): array
{
    $rua = trim($rua); $numero = trim($numero); $complemento = trim($complemento);
    $bairro = trim($bairro); $cidade = trim($cidade); $uf = mb_strtoupper(trim($uf));
    $cepDigitos = preg_replace('/\D/', '', $cep);

    $linha1 = '';
    if ($rua !== '') {
        $linha1 = $rua . ', ' . ($numero !== '' && $numero !== '0' ? $numero : 's/n');
    } elseif ($numero !== '' && $numero !== '0') {
        $linha1 = 'Nº ' . $numero;
    }
    if ($complemento !== '') {
        $linha1 = $linha1 !== '' ? $linha1 . ' - ' . $complemento : $complemento;
    }
    $cidadeUf = $cidade . ($uf !== '' ? ($cidade !== '' ? '/' : '') . $uf : '');
    $linha2 = $bairro . ($bairro !== '' && $cidadeUf !== '' ? ' - ' : '') . $cidadeUf;
    $linha3 = $cepDigitos !== '' ? 'CEP ' . formatarCep($cepDigitos) : '';

    return array_values(array_filter([$linha1, $linha2, $linha3], fn($l) => $l !== ''));
}

/**
 * Endereço de entrega para a nota, quando a venda vai ser enviada: o "outro endereço" escolhido na Nova venda
 * (ENTREGA_VENDA) ou, se o frete foi calculado/etiqueta gerada para o cadastro, o endereço do cadastro.
 * Null quando é venda de balcão. Chaves: linhas (texto pronto, até 3 linhas), outro (bool), servico.
 */
function enderecoEntregaParaNota(array $venda): ?array
{
    $vendaId = (int) $venda['CODIGO_VENDA'];
    if ((int) ($venda['CODIGO_CLIENTE'] ?? 0) <= 0) {
        return null;
    }
    require_once __DIR__ . '/melhorenvio_funcoes.php';
    try {
        $outro  = entregaDaVenda($vendaId) !== null;
        $frete  = freteEscolhidoDaVenda($vendaId);
        $envios = enviosDaVenda($vendaId);
    } catch (Throwable $ex) {
        return null;   // nota nunca deixa de sair por causa disso
    }
    if (!$outro && $frete === null && empty($envios)) {
        return null;
    }
    $d = destinatarioDaVenda($venda);
    if ($d === null || ($d['endereco'] === '' && $d['cep'] === '')) {
        return null;
    }
    $servico = $frete !== null ? nomeServicoEnvio((string) $frete['SERVICO_NOME']) : (!empty($envios) ? nomeServicoEnvio((string) $envios[0]['SERVICO_NOME']) : '');
    return [
        'linhas'  => linhasEnderecoNota((string) $d['endereco'], (string) $d['numero'], (string) ($d['complemento'] ?? ''), (string) ($d['bairro'] ?? ''), (string) ($d['cidade'] ?? ''), (string) ($d['uf'] ?? ''), (string) $d['cep']),
        'outro'   => $outro,
        'servico' => $servico,
    ];
}

/**
 * Tudo o que vai na nota de uma venda. Null se a venda não existir.
 * Chaves: venda, itens, pagamentos (sem as linhas de parcela), parcelas (crediário), cliente, vendedor,
 *         credito, desconto, cancelada, condicao, titulo.
 */
function dadosNotaVenda(int $id): ?array
{
    $venda = buscarVenda($id);
    if ($venda === null) {
        return null;
    }

    $itens    = itensDaVenda($id);
    $parcelas = parcelasDaVenda($id);
    $credito  = creditoUsadoNaVenda($id);

    // Pagamentos: as linhas do crediário viram um total só ("Crediário 3x") e as parcelas são listadas à parte
    $pagamentos = [];
    $totalCrediario = 0.0;
    foreach (pagamentosDaVenda($id) as $p) {
        if (ehFormaCrediario((string) $p['TIPO_FORMA_PGTO'])) {
            $totalCrediario += (float) $p['VALOR'];
            continue;
        }
        $rotulo = rotuloFormaPagamento($p['TIPO_FORMA_PGTO']);
        $bandeira = trim((string) $p['BANDEIRA']);
        $pagamentos[] = ['rotulo' => $rotulo . ($bandeira !== '' ? ' (' . $bandeira . ')' : ''), 'valor' => (float) $p['VALOR']];
    }
    if (!empty($parcelas)) {
        $totalCrediario = array_sum(array_map(fn($p) => (float) $p['VALOR'], $parcelas));
    }
    if ($totalCrediario > 0) {
        $qtd = !empty($parcelas) ? count($parcelas) : 0;
        $pagamentos[] = ['rotulo' => 'Crediário' . ($qtd > 0 ? ' ' . $qtd . 'x' : ''), 'valor' => $totalCrediario];
    }

    $vendedores = array_unique(array_filter(array_map(fn($i) => trim((string) $i['VENDEDOR']), $itens)));
    $status     = trim((string) $venda['STATUS_VENDA']);

    $titulo = 'NOTA DE VENDA';
    if ($status === STATUS_CONDICAO || $status === STATUS_CONDICAO_CANCELADA || $status === STATUS_CONDICAO_FINALIZADA) {
        $titulo = 'CONDIÇÃO (PEÇAS SEPARADAS)';
    }

    return [
        'venda'      => $venda,
        'itens'      => $itens,
        'pagamentos' => $pagamentos,
        'parcelas'   => $parcelas,
        'cliente'    => clienteParaNota($venda['CODIGO_CLIENTE'] !== null ? (int) $venda['CODIGO_CLIENTE'] : null),
        'vendedor'   => implode(', ', $vendedores),
        'credito'    => $credito,
        'desconto'   => max(0, (float) $venda['DESCONTO'] - $credito),
        'frete'      => (float) ($venda['VALOR_FRETE'] ?? 0),
        'frete_incluso' => freteIncluidoNoPagamento($venda),
        'entrega'    => enderecoEntregaParaNota($venda),
        'cancelada'  => $status === STATUS_VENDA_CANCELADA,
        'condicao'   => $status === STATUS_CONDICAO,
        'titulo'     => $titulo,
    ];
}

/**
 * Dados do comprovante de uma baixa de parcela do crediário. Null se a parcela não existir.
 * Chaves: parcela, venda, cliente, devido (quanto a parcela valia na hora da baixa), pago, diferenca
 *         (devido - pago: > 0 faltou, < 0 pagou a mais), ajuste (texto), carne (todas as parcelas),
 *         restantes (parcelas em aberto), saldo (falta pagar do carnê), paga (bool).
 */
function dadosComprovanteBaixa(int $parcelaId): ?array
{
    $p = buscarParcela($parcelaId);
    if ($p === null) {
        return null;
    }
    $venda = buscarVenda((int) $p['CODIGO_VENDA']);
    $paga  = $p['STATUS'] === PARCELA_PAGA;

    // Quanto a parcela valia antes da baixa: o AJUSTES guarda o valor de antes quando a cliente pagou outro valor
    $abatido = (float) $p['VALOR_ABATIDO'];
    $ajustes = $p['AJUSTES'] ? json_decode((string) $p['AJUSTES'], true) : null;
    $valorAntes = is_array($ajustes) && isset($ajustes['valor_antes']) ? $ajustes['valor_antes'] / 100 : (float) $p['VALOR'];
    $devido = round($valorAntes - $abatido, 2);
    $pago   = round((float) $p['VALOR_PAGO'], 2);
    $diferenca = round($devido - $pago, 2);

    $ajuste = '';
    if ($paga && abs($diferenca) >= 0.005) {
        if ($diferenca > 0) {
            $ajuste = 'Faltaram ' . formatarMoeda($diferenca) . ', somados às próximas parcelas.';
            if (is_array($ajustes) && !empty($ajustes['criada'])) {
                $ajuste = 'Faltaram ' . formatarMoeda($diferenca) . ': foi criada uma parcela nova.';
            }
        } else {
            $ajuste = 'Pagou ' . formatarMoeda(-$diferenca) . ' a mais, descontado das próximas parcelas.';
        }
    }

    $carne     = parcelasDaVenda((int) $p['CODIGO_VENDA']);
    $restantes = array_values(array_filter($carne, fn($c) => $c['STATUS'] === PARCELA_ABERTA));
    $saldo     = round(array_sum(array_map('saldoParcela', $restantes)), 2);

    return [
        'parcela'   => $p,
        'venda'     => $venda,
        'cliente'   => clienteParaNota($p['CODIGO_CLIENTE'] !== null ? (int) $p['CODIGO_CLIENTE'] : ($venda['CODIGO_CLIENTE'] ?? null)),
        'devido'    => $devido,
        'pago'      => $pago,
        'diferenca' => $diferenca,
        'ajuste'    => $ajuste,
        'carne'     => $carne,
        'restantes' => $restantes,
        'saldo'     => $saldo,
        'paga'      => $paga,
    ];
}

/** Endereço da nota para imprimir: nota.php?venda=ID ou nota.php?parcela=ID ($auto = já abre a impressão). */
function urlNota(string $tipo, int $id, bool $auto = false): string
{
    return 'nota.php?' . http_build_query([$tipo => $id] + ($auto ? ['auto' => 1] : []));
}

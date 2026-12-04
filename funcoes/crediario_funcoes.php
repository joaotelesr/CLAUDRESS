<?php
/**
 * crediario_funcoes.php
 * Crediário da loja: a cliente leva as peças e paga em parcelas mensais (carnê).
 *
 * Como funciona:
 *   - Na Nova venda, "Crediário" é uma forma de pagamento: escolhe o número de parcelas (1 a 12) e o 1º vencimento.
 *     Pode ser combinado com outra forma (ex.: entrada em dinheiro + resto no crediário).
 *   - A venda é gravada como 'Finalizado' (as peças saem do estoque e a venda conta no dia em que foi feita,
 *     igual ao cartão de crédito). Em FORMA_PAGAMENTO_VENDA fica uma linha por parcela (forma CREDIÁRIO,
 *     PARCELA = nº da parcela, DAT_VENC = vencimento), como o sistema atual faz com parcelas.
 *   - O controle do que já foi pago fica na tabela própria CREDIARIO_PARCELA (criada sozinha).
 *     Situações: 'Aberta' (a receber), 'Paga' (baixa feita) e 'Abatida' (cancelada por devolução das peças).
 *   - Baixa: marca a parcela como paga, com a data, a forma e o VALOR que a cliente pagou. Dá para desfazer.
 *     Pagou menos: o que faltou é dividido igualmente entre as parcelas seguintes em aberto (se era a última,
 *     é criada uma parcela nova um mês depois). Pagou a mais: o excesso é descontado igualmente das seguintes.
 *     A soma das parcelas continua igual ao valor do crediário; VALOR_ORIGINAL guarda o valor de antes e
 *     AJUSTES (na parcela paga) guarda o que foi recalculado, para o "Desfazer baixa" voltar tudo.
 *   - Atrasada = parcela em aberto com vencimento antes de hoje. Não há juros nem multa automáticos.
 *   - Devolução (tipo 'Devolucao') de uma venda no crediário: o valor devolvido é abatido das parcelas
 *     em aberto, da última para a primeira; só o que passar disso é devolvido em dinheiro/Pix.
 *     Troca não mexe nas parcelas (o crédito vai para a venda nova e a cliente continua devendo o carnê).
 *   - Crediário do sistema antigo: as parcelas que ainda estavam em aberto lá (FORMA_PAGAMENTO_VENDA, forma
 *     CREDIÁRIO, sem data de pagamento) são copiadas uma vez para esta tabela (ver importarCrediarioAntigo) e
 *     passam a ter baixa aqui. A tabela antiga não é alterada. Parcelas de ACORDO (renegociação) do sistema
 *     antigo não têm venda: o carnê delas usa CODIGO_VENDA = -nº do acordo (ex.: acordo 7087 = -7087).
 *   - Venda cancelada (cancelamento_funcoes.php): as parcelas em aberto viram 'Cancelada' e o carnê some desta tela.
 */

require_once __DIR__ . '/pagamentos_funcoes.php';
require_once __DIR__ . '/clientes_funcoes.php';

const TIPO_CREDIARIO           = 'CREDIÁRIO';   // nome da forma em FORMA_PAGAMENTO (igual ao sistema atual)
const CREDIARIO_FORMA_VIRTUAL  = -1;            // id usado se a loja não tiver a forma CREDIÁRIO cadastrada
const CREDIARIO_MAX_PARCELAS   = 12;
const CREDIARIO_MAX_DIAS_1VENC = 90;            // o 1º vencimento pode ser no máximo 90 dias depois da venda

const PARCELA_ABERTA  = 'Aberta';
const PARCELA_PAGA    = 'Paga';
const PARCELA_ABATIDA = 'Abatida';

const FORMAS_RECEBIMENTO_CREDIARIO = ['Dinheiro', 'Pix', 'Cartão de débito', 'Cartão de crédito', 'Depósito'];

const SITUACOES_CREDIARIO = [
    'aberto'   => 'Em aberto',
    'atrasado' => 'Com parcela atrasada',
    'quitado'  => 'Quitados',
    'todos'    => 'Todos',
];

// Reembolso gravado na devolução quando todo o valor foi abatido das parcelas
const REEMBOLSO_ABATIDO_CREDIARIO = 'Abatido no crediário';

// ---------- Tabela ----------

/**
 * Cria a tabela de parcelas se ainda não existir (MySQL ou SQLite dos testes).
 * Atenção: no MySQL o CREATE TABLE encerra a transação aberta, então chame ANTES de emTransacao().
 */
function garantirTabelasCrediario(): void
{
    static $pronto = false;
    if ($pronto) {
        return;
    }

    $sqlite = conectar()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $id     = $sqlite ? 'ID INTEGER PRIMARY KEY AUTOINCREMENT' : 'ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $fim    = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    conectar()->exec(
        "CREATE TABLE IF NOT EXISTS CREDIARIO_PARCELA (
            $id,
            CODIGO_VENDA           INT           NOT NULL,
            CODIGO_CLIENTE         INT           NULL,
            NUMERO                 INT           NOT NULL,
            TOTAL_PARCELAS         INT           NOT NULL,
            VENCIMENTO             DATE          NOT NULL,
            VALOR                  DECIMAL(12,2) NOT NULL,
            VALOR_ABATIDO          DECIMAL(12,2) NOT NULL DEFAULT 0,
            STATUS                 VARCHAR(20)   NOT NULL,
            DATA_PAGAMENTO         DATE          NULL,
            VALOR_PAGO             DECIMAL(12,2) NULL,
            FORMA_RECEBIMENTO      VARCHAR(30)   NULL,
            OBSERVACAO             VARCHAR(255)  NULL,
            BAIXADO_EM             DATETIME      NULL,
            ID_DEVOLUCAO           INT           NULL,
            CODIGO_PAGAMENTO_VENDA INT           NULL,
            CRIADO_EM              DATETIME      NOT NULL,
            VALOR_ORIGINAL         DECIMAL(12,2) NULL,
            AJUSTES                TEXT          NULL,
            ID_PARCELA_ANTIGA      INT           NULL,
            DOCUMENTO_ANTIGO       VARCHAR(30)   NULL
        )$fim"
    );

    // Tabela criada por versão anterior: acrescenta as colunas que faltam (recálculo e crediário antigo).
    // Criar coluna encerra uma transação aberta no MySQL, então nesse caso fica para a próxima página.
    $colunasOk = true;
    foreach ([
        'VALOR_ORIGINAL'    => 'DECIMAL(12,2) NULL',
        'AJUSTES'           => 'TEXT NULL',
        'ID_PARCELA_ANTIGA' => 'INT NULL',
        'DOCUMENTO_ANTIGO'  => 'VARCHAR(30) NULL',
    ] as $coluna => $tipo) {
        try {
            conectar()->query("SELECT $coluna FROM CREDIARIO_PARCELA WHERE 1 = 0");
        } catch (PDOException $e) {
            if (conectar()->inTransaction()) {
                $colunasOk = false;
                continue;
            }
            conectar()->exec("ALTER TABLE CREDIARIO_PARCELA ADD COLUMN $coluna $tipo");
        }
    }

    if (!$sqlite) {
        // Índices (ignora o erro se já existirem)
        foreach ([
            'CREATE INDEX idx_cred_venda ON CREDIARIO_PARCELA (CODIGO_VENDA)',
            'CREATE INDEX idx_cred_cliente ON CREDIARIO_PARCELA (CODIGO_CLIENTE)',
            'CREATE INDEX idx_cred_status_venc ON CREDIARIO_PARCELA (STATUS, VENCIMENTO)',
            'CREATE INDEX idx_cred_antiga ON CREDIARIO_PARCELA (ID_PARCELA_ANTIGA)',
        ] as $sql) {
            try {
                conectar()->exec($sql);
            } catch (PDOException $e) {
                // índice já existe
            }
        }
    }

    if (!$colunasOk) {
        return;   // tenta de novo na próxima página (fora da transação)
    }
    importarCrediarioAntigo();

    $pronto = true;
}

/**
 * Parcelas do crediário do sistema antigo que ainda estavam EM ABERTO entram nesta tabela (uma vez só cada:
 * o código da linha antiga fica em ID_PARCELA_ANTIGA). A tabela antiga não é alterada.
 *
 * No sistema antigo cada parcela é uma linha de FORMA_PAGAMENTO_VENDA com a forma CREDIÁRIO; em aberto =
 * sem Cred_DAT_PAGAMENTO. Ficam de fora:
 *   - parcelas de vendas canceladas (eram lixo do sistema antigo);
 *   - linhas gravadas por este sistema (já têm parcela aqui, ligada por CODIGO_PAGAMENTO_VENDA, ou a venda já
 *     tem carnê feito aqui).
 * Parcelas de acordo (renegociação, CODIGO_VENDA = 0 no sistema antigo) formam um carnê por acordo, com
 * CODIGO_VENDA = -nº do acordo. Restos de pagamento parcial ("Gerada Parcial") entram como parcela normal.
 * Os números das parcelas são refeitos (1, 2, 3...) pela ordem de vencimento dentro de cada carnê.
 */
function importarCrediarioAntigo(): void
{
    $pdo = conectar();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && !getenv('CLAUDRESS_TESTE_CREDIARIO_ANTIGO')) {
        return;   // testes automáticos: não há sistema antigo
    }

    try {
        $antigas = consultar(
            "SELECT f.CODIGO, f.CODIGO_CLIENTE, f.CODIGO_VENDA, f.CODIGO_ACORDO, f.NUMERO_DOCUMENTO, f.DAT_VENC, f.VALOR,
                    v.DATA AS DATA_VENDA, v.CODIGO_CLIENTE AS CLIENTE_VENDA
               FROM FORMA_PAGAMENTO_VENDA f
               LEFT JOIN VENDAS v ON v.CODIGO_VENDA = f.CODIGO_VENDA
              WHERE f.TIPO_FORMA_PGTO IN ('CREDIÁRIO', 'CREDIARIO')
                AND f.Cred_DAT_PAGAMENTO IS NULL
                AND f.VALOR > 0
                AND f.DAT_VENC IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM CREDIARIO_PARCELA x WHERE x.ID_PARCELA_ANTIGA = f.CODIGO)
                AND NOT EXISTS (SELECT 1 FROM CREDIARIO_PARCELA x WHERE x.CODIGO_PAGAMENTO_VENDA = f.CODIGO)"
        );
    } catch (PDOException $e) {
        return;   // banco sem as colunas do sistema antigo
    }
    if (empty($antigas)) {
        return;
    }

    // Agrupa por carnê: venda (CODIGO_VENDA > 0) ou acordo (-nº do acordo)
    $carnes = [];
    foreach ($antigas as $a) {
        $venda = (int) $a['CODIGO_VENDA'];
        if ($venda > 0) {
            if ($a['DATA_VENDA'] === null) {
                continue;   // venda não existe mais
            }
            $carne = $venda;
        } else {
            $acordo = (int) $a['CODIGO_ACORDO'];
            if ($acordo <= 0) {
                continue;   // sem venda e sem acordo: não dá para saber de onde veio
            }
            $carne = -$acordo;
        }
        $carnes[$carne][] = $a;
    }
    if (empty($carnes)) {
        return;
    }

    // Vendas canceladas e vendas com carnê feito neste sistema ficam de fora
    $vendas = array_values(array_filter(array_keys($carnes), fn($c) => $c > 0));
    if (!empty($vendas)) {
        $marcas = implode(',', array_fill(0, count($vendas), '?'));
        foreach (consultar("SELECT CODIGO_VENDA FROM VENDAS WHERE CODIGO_VENDA IN ($marcas) AND STATUS_VENDA = 'Cancelado'", $vendas) as $l) {
            unset($carnes[(int) $l['CODIGO_VENDA']]);
        }
        foreach (consultar("SELECT DISTINCT CODIGO_VENDA FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA IN ($marcas) AND ID_PARCELA_ANTIGA IS NULL", $vendas) as $l) {
            unset($carnes[(int) $l['CODIGO_VENDA']]);
        }
    }
    if (empty($carnes)) {
        return;
    }

    $grava = function () use ($carnes) {
        $agora = date('Y-m-d H:i:s');
        foreach ($carnes as $carne => $parcelas) {
            usort($parcelas, fn($a, $b) => strcmp((string) $a['DAT_VENC'], (string) $b['DAT_VENC']) ?: ((int) $a['CODIGO'] <=> (int) $b['CODIGO']));
            $ja    = (int) consultarValor('SELECT COALESCE(MAX(NUMERO), 0) FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v', [':v' => $carne]);
            $total = $ja + count($parcelas);
            foreach ($parcelas as $i => $a) {
                $cliente = $a['CODIGO_CLIENTE'] !== null ? (int) $a['CODIGO_CLIENTE'] : ($a['CLIENTE_VENDA'] !== null ? (int) $a['CLIENTE_VENDA'] : null);
                $criado  = $carne > 0 && $a['DATA_VENDA'] ? substr((string) $a['DATA_VENDA'], 0, 10) . ' 00:00:00' : $agora;
                executar(
                    'INSERT INTO CREDIARIO_PARCELA
                        (CODIGO_VENDA, CODIGO_CLIENTE, NUMERO, TOTAL_PARCELAS, VENCIMENTO, VALOR, VALOR_ABATIDO, STATUS,
                         CODIGO_PAGAMENTO_VENDA, CRIADO_EM, OBSERVACAO, ID_PARCELA_ANTIGA, DOCUMENTO_ANTIGO)
                     VALUES (:venda, :cliente, :num, :total, :venc, :valor, 0, :status, NULL, :criado, NULL, :antiga, :doc)',
                    [
                        ':venda' => $carne, ':cliente' => $cliente, ':num' => $ja + $i + 1, ':total' => $total,
                        ':venc' => substr((string) $a['DAT_VENC'], 0, 10), ':valor' => paraBanco((float) $a['VALOR']),
                        ':status' => PARCELA_ABERTA, ':criado' => $criado, ':antiga' => (int) $a['CODIGO'],
                        ':doc' => mb_substr((string) $a['NUMERO_DOCUMENTO'], 0, 30),
                    ]
                );
            }
            if ($ja > 0) {
                executar('UPDATE CREDIARIO_PARCELA SET TOTAL_PARCELAS = :t WHERE CODIGO_VENDA = :v', [':t' => $total, ':v' => $carne]);
            }
        }
    };

    if (conectar()->inTransaction()) {
        $grava();
    } else {
        emTransacao($grava);
    }
}

/** O carnê é de um acordo do sistema antigo (sem venda)? */
function carneDeAcordo(int $codigoVenda): bool
{
    return $codigoVenda < 0;
}

/** Nome do carnê para mostrar: "venda #123" ou "acordo nº 7087 (sistema antigo)". */
function rotuloCarne(int $codigoVenda): string
{
    return carneDeAcordo($codigoVenda)
        ? 'acordo nº ' . (-$codigoVenda) . ' (sistema antigo)'
        : 'venda #' . $codigoVenda;
}

// ---------- Regras de cálculo ----------

/** É a forma crediário? (aceita com e sem acento) */
function ehFormaCrediario(?string $tipo): bool
{
    $t = mb_strtoupper(trim((string) $tipo));
    return $t === TIPO_CREDIARIO || $t === 'CREDIARIO';
}

/** Soma meses a uma data mantendo o dia (31/01 + 1 mês = 28 ou 29/02). */
function somarMeses(string $data, int $meses): string
{
    $d   = new DateTime($data);
    $dia = (int) $d->format('d');
    $d->modify('first day of this month')->modify("+$meses months");
    $ultimo = (int) $d->format('t');
    $d->setDate((int) $d->format('Y'), (int) $d->format('m'), min($dia, $ultimo));
    return $d->format('Y-m-d');
}

/** 1º vencimento sugerido: um mês depois de hoje. */
function primeiroVencimentoPadrao(): string
{
    return somarMeses(date('Y-m-d'), 1);
}

/**
 * Divide o valor em parcelas mensais. Os centavos que sobram ficam na 1ª parcela.
 * Ex.: R$ 100,00 em 3x → 33,34 + 33,33 + 33,33.
 * Devolve [['numero' => 1, 'valor_cent' => 3334, 'vencimento' => 'AAAA-MM-DD'], ...]
 */
function calcularParcelas(int $totalCent, int $quantidade, string $primeiroVencimento): array
{
    $quantidade = max(1, $quantidade);
    $base  = intdiv($totalCent, $quantidade);
    $resto = $totalCent - $base * $quantidade;

    $parcelas = [];
    for ($n = 1; $n <= $quantidade; $n++) {
        $parcelas[] = [
            'numero'     => $n,
            'valor_cent' => $base + ($n === 1 ? $resto : 0),
            'vencimento' => somarMeses($primeiroVencimento, $n - 1),
        ];
    }
    return $parcelas;
}

/** Saldo de uma parcela (valor menos o que foi abatido por devolução). */
function saldoParcela(array $p): float
{
    return round((float) $p['VALOR'] - (float) $p['VALOR_ABATIDO'], 2);
}

/** Dias de atraso de uma parcela em aberto (0 se ainda não venceu ou se não está em aberto). */
function diasDeAtraso(array $p, ?string $hoje = null): int
{
    if ($p['STATUS'] !== PARCELA_ABERTA) {
        return 0;
    }
    $hoje = $hoje ?? date('Y-m-d');
    $venc = substr((string) $p['VENCIMENTO'], 0, 10);
    if ($venc >= $hoje) {
        return 0;
    }
    return (int) (new DateTime($venc))->diff(new DateTime($hoje))->days;
}

// ---------- Gravação (chamadas dentro da transação da venda) ----------

/**
 * Grava as parcelas de uma venda. Deve rodar dentro da transação de registrarVenda()
 * (a tabela já precisa existir: garantirTabelasCrediario() é chamada antes da transação).
 * $parcelas = saída de calcularParcelas(); $idsPagamento = [numero => FORMA_PAGAMENTO_VENDA.CODIGO].
 */
function gravarParcelasCrediario(int $vendaId, ?int $clienteId, array $parcelas, array $idsPagamento = []): void
{
    $total = count($parcelas);
    foreach ($parcelas as $p) {
        executar(
            'INSERT INTO CREDIARIO_PARCELA
                (CODIGO_VENDA, CODIGO_CLIENTE, NUMERO, TOTAL_PARCELAS, VENCIMENTO, VALOR, VALOR_ABATIDO, STATUS,
                 CODIGO_PAGAMENTO_VENDA, CRIADO_EM)
             VALUES (:venda, :cliente, :num, :total, :venc, :valor, 0, :status, :fpv, :criado)',
            [
                ':venda' => $vendaId, ':cliente' => $clienteId, ':num' => $p['numero'], ':total' => $total,
                ':venc' => $p['vencimento'], ':valor' => paraBanco($p['valor_cent'] / 100),
                ':status' => PARCELA_ABERTA, ':fpv' => $idsPagamento[$p['numero']] ?? null,
                ':criado' => date('Y-m-d H:i:s'),
            ]
        );
    }
}

/**
 * Devolução de peças de uma venda no crediário: abate o valor das parcelas em aberto, da última para a primeira.
 * Deve rodar dentro da transação da devolução. Devolve quantos centavos foram abatidos (0 se a venda
 * não é crediário ou se já está tudo pago).
 */
function abaterCrediarioPorDevolucao(int $vendaId, int $valorCent, int $devolucaoId): int
{
    if ($valorCent <= 0) {
        return 0;
    }

    $abertas = consultar(
        'SELECT * FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v AND STATUS = :s ORDER BY NUMERO DESC',
        [':v' => $vendaId, ':s' => PARCELA_ABERTA]
    );

    $restante = $valorCent;
    foreach ($abertas as $p) {
        if ($restante <= 0) {
            break;
        }
        $saldoCent = (int) round(saldoParcela($p) * 100);
        if ($saldoCent <= 0) {
            continue;
        }
        $abate     = min($saldoCent, $restante);
        $restante -= $abate;
        $novoAbatido = (int) round((float) $p['VALOR_ABATIDO'] * 100) + $abate;

        executar(
            'UPDATE CREDIARIO_PARCELA
                SET VALOR_ABATIDO = :abatido, STATUS = :status, ID_DEVOLUCAO = :dev
              WHERE ID = :id AND STATUS = :aberta',
            [
                ':abatido' => paraBanco($novoAbatido / 100),
                ':status' => $abate === $saldoCent ? PARCELA_ABATIDA : PARCELA_ABERTA,
                ':dev' => $devolucaoId, ':id' => (int) $p['ID'], ':aberta' => PARCELA_ABERTA,
            ]
        );
    }

    return $valorCent - $restante;
}

// ---------- Baixa ----------

/**
 * Dá baixa numa parcela em aberto (a cliente pagou). Lança RuntimeException se algo não confere.
 * $data = 'AAAA-MM-DD' (não pode ser no futuro); $forma = uma de FORMAS_RECEBIMENTO_CREDIARIO.
 * $valorPago = quanto a cliente pagou (null = o valor da parcela). Se for diferente, a diferença é
 * recalculada nas parcelas seguintes em aberto (ver recalcularParcelasSeguintes).
 * Devolve um texto curto com o que foi recalculado ('' quando pagou o valor exato).
 */
function baixarParcela(int $id, string $data, string $forma, string $obs = '', ?float $valorPago = null): string
{
    garantirTabelasCrediario();

    $data = dataValida($data);
    if ($data === '') {
        throw new RuntimeException('Informe a data em que a cliente pagou.');
    }
    if ($data > date('Y-m-d')) {
        throw new RuntimeException('A data do pagamento não pode ser no futuro.');
    }
    if (!in_array($forma, FORMAS_RECEBIMENTO_CREDIARIO, true)) {
        throw new RuntimeException('Escolha como a cliente pagou a parcela.');
    }
    $obs = mb_substr(trim($obs), 0, 255);

    return emTransacao(function () use ($id, $data, $forma, $obs, $valorPago) {
        $p = buscarParcela($id);
        if ($p === null) {
            throw new RuntimeException('Parcela não encontrada.');
        }
        $rotulo = 'A parcela ' . $p['NUMERO'] . '/' . $p['TOTAL_PARCELAS'] . ' do ' . rotuloCarne((int) $p['CODIGO_VENDA']);
        if ($p['STATUS'] !== PARCELA_ABERTA) {
            throw new RuntimeException($rotulo . ' já não está em aberto.');
        }

        $saldoCent = (int) round(saldoParcela($p) * 100);
        $pagoCent  = $valorPago === null ? $saldoCent : (int) round($valorPago * 100);
        if ($pagoCent <= 0) {
            throw new RuntimeException('Informe o valor que a cliente pagou (maior que zero).');
        }

        $seguintes = parcelasSeguintesEmAberto($p);
        $totalSeg  = array_sum(array_map(fn($s) => (int) round(saldoParcela($s) * 100), $seguintes));
        if ($pagoCent > $saldoCent + $totalSeg) {
            throw new RuntimeException('O valor pago (' . formatarMoeda($pagoCent / 100) . ') é maior que tudo o que falta deste carnê ('
                . formatarMoeda(($saldoCent + $totalSeg) / 100) . ').');
        }

        // A parcela paga passa a valer o que a cliente pagou (o que foi abatido por devolução continua igual)
        $valorAntes = (int) round((float) $p['VALOR'] * 100);
        $novoValor  = (int) round((float) $p['VALOR_ABATIDO'] * 100) + $pagoCent;
        $ajustes    = ['valor_antes' => $valorAntes, 'parcelas' => [], 'criada' => null];
        $resumo     = '';

        if ($pagoCent !== $saldoCent) {
            [$ajustes, $resumo] = recalcularParcelasSeguintes($p, $seguintes, $saldoCent - $pagoCent, $data, $forma, $ajustes);
        }

        $mudou = executar(
            'UPDATE CREDIARIO_PARCELA
                SET STATUS = :paga, DATA_PAGAMENTO = :data, VALOR_PAGO = :pago, FORMA_RECEBIMENTO = :forma,
                    OBSERVACAO = :obs, BAIXADO_EM = :agora, VALOR = :valor,
                    VALOR_ORIGINAL = COALESCE(VALOR_ORIGINAL, :original), AJUSTES = :ajustes
              WHERE ID = :id AND STATUS = :aberta',
            [
                ':paga' => PARCELA_PAGA, ':data' => $data, ':pago' => paraBanco($pagoCent / 100), ':forma' => $forma,
                ':obs' => $obs !== '' ? $obs : null, ':agora' => date('Y-m-d H:i:s'), ':valor' => paraBanco($novoValor / 100),
                ':original' => paraBanco($valorAntes / 100),
                ':ajustes' => $pagoCent !== $saldoCent ? json_encode($ajustes) : null,
                ':id' => $id, ':aberta' => PARCELA_ABERTA,
            ]
        );
        if ($mudou !== 1) {
            throw new RuntimeException('A parcela já foi baixada por outra pessoa. Atualize a página.');
        }
        atualizarPagamentoDaParcela((int) $id);

        return $resumo;
    });
}

/** Parcelas em aberto da mesma venda que vêm depois desta (ordem do número). */
function parcelasSeguintesEmAberto(array $p): array
{
    return consultar(
        'SELECT * FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v AND NUMERO > :n AND STATUS = :s ORDER BY NUMERO',
        [':v' => (int) $p['CODIGO_VENDA'], ':n' => (int) $p['NUMERO'], ':s' => PARCELA_ABERTA]
    );
}

/**
 * Pagou diferente do valor da parcela: refaz as parcelas seguintes em aberto.
 *   - $diferencaCent > 0 (pagou MENOS): o que faltou é dividido igualmente entre as parcelas seguintes
 *     (centavos que sobram na mais próxima). Se não houver parcela seguinte, cria uma parcela nova
 *     um mês depois da última.
 *   - $diferencaCent < 0 (pagou A MAIS): o excesso é descontado igualmente das parcelas seguintes. Uma parcela
 *     que zerar fica como paga (coberta pelo valor a mais) e o resto é repartido entre as outras.
 * Grava em $ajustes o que mudou (para poder desfazer) e devolve [$ajustes, texto do resumo].
 */
function recalcularParcelasSeguintes(array $p, array $seguintes, int $diferencaCent, string $data, string $forma, array $ajustes): array
{
    $numero = (int) $p['NUMERO'];

    // ----- Pagou menos -----
    if ($diferencaCent > 0) {
        if (empty($seguintes)) {
            $nova = criarParcelaExtra($p, $diferencaCent);
            $ajustes['criada'] = ['id' => $nova['id'], 'valor' => $diferencaCent];
            return [$ajustes, 'Faltaram ' . formatarMoeda($diferencaCent / 100) . ': foi criada a parcela ' . $nova['numero']
                . ' com vencimento em ' . formatarData($nova['vencimento']) . '.'];
        }

        $n     = count($seguintes);
        $base  = intdiv($diferencaCent, $n);
        $resto = $diferencaCent - $base * $n;
        foreach ($seguintes as $i => $s) {
            $delta = $base + ($i === 0 ? $resto : 0);
            if ($delta !== 0) {
                ajustarValorParcela($s, $delta);
                $ajustes['parcelas'][] = ['id' => (int) $s['ID'], 'delta' => $delta, 'zerou' => false];
            }
        }
        $texto = 'Faltaram ' . formatarMoeda($diferencaCent / 100) . ', somados ' . ($n === 1 ? 'à parcela seguinte' : 'às ' . $n . ' parcelas seguintes')
               . ($n > 1 ? ' (+' . formatarMoeda($base / 100) . ' em cada)' : '') . '.';
        return [$ajustes, $texto];
    }

    // ----- Pagou a mais -----
    $excesso = -$diferencaCent;
    $saldos  = [];
    foreach ($seguintes as $s) {
        $saldos[(int) $s['ID']] = (int) round(saldoParcela($s) * 100);
    }
    $tirar = array_fill_keys(array_keys($saldos), 0);

    // Repartição igual: quem tem saldo menor que a parte de cada uma zera, e o resto vai para as outras
    $restantes = $saldos;
    $falta     = $excesso;
    while ($falta > 0 && !empty($restantes)) {
        $parte  = intdiv($falta, count($restantes));
        $menores = array_filter($restantes, fn($v) => $v <= $parte);
        if (!empty($menores)) {
            foreach ($menores as $sid => $v) {
                $tirar[$sid] += $v;
                $falta       -= $v;
                unset($restantes[$sid]);
            }
            continue;
        }
        // todas têm saldo maior que a parte: cada uma perde a parte e os centavos vão para as mais próximas
        $resto = $falta - $parte * count($restantes);
        foreach (array_keys($restantes) as $sid) {
            $tirar[$sid] += $parte + ($resto > 0 ? 1 : 0);
            $resto--;
        }
        $falta = 0;
    }

    $zeradas = [];
    foreach ($seguintes as $s) {
        $sid = (int) $s['ID'];
        if ($tirar[$sid] <= 0) {
            continue;
        }
        $zerou = $tirar[$sid] === $saldos[$sid];
        ajustarValorParcela($s, -$tirar[$sid]);
        if ($zerou) {
            executar(
                'UPDATE CREDIARIO_PARCELA
                    SET STATUS = :paga, DATA_PAGAMENTO = :data, VALOR_PAGO = 0, FORMA_RECEBIMENTO = :forma,
                        OBSERVACAO = :obs, BAIXADO_EM = :agora
                  WHERE ID = :id',
                [
                    ':paga' => PARCELA_PAGA, ':data' => $data, ':forma' => $forma,
                    ':obs' => 'Quitada com o valor a mais pago na parcela ' . $numero, ':agora' => date('Y-m-d H:i:s'), ':id' => $sid,
                ]
            );
            $zeradas[] = (int) $s['NUMERO'];
        }
        $ajustes['parcelas'][] = ['id' => $sid, 'delta' => -$tirar[$sid], 'zerou' => $zerou];
    }

    $n     = count(array_filter($tirar));
    $texto = 'Pagou ' . formatarMoeda($excesso / 100) . ' a mais, descontado ' . ($n === 1 ? 'da parcela seguinte' : 'das ' . $n . ' parcelas seguintes') . '.';
    if (!empty($zeradas)) {
        $texto .= count($zeradas) === 1
            ? ' A parcela ' . $zeradas[0] . ' ficou quitada.'
            : ' As parcelas ' . implode(', ', $zeradas) . ' ficaram quitadas.';
    }
    return [$ajustes, $texto];
}

/** Soma $deltaCent ao valor de uma parcela (e ao pagamento dela em FORMA_PAGAMENTO_VENDA). */
function ajustarValorParcela(array $s, int $deltaCent): void
{
    $novo = (int) round((float) $s['VALOR'] * 100) + $deltaCent;
    executar(
        'UPDATE CREDIARIO_PARCELA SET VALOR = :valor, VALOR_ORIGINAL = COALESCE(VALOR_ORIGINAL, :original) WHERE ID = :id',
        [':valor' => paraBanco($novo / 100), ':original' => paraBanco((float) $s['VALOR']), ':id' => (int) $s['ID']]
    );
    atualizarPagamentoDaParcela((int) $s['ID']);
}

/** Mantém FORMA_PAGAMENTO_VENDA igual à parcela (valor, vencimento e nº de parcelas), para a soma bater com a venda. */
function atualizarPagamentoDaParcela(int $parcelaId): void
{
    $p = consultarUma('SELECT * FROM CREDIARIO_PARCELA WHERE ID = :id', [':id' => $parcelaId]);
    if ($p === null || empty($p['CODIGO_PAGAMENTO_VENDA'])) {
        return;
    }
    executar(
        'UPDATE FORMA_PAGAMENTO_VENDA SET VALOR = :valor WHERE CODIGO = :c',
        [':valor' => paraBanco((float) $p['VALOR']), ':c' => (int) $p['CODIGO_PAGAMENTO_VENDA']]
    );
}

/** Cria uma parcela a mais no fim do carnê (um mês depois da última), também em FORMA_PAGAMENTO_VENDA. */
function criarParcelaExtra(array $p, int $valorCent): array
{
    $vendaId = (int) $p['CODIGO_VENDA'];
    $ultima  = consultarUma('SELECT * FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v ORDER BY NUMERO DESC LIMIT 1', [':v' => $vendaId]);
    $numero  = (int) $ultima['NUMERO'] + 1;
    $venc    = somarMeses(substr((string) $ultima['VENCIMENTO'], 0, 10), 1);

    // Linha do pagamento: cópia da linha da parcela paga, com o valor, o vencimento e o número novos
    $fpvId = null;
    if (!empty($p['CODIGO_PAGAMENTO_VENDA'])) {
        $base = consultarUma('SELECT * FROM FORMA_PAGAMENTO_VENDA WHERE CODIGO = :c', [':c' => (int) $p['CODIGO_PAGAMENTO_VENDA']]);
        if ($base !== null) {
            unset($base['CODIGO']);
            $base['VALOR']            = paraBanco($valorCent / 100);
            $base['DAT_VENC']         = $venc;
            $base['PARCELA']          = $numero;
            $base['NUMERO_DOCUMENTO'] = str_pad((string) $vendaId, 10, '0', STR_PAD_LEFT) . '\\' . str_pad((string) $numero, 2, '0', STR_PAD_LEFT);
            $colunas = array_keys($base);
            $params  = [];
            foreach ($colunas as $i => $col) {
                $params[':c' . $i] = $base[$col];
            }
            executar(
                'INSERT INTO FORMA_PAGAMENTO_VENDA (' . implode(', ', $colunas) . ') VALUES (' . implode(', ', array_keys($params)) . ')',
                $params
            );
            $fpvId = ultimoId();
        }
    }

    executar(
        'INSERT INTO CREDIARIO_PARCELA
            (CODIGO_VENDA, CODIGO_CLIENTE, NUMERO, TOTAL_PARCELAS, VENCIMENTO, VALOR, VALOR_ABATIDO, STATUS,
             CODIGO_PAGAMENTO_VENDA, CRIADO_EM, OBSERVACAO)
         VALUES (:venda, :cliente, :num, :total, :venc, :valor, 0, :status, :fpv, :criado, :obs)',
        [
            ':venda' => $vendaId, ':cliente' => $p['CODIGO_CLIENTE'] !== null ? (int) $p['CODIGO_CLIENTE'] : null,
            ':num' => $numero, ':total' => $numero, ':venc' => $venc, ':valor' => paraBanco($valorCent / 100),
            ':status' => PARCELA_ABERTA, ':fpv' => $fpvId, ':criado' => date('Y-m-d H:i:s'),
            ':obs' => 'Criada com o que faltou da parcela ' . (int) $p['NUMERO'],
        ]
    );
    $id = ultimoId();
    executar('UPDATE CREDIARIO_PARCELA SET TOTAL_PARCELAS = :t WHERE CODIGO_VENDA = :v', [':t' => $numero, ':v' => $vendaId]);

    return ['id' => $id, 'numero' => $numero, 'vencimento' => $venc];
}

/**
 * Desfaz a baixa: a parcela volta a ficar em aberto com o valor de antes, e o recálculo feito nas parcelas
 * seguintes é desfeito. Se uma dessas parcelas já foi paga ou mexida depois, pede para desfazer aquela primeiro.
 */
function desfazerBaixaParcela(int $id): void
{
    garantirTabelasCrediario();

    emTransacao(function () use ($id) {
        $p = buscarParcela($id);
        if ($p === null || $p['STATUS'] !== PARCELA_PAGA) {
            throw new RuntimeException('Esta parcela não está paga, então não há baixa para desfazer.');
        }
        if ((float) $p['VALOR_PAGO'] <= 0 && str_starts_with((string) $p['OBSERVACAO'], 'Quitada com o valor a mais')) {
            throw new RuntimeException('Esta parcela foi quitada pelo valor a mais de outra parcela. Desfaça a baixa daquela parcela.');
        }

        $ajustes   = $p['AJUSTES'] ? json_decode((string) $p['AJUSTES'], true) : null;
        $valorVolta = $ajustes['valor_antes'] ?? null;

        if (is_array($ajustes)) {
            $bloqueio = 'Antes, desfaça a baixa da parcela %s (ela foi recalculada por esta baixa e já mudou depois).';

            // Parcela criada pelo que faltou: só pode sair se continuar em aberto e com o mesmo valor
            if (!empty($ajustes['criada'])) {
                $c = buscarParcela((int) $ajustes['criada']['id']);
                if ($c !== null) {
                    if ($c['STATUS'] !== PARCELA_ABERTA || (int) round((float) $c['VALOR'] * 100) !== (int) $ajustes['criada']['valor']
                        || (float) $c['VALOR_ABATIDO'] > 0) {
                        throw new RuntimeException(sprintf($bloqueio, $c['NUMERO']));
                    }
                    $maior = (int) consultarValor('SELECT MAX(NUMERO) FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v', [':v' => (int) $p['CODIGO_VENDA']]);
                    if ($maior !== (int) $c['NUMERO']) {
                        throw new RuntimeException(sprintf($bloqueio, $maior));
                    }
                }
            }
            // Parcelas recalculadas: precisam continuar como ficaram (em aberto, ou quitadas por esta baixa)
            foreach ($ajustes['parcelas'] ?? [] as $a) {
                $s = buscarParcela((int) $a['id']);
                if ($s === null) {
                    continue;
                }
                $ok = $a['zerou']
                    ? $s['STATUS'] === PARCELA_PAGA && (float) $s['VALOR_PAGO'] <= 0
                    : $s['STATUS'] === PARCELA_ABERTA;
                $novoValor = (int) round((float) $s['VALOR'] * 100) - (int) $a['delta'];
                if (!$ok || $novoValor < (int) round((float) $s['VALOR_ABATIDO'] * 100)) {
                    throw new RuntimeException(sprintf($bloqueio, $s['NUMERO']));
                }
            }

            // Tudo confere: desfaz
            foreach ($ajustes['parcelas'] ?? [] as $a) {
                $s = buscarParcela((int) $a['id']);
                if ($s === null) {
                    continue;
                }
                ajustarValorParcela($s, -(int) $a['delta']);
                if ($a['zerou']) {
                    executar(
                        'UPDATE CREDIARIO_PARCELA
                            SET STATUS = :aberta, DATA_PAGAMENTO = NULL, VALOR_PAGO = NULL, FORMA_RECEBIMENTO = NULL,
                                OBSERVACAO = NULL, BAIXADO_EM = NULL
                          WHERE ID = :id',
                        [':aberta' => PARCELA_ABERTA, ':id' => (int) $a['id']]
                    );
                }
            }
            if (!empty($ajustes['criada'])) {
                $c = buscarParcela((int) $ajustes['criada']['id']);
                if ($c !== null) {
                    if (!empty($c['CODIGO_PAGAMENTO_VENDA'])) {
                        executar('DELETE FROM FORMA_PAGAMENTO_VENDA WHERE CODIGO = :c', [':c' => (int) $c['CODIGO_PAGAMENTO_VENDA']]);
                    }
                    executar('DELETE FROM CREDIARIO_PARCELA WHERE ID = :id', [':id' => (int) $c['ID']]);
                    executar('UPDATE CREDIARIO_PARCELA SET TOTAL_PARCELAS = :t WHERE CODIGO_VENDA = :v',
                        [':t' => (int) $c['NUMERO'] - 1, ':v' => (int) $p['CODIGO_VENDA']]);
                }
            }
        }

        $mudou = executar(
            'UPDATE CREDIARIO_PARCELA
                SET STATUS = :aberta, DATA_PAGAMENTO = NULL, VALOR_PAGO = NULL, FORMA_RECEBIMENTO = NULL,
                    OBSERVACAO = NULL, BAIXADO_EM = NULL, AJUSTES = NULL' . ($valorVolta !== null ? ', VALOR = :valor' : '') . '
              WHERE ID = :id AND STATUS = :paga',
            array_merge(
                [':aberta' => PARCELA_ABERTA, ':id' => $id, ':paga' => PARCELA_PAGA],
                $valorVolta !== null ? [':valor' => paraBanco($valorVolta / 100)] : []
            )
        );
        if ($mudou !== 1) {
            throw new RuntimeException('Esta parcela não está paga, então não há baixa para desfazer.');
        }
        atualizarPagamentoDaParcela($id);
    });
}

// ---------- Leitura ----------

function buscarParcela(int $id): ?array
{
    garantirTabelasCrediario();
    return consultarUma('SELECT * FROM CREDIARIO_PARCELA WHERE ID = :id', [':id' => $id]);
}

/** Parcelas de uma venda (vazio se a venda não é crediário). */
function parcelasDaVenda(int $vendaId): array
{
    garantirTabelasCrediario();
    return consultar('SELECT * FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v ORDER BY NUMERO', [':v' => $vendaId]);
}

/** Quanto ainda falta receber de uma venda no crediário. */
function saldoCrediarioVenda(int $vendaId): float
{
    garantirTabelasCrediario();
    return round((float) consultarValor(
        'SELECT COALESCE(SUM(VALOR - VALOR_ABATIDO), 0) FROM CREDIARIO_PARCELA WHERE CODIGO_VENDA = :v AND STATUS = :s',
        [':v' => $vendaId, ':s' => PARCELA_ABERTA]
    ), 2);
}

function filtrosCrediario(array $get): array
{
    $situacao = trim((string) ($get['situacao'] ?? ''));
    return [
        'busca'    => mb_substr(trim((string) ($get['busca'] ?? '')), 0, 100),
        'situacao' => array_key_exists($situacao, SITUACOES_CREDIARIO) ? $situacao : 'aberto',
    ];
}

/** Números do topo da tela: a receber, vencido, clientes devendo, recebido no mês e vencendo nos próximos 7 dias. */
function resumoCrediario(): array
{
    garantirTabelasCrediario();
    $hoje = date('Y-m-d');

    $r = consultarUma(
        "SELECT COALESCE(SUM(VALOR - VALOR_ABATIDO), 0) AS ABERTO,
                COALESCE(SUM(CASE WHEN VENCIMENTO < :hoje THEN VALOR - VALOR_ABATIDO ELSE 0 END), 0) AS VENCIDO,
                COALESCE(SUM(CASE WHEN VENCIMENTO >= :hoje2 AND VENCIMENTO <= :semana THEN VALOR - VALOR_ABATIDO ELSE 0 END), 0) AS SEMANA,
                COUNT(DISTINCT CODIGO_CLIENTE) AS CLIENTES,
                COUNT(DISTINCT CASE WHEN VENCIMENTO < :hoje3 THEN CODIGO_CLIENTE END) AS CLIENTES_ATRASO
           FROM CREDIARIO_PARCELA
          WHERE STATUS = :aberta",
        [':hoje' => $hoje, ':hoje2' => $hoje, ':hoje3' => $hoje, ':semana' => date('Y-m-d', strtotime('+7 days')),
         ':aberta' => PARCELA_ABERTA]
    ) ?? [];

    $recebido = consultarValor(
        'SELECT COALESCE(SUM(VALOR_PAGO), 0) FROM CREDIARIO_PARCELA WHERE STATUS = :paga AND DATA_PAGAMENTO >= :ini AND DATA_PAGAMENTO <= :fim',
        [':paga' => PARCELA_PAGA, ':ini' => date('Y-m-01'), ':fim' => $hoje]
    );

    return [
        'aberto'          => (float) ($r['ABERTO'] ?? 0),
        'vencido'         => (float) ($r['VENCIDO'] ?? 0),
        'semana'          => (float) ($r['SEMANA'] ?? 0),
        'clientes'        => (int) ($r['CLIENTES'] ?? 0),
        'clientes_atraso' => (int) ($r['CLIENTES_ATRASO'] ?? 0),
        'recebido_mes'    => (float) $recebido,
    ];
}

/**
 * Carnês (uma venda no crediário = um carnê) agrupados por cliente, conforme o filtro.
 * Cada cliente: ['CODIGO_CLIENTE', 'NOME', 'TELEFONE', 'ABERTO', 'VENCIDO', 'ATRASO_MAX', 'PROXIMO', 'CARNES' => [...]]
 * Cada carnê: ['CODIGO_VENDA', 'DATA', 'TOTAL_VENDA', 'TOTAL_CREDIARIO', 'ABERTO', 'PAGO', 'PARCELAS' => [...]]
 * Clientes com atraso aparecem primeiro, depois pelo próximo vencimento.
 */
function listarCrediarios(array $f, int $limiteCarnes = 200): array
{
    garantirTabelasCrediario();
    $hoje = date('Y-m-d');

    // 1) Quais vendas (carnês) entram
    $params = [];
    $where  = ["COALESCE(v.STATUS_VENDA, '') <> 'Cancelado'"];   // venda cancelada não tem mais carnê
    if ($f['busca'] !== '') {
        $cond = ['c.NOME LIKE :busca_nome'];
        $params[':busca_nome'] = '%' . $f['busca'] . '%';
        $digitos = somenteDigitos($f['busca']);
        if (ctype_digit($f['busca'])) {
            $cond[] = 'p.CODIGO_VENDA = :busca_cod';
            $params[':busca_cod'] = (int) $f['busca'];
            $cond[] = 'p.CODIGO_VENDA = :busca_acordo';   // nº do acordo do sistema antigo
            $params[':busca_acordo'] = -(int) $f['busca'];
        }
        if (strlen($digitos) >= 6) {
            $cond[] = 'c.CPF LIKE :busca_cpf';
            $params[':busca_cpf'] = '%' . $digitos . '%';
        }
        $where[] = '(' . implode(' OR ', $cond) . ')';
    }

    $having = '';
    switch ($f['situacao']) {
        case 'aberto':
            $having = "HAVING SUM(CASE WHEN p.STATUS = 'Aberta' THEN 1 ELSE 0 END) > 0";
            break;
        case 'atrasado':
            $having = "HAVING SUM(CASE WHEN p.STATUS = 'Aberta' AND p.VENCIMENTO < :hoje THEN 1 ELSE 0 END) > 0";
            $params[':hoje'] = $hoje;
            break;
        case 'quitado':
            $having = "HAVING SUM(CASE WHEN p.STATUS = 'Aberta' THEN 1 ELSE 0 END) = 0";
            break;
    }
    $params[':limite'] = $limiteCarnes;

    $vendas = consultar(
        "SELECT p.CODIGO_VENDA, COALESCE(MAX(v.DATA), MIN(p.CRIADO_EM)) AS DATA
           FROM CREDIARIO_PARCELA p
           LEFT JOIN VENDAS v ON v.CODIGO_VENDA = p.CODIGO_VENDA
           LEFT JOIN CLIENTE c ON c.CODIGO = p.CODIGO_CLIENTE
          WHERE " . implode(' AND ', $where) . "
          GROUP BY p.CODIGO_VENDA
          $having
          ORDER BY DATA DESC, p.CODIGO_VENDA DESC
          LIMIT :limite",
        $params
    );
    if (empty($vendas)) {
        return [];
    }

    // 2) Parcelas e dados dessas vendas
    $ids    = array_map(fn($v) => (int) $v['CODIGO_VENDA'], $vendas);
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $linhas = consultar(
        "SELECT p.*, v.DATA AS DATA_VENDA, v.TOTAL AS TOTAL_VENDA, c.NOME AS CLIENTE_NOME
           FROM CREDIARIO_PARCELA p
           LEFT JOIN VENDAS v ON v.CODIGO_VENDA = p.CODIGO_VENDA
           LEFT JOIN CLIENTE c ON c.CODIGO = p.CODIGO_CLIENTE
          WHERE p.CODIGO_VENDA IN ($marcas)
          ORDER BY p.CODIGO_VENDA, p.NUMERO",
        $ids
    );

    $clientes = [];
    foreach ($linhas as $l) {
        $cli   = (int) $l['CODIGO_CLIENTE'];
        $venda = (int) $l['CODIGO_VENDA'];
        if (!isset($clientes[$cli])) {
            $clientes[$cli] = [
                'CODIGO_CLIENTE' => $cli, 'NOME' => trim((string) $l['CLIENTE_NOME']) ?: 'Sem cadastro', 'TELEFONE' => '',
                'ABERTO' => 0.0, 'VENCIDO' => 0.0, 'ATRASO_MAX' => 0, 'PROXIMO' => null, 'CARNES' => [],
            ];
        }
        $c = &$clientes[$cli];
        if (!isset($c['CARNES'][$venda])) {
            $c['CARNES'][$venda] = [
                'CODIGO_VENDA' => $venda, 'DATA' => $l['DATA_VENDA'] ?? $l['CRIADO_EM'], 'TOTAL_VENDA' => (float) $l['TOTAL_VENDA'],
                'TOTAL_CREDIARIO' => 0.0, 'ABERTO' => 0.0, 'PAGO' => 0.0, 'ABATIDO' => 0.0, 'PARCELAS' => [],
                'ACORDO' => carneDeAcordo($venda), 'ANTIGO' => false,
            ];
        }
        $carne = &$c['CARNES'][$venda];

        $l['SALDO']  = saldoParcela($l);
        $l['ATRASO'] = diasDeAtraso($l, $hoje);
        $carne['TOTAL_CREDIARIO'] += (float) $l['VALOR'];
        if (!empty($l['ID_PARCELA_ANTIGA'])) {
            $carne['ANTIGO'] = true;
        }
        $carne['ABATIDO']         += (float) $l['VALOR_ABATIDO'];
        if ($l['STATUS'] === PARCELA_ABERTA) {
            $carne['ABERTO'] += $l['SALDO'];
            $c['ABERTO']     += $l['SALDO'];
            if ($l['ATRASO'] > 0) {
                $c['VENCIDO']   += $l['SALDO'];
                $c['ATRASO_MAX'] = max($c['ATRASO_MAX'], $l['ATRASO']);
            }
            $venc = substr((string) $l['VENCIMENTO'], 0, 10);
            if ($c['PROXIMO'] === null || $venc < $c['PROXIMO']) {
                $c['PROXIMO'] = $venc;
            }
        } elseif ($l['STATUS'] === PARCELA_PAGA) {
            $carne['PAGO'] += (float) $l['VALOR_PAGO'];
        }
        $carne['PARCELAS'][] = $l;
        unset($carne, $c);
    }

    // Telefone / WhatsApp
    $contatos = contatosPrincipais(array_values(array_filter(array_keys($clientes))));
    foreach ($clientes as $cli => &$c) {
        $tel = $contatos[$cli] ?? [];
        $c['TELEFONE'] = $tel[CONTATO_WHATSAPP] ?? $tel[CONTATO_CELULAR] ?? '';
        $c['CARNES']   = array_values($c['CARNES']);
    }
    unset($c);

    $lista = array_values($clientes);
    usort($lista, function ($a, $b) {
        if (($a['ATRASO_MAX'] > 0) !== ($b['ATRASO_MAX'] > 0)) {
            return $a['ATRASO_MAX'] > 0 ? -1 : 1;
        }
        if ($a['ATRASO_MAX'] !== $b['ATRASO_MAX']) {
            return $b['ATRASO_MAX'] <=> $a['ATRASO_MAX'];
        }
        return strcmp($a['PROXIMO'] ?? '9999', $b['PROXIMO'] ?? '9999') ?: strcmp($a['NOME'], $b['NOME']);
    });

    return $lista;
}

/** Link do WhatsApp com uma mensagem de lembrete (vazio se a cliente não tem telefone). */
function linkWhatsappCobranca(string $telefone, string $nome, float $valor, int $atraso): string
{
    $numero = somenteDigitos($telefone);
    if (strlen($numero) < 10) {
        return '';
    }
    if (strlen($numero) <= 11) {
        $numero = '55' . $numero;
    }
    $primeiro = trim(explode(' ', trim($nome))[0] ?? '');
    $texto = 'Olá' . ($primeiro !== '' ? ', ' . mb_convert_case(mb_strtolower($primeiro), MB_CASE_TITLE) : '') . '! Aqui é da ' . NOME_LOJA . '. '
           . ($atraso > 0
               ? 'Passando para lembrar que há ' . formatarMoeda($valor) . ' do seu crediário em atraso. Qualquer dúvida estamos à disposição.'
               : 'Passando para lembrar da próxima parcela do seu crediário. Qualquer dúvida estamos à disposição.');
    return 'https://wa.me/' . $numero . '?text=' . rawurlencode($texto);
}

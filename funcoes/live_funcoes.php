<?php
/**
 * live_funcoes.php
 * Vendas e condições feitas na live. Na Nova venda marca-se "Venda da live" e a data da live (que costuma ser
 * um ou dois dias antes da nota). A marcação fica na tabela LIVE_VENDA (uma linha por venda ou condição),
 * sem mexer nas tabelas do sistema antigo. A tela admin/live.php lista por data da live e gera o Excel.
 *
 *   - Entram as vendas 'Finalizado' e as condições em aberto ('Condicao').
 *   - Ficam fora as canceladas ('Cancelado', 'Condicao Cancelada') e a condição que virou venda
 *     ('Condicao Finalizada'): a venda nova herda a data da live, então ela aparece uma vez só.
 *   - Valor = VENDAS.TOTAL + VALOR_FRETE (produtos menos desconto, mais o frete); peças = VENDAS.NUM_PECAS.
 *   - Coluna do Excel pelo vendedor da venda (ITENS_VENDA.CODIGO_VENDEDOR): "Cliente Novo" → B, "Cliente" → C.
 */

const STATUS_LIVE_LISTADOS = ['Finalizado', 'Condicao'];

/** Cria a tabela LIVE_VENDA na primeira vez (fora de transação: CREATE TABLE encerra a transação no MySQL). */
function garantirTabelaLive(): void
{
    static $pronto = false;
    if ($pronto) {
        return;
    }
    $sqlite = conectar()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    conectar()->exec(
        'CREATE TABLE IF NOT EXISTS LIVE_VENDA (
            CODIGO_VENDA INT      NOT NULL PRIMARY KEY,
            DATA_LIVE    DATE     NOT NULL,
            CRIADO_EM    DATETIME NOT NULL'
        . ($sqlite ? ')' : ', KEY IDX_LIVE_DATA (DATA_LIVE)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')
    );
    $pronto = true;
}

/**
 * Lê "Venda da live" e a data do formulário da Nova venda.
 * Devolve [data AAAA-MM-DD ou null (não é da live), mensagem de erro ou null].
 */
function lerLiveDoPost(array $post): array
{
    if (empty($post['live'])) {
        return [null, null];
    }
    $data = dataValida((string) ($post['live_data'] ?? ''));
    if ($data === '') {
        return [null, 'Venda da live: escolha a data da live.'];
    }
    if ($data > date('Y-m-d')) {
        return [null, 'Venda da live: a data da live não pode ser depois de hoje.'];
    }
    if ($data < date('Y-m-d', strtotime('-1 year'))) {
        return [null, 'Venda da live: confira a data da live (mais de um ano atrás).'];
    }
    return [$data, null];
}

/** Marca (ou remarca) uma venda/condição como da live. */
function marcarVendaLive(int $vendaId, string $dataLive): void
{
    executar('DELETE FROM LIVE_VENDA WHERE CODIGO_VENDA = :id', [':id' => $vendaId]);
    executar(
        'INSERT INTO LIVE_VENDA (CODIGO_VENDA, DATA_LIVE, CRIADO_EM) VALUES (:id, :data, :agora)',
        [':id' => $vendaId, ':data' => $dataLive, ':agora' => date('Y-m-d H:i:s')]
    );
}

/** Tira a venda da live (continua sendo uma venda normal). */
function desmarcarVendaLive(int $vendaId): void
{
    executar('DELETE FROM LIVE_VENDA WHERE CODIGO_VENDA = :id', [':id' => $vendaId]);
}

/** Data da live de uma venda/condição, ou null se não for da live. */
function dataLiveDaVenda(int $vendaId): ?string
{
    $d = consultarValor('SELECT DATA_LIVE FROM LIVE_VENDA WHERE CODIGO_VENDA = :id', [':id' => $vendaId]);
    return $d ? substr((string) $d, 0, 10) : null;
}

/** Filtros da tela Live: um dia, ou um mês (padrão: mês atual), e parte do nome da cliente. */
function filtrosLive(array $get): array
{
    $dia = dataValida((string) ($get['dia'] ?? ''));
    $mes = trim((string) ($get['mes'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) {
        $mes = isset($get['mes']) && $mes === '' ? '' : date('Y-m');   // "mes=" vazio = todos os meses
    }
    if ($dia !== '') {
        $mes = substr($dia, 0, 7);   // o mês acompanha o dia escolhido
    }
    return [
        'dia'   => $dia,
        'mes'   => $mes,
        'busca' => mb_substr(trim((string) ($get['busca'] ?? '')), 0, 80),
    ];
}

/** Período [início, fim] (datas da live) dos filtros. Null = sem limite de data. */
function periodoLive(array $f): ?array
{
    if ($f['dia'] !== '') {
        return [$f['dia'], $f['dia']];
    }
    if ($f['mes'] !== '') {
        $ini = $f['mes'] . '-01';
        return [$ini, date('Y-m-t', strtotime($ini))];
    }
    return null;
}

/** Texto do filtro aplicado, para o título e o nome do arquivo. */
function descricaoFiltroLive(array $f): string
{
    if ($f['dia'] !== '') {
        return 'Live de ' . formatarData($f['dia']);
    }
    if ($f['mes'] !== '') {
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        [$ano, $m] = array_map('intval', explode('-', $f['mes']));
        return 'Lives de ' . $meses[$m - 1] . ' de ' . $ano;
    }
    return 'Todas as lives';
}

/** Grupo do vendedor para o Excel: 'novo' (Cliente Novo), 'cliente' (Cliente) ou 'outro'. */
function grupoVendedorLive(?string $nome): string
{
    $n = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $nome)));
    $n = strtr($n, ['á' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'ú' => 'u']);
    if (in_array($n, ['cliente novo', 'cliente nova'], true)) {
        return 'novo';
    }
    if ($n === 'cliente') {
        return 'cliente';
    }
    return 'outro';
}

/**
 * Vendas e condições da live conforme os filtros, ordenadas por data da live (mais recente primeiro) e cliente.
 * Cada linha: CODIGO_VENDA, DATA_LIVE, DATA (da nota), STATUS_VENDA, TOTAL, NUM_PECAS, CODIGO_CLIENTE,
 * CLIENTE_NOME, VENDEDOR_NOME, GRUPO ('novo' | 'cliente' | 'outro').
 */
function listarVendasLive(array $f): array
{
    $params = [];
    $where  = [];
    $marcas = [];
    foreach (STATUS_LIVE_LISTADOS as $i => $st) {
        $marcas[] = ':st' . $i;
        $params[':st' . $i] = $st;
    }
    $where[] = 'v.STATUS_VENDA IN (' . implode(', ', $marcas) . ')';

    $periodo = periodoLive($f);
    if ($periodo !== null) {
        $where[] = 'l.DATA_LIVE >= :ini AND l.DATA_LIVE <= :fim';
        $params[':ini'] = $periodo[0];
        $params[':fim'] = $periodo[1];
    }
    if ($f['busca'] !== '') {
        $cond = ['c.NOME LIKE :busca'];
        $params[':busca'] = '%' . $f['busca'] . '%';
        if (ctype_digit($f['busca'])) {
            $cond[] = 'v.CODIGO_VENDA = :cod';
            $params[':cod'] = (int) $f['busca'];
        }
        $where[] = '(' . implode(' OR ', $cond) . ')';
    }

    $linhas = consultar(
        'SELECT v.CODIGO_VENDA, l.DATA_LIVE, v.DATA, v.STATUS_VENDA, v.TOTAL, v.VALOR_FRETE, v.NUM_PECAS, v.CODIGO_CLIENTE,
                c.NOME AS CLIENTE_NOME
           FROM LIVE_VENDA l
           JOIN VENDAS v ON v.CODIGO_VENDA = l.CODIGO_VENDA
           LEFT JOIN CLIENTE c ON c.CODIGO = v.CODIGO_CLIENTE
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY l.DATA_LIVE DESC, c.NOME, v.CODIGO_VENDA',
        $params
    );
    if (empty($linhas)) {
        return [];
    }

    // Vendedor de cada venda (a Nova venda grava o mesmo vendedor em todas as peças).
    // Busca só as peças destas vendas, de uma vez (ITENS_VENDA.CODIGO_VENDA é texto e não tem índice no banco da loja).
    $ids     = array_map(fn($l) => (string) $l['CODIGO_VENDA'], $linhas);
    $vendPor = [];
    foreach (array_chunk($ids, 500) as $lote) {
        $m = implode(',', array_fill(0, count($lote), '?'));
        foreach (consultar(
            "SELECT CODIGO_VENDA, MAX(CODIGO_VENDEDOR) AS VENDEDOR FROM ITENS_VENDA
              WHERE CODIGO_VENDA IN ($m) AND STATUS_ITENS_VENDA = 'Ativo'
              GROUP BY CODIGO_VENDA",
            $lote
        ) as $i) {
            $vendPor[(int) $i['CODIGO_VENDA']] = (int) $i['VENDEDOR'];
        }
    }
    $nomes = [];
    $codigosVend = array_values(array_unique(array_filter($vendPor)));
    if (!empty($codigosVend)) {
        $m = implode(',', array_fill(0, count($codigosVend), '?'));
        foreach (consultar("SELECT CODIGO, TRIM(NOME_FUN) AS NOME FROM FUNCIONARIOS_USUARIOS WHERE CODIGO IN ($m)", $codigosVend) as $v) {
            $nomes[(int) $v['CODIGO']] = (string) $v['NOME'];
        }
    }

    foreach ($linhas as &$l) {
        $cod                = $vendPor[(int) $l['CODIGO_VENDA']] ?? 0;
        $l['DATA_LIVE']     = substr((string) $l['DATA_LIVE'], 0, 10);
        $l['CLIENTE_NOME']  = $l['CLIENTE_NOME'] !== null ? trim((string) $l['CLIENTE_NOME']) : 'Sem cadastro';
        $l['VENDEDOR_NOME'] = $nomes[$cod] ?? '';
        $l['GRUPO']         = grupoVendedorLive($l['VENDEDOR_NOME']);
        $l['TOTAL']         = round((float) $l['TOTAL'] + max(0, (float) $l['VALOR_FRETE']), 2);   // total da compra com o frete
        $l['NUM_PECAS']     = (float) $l['NUM_PECAS'];
    }
    unset($l);
    return $linhas;
}

/** Totais da lista: quantidade, valor por grupo de vendedor e peças. */
function totaisLive(array $linhas): array
{
    $t = ['qtd' => count($linhas), 'vendas' => 0, 'condicoes' => 0, 'novo' => 0.0, 'cliente' => 0.0, 'outro' => 0.0,
          'pecas' => 0.0, 'clientes' => count(array_unique(array_column($linhas, 'CODIGO_CLIENTE')))];
    foreach ($linhas as $l) {
        $t[$l['GRUPO']] += $l['TOTAL'];
        $t['pecas']     += $l['NUM_PECAS'];
        $l['STATUS_VENDA'] === 'Condicao' ? $t['condicoes']++ : $t['vendas']++;
    }
    return $t;
}

/** Datas de live mais recentes (atalhos da tela), com quantas vendas/condições cada uma tem. */
function ultimasDatasLive(int $limite = 8): array
{
    $marcas = implode(', ', array_fill(0, count(STATUS_LIVE_LISTADOS), '?'));
    return consultar(
        "SELECT l.DATA_LIVE, COUNT(*) AS QTD
           FROM LIVE_VENDA l
           JOIN VENDAS v ON v.CODIGO_VENDA = l.CODIGO_VENDA
          WHERE v.STATUS_VENDA IN ($marcas)
          GROUP BY l.DATA_LIVE
          ORDER BY l.DATA_LIVE DESC
          LIMIT " . max(1, $limite),
        STATUS_LIVE_LISTADOS
    );
}

// ---------- Excel (.xlsx) ----------

/**
 * Baixa o Excel da lista: A nome completo da cliente, B total se o vendedor for "Cliente Novo",
 * C total se for "Cliente", D quantidade de peças. Uma linha por venda/condição, na ordem da tela.
 * Venda de outro vendedor vai para a coluna E ("Outro vendedor"), que só aparece quando existe.
 */
function exportarLiveExcel(array $linhas, array $f): void
{
    $temOutro = !empty(array_filter($linhas, fn($l) => $l['GRUPO'] === 'outro'));
    $cab = ['Cliente', 'Cliente Novo', 'Cliente', 'Peças'];
    if ($temOutro) {
        $cab[] = 'Outro vendedor';
    }
    $dados = [];
    foreach ($linhas as $l) {
        $linha = [
            $l['CLIENTE_NOME'],
            $l['GRUPO'] === 'novo' ? $l['TOTAL'] : null,
            $l['GRUPO'] === 'cliente' ? $l['TOTAL'] : null,
            $l['NUM_PECAS'],
        ];
        if ($temOutro) {
            $linha[] = $l['GRUPO'] === 'outro' ? $l['TOTAL'] : null;
        }
        $dados[] = $linha;
    }

    $nome = 'live_' . ($f['dia'] !== '' ? $f['dia'] : ($f['mes'] !== '' ? $f['mes'] : 'todas')) . '.xlsx';
    $conteudo = montarXlsx($cab, $dados, [1, 2, 4]);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nome . '"');
    header('Content-Length: ' . strlen($conteudo));
    header('Cache-Control: no-store');
    echo $conteudo;
    exit;
}

/**
 * Monta um .xlsx simples (uma planilha, cabeçalho em negrito) sem precisar de biblioteca nem da extensão zip do PHP.
 * $colunasMoeda: índices (0 = A) formatados como R$.
 */
function montarXlsx(array $cabecalho, array $linhas, array $colunasMoeda = []): string
{
    $x   = fn($t) => htmlspecialchars((string) $t, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = fn(int $i) => chr(65 + $i);   // até 26 colunas: A..Z

    $celula = function ($valor, int $c, int $r, bool $negrito = false) use ($x, $col, $colunasMoeda): string {
        $ref = $col($c) . $r;
        if ($valor === null || $valor === '') {
            return '';
        }
        if (is_int($valor) || is_float($valor)) {
            $estilo = in_array($c, $colunasMoeda, true) ? ' s="2"' : ' s="3"';
            return '<c r="' . $ref . '"' . $estilo . '><v>' . rtrim(rtrim(number_format((float) $valor, 2, '.', ''), '0'), '.') . '</v></c>';
        }
        return '<c r="' . $ref . '" t="inlineStr"' . ($negrito ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $x($valor) . '</t></is></c>';
    };

    $linhasXml = '<row r="1">';
    foreach ($cabecalho as $c => $titulo) {
        $linhasXml .= $celula($titulo, $c, 1, true);
    }
    $linhasXml .= '</row>';
    foreach (array_values($linhas) as $i => $linha) {
        $r = $i + 2;
        $linhasXml .= '<row r="' . $r . '">';
        foreach (array_values($linha) as $c => $valor) {
            $linhasXml .= $celula($valor, $c, $r);
        }
        $linhasXml .= '</row>';
    }

    $larguras = '';
    foreach ($cabecalho as $c => $titulo) {
        $w = $c === 0 ? 45 : 16;
        $larguras .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
    }
    $ultima = $col(count($cabecalho) - 1) . (count($linhas) + 1);

    $arquivos = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Live" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;R$&quot;\ #,##0.00"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="A1:' . $ultima . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . $larguras . '</cols>'
            . '<sheetData>' . $linhasXml . '</sheetData>'
            . '</worksheet>',
    ];
    return zipSimples($arquivos);
}

/** Arquivo .zip sem compressão (o .xlsx é um zip). Não depende da extensão zip do PHP. */
function zipSimples(array $arquivos): string
{
    $dados   = '';
    $central = '';
    $hora    = 0;                                   // 00:00:00
    $data    = ((2026 - 1980) << 9) | (1 << 5) | 1; // 01/01/2026 (formato DOS)
    foreach ($arquivos as $nome => $conteudo) {
        $crc  = crc32($conteudo);
        $tam  = strlen($conteudo);
        $pos  = strlen($dados);
        $local = pack('V', 0x04034b50) . pack('v', 20) . pack('v', 0x0800) . pack('v', 0) . pack('v', $hora) . pack('v', $data)
               . pack('V', $crc) . pack('V', $tam) . pack('V', $tam) . pack('v', strlen($nome)) . pack('v', 0) . $nome;
        $dados .= $local . $conteudo;
        $central .= pack('V', 0x02014b50) . pack('v', 20) . pack('v', 20) . pack('v', 0x0800) . pack('v', 0)
                  . pack('v', $hora) . pack('v', $data) . pack('V', $crc) . pack('V', $tam) . pack('V', $tam)
                  . pack('v', strlen($nome)) . pack('v', 0) . pack('v', 0) . pack('v', 0) . pack('v', 0)
                  . pack('V', 0) . pack('V', $pos) . $nome;
    }
    $fim = pack('V', 0x06054b50) . pack('v', 0) . pack('v', 0) . pack('v', count($arquivos)) . pack('v', count($arquivos))
         . pack('V', strlen($central)) . pack('V', strlen($dados)) . pack('v', 0);
    return $dados . $central . $fim;
}

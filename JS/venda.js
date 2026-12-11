/**
 * venda.js - Tela de nova venda (vanilla JS)
 * Depende de window.NOVA_VENDA = { formas: [...], estado: {...}, crediario: {...} } definido em nova_venda.php
 * Crediário: a linha de pagamento ganha "nº de parcelas" e "1º vencimento", com a prévia das parcelas.
 * Busca de peças: campos Nome, Código, Fornecedor e Estoque (buscar.php?tipo=pecas), resultados enquanto digita.
 * Toda peça da lista tem "Editar" e o cartão tem "+ Novo produto": os dois abrem produto_form.php numa janela (modal).
 * Crédito na loja: ao escolher a cliente, busca o saldo (buscar.php?tipo=credito) e mostra "Pagar com crédito da loja".
 * Forma de pagamento começa em "Selecione a forma...": Condição não precisa; para finalizar é obrigatório escolher.
 * Fretes anteriores: ao escolher a cliente, busca os fretes das compras dela (buscar.php?tipo=fretes) e mostra abaixo do Frete.
 */
(function () {
    'use strict';

    var cfg = window.NOVA_VENDA || { formas: [], estado: {} };
    var formas = cfg.formas;
    var estado = cfg.estado || {};
    var itens = [];       // {id, nome, tamanho, preco, estoque, qtd}
    var pagamentos = [];  // {forma_id, valor, bandeira_id, auto, parcelas, vencimento}
    var cred = cfg.crediario || { max: 12, primeiro: '', min: '', limite: '' };
    var saldoCredito = 0; // em centavos, da cliente escolhida

    var $ = function (id) { return document.getElementById(id); };
    var moeda = function (v) { return 'R$ ' + (Math.round(v * 100) / 100).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); };
    var decimal = function (t) {
        t = String(t || '').trim().replace(/\./g, '').replace(',', '.');
        var n = parseFloat(t);
        return isNaN(n) ? 0 : n;
    };
    var cent = function (v) { return Math.round(v * 100); };
    var escapar = function (t) {
        var d = document.createElement('div');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    };

    // ---------- Autocomplete ----------
    function autocomplete(inputId, listaId, tipo, aoEscolher, descrever) {
        var input = $(inputId), lista = $(listaId), timer = null, ultimo = 0;

        input.addEventListener('input', function () {
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { lista.hidden = true; return; }
            timer = setTimeout(function () {
                var chamada = ++ultimo;
                fetch('buscar.php?tipo=' + tipo + '&q=' + encodeURIComponent(q))
                    .then(function (r) { return r.json(); })
                    .then(function (dados) {
                        if (chamada !== ultimo) { return; }   // resposta antiga, ignora
                        lista.innerHTML = '';
                        if (!dados.length) {
                            lista.innerHTML = '<li class="sugestao-vazia">Nada encontrado</li>';
                        }
                        dados.forEach(function (d) {
                            var li = document.createElement('li');
                            li.innerHTML = descrever(d);
                            li.addEventListener('mousedown', function (ev) {
                                ev.preventDefault();
                                input.value = '';
                                lista.hidden = true;
                                aoEscolher(d);
                            });
                            lista.appendChild(li);
                        });
                        lista.hidden = false;
                    })
                    .catch(function () { lista.hidden = true; });
            }, 250);
        });
        input.addEventListener('blur', function () { setTimeout(function () { lista.hidden = true; }, 150); });
    }

    // ---------- Busca de peças (nome, código, fornecedor e estoque; todos opcionais) ----------
    // Os resultados aparecem enquanto digita (espera 300 ms sem digitar para não pesar o servidor).
    function adicionarPeca(p) {
        if (!(p.estoque > 0)) { return false; }
        var existente = itens.find(function (i) { return i.id === p.id; });
        if (existente) {
            if (existente.qtd >= existente.estoque) { return false; }
            existente.qtd += 1;
        } else {
            itens.push({ id: p.id, nome: p.nome, tamanho: p.tamanho, preco: p.preco, estoque: p.estoque, qtd: 1 });
        }
        desenhar();
        return true;
    }

    (function buscaPecas() {
        var campos = { nome: $('busca-nome'), codigo: $('busca-codigo'), fornecedor: $('busca-fornecedor'), fornecedorId: $('busca-fornecedor-id'), estoque: $('busca-estoque') };
        if (!campos.nome) { return; }
        var lista = $('busca-lista'), caixa = $('busca-resultados'), info = $('busca-info');
        var botaoMais = $('busca-mais'), botaoLimpar = $('busca-limpar');
        var timer = null, chamada = 0, pagina = 1, resultados = [];
        var textoInicial = info.textContent;

        function filtros() {
            return {
                nome: campos.nome.value.trim(), codigo: campos.codigo.value.trim(),
                fornecedor: campos.fornecedorId.value, fornecedorNome: campos.fornecedorId.value ? '' : campos.fornecedor.value.trim(),
                estoque: campos.estoque.value
            };
        }
        function temFiltro(f) { return f.nome !== '' || f.codigo !== '' || f.fornecedor !== '' || f.fornecedorNome !== '' || f.estoque !== ''; }

        function qtdNaVenda(id) {
            var i = itens.find(function (x) { return x.id === id; });
            return i ? i.qtd : 0;
        }

        function linha(p) {
            var tr = document.createElement('tr');
            var naVenda = qtdNaVenda(p.id);
            var semEstoque = !(p.estoque > 0);
            var esgotou = !semEstoque && naVenda >= p.estoque;
            tr.className = semEstoque ? 'peca-sem-estoque' : '';
            var detalhes = ['Cód. ' + p.id];
            if (p.referencia) { detalhes.push('Ref. ' + escapar(p.referencia)); }
            detalhes.push('Tam. ' + escapar(p.tamanho || '-'));
            var botao;
            var botaoEditar = '<button type="button" class="botao botao-secundario botao-pequeno botao-editar-peca" title="Editar a peça (preço, estoque, nome...)">Editar</button>';
            if (semEstoque) {
                botao = '<span class="selo-sem-estoque">Sem estoque</span>';
            } else if (esgotou) {
                botao = '<span class="texto-suave">Todas na venda</span>';
            } else {
                botao = '<button type="button" class="botao botao-primario botao-pequeno">' + (naVenda ? '+1' : 'Adicionar') + '</button>';
            }
            botao = '<span class="acoes-peca">' + botao + botaoEditar + '</span>';
            tr.innerHTML =
                '<td class="celula-nome"><strong>' + escapar(p.nome) + '</strong><small>' + detalhes.join(' · ') +
                (naVenda ? ' · <span class="na-venda">' + naVenda + ' na venda</span>' : '') + '</small></td>' +
                '<td>' + (p.fornecedor ? escapar(p.fornecedor) : '<span class="texto-suave">-</span>') + '</td>' +
                '<td class="texto-direita">' + moeda(p.preco) + '</td>' +
                '<td class="texto-direita">' + (semEstoque ? '0' : p.estoque) + '</td>' +
                '<td class="texto-direita">' + botao + '</td>';
            var editar = tr.querySelector('.botao-editar-peca');
            if (editar) { editar.addEventListener('click', function () { abrirJanelaProduto(p); }); }
            var b = tr.querySelector('button:not(.botao-editar-peca)');
            if (b) {
                b.addEventListener('click', function () {
                    if (adicionarPeca(p)) { tr.replaceWith(linha(p)); }
                });
            }
            return tr;
        }

        function desenharResultados(total) {
            lista.innerHTML = '';
            resultados.forEach(function (p) { lista.appendChild(linha(p)); });
            caixa.hidden = resultados.length === 0;
            if (!resultados.length) {
                info.textContent = 'Nenhuma peça encontrada com esses filtros.';
            } else {
                info.textContent = total === 1 ? '1 peça encontrada.' :
                    (resultados.length < total ? 'Mostrando ' + resultados.length + ' de ' + total + ' peças encontradas.' : total + ' peças encontradas.');
            }
        }

        function buscar(maisUma, aoTerminar) {
            var f = filtros();
            botaoLimpar.hidden = !temFiltro(f);
            if (!temFiltro(f)) {
                chamada++;
                resultados = []; lista.innerHTML = ''; caixa.hidden = true; botaoMais.hidden = true;
                info.textContent = textoInicial;
                return;
            }
            pagina = maisUma ? pagina + 1 : 1;
            var minha = ++chamada;
            if (!maisUma) { info.textContent = 'Procurando...'; }
            var url = 'buscar.php?tipo=pecas&pagina=' + pagina +
                '&nome=' + encodeURIComponent(f.nome) + '&codigo=' + encodeURIComponent(f.codigo) +
                '&fornecedor=' + encodeURIComponent(f.fornecedor) + '&fornecedor_nome=' + encodeURIComponent(f.fornecedorNome) + '&estoque=' + encodeURIComponent(f.estoque);
            fetch(url)
                .then(function (r) {
                    return r.text().then(function (t) {
                        var d = null;
                        try { d = JSON.parse(t); } catch (e) { d = null; }
                        if (r.ok && d && d.itens) { return d; }
                        var msg = d && d.erro ? d.erro : (r.status === 401 ? 'Sua sessão terminou. Recarregue a página e faça login de novo.' :
                            'Erro no servidor ao buscar as peças (código ' + r.status + ').');
                        if (!d) { console.error('buscar.php respondeu:', t.slice(0, 500)); }
                        throw new Error(msg);
                    });
                })
                .then(function (d) {
                    if (minha !== chamada) { return; }   // resposta antiga: já digitaram outra coisa
                    resultados = maisUma ? resultados.concat(d.itens || []) : (d.itens || []);
                    desenharResultados(d.total || 0);
                    botaoMais.hidden = !d.mais;
                    if (aoTerminar) { aoTerminar(d); }
                })
                .catch(function (erro) {
                    if (minha !== chamada) { return; }
                    info.textContent = 'Não foi possível buscar as peças. ' +
                        (erro && erro.message && !/fetch|network/i.test(erro.message) ? erro.message : 'Confira a conexão e tente de novo.');
                });
        }

        function agendar() { clearTimeout(timer); timer = setTimeout(function () { buscar(false); }, 300); }

        campos.nome.addEventListener('input', agendar);
        campos.codigo.addEventListener('input', agendar);
        // Fornecedor: digita e aparecem as sugestões (lista da página, sem ir ao servidor).
        // Enquanto não escolhe um, as peças já são filtradas pelo pedaço do nome digitado.
        var listaForn = $('fornecedor-sugestoes'), todosForn = window.FORNECEDORES_VENDA || [], marcado = -1;
        var semAcento = function (t) { return String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); };
        function escolherFornecedor(f) {
            campos.fornecedorId.value = f ? f.id : '';
            campos.fornecedor.value = f ? f.nome : '';
            listaForn.hidden = true;
            clearTimeout(timer);
            buscar(false);
        }
        function sugerirFornecedores() {
            var q = semAcento(campos.fornecedor.value.trim());
            var achados = todosForn.filter(function (f) { return q === '' || semAcento(f.nome).indexOf(q) !== -1; });
            // quem começa com o que foi digitado vem primeiro
            achados.sort(function (a, b) { return (semAcento(a.nome).indexOf(q) === 0 ? 0 : 1) - (semAcento(b.nome).indexOf(q) === 0 ? 0 : 1); });
            achados = achados.slice(0, 15);
            listaForn.innerHTML = '';
            marcado = -1;
            if (!achados.length) {
                listaForn.innerHTML = '<li class="sugestao-vazia">Nenhum fornecedor com esse nome</li>';
            }
            achados.forEach(function (f) {
                var li = document.createElement('li');
                li.textContent = f.nome;
                li.addEventListener('mousedown', function (ev) { ev.preventDefault(); escolherFornecedor(f); });
                li._forn = f;
                listaForn.appendChild(li);
            });
            listaForn.hidden = false;
        }
        campos.fornecedor.addEventListener('input', function () {
            campos.fornecedorId.value = '';   // mudou o texto: deixa de ser o fornecedor escolhido
            sugerirFornecedores();
            agendar();
        });
        campos.fornecedor.addEventListener('focus', sugerirFornecedores);
        campos.fornecedor.addEventListener('blur', function () { setTimeout(function () { listaForn.hidden = true; }, 150); });
        campos.fornecedor.addEventListener('keydown', function (ev) {
            var opcoes = Array.prototype.filter.call(listaForn.children, function (li) { return li._forn; });
            if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                if (!opcoes.length) { return; }
                ev.preventDefault();
                if (listaForn.hidden) { listaForn.hidden = false; }
                marcado = (marcado + (ev.key === 'ArrowDown' ? 1 : -1) + opcoes.length) % opcoes.length;
                opcoes.forEach(function (li, i) { li.classList.toggle('sugestao-marcada', i === marcado); });
                opcoes[marcado].scrollIntoView({ block: 'nearest' });
            } else if (ev.key === 'Enter') {
                ev.preventDefault();   // não envia a venda
                if (!listaForn.hidden && marcado >= 0 && opcoes[marcado]) { escolherFornecedor(opcoes[marcado]._forn); }
                else if (!listaForn.hidden && opcoes.length === 1) { escolherFornecedor(opcoes[0]._forn); }
                else { listaForn.hidden = true; clearTimeout(timer); buscar(false); }
            } else if (ev.key === 'Escape') {
                listaForn.hidden = true;
            }
        });
        campos.estoque.addEventListener('change', function () { clearTimeout(timer); buscar(false); });
        // Enter nos campos não envia a venda: busca na hora.
        // No Código (ex.: leitor de código de barras), se achar uma peça só e com estoque, já adiciona na venda.
        [campos.nome, campos.codigo].forEach(function (c) {
            c.addEventListener('keydown', function (ev) {
                if (ev.key !== 'Enter') { return; }
                ev.preventDefault();
                clearTimeout(timer);
                buscar(false, c !== campos.codigo ? null : function (d) {
                    if (d.total === 1 && d.itens.length === 1 && adicionarPeca(d.itens[0])) {
                        campos.codigo.value = '';
                        buscar(false);
                    }
                });
            });
        });
        botaoMais.addEventListener('click', function () { buscar(true); });

        // ---------- Janela para editar a peça ou cadastrar uma nova (mesma tela de Produtos, sem sair da venda) ----------
        var janela = $('janela-produto'), quadro = $('janela-produto-quadro');
        var janelaNovo = false;   // true = a janela aberta é de produto novo (ao salvar, a peça entra na venda)
        function abrirJanelaProduto(p) {
            janelaNovo = !p;
            if (!janela) { window.open('produto_form.php' + (p ? '?id=' + encodeURIComponent(p.id) : ''), '_blank'); return; }
            $('janela-produto-titulo').textContent = p ? 'Editar peça: ' + p.nome + (p.tamanho ? ' (Tam. ' + p.tamanho + ')' : '') : 'Novo produto';
            quadro.src = 'produto_form.php?janela=1' + (p ? '&id=' + encodeURIComponent(p.id) : '');
            janela.hidden = false;
            document.body.classList.add('com-janela');
        }
        var botaoNovo = $('novo-produto');
        if (botaoNovo) { botaoNovo.addEventListener('click', function () { abrirJanelaProduto(null); }); }

        // Depois de salvar: se a peça já está na venda, atualiza nome, preço e estoque dela
        function atualizarItemDaVenda(p) {
            var it = itens.find(function (i) { return i.id === p.id; });
            if (!it) { return; }
            if (!(p.estoque > 0)) { itens.splice(itens.indexOf(it), 1); desenhar(); return 'removida'; }
            it.nome = p.nome; it.tamanho = p.tamanho; it.preco = p.preco; it.estoque = p.estoque;
            if (it.qtd > it.estoque) { it.qtd = it.estoque; }
            desenhar();
        }
        function fecharJanelaProduto() {
            if (!janela || janela.hidden) { return; }
            janela.hidden = true;
            quadro.src = 'about:blank';
            document.body.classList.remove('com-janela');
        }
        if (janela) {
            $('janela-produto-fechar').addEventListener('click', fecharJanelaProduto);
            janela.addEventListener('mousedown', function (ev) { if (ev.target === janela) { fecharJanelaProduto(); } });
            document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { fecharJanelaProduto(); } });
            window.addEventListener('message', function (ev) {
                if (ev.origin !== window.location.origin || !ev.data || ev.data.tipo !== 'produto-janela') { return; }
                var eraNovo = janelaNovo;
                fecharJanelaProduto();
                if (ev.data.acao !== 'salvo') { return; }
                clearTimeout(timer);
                var idSalvo = Number(ev.data.id) || 0;
                if (eraNovo && idSalvo) {
                    // Produto novo: mostra ele na lista (busca pelo código) e já põe na venda se tiver estoque
                    campos.nome.value = ''; campos.fornecedor.value = ''; campos.fornecedorId.value = ''; campos.estoque.value = '';
                    campos.codigo.value = String(idSalvo);
                    buscar(false, function (d) {
                        var p = (d.itens || []).find(function (x) { return Number(x.id) === idSalvo; });
                        if (p && adicionarPeca(p)) {
                            desenharResultados(d.total || 0);
                            info.textContent = 'Produto cadastrado e adicionado à venda.';
                        } else {
                            info.textContent = 'Produto cadastrado' + (p ? ' (sem estoque, por isso não entrou na venda).' : '.');
                        }
                    });
                    return;
                }
                // Peça editada: atualiza a lista e, se ela já está na venda, os dados dela na venda
                buscar(false, function () { info.textContent = 'Peça salva. ' + info.textContent; });
                if (idSalvo && itens.some(function (i) { return i.id === idSalvo; })) {
                    fetch('buscar.php?tipo=pecas&pagina=1&codigo=' + encodeURIComponent(idSalvo))
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            var p = (d.itens || []).find(function (x) { return Number(x.id) === idSalvo; });
                            if (p && atualizarItemDaVenda(p) === 'removida') {
                                info.textContent = 'Peça salva. Ela ficou sem estoque e saiu da venda.';
                            }
                        })
                        .catch(function () { /* a lista já foi atualizada; a venda confere o estoque ao finalizar */ });
                }
            });
        }
        botaoLimpar.addEventListener('click', function () {
            campos.nome.value = ''; campos.codigo.value = ''; campos.fornecedor.value = ''; campos.fornecedorId.value = ''; campos.estoque.value = '';
            buscar(false);
            campos.nome.focus();
        });
        // Quando um item sai da venda ou muda a quantidade, atualiza o "na venda" da lista
        document.addEventListener('itens-alterados', function () {
            if (resultados.length) { lista.innerHTML = ''; resultados.forEach(function (p) { lista.appendChild(linha(p)); }); }
        });
    })();

    // A cliente escolhida fica escrita no próprio campo de busca (com destaque).
    // Se apagar ou mudar o texto, a escolha é desfeita e a busca recomeça.
    var nomeClienteEscolhida = '';
    function escolherCliente(c) {
        $('cliente-id').value = c ? c.id : '';
        var campoCliente = $('cliente-busca');
        nomeClienteEscolhida = c ? String(c.nome || '') : '';
        if (c) { campoCliente.value = nomeClienteEscolhida; }
        campoCliente.classList.toggle('campo-escolhido', !!c);
        var rotulo = $('cliente-escolhido');
        if (rotulo) { rotulo.textContent = ''; }
        mostrarCredito(c && typeof c.credito === 'number' ? cent(c.credito) : null);
        mostrarFretesAnteriores(c ? c.id : null);
        // Avisa o cálculo de frete (frete_venda.js) que a cliente mudou
        document.dispatchEvent(new CustomEvent('cliente-escolhida', { detail: c || null }));
        if (c) {
            // Confere o saldo atualizado no servidor
            var pedido = c.id;
            fetch('buscar.php?tipo=credito&id=' + encodeURIComponent(c.id))
                .then(function (r) { return r.json(); })
                .then(function (d) { if ($('cliente-id').value === String(pedido) && typeof d.credito === 'number') { mostrarCredito(cent(d.credito)); } })
                .catch(function () {});
        }
        resumo();
    }

    // ---------- Crédito na loja ----------
    // saldo = centavos (null = ainda carregando); sem cliente esconde o quadro
    function mostrarCredito(saldo) {
        var bloco = $('bloco-credito'), info = $('credito-info'), campo = $('campo-credito');
        if (!bloco) { return; }
        var temCliente = $('cliente-id').value !== '';
        bloco.hidden = !temCliente;
        if (!temCliente) { saldoCredito = 0; $('credito_usar').value = ''; resumo(); return; }
        if (saldo === null) { info.innerHTML = 'Conferindo o crédito da cliente...'; return; }
        saldoCredito = saldo;
        if (saldo > 0) {
            info.innerHTML = 'Crédito na loja disponível: <strong>' + moeda(saldo / 100) + '</strong>';
            bloco.className = 'bloco-credito tem-credito';
            campo.hidden = false;
        } else {
            info.innerHTML = 'Esta cliente não tem crédito na loja.';
            bloco.className = 'bloco-credito';
            campo.hidden = true;
            $('credito_usar').value = '';
        }
        resumo();
    }

    // ---------- Fretes anteriores da cliente ----------
    // Referência para digitar o frete: data, valor da compra e frete cobrado nas compras anteriores
    function dataCurta(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0].slice(2) : ''; }
    function mostrarFretesAnteriores(clienteId) {
        var bloco = $('fretes-anteriores');
        if (!bloco) { return; }
        var resumoEl = $('fretes-resumo'), listaEl = $('fretes-lista'), corpo = $('fretes-linhas'), ver = $('fretes-ver');
        corpo.innerHTML = '';
        listaEl.hidden = true;
        ver.hidden = true;
        bloco.hidden = !clienteId;
        if (!clienteId) { return; }
        resumoEl.textContent = 'Conferindo os fretes anteriores da cliente...';
        var pedido = String(clienteId);
        fetch('buscar.php?tipo=fretes&id=' + encodeURIComponent(clienteId), { headers: { 'Accept': 'application/json' } })
            .then(function (r) {
                return r.text().then(function (t) {
                    try { return JSON.parse(t); } catch (e) { throw new Error('o servidor respondeu ' + r.status + (t ? ': ' + t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160) : '')); }
                });
            })
            .then(function (d) {
                if ($('cliente-id').value !== pedido) { return; }   // a cliente mudou enquanto buscava
                if (!d || !Array.isArray(d.itens)) { throw new Error(d && d.erro ? d.erro : 'resposta inválida'); }
                if (!d.itens.length) {
                    resumoEl.textContent = d.compras > 0
                        ? 'Nenhuma das ' + d.compras + ' compra(s) anteriores desta cliente teve frete.'
                        : 'Esta cliente ainda não tem compras anteriores.';
                    return;
                }
                var ult = d.itens[0];
                resumoEl.innerHTML = 'Último frete: <strong>' + moeda(ult.frete) + '</strong> em ' + dataCurta(ult.data)
                    + ' (compra de ' + moeda(ult.compra) + ')'
                    + (d.qtd > 1 ? '<br>Média: <strong>' + moeda(d.media) + '</strong> em ' + d.qtd + ' compras com frete'
                        + (d.menor !== d.maior ? ' (de ' + moeda(d.menor) + ' a ' + moeda(d.maior) + ')' : '') : '');
                d.itens.forEach(function (f) {
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td><a href="venda_detalhe.php?id=' + f.venda + '" target="_blank" rel="noopener" title="Abrir a venda #' + f.venda + '">' + dataCurta(f.data) + '</a></td>'
                        + '<td class="texto-direita">' + moeda(f.compra) + '<small>' + f.pecas + (f.pecas === 1 ? ' peça' : ' peças') + '</small></td>'
                        + '<td class="texto-direita"><strong>' + moeda(f.frete) + '</strong></td>'
                        + '<td><button type="button" class="botao botao-secundario botao-pequeno" title="Pôr este valor no campo Frete">Usar</button></td>';
                    tr.querySelector('button').addEventListener('click', function () {
                        var campo = $('frete');
                        if (!campo) { return; }
                        campo.value = f.frete.toFixed(2).replace('.', ',');
                        campo.dispatchEvent(new Event('input', { bubbles: true }));
                    });
                    corpo.appendChild(tr);
                });
                $('fretes-rodape').textContent = d.qtd > d.itens.length
                    ? 'Mostrando as ' + d.itens.length + ' mais recentes de ' + d.qtd + '. Clique na data para abrir a venda.'
                    : 'Clique na data para abrir a venda.';
                ver.textContent = 'Ver fretes anteriores (' + d.qtd + ')';
                ver.hidden = false;
            })
            .catch(function (erro) {
                if ($('cliente-id').value === pedido) {
                    resumoEl.textContent = 'Não foi possível buscar os fretes anteriores' + (erro && erro.message ? ' (' + erro.message + ')' : '') + '.';
                }
            });
    }
    if ($('fretes-ver')) {
        $('fretes-ver').addEventListener('click', function () {
            var lista = $('fretes-lista');
            lista.hidden = !lista.hidden;
            this.textContent = (lista.hidden ? 'Ver' : 'Esconder') + ' fretes anteriores' + this.textContent.replace(/^.*fretes anteriores/, '');
        });
    }

    // Depois de editar a cliente na janela (cliente_janela.js): atualiza o nome mostrado sem desfazer a escolha
    window.atualizarNomeClienteVenda = function (nome) {
        if (!nome || $('cliente-id').value === '') { return; }
        nomeClienteEscolhida = String(nome);
        $('cliente-busca').value = nomeClienteEscolhida;
    };

    $('cliente-busca').addEventListener('input', function () {
        if ($('cliente-id').value !== '') { escolherCliente(null); }   // mexeu no texto: desfaz a escolha
    });
    autocomplete('cliente-busca', 'cliente-sugestoes', 'cliente', escolherCliente, function (c) {
        return '<strong>' + escapar(c.nome) + '</strong> <small>' + escapar(c.cpf) + '</small>';
    });

    // ---------- Itens ----------
    function desenharItens() {
        var corpo = $('itens');
        corpo.innerHTML = '';
        itens.forEach(function (it, idx) {
            var tr = document.createElement('tr');
            tr.innerHTML =
                '<td class="celula-nome"><strong>' + escapar(it.nome) + '</strong><small>Tam. ' + escapar(it.tamanho || '-') +
                ' · estoque ' + it.estoque + '</small>' +
                '<input type="hidden" name="produto_id[]" value="' + it.id + '"></td>' +
                '<td>' + moeda(it.preco) + '</td>' +
                '<td><input type="number" class="campo-qtd" name="quantidade[]" min="1" max="' + it.estoque + '" step="1" value="' + it.qtd + '"></td>' +
                '<td class="texto-direita"><strong>' + moeda(it.preco * it.qtd) + '</strong></td>' +
                '<td><button type="button" class="botao botao-perigo botao-pequeno" title="Remover">&times;</button></td>';
            tr.querySelector('.campo-qtd').addEventListener('input', function (e) {
                var n = parseInt(e.target.value, 10);
                it.qtd = isNaN(n) || n < 1 ? 1 : n;
                resumo();
                document.dispatchEvent(new CustomEvent('itens-alterados'));
                tr.children[3].innerHTML = '<strong>' + moeda(it.preco * it.qtd) + '</strong>';
            });
            tr.querySelector('button').addEventListener('click', function () { itens.splice(idx, 1); desenhar(); });
            corpo.appendChild(tr);
        });
        $('itens-vazio').hidden = itens.length > 0;
        $('tabela-itens').hidden = itens.length === 0;        document.dispatchEvent(new CustomEvent('itens-alterados'));
    }

    // ---------- Pagamentos ----------
    function formaPorId(id) { return formas.find(function (f) { return f.id === Number(id); }); }

    // ---------- Crediário (mesma conta do servidor: centavos que sobram vão na 1ª parcela) ----------
    function somarMeses(iso, meses) {
        var p = String(iso || '').split('-');
        if (p.length !== 3) { return ''; }
        var ano = Number(p[0]), mes = Number(p[1]) - 1 + meses, dia = Number(p[2]);
        ano += Math.floor(mes / 12);
        mes = ((mes % 12) + 12) % 12;
        var ultimo = new Date(ano, mes + 1, 0).getDate();
        var d = Math.min(dia, ultimo);
        return ano + '-' + String(mes + 1).padStart(2, '0') + '-' + String(d).padStart(2, '0');
    }
    function dataBr(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : ''; }

    function previaParcelas(p) {
        var n = Math.max(1, Number(p.parcelas) || 1);
        var total = cent(p.valor);
        if (total <= 0 || !p.vencimento) { return 'Informe o valor e o 1º vencimento.'; }
        var base = Math.floor(total / n), resto = total - base * n;
        var linhas = [];
        for (var i = 1; i <= n; i++) {
            linhas.push('<li><span>' + i + '/' + n + ' · ' + dataBr(somarMeses(p.vencimento, i - 1)) + '</span><strong>' +
                        moeda((base + (i === 1 ? resto : 0)) / 100) + '</strong></li>');
        }
        var titulo = resto === 0 ? n + 'x de ' + moeda(base / 100) : n + ' parcelas (1ª de ' + moeda((base + resto) / 100) + ')';
        return '<strong>' + titulo + '</strong><ul>' + linhas.join('') + '</ul>';
    }

    function desenharPagamentos() {
        var area = $('pagamentos');
        area.innerHTML = '';
        pagamentos.forEach(function (p, idx) {
            var forma = formaPorId(p.forma_id);   // sem forma escolhida: "Selecione a forma..."
            var div = document.createElement('div');
            div.className = 'linha-pagamento';

            var opcoes = '<option value="0"' + (forma ? '' : ' selected') + '>Selecione a forma...</option>' + formas.map(function (f) {
                return '<option value="' + f.id + '"' + (f.id === p.forma_id ? ' selected' : '') + '>' + escapar(f.rotulo) + '</option>';
            }).join('');
            var bandeiras = '';
            if (forma && forma.cartao && forma.bandeiras.length) {
                bandeiras = '<select name="bandeira_id[]" class="p-bandeira">' + forma.bandeiras.map(function (b) {
                    return '<option value="' + b.id + '"' + (b.id === p.bandeira_id ? ' selected' : '') + '>' + escapar(b.nome) + '</option>';
                }).join('') + '</select>';
            } else {
                bandeiras = '<input type="hidden" name="bandeira_id[]" value="0">';
            }

            var crediario = '';
            if (forma && forma.crediario) {
                p.parcelas = Math.min(cred.max, Math.max(1, Number(p.parcelas) || 1));
                p.vencimento = p.vencimento || cred.primeiro;
                var opParc = '';
                for (var n = 1; n <= cred.max; n++) {
                    opParc += '<option value="' + n + '"' + (n === p.parcelas ? ' selected' : '') + '>' + n + 'x</option>';
                }
                crediario =
                    '<div class="crediario-opcoes">' +
                    '<label>Parcelas<select name="parcelas_pagto[]" class="p-parcelas">' + opParc + '</select></label>' +
                    '<label>1º vencimento<input type="date" name="venc_pagto[]" class="p-venc" value="' + escapar(p.vencimento) +
                    '" min="' + escapar(cred.min) + '" max="' + escapar(cred.limite) + '"></label>' +
                    '</div><div class="crediario-previa"></div>';
            } else {
                crediario = '<input type="hidden" name="parcelas_pagto[]" value="0"><input type="hidden" name="venc_pagto[]" value="">';
            }

            div.innerHTML =
                '<select name="forma_id[]" class="p-forma' + (forma ? '' : ' p-forma-vazia') + '">' + opcoes + '</select>' + bandeiras +
                '<input type="text" name="valor_pagto[]" class="p-valor" inputmode="decimal" placeholder="0,00" value="' +
                (p.valor > 0 ? p.valor.toFixed(2).replace('.', ',') : '') + '">' + crediario +
                (pagamentos.length > 1 ? '<button type="button" class="botao botao-perigo botao-pequeno" title="Remover">&times;</button>' : '');
            if (forma && forma.crediario) { div.classList.add('linha-crediario'); }

            div.querySelector('.p-forma').addEventListener('change', function (e) {
                p.forma_id = Number(e.target.value);
                var f = formaPorId(p.forma_id);
                p.bandeira_id = f && f.bandeiras.length ? f.bandeiras[0].id : 0;
                desenharPagamentos();
                resumo();   // libera o Finalizar quando a forma foi escolhida
            });
            var selParc = div.querySelector('.p-parcelas');
            if (selParc) { selParc.addEventListener('change', function (e) { p.parcelas = Number(e.target.value); resumo(); }); }
            var campoVenc = div.querySelector('.p-venc');
            if (campoVenc) { campoVenc.addEventListener('input', function (e) { p.vencimento = e.target.value; resumo(); }); }
            var sel = div.querySelector('.p-bandeira');
            if (sel) { sel.addEventListener('change', function (e) { p.bandeira_id = Number(e.target.value); }); }
            div.querySelector('.p-valor').addEventListener('input', function (e) {
                p.valor = decimal(e.target.value);
                p.auto = false;
                resumo();
            });
            var rem = div.querySelector('button');
            if (rem) { rem.addEventListener('click', function () { pagamentos.splice(idx, 1); p.auto = false; desenhar(); }); }
            area.appendChild(div);
        });
    }

    // ---------- Totais ----------
    function totais() {
        var sub = itens.reduce(function (s, i) { return s + cent(i.preco) * i.qtd; }, 0);
        var desc = cent(decimal($('desconto').value));
        var campoCred = $('credito_usar');
        var credPedido = campoCred && $('cliente-id').value !== '' ? cent(decimal(campoCred.value)) : 0;
        var credMax = Math.min(saldoCredito, Math.max(0, sub - desc));   // não passa do saldo nem do valor da venda
        var credito = Math.max(0, Math.min(credPedido, credMax));
        var campoFrete = $('frete');
        var frete = campoFrete ? Math.max(0, cent(decimal(campoFrete.value))) : 0;
        var total = Math.max(0, sub - desc - credito) + frete;   // Total a pagar: produtos + frete
        var pago = pagamentos.reduce(function (s, p) { return s + cent(p.valor); }, 0);
        return { sub: sub, desc: desc, credito: credito, credPedido: credPedido, credMax: credMax, frete: frete, total: total, pago: pago };
    }

    function resumo() {
        // Com um único pagamento "automático", o valor acompanha o total da venda
        if (pagamentos.length === 1 && pagamentos[0].auto) {
            pagamentos[0].valor = totais().total / 100;
            var campo = document.querySelector('.p-valor');
            if (campo && document.activeElement !== campo) {
                campo.value = pagamentos[0].valor > 0 ? pagamentos[0].valor.toFixed(2).replace('.', ',') : '';
            }
        }
        // Prévia das parcelas do crediário
        var linhasPagto = document.querySelectorAll('#pagamentos .linha-pagamento');
        var qtdCrediario = 0;
        var semForma = 0;   // linhas de pagamento ainda sem forma escolhida (obrigatória só para finalizar)
        pagamentos.forEach(function (p, idx) {
            var f = formaPorId(p.forma_id);
            if (!f) { semForma++; }
            var previa = linhasPagto[idx] ? linhasPagto[idx].querySelector('.crediario-previa') : null;
            if (f && f.crediario) { qtdCrediario++; }
            if (previa) { previa.innerHTML = previaParcelas(p); }
        });
        var t = totais();
        $('r-subtotal').textContent = moeda(t.sub / 100);
        $('r-desconto').textContent = moeda(t.desc / 100);
        $('linha-credito').hidden = t.credito === 0;
        $('r-credito').textContent = '- ' + moeda(t.credito / 100);
        var avisoCred = $('credito-aviso');
        var credExcede = t.credPedido > t.credMax;
        if (avisoCred) {
            avisoCred.hidden = !credExcede;
            avisoCred.textContent = credExcede ? 'Máximo que pode usar agora: ' + moeda(t.credMax / 100) + '.' : '';
        }
        if ($('linha-frete')) { $('linha-frete').hidden = t.frete === 0; $('r-frete').textContent = moeda(t.frete / 100); }
        $('r-total').textContent = moeda(t.total / 100);
        $('r-pago').textContent = moeda(t.pago / 100);
        var dif = t.total - t.pago;
        var el = $('r-dif');
        el.textContent = moeda(dif / 100);
        el.className = dif === 0 ? 'ok' : 'alerta-texto';
        // A cliente é obrigatória tanto para finalizar quanto para deixar em condição
        var temCliente = $('cliente-id').value !== '';
        var temVendedor = $('vendedor_id').value !== '';
        // Crédito da loja que cobre a venda inteira: fecha com total zero (sem pagamento)
        var creditoCobre = t.credito > 0 && t.total === 0 && t.desc <= t.sub;
        $('finalizar').disabled = !(temCliente && temVendedor && itens.length > 0 && qtdCrediario <= 1 && !credExcede &&
            (creditoCobre || (pagamentos.length > 0 && semForma === 0 && dif === 0 && t.total > 0)));
        if (qtdCrediario > 1) { el.textContent = 'Use o crediário em uma linha só'; el.className = 'alerta-texto'; }
        // Sem forma escolhida: só o Finalizar precisa dela (a Condição grava sem pagamento), então o aviso é neutro
        if (semForma > 0 && !creditoCobre && dif === 0) { el.textContent = 'Forma: só para finalizar'; el.className = ''; }
        if (creditoCobre) { el.textContent = moeda(0); el.className = 'ok'; }
        if (credExcede) { el.textContent = 'Diminua o crédito usado'; el.className = 'alerta-texto'; }
        if ($('condicao')) { $('condicao').disabled = !(temCliente && temVendedor && itens.length > 0); }
        var aviso = $('aviso-cliente');
        aviso.hidden = (temCliente && temVendedor) || itens.length === 0;
        aviso.textContent = !temCliente && !temVendedor ? 'Selecione a cliente e o vendedor para continuar.'
            : (!temCliente ? 'Selecione a cliente para continuar.' : 'Selecione o vendedor para continuar.');
    }

    function desenhar() { desenharItens(); desenharPagamentos(); resumo(); }

    // ---------- Início ----------
    $('desconto').addEventListener('input', resumo);
    if ($('frete')) { $('frete').addEventListener('input', resumo); }
    $('vendedor_id').addEventListener('change', resumo);
    if ($('credito_usar')) {
        $('credito_usar').addEventListener('input', resumo);
        $('credito-maximo').addEventListener('click', function () {
            var t = totais();
            $('credito_usar').value = (t.credMax / 100).toFixed(2).replace('.', ',');
            resumo();
        });
    }

    // Condição: confirma antes de gravar sem pagamento
    var botaoCondicao = $('condicao');
    if (botaoCondicao) {
        botaoCondicao.addEventListener('click', function (ev) {
            var nome = nomeClienteEscolhida || 'a cliente';
            if (!window.confirm('Deixar estas peças em condição para ' + nome + '? Elas saem do estoque e o pagamento fica para depois.')) {
                ev.preventDefault();
            }
        });
    }

    $('add-pagamento').addEventListener('click', function () {
        if (!formas.length) { return; }
        var t = totais();
        pagamentos.forEach(function (p) { p.auto = false; });
        pagamentos.push({ forma_id: 0, valor: Math.max(0, (t.total - t.pago) / 100), bandeira_id: 0, auto: false });   // forma a escolher
        desenhar();
    });

    // Repovoa a tela quando o servidor devolveu erros
    (estado.itens || []).forEach(function (i) { itens.push({ id: i.id, nome: i.nome, tamanho: i.tamanho, preco: i.preco, estoque: i.estoque, qtd: i.qtd }); });
    (estado.pagamentos || []).forEach(function (p) {
        pagamentos.push({ forma_id: p.forma_id, valor: p.valor, bandeira_id: p.bandeira_id, auto: false, parcelas: p.parcelas || 0, vencimento: p.vencimento || '' });
    });
    if (estado.cliente) { escolherCliente(estado.cliente); }
    if (!pagamentos.length && formas.length) {
        pagamentos.push({ forma_id: 0, valor: 0, bandeira_id: 0, auto: true });   // começa sem forma: condição não precisa, finalizar exige
    }
    desenhar();
})();

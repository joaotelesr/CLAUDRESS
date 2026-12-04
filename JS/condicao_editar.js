/**
 * condicao_editar.js - Tela "Editar condição": busca peças (buscar.php?tipo=pecas, só com estoque), adiciona à lista,
 * muda quantidades, tira peças e recalcula o resumo. O servidor confere tudo de novo ao salvar.
 */
(function () {
    'use strict';

    var dados = window.CONDICAO_EDITAR || { itens: [] };
    var itens = (dados.itens || []).map(function (i) {
        return {
            id: +i.id, nome: i.nome || '', tamanho: i.tamanho || '', referencia: i.referencia || '',
            preco: +i.preco || 0, qtd: Math.max(0, parseInt(i.qtd, 10) || 0),
            estoque: +i.estoque || 0, original: parseInt(i.original, 10) || 0
        };
    });

    var corpo = document.getElementById('itens');
    var vazio = document.getElementById('itens-vazio');
    var campoNome = document.getElementById('busca-nome');
    var campoCodigo = document.getElementById('busca-codigo');
    var info = document.getElementById('busca-info');
    var caixaResultados = document.getElementById('busca-resultados');
    var listaResultados = document.getElementById('busca-lista');
    var botaoMais = document.getElementById('busca-mais');
    var campoDesconto = document.getElementById('desconto');
    var campoFrete = document.getElementById('frete');

    function moeda(v) {
        return 'R$ ' + (Math.round(v * 100) / 100).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }
    function numero(texto) {
        var t = String(texto || '').trim().replace(/\s|R\$/g, '');
        if (t.indexOf(',') >= 0) { t = t.replace(/\./g, '').replace(',', '.'); }
        var n = parseFloat(t);
        return isNaN(n) ? 0 : n;
    }
    function qtdTexto(n) { return String(Math.round(n * 1000) / 1000).replace('.', ','); }
    function el(tag, classe, texto) {
        var x = document.createElement(tag);
        if (classe) { x.className = classe; }
        if (texto !== undefined) { x.textContent = texto; }
        return x;
    }
    function acharItem(id) {
        for (var i = 0; i < itens.length; i++) { if (itens[i].id === id) { return itens[i]; } }
        return null;
    }

    // ---------- Lista de peças da condição ----------
    function desenharItens() {
        corpo.innerHTML = '';
        var visiveis = 0;
        itens.forEach(function (item) {
            var tirada = item.qtd === 0;
            if (!tirada) { visiveis++; }
            var tr = el('tr', tirada ? 'linha-tirada' : '');

            var tdNome = el('td', 'celula-nome');
            tdNome.appendChild(el('strong', '', item.nome));
            if (item.original === 0) {
                tdNome.appendChild(el('span', 'selo-nova', 'nova'));
            } else if (tirada) {
                tdNome.appendChild(el('span', 'selo-mudou', 'volta ao estoque'));
            } else if (item.qtd !== item.original) {
                tdNome.appendChild(el('span', 'selo-mudou', 'era ' + item.original));
            }
            var detalhes = [];
            if (item.tamanho) { detalhes.push('Tam. ' + item.tamanho); }
            detalhes.push('Cód. ' + item.id + (item.referencia ? ' · Ref. ' + item.referencia : ''));
            tdNome.appendChild(el('small', '', detalhes.join(' · ')));
            var hid = document.createElement('input');
            hid.type = 'hidden'; hid.name = 'produto_id[]'; hid.value = item.id;
            tdNome.appendChild(hid);
            tr.appendChild(tdNome);

            tr.appendChild(el('td', '', moeda(item.preco)));

            var tdQtd = el('td');
            var q = document.createElement('input');
            q.type = 'number'; q.name = 'quantidade[]'; q.className = 'campo-qtd';
            q.min = item.original > 0 ? '0' : '1'; q.max = String(Math.max(item.original, Math.floor(item.estoque)));
            q.step = '1'; q.value = item.qtd;
            q.title = 'Disponível: ' + qtdTexto(item.estoque);
            if (tirada) { q.type = 'hidden'; }
            q.addEventListener('input', function () {
                var n = parseInt(q.value, 10);
                if (isNaN(n)) { return; }
                var max = Math.max(item.original, Math.floor(item.estoque));
                n = Math.max(item.original > 0 ? 0 : 1, Math.min(n, max));
                item.qtd = n;
                if (n === 0) { desenharItens(); } else { atualizarResumo(); atualizarLinha(tr, item); }
            });
            q.addEventListener('change', function () { q.value = item.qtd; });
            tdQtd.appendChild(q);
            if (tirada) { tdQtd.appendChild(document.createTextNode('0')); }
            tr.appendChild(tdQtd);

            var tdSub = el('td', 'texto-direita subtotal', moeda(item.preco * item.qtd));
            tr.appendChild(tdSub);

            var tdAcao = el('td', 'texto-direita');
            var b = el('button', 'botao botao-secundario botao-pequeno', tirada ? 'Manter' : 'Tirar');
            b.type = 'button';
            b.title = tirada ? 'Manter a peça na condição' : 'Tirar da condição (a peça volta ao estoque ao salvar)';
            b.addEventListener('click', function () {
                if (tirada) {
                    item.qtd = item.original;
                } else if (item.original === 0) {
                    itens.splice(itens.indexOf(item), 1);   // peça nova: só sai da lista
                } else {
                    item.qtd = 0;
                }
                desenharItens();
                desenharResultados();
            });
            tdAcao.appendChild(b);
            tr.appendChild(tdAcao);

            corpo.appendChild(tr);
        });
        vazio.hidden = visiveis > 0;
        atualizarResumo();
    }

    function atualizarLinha(tr, item) {
        var sub = tr.querySelector('.subtotal');
        if (sub) { sub.textContent = moeda(item.preco * item.qtd); }
        var nome = tr.querySelector('.celula-nome');
        var selo = nome.querySelector('.selo-mudou');
        if (item.original > 0) {
            if (item.qtd !== item.original) {
                if (!selo) { selo = el('span', 'selo-mudou'); nome.insertBefore(selo, nome.querySelector('small')); }
                selo.textContent = 'era ' + item.original;
            } else if (selo) {
                selo.remove();
            }
        }
    }

    function atualizarResumo() {
        var pecas = 0, subtotal = 0, novas = 0, voltam = 0;
        itens.forEach(function (i) {
            pecas += i.qtd;
            subtotal += i.preco * i.qtd;
            if (i.qtd > i.original) { novas += i.qtd - i.original; }
            if (i.qtd < i.original) { voltam += i.original - i.qtd; }
        });
        var desconto = numero(campoDesconto.value);
        var frete = numero(campoFrete.value);
        document.getElementById('r-pecas').textContent = qtdTexto(pecas);
        document.getElementById('r-subtotal').textContent = moeda(subtotal);
        document.getElementById('r-desconto').textContent = moeda(desconto);
        document.getElementById('r-frete').textContent = moeda(frete);
        document.getElementById('r-total').textContent = moeda(Math.max(0, subtotal - desconto) + frete);

        var partes = [];
        if (novas > 0) { partes.push(novas + (novas === 1 ? ' peça sai' : ' peças saem') + ' do estoque'); }
        if (voltam > 0) { partes.push(voltam + (voltam === 1 ? ' peça volta' : ' peças voltam') + ' ao estoque'); }
        document.getElementById('r-mudancas').textContent = partes.length ? 'Ao salvar: ' + partes.join(' e ') + '.' : '';
        document.getElementById('salvar').disabled = pecas <= 0;
    }

    campoDesconto.addEventListener('input', atualizarResumo);
    campoFrete.addEventListener('input', atualizarResumo);

    // ---------- Busca de peças ----------
    var resultados = [], pagina = 1, temMais = false, espera = null, pedido = 0;

    function adicionar(p) {
        var item = acharItem(p.id);
        if (item) {
            var max = Math.max(item.original, Math.floor(item.estoque));
            if (item.qtd < max) { item.qtd++; }
        } else {
            itens.push({
                id: p.id, nome: p.nome, tamanho: p.tamanho || '', referencia: p.referencia || '',
                preco: +p.preco || 0, qtd: 1, estoque: +p.estoque || 0, original: 0
            });
        }
        desenharItens();
        desenharResultados();
    }

    function desenharResultados() {
        listaResultados.innerHTML = '';
        resultados.forEach(function (p) {
            var item = acharItem(p.id);
            var reservadas = item ? item.original : 0;
            var disponivel = (+p.estoque || 0) + reservadas;   // estoque da loja + o que esta condição já segura
            var naLista = item ? item.qtd : 0;
            var tr = el('tr');

            var tdNome = el('td', 'celula-nome');
            tdNome.appendChild(el('strong', '', p.nome));
            var det = [];
            if (p.tamanho) { det.push('Tam. ' + p.tamanho); }
            det.push('Cód. ' + p.id + (p.referencia ? ' · Ref. ' + p.referencia : ''));
            tdNome.appendChild(el('small', '', det.join(' · ')));
            if (naLista > 0) { tdNome.appendChild(el('small', 'na-venda', naLista + ' na condição')); }
            tr.appendChild(tdNome);
            tr.appendChild(el('td', '', p.fornecedor || '-'));
            tr.appendChild(el('td', 'texto-direita', moeda(+p.preco || 0)));
            tr.appendChild(el('td', 'texto-direita', qtdTexto(+p.estoque || 0)));

            var tdB = el('td', 'texto-direita');
            var b = el('button', 'botao botao-primario botao-pequeno', 'Adicionar');
            b.type = 'button';
            if (naLista >= Math.floor(disponivel)) { b.disabled = true; b.title = 'Sem mais estoque desta peça'; }
            b.addEventListener('click', function () { adicionar(p); });
            tdB.appendChild(b);
            tr.appendChild(tdB);
            listaResultados.appendChild(tr);
        });
        caixaResultados.hidden = resultados.length === 0;
        botaoMais.hidden = !temMais;
    }

    function buscar(novaBusca) {
        var nome = campoNome.value.trim(), codigo = campoCodigo.value.trim();
        if (novaBusca) { pagina = 1; resultados = []; }
        if (nome === '' && codigo === '') {
            resultados = []; temMais = false;
            info.textContent = 'Digite o nome ou o código da peça. Só aparecem peças com estoque.';
            desenharResultados();
            return;
        }
        var meu = ++pedido;
        info.textContent = 'Buscando...';
        var url = 'buscar.php?tipo=pecas&estoque=com&nome=' + encodeURIComponent(nome)
                + '&codigo=' + encodeURIComponent(codigo) + '&pagina=' + pagina;
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (meu !== pedido) { return; }
                if (res.erro) { info.textContent = res.erro; return; }
                resultados = resultados.concat(res.itens || []);
                temMais = !!res.mais;
                info.textContent = res.total === 0 ? 'Nenhuma peça com estoque encontrada.'
                    : res.total + (res.total === 1 ? ' peça encontrada.' : ' peças encontradas.');
                desenharResultados();
            })
            .catch(function () {
                if (meu === pedido) { info.textContent = 'Não foi possível buscar as peças. Confira a conexão e tente de novo.'; }
            });
    }

    function agendar() {
        clearTimeout(espera);
        espera = setTimeout(function () { buscar(true); }, 300);
    }
    campoNome.addEventListener('input', agendar);
    campoCodigo.addEventListener('input', agendar);
    // Leitor de código de barras: Enter no código com uma peça só já adiciona
    campoCodigo.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter') { return; }
        ev.preventDefault();
        clearTimeout(espera);
        if (resultados.length === 1) { adicionar(resultados[0]); campoCodigo.value = ''; resultados = []; desenharResultados(); }
        else { buscar(true); }
    });
    campoNome.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); } });
    botaoMais.addEventListener('click', function () { pagina++; buscar(false); });

    document.getElementById('form-condicao').addEventListener('submit', function (ev) {
        var pecas = itens.reduce(function (s, i) { return s + i.qtd; }, 0);
        if (pecas <= 0) { ev.preventDefault(); vazio.hidden = false; }
    });

    desenharItens();
})();

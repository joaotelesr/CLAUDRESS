/**
 * frete_venda.js - Quadro "Entrega" da Nova venda.
 *  1) Para onde vai: endereço do cadastro da cliente ou outro endereço (CEP busca o endereço no ViaCEP).
 *     No outro endereço, pergunta se atualiza o cadastro (se ninguém responder, pergunta ao finalizar).
 *  2) Pacote: peso e medidas digitados (ou um atalho de pacote padrão).
 *  3) Frete: "Calcular frete" consulta o Melhor Envio (frete_cotar.php) com Correios e transportadoras; a opção mais
 *     barata já vai para o campo Frete do quadro Pagamento, e clicar em outra troca o valor.
 * Modo (radios frete_modo): "Não envia", "Só calcular o frete" (calculadora) ou "Calcular e gerar etiqueta" (a tela da
 * etiqueta abre depois de finalizar). Ao clicar em "Condição" a etiqueta não é gerada: o modo vira "só calcular".
 * Carregado ANTES do venda.js, que avisa a troca de cliente com o evento "cliente-escolhida".
 */
(function () {
    'use strict';

    var cfg = window.FRETE_VENDA || { pacotes: [], configurado: false, escolhido: {} };
    var modos = document.querySelectorAll('input[name="frete_modo"]');
    var painel = document.getElementById('frete-painel');
    if (!modos.length || !painel) { return; }
    function modo() { var r = document.querySelector('input[name="frete_modo"]:checked'); return r ? r.value : ''; }
    var caixa = { get checked() { return modo() !== ''; } };   // "envia para a cliente" (calcular ou etiqueta)

    function $(id) { return document.getElementById(id); }
    var medidas = ['peso', 'altura', 'largura', 'comprimento'];
    var clienteId = '';
    var pedidoAtual = 0;
    var freteAuto = '';        // último valor que este script colocou no campo Frete
    var espera = null;

    function moeda(v) { return 'R$ ' + Number(v).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
    function virgula(v) { return Number(v).toFixed(2).replace('.', ','); }
    function escapar(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function numeroCurto(v) { return String(v).replace('.', ',').replace(/(,\d*?)0+$/, '$1').replace(/,$/, ''); }
    function digitos(v) { return String(v || '').replace(/\D/g, ''); }

    function subtotal() {   // valor declarado = subtotal das peças (lido do resumo da venda)
        var el = $('r-subtotal');
        return el ? (parseFloat(el.textContent.replace(/[^\d,]/g, '').replace(',', '.')) || 0) : 0;
    }

    function outroEndereco() {
        var r = document.querySelector('input[name="entrega_tipo"]:checked');
        return !!r && r.value === 'outro';
    }

    function pacoteCompleto() {
        return medidas.every(function (c) { return $('frete-' + c) && $('frete-' + c).value.trim() !== ''; });
    }

    function mostrar(html) { $('frete-opcoes').innerHTML = html; }

    // ---------- Escolha do frete ----------
    function limparEscolha() {
        ['frete-servico', 'frete-servico-nome', 'frete-preco', 'frete-prazo'].forEach(function (id) { if ($(id)) { $(id).value = ''; } });
        if ($('frete-escolhido')) { $('frete-escolhido').textContent = ''; }
    }

    function escolher(o, forcar) {
        $('frete-servico').value = o.id;
        $('frete-servico-nome').value = o.rotulo || o.nome;
        $('frete-preco').value = o.preco;
        $('frete-prazo').value = o.prazo == null ? '' : o.prazo;
        var campo = $('frete');
        // Só troca o valor se o campo estiver vazio, com um valor que este script colocou, ou se clicaram na opção
        if (forcar || campo.value === '' || campo.value === freteAuto) {
            campo.value = virgula(o.preco);
            freteAuto = campo.value;
            campo.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if ($('frete-escolhido')) { $('frete-escolhido').textContent = (o.rotulo || o.nome) + (o.prazo ? ' · até ' + o.prazo + ' dia(s) úteis' : ''); }
        document.querySelectorAll('.frete-opcao').forEach(function (l) {
            l.classList.toggle('escolhida', l.getAttribute('data-id') === String(o.id));
        });
    }

    function desenharOpcoes(d) {
        var html = '';
        var disponiveis = d.opcoes.filter(function (o) { return !o.erro; });
        d.opcoes.forEach(function (o) {
            html += '<label class="frete-opcao' + (o.erro ? ' indisponivel' : '') + '" data-id="' + o.id + '">' +
                '<input type="radio" name="frete_opcao" value="' + o.id + '"' + (o.erro ? ' disabled' : '') + '>' +
                '<span class="frete-opcao-nome"><span class="frete-empresa">' + escapar(o.empresa) + '</span> ' + escapar(o.nome) +
                '<small>' + (o.erro ? escapar(o.erro) : (o.prazo ? 'até ' + o.prazo + ' dia(s) úteis' : '')) + '</small></span>' +
                '<strong>' + (o.erro ? '—' : moeda(o.preco)) + '</strong></label>';
        });
        mostrar(html || '<p class="frete-aviso">Nenhuma opção para este CEP.</p>');
        $('frete-opcoes').querySelectorAll('input[name="frete_opcao"]').forEach(function (r) {
            r.addEventListener('change', function () {
                var o = d.opcoes.filter(function (x) { return String(x.id) === r.value; })[0];
                if (o) { escolher(o, true); }
            });
        });
        // Mantém o serviço já escolhido (ex.: a página voltou com erro); senão, o mais barato
        var anterior = +($('frete-servico').value || cfg.escolhido.servico || 0);
        var alvo = disponiveis.filter(function (o) { return o.id === anterior; })[0] || disponiveis[0];
        if (alvo) {
            var radio = $('frete-opcoes').querySelector('input[value="' + alvo.id + '"]');
            if (radio) { radio.checked = true; }
            escolher(alvo, false);
        } else {
            limparEscolha();
        }
    }

    // ---------- Cálculo ----------
    function calcular() {
        if (!cfg.configurado || !caixa.checked) { return; }
        if (!clienteId) { mostrar('<p class="frete-aviso">Escolha a cliente primeiro.</p>'); return; }
        if (!pacoteCompleto()) { mostrar('<p class="frete-aviso frete-falta">Preencha o peso e as três medidas do pacote para calcular.</p>'); return; }
        var q = ['cliente=' + encodeURIComponent(clienteId)];
        medidas.forEach(function (c) { q.push(c + '=' + encodeURIComponent($('frete-' + c).value.trim())); });
        q.push('valor=' + encodeURIComponent(subtotal().toFixed(2)));
        if (outroEndereco()) {
            var cep = digitos($('entrega-cep').value);
            if (cep.length !== 8) { mostrar('<p class="frete-aviso frete-falta">Digite o CEP do outro endereço.</p>'); return; }
            q.push('cep=' + cep);
        }

        var pedido = ++pedidoAtual;
        mostrar('<p class="frete-aviso">Calculando o frete...</p>');
        fetch('frete_cotar.php?' + q.join('&'), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (pedido !== pedidoAtual) { return; }   // chegou a resposta de um pedido antigo
                var destino = outroEndereco()
                    ? [$('entrega-cidade').value, $('entrega-uf').value].filter(Boolean).join('/')
                    : (d.destino ? [d.destino.cidade, d.destino.uf].filter(Boolean).join('/') : '');
                var cepTxt = d.destino && d.destino.cep ? d.destino.cep.replace(/^(\d{5})(\d{3})$/, '$1-$2') : '';
                $('frete-destino').innerHTML = cepTxt ? 'Para <strong>' + escapar(destino || 'CEP') + '</strong> · CEP ' + escapar(cepTxt) : '';
                if (!d.ok) {
                    limparEscolha();
                    var extra = d.sem_cep && d.destino
                        ? ' <a href="cliente_form.php?id=' + encodeURIComponent(d.destino.cliente) + '" target="_blank" rel="noopener">Completar cadastro</a> ou use "Outro endereço".' : '';
                    mostrar('<p class="frete-aviso frete-erro">' + escapar(d.erro) + extra + '</p>');
                    return;
                }
                desenharOpcoes(d);
            })
            .catch(function () {
                if (pedido === pedidoAtual) { mostrar('<p class="frete-aviso frete-erro">Não foi possível calcular agora. Digite o frete à mão ou tente de novo.</p>'); }
            });
    }

    function calcularDepois() { clearTimeout(espera); espera = setTimeout(calcular, 700); }

    // ---------- Endereço ----------
    function carregarEnderecoCadastro() {
        var alvo = $('endereco-cadastro');
        if (!alvo) { return; }
        if (!clienteId) { alvo.textContent = 'Escolha a cliente para ver o endereço.'; return; }
        alvo.textContent = 'Carregando...';
        var pedido = clienteId;
        fetch('frete_cotar.php?so_endereco=1&cliente=' + encodeURIComponent(clienteId), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (pedido !== clienteId) { return; }
                alvo.textContent = d.texto || '';
                alvo.classList.toggle('frete-erro', !!d.ok && !d.completo);
                if (d.ok && !d.completo) { alvo.textContent += ' (falta ' + d.falta.join(', ') + ')'; }
            })
            .catch(function () { alvo.textContent = ''; });
    }

    function alternarEndereco() {
        var outro = outroEndereco();
        $('outro-endereco').hidden = !outro;
        limparEscolha();
        calcular();
    }

    var ultimoCep = '';
    function buscarCep() {
        var cep = digitos($('entrega-cep').value);
        var situacao = $('entrega-cep-situacao');
        if (cep.length !== 8 || cep === ultimoCep) { return; }
        ultimoCep = cep;
        $('entrega-cep').value = cep.slice(0, 5) + '-' + cep.slice(5);
        situacao.textContent = 'Buscando endereço...';
        fetch('https://viacep.com.br/ws/' + cep + '/json/')
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (digitos($('entrega-cep').value) !== cep) { return; }
                if (!d || d.erro) { situacao.textContent = 'CEP não encontrado. Preencha o endereço.'; return; }
                if (d.logradouro) { $('entrega-endereco').value = d.logradouro; }
                if (d.bairro) { $('entrega-bairro').value = d.bairro; }
                if (d.localidade) { $('entrega-cidade').value = d.localidade; }
                if (d.uf) { $('entrega-uf').value = d.uf; }
                situacao.textContent = 'Confira e informe o número.';
                $('entrega-numero').focus();
                calcular();
            })
            .catch(function () { ultimoCep = ''; situacao.textContent = 'Sem internet para buscar o CEP. Preencha à mão.'; calcular(); });
    }

    // ---------- Liga/desliga ----------
    function alternar() {
        painel.hidden = !caixa.checked;
        if ($('frete-modo-aviso')) { $('frete-modo-aviso').hidden = !caixa.checked; }
        if (!caixa.checked) {
            // Desmarcou: tira o frete que foi calculado (o digitado à mão fica)
            if ($('frete') && freteAuto !== '' && $('frete').value === freteAuto) {
                $('frete').value = '';
                $('frete').dispatchEvent(new Event('input', { bubbles: true }));
            }
            freteAuto = '';
            limparEscolha();
            return;
        }
        carregarEnderecoCadastro();
        if (pacoteCompleto()) { calcular(); } else if ($('frete-peso')) { $('frete-peso').focus(); }
    }

    // ---------- Início ----------
    if ($('frete-peso')) {
        var e = cfg.escolhido || {};
        if (e.peso !== '' && e.peso != null) {   // a página voltou com erro: mantém o que foi digitado
            $('frete-peso').value = e.peso; $('frete-altura').value = e.altura;
            $('frete-largura').value = e.largura; $('frete-comprimento').value = e.comprimento;
            if ($('frete') && $('frete').value !== '') { freteAuto = $('frete').value; }
        }
        document.querySelectorAll('[data-frete-pacote]').forEach(function (b) {
            b.addEventListener('click', function () {
                var p = cfg.pacotes[+b.getAttribute('data-frete-pacote')];
                $('frete-peso').value = numeroCurto(p.peso); $('frete-altura').value = p.altura;
                $('frete-largura').value = p.largura; $('frete-comprimento').value = p.comprimento;
                document.querySelectorAll('[data-frete-pacote]').forEach(function (x) { x.classList.toggle('ativo', x === b); });
                calcular();
            });
        });
        medidas.forEach(function (c) {
            $('frete-' + c).addEventListener('input', function () {
                document.querySelectorAll('[data-frete-pacote]').forEach(function (b) { b.classList.remove('ativo'); });
                calcularDepois();
            });
        });
        $('frete-calcular').addEventListener('click', calcular);
        document.querySelectorAll('input[name="entrega_tipo"]').forEach(function (r) { r.addEventListener('change', alternarEndereco); });
        $('entrega-cep').addEventListener('input', buscarCep);
        $('entrega-cep').addEventListener('blur', buscarCep);
        $('outro-endereco').hidden = !outroEndereco();

        // Ao finalizar com outro endereço sem responder se atualiza o cadastro: pergunta
        var form = document.getElementById('form-venda');
        if (form) {
            form.addEventListener('submit', function () {
                if (!caixa.checked || !outroEndereco()) { return; }
                if (document.querySelector('input[name="entrega_atualizar"]:checked')) { return; }
                var sim = window.confirm('Atualizar o cadastro da cliente com este novo endereço?\n\nOK = sim, passa a ser o endereço dela\nCancelar = não, só para esta entrega');
                var r = document.querySelector('input[name="entrega_atualizar"][value="' + (sim ? 'sim' : 'nao') + '"]');
                if (r) { r.checked = true; }
            }, true);
        }
    }
    var estavaLigado = caixa.checked;
    modos.forEach(function (r) {
        r.addEventListener('change', function () {
            // Trocar entre "só calcular" e "gerar etiqueta" não precisa recalcular
            if (caixa.checked === estavaLigado) { return; }
            estavaLigado = caixa.checked;
            alternar();
        });
    });

    // Condição nunca gera etiqueta: ao clicar em "Condição", o modo vira "só calcular"
    var formVenda = document.getElementById('form-venda');
    if (formVenda) {
        formVenda.addEventListener('submit', function (ev) {
            if (!ev.submitter || ev.submitter.value !== 'condicao' || modo() !== 'etiqueta') { return; }
            var calc = document.querySelector('input[name="frete_modo"][value="calcular"]');
            if (calc) { calc.checked = true; }
        }, true);
    }
    document.addEventListener('cliente-escolhida', function (ev) {
        var novo = ev.detail ? String(ev.detail.id) : '';
        if (novo === clienteId) { return; }
        clienteId = novo;
        if (caixa.checked) { carregarEnderecoCadastro(); calcular(); }
    });
    painel.hidden = !caixa.checked;
    if ($('frete-modo-aviso')) { $('frete-modo-aviso').hidden = !caixa.checked; }
})();

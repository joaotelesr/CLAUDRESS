/* etiquetas.js - Tela de etiquetas (admin/etiquetas.php).
 * Medidas, colunas e campos ficam salvos no navegador. Cada linha de etiquetas vira uma "página" da impressão,
 * do tamanho exato da linha do rolo (largura total x altura da etiqueta).
 */
(function () {
    'use strict';

    var CHAVE = 'claudress-etiqueta-v2';
    // Etiqueta da loja na ELGIN L42Pro: 5 x 7 cm, 2 lado a lado, com picote separando a parte de baixo
    var PADRAO = {
        largura: 50, altura: 70, colunas: 2, espaco: 3, margem: 0, fonte: 100, picote: 44,
        campos: { loja: true, barras: true, desc: true, preco: true, tam: true, ref: true, marca: false, troca: true }
    };

    var folha = document.getElementById('et-folha');
    var estiloPagina = document.getElementById('etiqueta-pagina');
    var etiquetas = Array.prototype.slice.call(folha.querySelectorAll('.etiqueta'));

    function copiar(o) { return JSON.parse(JSON.stringify(o)); }

    function carregar() {
        var cfg = copiar(PADRAO);
        try {
            var salvo = JSON.parse(localStorage.getItem(CHAVE) || 'null');
            if (salvo && typeof salvo === 'object') {
                Object.keys(PADRAO).forEach(function (k) {
                    if (k === 'campos') {
                        Object.keys(PADRAO.campos).forEach(function (c) {
                            if (salvo.campos && typeof salvo.campos[c] === 'boolean') { cfg.campos[c] = salvo.campos[c]; }
                        });
                    } else if (typeof salvo[k] === 'number' && isFinite(salvo[k])) {
                        cfg[k] = salvo[k];
                    }
                });
            }
        } catch (e) { /* sem localStorage: usa o padrão */ }
        return cfg;
    }

    function salvar(cfg) {
        try { localStorage.setItem(CHAVE, JSON.stringify(cfg)); } catch (e) { /* ignora */ }
    }

    var cfg = carregar();

    /* Desenha: medidas nas variáveis do CSS, etiquetas agrupadas em linhas e tamanho da página de impressão. */
    function aplicar() {
        var colunas = Math.max(1, Math.min(4, Math.round(cfg.colunas)));
        var larguraTotal = cfg.margem + colunas * cfg.largura + (colunas - 1) * cfg.espaco;

        folha.style.setProperty('--et-largura', cfg.largura + 'mm');
        folha.style.setProperty('--et-altura', cfg.altura + 'mm');
        folha.style.setProperty('--et-espaco', cfg.espaco + 'mm');
        folha.style.setProperty('--et-margem', cfg.margem + 'mm');
        folha.style.setProperty('--et-linha', larguraTotal + 'mm');
        folha.style.setProperty('--et-fonte', (cfg.fonte / 100).toString());
        folha.style.setProperty('--et-picote', Math.min(cfg.picote, cfg.altura) + 'mm');

        Object.keys(cfg.campos).forEach(function (c) {
            folha.classList.toggle('sem-' + c, !cfg.campos[c]);
        });

        // Reagrupa as etiquetas em linhas de N colunas
        folha.textContent = '';
        for (var i = 0; i < etiquetas.length; i += colunas) {
            var linha = document.createElement('div');
            linha.className = 'et-linha';
            etiquetas.slice(i, i + colunas).forEach(function (el) { linha.appendChild(el); });
            folha.appendChild(linha);
        }

        estiloPagina.textContent = '@page { size: ' + larguraTotal + 'mm ' + cfg.altura + 'mm; margin: 0; }';
    }

    /* ---------- Painel "Medidas e campos" ---------- */
    var painel = document.getElementById('et-config');
    var abrir = document.getElementById('et-abrir-config');
    abrir.addEventListener('click', function () {
        painel.hidden = !painel.hidden;
        abrir.setAttribute('aria-expanded', painel.hidden ? 'false' : 'true');
    });

    function preencherPainel() {
        painel.querySelectorAll('[data-config]').forEach(function (inp) { inp.value = cfg[inp.getAttribute('data-config')]; });
        painel.querySelectorAll('[data-campo]').forEach(function (inp) { inp.checked = !!cfg.campos[inp.getAttribute('data-campo')]; });
    }

    painel.querySelectorAll('[data-config]').forEach(function (inp) {
        inp.addEventListener('input', function () {
            var v = parseFloat(String(inp.value).replace(',', '.'));
            var min = parseFloat(inp.min), max = parseFloat(inp.max);
            if (!isFinite(v) || v < min || v > max) { return; }
            cfg[inp.getAttribute('data-config')] = v;
            salvar(cfg);
            aplicar();
        });
    });
    painel.querySelectorAll('[data-campo]').forEach(function (inp) {
        inp.addEventListener('change', function () {
            cfg.campos[inp.getAttribute('data-campo')] = inp.checked;
            salvar(cfg);
            aplicar();
        });
    });
    document.getElementById('et-padrao').addEventListener('click', function () {
        cfg = copiar(PADRAO);
        salvar(cfg);
        preencherPainel();
        aplicar();
    });

    /* ---------- Lista de produtos ---------- */
    var form = document.getElementById('et-form');
    form.querySelectorAll('.et-remover').forEach(function (b) {
        b.addEventListener('click', function () {
            var qtd = b.closest('tr').querySelector('.et-qtd');
            qtd.value = 0;
            form.submit();
        });
    });
    var botaoEstoque = document.getElementById('et-estoque');
    if (botaoEstoque) {
        botaoEstoque.addEventListener('click', function () {
            form.querySelectorAll('.et-qtd').forEach(function (q) {
                var est = parseInt(q.getAttribute('data-estoque'), 10) || 0;
                q.value = Math.max(1, Math.min(est, parseInt(q.max, 10) || 500));
            });
            form.submit();
        });
    }

    /* ---------- Imprimir ---------- */
    document.getElementById('et-imprimir').addEventListener('click', function () { window.print(); });

    preencherPainel();
    aplicar();
})();

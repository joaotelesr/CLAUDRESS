/**
 * mensagem.js - Janela "Mensagem no WhatsApp".
 * Qualquer botão com data-mensagem='{"nome","numero","telefone","modelos":[{"titulo","texto"}]}'
 * (gerado por botaoMensagem() em funcoes/mensagens_funcoes.php) abre a janela com o texto pronto.
 * A pessoa escolhe a mensagem, pode mexer no texto e clica em "Abrir no WhatsApp".
 */
(function () {
    'use strict';

    var janela = null, dados = null;

    function el(id) { return document.getElementById(id); }

    function criarJanela() {
        janela = document.createElement('dialog');
        janela.className = 'janela-mensagem';
        janela.innerHTML =
            '<form method="dialog" class="janela-mensagem-corpo">' +
            '  <div class="janela-mensagem-topo">' +
            '    <div><strong>Mensagem no WhatsApp</strong><small id="msg-para" class="texto-suave"></small></div>' +
            '    <button type="submit" class="janela-mensagem-fechar" aria-label="Fechar">×</button>' +
            '  </div>' +
            '  <div class="campo"><label for="msg-modelo">Mensagem pronta</label><select id="msg-modelo"></select></div>' +
            '  <div class="campo"><label for="msg-texto">Texto (pode mudar antes de mandar)</label>' +
            '    <textarea id="msg-texto" rows="11"></textarea></div>' +
            '  <p id="msg-aviso" class="janela-mensagem-aviso" hidden>Esta cliente não tem celular no cadastro. ' +
            '    O WhatsApp vai abrir para você escolher o contato.</p>' +
            '  <div class="janela-mensagem-acoes">' +
            '    <button type="button" id="msg-copiar" class="botao botao-secundario">Copiar texto</button>' +
            '    <a id="msg-abrir" href="#" target="_blank" rel="noopener" class="botao botao-whatsapp">Abrir no WhatsApp</a>' +
            '  </div>' +
            '</form>';
        document.body.appendChild(janela);

        el('msg-modelo').addEventListener('change', function () {
            var m = dados.modelos[this.value];
            el('msg-texto').value = m ? m.texto : '';
            atualizarLink();
        });
        el('msg-texto').addEventListener('input', atualizarLink);
        el('msg-abrir').addEventListener('click', function () {
            setTimeout(function () { janela.close(); }, 100);
        });
        el('msg-copiar').addEventListener('click', function () {
            var botao = this, texto = el('msg-texto').value;
            var feito = function () { botao.textContent = 'Copiado!'; setTimeout(function () { botao.textContent = 'Copiar texto'; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(texto).then(feito, function () { copiarAntigo(); feito(); });
            } else { copiarAntigo(); feito(); }
        });
        // Clicar fora da janela fecha
        janela.addEventListener('click', function (ev) { if (ev.target === janela) { janela.close(); } });
    }

    function copiarAntigo() {
        var t = el('msg-texto');
        t.select();
        try { document.execCommand('copy'); } catch (e) { /* sem suporte: a pessoa copia na mão */ }
    }

    function atualizarLink() {
        var texto = encodeURIComponent(el('msg-texto').value);
        el('msg-abrir').href = 'https://api.whatsapp.com/send?' + (dados.numero ? 'phone=' + dados.numero + '&' : '') + 'text=' + texto;
    }

    function abrir(botao) {
        try { dados = JSON.parse(botao.getAttribute('data-mensagem')); } catch (e) { return; }
        if (!janela) { criarJanela(); }

        el('msg-para').textContent = 'Para: ' + (dados.nome || 'cliente') + (dados.telefone ? ' · ' + dados.telefone : '');
        el('msg-aviso').hidden = !!dados.numero;

        var select = el('msg-modelo');
        select.innerHTML = '';
        (dados.modelos || []).forEach(function (m, i) {
            var op = document.createElement('option');
            op.value = i;
            op.textContent = m.titulo;
            select.appendChild(op);
        });
        el('msg-texto').value = dados.modelos && dados.modelos[0] ? dados.modelos[0].texto : '';
        atualizarLink();

        if (typeof janela.showModal === 'function') { janela.showModal(); } else { janela.setAttribute('open', ''); }
        el('msg-texto').focus();
    }

    document.addEventListener('click', function (ev) {
        var botao = ev.target.closest ? ev.target.closest('[data-mensagem]') : null;
        if (botao) { ev.preventDefault(); abrir(botao); }
    });
})();

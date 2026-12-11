/**
 * cliente_janela.js - Nova venda: botão "Editar dados da cliente" abre o cadastro da cliente escolhida
 * (cliente_form.php?janela=1) numa janela por cima da venda, sem sair da tela.
 * Ao salvar, o nome na venda é atualizado e o endereço é recarregado no quadro Entrega (evento "cliente-escolhida").
 * Carregado ANTES do venda.js, para já ouvir a cliente que a tela abre escolhida (condição, troca, ?cliente=).
 */
(function () {
    'use strict';

    function $(id) { return document.getElementById(id); }
    var botao = $('editar-cliente'), janela = $('janela-cliente'), quadro = $('janela-cliente-quadro');
    if (!botao || !janela || !quadro) { return; }

    var cliente = null;   // {id, nome} da cliente escolhida na venda
    var reenviando = false;   // true enquanto este arquivo manda o aviso para recarregar o endereço

    document.addEventListener('cliente-escolhida', function (ev) {
        if (reenviando) { return; }   // aviso que este próprio arquivo mandou
        cliente = ev.detail && ev.detail.id ? { id: String(ev.detail.id), nome: String(ev.detail.nome || '') } : null;
        botao.hidden = !cliente;
    });

    function abrir() {
        if (!cliente) { return; }
        $('janela-cliente-titulo').textContent = 'Editar cliente: ' + cliente.nome;
        quadro.src = 'cliente_form.php?janela=1&id=' + encodeURIComponent(cliente.id);
        janela.hidden = false;
        document.body.classList.add('com-janela');
    }
    function fechar() {
        if (janela.hidden) { return; }
        janela.hidden = true;
        quadro.src = 'about:blank';
        document.body.classList.remove('com-janela');
    }

    botao.addEventListener('click', abrir);
    $('janela-cliente-fechar').addEventListener('click', fechar);
    janela.addEventListener('mousedown', function (ev) { if (ev.target === janela) { fechar(); } });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { fechar(); } });

    window.addEventListener('message', function (ev) {
        if (ev.origin !== window.location.origin || !ev.data || ev.data.tipo !== 'cliente-janela') { return; }
        fechar();
        if (ev.data.acao !== 'salvo' || !cliente || String(ev.data.id) !== cliente.id) { return; }
        if (ev.data.nome) {
            cliente.nome = String(ev.data.nome);
            if (typeof window.atualizarNomeClienteVenda === 'function') { window.atualizarNomeClienteVenda(cliente.nome); }
        }
        // O quadro Entrega (frete_venda.js) só recarrega o endereço quando a cliente muda:
        // avisa "sem cliente" e logo depois a mesma cliente, para ele buscar o endereço novo do cadastro.
        reenviando = true;
        try {
            document.dispatchEvent(new CustomEvent('cliente-escolhida', { detail: null }));
            document.dispatchEvent(new CustomEvent('cliente-escolhida', { detail: { id: Number(cliente.id), nome: cliente.nome } }));
        } finally {
            reenviando = false;
        }
    });
})();

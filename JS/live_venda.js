/**
 * live_venda.js - Quadro "Venda da live" da Nova venda.
 * Marcando a caixa aparece a data da live (começa em ontem, o mais comum) com atalhos Hoje / Ontem / Anteontem.
 * A data passa a ser obrigatória só quando a caixa está marcada. O servidor confere de novo (live_funcoes.php).
 */
(function () {
    var caixa = document.getElementById('live');
    var painel = document.getElementById('live-painel');
    var campo = document.getElementById('live_data');
    var bloco = document.getElementById('bloco-live');
    if (!caixa || !painel || !campo) { return; }

    function iso(d) {
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var dia = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + dia;
    }
    function diasAtras(n) { var d = new Date(); d.setDate(d.getDate() - n); return iso(d); }

    campo.max = iso(new Date());

    function atualizar() {
        var marcado = caixa.checked;
        painel.hidden = !marcado;
        campo.required = marcado;
        if (bloco) { bloco.classList.toggle('ativo', marcado); }
        if (marcado && !campo.value) { campo.value = diasAtras(1); }   // a live costuma ser no dia anterior
        marcarAtalho();
    }

    function marcarAtalho() {
        document.querySelectorAll('[data-live-dias]').forEach(function (b) {
            var igual = campo.value === diasAtras(Number(b.getAttribute('data-live-dias')));
            b.classList.toggle('botao-primario', igual);
            b.classList.toggle('botao-secundario', !igual);
        });
    }

    document.querySelectorAll('[data-live-dias]').forEach(function (b) {
        b.addEventListener('click', function () {
            campo.value = diasAtras(Number(b.getAttribute('data-live-dias')));
            marcarAtalho();
        });
    });
    caixa.addEventListener('change', atualizar);
    campo.addEventListener('input', marcarAtalho);
    campo.addEventListener('change', marcarAtalho);
    atualizar();
})();

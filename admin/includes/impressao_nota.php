<?php
/**
 * impressao_nota.php - Impressão do cupom (nota.php) a partir de uma página do sistema.
 * Variáveis definidas pela página antes do require:
 *   $urlNota (string)            endereço do cupom, ex.: urlNota('venda', 12)
 *   $perguntarImpressao (bool)   true = abre a janela "Deseja imprimir a nota?" assim que a página carrega
 *   $textoPergunta (string)      texto da janela (opcional)
 *   $botaoMsgJanela (string)     botão "Mandar mensagem" (botaoMensagem()) mostrado na janela (opcional, usado na condição)
 * Qualquer link com o atributo data-nota abre o cupom numa janela pequena, já com a impressão.
 * O script fica aqui mesmo (inline), como o do botão de tema, para não depender de um .js separado.
 */
$perguntarImpressao = $perguntarImpressao ?? false;
$textoPergunta      = $textoPergunta ?? 'Deseja imprimir a nota?';
$botaoMsgJanela     = $botaoMsgJanela ?? '';
?>
<?php if ($perguntarImpressao): ?>
    <dialog class="modal" id="modal-imprimir" aria-labelledby="modal-imprimir-titulo">
        <div class="modal-icone"><?= icone('imprimir', 28) ?></div>
        <h2 id="modal-imprimir-titulo"><?= e($textoPergunta) ?></h2>
        <?php if ($botaoMsgJanela !== ''): ?>
            <p class="texto-suave">Dá para fazer as duas coisas: imprimir a nota e mandar a mensagem com o valor para a cliente.</p>
        <?php else: ?>
            <p class="texto-suave">A nota não tem valor fiscal. Ela abre numa janela pronta para a impressora de cupom.</p>
        <?php endif; ?>
        <div class="modal-botoes">
            <button type="button" class="botao botao-secundario" id="modal-imprimir-nao"><?= $botaoMsgJanela !== '' ? 'Fechar' : 'Agora não' ?></button>
            <?= $botaoMsgJanela ?>
            <a href="<?= e($urlNota . '&auto=1') ?>" class="botao botao-primario" data-nota id="modal-imprimir-sim">Imprimir nota</a>
        </div>
        <?php if ($botaoMsgJanela !== ''): ?>
            <p class="modal-rodape"><a href="nova_venda.php">Fazer outra venda</a> · <a href="condicoes.php">Ver condições</a></p>
        <?php endif; ?>
    </dialog>
<?php endif; ?>
<script>
    (function () {
        /* Abre o cupom numa janela pequena; se o navegador bloquear, abre na mesma aba. */
        function abrirNota(url) {
            var janela = window.open(url, 'nota-claudress', 'width=420,height=760,scrollbars=yes');
            if (!janela) { window.location.href = url; return; }
            janela.focus();
        }

        document.querySelectorAll('a[data-nota]').forEach(function (link) {
            link.addEventListener('click', function (ev) {
                ev.preventDefault();
                var modal = document.getElementById('modal-imprimir');
                // Com o botão de mensagem na janela, ela continua aberta para dar para mandar a mensagem depois
                if (modal && modal.open && !modal.querySelector('[data-mensagem]')) { modal.close(); }
                abrirNota(link.getAttribute('href'));
            });
        });

        var modal = document.getElementById('modal-imprimir');
        if (!modal) { return; }

        // Tira o "imprimir=1" do endereço: ao atualizar a página a pergunta não aparece de novo
        try {
            var url = new URL(window.location.href);
            url.searchParams.delete('imprimir');
            window.history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) { }

        document.getElementById('modal-imprimir-nao').addEventListener('click', function () { modal.close(); });
        if (typeof modal.showModal === 'function') {
            modal.showModal();
            document.getElementById('modal-imprimir-sim').focus();
        } else {
            modal.setAttribute('open', '');   // navegador antigo sem <dialog>: aparece como caixa na página
        }
    })();
</script>

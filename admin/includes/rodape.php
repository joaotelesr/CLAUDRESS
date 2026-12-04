<?php
/** rodape.php - Fecha a página e carrega o JavaScript comum. */
?>
        </main>
    </div>
</div>
<script src="../JS/app.js"></script>
<script src="../JS/mensagem.js?v=<?= (int) @filemtime(RAIZ_PROJETO . '/JS/mensagem.js') ?>"></script>
</body>
</html>

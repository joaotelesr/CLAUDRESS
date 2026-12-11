<?php
/**
 * venda_vendedor.php - Recebe o formulário "Trocar vendedor" do detalhe da venda (venda_detalhe.php)
 * e volta para o detalhe. Vale para venda finalizada e para condição em aberto.
 * Regras em funcoes/venda_vendedor_funcoes.php.
 */
require_once __DIR__ . '/../config/config.php';
require_once RAIZ_PROJETO . '/funcoes/venda_vendedor_funcoes.php';

$id = (int) ($_POST['id'] ?? 0);
if (!ehPost() || $id <= 0) {
    redirecionar('vendas.php');
}

if (!hash_equals(tokenLogin(), (string) ($_POST['token'] ?? ''))) {
    definirMensagem('erro', 'A página ficou aberta muito tempo. Tente de novo.');
} else {
    try {
        $nome = trocarVendedorVenda($id, (int) ($_POST['vendedor_id'] ?? 0));
        definirMensagem('sucesso', 'Vendedor da venda #' . $id . ' alterado para ' . $nome . '.');
    } catch (RuntimeException $ex) {
        definirMensagem('erro', $ex->getMessage());
    } catch (PDOException $ex) {
        definirMensagem('erro', 'Não foi possível trocar o vendedor. Nada foi alterado.' . (DB_MOSTRAR_ERROS ? ' ' . $ex->getMessage() : ''));
    }
}
redirecionar('venda_detalhe.php?id=' . $id);

<?php
declare(strict_types=1);
?>
<div class="record-action-source" hidden>
    <?php if ($displayMovementInvoiceId > 0): ?>
        <a data-record-action data-action-icon="document" href="?document=invoice_pdf&amp;id=<?= e($displayMovementInvoiceId) ?>" target="_blank" rel="noopener">Mostrar factura</a>
    <?php endif; ?>
    <?php if ($movementComplementId > 0): ?>
        <a data-record-action data-action-icon="receipt" href="?complement=detail&amp;id=<?= e($movementComplementId) ?>">Mostrar complemento</a>
    <?php endif; ?>
    <?php if ($canAssignMovementDocument): ?>
        <a data-record-action data-action-icon="receipt" href="?<?= e(http_build_query($movementPaginationQuery + ['action' => 'assign-document', 'payment_id' => $row['id'], 'page' => $movementResult['page']])) ?>" target="_blank" rel="noopener" title="Abre en una pestaña nueva">Asignar documento</a>
    <?php endif; ?>
    <?php if ($canCreateMovementInvoice): ?>
        <a data-record-action data-action-icon="document" href="?invoice=create&amp;payment_id=<?= e($row['id']) ?>">Hacer factura</a>
    <?php endif; ?>
    <?php if ($canCreateMovementComplement): ?>
        <a data-record-action data-action-icon="receipt" href="?complement=create&amp;payment_id=<?= e($row['id']) ?>">Hacer complemento</a>
    <?php elseif ($movementComplementUnavailableWithoutDocuments && $displayMovementInvoiceId <= 0 && $movementComplementId <= 0): ?>
        <button type="button" disabled data-record-action data-action-disabled data-action-icon="receipt">Hacer complemento (Sin documentos)</button>
    <?php endif; ?>
</div>

<?php $preview = $xmlInvoicePreview; ?>
<section class="xml-import-layout">
    <section class="panel xml-import-upload">
        <div class="panel-heading">
            <div>
                <h2>Cargar complemento desde XML</h2>
                <p class="panel-copy">Las facturas se identifican por su UUID. La empresa y la cartera se toman de las facturas encontradas.</p>
            </div>
        </div>
        <form method="post" enctype="multipart/form-data" class="xml-import-dropzone">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="xml_complement_preview">
            <label class="field">
                <span>XML del complemento timbrado</span>
                <input type="file" name="complement_xml" accept=".xml,text/xml,application/xml" required>
                <small>Máximo 5 MB.</small>
            </label>
            <button type="submit" class="button primary">Analizar XML</button>
        </form>
    </section>

    <?php if ($preview !== null): ?>
        <section class="xml-import-preview" aria-labelledby="xml-complement-summary">
            <header class="xml-import-hero">
                <div>
                    <h2 id="xml-complement-summary">Complemento <?= e(trim($preview['series'] . $preview['folio'])) ?></h2>
                    <p><?= e($preview['stamp']['uuid']) ?></p>
                </div>
                <div class="xml-import-total"><span>Monto total de pagos</span><strong><?= e(report_value($preview['total_mxn'], 'money')) ?></strong><small>MXN</small></div>
            </header>

            <?php if ($preview['issues'] !== []): ?>
                <div class="xml-import-alert error" role="alert">
                    <strong>El complemento todavía no se puede guardar.</strong>
                    <?php foreach ($preview['issues'] as $issue): ?><span><?= e($issue) ?></span><?php endforeach; ?>
                </div>
            <?php endif; ?>

            <section class="panel xml-import-data">
                <div class="panel-heading"><h2>Datos del comprobante</h2></div>
                <div class="xml-import-parties">
                    <article><span>Emisor</span><strong><?= e($preview['issuer']['name']) ?></strong><small><?= e($preview['issuer']['rfc']) ?></small></article>
                    <article><span>Receptor</span><strong><?= e($preview['receiver']['name']) ?></strong><small><?= e($preview['receiver']['rfc']) ?></small></article>
                </div>
                <dl class="xml-import-facts">
                    <div><dt>Fecha de emisión</dt><dd><?= e(display_date($preview['issued_at'], true)) ?></dd></div>
                    <div><dt>Fecha de timbrado</dt><dd><?= e(display_date($preview['stamp']['stamped_at'], true)) ?></dd></div>
                    <div><dt>Uso CFDI</dt><dd><?= e($preview['receiver']['cfdi_use']) ?></dd></div>
                </dl>
            </section>

            <section class="panel xml-import-concepts">
                <div class="panel-heading"><h2>Pagos del XML</h2></div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Pagos del XML">
                    <table>
                        <thead><tr><th>Fecha del pago</th><th>Forma de pago SAT</th><th>Monto</th><th>Moneda</th></tr></thead>
                        <tbody>
                        <?php foreach ($preview['payments'] as $payment): ?>
                            <tr><td><?= e(display_date($payment['date'], true)) ?></td><td><?= e($payment['form']) ?></td>
                                <td><?= e(report_value($payment['amount'], 'money')) ?></td><td><?= e($payment['currency']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel xml-import-concepts">
                <div class="panel-heading"><h2>Facturas relacionadas</h2></div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Facturas relacionadas">
                    <table>
                        <thead><tr><th>Factura y UUID</th><th>Empresa / cartera</th><th>Parcialidad</th><th>Saldo anterior</th><th>Pagado</th><th>Saldo insoluto</th><th>Moneda</th></tr></thead>
                        <tbody>
                        <?php foreach ($preview['relations'] as $relation): ?>
                            <?php $invoice = $relation['invoice']; ?>
                            <tr>
                                <td>
                                    <?php if ($invoice !== null): ?><strong>#<?= e($invoice['id']) ?> · <?= e($invoice['serie'] . $invoice['folio']) ?></strong><br><?php endif; ?>
                                    <?= e($relation['uuid']) ?>
                                </td>
                                <td><?= e($relation['issue'] ?? ($invoice['company'] . ' · ' . $invoice['client'])) ?></td>
                                <td><?= e($relation['installment']) ?></td>
                                <td><?= e(report_value($relation['previous'], 'money')) ?></td>
                                <td><?= e(report_value($relation['paid'], 'money')) ?></td>
                                <td><?= e(report_value($relation['remaining'], 'money')) ?></td>
                                <td><?= e($relation['currency']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <form method="post" class="xml-import-actions" data-confirm="¿Guardar el complemento timbrado y vincularlo con estas facturas?" data-confirm-title="Confirmar carga de XML">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="xml_complement_save">
                <input type="hidden" name="import_token" value="<?= e($xmlInvoiceToken) ?>">
                <a class="button" href="?dev=xml-complements">Cancelar</a>
                <button type="submit" class="button primary" <?= $preview['issues'] === [] ? '' : 'disabled' ?>>Guardar complemento</button>
            </form>
        </section>
    <?php endif; ?>
</section>

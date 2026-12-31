<?php
declare(strict_types=1);

use App\InvoiceDistributionService;

$distribution = new InvoiceDistributionService(db(), current_operator_id());
$issuers = $distribution->companies();
$recipients = invoice_repository()->receivers(InvoiceDistributionService::CLIENT);
?>
<div class="distribution" data-distribution>
    <section class="panel distribution-settings" aria-labelledby="distributionSettings">
        <div class="panel-heading">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h4m4 0h10M3 17h10m4 0h4"/><circle cx="9" cy="7" r="2.5"/><circle cx="15" cy="17" r="2.5"/></svg>
            <h2 id="distributionSettings">Configuración</h2>
        </div>
        <form id="distributionForm" method="post" action="?invoice=desahogo" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="distribution_preview">
            <label class="field">
                <span>Empresa emisora</span>
                <select name="issuer" required>
                    <option value="">Seleccionar emisora…</option>
                    <?php foreach ($issuers as $company): ?>
                        <option value="<?= e($company['id']) ?>" data-rfc="<?= e($company['rfc']) ?>"><?= e($company['razon']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>Empresa receptora</span>
                <select name="receiver" required>
                    <option value="">Seleccionar receptora…</option>
                    <?php foreach ($recipients as $recipient): ?>
                        <option value="<?= e($recipient['id']) ?>" data-rfc="<?= e($recipient['rfc']) ?>"><?= e($recipient['razon_social']) ?> · <?= e($recipient['clave_corta']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span>Monto a desahogar</span>
                <span class="distribution-money">
                    <span aria-hidden="true">$</span>
                    <input type="text" name="amount" inputmode="decimal" placeholder="0.00" autocomplete="off" aria-describedby="distributionHint" required data-money>
                    <span aria-hidden="true">MXN</span>
                </span>
                <small id="distributionHint">Mínimo de $40,000.00 con IVA incluido.</small>
            </label>
            <p class="distribution-error" role="alert" hidden></p>
            <button class="button primary" type="submit" <?= !$issuers || !$recipients ? 'disabled' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h3c5 0 7 12 12 12h3m-3-3 3 3-3 3M3 18h3c2 0 3-1 4-3m4-6c1-2 2-3 4-3h3m-3-3 3 3-3 3"/></svg>
                <span>Calcular distribución</span>
            </button>
            <?php if (!$issuers || !$recipients): ?><p role="alert">Se necesitan emisoras y receptoras internas disponibles para calcular.</p><?php endif; ?>
        </form>
    </section>
    <section class="panel distribution-results" aria-labelledby="distributionTitle">
        <header class="panel-heading">
            <h2 id="distributionTitle">Distribución <span class="distribution-count" hidden></span></h2>
            <strong class="distribution-total" hidden></strong>
        </header>
        <div class="distribution-empty">
            <svg viewBox="0 0 120 100" aria-hidden="true">
                <g class="distribution-paper"><rect x="22" y="20" width="54" height="66" rx="6" transform="rotate(-15 49 53)"/><rect x="39" y="10" width="57" height="74" rx="6"/></g>
                <path d="M51 42h32M51 51h32M51 60h19M51 70h10"/>
                <path class="distribution-accent" d="M51 25h16m-16 7h9"/>
                <circle class="distribution-accent" cx="91" cy="75" r="15"/>
                <path class="distribution-accent" d="M95 69h-6a3 3 0 0 0 0 6h4a3 3 0 0 1 0 6h-6m4-15v3m0 12v3"/>
            </svg>
            <h3>Vista previa de facturas</h3>
            <p>Selecciona las empresas y calcula la distribución para revisar los importes antes de guardar.</p>
        </div>
        <div class="distribution-preview" hidden>
            <div class="table-wrap" tabindex="0" role="region" aria-label="Importes por factura">
                <table aria-label="Facturas propuestas">
                    <thead><tr><th scope="col">#</th><th scope="col">Emisora</th><th scope="col">Receptora</th><th scope="col">Monto</th></tr></thead>
                    <tbody></tbody>
                    <tfoot><tr><th scope="row" colspan="3">Total</th><td></td></tr></tfoot>
                </table>
            </div>
            <p class="distribution-note">Se guardarán sin timbrar, con el concepto provisional 3752. El proceso posterior asignará los conceptos reales.</p>
            <form class="distribution-actions" method="post" action="?invoice=desahogo" data-confirm="" data-confirm-title="Guardar facturas" data-confirm-accept="Confirmar guardado">
                <a href="?invoice=area-desahogo" class="button">Ver facturas</a>
                <button type="submit" class="button primary">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h12l4 4v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2ZM7 3v6h9V3M7 21v-8h10v8"/></svg>
                    <span>Guardar facturas</span>
                </button>
            </form>
        </div>
        <p class="distribution-status" role="status" aria-live="polite"></p>
    </section>
</div>

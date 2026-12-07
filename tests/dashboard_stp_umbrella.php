<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$expected = db()->query('SELECT saldo FROM stp_saldos_umbrella ORDER BY id DESC LIMIT 1')->fetchColumn();
$overview = dashboard_repository()->overview(1);

if (!array_key_exists('stpUmbrellaBalance', $overview)
    || abs((float) $overview['stpUmbrellaBalance'] - (float) $expected) > 0.001) {
    throw new RuntimeException('El inicio no está tomando el último saldo de stp_saldos_umbrella.');
}
if (!array_key_exists('stpUmbrellaUpdatedAt', $overview)) {
    throw new RuntimeException('El inicio no expone la fecha de actualización del saldo STP Umbrella.');
}

$expectedBank = db()->query('SELECT SUM(COALESCE(deposito, 0) - COALESCE(retiro, 0))
    FROM captura_edo_cta WHERE cuenta = 166')->fetchColumn();
$expectedBank = $expectedBank === null ? null : (float) $expectedBank;
$expectedDifference = $expected === false || $expected === null || $expectedBank === null
    ? null : round((float) $expected - $expectedBank, 2);
if (!array_key_exists('stpUmbrellaBankBalance', $overview)
    || ($expectedBank === null ? $overview['stpUmbrellaBankBalance'] !== null
        : abs($overview['stpUmbrellaBankBalance'] - $expectedBank) > 0.001)
    || !array_key_exists('stpUmbrellaBalanceDifference', $overview)
    || $overview['stpUmbrellaBalanceDifference'] !== $expectedDifference) {
    throw new RuntimeException('El inicio debe comparar el saldo del API con depósitos menos retiros del banco 166.');
}

$expectedCodigo = db()->query('SELECT saldo, fecha FROM stp_saldos_codigo ORDER BY id DESC LIMIT 1')->fetch();
if (!array_key_exists('stpCodigoBalance', $overview) || !array_key_exists('stpCodigoUpdatedAt', $overview)
    || abs($overview['stpCodigoBalance'] - (float) ($expectedCodigo['saldo'] ?? 0)) > 0.001
    || $overview['stpCodigoUpdatedAt'] !== ($expectedCodigo['fecha'] ?? null)) {
    throw new RuntimeException('El inicio no toma el saldo y la fecha del último registro de stp_saldos_codigo.');
}

echo "dashboard_stp_umbrella: ok\n";

<?php

declare(strict_types=1);

namespace App;

final class BillingEmailSender
{
    private const FALLBACK = 'no-reply@sistema14.org';

    public static function address(?string $accountingEmail): string
    {
        $email = trim((string) $accountingEmail);
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : self::FALLBACK;
    }

    public static function name(?string $company): string
    {
        $name = trim((string) preg_replace('/[[:cntrl:]]+/', ' ', (string) $company));
        return $name !== '' ? $name : 'Facturación';
    }

    public static function label(array $document): string
    {
        return self::name($document['empresa']) . ' <' . self::address($document['correo_conta']) . '>';
    }

    public static function resendMessage(array $result): string
    {
        if (!in_array($result['status'] ?? '', ['sent', 'queued', 'scheduled'], true)) {
            throw new \RuntimeException($result['message'] ?? 'No se pudo confirmar el reenvío.');
        }
        return $result['message'] . ' Remitente: ' . $result['fromName'] . ' <' . $result['from'] . '>';
    }
}

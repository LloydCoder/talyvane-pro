<?php

declare(strict_types=1);

namespace Talyvane\\Jurisdiction;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;

final class CurrencyMetadataService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{currency_code:string,minor_unit:int,display_name:?string,currency_symbol:?string,cash_rounding_increment_minor:int,cash_rounding_mode:string}|null */
    public function activeCurrency(string $currencyCode, ?DateTimeImmutable $at = null): ?array
    {
        if (preg_match('/\\A[A-Z]{3}\\z/D', $currencyCode) !== 1) {
            throw new DomainException('Currency code must be a canonical ISO 4217 alphabetic identifier.');
        }
        $at ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $query = $this->pdo->prepare(
            "SELECT currency_code,minor_unit,display_name,currency_symbol,
                    cash_rounding_increment_minor,cash_rounding_mode
             FROM reference_currencies
             WHERE currency_code=:code AND active_reference=1 AND currency_status='CURRENT'
               AND (valid_from IS NULL OR valid_from <= :valid_from)
               AND (valid_until IS NULL OR valid_until > :valid_until)
               AND withdrawn_at IS NULL
             LIMIT 1"
        );
        $date = $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $query->execute(['code' => $currencyCode, 'valid_from' => $date, 'valid_until' => $date]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $minorUnit = (int) $row['minor_unit'];
        $increment = (int) $row['cash_rounding_increment_minor'];
        $mode = (string) $row['cash_rounding_mode'];
        if ($minorUnit < 0 || $minorUnit > 4 || $increment < 1
            || !in_array($mode, ['HALF_UP', 'HALF_EVEN', 'DOWN', 'UP'], true)) {
            throw new DomainException('Active currency metadata is incomplete or invalid.');
        }
        return [
            'currency_code' => (string) $row['currency_code'],
            'minor_unit' => $minorUnit,
            'display_name' => is_string($row['display_name']) ? $row['display_name'] : null,
            'currency_symbol' => is_string($row['currency_symbol']) ? $row['currency_symbol'] : null,
            'cash_rounding_increment_minor' => $increment,
            'cash_rounding_mode' => $mode,
        ];
    }

    public function roundCash(string $currencyCode, int $amountMinor, ?DateTimeImmutable $at = null): int
    {
        $currency = $this->activeCurrency($currencyCode, $at);
        if ($currency === null) {
            throw new DomainException('Currency is not active for the requested effective date.');
        }
        return PrivateMoney::roundCashMinor(
            $amountMinor,
            $currency['cash_rounding_increment_minor'],
            $currency['cash_rounding_mode']
        );
    }

    public function format(string $currencyCode, int $amountMinor, ?DateTimeImmutable $at = null): string
    {
        $currency = $this->activeCurrency($currencyCode, $at);
        if ($currency === null) {
            throw new DomainException('Currency is not active for the requested effective date.');
        }
        return PrivateMoney::formatMinor($amountMinor, $currency['minor_unit']);
    }
}

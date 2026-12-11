<?php

namespace Crm\InvoicesModule\Models\Generator;

/**
 * @internal Only the Slovak scheme (0245) is supported.
 */
final class PeppolEndpoint
{
    // Slovak tax identification number (DIČ); not yet part of EASCode constants
    private const string EAS_SLOVAKIA_TAX_ID = '0245';

    private function __construct(
        public readonly string $id,
        public readonly string $scheme,
    ) {
    }

    public static function fromTaxId(string $countryCode, ?string $taxId): ?self
    {
        $taxId = trim($taxId ?? '');
        if ($countryCode !== 'SK' || $taxId === '') {
            return null;
        }

        return new self($taxId, self::EAS_SLOVAKIA_TAX_ID);
    }
}

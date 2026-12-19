<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

/**
 * Small, allowlisted diagnostic metadata. Free-form text and identifiers are
 * intentionally excluded to avoid accidentally retaining personal data or secrets.
 */
final class TicketDiagnosticContext
{
    /** @var array<string, string> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $allowed = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                continue;
            }

            // Unknown keys (including credentials and arbitrary payloads) are discarded.
            if (!in_array($key, ['error_code', 'app_version', 'screen'], true)) {
                continue;
            }
            if (!is_string($value)) {
                throw new DomainValidationException('Diagnostic values must be strings.');
            }

            if ($key === 'error_code' && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $value) !== 1) {
                throw new DomainValidationException('Diagnostic error code is invalid.');
            }
            if ($key === 'app_version' && preg_match('/^[0-9]+\\.[0-9]+\\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D', $value) !== 1) {
                throw new DomainValidationException('Diagnostic app version is invalid.');
            }
            if ($key === 'screen' && !in_array($value, ['guest_menu', 'merchant_panel', 'ticket'], true)) {
                throw new DomainValidationException('Diagnostic screen is invalid.');
            }

            $allowed[$key] = $value;
        }

        $this->values = $allowed;
    }

    /** @return array<string, string> */
    public function values(): array
    {
        return $this->values;
    }
}

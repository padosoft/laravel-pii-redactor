<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Strategies;

use Illuminate\Contracts\Config\Repository;
use Padosoft\PiiRedactor\Contracts\TenantResolver;
use Padosoft\PiiRedactor\Exceptions\StrategyException;
use Padosoft\PiiRedactor\Tenancy\DefaultTenantResolver;
use Padosoft\PiiRedactor\TokenStore\TokenStore;

final class RedactionStrategyFactory
{
    private readonly TenantResolver $tenants;

    public function __construct(
        private readonly Repository $config,
        private readonly TokenStore $tokenStore,
        ?TenantResolver $tenants = null,
    ) {
        // The fallback resolver must report the CONFIGURED legacy tenant id —
        // not a hard-coded 'default' — so a direct factory user (e.g. an admin
        // preview) with a customised `tenant.default_id` still mints the
        // v1.3-compatible BARE token (currentTenantId === legacyTenantId).
        $this->tenants = $tenants ?? new DefaultTenantResolver($this->legacyTenantId());
    }

    /**
     * The configured legacy tenant id, normalised the SAME way everywhere
     * (explicit null/'' check, "0" preserved) so the fallback resolver and the
     * value passed to TokeniseStrategy always agree — otherwise an empty
     * `default_id` would make the resolver report 'default' while the strategy
     * received '' and lost the bare-token compat.
     */
    private function legacyTenantId(): string
    {
        $raw = $this->config->get('pii-redactor.tenant.default_id');

        return is_string($raw) && $raw !== '' ? $raw : 'default';
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return ['mask', 'hash', 'tokenise', 'drop', 'numbered'];
    }

    public function make(?string $name = null): RedactionStrategy
    {
        $strategy = $name ?? (string) $this->config->get('pii-redactor.strategy', 'mask');

        return match ($strategy) {
            'mask' => new MaskStrategy((string) $this->config->get('pii-redactor.mask_token', '[REDACTED]')),
            'hash' => new HashStrategy(
                salt: $this->requireSalt($this->config->get('pii-redactor.salt')),
                hexLength: (int) $this->config->get('pii-redactor.hash_hex_length', 16),
            ),
            'tokenise' => new TokeniseStrategy(
                salt: $this->requireSalt($this->config->get('pii-redactor.salt')),
                idHexLength: (int) $this->config->get('pii-redactor.token_hex_length', 16),
                store: $this->tokenStore,
                tenants: $this->tenants,
                legacyTenantId: $this->legacyTenantId(),
            ),
            'drop' => new DropStrategy,
            // A FRESH session map on every make(): the numbered strategy is
            // stateful, never share one instance across requests.
            'numbered' => new NumberedPlaceholderStrategy(
                null,
                $this->placeholderPrefixes(),
                $this->placeholderFormat(),
                (bool) $this->config->get('pii-redactor.placeholders.include_originals', false),
            ),
            default => throw new StrategyException(sprintf(
                'Unknown PII redaction strategy [%s]. Valid: mask, hash, tokenise, drop, numbered.',
                $strategy,
            )),
        };
    }

    /**
     * @return array<string, string>
     */
    public function placeholderPrefixes(): array
    {
        $raw = $this->config->get('pii-redactor.placeholders.prefixes', []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $type => $prefix) {
            if (is_string($type) && is_string($prefix) && $prefix !== '') {
                $out[$type] = $prefix;
            }
        }

        return $out;
    }

    public function placeholderFormat(): string
    {
        $raw = $this->config->get('pii-redactor.placeholders.format');

        return is_string($raw) && $raw !== '' ? $raw : NumberedPlaceholderStrategy::DEFAULT_FORMAT;
    }

    private function requireSalt(mixed $raw): string
    {
        $salt = is_string($raw) ? $raw : '';
        if ($salt === '') {
            throw new StrategyException(
                'PII_REDACTOR_SALT must be a non-empty string when using hash or tokenise strategies.',
            );
        }

        return $salt;
    }
}

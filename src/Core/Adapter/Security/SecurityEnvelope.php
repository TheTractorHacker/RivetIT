<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Security;

use RivetCore\Crypto\EnvelopeInterface;
use RivetCore\Crypto\KeyPurpose;
use ITFlow\Crypto\SettingsCrypto;

/**
 * The ADR-011 envelope of the Security integrations (a connection's sealed secrets), over the SAME key ring as the settings encryption: no second key to
 * keep. It resolves the ring on every call (a key rotation or a new key file is seen at once) and is only handed to Core while the install has a usable key
 * file (see {@see self::available()}); without one Core answers "not configured" for integrations and Wazuh instead of storing a secret under a weaker key.
 */
final class SecurityEnvelope implements EnvelopeInterface
{
    public static function available(): bool
    {
        return \ITFlow\Crypto\KeyStore::load()->usable();
    }

    private function inner(): EnvelopeInterface
    {
        return SettingsCrypto::vault(KeyPurpose::SETTINGS)->envelope();
    }

    public function seal(#[\SensitiveParameter] string $plaintext, string $context): string
    {
        return $this->inner()->seal($plaintext, $context);
    }

    public function open(string $stored, string $context): string
    {
        return $this->inner()->open($stored, $context);
    }

    public function needsRewrap(string $stored): bool
    {
        return $this->inner()->needsRewrap($stored);
    }

    public function rewrap(string $stored, string $context): string
    {
        return $this->inner()->rewrap($stored, $context);
    }

    public function label(string $stored): string
    {
        return $this->inner()->label($stored);
    }
}

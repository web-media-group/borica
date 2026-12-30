<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Signature;

use IvoWmg\Borica\Exceptions\SignatureException;
use SensitiveParameter;

/**
 * RSA-SHA256 over the MAC_GENERAL source string, hex-uppercased.
 *
 * Keys are read from disk rather than from config strings on purpose: a
 * PEM pasted into an environment variable loses its newlines on the way
 * through most deployment tooling, and openssl then refuses it with an error
 * that says only "cannot get private key".
 */
final class Signer implements Signs
{
    public function __construct(
        private readonly string $privateKeyPath,
        private readonly string $publicKeyPath,
        #[SensitiveParameter] private readonly ?string $privateKeyPassword = null,
        private readonly ?string $nextPublicKeyPath = null,
    ) {}

    /** @return string Uppercase hex, ready for the P_SIGN field. */
    public function sign(#[SensitiveParameter] string $source): string
    {
        $this->forgetErrors();
        $key = @openssl_pkey_get_private(
            'file://'.$this->privateKeyPath,
            $this->privateKeyPassword ?? ''
        );

        if ($key === false) {
            throw new SignatureException(
                'Could not load the private key from '.$this->privateKeyPath.'. '
                .'Check the path, the password, and that the file is PEM. OpenSSL said: '
                .(openssl_error_string() ?: 'nothing')
            );
        }

        $this->forgetErrors();

        if (! openssl_sign($source, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new SignatureException(
                'Signing failed: '.(openssl_error_string() ?: 'unknown error')
            );
        }

        return strtoupper(bin2hex($signature));
    }

    /**
     * Borica replaces its key every few years. With the next one configured
     * beside the current one, a reply signed with either passes and the
     * switch needs nobody awake.
     *
     * @param  string  $pSign  The P_SIGN field, uppercase hex.
     */
    public function verify(#[SensitiveParameter] string $source, string $pSign): bool
    {
        if ($this->verifyWith($this->publicKeyPath, $source, $pSign)) {
            return true;
        }

        return ($this->nextPublicKeyPath ?? '') !== ''
            && $this->verifyWith((string) $this->nextPublicKeyPath, $source, $pSign);
    }

    private function verifyWith(string $path, #[SensitiveParameter] string $source, string $pSign): bool
    {
        // The published public key is distributed as a certificate; some
        // merchants hold a bare PEM instead. openssl_pkey_get_public reads
        // either, so long as the file is actually there.
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new SignatureException(
                'Could not read the public key at '.$path.'. '
                .'Verification must never be skipped when this file is missing: '
                .'an unverified callback is an unauthenticated one.'
            );
        }

        $this->forgetErrors();
        $key = @openssl_pkey_get_public($contents);

        if ($key === false) {
            throw new SignatureException(
                'Could not parse the public key at '.$path.': '.(openssl_error_string() ?: 'unknown error')
            );
        }

        $binary = @hex2bin(trim($pSign));

        if ($binary === false || $binary === '') {
            return false;
        }

        return openssl_verify($source, $binary, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * OpenSSL queues its errors and hands out the oldest first. Without this
     * a wrong password is reported as whatever went wrong before it.
     */
    private function forgetErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }

    public function isConfigured(): bool
    {
        return is_readable($this->privateKeyPath)
            && is_readable($this->publicKeyPath)
            && (($this->nextPublicKeyPath ?? '') === '' || is_readable((string) $this->nextPublicKeyPath));
    }
}

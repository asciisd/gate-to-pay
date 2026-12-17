<?php

namespace ASCIISD\GateToPay\Helpers;

use Illuminate\Support\Facades\Log;

class SignatureService
{
    /**
     * Create a new SignatureService instance.
     *
     * @param string $apiKey
     * @return void
     */
    public function __construct(protected string $apiKey)
    {
        //
    }

    /**
     * Generate a signature for the given data.
     *
     * @param string $str
     * @return string
     */
    public function generate(string $str): string
    {
        // Log the input data for signature generation
        if (config('gatetopay.logging.enabled', true)) {
            Log::channel(config('gatetopay.logging.channel', 'gatetopay'))
                ->info('Generating signature for data: '.$str);
        }

        $data = md5($str, true);
        $signature = $this->encryptTripleDES($data, $this->apiKey);

        return $signature;
    }

    /**
     * Verify that a signature received from GateToPay matches the given data.
     *
     * @param string $str
     * @param string|null $signature
     * @return bool
     */
    public function verify(string $str, ?string $signature): bool
    {
        if ($signature === null || $signature === '' || ! $this->hasValidKey()) {
            return false;
        }

        return hash_equals($this->generate($str), $signature);
    }

    /**
     * Determine if the API key is at least 16 hex encoded bytes. An empty or
     * malformed key still encrypts, but anyone could reproduce the result.
     *
     * @return bool
     */
    protected function hasValidKey(): bool
    {
        $key = str_replace('-', '', $this->apiKey);

        return ctype_xdigit($key) && strlen($key) >= 32 && strlen($key) % 2 === 0;
    }

    /**
     * Encrypt data using TripleDES with ECB mode, no padding.
     *
     * @param string $data
     * @param string $key
     * @return string
     */
    protected function encryptTripleDES(string $data, string $key): string
    {
        $key = str_replace('-', '', $this->apiKey);
        $key = hex2bin($key);
        $key .= substr($key, 0, 8);
        $encrypted = openssl_encrypt($data, 'DES-EDE3', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);

        return strtoupper(bin2hex($encrypted));
    }
}

<?php

namespace App\Services\MarketData;

class TotpHelper
{
    /**
     * Generates a 6-digit RFC 6238 Time-based One-Time Password (TOTP).
     *
     * @param string $secret Base32 encoded secret key
     * @param int|null $timestamp Unix epoch timestamp (defaults to current time)
     * @return string 6-digit zero-padded TOTP code
     */
    public static function generate(string $secret, ?int $timestamp = null): string
    {
        $timestamp = $timestamp ?? time();
        $base32chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $cleanSecret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret));

        if (empty($cleanSecret)) {
            return '';
        }

        $binary = '';
        foreach (str_split($cleanSecret) as $c) {
            $binary .= sprintf('%05b', strpos($base32chars, $c));
        }

        $bytes = '';
        foreach (str_split($binary, 8) as $b) {
            if (strlen($b) === 8) {
                $bytes .= chr(bindec($b));
            }
        }

        if (empty($bytes)) {
            return '';
        }

        // 30-second window
        $timeSlice = (int) floor($timestamp / 30);
        $time = pack('N*', 0) . pack('N*', $timeSlice);

        $hmac = hash_hmac('sha1', $time, $bytes, true);
        $offset = ord(substr($hmac, -1)) & 0x0F;
        $hashpart = substr($hmac, $offset, 4);
        $value = unpack('N', $hashpart)[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}

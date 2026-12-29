<?php

namespace App\Services;

class IdentityPolicy
{
    public const CHOICES = [
        'original' => 'Original caller',
        'pbx' => 'PBX caller ID (extension → tenant → trunk)',
        'tenant' => 'Tenant caller ID',
        'trunk' => 'Carrier caller ID',
        'explicit' => 'Explicit number',
    ];

    public const DIVERSION = [
        'omit' => 'Omit Diversion',
        'pbx' => 'PBX caller ID (extension → tenant → trunk)',
        'tenant' => 'Tenant caller ID',
        'original' => 'Original caller',
        'trunk' => 'Carrier caller ID',
        'explicit' => 'Explicit number',
    ];

    public const FORMATS = [
        'plus' => '+E.164',
        'e164' => 'E.164 without plus',
        'national' => 'National',
    ];

    public const KEYS = [
        'direct_from', 'direct_pai',
        'same_from', 'same_pai',
        'cross_from', 'cross_pai',
        'diversion',
        'from_number', 'pai_number', 'carrier_clid',
        'from_format', 'pai_format', 'diversion_format',
        'carrier_group',
    ];

    public static function parse(?string $raw): array
    {
        $out = [];
        foreach (explode(';', (string) $raw) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $part, 2));
            if ($k !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    public static function format(array $pairs): string
    {
        $parts = [];
        foreach (self::KEYS as $key) {
            $value = trim((string) ($pairs[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $key.'='.$value;
            }
        }

        return implode(';', $parts);
    }
}

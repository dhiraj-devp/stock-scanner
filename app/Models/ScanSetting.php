<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

class ScanSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'group',
        'description',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            $setting = static::where('key', $key)->first();
            if (!$setting || $setting->value === null) {
                return $default;
            }
            return $setting->value;
        } catch (Throwable) {
            return $default;
        }
    }

    public static function getEncrypted(string $key, mixed $default = null): ?string
    {
        $val = static::get($key);
        if (!$val) {
            return $default;
        }
        try {
            return Crypt::decryptString($val);
        } catch (Throwable) {
            return null;
        }
    }

    public static function set(string $key, mixed $value, string $group = 'general', ?string $description = null): static
    {
        return static::updateOrCreate(
            ['key' => $key],
            [
                'value' => (string) $value,
                'group' => $group,
                'description' => $description,
            ]
        );
    }

    public static function setEncrypted(string $key, ?string $value, string $group = 'general', ?string $description = null): static
    {
        $encrypted = $value ? Crypt::encryptString($value) : null;
        return static::updateOrCreate(
            ['key' => $key],
            [
                'value' => $encrypted,
                'group' => $group,
                'description' => $description,
            ]
        );
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class VideoJob extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_TRANSCRIBING = 'transcribing';

    public const STATUS_TRANSLATING = 'translating';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'uuid',
        'file_hash',
        'storage_filename',
        'target_langs',
        'status',
        'progress',
        'status_message',
        'result',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'target_langs' => 'array',
            'result' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (VideoJob $job): void {
            if (empty($job->uuid)) {
                $job->uuid = (string) Str::uuid();
            }
        });
    }

    public static function allowedLanguages(): array
    {
        return ['en', 'ru', 'de', 'fr', 'es', 'it', 'pt', 'pl', 'ja', 'cn'];
    }

    public static function languageLabels(): array
    {
        return [
            'en' => 'English',
            'ru' => 'Русский',
            'de' => 'Deutsch',
            'fr' => 'Français',
            'es' => 'Español',
            'it' => 'Italiano',
            'pt' => 'Português',
            'zh-CN' => '中文',
        ];
    }

    public static function sourceLanguageLabelRu(?string $isoCode): ?string
    {
        if ($isoCode === null || $isoCode === '') {
            return null;
        }
        $base = strtolower(explode('-', $isoCode)[0]);
        $map = [
            'en' => 'английский',
            'ru' => 'русский',
            'de' => 'немецкий',
            'fr' => 'французский',
            'es' => 'испанский',
            'it' => 'итальянский',
            'pt' => 'португальский',
            'zh' => 'китайский',
        ];

        return $map[$base] ?? null;
    }
}

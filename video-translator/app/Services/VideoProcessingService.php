<?php

namespace App\Services;

use App\Models\VideoJob;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class VideoProcessingService
{
    public function cacheDir(string $hash): string
    {
        $path = storage_path('app/video_cache/'.$hash);
        File::ensureDirectoryExists($path);

        return $path;
    }

    public function hashFile(string $path): string
    {
        return hash_file('sha256', $path);
    }

    public function segmentsPath(string $hash): string
    {
        return $this->cacheDir($hash).DIRECTORY_SEPARATOR.'segments.json';
    }

    public function vttCachePath(string $hash, string $lang): string
    {
        return $this->cacheDir($hash).DIRECTORY_SEPARATOR.$lang.'.vtt';
    }

    public function isTranscribed(string $hash): bool
    {
        return is_file($this->segmentsPath($hash));
    }

    public function hasTranslation(string $hash, string $lang): bool
    {
        return is_file($this->vttCachePath($hash, $lang));
    }

    public function isFullyCached(string $hash, array $langs): bool
    {
        if (! $this->isTranscribed($hash)) {
            return false;
        }
        foreach ($langs as $lang) {
            if (! $this->hasTranslation($hash, $lang)) {
                return false;
            }
        }

        return true;
    }

    public function transcribe(string $videoPath, string $hash): void
    {
        $out = $this->segmentsPath($hash);
        $model = config('video.whisper_model', 'small');
        $result = Process::timeout(600)->run([
            config('video.python'),
            config('video.script'),
            'transcribe',
            '--model',
            $model,
            '--threads',
            '4',
            $videoPath,
            $out,
        ]);

        if (! $result->successful()) {
            Log::error('whisper transcribe failed', [
                'stderr' => $result->errorOutput(),
                'stdout' => $result->output(),
            ]);
            throw new \RuntimeException('Ошибка распознавания речи. Подробности в storage/logs.');
        }
    }

    public function translate(string $hash, string $lang): array
    {
        $segmentsFile = $this->segmentsPath($hash);
        $vttOut = $this->vttCachePath($hash, $lang);

        $result = Process::timeout(600)->run([
            config('video.python'),
            config('video.script'),
            'translate',
            $segmentsFile,
            $lang,
            $vttOut,
        ]);

        if (! $result->successful()) {
            Log::error('whisper translate failed', [
                'lang' => $lang,
                'stderr' => $result->errorOutput(),
                'stdout' => $result->output(),
            ]);
            throw new \RuntimeException("Ошибка перевода для языка «{$lang}».");
        }

        $out = $result->output();
        $jsonStart = strpos($out, '{');
        $json = $jsonStart !== false ? substr($out, $jsonStart) : '{}';
        $decoded = json_decode($json, true, 512, JSON_INVALID_UTF8_IGNORE);

        return is_array($decoded) ? $decoded : [];
    }

    public function materializePublicVtts(string $hash, array $langs, string $publicDiskRelative = 'videos'): array
    {
        $tracks = [];
        $destDir = storage_path('app/public/'.$publicDiskRelative);
        File::ensureDirectoryExists($destDir);
        $labels = VideoJob::languageLabels();

        foreach ($langs as $lang) {
            $src = $this->vttCachePath($hash, $lang);
            if (! is_file($src)) {
                continue;
            }
            $basename = "{$hash}_{$lang}.vtt";
            copy($src, $destDir.DIRECTORY_SEPARATOR.$basename);
            $tracks[] = [
                'lang' => $lang,
                'label' => $labels[$lang] ?? strtoupper($lang),
                'url' => asset('storage/'.$publicDiskRelative.'/'.$basename),
            ];
        }

        return $tracks;
    }

    public function readSegmentsMeta(string $hash): ?array
    {
        $path = $this->segmentsPath($hash);
        if (! is_file($path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json)) {
            return null;
        }

        $text = isset($json['text']) ? (string) $json['text'] : '';

        return [
            'text' => $text,
            'language' => isset($json['language']) ? (string) $json['language'] : null,
            'language_code' => isset($json['language_code']) ? (string) $json['language_code'] : null,
        ];
    }

    public function readOriginalText(string $hash): ?string
    {
        $meta = $this->readSegmentsMeta($hash);

        return $meta !== null ? ($meta['text'] !== '' ? $meta['text'] : null) : null;
    }
}

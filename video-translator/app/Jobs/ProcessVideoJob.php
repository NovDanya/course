<?php

namespace App\Jobs;

use App\Models\VideoJob;
use App\Services\VideoProcessingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function __construct(public int $videoJobId) {}

    public function handle(VideoProcessingService $svc): void
    {
        $job = VideoJob::find($this->videoJobId);
        if (! $job) {
            return;
        }

        $videoPath = storage_path('app/public/videos/'.$job->storage_filename);
        if (! is_file($videoPath)) {
            $job->update([
                'status' => VideoJob::STATUS_FAILED,
                'error' => 'Видеофайл не найден на сервере.',
            ]);

            return;
        }

        $hash = $job->file_hash;
        $langs = $job->target_langs;

        try {
            $needTranscribe = ! $svc->isTranscribed($hash);

            if ($needTranscribe) {
                $job->update([
                    'status' => VideoJob::STATUS_TRANSCRIBING,
                    'progress' => 5,
                    'status_message' => 'Автоопределение языка и распознавание речи (Whisper)...',
                ]);
                $svc->transcribe($videoPath, $hash);
                $job->update([
                    'progress' => 50,
                    'status_message' => 'Распознавание завершено',
                ]);
            } else {
                $job->update([
                    'progress' => 45,
                    'status_message' => 'Используется сохранённое распознавание (кэш)',
                ]);
            }

            $job->update([
                'status' => VideoJob::STATUS_TRANSLATING,
                'status_message' => 'Перевод субтитров...',
            ]);

            $missing = array_values(array_filter($langs, fn (string $l) => ! $svc->hasTranslation($hash, $l)));
            $n = count($missing);
            foreach ($missing as $idx => $lang) {
                $svc->translate($hash, $lang);
                $p = $n > 0
                    ? min(95, 50 + (int) (($idx + 1) / $n * 45))
                    : 95;
                $job->update([
                    'progress' => $p,
                    'status_message' => 'Перевод: '.(VideoJob::languageLabels()[$lang] ?? $lang),
                ]);
            }

            if ($n === 0) {
                $job->update(['progress' => 95, 'status_message' => 'Подготовка файлов субтитров...']);
            }

            $tracks = $svc->materializePublicVtts($hash, $langs);
            $meta = $svc->readSegmentsMeta($hash);

            $job->update([
                'status' => VideoJob::STATUS_COMPLETED,
                'progress' => 100,
                'status_message' => 'Готово',
                'result' => [
                    'video_url' => route('video.stream', ['filename' => $job->storage_filename], false),
                    'tracks' => $tracks,
                    'original_text' => $meta['text'] ?? '',
                    'source_language' => $meta['language'] ?? null,
                    'source_language_code' => $meta['language_code'] ?? null,
                ],
                'error' => null,
            ]);
        } catch (Throwable $e) {
            Log::error($e->getMessage(), ['exception' => $e]);
            $job->update([
                'status' => VideoJob::STATUS_FAILED,
                'status_message' => 'Ошибка',
                'error' => $e->getMessage(),
            ]);
        }
    }
}

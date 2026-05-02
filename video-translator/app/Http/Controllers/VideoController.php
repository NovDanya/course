<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessVideoJob;
use App\Models\VideoJob;
use App\Services\VideoProcessingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VideoController extends Controller
{
    public function showForm()
    {
        return view('upload', [
            'languages' => VideoJob::languageLabels(),
            'allowed' => VideoJob::allowedLanguages(),
        ]);
    }

    public function upload(Request $request, VideoProcessingService $svc)
    {
        ini_set('max_execution_time', 600);
        set_time_limit(600);

        $langInput = $request->input('langs');
        if (! is_array($langInput)) {
            $langInput = $langInput !== null && $langInput !== '' ? [$langInput] : [];
        }
        $request->merge(['langs' => $langInput]);

        $request->validate([
            'video' => 'required|file|mimetypes:video/mp4,video/webm,video/quicktime|max:51200',
            'langs' => ['required', 'array', 'min:1'],
            'langs.*' => ['string', Rule::in(VideoJob::allowedLanguages())],
        ]);

        $langs = array_values(array_unique($request->input('langs')));

        $file = $request->file('video');
        $filename = now()->format('Ymd_His').'_'.Str::random(6).'.'.$file->getClientOriginalExtension();
        $file->storeAs('public/videos', $filename);

        $fullPath = storage_path('app/public/videos/'.$filename);
        $hash = $svc->hashFile($fullPath);

        if ($svc->isFullyCached($hash, $langs)) {
            $tracks = $svc->materializePublicVtts($hash, $langs);
            $meta = $svc->readSegmentsMeta($hash);
            $job = VideoJob::create([
                'file_hash' => $hash,
                'storage_filename' => $filename,
                'target_langs' => $langs,
                'status' => VideoJob::STATUS_COMPLETED,
                'progress' => 100,
                'status_message' => 'Результаты взяты из кэша',
                'result' => [
                    'video_url' => route('video.stream', ['filename' => $filename], false),
                    'tracks' => $tracks,
                    'original_text' => $meta['text'] ?? '',
                    'source_language' => $meta['language'] ?? null,
                    'source_language_code' => $meta['language_code'] ?? null,
                ],
            ]);

            if ($this->wantsJsonResponse($request)) {
                return response()->json([
                    'cached' => true,
                    'job_id' => $job->uuid,
                    'redirect' => route('result.show', $job->uuid),
                ]);
            }

            return redirect()->route('result.show', $job->uuid);
        }

        $job = VideoJob::create([
            'file_hash' => $hash,
            'storage_filename' => $filename,
            'target_langs' => $langs,
            'status' => VideoJob::STATUS_PENDING,
            'progress' => 0,
            'status_message' => 'В очереди на обработку',
        ]);

        ProcessVideoJob::dispatch($job->id);

        if ($this->wantsJsonResponse($request)) {
            return response()->json([
                'cached' => false,
                'job_id' => $job->uuid,
                'redirect' => route('processing.show', $job->uuid),
            ]);
        }

        return redirect()->route('processing.show', $job->uuid);
    }

    public function showProcessing(string $uuid)
    {
        $job = VideoJob::where('uuid', $uuid)->firstOrFail();

        if ($job->status === VideoJob::STATUS_COMPLETED && ! empty($job->result)) {
            return redirect()->route('result.show', $job->uuid);
        }

        return view('processing', [
            'job' => $job,
            'streamUrl' => route('api.job.segment-stream', $job->uuid),
            'statusUrl' => route('api.job.status', $job->uuid),
            'resultUrl' => route('result.show', $job->uuid),
        ]);
    }

    public function showResult(string $uuid)
    {
        $job = VideoJob::where('uuid', $uuid)->firstOrFail();

        if ($job->status === VideoJob::STATUS_FAILED) {
            return redirect()->route('processing.show', $job->uuid);
        }

        if ($job->status !== VideoJob::STATUS_COMPLETED || empty($job->result)) {
            return redirect()->route('processing.show', $job->uuid);
        }

        $result = $job->result;

        return view('result', [
            'job' => $job,
            'filename' => $job->storage_filename,
            'url' => route('video.stream', ['filename' => $job->storage_filename], false),
            'tracks' => $result['tracks'] ?? [],
            'originalText' => $result['original_text'] ?? '',
            'sourceLanguage' => $result['source_language'] ?? null,
            'sourceLanguageCode' => $result['source_language_code'] ?? null,
        ]);
    }

    public function jobStatus(string $uuid)
    {
        $job = VideoJob::where('uuid', $uuid)->firstOrFail();

        return response()->json([
            'status' => $job->status,
            'progress' => $job->progress,
            'message' => $job->status_message,
            'error' => $job->error,
            'redirect' => ($job->status === VideoJob::STATUS_COMPLETED && ! empty($job->result))
                ? route('result.show', $job->uuid)
                : null,
        ]);
    }

    public function segmentStream(string $uuid, VideoProcessingService $svc): StreamedResponse
    {
        $job = VideoJob::where('uuid', $uuid)->firstOrFail();
        if ($job->status !== VideoJob::STATUS_COMPLETED) {
            abort(404);
        }

        $path = $svc->segmentsPath($job->file_hash);
        if (! is_file($path)) {
            abort(404);
        }

        return response()->stream(function () use ($path): void {
            $raw = (string) file_get_contents($path);
            $data = json_decode($raw, true);
            $segments = is_array($data) ? ($data['segments'] ?? []) : [];

            foreach ($segments as $seg) {
                if (! is_array($seg)) {
                    continue;
                }
                $line = json_encode([
                    'start' => $seg['start'] ?? 0,
                    'end' => $seg['end'] ?? 0,
                    'text' => $seg['text'] ?? '',
                ], JSON_UNESCAPED_UNICODE);
                echo 'data: '.$line."\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
                usleep(120000);
            }
            echo "event: end\n";
            echo "data: {}\n\n";
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function viewVideo(string $filename)
    {
        $job = VideoJob::query()
            ->where('storage_filename', $filename)
            ->where('status', VideoJob::STATUS_COMPLETED)
            ->orderByDesc('id')
            ->first();

        if ($job) {
            return redirect()->route('result.show', $job->uuid);
        }

        abort(404);
    }

    public function streamVideo(string $filename): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $filename = basename($filename);
        if ($filename === '' || ! preg_match('/^[A-Za-z0-9_.-]+$/', $filename)) {
            Log::warning('video.stream 404: некорректное имя файла', ['filename' => $filename]);

            abort(404);
        }

        $allowed = VideoJob::query()
            ->where('storage_filename', $filename)
            ->where('status', VideoJob::STATUS_COMPLETED)
            ->exists();
        if (! $allowed) {
            Log::warning('video.stream 404: нет завершённой задачи с этим файлом', ['filename' => $filename]);

            abort(404);
        }

        $relative = 'videos/'.$filename;
        if (! Storage::disk('public')->exists($relative)) {
            Log::warning('video.stream 404: файла нет на диске', [
                'filename' => $filename,
                'path' => Storage::disk('public')->path($relative),
            ]);

            abort(404);
        }

        $path = Storage::disk('public')->path($relative);

        return response()->file($path, [
            'Content-Type' => $this->guessVideoMime($filename),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function guessVideoMime(string $filename): string
    {
        return match (strtolower((string) pathinfo($filename, PATHINFO_EXTENSION))) {
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov', 'qt' => 'video/quicktime',
            default => 'application/octet-stream',
        };
    }

    public function logVideoSeekDebug(Request $request)
    {
        $payload = $request->all();
        if (! is_array($payload)) {
            $payload = ['invalid' => true];
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '{"encode":"failed"}';
        }
        if (strlen($json) > 12000) {
            $json = substr($json, 0, 12000).'…';
        }
        Log::info('video_seek_debug '.$json);

        return response()->json(['ok' => true]);
    }

    private function wantsJsonResponse(Request $request): bool
    {
        return $request->expectsJson()
            || $request->ajax()
            || str_contains((string) $request->header('Accept'), 'application/json');
    }
}

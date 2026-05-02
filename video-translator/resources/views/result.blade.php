<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="UTF-8">
    <title>Результат перевода</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <style>
        body {
            margin: 0;
            font-family: 'Segoe UI', sans-serif;
            background: linear-gradient(135deg, #1e1e2f, #2c2c54);
            color: #fff;
        }

        .container {
            max-width: 1100px;
            margin: 0 auto;
            padding: 10px 20px;
        }

        header {
            text-align: center;
            margin-bottom: 25px;
        }

        header h2 {
            font-size: 28px;
            margin-bottom: 10px;
        }

        .meta {
            font-size: 14px;
            color: #bbb;
        }

        .card {
            background: #2a2a40;
            border-radius: 12px;
            padding: 10px;
            box-shadow: 0 8px 25px rgba(0,0,0,0.4);
        }

        .video-wrap {
            position: relative;
            margin-top: 15px;
        }

        video {
            width: 100%;
            border-radius: 10px;
            background: #000;
        }

        /* Оверлей субтитров */
        #subtitleOverlay {
            position: absolute;
            bottom: 80px;
            left: 0;
            right: 0;
            text-align: center;
            pointer-events: none;
        }

        #subtitleOverlay span {
            display: none;
            background: rgba(0,0,0,0.75);
            padding: 12px 18px;
            border-radius: 8px;
            font-size: 20px;
            line-height: 1.5;
            max-width: 80%;
            white-space: pre-wrap;
        }

        .controls {
            margin-top: 7px;
            text-align: center;
        }

        .track-btn {
            padding: 10px 18px;
            margin: 5px;
            border: none;
            border-radius: 20px;
            background: #3b82f6;
            color: white;
            cursor: pointer;
        }

        .track-btn.active {
            background: #22c55e;
        }

        .seek-btn {
            padding: 10px 18px;
            margin: 5px;
            border: none;
            border-radius: 8px;
            background: #6366f1;
            color: #fff;
            cursor: pointer;
            position: relative;
            z-index: 2;
        }

        .controls.seek-row {
            position: relative;
            z-index: 2;
        }

        .original {
            margin-top: 15px;
            font-size: 13px;
            color: #ccc;
            line-height: 1.4;
        }

        footer {
            text-align: center;
            margin-top: 25px;
            color: #888;
            font-size: 13px;
        }
    </style>
</head>

<body>

<div class="container">

    <header>
        <h2>🎬 Результат обработки</h2>
        <div class="meta">{{ $filename }}</div>
    </header>

    <div class="card">

        <div class="video-wrap">
            <video id="videoPlayer" src="{{ $url }}" controls preload="metadata" playsinline>

                @foreach ($tracks as $t)
                    <track src="{{ $t['url'] }}"
                           kind="subtitles"
                           srclang="{{ $t['lang'] }}"
                           label="{{ $t['label'] }}">
                @endforeach
            </video>

            <div id="subtitleOverlay">
                <span id="subtitleOverlayText"></span>
            </div>
        </div>

        <!-- КНОПКИ СУБТИТРОВ -->
        <div class="controls">
            @foreach ($tracks as $i => $t)
                <button class="track-btn" data-track-index="{{ $i }}">
                    {{ $t['label'] }}
                </button>
            @endforeach
        </div>

        <!-- ПЕРЕМОТКА -->
        <div class="controls seek-row">
            <button type="button" class="seek-btn" data-delta="-10">⏪ −10 с</button>
            <button type="button" class="seek-btn" data-delta="10">⏩ +10 с</button>
        </div>

    </div>

    <footer>
        🚀 Laravel + Whisper + Python
    </footer>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const SEEK_DEBUG_URL = @json(route('api.debug.video-seek'));

    function videoSeekSnapshot() {
        const seekable = [];
        try {
            const n = video.seekable ? video.seekable.length : 0;
            for (let i = 0; i < n; i++) {
                seekable.push({
                    start: video.seekable.start(i),
                    end: video.seekable.end(i),
                });
            }
        } catch (e) {
            seekable.push({ error: String(e) });
        }
        let mediaError = null;
        if (video.error) {
            mediaError = { code: video.error.code, message: video.error.message || '' };
        }
        return {
            currentTime: video.currentTime,
            duration: video.duration,
            readyState: video.readyState,
            networkState: video.networkState,
            paused: video.paused,
            ended: video.ended,
            mediaError,
            currentSrc: (video.currentSrc || '').slice(0, 500),
            seekableRanges: seekable,
            seekableLength: video.seekable ? video.seekable.length : -1,
        };
    }

    function videoSeekHints(extra) {
        const hints = [];
        const snap = videoSeekSnapshot();
        if (!snap.seekableLength) {
            hints.push('seekable пуст: браузер не знает диапазон перемотки (часто нет индекса в MP4 или файл ещё не догрузился).');
        }
        if (snap.readyState < 1) {
            hints.push('readyState < HAVE_METADATA: метаданные видео ещё не загружены.');
        }
        if (snap.readyState < 2) {
            hints.push('readyState < HAVE_CURRENT_DATA: мало данных в буфере — seek может игнорироваться.');
        }
        if (snap.networkState === 3) {
            hints.push('networkState NO_SOURCE: источник не найден или сброшен.');
        }
        if (snap.mediaError) {
            hints.push('media error: код ' + snap.mediaError.code + ' — проверьте URL и формат файла.');
        }
        if (typeof extra.requestedTime === 'number' && Number.isFinite(snap.currentTime)) {
            const diff = Math.abs(snap.currentTime - extra.requestedTime);
            if (diff > 0.75) {
                hints.push('После seek currentTime сильно отличается от запрошенного (Δ=' + diff.toFixed(2) + ' с): типично для MP4 без moov в начале, обрыва Range-запросов или прокси.');
            }
        }
        if (snap.duration === 0 || (Number.isFinite(snap.duration) && snap.duration > 0 && snap.seekableLength === 0)) {
            hints.push('duration и seekable противоречат друг другу — проверьте ответ сервера (Accept-Ranges, Content-Length).');
        }
        return hints;
    }

    function logVideoSeek(phase, extra) {
        const row = Object.assign({ phase: phase, at: new Date().toISOString() }, videoSeekSnapshot(), extra || {});
        row.hints = videoSeekHints(row);
        try {
            console.warn('[video-seek]', phase, row);
        } catch (e) { }

        const token = document.querySelector('meta[name="csrf-token"]');
        const headers = {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (token && token.getAttribute('content')) {
            headers['X-CSRF-TOKEN'] = token.getAttribute('content');
        }
        fetch(SEEK_DEBUG_URL, {
            method: 'POST',
            headers: headers,
            credentials: 'same-origin',
            body: JSON.stringify(row),
        }).then(function (r) {
            if (!r.ok) {
                console.error('[video-seek] сервер лог вернул HTTP', r.status);
            }
        }).catch(function (err) {
            console.error('[video-seek] не удалось отправить лог на сервер', err);
        });
    }

    const video = document.getElementById('videoPlayer');
    if (!video) {
        return;
    }
    const tracks = video.textTracks;
    const overlayText = document.getElementById('subtitleOverlayText');
    const buttons = document.querySelectorAll('.track-btn');

    let activeIndex = -1;
    let isReady = video.readyState >= 1;

    // Ждём загрузки видео
    video.addEventListener('loadedmetadata', function () {
        isReady = true;
    });

    // Отключаем нативные субтитры
    for (let i = 0; i < tracks.length; i++) {
        tracks[i].mode = 'hidden';
    }

    function findCueText(track, t) {
        if (!track) return '';
        const cues = track.cues;
        if (!cues) return '';

        for (let j = 0; j < cues.length; j++) {
            const c = cues[j];
            if (t >= c.startTime && t < c.endTime) {
                return c.text || '';
            }
        }
        return '';
    }

    function syncOverlay() {
        if (activeIndex < 0 || activeIndex >= tracks.length) {
            overlayText.textContent = '';
            overlayText.style.display = 'none';
            return;
        }

        const text = findCueText(tracks[activeIndex], video.currentTime);

        if (!text || text.trim() === '') {
            overlayText.textContent = '';
            overlayText.style.display = 'none';
        } else {
            overlayText.textContent = text;
            overlayText.style.display = 'inline-block';
        }
    }

    video.addEventListener('timeupdate', syncOverlay);
    video.addEventListener('seeked', syncOverlay);
    video.addEventListener('seeking', syncOverlay);

    // Кнопки субтитров
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const idx = parseInt(btn.dataset.trackIndex);

            buttons.forEach(b => b.classList.remove('active'));

            if (activeIndex === idx) {
                activeIndex = -1;
                overlayText.textContent = '';
                return;
            }

            activeIndex = idx;
            btn.classList.add('active');

            syncOverlay();
        });
    });

    function seekRangeStart() {
        try {
            if (video.seekable && video.seekable.length > 0) {
                const s = video.seekable.start(0);
                if (Number.isFinite(s) && s >= 0) {
                    return s;
                }
            }
        } catch (e) { }
        return 0;
    }

    function seekRangeEnd() {
        try {
            if (video.seekable && video.seekable.length > 0) {
                const e = video.seekable.end(video.seekable.length - 1);
                if (Number.isFinite(e) && e > 0) {
                    return e;
                }
            }
        } catch (e) { }
        const dur = Number(video.duration);
        if (Number.isFinite(dur) && dur > 0) {
            return dur;
        }
        return null;
    }

    function seekByDelta(delta) {
        const d = Number(String(delta).trim().replace(',', '.'));
        if (!Number.isFinite(d) || d === 0) {
            logVideoSeek('invalid_delta', { rawDelta: delta, parsed: d });
            return;
        }

        logVideoSeek('click', { delta: d });

        const applySeek = function () {
            const now = Number(video.currentTime);
            const base = Number.isFinite(now) ? now : 0;
            let t = base + d;
            const lo = seekRangeStart();
            const hi = seekRangeEnd();
            if (!Number.isFinite(t)) {
                t = lo;
            }
            if (t < lo) {
                t = lo;
            }
            if (hi !== null && t > hi) {
                t = Math.max(lo, hi - 0.05);
            }
            logVideoSeek('before_assign', {
                delta: d,
                baseCurrentTime: base,
                clampLow: lo,
                clampHigh: hi,
                requestedTime: t,
            });
            let assignError = null;
            try {
                video.currentTime = t;
            } catch (e) {
                assignError = String(e);
                if (hi !== null) {
                    try {
                        video.currentTime = Math.max(lo, Math.min(t, hi) - 0.1);
                    } catch (e2) {
                        assignError += ' | retry: ' + String(e2);
                    }
                }
            }
            logVideoSeek('right_after_assign', {
                delta: d,
                requestedTime: t,
                currentTimeAfter: video.currentTime,
                assignError: assignError,
            });
            syncOverlay();
            window.setTimeout(function () {
                logVideoSeek('after_300ms', {
                    delta: d,
                    requestedTime: t,
                    currentTimeAfter: video.currentTime,
                });
            }, 300);
        };

        if (video.readyState >= 1) {
            applySeek();
            return;
        }
        logVideoSeek('deferred_until_loadedmetadata', { delta: d, readyState: video.readyState });
        video.addEventListener('loadedmetadata', applySeek, { once: true });
    }

    const seekButtons = document.querySelectorAll('.seek-btn');
    logVideoSeek('page_init', { seekButtonsFound: seekButtons.length });
    seekButtons.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            seekByDelta(this.getAttribute('data-delta'));
        });
    });

});
</script>

</body>
</html>

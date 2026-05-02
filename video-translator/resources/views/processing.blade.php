<!doctype html>
<html lang="ru">

<head>
    <meta charset="utf-8">
    <title>Обработка видео</title>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 24px;
            background: #f5f5f5;
            color: #222;
        }

        .box {
            max-width: 640px;
            margin: 0 auto;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 24px;
        }

        h1 {
            font-size: 20px;
            margin-bottom: 12px;
        }

        .progress-bar {
            height: 24px;
            background: #e8eaed;
            border-radius: 4px;
            overflow: hidden;
            margin: 12px 0;
        }

        .progress-bar > div {
            height: 100%;
            background: #4285f4;
            width: 0%;
            transition: width 0.2s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            color: #fff;
        }

        .msg {
            font-size: 14px;
            color: #444;
            min-height: 1.5em;
        }

        .error {
            color: #c62828;
            margin-top: 12px;
            white-space: pre-wrap;
        }

        .stream-box {
            display: none;
            margin-top: 20px;
            border: 1px solid #e0e0e0;
            border-radius: 6px;
            padding: 12px;
            background: #fafafa;
            max-height: 220px;
            overflow-y: auto;
            font-size: 14px;
            line-height: 1.45;
        }

        .stream-box.visible {
            display: block;
        }

        .stream-title {
            font-size: 13px;
            color: #666;
            margin-bottom: 8px;
        }

        a {
            color: #1a73e8;
        }
    </style>
</head>

<body>
    <div class="box">
        <h1>Обработка видео</h1>
        <p class="msg" id="statusMsg">Статус: {{ $job->status_message ?? $job->status }}</p>
            <div class="progress-bar">
            <div id="progInner" style="width: {{ (int) $job->progress }}%">{{ (int) $job->progress }}%</div>
        </div>
        <p class="msg" id="detail">Задача {{ $job->uuid }}</p>

        @if ($job->status === \App\Models\VideoJob::STATUS_FAILED)
            <div class="error">{{ $job->error ?? 'Неизвестная ошибка' }}</div>
            <p style="margin-top:16px"><a href="{{ route('upload.form') }}">← Назад к загрузке</a></p>
        @else
            <div class="stream-box" id="streamBox">
                <div class="stream-title">Потоковая подача распознанных фрагментов (имитация)</div>
                <div id="streamContent"></div>
            </div>
        @endif
    </div>

    @if ($job->status !== \App\Models\VideoJob::STATUS_FAILED)
        <script>
            (function () {
                const statusUrl = @json($statusUrl);
                const streamUrl = @json($streamUrl);
                const resultUrl = @json($resultUrl);
                const progInner = document.getElementById('progInner');
                const statusMsg = document.getElementById('statusMsg');
                const streamBox = document.getElementById('streamBox');
                const streamContent = document.getElementById('streamContent');
                let streamed = false;

                function setProg(pct) {
                    progInner.style.width = pct + '%';
                    progInner.textContent = pct + '%';
                }

                function poll() {
                    fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.json(); })
                        .then(function (data) {
                            if (data.message) statusMsg.textContent = data.message;
                            if (typeof data.progress === 'number') setProg(data.progress);
                            if (data.status === 'failed') {
                                window.location.reload();
                                return;
                            }
                            if (data.status === 'completed' && data.redirect) {
                                if (!streamed) {
                                    streamed = true;
                                    runStreamThenGo(data.redirect);
                                }
                                return;
                            }
                            setTimeout(poll, 1000);
                        })
                        .catch(function () { setTimeout(poll, 2000); });
                }

                function runStreamThenGo(redirect) {
                    streamBox.classList.add('visible');
                    if (!window.EventSource) {
                        window.location.href = redirect;
                        return;
                    }
                    const es = new EventSource(streamUrl);
                    let finished = false;
                    function go() {
                        if (finished) return;
                        finished = true;
                        try { es.close(); } catch (e) { }
                        window.location.href = redirect;
                    }
                    es.onmessage = function (ev) {
                        try {
                            const o = JSON.parse(ev.data);
                            if (o.text) {
                                const line = document.createElement('div');
                                line.textContent = o.text;
                                streamContent.appendChild(line);
                                streamContent.parentElement.scrollTop = streamContent.parentElement.scrollHeight;
                            }
                        } catch (e) { }
                    };
                    es.addEventListener('end', go);
                    es.onerror = function () {
                        go();
                    };
                }

                setProg({{ (int) $job->progress }});
                poll();
            })();
        </script>
    @endif
</body>

</html>

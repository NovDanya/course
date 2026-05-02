<!doctype html>
<html lang="ru">

<head>
    <meta charset="utf-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Загрузка видео — Video Translator</title>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 40px;
            background: #f5f5f5;
            color: #222;
        }

        .container {
            max-width: 560px;
            margin: 0 auto;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 20px;
        }

        h1 {
            font-size: 20px;
            text-align: center;
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 5px;
        }

        input[type=file] {
            width: 100%;
            margin-bottom: 15px;
        }

        .langs {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
        }

        .lang-card {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 10px;
            cursor: pointer;
            display: flex;
            flex-direction: column;
            transition: all 0.2s ease;
            background: #fafafa;
        }

        .lang-card:hover {
            border-color: #4285f4;
            background: #f0f6ff;
        }

        .lang-card input {
            display: none;
        }

        .lang-name {
            font-weight: bold;
        }

        .lang-code {
            font-size: 12px;
            color: #777;
        }

        .lang-card input:checked + .lang-name {
            color: #4285f4;
        }

        .lang-card input:checked ~ .lang-code {
            color: #4285f4;
        }

        .lang-card:has(input:checked) {
            border-color: #4285f4;
            background: #e8f0fe;
        }

        button[type=submit] {
            width: 100%;
            padding: 10px;
            border: none;
            background: #4285f4;
            color: #fff;
            cursor: pointer;
            font-size: 16px;
            border-radius: 4px;
        }

        button[type=submit]:disabled {
            background: #9aa0a6;
            cursor: not-allowed;
        }

        button[type=submit]:hover:not(:disabled) {
            background: #3367d6;
        }

        .note {
            font-size: 14px;
            color: #555;
            margin-top: 10px;
            text-align: center;
        }

        .error {
            color: #c62828;
            font-size: 14px;
            margin-bottom: 10px;
        }

        .progress-wrap {
            margin-top: 14px;
            display: none;
        }

        .progress-wrap.visible {
            display: block;
        }

        .progress-bar {
            height: 22px;
            background: #e8eaed;
            border-radius: 4px;
            overflow: hidden;
        }

        .progress-bar > div {
            height: 100%;
            background: #4285f4;
            width: 0%;
            transition: width 0.15s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            color: #fff;
        }

        .progress-label {
            font-size: 13px;
            color: #444;
            margin-bottom: 6px;
        }
    </style>
</head>

<body>
    <div class="container">
        <h1>Загрузить видео</h1>

        @if ($errors->any())
            <div class="error">
                <ul>
                    @foreach ($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form id="uploadForm" method="POST" action="{{ route('upload.video') }}" enctype="multipart/form-data">
            @csrf
            <label>Языки перевода субтитров (язык речи в видео определяется автоматически):</label>
            <div class="langs">
                @foreach ($languages as $code => $label)
                    <label class="lang-card">
                        <input type="checkbox" name="langs[]" value="{{ $code }}"
                            {{ in_array($code, ['en', 'ru'], true) ? 'checked' : '' }}>
                        <span class="lang-name">{{ $label }}</span>
                        <span class="lang-code">{{ $code }}</span>
                    </label>
                @endforeach
            </div>

            <label>Выберите видеофайл:</label>
            <input type="file" name="video" id="videoInput" accept="video/mp4,video/webm,video/*" required>

            <div class="progress-wrap" id="uploadProgress">
                <div class="progress-label" id="uploadProgressLabel">Загрузка файла на сервер…</div>
                <div class="progress-bar">
                    <div id="uploadProgressInner">0%</div>
                </div>
            </div>

            <button type="submit" id="submitBtn">Начать обработку</button>
        </form>

        <p class="note">Язык аудиодорожки определяется при распознавании (Whisper). Вы выбираете только языки перевода.
            Повторная загрузка того же файла использует кэш: распознанный текст, код языка и готовые переводы.</p>
    </div>

    <script>
        (function () {
            const form = document.getElementById('uploadForm');
            const input = document.getElementById('videoInput');
            const btn = document.getElementById('submitBtn');
            const progWrap = document.getElementById('uploadProgress');
            const progInner = document.getElementById('uploadProgressInner');
            const progLabel = document.getElementById('uploadProgressLabel');
            const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

            form.addEventListener('submit', function (e) {
                const checked = form.querySelectorAll('input[name="langs[]"]:checked');
                if (checked.length === 0) {
                    e.preventDefault();
                    alert('Выберите хотя бы один язык перевода.');
                    return;
                }

                if (!window.FormData || !window.XMLHttpRequest) return;

                e.preventDefault();
                const fd = new FormData(form);

                const xhr = new XMLHttpRequest();
                xhr.open('POST', form.action, true);
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.setRequestHeader('X-CSRF-TOKEN', token);

                progWrap.classList.add('visible');
                progLabel.textContent = 'Загрузка файла на сервер…';
                btn.disabled = true;

                xhr.upload.addEventListener('progress', function (ev) {
                    if (!ev.lengthComputable) return;
                    const pct = Math.round((ev.loaded / ev.total) * 100);
                    progInner.style.width = pct + '%';
                    progInner.textContent = pct + '%';
                });

                xhr.onreadystatechange = function () {
                    if (xhr.readyState !== 4) return;
                    btn.disabled = false;
                    if (xhr.status >= 200 && xhr.status < 300) {
                        try {
                            const data = JSON.parse(xhr.responseText);
                            if (data.redirect) {
                                window.location.href = data.redirect;
                                return;
                            }
                        } catch (err) { }
                    }
                    progWrap.classList.remove('visible');
                    progInner.style.width = '0%';
                    progInner.textContent = '0%';
                    let msg = 'Ошибка загрузки (' + xhr.status + ')';
                    try {
                        const j = JSON.parse(xhr.responseText);
                        if (j.message) msg = j.message;
                        if (j.errors) {
                            const flat = Object.values(j.errors).flat();
                            if (flat.length) msg = flat.join('\n');
                        }
                    } catch (e) { }
                    alert(msg);
                };

                xhr.send(fd);
            });
        })();
    </script>
</body>

</html>

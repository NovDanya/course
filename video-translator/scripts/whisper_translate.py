# -*- coding: utf-8 -*-

from __future__ import annotations

import argparse
import json
import sys
import time
from pathlib import Path

import whisper
from deep_translator import GoogleTranslator

sys.stdout.reconfigure(encoding='utf-8')

def whisper_language_to_code(whisper_lang: str | None) -> str | None:
    """Whisper возвращает имя языка (например russian) или код; приводим к ISO-коду для переводчика."""
    if not whisper_lang:
        return None
    w = whisper_lang.strip().lower()
    try:
        from whisper.tokenizer import LANGUAGES, TO_LANGUAGE_CODE

        if w in LANGUAGES:
            return w
        if w in TO_LANGUAGE_CODE:
            return TO_LANGUAGE_CODE[w]
    except Exception:
        pass
    if len(w) == 2:
        return w
    if len(w) == 5 and w[2] == "-":
        return w
    return None


def google_compatible_source(code: str | None) -> str:
    if not code:
        return "auto"
    c = code.lower().replace("_", "-")
    if c in ("zh", "zh-cn"):
        return "zh-CN"
    return c.split("-")[0] if len(c) >= 2 else "auto"


def langs_equivalent_for_translation(source: str | None, target: str) -> bool:
    """Совпадают ли язык дорожки и целевой язык (не вызывать перевод)."""
    if not source:
        return False
    s = google_compatible_source(source).lower()
    t = target.lower().replace("_", "-")
    if s == t:
        return True
    if s in ("zh", "zh-cn") and t in ("zh", "zh-cn"):
        return True
    return s.split("-")[0] == t.split("-")[0]


def format_timestamp_vtt(seconds: float) -> str:
    h = int(seconds // 3600)
    m = int((seconds % 3600) // 60)
    s = int(seconds % 60)
    ms = int((seconds * 1000) % 1000)
    return f"{h:02}:{m:02}:{s:02}.{ms:03}"


def merge_short_segments(
    segments: list[dict],
    min_duration: float = 1.2,
    max_gap: float = 0.45,
    max_merged_chars: int = 140,
) -> list[dict]:
    """Объединяет слишком короткие соседние сегменты для читаемости."""
    if not segments:
        return []
    out: list[dict] = []
    buf = {
        "start": float(segments[0]["start"]),
        "end": float(segments[0]["end"]),
        "text": str(segments[0].get("text", "")).strip(),
    }
    for seg in segments[1:]:
        start = float(seg["start"])
        end = float(seg["end"])
        text = str(seg.get("text", "")).strip()
        dur = buf["end"] - buf["start"]
        gap = start - buf["end"]
        combined = (buf["text"] + " " + text).strip()
        if dur < min_duration and gap <= max_gap and len(combined) <= max_merged_chars:
            buf["end"] = end
            buf["text"] = combined
        else:
            out.append(buf)
            buf = {"start": start, "end": end, "text": text}
    out.append(buf)
    return out


def wrap_subtitle_text(text: str, max_line_length: int = 42, max_lines: int = 2) -> str:
    """Перенос строк для WebVTT (не более max_lines строк)."""
    words = text.split()
    if not words:
        return ""
    lines: list[str] = []
    cur = ""
    for w in words:
        cand = (cur + " " + w).strip() if cur else w
        if len(cand) <= max_line_length:
            cur = cand
        else:
            if cur:
                lines.append(cur)
            if len(lines) >= max_lines:
                return "\n".join(lines)
            cur = w
    if cur and len(lines) < max_lines:
        lines.append(cur)
    return "\n".join(lines[:max_lines])


def create_translated_vtt(
    segments: list[dict],
    target_lang: str,
    source_language_code: str | None = None,
) -> tuple[str, str]:

    src_google = google_compatible_source(source_language_code) if source_language_code else "auto"
    same_lang = langs_equivalent_for_translation(source_language_code, target_lang)

    texts = [str(seg.get("text", "")).strip() for seg in segments]

    if same_lang:
        translated_list = texts
    else:
        try:
            translator = GoogleTranslator(source=src_google, target=target_lang)
            translated_list = translator.translate_batch(texts)
        except Exception:
            translated_list = texts

    vtt_lines = ["WEBVTT", ""]
    translated_full = []

    for segment, translated in zip(segments, translated_list):
        start = format_timestamp_vtt(float(segment["start"]))
        end = format_timestamp_vtt(float(segment["end"]))

        wrapped = wrap_subtitle_text(translated)
        translated_full.append(wrapped.replace("\n", " "))

        vtt_lines.append(f"{start} --> {end} line:90%")
        vtt_lines.append(wrapped)
        vtt_lines.append("")

    return "\n".join(vtt_lines).strip(), " ".join(translated_full)


def cmd_transcribe(args: argparse.Namespace) -> int:
    video_path = Path(args.video_path)
    out_path = Path(args.segments_json_out)
    if not video_path.is_file():
        print(f"Video not found: {video_path}", file=sys.stderr)
        return 1

    n_threads = max(1, int(args.threads))
    try:
        import torch

        torch.set_num_threads(n_threads)
    except Exception:
        pass

    model = whisper.load_model(args.model)
    result = model.transcribe(str(video_path), language=None, task="transcribe")
    raw_segments = result.get("segments") or []
    segments = merge_short_segments(raw_segments)

    raw_lang = result.get("language")
    lang_code = whisper_language_to_code(raw_lang) if raw_lang else None

    payload = {
        "text": (result.get("text") or "").strip(),
        "segments": segments,
        "language": raw_lang,
        "language_code": lang_code,
    }
    out_path.parent.mkdir(parents=True, exist_ok=True)
    out_path.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
    print(
        json.dumps(
            {
                "ok": True,
                "segments_path": str(out_path),
                "language": raw_lang,
                "language_code": lang_code,
            },
            ensure_ascii=False,
        )
    )
    return 0


def cmd_translate(args: argparse.Namespace) -> int:
    seg_path = Path(args.segments_json)
    vtt_out = Path(args.vtt_out)
    if not seg_path.is_file():
        print(f"Segments not found: {seg_path}", file=sys.stderr)
        return 1

    data = json.loads(seg_path.read_text(encoding="utf-8"))
    segments = data.get("segments") or []
    src_code = data.get("language_code") or whisper_language_to_code(data.get("language"))
    vtt_text, translated_text = create_translated_vtt(segments, args.target_lang, src_code)
    vtt_out.parent.mkdir(parents=True, exist_ok=True)
    vtt_out.write_text(vtt_text, encoding="utf-8")

    print(
        json.dumps(
            {
                "translated_text": translated_text,
                "vtt_file": str(vtt_out),
            },
            ensure_ascii=False,
        )
    )
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Whisper + перевод субтитров")
    sub = parser.add_subparsers(dest="command", required=True)

    p_tr = sub.add_parser("transcribe", help="Распознавание и сохранение segments.json")
    p_tr.add_argument("--model", default="small")
    p_tr.add_argument("--threads", type=int, default=4, help="число потоков CPU для PyTorch")
    p_tr.add_argument("video_path")
    p_tr.add_argument("segments_json_out")
    p_tr.set_defaults(func=cmd_transcribe)

    p_tl = sub.add_parser("translate", help="Перевод из segments.json в WebVTT")
    p_tl.add_argument("segments_json")
    p_tl.add_argument("target_lang")
    p_tl.add_argument("vtt_out")
    p_tl.set_defaults(func=cmd_translate)

    args = parser.parse_args()
    return int(args.func(args))


if __name__ == "__main__":
    raise SystemExit(main())

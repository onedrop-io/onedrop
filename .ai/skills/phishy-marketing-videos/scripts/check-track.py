#!/usr/bin/env python3
"""Checks a generated music track by machine (phishy-marketing-videos).

    check-track.py track.mp3 [--intro-words drop] [--intro-seconds 6] [--verses 5:26] [--max-held 0.2]

Separates the vocals with Demucs, then:
  - intro: transcribes the first seconds' vocals with Whisper and looks for --intro-words (any of them);
  - held: the share of voiced moments in the verses whose pitch holds within half a semitone for 150 ms.
    Rap is low (about 0.03-0.19), singing high (0.25+). Calibrate on tracks the owner likes.
Prints one JSON line and exits 0 only when every check asked for passes.

Needs ffmpeg, plus `pip install demucs librosa openai-whisper` (a venv is fine: run this with its python).
"""
import argparse, json, subprocess, sys, tempfile
from pathlib import Path


def vocals(mp3: str, start: float, length: float, work: Path, tag: str) -> Path:
    clip = work / f'{tag}.wav'
    subprocess.run(['ffmpeg', '-v', 'error', '-y', '-ss', str(start), '-t', str(length), '-i', mp3, str(clip)], check=True)
    subprocess.run([sys.executable, '-m', 'demucs', '--two-stems=vocals', '-n', 'htdemucs', '-o', str(work), str(clip)],
                   check=True, capture_output=True)
    return work / 'htdemucs' / tag / 'vocals.wav'


def heard(wav: Path, language: str) -> str:
    import whisper
    return whisper.load_model('small').transcribe(str(wav), language=language)['text'].strip()


def held(wav: Path) -> float:
    import librosa, numpy as np
    y, sr = librosa.load(str(wav), sr=16000)
    f0, voiced, _ = librosa.pyin(y, fmin=70, fmax=800, sr=sr, frame_length=1024, hop_length=160)
    midi = librosa.hz_to_midi(f0)
    window, steady, total = 15, 0, 0
    for i in range(len(midi) - window):
        if voiced[i:i + window].all():
            total += 1
            seg = midi[i:i + window]
            steady += (np.nanmax(seg) - np.nanmin(seg)) < 0.5
    return round(steady / max(total, 1), 3)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument('track')
    parser.add_argument('--intro-words', nargs='*', default=[])
    parser.add_argument('--intro-seconds', type=float, default=6)
    parser.add_argument('--intro-language', default='en')
    parser.add_argument('--verses', default='5:26', help='start:length in seconds')
    parser.add_argument('--max-held', type=float, default=None)
    args = parser.parse_args()

    result, passed = {'track': args.track}, True
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        if args.intro_words:
            text = heard(vocals(args.track, 0, args.intro_seconds, work, 'intro'), args.intro_language)
            ok = any(word.lower() in text.lower() for word in args.intro_words)
            result.update(intro=text, intro_ok=bool(ok))
            passed &= ok
        if args.max_held is not None:
            start, length = (float(n) for n in args.verses.split(':'))
            share = held(vocals(args.track, start, length, work, 'verses'))
            ok = share < args.max_held
            result.update(held=float(share), held_ok=bool(ok))
            passed &= ok
    result['passed'] = bool(passed)
    print(json.dumps(result, ensure_ascii=False))
    return 0 if passed else 1


if __name__ == '__main__':
    sys.exit(main())

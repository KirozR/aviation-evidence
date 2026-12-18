#!/usr/bin/env python3
"""Nemotron ASR Streaming sidecar for Aviation Evidence.

The hosted Nemotron ASR Streaming NIM is exposed by NVIDIA over Riva gRPC
(grpc.nvcf.nvidia.com:443), not over a REST audio endpoint. This script is
invoked by App\\Services\\Research\\NemotronAsrService with:

    python scripts/nemotron_asr_riva.py <audio.wav> [--language en-US]

Environment:
    NVIDIA_ASR_API_KEY      Bearer key (falls back to NVIDIA_API_KEY)
    NEMOTRON_ASR_FUNCTION_ID  NVCF function id (default: English ASR function)
    NEMOTRON_ASR_GRPC_URI    default grpc.nvcf.nvidia.com:443

Output: single JSON object on stdout:
    {"status": "completed"|"error", "transcript": "...",
     "segments": [{"transcript": "...", "is_final": bool}],
     "language": "en-US", "error": null|string}

Input must be WAV (16-bit PCM). Other containers report a clear error so the
caller can preserve the original file and ask for conversion.
"""

import argparse
import json
import os
import sys
import wave


def emit(payload):
    print(json.dumps(payload))
    return 0 if payload.get("status") == "completed" else 1


def main():
    parser = argparse.ArgumentParser(description="Nemotron ASR Streaming (Riva) sidecar")
    parser.add_argument("audio", help="Path to a WAV audio file")
    parser.add_argument("--language", default=os.environ.get("NEMOTRON_ASR_LANGUAGE", "en-US"))
    args = parser.parse_args()

    api_key = (os.environ.get("NVIDIA_ASR_API_KEY") or os.environ.get("NVIDIA_API_KEY") or "").strip()
    if not api_key:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language,
                     "error": "NVIDIA ASR API key not configured (NVIDIA_ASR_API_KEY / NVIDIA_API_KEY)."})

    function_id = (os.environ.get("NEMOTRON_ASR_FUNCTION_ID") or "bb0837de-8c7b-481f-9ec8-ef5663e9c1fa").strip()
    grpc_uri = (os.environ.get("NEMOTRON_ASR_GRPC_URI") or "grpc.nvcf.nvidia.com:443").strip()

    try:
        with wave.open(args.audio, "rb") as wf:
            sample_rate = wf.getframerate()
            channels = wf.getnchannels()
            sample_width = wf.getsampwidth()
            frames = wf.readframes(wf.getnframes())
    except wave.Error as exc:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language,
                     "error": f"Unsupported audio container (WAV required, conversion needed): {exc}"})
    except FileNotFoundError:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language, "error": f"Audio file not found: {args.audio}"})

    if sample_width != 2:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language,
                     "error": f"Unsupported sample width {sample_width} bytes; 16-bit PCM WAV is required."})
    if channels != 1:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language,
                     "error": f"Unsupported channel count {channels}; mono audio is required."})

    try:
        import riva.client
    except ImportError:
        return emit({"status": "error", "transcript": "", "segments": [],
                     "language": args.language,
                     "error": "nvidia-riva-client is not installed. Run: pip install nvidia-riva-client"})

    auth = riva.client.Auth(
        uri=grpc_uri,
        use_ssl=True,
        metadata_args=[
            ["function-id", function_id],
            ["authorization", f"Bearer {api_key}"],
        ],
    )
    asr_service = riva.client.ASRService(auth)

    def chunks(data, size=3200):
        for i in range(0, len(data), size):
            yield data[i:i + size]

    config = riva.client.RecognitionConfig(
        encoding=riva.client.AudioEncoding.LINEAR_PCM,
        sample_rate_hertz=sample_rate,
        language_code=args.language,
        max_alternatives=1,
        enable_automatic_punctuation=True,
        enable_word_time_offsets=True,
    )
    streaming_config = riva.client.StreamingRecognitionConfig(config=config, interim_results=True)

    segments = []
    final_texts = []
    try:
        for response in asr_service.streaming_response_generator(chunks(frames), streaming_config):
            for result in response.results:
                for alt in result.alternatives:
                    text = (alt.transcript or "").strip()
                    if text != "" or result.is_final:
                        segments.append({"transcript": text, "is_final": bool(result.is_final)})
                    if result.is_final and text != "":
                        final_texts.append(text)
    except Exception as exc:  # gRPC errors surface as exceptions from the client
        return emit({"status": "error", "transcript": "", "segments": segments,
                     "language": args.language, "error": f"Riva ASR error: {exc}"})

    transcript = " ".join(final_texts).strip()
    if transcript == "" and segments:
        transcript = " ".join(s["transcript"] for s in segments if s["transcript"]).strip()

    return emit({
        "status": "completed",
        "transcript": transcript,
        "segments": segments,
        "language": args.language,
        "sample_rate_hertz": sample_rate,
        "error": None if transcript else "ASR completed but no speech text was returned.",
    })


if __name__ == "__main__":
    sys.exit(main())

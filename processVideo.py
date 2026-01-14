#!/usr/bin/env python3
import os
import sys
import subprocess
from pathlib import Path
import math

THUMB_INTERVAL = 5
THUMB_WIDTH = 160
THUMB_HEIGHT = 90
SPRITE_COLUMNS = 5
SEGMENT_DURATION = 6


# -----------------------
# FFprobe helpers
# -----------------------
def ffprobe_get(path: Path, field: str) -> str:
    cmd = [
        "ffprobe", "-v", "error",
        "-select_streams", "v:0",
        "-show_entries", f"stream={field}",
        "-of", "csv=p=0",
        str(path)
    ]
    return subprocess.check_output(cmd, text=True).strip()


def ffprobe_duration(path: Path) -> float:
    cmd = [
        "ffprobe", "-v", "error",
        "-show_entries", "format=duration",
        "-of", "csv=p=0",
        str(path)
    ]
    return float(subprocess.check_output(cmd, text=True).strip())


# -----------------------
# Variants
# -----------------------
def encode_variant_if_missing(
    input_file: Path,
    out_file: Path,
    height: int,
    vbitrate: str,
    abitrate: str
):
    if out_file.exists():
        return

    out_file.parent.mkdir(parents=True, exist_ok=True)

    print(f"[ENCODE] {out_file.name} ({height}p)")
    cmd = [
        "ffmpeg", "-y",
        "-i", str(input_file),
        "-c:v", "libx264",
        "-preset", "veryfast",
        "-b:v", vbitrate,
        "-vf", f"scale=-2:{height}",
        "-pix_fmt", "yuv420p",
        "-c:a", "aac",
        "-b:a", abitrate,
        str(out_file)
    ]
    subprocess.run(cmd, check=True)


# -----------------------
# DASH
# -----------------------
def generate_dash_if_missing(variants, outdir: Path):
    manifest = outdir / "manifest.mpd"
    if manifest.exists():
        return

    outdir.mkdir(parents=True, exist_ok=True)

    args, maps = [], []
    for i, v in enumerate(variants):
        args += ["-f", "mp4", "-i", str(v)]
        maps += ["-map", str(i)]

    print("[DASH] Generating manifest")
    cmd = [
        "ffmpeg", *args,
        "-c", "copy",
        *maps,
        "-f", "dash",
        "-use_timeline", "1",
        "-use_template", "1",
        "-init_seg_name", "init-$RepresentationID$.mp4",
        "-media_seg_name", "seg-$RepresentationID$-$Number$.m4s",
        str(manifest)
    ]
    subprocess.run(cmd, check=True)


# -----------------------
# HLS
# -----------------------
def generate_hls_if_missing(variants, outdir: Path):
    master = outdir / "master.m3u8"
    if master.exists():
        return

    outdir.mkdir(parents=True, exist_ok=True)

    inputs, maps = [], []
    for i, v in enumerate(variants):
        inputs += ["-i", str(v)]
        maps += ["-map", str(i)]

    stream_map = " ".join(f"v:{i},a:{i}" for i in range(len(variants)))

    print("[HLS] Generating playlists")
    cmd = [
        "ffmpeg", "-y",
        *inputs,
        *maps,
        "-c", "copy",
        "-f", "hls",
        "-hls_time", str(SEGMENT_DURATION),
        "-hls_playlist_type", "vod",
        "-master_pl_name", "master.m3u8",
        "-var_stream_map", stream_map,
        "-hls_segment_filename", str(outdir / "v%v" / "seg_%03d.ts"),
        str(outdir / "v%v" / "index.m3u8")
    ]
    subprocess.run(cmd, check=True)


# -----------------------
# black.ts (FAST)
# -----------------------
def generate_black_ts_if_missing(variant_mp4: Path, variant_dir: Path):
    out_ts = variant_dir / "black.ts"
    if out_ts.exists():
        return

    variant_dir.mkdir(parents=True, exist_ok=True)

    width = int(ffprobe_get(variant_mp4, "width"))
    height = int(ffprobe_get(variant_mp4, "height"))
    fps = eval(ffprobe_get(variant_mp4, "r_frame_rate"))

    width -= width % 2
    height -= height % 2
    gop = int(fps * SEGMENT_DURATION)

    print(f"[BLACK] {variant_dir.name}")
    cmd = [
        "ffmpeg", "-y",
        # video
        "-f", "lavfi",
        "-i", f"color=c=black:s={width}x{height}:r={fps}",
        # audio (CRITICAL)
        "-f", "lavfi",
        "-i", "anullsrc=channel_layout=stereo:sample_rate=48000",

        "-t", str(SEGMENT_DURATION),

        "-map", "0:v",
        "-map", "1:a",

        "-c:v", "libx264",
        "-profile:v", "high",
        "-pix_fmt", "yuv420p",
        "-g", str(gop),
        "-keyint_min", str(gop),
        "-sc_threshold", "0",
        "-bf", "2",

        "-c:a", "aac",
        "-b:a", "192k",

        "-muxdelay", "0",
        "-muxpreload", "0",

        "-f", "mpegts",
        str(out_ts)
    ]
    subprocess.run(cmd, check=True)



# -----------------------
# Thumbnails
# -----------------------
def generate_thumbnails_if_missing(input_file: Path, outdir: Path, duration: float):
    vtt = outdir / "thumbs.vtt"
    if vtt.exists():
        return

    outdir.mkdir(parents=True, exist_ok=True)

    sprite = outdir / "thumbs.jpg"
    rows = math.ceil(math.ceil(duration / THUMB_INTERVAL) / SPRITE_COLUMNS)

    print("[THUMBS] Generating sprite")
    subprocess.run([
        "ffmpeg", "-y",
        "-i", str(input_file),
        "-vf",
        (
            f"fps=1/{THUMB_INTERVAL},"
            f"scale={THUMB_WIDTH}:{THUMB_HEIGHT}:force_original_aspect_ratio=decrease,"
            f"pad={THUMB_WIDTH}:{THUMB_HEIGHT}:(ow-iw)/2:(oh-ih)/2,"
            f"tile={SPRITE_COLUMNS}x{rows}"
        ),
        "-frames:v", "1",
        str(sprite)
    ], check=True)

    generate_vtt(vtt, duration)


def generate_vtt(vtt_path: Path, duration: float):
    lines = ["WEBVTT\n"]
    t = 0
    col = row = 0

    while t < duration:
        end = min(t + THUMB_INTERVAL, duration)
        x = col * THUMB_WIDTH
        y = row * THUMB_HEIGHT

        lines.append(
            f"{fmt(t)} --> {fmt(end)}\n"
            f"thumbs.jpg#xywh={x},{y},{THUMB_WIDTH},{THUMB_HEIGHT}\n"
        )

        col += 1
        if col == SPRITE_COLUMNS:
            col = 0
            row += 1
        t = end

    vtt_path.write_text("\n".join(lines))


def fmt(sec):
    h = int(sec) // 3600
    m = int(sec) % 3600 // 60
    s = int(sec) % 60
    return f"{h:02}:{m:02}:{s:02}.000"


# -----------------------
# MAIN
# -----------------------
def main(input_path):
    input_file = Path(input_path)
    final_output = input_file.parent / input_file.stem

    duration = ffprobe_duration(input_file)
    height = int(ffprobe_get(input_file, "height"))

    ladder = [
        (2160, "24000k", "192k"),
        (1440, "16000k", "192k"),
        (1080, "12000k", "128k"),
        (720, "6000k", "96k"),
    ]
    ladder = [x for x in ladder if x[0] <= height]

    variants = []
    for i, (h, vb, ab) in enumerate(ladder):
        out = final_output / "variants/h264" / f"v{i}.mp4"
        encode_variant_if_missing(input_file, out, h, vb, ab)
        variants.append(out)

    generate_dash_if_missing(variants, final_output / "dash/h264")
    generate_hls_if_missing(variants, final_output / "hls/h264")

    #for i, v in enumerate(variants):
    #    generate_black_ts_if_missing(v, final_output / "hls/h264" / f"v{i}")

    generate_thumbnails_if_missing(
        input_file,
        final_output / "thumbnails",
        duration
    )

    print("✅ Done")


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print("Usage: process_video.py <input.mp4>")
        sys.exit(1)
    main(sys.argv[1])

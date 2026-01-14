#!/usr/bin/env python3
import time
import subprocess
from pathlib import Path
from watchdog.observers import Observer
from watchdog.events import FileSystemEventHandler

# -----------------------
# Configuration
# -----------------------
WATCH_PATHS = [
    Path("/mnt/storagebox/WarriorSection/Video/"),
  #  Path("/mnt/storagebox/WarriorSection/Video/Paywall")
]

MARKER_FILE = ".processing"
OUTPUT_SUBFOLDERS = ["dash/h264", 
                     #"dash/h265", 
                     "hls/h264", 
                     #"hls/h265", 
                     "variants/h264", 
                     #"variants/h265"
                     ]

PROCESS_SCRIPT = "/app/processVideo.py"

# -----------------------
# Helper functions
# -----------------------
def needs_processing(file_path: Path) -> bool:
    """
    Return True if the video needs processing.
    Processing is needed if any required output is missing.
    """

    base_name = file_path.stem
    target_folder = file_path.parent / base_name
    marker = file_path.parent / f"{base_name}{MARKER_FILE}"

    # If currently processing, skip
    if marker.exists():
        return False

    # Output folder must exist
    if not target_folder.exists():
        print(f"[WATCHER] Missing output folder: {target_folder}")
        return True

    # Required subfolders
    for sub in OUTPUT_SUBFOLDERS:
        sub_path = target_folder / sub
        if not sub_path.exists():
            print(f"[WATCHER] Missing subfolder: {sub_path}")
            return True

    # --- Variants (H.264 only) ---
    variants_dir = target_folder / "variants/h264"
    files = list(variants_dir.glob("v*.mp4"))
    if len(files) == 0:  # simple, works for any number of variants
        print("[WATCHER] no files found in variants folder")
        return True

    # --- Full manifests ---
    if not (target_folder / "hls/h264/master.m3u8").exists():
        print("[WATCHER] Missing HLS master manifest")
        return True

    if not (target_folder / "dash/h264/manifest.mpd").exists():
        print("[WATCHER] Missing DASH manifest")
        return True

    # black segment for each hls variant
    #hls_root = target_folder / "hls" / "h264"
    #hls_variant_folders = list(hls_root.glob("v*"))
    #for variant in hls_variant_folders:
    #    if not (variant / "black.ts").exists():
    #        print(f"[WATCHER] Missing black segment file for: {variant}")
    #        return True

    # --- Preview manifests (20%) ---
    #if not (target_folder / "hls/h264/preview.m3u8").exists():
    #    print("[WATCHER] Missing HLS preview manifest")
    #    return True

    #if not (target_folder / "dash/h264/preview.mpd").exists():
    #    print("[WATCHER] Missing DASH preview manifest")
    #    return True
    
    # --- Thumbnails ---
    thumb_dir = target_folder / "thumbnails"
    if not (thumb_dir / "thumbs.jpg").exists():
        print("[WATCHER] Missing thumbnail sprite")
        return True

    if not (thumb_dir / "thumbs.vtt").exists():
        print("[WATCHER] Missing thumbnail VTT")
        return True

    # Everything looks complete
    return False


def mark_processing(file_path: Path):
    marker = file_path.parent / f"{file_path.stem}{MARKER_FILE}"
    marker.touch()

def unmark_processing(file_path: Path):
    marker = file_path.parent / f"{file_path.stem}{MARKER_FILE}"
    if marker.exists():
        marker.unlink()

def process_file(file_path: Path):
    print(f"[INFO] Starting processing for {file_path}")
    mark_processing(file_path)
    try:
        result = subprocess.run(
            ["python3","-u", PROCESS_SCRIPT, str(file_path)],
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True
        )

        print("\n===== PROCESS SCRIPT STDOUT =====")
        print(result.stdout)

        print("===== PROCESS SCRIPT STDERR =====")
        print(result.stderr)

        if result.returncode != 0:
            print(f"[ERROR] Processing failed for {file_path}")
            #print(result.stderr)
        else:
            print(f"[INFO] Successfully processed {file_path}")
    except Exception as e:
        print(f"[EXCEPTION] {e}")
    finally:
        unmark_processing(file_path)

# -----------------------
# Watchdog Event Handler
# -----------------------
class VideoHandler(FileSystemEventHandler):
    def on_created(self, event):
        if event.is_directory:
            return
        file_path = Path(event.src_path)
        if file_path.suffix.lower() == ".mp4" and needs_processing(file_path):
            process_file(file_path)

# -----------------------
# Scan existing files at startup
# -----------------------
def scan_existing_files():
    for watch_path in WATCH_PATHS:
        for file_path in watch_path.glob("*.mp4"):
            if needs_processing(file_path):
                process_file(file_path)

# -----------------------
# Main
# -----------------------
def main():
    # First, scan existing files for missing outputs
    scan_existing_files()

    # Start watchdog
    observer = Observer()
    handler = VideoHandler()
    for path in WATCH_PATHS:
        observer.schedule(handler, str(path), recursive=False)
    observer.start()
    print("[INFO] Watchdog started. Monitoring for new or incomplete videos...")

    try:
        while True:
            time.sleep(5)
            scan_existing_files()  # <-- rescan for incomplete files
    except KeyboardInterrupt:
        observer.stop()
    observer.join()

if __name__ == "__main__":
    main()

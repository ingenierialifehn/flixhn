#!/usr/bin/env bash
# ==============================================================================
# FlixHN - Reusable MP4 to Local HLS Storage Converter
# Supports:
#   - single (default): Single-bitrate HLS (index.m3u8 + .ts segments)
#   - multi:            Multi-bitrate ABR HLS (master.m3u8 + 1080p/720p/480p)
#
# Usage:
#   ./scripts/convert_to_hls.sh <input.mp4> <output_dir> [single|multi]
# ==============================================================================

set -euo pipefail

if [[ $# -lt 2 ]]; then
    echo "Usage: $0 <input.mp4> <output_dir> [single|multi]" >&2
    exit 1
fi

INPUT_FILE="$1"
OUTPUT_DIR="${2%/}"
MODE="${3:-single}"
HLS_TIME="${HLS_TIME:-6}"
PRESET="${FFMPEG_PRESET:-veryfast}"

if ! command -v ffmpeg >/dev/null 2>&1; then
    echo "[ERROR] ffmpeg is not installed or not found in PATH." >&2
    exit 127
fi

if [[ ! -f "${INPUT_FILE}" ]]; then
    echo "[ERROR] Input MP4 file not found: ${INPUT_FILE}" >&2
    exit 2
fi

mkdir -p "${OUTPUT_DIR}"

has_audio_stream() {
    if ! command -v ffprobe >/dev/null 2>&1; then
        return 0
    fi
    local audio_streams
    audio_streams="$(ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 "${INPUT_FILE}" || true)"
    [[ -n "${audio_streams}" ]]
}

if [[ "${MODE}" == "multi" ]]; then
    echo "[FlixHN HLS] Converting '${INPUT_FILE}' to multi-bitrate HLS -> ${OUTPUT_DIR}/master.m3u8"
    mkdir -p "${OUTPUT_DIR}/v0" "${OUTPUT_DIR}/v1" "${OUTPUT_DIR}/v2"

    FILTER_COMPLEX="[0:v]split=3[v1080][v720][v480];\
[v1080]scale=w=1920:h=1080:force_original_aspect_ratio=decrease:force_divisible_by=2[v1080out];\
[v720]scale=w=1280:h=720:force_original_aspect_ratio=decrease:force_divisible_by=2[v720out];\
[v480]scale=w=854:h=480:force_original_aspect_ratio=decrease:force_divisible_by=2[v480out]"

    if has_audio_stream; then
        ffmpeg -y -hide_banner -loglevel warning \
            -i "${INPUT_FILE}" \
            -filter_complex "${FILTER_COMPLEX}" \
            -map "[v1080out]" -c:v:0 libx264 -preset "${PRESET}" -b:v:0 5000k -maxrate:v:0 5350k -bufsize:v:0 7500k \
            -map "[v720out]"  -c:v:1 libx264 -preset "${PRESET}" -b:v:1 2800k -maxrate:v:1 2996k -bufsize:v:1 4200k \
            -map "[v480out]"  -c:v:2 libx264 -preset "${PRESET}" -b:v:2 1400k -maxrate:v:2 1498k -bufsize:v:2 2100k \
            -g 48 -keyint_min 48 -sc_threshold 0 \
            -map 0:a:0 -c:a:0 aac -b:a:0 192k -ac 2 \
            -map 0:a:0 -c:a:1 aac -b:a:1 128k -ac 2 \
            -map 0:a:0 -c:a:2 aac -b:a:2 96k  -ac 2 \
            -var_stream_map "v:0,a:0,name:v0 v:1,a:1,name:v1 v:2,a:2,name:v2" \
            -f hls \
            -hls_time "${HLS_TIME}" \
            -hls_list_size 0 \
            -hls_flags independent_segments \
            -master_pl_name master.m3u8 \
            -hls_segment_filename "${OUTPUT_DIR}/%v/segment_%05d.ts" \
            "${OUTPUT_DIR}/%v/index.m3u8"
    else
        ffmpeg -y -hide_banner -loglevel warning \
            -i "${INPUT_FILE}" \
            -filter_complex "${FILTER_COMPLEX}" \
            -map "[v1080out]" -c:v:0 libx264 -preset "${PRESET}" -b:v:0 5000k -maxrate:v:0 5350k -bufsize:v:0 7500k \
            -map "[v720out]"  -c:v:1 libx264 -preset "${PRESET}" -b:v:1 2800k -maxrate:v:1 2996k -bufsize:v:1 4200k \
            -map "[v480out]"  -c:v:2 libx264 -preset "${PRESET}" -b:v:2 1400k -maxrate:v:2 1498k -bufsize:v:2 2100k \
            -g 48 -keyint_min 48 -sc_threshold 0 \
            -var_stream_map "v:0,name:v0 v:1,name:v1 v:2,name:v2" \
            -f hls \
            -hls_time "${HLS_TIME}" \
            -hls_list_size 0 \
            -hls_flags independent_segments \
            -master_pl_name master.m3u8 \
            -hls_segment_filename "${OUTPUT_DIR}/%v/segment_%05d.ts" \
            "${OUTPUT_DIR}/%v/index.m3u8"
    fi

    echo "[FlixHN HLS] Multi-bitrate conversion complete: ${OUTPUT_DIR}/master.m3u8"
elif [[ "${MODE}" == "single" ]]; then
    echo "[FlixHN HLS] Converting '${INPUT_FILE}' to single-bitrate HLS -> ${OUTPUT_DIR}/index.m3u8"

    ffmpeg -y -hide_banner -loglevel warning \
        -i "${INPUT_FILE}" \
        -c:v libx264 \
        -c:a aac \
        -hls_time "${HLS_TIME}" \
        -hls_list_size 0 \
        -hls_segment_filename "${OUTPUT_DIR}/segment_%05d.ts" \
        -f hls \
        "${OUTPUT_DIR}/index.m3u8"

    echo "[FlixHN HLS] Conversion complete: ${OUTPUT_DIR}/index.m3u8"
else
    echo "[ERROR] Invalid mode '${MODE}'. Expected 'single' or 'multi'." >&2
    exit 3
fi

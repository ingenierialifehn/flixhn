#!/usr/bin/env bash
# ==============================================================================
# FlixHN - Resilient & Atomic MP4 to Local HLS Storage Converter
#
# Guarantees atomic publication to prevent corrupt/incomplete files in the public
# catalog (/var/www/html/storage/media/):
#   1. Validates input MP4 integrity (ffprobe when available).
#   2. Writes all HLS playlists (.m3u8) and segments (.ts) into an isolated
#      temporary directory first.
#   3. Validates generated playlists (#EXTM3U, #EXT-X-ENDLIST), non-empty .ts
#      segments, and probes a sample segment with ffprobe.
#   4. Stages on the destination filesystem and atomically moves into the final
#      directory ONLY after conversion and validation succeed.
#
# Supports:
#   - single (default): Single-bitrate HLS (index.m3u8 + .ts segments)
#   - multi:            Multi-bitrate ABR HLS (master.m3u8 + 1080p/720p/480p)
#
# Usage:
#   ./scripts/convert_to_hls.sh <input.mp4> <output_dir_or_slug> [single|multi]
# ==============================================================================

set -euo pipefail

if [[ $# -lt 2 ]]; then
    echo "Usage: $0 <input.mp4> <output_dir_or_slug> [single|multi]" >&2
    exit 1
fi

INPUT_FILE="$1"
RAW_OUTPUT="$2"
MODE="${3:-single}"
HLS_TIME="${HLS_TIME:-6}"
PRESET="${FFMPEG_PRESET:-veryfast}"
MEDIA_STORAGE_ROOT="${MEDIA_STORAGE_ROOT:-/var/www/html/storage/media}"
TEMP_BASE_DIR="${HLS_TEMP_BASE_DIR:-${TMPDIR:-/tmp}}"

# Resolve relative slugs under /var/www/html/storage/media/ while preserving absolute paths
RAW_OUTPUT="${RAW_OUTPUT%/}"
if [[ -z "${RAW_OUTPUT}" ]]; then
    echo "[ERROR] Output directory or slug cannot be empty." >&2
    exit 1
fi

if [[ "${RAW_OUTPUT}" == /* ]]; then
    FINAL_OUTPUT_DIR="${RAW_OUTPUT}"
else
    FINAL_OUTPUT_DIR="${MEDIA_STORAGE_ROOT%/}/${RAW_OUTPUT}"
fi

if ! command -v ffmpeg >/dev/null 2>&1; then
    echo "[ERROR] ffmpeg is not installed or not found in PATH." >&2
    exit 127
fi

if [[ ! -f "${INPUT_FILE}" || ! -s "${INPUT_FILE}" ]]; then
    echo "[ERROR] Input MP4 file not found or empty: ${INPUT_FILE}" >&2
    exit 2
fi

if [[ "${MODE}" != "single" && "${MODE}" != "multi" ]]; then
    echo "[ERROR] Invalid mode '${MODE}'. Expected 'single' or 'multi'." >&2
    exit 3
fi

TEMP_HLS_DIR=""
STAGING_DIR=""
BACKUP_DIR=""

cleanup() {
    local exit_code=$?
    if [[ -n "${TEMP_HLS_DIR}" && -d "${TEMP_HLS_DIR}" ]]; then
        rm -rf "${TEMP_HLS_DIR}"
    fi
    if [[ -n "${STAGING_DIR}" && -d "${STAGING_DIR}" ]]; then
        rm -rf "${STAGING_DIR}"
    fi
    if [[ ${exit_code} -ne 0 && -n "${BACKUP_DIR}" && -d "${BACKUP_DIR}" && ! -d "${FINAL_OUTPUT_DIR}" ]]; then
        mv "${BACKUP_DIR}" "${FINAL_OUTPUT_DIR}" 2>/dev/null || true
    fi
}
trap cleanup EXIT INT TERM

validate_input_media() {
    if ! command -v ffprobe >/dev/null 2>&1; then
        return 0
    fi

    local video_streams duration
    video_streams="$(ffprobe -v error -select_streams v:0 -show_entries stream=codec_name -of csv=p=0 "${INPUT_FILE}" || true)"
    if [[ -z "${video_streams}" ]]; then
        echo "[ERROR] Input media failed ffprobe check: no valid video stream in '${INPUT_FILE}'." >&2
        return 1
    fi

    duration="$(ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 "${INPUT_FILE}" || true)"
    if [[ -z "${duration}" || "${duration}" == "N/A" ]]; then
        echo "[ERROR] Input media failed ffprobe check: missing duration in '${INPUT_FILE}'." >&2
        return 1
    fi

    return 0
}

has_audio_stream() {
    if ! command -v ffprobe >/dev/null 2>&1; then
        return 0
    fi
    local audio_streams
    audio_streams="$(ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 "${INPUT_FILE}" || true)"
    [[ -n "${audio_streams}" ]]
}

validate_variant_playlist() {
    local playlist_file="$1"
    local base_dir
    base_dir="$(dirname "${playlist_file}")"

    if [[ ! -f "${playlist_file}" || ! -s "${playlist_file}" ]]; then
        echo "[ERROR] HLS validation failed: missing or empty playlist '${playlist_file}'." >&2
        return 1
    fi

    if ! grep -q '^#EXTM3U' "${playlist_file}"; then
        echo "[ERROR] HLS validation failed: missing #EXTM3U header in '${playlist_file}'." >&2
        return 1
    fi

    if ! grep -q '^#EXT-X-ENDLIST' "${playlist_file}"; then
        echo "[ERROR] HLS validation failed: incomplete playlist (missing #EXT-X-ENDLIST) in '${playlist_file}'." >&2
        return 1
    fi

    local segment_count=0
    local first_segment=""
    local line seg_path
    while IFS= read -r line || [[ -n "${line}" ]]; do
        line="${line%$'\r'}"
        if [[ -z "${line}" || "${line}" == \#* ]]; then
            continue
        fi
        seg_path="${base_dir}/${line}"
        if [[ ! -f "${seg_path}" || ! -s "${seg_path}" ]]; then
            echo "[ERROR] HLS validation failed: missing or empty segment '${seg_path}'." >&2
            return 1
        fi
        if [[ -z "${first_segment}" ]]; then
            first_segment="${seg_path}"
        fi
        segment_count=$((segment_count + 1))
    done < "${playlist_file}"

    if [[ ${segment_count} -lt 1 ]]; then
        echo "[ERROR] HLS validation failed: zero segments referenced in '${playlist_file}'." >&2
        return 1
    fi

    if command -v ffprobe >/dev/null 2>&1 && [[ -n "${first_segment}" ]]; then
        if ! ffprobe -v error -select_streams v:0 -show_entries stream=codec_name -of csv=p=0 "${first_segment}" >/dev/null 2>&1; then
            echo "[ERROR] HLS validation failed: ffprobe rejected segment '${first_segment}'." >&2
            return 1
        fi
    fi

    return 0
}

validate_hls_output() {
    local work_hls_dir="$1"
    local mode="$2"

    if [[ "${mode}" == "multi" ]]; then
        local master="${work_hls_dir}/master.m3u8"
        if [[ ! -f "${master}" || ! -s "${master}" ]]; then
            echo "[ERROR] HLS validation failed: missing or empty master playlist '${master}'." >&2
            return 1
        fi
        if ! grep -q '^#EXTM3U' "${master}" || ! grep -q '^#EXT-X-STREAM-INF' "${master}"; then
            echo "[ERROR] HLS validation failed: malformed master playlist '${master}'." >&2
            return 1
        fi
        for variant in v0 v1 v2; do
            validate_variant_playlist "${work_hls_dir}/${variant}/index.m3u8"
        done
    else
        validate_variant_playlist "${work_hls_dir}/index.m3u8"
    fi

    return 0
}

publish_atomically() {
    local validated_dir="$1"
    local final_dir="$2"
    local parent_dir base_name

    parent_dir="$(dirname "${final_dir}")"
    base_name="$(basename "${final_dir}")"
    mkdir -p "${parent_dir}"

    # Stage inside the same parent filesystem so the final mv is atomic
    STAGING_DIR="${parent_dir}/.${base_name}.staging.$$.${RANDOM}"
    BACKUP_DIR="${parent_dir}/.${base_name}.backup.$$.${RANDOM}"

    mkdir -p "${STAGING_DIR}"
    cp -a "${validated_dir}/." "${STAGING_DIR}/"
    chmod -R a+rX "${STAGING_DIR}" 2>/dev/null || true

    if [[ -e "${final_dir}" ]]; then
        if mv "${final_dir}" "${BACKUP_DIR}" 2>/dev/null; then
            mv "${STAGING_DIR}" "${final_dir}"
            STAGING_DIR=""
            rm -rf "${BACKUP_DIR}"
            BACKUP_DIR=""
        else
            # Fallback if final_dir is a pre-mounted directory that cannot be renamed directly
            echo "[FlixHN HLS] Direct directory swap unavailable for '${final_dir}'; syncing staged files cleanly..."
            rm -rf "${final_dir:?}/"* 2>/dev/null || true
            cp -a "${STAGING_DIR}/." "${final_dir}/"
            rm -rf "${STAGING_DIR}"
            STAGING_DIR=""
            BACKUP_DIR=""
        fi
    else
        mv "${STAGING_DIR}" "${final_dir}"
        STAGING_DIR=""
        BACKUP_DIR=""
    fi
}

# 1. Validate source MP4 before starting conversion
validate_input_media

# 2. Create isolated temporary directory for HLS generation
mkdir -p "${TEMP_BASE_DIR}"
TEMP_HLS_DIR="$(mktemp -d "${TEMP_BASE_DIR%/}/flixhn_hls_XXXXXX")"

if [[ "${MODE}" == "multi" ]]; then
    echo "[FlixHN HLS] Converting '${INPUT_FILE}' to multi-bitrate HLS in temp dir '${TEMP_HLS_DIR}'"
    mkdir -p "${TEMP_HLS_DIR}/v0" "${TEMP_HLS_DIR}/v1" "${TEMP_HLS_DIR}/v2"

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
            -hls_segment_filename "${TEMP_HLS_DIR}/%v/segment_%05d.ts" \
            "${TEMP_HLS_DIR}/%v/index.m3u8"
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
            -hls_segment_filename "${TEMP_HLS_DIR}/%v/segment_%05d.ts" \
            "${TEMP_HLS_DIR}/%v/index.m3u8"
    fi
else
    echo "[FlixHN HLS] Converting '${INPUT_FILE}' to single-bitrate HLS in temp dir '${TEMP_HLS_DIR}'"

    ffmpeg -y -hide_banner -loglevel warning \
        -i "${INPUT_FILE}" \
        -c:v libx264 \
        -preset "${PRESET}" \
        -c:a aac \
        -b:a 128k \
        -hls_time "${HLS_TIME}" \
        -hls_list_size 0 \
        -hls_flags independent_segments \
        -hls_segment_filename "${TEMP_HLS_DIR}/segment_%05d.ts" \
        -f hls \
        "${TEMP_HLS_DIR}/index.m3u8"
fi

# 3. Validate temporary HLS output completely before touching final storage
echo "[FlixHN HLS] Validating generated HLS manifests and segments..."
validate_hls_output "${TEMP_HLS_DIR}" "${MODE}"

# 4. Atomically move validated HLS files into final directory (/var/www/html/storage/media/...)
echo "[FlixHN HLS] Publishing validated HLS output atomically -> ${FINAL_OUTPUT_DIR}"
publish_atomically "${TEMP_HLS_DIR}" "${FINAL_OUTPUT_DIR}"

if [[ "${MODE}" == "multi" ]]; then
    echo "[FlixHN HLS] Multi-bitrate conversion validated & published: ${FINAL_OUTPUT_DIR}/master.m3u8"
else
    echo "[FlixHN HLS] Conversion validated & published: ${FINAL_OUTPUT_DIR}/index.m3u8"
fi

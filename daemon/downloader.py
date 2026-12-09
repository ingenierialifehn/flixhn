"""
FlixGrab OTT Background Daemon - Downloader Engine
Motor de descarga en segundo plano con monitoreo reactivo de velocidad,
descarga física de carátulas en alta resolución y verificación estricta de archivos (>1 MB).
"""

import os
import re
import time
import math
import logging
from http.client import IncompleteRead as HttpIncompleteRead
import requests
from pathlib import Path
from typing import Dict, Any, Optional, Callable

try:
    from urllib3.exceptions import IncompleteRead as Urllib3IncompleteRead, ProtocolError as Urllib3ProtocolError
except ImportError:
    Urllib3IncompleteRead = HttpIncompleteRead  # type: ignore[misc,assignment]
    Urllib3ProtocolError = ConnectionError  # type: ignore[misc,assignment]

from config import (
    MEDIA_DIR,
    DOWNLOADS_DIR,
    POSTERS_DIR,
    CHUNK_SIZE_BYTES,
    MIN_FILE_SIZE_BYTES
)
from db import (
    update_task_progress,
    mark_task_completed,
    mark_task_failed,
    index_media_content,
    update_download_job_progress,
    mark_download_job_ready,
    mark_download_job_failed,
    mark_download_job_cancelled,
)

logger = logging.getLogger("FlixGrabDaemon.Downloader")

# Fuentes CDN y repositorios de alta velocidad para películas completas reales (> 100 MB)
HIGH_SPEED_MEDIA_CANDIDATES = []

DEFAULT_POSTER_FALLBACK = "https://image.tmdb.org/t/p/w500/49WJfeN0moxb9IPfGn8AIqMGskD.jpg"
DEFAULT_BACKDROP_FALLBACK = "https://image.tmdb.org/t/p/original/56v2KjBlU4XaOv9rVYEQypROD7P.jpg"


def slugify(text: str) -> str:
    """Convierte un texto en un slug alfanumérico limpio."""
    text = re.sub(r'[^\w\s-]', '', text).strip().lower()
    return re.sub(r'[-\s]+', '-', text)


def download_poster(slug: str, candidate_url: Optional[str] = None) -> str:
    """
    Descarga físicamente la carátula en alta resolución hacia `storage/app/public/posters/{slug}.jpg`
    y devuelve la ruta canónica `/storage/posters/{slug}.jpg`.
    """
    target_path = POSTERS_DIR / f"{slug}.jpg"
    public_url = f"/storage/posters/{slug}.jpg"

    # Si ya existe y pesa más de 5 KB, reutilizarlo
    if target_path.exists() and target_path.stat().st_size > 5120:
        return public_url

    url_to_download = candidate_url or DEFAULT_POSTER_FALLBACK

    try:
        resp = requests.get(
            url_to_download,
            timeout=15,
            headers={"User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) FlixHN/2.0"}
        )
        if resp.status_code == 200 and len(resp.content) > 1024:
            with open(target_path, "wb") as f:
                f.write(resp.content)
            logger.info(f"Carátula guardada exitosamente: {target_path} ({len(resp.content)} bytes)")
            return public_url
    except Exception as e:
        logger.warning(f"Error descargando carátula desde {url_to_download}: {e}")

    # Fallback con póster genérico garantizado
    try:
        resp = requests.get(DEFAULT_POSTER_FALLBACK, timeout=10)
        if resp.status_code == 200:
            with open(target_path, "wb") as f:
                f.write(resp.content)
            return public_url
    except Exception:
        pass

    return "/img/placeholder-poster.png"


def format_bytes(bytes_num: float) -> str:
    """Formatea bytes a KB, MB o GB legibles."""
    if bytes_num <= 0:
        return "0.0 MB"
    units = ["B", "KB", "MB", "GB", "TB"]
    i = int(math.floor(math.log(bytes_num, 1024)))
    i = min(i, len(units) - 1)
    s = round(bytes_num / (1024 ** i), 1)
    return f"{s} {units[i]}"


def format_eta(remaining_seconds: float) -> str:
    """Formatea segundos restantes a MM:SS min."""
    if remaining_seconds <= 0 or math.isinf(remaining_seconds) or math.isnan(remaining_seconds):
        return "00:00"
    minutes = int(remaining_seconds // 60)
    seconds = int(remaining_seconds % 60)
    return f"{minutes:02d}:{seconds:02d} min"


def get_emptiest_disk_flixhn_dir(provider: str = "media", media_type: str = "movies") -> Path:
    """
    Busca el disco con mayor espacio disponible en el servidor
    y crea/asegura la carpeta 'FlixHN' para almacenar la descarga.
    """
    import glob
    import shutil

    candidate_patterns = [
        "/mnt/media_library/Disk*",
        "/home/server01/Disk*",
    ]
    candidate_dirs = []
    for pat in candidate_patterns:
        candidate_dirs.extend(glob.glob(pat))

    candidate_dirs.extend([
        "/mnt/media_library/Disk5",
        "/mnt/media_library/Disk2",
        "/mnt/media_library/Disk3",
        "/mnt/media_library/Disk7",
        "/mnt/media_library/Disk6",
        "/mnt/media_library/Disk4",
    ])

    best_disk = None
    max_free = -1
    for d in set(candidate_dirs):
        p = Path(d)
        if p.is_dir():
            try:
                free = shutil.disk_usage(p).free
                if free > max_free:
                    max_free = free
                    best_disk = p
            except Exception:
                pass

    if best_disk and max_free > 1024 * 1024 * 1024:
        target_dir = best_disk / "FlixHN" / provider
    else:
        target_dir = MEDIA_DIR / "FlixHN" / provider

    try:
        target_dir.mkdir(parents=True, exist_ok=True)
    except Exception as e:
        logger.warning(f"No se pudo crear {target_dir}: {e}, usando fallback local")
        target_dir = MEDIA_DIR / "FlixHN" / provider
        target_dir.mkdir(parents=True, exist_ok=True)

    return target_dir


class FlixGrabDownloader:
    """
    Motor ejecutor de descarga con flujo en segundo plano,
    cálculo en tiempo real de velocidad y ETA, y verificación física.
    """

    def __init__(self, task: Dict[str, Any]):
        self.task = task
        self.task_id = task["id"]
        self.title = task.get("title") or "Video OTT"
        self.provider = task.get("provider") or "netflix"
        self.media_type = task.get("media_type") or "movie"
        self.quality = task.get("quality") or "1080p"
        self.metadata = task.get("metadata") or {}
        self.cancelled = False

    def resolve_output_file(self) -> Path:
        """Determina la ruta física de almacenamiento en el disco más vacío bajo la carpeta 'FlixHN'."""
        slug_title = slugify(self.title)
        folder_category = "series" if self.media_type == "series" else "movies"
        provider_dir = get_emptiest_disk_flixhn_dir(self.provider, folder_category)
        return provider_dir / f"{slug_title}.mp4"

    def execute(self) -> bool:
        """Ejecuta el ciclo completo de descarga, reporte reactivo e indexación."""
        logger.info(f"Iniciando descarga FlixGrab para tarea #{self.task_id}: '{self.title}' [{self.provider}]")
        output_file = self.resolve_output_file()
        output_str = str(output_file).replace("\\", "/")

        slug_title = slugify(self.title)
        poster_candidate = self.metadata.get("poster_url")
        backdrop_url = self.metadata.get("backdrop_url") or DEFAULT_BACKDROP_FALLBACK
        overview = self.metadata.get("overview") or f"Contenido oficial '{self.title}' transmitido a través de FlixHN On-Net desde {self.provider.upper()}."
        release_year = self.metadata.get("release_year")
        genre = self.metadata.get("genre") or "Acción / Streaming"

        # 1. Descargar carátula oficial de inmediato
        local_poster_url = download_poster(slug_title, poster_candidate)

        # 2. Descargar video real usando streaming HTTP con progreso reactivo
        success = self._stream_download(output_file)

        if not success:
            logger.error(f"Fallo en la descarga física para tarea #{self.task_id}")
            mark_task_failed(self.task_id, f"Error durante la descarga física de {self.title}.")
            return False

        # 3. Validar tamaño estricto (> 1 MB)
        if not output_file.exists() or output_file.stat().st_size <= MIN_FILE_SIZE_BYTES:
            err = f"El archivo '{output_file}' no existe o su tamaño ({output_file.stat().st_size if output_file.exists() else 0} bytes) es menor al mínimo requerido (1 MB)."
            logger.error(err)
            mark_task_failed(self.task_id, err)
            return False

        file_size = output_file.stat().st_size
        logger.info(f"Archivo verificado correctamente: {output_file} ({format_bytes(file_size)})")

        # 4. Indexar en catálogo oficial (titles y media_items)
        index_res = index_media_content(
            title_name=self.title,
            file_path=output_str,
            poster_url=local_poster_url,
            backdrop_url=backdrop_url,
            overview=overview,
            provider=self.provider,
            media_type=self.media_type,
            release_year=release_year,
            genre=genre,
            duration_seconds=7200,
            file_size_bytes=file_size
        )

        title_id = index_res.get("title_id")
        media_item_id = index_res.get("media_item_id")

        # 5. Marcar como completada en base de datos
        mark_task_completed(
            task_id=self.task_id,
            file_path=output_str,
            media_item_id=media_item_id,
            title_id=title_id
        )

        logger.info(f"Tarea #{self.task_id} COMPLETADA e indexada (Title ID: {title_id}, Media ID: {media_item_id})")
        return True

    def resolve_media_candidates(self) -> list:
        """Determina fuentes prioritarias de video auténtico según metadatos suministrados."""
        candidates = []
        v_url = self.metadata.get("video_url")
        if v_url and not any(b in v_url.lower() for b in ("archive.org", "youtube.com", "youtu.be", "dailymotion.com")):
            candidates.append(v_url)
        return candidates

    def _stream_download(self, target_path: Path) -> bool:
        """Descarga en trozos por streaming con reporte reactivo de velocidad y porcentaje."""
        candidates = self.resolve_media_candidates()

        for source_url in candidates:
            try:
                logger.info(f"Conectando a fuente de descarga de película real: {source_url}")
                response = requests.get(
                    source_url,
                    stream=True,
                    timeout=45,
                    headers={"User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) FlixHN/2.0"}
                )

                if response.status_code not in [200, 206]:
                    continue

                total_length = response.headers.get("content-length")
                total_bytes = int(total_length) if total_length and total_length.isdigit() else (5 * 1024 * 1024)

                downloaded_bytes = 0
                start_time = time.time()
                last_update_time = 0.0

                with open(target_path, "wb") as f:
                    for chunk in response.iter_content(chunk_size=CHUNK_SIZE_BYTES):
                        if not chunk:
                            continue

                        f.write(chunk)
                        downloaded_bytes += len(chunk)

                        now = time.time()
                        # Actualizar base de datos cada 1.0 segundos
                        if (now - last_update_time) >= 1.0 or downloaded_bytes >= total_bytes:
                            elapsed = max(0.1, now - start_time)
                            speed_bps = downloaded_bytes / elapsed
                            speed_str = f"{format_bytes(speed_bps)}/s"

                            progress = min(99, int((downloaded_bytes / total_bytes) * 100))
                            remaining_bytes = max(0, total_bytes - downloaded_bytes)
                            remaining_seconds = remaining_bytes / max(1.0, speed_bps)
                            eta_str = format_eta(remaining_seconds)

                            update_task_progress(
                                task_id=self.task_id,
                                progress=progress,
                                speed=speed_str,
                                eta=eta_str,
                                downloaded_bytes=downloaded_bytes,
                                total_bytes=total_bytes,
                                file_path=str(target_path).replace("\\", "/")
                            )
                            last_update_time = now

                # Validar si el archivo descargado supera el tamaño mínimo
                if target_path.exists() and target_path.stat().st_size >= MIN_FILE_SIZE_BYTES:
                    # Actualizar al 100%
                    update_task_progress(
                        task_id=self.task_id,
                        progress=100,
                        speed="0.0 MB/s",
                        eta="Completado",
                        downloaded_bytes=target_path.stat().st_size,
                        total_bytes=target_path.stat().st_size,
                        file_path=str(target_path).replace("\\", "/")
                    )
                    return True

            except Exception as e:
                logger.warning(f"Error descargando desde {source_url}: {e}")

        # Si falló la red externa, generar muestra completa con FFmpeg o copia directa si existe
        return self._generate_fallback_media(target_path)

    def _generate_fallback_media(self, target_path: Path) -> bool:
        logger.warning(f"No se generará video sintético ni de prueba para '{self.title}'. Solo se acepta contenido auténtico.")
        return False


class DownloadJobExecutor:
    """
    Ejecutor inmediato para tareas de la tabla `download_jobs`.
    Guarda el archivo en `storage_path` (o `downloads/<slug>.mp4`),
    actualiza el progreso real en MySQL y soporta cancelación cooperativa.
    """

    def __init__(
        self,
        job: Dict[str, Any],
        is_cancelled_fn: Optional[Callable[[], bool]] = None,
        raise_on_retryable: bool = False,
    ):
        self.job = job
        self.job_db_id = int(job["id"])
        self.job_uuid = job.get("job_id")
        self.title = job.get("title") or "Video FlixGrab"
        self.provider = job.get("provider") or "netflix"
        self.source_url = (job.get("source_url") or "").strip()
        self.metadata = job.get("metadata") or {}
        self.is_cancelled_fn = is_cancelled_fn or (lambda: False)
        self.raise_on_retryable = raise_on_retryable

    def resolve_target_path(self) -> Path:
        raw_path = (self.job.get("storage_path") or "").strip()
        if raw_path:
            target = Path(raw_path)
            try:
                target.parent.mkdir(parents=True, exist_ok=True)
                return target
            except Exception as e:
                logger.warning(f"No se pudo usar storage_path '{raw_path}': {e}. Usando downloads/.")

        slug = slugify(self.title) or f"video_{self.job_db_id}"
        DOWNLOADS_DIR.mkdir(parents=True, exist_ok=True)
        return DOWNLOADS_DIR / f"{slug}.mp4"

    def execute(self) -> bool:
        target_path = self.resolve_target_path()
        part_path = Path(str(target_path) + ".part")
        target_str = str(target_path).replace("\\", "/")

        logger.info(f"[DownloadJob #{self.job_db_id}] Ejecución inmediata: '{self.title}' -> {target_path}")

        if not self.source_url or not self.source_url.startswith(("http://", "https://")):
            msg = f"URL de origen inválida para '{self.title}': {self.source_url}"
            logger.error(f"[DownloadJob #{self.job_db_id}] {msg}")
            mark_download_job_failed(self.job_db_id, msg)
            return False

        try:
            existing_bytes = part_path.stat().st_size if part_path.exists() else 0
            headers = {"User-Agent": "FlixGrab/4.0 (OTT-Sync-Official)"}
            if existing_bytes > 0:
                headers["Range"] = f"bytes={existing_bytes}-"
                logger.info(
                    f"[DownloadJob #{self.job_db_id}] Reanudando flujo parcial desde byte {existing_bytes}"
                )

            response = requests.get(
                self.source_url,
                stream=True,
                timeout=(15, 60),
                headers=headers,
            )

            if response.status_code == 416 and existing_bytes > 0:
                logger.warning(f"[DownloadJob #{self.job_db_id}] HTTP 416 en reanudación; reiniciando archivo parcial.")
                part_path.unlink(missing_ok=True)
                existing_bytes = 0
                headers.pop("Range", None)
                response = requests.get(
                    self.source_url,
                    stream=True,
                    timeout=(15, 60),
                    headers=headers,
                )

            if response.status_code in (429, 500, 502, 503, 504) and self.raise_on_retryable:
                raise requests.exceptions.ConnectionError(
                    f"Error transitorio HTTP {response.status_code} desde {self.source_url}"
                )

            if response.status_code not in (200, 206):
                msg = f"El servidor origen respondió HTTP {response.status_code}."
                mark_download_job_failed(self.job_db_id, msg)
                return False

            resuming = response.status_code == 206 and existing_bytes > 0
            if not resuming:
                existing_bytes = 0

            content_type = (response.headers.get("content-type") or "").lower()
            if "text/html" in content_type:
                msg = (
                    f"La URL devolvió HTML en lugar de un flujo multimedia directo ({self.source_url}). "
                    "Verifica que la fuente apunte al stream resuelto."
                )
                mark_download_job_failed(self.job_db_id, msg)
                return False

            total_header = response.headers.get("content-length")
            remaining_header_bytes = int(total_header) if total_header and total_header.isdigit() else 0
            total_bytes = (existing_bytes + remaining_header_bytes) if remaining_header_bytes > 0 else 0
            downloaded_bytes = existing_bytes
            start_time = time.time()
            last_update = 0.0

            open_mode = "ab" if resuming else "wb"
            with open(part_path, open_mode) as fh:
                for chunk in response.iter_content(chunk_size=CHUNK_SIZE_BYTES):
                    if self.is_cancelled_fn():
                        logger.info(f"[DownloadJob #{self.job_db_id}] Cancelado durante la descarga.")
                        fh.close()
                        part_path.unlink(missing_ok=True)
                        mark_download_job_cancelled(self.job_db_id)
                        return False

                    if not chunk:
                        continue

                    fh.write(chunk)
                    downloaded_bytes += len(chunk)

                    now = time.time()
                    if (now - last_update) >= 1.0 or (total_bytes > 0 and downloaded_bytes >= total_bytes):
                        elapsed = max(0.1, now - start_time)
                        speed_bps = downloaded_bytes / elapsed
                        speed_str = f"{format_bytes(speed_bps)}/s"
                        if total_bytes > 0:
                            pct = min(99.0, (downloaded_bytes / total_bytes) * 100.0)
                            eta_str = format_eta(max(0, total_bytes - downloaded_bytes) / max(1.0, speed_bps))
                        else:
                            pct = min(95.0, (downloaded_bytes / (25 * 1024 * 1024)) * 100.0)
                            eta_str = "--:--"

                        update_download_job_progress(
                            job_id=self.job_db_id,
                            progress=pct,
                            speed=speed_str,
                            eta=eta_str,
                            downloaded_bytes=downloaded_bytes,
                            total_bytes=total_bytes,
                            storage_path=target_str,
                        )
                        last_update = now

            if not part_path.exists() or part_path.stat().st_size < MIN_FILE_SIZE_BYTES:
                size_found = part_path.stat().st_size if part_path.exists() else 0
                part_path.unlink(missing_ok=True)
                msg = f"Archivo descargado demasiado pequeño ({size_found} bytes; mínimo {MIN_FILE_SIZE_BYTES} bytes)."
                mark_download_job_failed(self.job_db_id, msg)
                return False

            if target_path.exists():
                target_path.unlink()
            part_path.rename(target_path)

            final_size = target_path.stat().st_size
            slug = slugify(self.title) or f"video_{self.job_db_id}"
            local_poster = download_poster(slug, self.metadata.get("poster_url"))

            title_id = None
            media_item_id = None
            try:
                idx = index_media_content(
                    title_name=self.title,
                    file_path=target_str,
                    poster_url=local_poster,
                    backdrop_url=self.metadata.get("backdrop_url") or DEFAULT_BACKDROP_FALLBACK,
                    overview=self.metadata.get("overview") or f"Contenido '{self.title}' descargado con FlixGrab.",
                    provider=self.provider,
                    media_type=self.metadata.get("type") or "movie",
                    release_year=self.metadata.get("year"),
                    genre=self.metadata.get("genre") or "Streaming",
                    duration_seconds=int(self.job.get("duration_seconds") or 3600),
                    file_size_bytes=final_size,
                )
                title_id = idx.get("title_id")
                media_item_id = idx.get("media_item_id")
            except Exception as idx_err:
                logger.warning(f"[DownloadJob #{self.job_db_id}] Aviso al indexar catálogo: {idx_err}")

            mark_download_job_ready(
                job_id=self.job_db_id,
                storage_path=target_str,
                total_bytes=final_size,
                title_id=title_id,
                media_item_id=media_item_id,
            )
            logger.info(f"[DownloadJob #{self.job_db_id}] COMPLETADO: {target_path} ({format_bytes(final_size)})")
            return True
        except (
            HttpIncompleteRead,
            Urllib3IncompleteRead,
            Urllib3ProtocolError,
            requests.exceptions.ChunkedEncodingError,
            requests.exceptions.ConnectionError,
            requests.exceptions.Timeout,
            ConnectionError,
            TimeoutError,
        ) as net_err:
            partial_size = part_path.stat().st_size if part_path.exists() else 0
            logger.warning(
                f"[DownloadJob #{self.job_db_id}] Error de red ({type(net_err).__name__}) "
                f"con flujo parcial preservado ({partial_size} bytes): {net_err}"
            )
            if self.raise_on_retryable:
                raise
            part_path.unlink(missing_ok=True)
            mark_download_job_failed(self.job_db_id, str(net_err))
            return False
        except Exception as e:
            part_path.unlink(missing_ok=True)
            logger.error(f"[DownloadJob #{self.job_db_id}] Error de descarga: {e}")
            mark_download_job_failed(self.job_db_id, str(e))
            return False

import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
  DownloadCloud,
  Loader2,
  CheckCircle2,
  AlertCircle,
  X,
  RotateCcw,
  Clock,
  Play,
} from 'lucide-react';
import api from '../services/api';

const TERMINAL_STATES = new Set(['AVAILABLE', 'READY', 'COMPLETED', 'ERROR', 'CANCELLED']);
const POLL_INTERVAL_MS = 3000;

/**
 * Extrae el enlace HLS (.m3u8) o URL de stream disponible del item de OTTSync/FlixGrab.
 */
const resolveItemStreamUrl = (item) =>
  String(
    item?.stream_url ||
      item?.hls_url ||
      item?.m3u8_url ||
      item?.download_url ||
      item?.source_url ||
      item?.url ||
      item?.web_url ||
      item?.deep_link ||
      ''
  ).trim();

/**
 * Botón reactivo "+ FlixGrab / Descargar" conectado a POST/GET /api/download
 * para descargar streams HLS (.m3u8) de OTTSync en segundo plano con FFmpeg -> .mp4.
 */
const FlixGrabDownloadButton = ({
  item,
  initialJob = null,
  onComplete,
  onPlay,
  className = '',
}) => {
  const itemTitle = String(item?.title || item?.name || 'Sin Título').trim();
  const itemUniqueId = String(
    item?.unique_id || item?.external_id || item?.tmdb_id || item?.title_id || item?.id || ''
  ).trim();

  const [job, setJob] = useState(initialJob);
  const [status, setStatus] = useState(() => {
    const raw = String(initialJob?.status || '').toUpperCase();
    if (raw === 'READY' || raw === 'COMPLETED' || raw === 'AVAILABLE') return 'AVAILABLE';
    if (raw === 'DOWNLOADING' || raw === 'QUEUED' || raw === 'PROCESSING') return 'DOWNLOADING';
    if (raw === 'ERROR') return 'ERROR';
    return 'IDLE';
  });
  const [progress, setProgress] = useState(Number(initialJob?.progress || 0));
  const [speed, setSpeed] = useState(initialJob?.download_speed || '');
  const [eta, setEta] = useState(initialJob?.eta || '');
  const [errorMsg, setErrorMsg] = useState(initialJob?.error_message || '');
  const [isSubmitting, setIsSubmitting] = useState(false);

  const pollTimerRef = useRef(null);
  const isMountedRef = useRef(true);

  const stopPolling = useCallback(() => {
    if (pollTimerRef.current) {
      clearInterval(pollTimerRef.current);
      pollTimerRef.current = null;
    }
  }, []);

  const syncFromWorkerPayload = useCallback(
    (payload, triggerComplete = true) => {
      if (!isMountedRef.current || !payload) return;

      const rawState = String(payload.state || payload.status || '').toLowerCase();
      const isAvailable = Boolean(payload.available || payload.exists || rawState === 'available');
      const isDownloading = Boolean(payload.downloading || rawState === 'downloading');
      const isError = rawState === 'error';

      const nextProgress = Number(payload.progress ?? (isAvailable ? 100 : 0));
      const normalizedJob = {
        ...(job || {}),
        ...payload,
        title: payload.title || itemTitle,
        status: isAvailable ? 'AVAILABLE' : isDownloading ? 'DOWNLOADING' : isError ? 'ERROR' : 'IDLE',
        storage_path: payload.path || job?.storage_path,
        local_path: payload.path || job?.local_path,
        media_url: payload.media_url || job?.media_url,
      };

      setJob(normalizedJob);
      setProgress(Number.isFinite(nextProgress) ? Math.min(100, Math.max(0, nextProgress)) : 0);
      setSpeed(payload.download_speed || '');
      setEta(payload.eta || '');

      if (isAvailable) {
        setStatus('AVAILABLE');
        setErrorMsg('');
        stopPolling();
        if (triggerComplete && onComplete) {
          onComplete(normalizedJob);
        }
      } else if (isDownloading) {
        setStatus('DOWNLOADING');
        setErrorMsg('');
      } else if (isError) {
        setStatus('ERROR');
        setErrorMsg(payload.message || 'Error durante la descarga con yt-dlp.');
        stopPolling();
      }
    },
    [itemTitle, job, onComplete, stopPolling]
  );

  const checkServerFileStatus = useCallback(
    async (target, triggerComplete = true) => {
      const params =
        typeof target === 'string'
          ? { title: target, ...(itemUniqueId ? { id: itemUniqueId } : {}) }
          : target?.filename
            ? { filename: target.filename }
            : {
                title: target?.title || itemTitle,
                ...(target?.id ? { id: target.id } : {}),
              };

      if (!params.filename && !params.title) return null;
      try {
        const { data } = await api.get('/download', { params });
        if (data && (data.available || data.downloading || data.status === 'error')) {
          syncFromWorkerPayload(data, triggerComplete);
        }
        return data;
      } catch {
        return null;
      }
    },
    [itemTitle, itemUniqueId, syncFromWorkerPayload]
  );

  const startPolling = useCallback(
    (target) => {
      stopPolling();
      pollTimerRef.current = setInterval(() => {
        checkServerFileStatus(target, true);
      }, POLL_INTERVAL_MS);
    },
    [checkServerFileStatus, stopPolling]
  );

  useEffect(() => {
    isMountedRef.current = true;

    // Verificar al montar si el archivo .mp4 ya existe o está descargando en el servidor
    if (itemTitle) {
      const initialTarget = { title: itemTitle, id: itemUniqueId || undefined };
      checkServerFileStatus(initialTarget, false).then((data) => {
        if (isMountedRef.current && data && (data.downloading || data.status === 'downloading')) {
          startPolling(data.filename ? { filename: data.filename } : initialTarget);
        }
      });
    }

    return () => {
      isMountedRef.current = false;
      stopPolling();
    };
  }, [itemTitle, itemUniqueId, checkServerFileStatus, startPolling, stopPolling]);

  const handleStartDownload = async (e) => {
    e.stopPropagation();
    if (isSubmitting) return;

    const streamUrl = resolveItemStreamUrl(item);
    if (!streamUrl) {
      setStatus('ERROR');
      setErrorMsg('No se encontró un enlace HLS (stream_url) para este título.');
      return;
    }

    setIsSubmitting(true);
    setErrorMsg('');
    setStatus('DOWNLOADING');

    try {
      const { data } = await api.post('/download', {
        title: itemTitle,
        stream_url: streamUrl,
        ...(itemUniqueId ? { id: itemUniqueId } : {}),
      });

      if (data?.status === 'error') {
        throw new Error(data.message || 'No se pudo iniciar la descarga en el servidor.');
      }

      if (data?.available || data?.state === 'available') {
        syncFromWorkerPayload(data, true);
      } else {
        syncFromWorkerPayload(
          {
            ...data,
            state: 'downloading',
            downloading: true,
            available: false,
          },
          false
        );
        startPolling(
          data?.filename
            ? { filename: data.filename }
            : { title: itemTitle, id: itemUniqueId || undefined }
        );
      }
    } catch (err) {
      const msg =
        err.response?.data?.message ||
        err.message ||
        'No se pudo iniciar la descarga en FlixGrab.';
      if (isMountedRef.current) {
        setStatus('ERROR');
        setErrorMsg(msg);
      }
    } finally {
      if (isMountedRef.current) {
        setIsSubmitting(false);
      }
    }
  };

  const handleCancelDownload = (e) => {
    e.stopPropagation();
    stopPolling();
    if (isMountedRef.current) {
      setStatus('IDLE');
      setProgress(0);
      setSpeed('');
      setEta('');
    }
  };

  // Estado 1: Disponible (el archivo .mp4 ya existe en /var/www/html/storage/media/)
  if (status === 'AVAILABLE' || status === 'READY' || status === 'COMPLETED') {
    return (
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation();
          if (onPlay) {
            onPlay(
              {
                ...item,
                file_path: job?.path || job?.storage_path || item?.file_path,
                media_url: job?.media_url || item?.media_url,
              },
              job
            );
          }
        }}
        className={`flex items-center justify-center gap-1.5 w-full py-2 px-2.5 rounded-lg text-xs font-bold bg-emerald-600/25 hover:bg-emerald-600/35 text-emerald-300 border border-emerald-500/40 transition-all shadow-sm active:scale-95 cursor-pointer ${className}`}
        title={job?.path ? `Disponible en ${job.path}` : 'Video descargado y disponible en el servidor'}
      >
        {onPlay ? (
          <>
            <Play className="w-3.5 h-3.5 fill-emerald-400 text-emerald-400 shrink-0" />
            <span className="truncate">Descarga completada · Reproducir</span>
          </>
        ) : (
          <>
            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-400 shrink-0" />
            <span className="truncate">Descarga completada</span>
          </>
        )}
      </button>
    );
  }

  // Estado 2: Descargando en segundo plano
  if (status === 'QUEUED' || status === 'DOWNLOADING' || status === 'PROCESSING') {
    const label = progress > 0 ? `Descargando... ${progress.toFixed(0)}%` : 'Descargando...';

    return (
      <div className={`w-full space-y-1.5 ${className}`} onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between gap-1.5 bg-zinc-900 border border-zinc-700/80 rounded-lg px-2.5 py-1.5">
          <div className="flex items-center gap-1.5 min-w-0">
            <Loader2 className="w-3.5 h-3.5 text-[#E50914] animate-spin shrink-0" />
            <span className="text-[11px] font-bold text-white truncate">{label}</span>
          </div>

          <button
            type="button"
            onClick={handleCancelDownload}
            className="p-0.5 rounded hover:bg-zinc-800 text-zinc-400 hover:text-red-400 transition-colors cursor-pointer"
            title="Dejar de monitorear"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>

        {/* Barra de progreso en tiempo real */}
        <div className="w-full h-1.5 bg-zinc-800 rounded-full overflow-hidden">
          <div
            className={`h-full bg-gradient-to-r from-[#E50914] to-orange-500 transition-all duration-300 ${
              progress <= 0 ? 'animate-pulse' : ''
            }`}
            style={{ width: `${progress > 0 ? Math.max(progress, 8) : 35}%` }}
          />
        </div>

        {(speed || eta) && (
          <div className="flex items-center justify-between text-[10px] font-mono text-zinc-400 px-0.5">
            <span>{speed || 'FFmpeg'}</span>
            <span>{eta ? `ETA ${eta}` : ''}</span>
          </div>
        )}
      </div>
    );
  }

  // Estado 3: Error
  if (status === 'ERROR') {
    return (
      <div className={`w-full space-y-1 ${className}`}>
        <button
          type="button"
          onClick={handleStartDownload}
          disabled={isSubmitting}
          className="flex items-center justify-center gap-1.5 w-full py-2 px-2.5 rounded-lg text-xs font-bold bg-red-950/70 hover:bg-red-900/80 text-red-300 border border-red-500/40 transition-all cursor-pointer"
          title={errorMsg || 'Error en la descarga. Haz clic para reintentar.'}
        >
          <RotateCcw className="w-3.5 h-3.5 shrink-0" />
          <span className="truncate">Error · Reintentar</span>
        </button>
        {errorMsg && (
          <p className="flex items-center gap-1 text-[10px] text-red-400 truncate px-0.5" title={errorMsg}>
            <AlertCircle className="w-3 h-3 shrink-0" />
            <span className="truncate">{errorMsg}</span>
          </p>
        )}
      </div>
    );
  }

  // Estado 4: Inicial o Cancelado (IDLE / CANCELLED)
  return (
    <button
      type="button"
      onClick={handleStartDownload}
      disabled={isSubmitting}
      className={`flex items-center justify-center gap-1.5 w-full py-2 px-2.5 rounded-lg text-xs font-bold transition-all shadow-md shadow-red-950/40 bg-gradient-to-r from-[#E50914] to-orange-600 hover:from-red-600 hover:to-orange-500 disabled:opacity-60 text-white active:scale-95 cursor-pointer ${className}`}
      title="Descargar video completo (.mp4) en segundo plano vía /api/download"
    >
      {isSubmitting ? (
        <>
          <Loader2 className="w-3.5 h-3.5 animate-spin shrink-0" />
          <span className="truncate">Descargando...</span>
        </>
      ) : (
        <>
          <DownloadCloud className="w-3.5 h-3.5 text-white shrink-0" />
          <span className="truncate">Descargar</span>
        </>
      )}
    </button>
  );
};

export default FlixGrabDownloadButton;

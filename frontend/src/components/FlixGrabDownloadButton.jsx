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

const TERMINAL_STATES = new Set(['READY', 'COMPLETED', 'ERROR', 'CANCELLED']);
const POLL_INTERVAL_MS = 1500;

/**
 * Botón reactivo "+ FlixGrab / Descargar" con ejecución inmediata y progreso en tiempo real
 * sincronizado con la tabla `download_jobs`.
 */
const FlixGrabDownloadButton = ({
  item,
  initialJob = null,
  onComplete,
  onPlay,
  className = '',
}) => {
  const [job, setJob] = useState(initialJob);
  const [status, setStatus] = useState(initialJob?.status || 'IDLE');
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

  const syncFromPayload = useCallback(
    (payload) => {
      if (!isMountedRef.current || !payload) return;

      const jobData = payload.job || payload;
      const nextStatus = String(payload.status || jobData.status || 'QUEUED').toUpperCase();
      const nextProgress = Number(payload.progress ?? jobData.progress ?? 0);

      setJob(jobData);
      setStatus(nextStatus);
      setProgress(Number.isFinite(nextProgress) ? Math.min(100, Math.max(0, nextProgress)) : 0);
      setSpeed(payload.download_speed || jobData.download_speed || '');
      setEta(payload.eta || jobData.eta || '');
      setErrorMsg(jobData.error_message || payload.error_message || '');

      if (TERMINAL_STATES.has(nextStatus)) {
        stopPolling();
        if ((nextStatus === 'READY' || nextStatus === 'COMPLETED') && onComplete) {
          onComplete(jobData);
        }
      }
    },
    [onComplete, stopPolling]
  );

  const fetchJobStatus = useCallback(
    async (targetJobId) => {
      try {
        const { data } = await api.get(`/download/${targetJobId}/status`);
        syncFromPayload(data);
      } catch (err) {
        if (err.response?.status === 404) {
          stopPolling();
          if (isMountedRef.current) {
            setStatus('ERROR');
            setErrorMsg('La tarea de descarga ya no existe.');
          }
        }
      }
    },
    [stopPolling, syncFromPayload]
  );

  const startPolling = useCallback(
    (targetJobId) => {
      stopPolling();
      fetchJobStatus(targetJobId);
      pollTimerRef.current = setInterval(() => {
        fetchJobStatus(targetJobId);
      }, POLL_INTERVAL_MS);
    },
    [fetchJobStatus, stopPolling]
  );

  useEffect(() => {
    isMountedRef.current = true;
    const activeId = initialJob?.id || initialJob?.job_id;
    if (activeId && initialJob?.status && !TERMINAL_STATES.has(initialJob.status.toUpperCase())) {
      startPolling(activeId);
    }
    return () => {
      isMountedRef.current = false;
      stopPolling();
    };
  }, [initialJob, startPolling, stopPolling]);

  const handleStartDownload = async (e) => {
    e.stopPropagation();
    if (isSubmitting) return;

    setIsSubmitting(true);
    setErrorMsg('');

    try {
      const { data } = await api.post('/download/request', {
        content_id: String(item.content_id || item.external_id || item.id || ''),
        title: item.title || item.name || 'Sin Título',
        source_url: item.source_url || item.url || item.deep_link || '',
        provider: item.provider || item.source_platform || 'netflix',
        quality: item.quality || '1080p',
        priority: 1,
        immediate: true,
        poster_url: item.poster_url || item.image || item.poster || null,
        overview: item.overview || item.description || null,
        year: item.year || item.release_year || null,
        genre: item.genre || null,
        type: item.type || item.media_type || 'movie',
      });

      syncFromPayload(data);

      const createdJob = data.job;
      const targetId = createdJob?.id || createdJob?.job_id;
      const nextStatus = String(data.status || createdJob?.status || 'QUEUED').toUpperCase();

      if (targetId && !TERMINAL_STATES.has(nextStatus)) {
        startPolling(targetId);
      }
    } catch (err) {
      const msg =
        err.response?.data?.message || 'No se pudo iniciar la descarga en FlixGrab.';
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

  const handleCancelDownload = async (e) => {
    e.stopPropagation();
    const targetId = job?.id || job?.job_id;
    if (!targetId) return;

    stopPolling();
    try {
      await api.post(`/download/${targetId}/cancel`);
      if (isMountedRef.current) {
        setStatus('CANCELLED');
        setProgress(0);
        setSpeed('');
        setEta('');
      }
    } catch (err) {
      if (isMountedRef.current) {
        setErrorMsg(err.response?.data?.message || 'Error al cancelar la descarga.');
      }
    }
  };

  // Estado 1: Completado (READY)
  if (status === 'READY' || status === 'COMPLETED') {
    return (
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation();
          if (onPlay) onPlay(item, job);
        }}
        className={`flex items-center justify-center gap-1.5 w-full py-2 px-2.5 rounded-lg text-xs font-bold bg-emerald-600/25 hover:bg-emerald-600/35 text-emerald-300 border border-emerald-500/40 transition-all shadow-sm active:scale-95 cursor-pointer ${className}`}
        title="Video descargado y disponible localmente"
      >
        {onPlay ? (
          <>
            <Play className="w-3.5 h-3.5 fill-emerald-400 text-emerald-400 shrink-0" />
            <span className="truncate">Completado · Reproducir</span>
          </>
        ) : (
          <>
            <CheckCircle2 className="w-3.5 h-3.5 text-emerald-400 shrink-0" />
            <span className="truncate">Completado</span>
          </>
        )}
      </button>
    );
  }

  // Estado 2: En cola / Descargando / Procesando
  if (status === 'QUEUED' || status === 'DOWNLOADING' || status === 'PROCESSING') {
    const label =
      status === 'QUEUED'
        ? 'Iniciando...'
        : status === 'PROCESSING'
          ? 'Procesando...'
          : `Descargando ${progress.toFixed(0)}%`;

    return (
      <div className={`w-full space-y-1.5 ${className}`} onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between gap-1.5 bg-zinc-900 border border-zinc-700/80 rounded-lg px-2.5 py-1.5">
          <div className="flex items-center gap-1.5 min-w-0">
            {status === 'QUEUED' ? (
              <Clock className="w-3.5 h-3.5 text-amber-400 animate-pulse shrink-0" />
            ) : (
              <Loader2 className="w-3.5 h-3.5 text-[#E50914] animate-spin shrink-0" />
            )}
            <span className="text-[11px] font-bold text-white truncate">{label}</span>
          </div>

          <button
            type="button"
            onClick={handleCancelDownload}
            className="p-0.5 rounded hover:bg-zinc-800 text-zinc-400 hover:text-red-400 transition-colors cursor-pointer"
            title="Cancelar descarga"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        </div>

        {/* Barra de progreso en tiempo real */}
        <div className="w-full h-1.5 bg-zinc-800 rounded-full overflow-hidden">
          <div
            className="h-full bg-gradient-to-r from-[#E50914] to-orange-500 transition-all duration-300"
            style={{ width: `${status === 'QUEUED' ? 8 : Math.max(progress, 4)}%` }}
          />
        </div>

        {(speed || eta) && status === 'DOWNLOADING' && (
          <div className="flex items-center justify-between text-[10px] font-mono text-zinc-400 px-0.5">
            <span>{speed || '0.0 MB/s'}</span>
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
      title="Descarga inmediata con FlixGrab Daemon"
    >
      {isSubmitting ? (
        <>
          <Loader2 className="w-3.5 h-3.5 animate-spin shrink-0" />
          <span className="truncate">Enviando...</span>
        </>
      ) : (
        <>
          <DownloadCloud className="w-3.5 h-3.5 text-white shrink-0" />
          <span className="truncate">+ FlixGrab / Descargar</span>
        </>
      )}
    </button>
  );
};

export default FlixGrabDownloadButton;

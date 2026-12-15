import React, { useRef, useState, useEffect } from 'react';
import Hls from 'hls.js';
import dashjs from 'dashjs';
import {
  X,
  ExternalLink,
  Check,
  Copy,
  Film,
  HardDrive,
  Radio,
  RefreshCw,
} from 'lucide-react';

/**
 * Inicializa el reproductor adecuado según la URL del flujo:
 * - `.mpd` (o flujo DASH tokenizado) -> DASH mediante dash.js
 * - `.m3u8` -> HLS mediante hls.js (o soporte nativo en Safari)
 * - Otro    -> MP4 / fuente directa HTML5
 */
function setupPlayer(videoRef, url, { onError, preferDash = false } = {}) {
  const video = videoRef?.current;
  if (!video || !url) {
    return { hls: null, dashPlayer: null };
  }

  const normalizedUrl = url.toLowerCase();
  const isHls = normalizedUrl.includes('.m3u8');
  const isDirectMedia =
    normalizedUrl.includes('.mp4') ||
    normalizedUrl.includes('/api/media/stream') ||
    normalizedUrl.includes('/api/stream/');
  const isDash = normalizedUrl.includes('.mpd') || (preferDash && !isHls && !isDirectMedia);

  if (isDash && dashjs.MediaPlayer) {
    const dashPlayer = dashjs.MediaPlayer().create();
    dashPlayer.on(dashjs.MediaPlayer.events.ERROR, (event) => {
      console.error('[OttPlayerModal] Error DASH:', event);
      const msg =
        event?.error?.message ||
        event?.error?.code ||
        'No se pudo reproducir el manifiesto DASH (.mpd).';
      onError?.(`Error DASH: ${msg}`);
    });
    dashPlayer.initialize(video, undefined, true);
    dashPlayer.attachSource(url);
    return { hls: null, dashPlayer };
  }

  if (isHls && Hls.isSupported()) {
    const hls = new Hls({
      enableWorker: true,
      lowLatencyMode: true,
      backBufferLength: 60,
    });
    hls.loadSource(url);
    hls.attachMedia(video);
    hls.on(Hls.Events.MANIFEST_PARSED, () => {
      video.play().catch((err) => console.log('[OttPlayerModal] Autoplay bloqueado:', err));
    });
    hls.on(Hls.Events.ERROR, (_event, data) => {
      if (!data?.fatal) return;
      if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
        hls.recoverMediaError();
      } else {
        console.error('[OttPlayerModal] Error HLS fatal:', data);
        onError?.(
          `Error HLS: ${data?.details || 'No se pudo reproducir el manifiesto HLS (.m3u8).'}`
        );
      }
    });
    return { hls, dashPlayer: null };
  }

  // Fallback para MP4 directo o HLS nativo (Safari)
  video.src = url;
  video.load();
  video.play().catch((err) => console.log('[OttPlayerModal] Error al reproducir:', err));
  return { hls: null, dashPlayer: null };
}

/**
 * Extrae el identificador de título/Netflix para solicitar un token fresco al backend.
 */
function extractTokenTitleId(activeMedia, watchUrl) {
  if (!activeMedia) return null;

  const directCandidate =
    activeMedia.netflixId || activeMedia.netflix_id || activeMedia.id || null;
  if (directCandidate !== null && String(directCandidate).trim() !== '') {
    return String(directCandidate).trim();
  }

  if (typeof watchUrl === 'string' && watchUrl.trim() !== '') {
    const match = watchUrl.match(
      /(?:netflix\.com\/(?:[^/?#]+\/)?(?:title|watch)\/|[?&]jbv=|netflix:\/\/title\/)(\d+)/i
    );
    if (match?.[1]) {
      return match[1];
    }
  }

  return null;
}

/**
 * OttPlayerModal
 * Reproductor DASH (dash.js), HLS (hls.js) y MP4 directo embebido en el panel admin.
 * Para contenido OTT/Netflix obtiene el manifiesto DASH vía proxy en
 * `/api/get-netflix-token/{id}/manifest/` y lo carga en dash.js mediante Blob URL.
 */
export default function OttPlayerModal({ isOpen, onClose, media, videoData }) {
  const activeMedia = media || videoData;
  const videoRef = useRef(null);
  const hlsRef = useRef(null);
  const dashPlayerRef = useRef(null);
  const manifestBlobUrlRef = useRef(null);
  const [copied, setCopied] = useState(false);
  const [loadError, setLoadError] = useState(false);
  const [errorDetail, setErrorDetail] = useState('');
  const [loadingToken, setLoadingToken] = useState(false);
  const [tokenizedUrl, setTokenizedUrl] = useState('');
  const [retrySeed, setRetrySeed] = useState(0);

  useEffect(() => {
    const handleKeyDown = (e) => {
      if (e.key === 'Escape' && isOpen) {
        onClose();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isOpen, onClose]);

  const cleanSlug = (activeMedia?.title || 'video')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');

  const rawPath =
    activeMedia?.localFilePath ||
    activeMedia?.filePath ||
    activeMedia?.local_file_path ||
    activeMedia?.file_path ||
    (activeMedia
      ? `/var/www/html/storage/media/${activeMedia.provider || 'netflix'}/${activeMedia.unique_id || 'media'}/${cleanSlug}.mp4`
      : '');

  const watchUrl = activeMedia?.watchUrl || activeMedia?.watch_url || '';
  const streamUrl =
    activeMedia?.streamUrl ||
    watchUrl ||
    (activeMedia
      ? `/api/media/stream?path=${encodeURIComponent(rawPath)}&title=${encodeURIComponent(activeMedia.title || 'FlixHN')}`
      : '');

  const fallbackVideoUrl =
    activeMedia?.url || activeMedia?.videoUrl || activeMedia?.video_url || streamUrl;

  const tokenTitleId = extractTokenTitleId(activeMedia, watchUrl);
  const isLocalStream =
    activeMedia?.playbackMode === 'local' ||
    String(fallbackVideoUrl || '').includes('/api/media/stream');

  const shouldFetchToken = Boolean(
    tokenTitleId &&
      !isLocalStream &&
      (Boolean(videoData?.id) ||
        String(activeMedia?.provider || '').toLowerCase() === 'netflix' ||
        Boolean(activeMedia?.netflixId || activeMedia?.netflix_id) ||
        String(watchUrl || fallbackVideoUrl || '').toLowerCase().includes('netflix') ||
        String(watchUrl || fallbackVideoUrl || '').toLowerCase().includes('/watch/'))
  );

  const activeVideoUrl = shouldFetchToken ? tokenizedUrl : fallbackVideoUrl;

  const lowerVideoUrl = (activeVideoUrl || '').toLowerCase();
  const isHlsMode = Boolean(lowerVideoUrl.includes('.m3u8'));
  const isDirectStreamUrl = Boolean(
    lowerVideoUrl.includes('.mp4') ||
      lowerVideoUrl.includes('/api/media/stream') ||
      lowerVideoUrl.includes('/api/stream/')
  );
  const isDashMode = Boolean(
    !isHlsMode &&
      (lowerVideoUrl.includes('.mpd') ||
        activeMedia?.streamType === 'dash' ||
        (shouldFetchToken && !isDirectStreamUrl))
  );
  const isAdaptiveMode = isDashMode || isHlsMode;

  const displaySourceUrl = isAdaptiveMode
    ? activeVideoUrl || watchUrl || fallbackVideoUrl
    : activeMedia?.url ||
      activeMedia?.videoUrl ||
      activeMedia?.video_url ||
      activeMedia?.streamUrl ||
      watchUrl ||
      rawPath;

  useEffect(() => {
    const cleanupPlayers = () => {
      if (hlsRef.current) {
        try {
          hlsRef.current.destroy();
        } catch {}
        hlsRef.current = null;
      }
      if (dashPlayerRef.current) {
        try {
          dashPlayerRef.current.reset();
        } catch {}
        dashPlayerRef.current = null;
      }
      if (manifestBlobUrlRef.current) {
        try {
          URL.revokeObjectURL(manifestBlobUrlRef.current);
        } catch {}
        manifestBlobUrlRef.current = null;
      }
      if (videoRef.current) {
        videoRef.current.pause();
        videoRef.current.removeAttribute('src');
        videoRef.current.load();
      }
    };

    if (!isOpen || !activeMedia || !videoRef.current) {
      cleanupPlayers();
      setLoadingToken(false);
      setTokenizedUrl('');
      return cleanupPlayers;
    }

    let cancelled = false;
    const controller = new AbortController();

    setLoadError(false);
    setErrorDetail('');
    cleanupPlayers();

    const mountPlayer = (urlToPlay, preferDash = false) => {
      if (cancelled || !videoRef.current) return;
      const { hls, dashPlayer } = setupPlayer(videoRef, urlToPlay, {
        preferDash,
        onError: (detail) => {
          if (cancelled) return;
          setErrorDetail(detail);
          setLoadError(true);
        },
      });
      hlsRef.current = hls;
      dashPlayerRef.current = dashPlayer;
    };

    if (shouldFetchToken && tokenTitleId) {
      setLoadingToken(true);
      setTokenizedUrl('');

      const authToken =
        typeof window !== 'undefined'
          ? localStorage.getItem('flixhn_token') || localStorage.getItem('token')
          : null;

      const manifestEndpoint = `/api/get-netflix-token/${encodeURIComponent(tokenTitleId)}/manifest/`;

      // Usar el endpoint proxy del backend para obtener el manifiesto DASH sin problemas de CORS
      fetch(manifestEndpoint, {
        method: 'GET',
        signal: controller.signal,
        headers: {
          Accept: 'application/dash+xml, application/xml, text/xml, */*',
          ...(authToken ? { Authorization: `Bearer ${authToken}` } : {}),
        },
      })
        .then(async (response) => {
          if (!response.ok) {
            let errorMessage = `HTTP error! status: ${response.status}`;
            try {
              const errBody = await response.text();
              if (errBody) {
                try {
                  const parsed = JSON.parse(errBody);
                  if (parsed?.error || parsed?.message) {
                    errorMessage = parsed.error || parsed.message;
                  }
                } catch {
                  // Mantener mensaje HTTP si la respuesta no es JSON
                }
              }
            } catch {
              // Ignorar error leyendo el cuerpo
            }
            throw new Error(errorMessage);
          }
          return response.text();
        })
        .then((manifestXml) => {
          if (cancelled || !videoRef.current) return;

          const trimmedXml = typeof manifestXml === 'string' ? manifestXml.trim() : '';
          if (!trimmedXml) {
            throw new Error('El backend devolvió un manifiesto DASH vacío.');
          }

          // Crear un Blob URL con el manifiesto XML para dash.js
          const blob = new Blob([trimmedXml], { type: 'application/dash+xml' });
          const blobUrl = URL.createObjectURL(blob);
          manifestBlobUrlRef.current = blobUrl;

          setTokenizedUrl(manifestEndpoint);
          setLoadingToken(false);
          mountPlayer(blobUrl, true);
        })
        .catch((error) => {
          if (cancelled || error?.name === 'AbortError') return;
          console.error('[OttPlayerModal] Error obteniendo el manifiesto DASH:', error);
          setLoadingToken(false);
          setErrorDetail(
            error?.message || 'Error al obtener el manifiesto DASH desde el backend.'
          );
          setLoadError(true);
        });
    } else if (fallbackVideoUrl) {
      setLoadingToken(false);
      mountPlayer(fallbackVideoUrl, activeMedia?.streamType === 'dash');
    }

    return () => {
      cancelled = true;
      controller.abort();
      cleanupPlayers();
    };
  }, [isOpen, activeMedia, shouldFetchToken, tokenTitleId, fallbackVideoUrl, retrySeed]);

  if (!isOpen || !activeMedia) return null;

  const quality =
    activeMedia.quality ||
    activeMedia.quality_available ||
    (isDashMode ? 'DASH / MPD' : isHlsMode ? 'HLS / M3U8' : '4K HDR On-Net');

  const handleCopyPath = () => {
    navigator.clipboard.writeText(displaySourceUrl);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const handleOpenExternal = () => {
    window.open(activeVideoUrl || watchUrl || fallbackVideoUrl, '_blank', 'noopener,noreferrer');
  };

  const handleRetry = () => {
    setLoadError(false);
    setErrorDetail('');
    setRetrySeed((s) => s + 1);
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-6 bg-black/85 backdrop-blur-md animate-fadeIn">
      {/* Backdrop click to close */}
      <div className="fixed inset-0 -z-10" onClick={onClose} />

      <div
        className="relative w-full max-w-4xl bg-[#0f172a] border border-zinc-700/80 rounded-2xl shadow-2xl overflow-hidden flex flex-col max-h-[92vh] animate-scaleUp"
        onClick={(e) => e.stopPropagation()}
      >
        {/* Cabecera Superior del Reproductor */}
        <div className="flex items-center justify-between px-5 py-3.5 bg-gradient-to-r from-[#141b2d] to-[#0f172a] border-b border-zinc-800">
          <div className="flex items-center gap-3 min-w-0">
            {isDashMode ? (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-amber-500/20 text-amber-400 border border-amber-500/40 shrink-0">
                <Radio className="w-3 h-3 animate-pulse" />
                ▶ Reproductor DASH
              </span>
            ) : isHlsMode ? (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-red-600/20 text-red-400 border border-red-500/40 shrink-0">
                <Radio className="w-3 h-3 animate-pulse" />
                ▶ Reproductor HLS
              </span>
            ) : (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-emerald-500/20 text-emerald-400 border border-emerald-500/30 shrink-0">
                <span className="w-2 h-2 rounded-full bg-emerald-400 animate-pulse" />
                ▶ Streaming Local On-Net
              </span>
            )}

            <span className="px-2 py-0.5 rounded text-[10px] font-mono font-bold bg-zinc-800 text-zinc-300 border border-zinc-700 shrink-0">
              {quality}
            </span>

            <div className="truncate">
              <h2 className="text-sm font-bold text-white truncate flex items-center gap-2">
                <span>{activeMedia.title}</span>
                {activeMedia.year && (
                  <span className="text-zinc-400 font-normal text-xs">({activeMedia.year})</span>
                )}
              </h2>
            </div>
          </div>

          <div className="flex items-center gap-2 shrink-0">
            <button
              type="button"
              onClick={handleOpenExternal}
              className="flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-zinc-300 hover:text-white bg-zinc-800/80 hover:bg-zinc-700/80 border border-zinc-700 rounded-lg transition-all cursor-pointer"
              title="Abrir URL de reproducción en pestaña nueva"
            >
              <ExternalLink className="w-3.5 h-3.5" />
              <span className="hidden sm:inline">Abrir /watch</span>
            </button>

            <button
              type="button"
              onClick={onClose}
              className="p-1.5 text-zinc-400 hover:text-white hover:bg-zinc-800 rounded-lg transition-colors cursor-pointer"
              title="Cerrar reproductor"
            >
              <X className="w-5 h-5" />
            </button>
          </div>
        </div>

        {/* Contenedor de Video Embebido (DASH.js / HLS.js / HTML5) */}
        <div className="relative w-full aspect-video bg-black flex items-center justify-center overflow-hidden">
          <video
            ref={videoRef}
            id="flixhn-onnet-player"
            data-path={displaySourceUrl}
            data-watch-url={watchUrl || undefined}
            controls
            autoPlay
            playsInline
            preload="auto"
            poster={activeMedia.poster || activeMedia.poster_url || undefined}
            onError={() => {
              if (!hlsRef.current && !dashPlayerRef.current && videoRef.current?.getAttribute('src')) {
                setErrorDetail(
                  `No se pudo reproducir el video desde ${activeVideoUrl || fallbackVideoUrl}.`
                );
                setLoadError(true);
              }
            }}
            className={loadError || loadingToken ? 'hidden' : 'w-full h-full object-contain'}
          />

          {loadingToken && !loadError && (
            <div className="text-center p-8 space-y-3 max-w-md">
              <RefreshCw className="w-10 h-10 text-amber-400 mx-auto animate-spin" />
              <h3 className="text-sm font-bold text-zinc-200">
                Obteniendo manifiesto DASH...
              </h3>
              <p className="text-xs text-zinc-400">
                Solicitando manifiesto proxy al backend para el título{' '}
                <span className="font-mono text-zinc-200">{tokenTitleId}</span>.
              </p>
            </div>
          )}

          {loadError && (
            <div className="text-center p-8 space-y-3 max-w-md">
              <Film className="w-12 h-12 text-zinc-600 mx-auto" />
              <h3 className="text-sm font-bold text-zinc-200">
                {isDashMode
                  ? 'Flujo DASH (.mpd) no disponible directamente en el navegador'
                  : isHlsMode
                    ? 'Flujo HLS (.m3u8) no disponible directamente en el navegador'
                    : 'Archivo en Buffer perimetral On-Net'}
              </h3>
              <p className="text-xs text-zinc-400">
                {errorDetail || 'El archivo físico local está siendo aprovisionado en el almacenamiento perimetral.'}
              </p>
              <div className="pt-2 flex flex-wrap items-center justify-center gap-2">
                <button
                  type="button"
                  onClick={handleRetry}
                  className="inline-flex items-center gap-1.5 px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold transition-all shadow-md cursor-pointer"
                >
                  <RefreshCw className="w-3.5 h-3.5" />
                  Reintentar Reproducción
                </button>
                <button
                  type="button"
                  onClick={handleOpenExternal}
                  className="inline-flex items-center gap-1.5 px-4 py-2 bg-zinc-800 hover:bg-zinc-700 text-zinc-200 rounded-lg text-xs font-semibold border border-zinc-700 transition-all cursor-pointer"
                >
                  <ExternalLink className="w-3.5 h-3.5" />
                  Abrir enlace directo
                </button>
              </div>
            </div>
          )}
        </div>

        {/* Barra de Telemetría Técnica y Diagnóstico */}
        <div className="p-4 bg-[#0a0f1d] border-t border-zinc-800 space-y-3 text-xs">
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div className="flex items-center gap-2 text-zinc-400 min-w-0">
              {isDashMode ? (
                <Radio className="w-4 h-4 text-amber-400 shrink-0" />
              ) : isHlsMode ? (
                <Radio className="w-4 h-4 text-red-400 shrink-0" />
              ) : (
                <HardDrive className="w-4 h-4 text-sky-400 shrink-0" />
              )}
              <span className="font-semibold text-zinc-300 shrink-0">
                {isDashMode
                  ? 'Manifiesto DASH (.mpd):'
                  : isHlsMode
                    ? 'Manifiesto HLS (.m3u8):'
                    : 'Ruta Física On-Net:'}
              </span>
              <code
                data-path={displaySourceUrl}
                className="font-mono text-[11px] text-zinc-200 bg-zinc-900 px-2 py-0.5 rounded border border-zinc-800 truncate max-w-xs sm:max-w-md block"
                title={displaySourceUrl}
              >
                {displaySourceUrl}
              </code>
            </div>

            <button
              type="button"
              onClick={handleCopyPath}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[11px] font-bold bg-zinc-800 hover:bg-zinc-700 text-zinc-200 border border-zinc-700 transition-all self-start sm:self-auto cursor-pointer shrink-0"
            >
              {copied ? (
                <>
                  <Check className="w-3.5 h-3.5 text-emerald-400" />
                  <span className="text-emerald-400">Copiado!</span>
                </>
              ) : (
                <>
                  <Copy className="w-3.5 h-3.5 text-zinc-400" />
                  <span>{isAdaptiveMode ? 'Copiar URL' : 'Copiar Ruta'}</span>
                </>
              )}
            </button>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-zinc-800/80 text-[11px] text-zinc-400">
            <div>
              <span className="text-zinc-500 block">Protocolo:</span>
              <span className="font-mono font-medium text-zinc-300">
                {isDashMode
                  ? 'DASH.js (MSE / mpd)'
                  : isHlsMode
                    ? 'HLS.js (MSE / m3u8)'
                    : 'HTTP 206 Partial Content'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Entrega:</span>
              <span className="font-mono font-medium text-emerald-400">
                {isDashMode
                  ? 'Manifiesto DASH Adaptativo'
                  : isHlsMode
                    ? 'Manifiesto HLS Adaptativo'
                    : 'Nodo Perimetral ISP'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">ID / Origen:</span>
              <span className="font-mono font-medium text-zinc-300">
                {tokenTitleId || activeMedia.netflixId || activeMedia.netflix_id || 'H.264 / AAC 5.1'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Motor:</span>
              <span className="font-mono font-medium text-sky-400">
                {isDashMode
                  ? 'FlixHN DASH Player'
                  : isHlsMode
                    ? 'FlixHN HLS Player'
                    : '< 2.4 ms (On-Net)'}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

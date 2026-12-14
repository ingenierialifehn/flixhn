import React, { useRef, useState, useEffect, useCallback } from 'react';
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
 * OttPlayerModal
 * Reproductor DASH (dash.js), HLS (HLS.js) y On-Net embebido en el panel admin/ott-sync.
 * - Si recibe un manifiesto DASH (.mpd), carga el flujo mediante dash.js (MSE).
 * - Si recibe una URL normalizada /watch/{ID} o un manifiesto HLS (.m3u8), carga el flujo mediante HLS.js (MSE).
 * - Si recibe un archivo local On-Net (.mp4), reproduce por streaming HTTP 206 Partial Content.
 */
export default function OttPlayerModal({
  isOpen,
  onClose,
  media,
}) {
  const videoRef = useRef(null);
  const hlsRef = useRef(null);
  const dashRef = useRef(null);
  const [copied, setCopied] = useState(false);
  const [loadError, setLoadError] = useState(false);
  const [errorDetail, setErrorDetail] = useState('');
  const [retrySeed, setRetrySeed] = useState(0);

  const destroyPlayers = useCallback(() => {
    if (dashRef.current) {
      try {
        dashRef.current.reset();
      } catch {}
      dashRef.current = null;
    }
    if (hlsRef.current) {
      try {
        hlsRef.current.destroy();
      } catch {}
      hlsRef.current = null;
    }
  }, []);

  useEffect(() => {
    const handleKeyDown = (e) => {
      if (e.key === 'Escape' && isOpen) {
        onClose();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isOpen, onClose]);

  const cleanSlug = (media?.title || 'video')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');

  const rawPath =
    media?.localFilePath ||
    media?.filePath ||
    media?.local_file_path ||
    media?.file_path ||
    (media ? `/var/www/html/storage/media/${media.provider || 'netflix'}/${media.unique_id || 'media'}/${cleanSlug}.mp4` : '');

  const watchUrl = media?.watchUrl || media?.watch_url || '';
  const streamUrl =
    media?.streamUrl ||
    watchUrl ||
    (media ? `/api/media/stream?path=${encodeURIComponent(rawPath)}&title=${encodeURIComponent(media.title || 'FlixHN')}` : '');
  const videoUrl = media?.videoUrl || media?.video_url || streamUrl;

  const isDashMode = Boolean(videoUrl && (videoUrl.includes('.mpd') || media?.streamType === 'dash'));
  const isHlsMode = Boolean(!isDashMode && videoUrl && videoUrl.includes('.m3u8'));
  const isAdaptiveMode = isDashMode || isHlsMode;

  const displaySourceUrl = isAdaptiveMode
    ? videoUrl
    : (media?.videoUrl || media?.video_url || media?.streamUrl || watchUrl || rawPath);

  // Inicializar reproductor DASH (dash.js), HLS (HLS.js) o fuente directa (MP4 / fallback)
  useEffect(() => {
    if (!isOpen || !media || !videoUrl) {
      destroyPlayers();
      return;
    }

    setLoadError(false);
    setErrorDetail('');

    const video = videoRef.current;
    if (!video) return;

    destroyPlayers();

    let player = null;

    const loadDirectVideo = () => {
      destroyPlayers();
      player = null;
      video.src = videoUrl;
      video.load();
      video.play().catch((e) => console.log('Play failed', e));
    };

    if (isDashMode) {
      // Reproductor DASH (.mpd)
      console.log('[FlixGrab OttPlayerModal] Inicializando reproductor DASH (dash.js):', {
        title: media.title,
        netflixId: media.netflixId || media.netflix_id || null,
        watchUrl: watchUrl || videoUrl,
        videoUrl,
      });

      const dashPlayer = dashjs.MediaPlayer().create();
      dashRef.current = dashPlayer;
      player = dashPlayer;

      dashPlayer.on(dashjs.MediaPlayer.events.ERROR, (event) => {
        console.error('[FlixGrab OttPlayerModal] Error DASH:', event);
        const msg = event?.error?.message || event?.error?.code || 'No se pudo reproducir el manifiesto DASH (.mpd).';
        setErrorDetail(`Error DASH: ${msg}`);
        setLoadError(true);
      });

      dashPlayer.initialize(video, videoUrl, true);
    } else if (isHlsMode && Hls.isSupported()) {
      // Reproductor HLS (.m3u8)
      console.log('[FlixGrab OttPlayerModal] Inicializando reproductor HLS.js:', {
        title: media.title,
        netflixId: media.netflixId || media.netflix_id || null,
        watchUrl: watchUrl || videoUrl,
        videoUrl,
      });

      const hls = new Hls({
        enableWorker: true,
        lowLatencyMode: true,
        backBufferLength: 60,
      });
      hlsRef.current = hls;
      player = hls;

      hls.loadSource(videoUrl);
      hls.attachMedia(video);

      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        video.play().catch((e) => console.log('Autoplay blocked', e));
      });

      hls.on(Hls.Events.ERROR, (_event, data) => {
        if (!data?.fatal) return;
        if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
          hls.recoverMediaError();
        } else {
          // Si falla HLS, cargar directamente como fallback
          console.warn('[FlixGrab OttPlayerModal] Fallo HLS, intentando carga directa:', data);
          loadDirectVideo();
        }
      });
    } else {
      // Fallback MP4 directo
      console.log('[FlixGrab OttPlayerModal] Reproducción directa activa:', { media, rawPath, videoUrl });
      loadDirectVideo();
    }

    return () => {
      if (player) {
        try {
          if (typeof player.reset === 'function') {
            player.reset();
          } else if (typeof player.destroy === 'function') {
            player.destroy();
          }
        } catch {}
      }
      destroyPlayers();
      if (video) {
        video.pause();
        video.removeAttribute('src');
        video.load();
      }
    };
  }, [isOpen, media, videoUrl, watchUrl, rawPath, isDashMode, isHlsMode, retrySeed, destroyPlayers]);

  if (!isOpen || !media) return null;

  const quality =
    media.quality ||
    media.quality_available ||
    (isDashMode ? 'DASH / MPD' : isHlsMode ? 'HLS / Watch' : '4K HDR On-Net');

  const handleCopyPath = () => {
    navigator.clipboard.writeText(displaySourceUrl);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const handleOpenExternal = () => {
    window.open(watchUrl || videoUrl, '_blank', 'noopener,noreferrer');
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
                <span>{media.title}</span>
                {media.year && <span className="text-zinc-400 font-normal text-xs">({media.year})</span>}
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
          {loadError ? (
            <div className="text-center p-8 space-y-3 max-w-md">
              <Film className="w-12 h-12 text-zinc-600 mx-auto" />
              <h3 className="text-sm font-bold text-zinc-200">
                {isDashMode
                  ? 'Flujo DASH (.mpd) no disponible directamente en el navegador'
                  : isHlsMode
                    ? 'Flujo HLS / Watch no disponible directamente en el navegador'
                    : 'Archivo en Buffer perimetral On-Net'}
              </h3>
              <p className="text-xs text-zinc-400">
                {errorDetail || 'El archivo físico local está siendo aprovisionado en el almacenamiento perimetral.'}
              </p>
              <div className="pt-2 flex flex-wrap items-center justify-center gap-2">
                <button
                  type="button"
                  onClick={() => setRetrySeed((s) => s + 1)}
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
          ) : (
            <video
              ref={videoRef}
              id="flixhn-onnet-player"
              data-path={displaySourceUrl}
              data-watch-url={watchUrl || undefined}
              controls
              autoPlay
              playsInline
              preload="auto"
              poster={media.poster || media.poster_url || undefined}
              onError={() => {
                if (!hlsRef.current && !dashRef.current && videoRef.current?.getAttribute('src')) {
                  setErrorDetail(`No se pudo reproducir el video desde ${videoUrl}.`);
                  setLoadError(true);
                }
              }}
              className="w-full h-full object-contain"
            />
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
                {isDashMode ? 'Manifiesto DASH (.mpd):' : isHlsMode ? 'URL Normalizada (/watch):' : 'Ruta Física On-Net:'}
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
                {isDashMode ? 'DASH.js (MSE / mpd)' : isHlsMode ? 'HLS.js (MSE / m3u8)' : 'HTTP 206 Partial Content'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Entrega:</span>
              <span className="font-mono font-medium text-emerald-400">
                {isDashMode ? 'Manifiesto DASH Adaptativo' : isHlsMode ? 'Netflix Watch Normalizado' : 'Nodo Perimetral ISP'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">ID / Origen:</span>
              <span className="font-mono font-medium text-zinc-300">
                {media.netflixId || media.netflix_id || 'H.264 / AAC 5.1'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Motor:</span>
              <span className="font-mono font-medium text-sky-400">
                {isDashMode ? 'FlixHN DASH Player' : isHlsMode ? 'FlixHN HLS Player' : '< 2.4 ms (On-Net)'}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

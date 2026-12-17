import React, { useRef, useState, useEffect } from 'react';
import Hls from 'hls.js';
import shaka from 'shaka-player';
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
 * Reproductor DASH basado en Shaka Player.
 */
function ShakaPlayer({ manifestUrl, poster, displaySourceUrl, watchUrl, onError, className }) {
  const videoRef = useRef(null);
  const onErrorRef = useRef(onError);

  useEffect(() => {
    onErrorRef.current = onError;
  }, [onError]);

  useEffect(() => {
    const video = videoRef.current;
    if (!video || !manifestUrl) return undefined;

    let cancelled = false;
    let player = null;

    const cleanup = () => {
      if (player) {
        const instance = player;
        player = null;
        instance.destroy().catch(() => {});
      }
      if (video) {
        video.pause();
        video.removeAttribute('src');
        video.load();
      }
    };

    const initShaka = async () => {
      try {
        shaka.polyfill.installAll();

        if (!shaka.Player.isBrowserSupported()) {
          throw new Error('Este navegador no soporta Shaka Player para reproducción DASH.');
        }

        player = new shaka.Player();
        player.addEventListener('error', (event) => {
          if (cancelled) return;
          const detail = event?.detail || event;
          console.error('[OttPlayerModal] Error DASH (Shaka):', detail);
          const msg =
            detail?.message ||
            (detail?.code ? `Código Shaka ${detail.code}` : null) ||
            'No se pudo reproducir el manifiesto DASH (.mpd).';
          onErrorRef.current?.(`Error DASH: ${msg}`);
        });

        await player.attach(video);
        if (cancelled) {
          cleanup();
          return;
        }

        const mimeType = manifestUrl.startsWith('blob:') ? 'application/dash+xml' : undefined;
        await player.load(manifestUrl, undefined, mimeType);
        if (cancelled) {
          cleanup();
          return;
        }

        video.play().catch((err) => console.log('[OttPlayerModal] Autoplay bloqueado:', err));
      } catch (error) {
        if (cancelled) return;
        console.error('[OttPlayerModal] Error inicializando Shaka Player:', error);
        const msg =
          error?.message ||
          (error?.code ? `Código Shaka ${error.code}` : null) ||
          'No se pudo reproducir el manifiesto DASH (.mpd).';
        onErrorRef.current?.(`Error DASH: ${msg}`);
      }
    };

    initShaka();

    return () => {
      cancelled = true;
      cleanup();
    };
  }, [manifestUrl]);

  return (
    <video
      ref={videoRef}
      id="flixhn-onnet-player"
      data-path={displaySourceUrl}
      data-watch-url={watchUrl || undefined}
      controls
      autoPlay
      playsInline
      preload="auto"
      poster={poster}
      className={className}
    >
      Tu navegador no soporta video HTML5.
    </video>
  );
}

/**
 * Reproductor HLS basado en HLS.js (con fallback nativo en Safari).
 */
function HlsPlayer({ manifestUrl, poster, displaySourceUrl, watchUrl, onError, className }) {
  const videoRef = useRef(null);
  const onErrorRef = useRef(onError);

  useEffect(() => {
    onErrorRef.current = onError;
  }, [onError]);

  useEffect(() => {
    const video = videoRef.current;
    if (!video || !manifestUrl) return undefined;

    let hls = null;

    if (Hls.isSupported()) {
      hls = new Hls({
        enableWorker: true,
        lowLatencyMode: true,
        backBufferLength: 60,
      });
      hls.loadSource(manifestUrl);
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
          onErrorRef.current?.(
            `Error HLS: ${data?.details || 'No se pudo reproducir el manifiesto HLS (.m3u8).'}`
          );
        }
      });
    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
      video.src = manifestUrl;
      video.load();
      video.play().catch((err) => console.log('[OttPlayerModal] Autoplay bloqueado:', err));
    } else {
      onErrorRef.current?.('Este navegador no soporta reproducción HLS (.m3u8).');
    }

    return () => {
      if (hls) {
        try {
          hls.destroy();
        } catch {}
      }
      video.pause();
      video.removeAttribute('src');
      video.load();
    };
  }, [manifestUrl]);

  return (
    <video
      ref={videoRef}
      id="flixhn-onnet-player"
      data-path={displaySourceUrl}
      data-watch-url={watchUrl || undefined}
      controls
      autoPlay
      playsInline
      preload="auto"
      poster={poster}
      className={className}
    >
      Tu navegador no soporta video HTML5.
    </video>
  );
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
 * Reproductor Netflix Watch (nueva ventana / iframe), MP4 nativo (HTML5), DASH (Shaka Player)
 * y HLS (HLS.js) embebido en el panel admin.
 * Para contenido OTT/Netflix consulta `/api/get-netflix-token/{id}/manifest` y selecciona
 * automáticamente el modo según la respuesta de la API (`netflix_watch`, `local_flixhn`, DASH o HLS).
 */
export default function OttPlayerModal({ isOpen, onClose, media, videoData }) {
  const activeMedia = media || videoData;
  const manifestBlobUrlRef = useRef(null);
  const openedNetflixUrlRef = useRef('');
  const [copied, setCopied] = useState(false);
  const [loadError, setLoadError] = useState(false);
  const [errorDetail, setErrorDetail] = useState('');
  const [loadingToken, setLoadingToken] = useState(false);
  const [manifestUrl, setManifestUrl] = useState('');
  const [tokenizedUrl, setTokenizedUrl] = useState('');
  const [streamType, setStreamType] = useState('');
  const [sourceType, setSourceType] = useState('');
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

  const titleId = extractTokenTitleId(activeMedia, watchUrl);
  const isLocalStream =
    activeMedia?.playbackMode === 'local' ||
    activeMedia?.source === 'local_flixhn' ||
    String(fallbackVideoUrl || '').includes('/api/media/stream') ||
    String(fallbackVideoUrl || '').includes('/api/stream/title/') ||
    String(fallbackVideoUrl || '').includes('/api/streaming/progressive/');

  const shouldFetchToken = Boolean(
    titleId &&
      !isLocalStream &&
      (Boolean(videoData?.id) ||
        String(activeMedia?.provider || '').toLowerCase() === 'netflix' ||
        Boolean(activeMedia?.netflixId || activeMedia?.netflix_id) ||
        String(watchUrl || fallbackVideoUrl || '').toLowerCase().includes('netflix') ||
        String(watchUrl || fallbackVideoUrl || '').toLowerCase().includes('/watch/'))
  );

  useEffect(() => {
    const revokeBlobUrl = () => {
      if (manifestBlobUrlRef.current) {
        try {
          URL.revokeObjectURL(manifestBlobUrlRef.current);
        } catch {}
        manifestBlobUrlRef.current = null;
      }
    };

    if (!isOpen || !activeMedia) {
      revokeBlobUrl();
      openedNetflixUrlRef.current = '';
      setLoadingToken(false);
      setManifestUrl('');
      setTokenizedUrl('');
      setStreamType('');
      setSourceType('');
      return revokeBlobUrl;
    }

    let cancelled = false;
    const controller = new AbortController();

    setLoadError(false);
    setErrorDetail('');
    openedNetflixUrlRef.current = '';
    revokeBlobUrl();

    if (shouldFetchToken && titleId) {
      setLoadingToken(true);
      setManifestUrl('');
      setTokenizedUrl('');
      setStreamType('');
      setSourceType('');

      const authToken =
        typeof window !== 'undefined'
          ? localStorage.getItem('flixhn_token') || localStorage.getItem('token')
          : null;

      const manifestEndpoint = `/api/get-netflix-token/${encodeURIComponent(titleId)}/manifest`;

      fetch(manifestEndpoint, {
        method: 'GET',
        signal: controller.signal,
        headers: {
          Accept: 'application/json, application/dash+xml, application/xml, text/xml, */*',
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

          const contentType = (response.headers.get('content-type') || '').toLowerCase();
          const rawBody = await response.text();
          return { contentType, rawBody };
        })
        .then(({ contentType, rawBody }) => {
          if (cancelled) return;

          const trimmedBody = typeof rawBody === 'string' ? rawBody.trim() : '';
          if (!trimmedBody) {
            throw new Error('El backend devolvió una respuesta vacía para el manifiesto.');
          }

          let parsedJson = null;
          if (contentType.includes('application/json') || trimmedBody.startsWith('{')) {
            try {
              parsedJson = JSON.parse(trimmedBody);
            } catch {
              parsedJson = null;
            }
          }

          if (parsedJson && typeof parsedJson === 'object') {
            if (parsedJson.success === false) {
              throw new Error(
                parsedJson.error ||
                  parsedJson.message ||
                  'El backend no devolvió una URL de reproducción válida.'
              );
            }

            // Si la API devuelve una URL directa (p. ej. { success: true, url, source: "netflix_watch" })
            if (parsedJson.url) {
              const directUrl = String(parsedJson.url).trim();
              const resolvedSource = String(
                parsedJson.source || activeMedia?.source || 'unknown'
              ).trim();
              const resolvedType = String(parsedJson.type || activeMedia?.streamType || '')
                .trim()
                .toLowerCase();

              setManifestUrl(directUrl);
              setTokenizedUrl(directUrl);
              setSourceType(resolvedSource);
              setStreamType(resolvedType);
              setLoadingToken(false);

              // Si es Netflix Watch, abrir inmediatamente en nueva ventana
              if (
                resolvedSource === 'netflix_watch' ||
                directUrl.toLowerCase().includes('netflix.com/watch')
              ) {
                openedNetflixUrlRef.current = directUrl;
                window.open(directUrl, '_blank', 'noopener,noreferrer');
              }
              return;
            }

            const resolvedSource = String(
              parsedJson.source || activeMedia?.source || 'unknown'
            ).trim();
            const resolvedType = String(parsedJson.type || activeMedia?.streamType || '')
              .trim()
              .toLowerCase();
            const resolvedUrl = String(
              parsedJson.streamUrl ||
                parsedJson.stream_url ||
                parsedJson.manifestUrl ||
                (resolvedSource === 'local_flixhn' || resolvedType === 'mp4'
                  ? `/api/stream/title/${encodeURIComponent(titleId)}`
                  : '')
            ).trim();

            if (!resolvedUrl) {
              throw new Error('El backend no devolvió una URL de reproducción válida.');
            }

            setSourceType(resolvedSource);
            setStreamType(resolvedType);
            setManifestUrl(resolvedUrl);
            setTokenizedUrl(resolvedUrl);
            setLoadingToken(false);

            if (
              resolvedSource === 'netflix_watch' ||
              resolvedUrl.toLowerCase().includes('netflix.com/watch')
            ) {
              openedNetflixUrlRef.current = resolvedUrl;
              window.open(resolvedUrl, '_blank', 'noopener,noreferrer');
            }
            return;
          }

          // Fallback: respuesta XML de manifiesto DASH (.mpd)
          const blob = new Blob([trimmedBody], { type: 'application/dash+xml' });
          const blobUrl = URL.createObjectURL(blob);
          manifestBlobUrlRef.current = blobUrl;

          setSourceType('dash_manifest');
          setStreamType('dash');
          setManifestUrl(blobUrl);
          setTokenizedUrl(manifestEndpoint);
          setLoadingToken(false);
        })
        .catch((error) => {
          if (cancelled || error?.name === 'AbortError') return;
          console.error('[OttPlayerModal] Error obteniendo el manifiesto de reproducción:', error);
          setLoadingToken(false);
          setErrorDetail(
            error?.message || 'Error al obtener la fuente de reproducción desde el backend.'
          );
          setLoadError(true);
        });
    } else {
      setLoadingToken(false);
      setSourceType(String(activeMedia?.source || ''));
      setStreamType(String(activeMedia?.streamType || '').toLowerCase());
      setManifestUrl(fallbackVideoUrl || '');
      setTokenizedUrl(fallbackVideoUrl || '');
    }

    return () => {
      cancelled = true;
      controller.abort();
      revokeBlobUrl();
    };
  }, [isOpen, activeMedia, shouldFetchToken, titleId, fallbackVideoUrl, retrySeed]);

  const resolvedManifestUrl = shouldFetchToken ? manifestUrl : fallbackVideoUrl;
  const activeVideoUrl = shouldFetchToken ? tokenizedUrl || manifestUrl : fallbackVideoUrl;
  const source = sourceType || activeMedia?.source || '';
  const type = String(streamType || activeMedia?.streamType || '').toLowerCase();
  const effectiveStreamUrl = String(activeVideoUrl || resolvedManifestUrl || '').toLowerCase();

  // Verificar si es un stream progresivo (MP4) desde serveProgressive
  const isProgressive = Boolean(
    (resolvedManifestUrl && String(resolvedManifestUrl).includes('/api/streaming/progressive/')) ||
      (effectiveStreamUrl && effectiveStreamUrl.includes('/api/streaming/progressive/'))
  );

  // Detectar tipo de stream basado en la respuesta de la API
  const isNetflixWatch =
    source === 'netflix_watch' ||
    String(resolvedManifestUrl || '').toLowerCase().includes('netflix.com/watch');
  const isLocal = !isNetflixWatch && (source === 'local_flixhn' || type === 'mp4');
  const isDash =
    !isNetflixWatch &&
    !isLocal &&
    !isProgressive &&
    (effectiveStreamUrl.includes('.mpd') || type === 'dash');
  const isHls =
    !isNetflixWatch &&
    !isLocal &&
    !isProgressive &&
    (effectiveStreamUrl.includes('.m3u8') || type === 'hls');
  const isMp4 = !isNetflixWatch && (isLocal || isProgressive || (!isDash && !isHls));

  // Opción A para Netflix Watch: abrir en nueva ventana (una sola vez por URL)
  useEffect(() => {
    if (!isOpen || !activeMedia || loadingToken || loadError) return;
    if (!isNetflixWatch || !resolvedManifestUrl) return;
    if (openedNetflixUrlRef.current === resolvedManifestUrl) return;

    openedNetflixUrlRef.current = resolvedManifestUrl;
    window.open(resolvedManifestUrl, '_blank', 'noopener,noreferrer');
  }, [isOpen, activeMedia, loadingToken, loadError, isNetflixWatch, resolvedManifestUrl, retrySeed]);

  if (!isOpen || !activeMedia) return null;

  const isDashMode = isDash;
  const isHlsMode = isHls;
  const isAdaptiveMode = isDashMode || isHlsMode;

  const mp4Src = isProgressive
    ? resolvedManifestUrl || activeVideoUrl
    : isLocal && titleId
      ? `/api/stream/title/${encodeURIComponent(titleId)}`
      : resolvedManifestUrl || (titleId ? `/api/stream/title/${encodeURIComponent(titleId)}` : '');

  const displaySourceUrl = isNetflixWatch
    ? resolvedManifestUrl || activeVideoUrl || watchUrl || fallbackVideoUrl
    : isAdaptiveMode
      ? activeVideoUrl || watchUrl || fallbackVideoUrl
      : mp4Src ||
        activeMedia?.url ||
        activeMedia?.videoUrl ||
        activeMedia?.video_url ||
        activeMedia?.streamUrl ||
        watchUrl ||
        rawPath;

  const quality =
    activeMedia.quality ||
    activeMedia.quality_available ||
    (isNetflixWatch
      ? 'Netflix Watch'
      : isDashMode
        ? 'DASH / MPD'
        : isHlsMode
          ? 'HLS / M3U8'
          : '4K HDR On-Net');

  const handleCopyPath = () => {
    navigator.clipboard.writeText(displaySourceUrl);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const handleOpenExternal = () => {
    const targetUrl = isNetflixWatch
      ? resolvedManifestUrl || activeVideoUrl || watchUrl || fallbackVideoUrl
      : (isMp4 ? mp4Src : activeVideoUrl) || watchUrl || fallbackVideoUrl;
    window.open(targetUrl, '_blank', 'noopener,noreferrer');
  };

  const handleRetry = () => {
    openedNetflixUrlRef.current = '';
    setLoadError(false);
    setErrorDetail('');
    setRetrySeed((s) => s + 1);
  };

  const handlePlayerError = (detail) => {
    setErrorDetail(detail);
    setLoadError(true);
  };

  const renderPlayer = () => {
    if (loadingToken || loadError) return null;

    const poster = activeMedia.poster || activeMedia.poster_url || undefined;
    const playerClassName = 'w-full h-full object-contain';

    // Si es Netflix Watch, abrir en nueva ventana (via efecto/API) y mostrar iframe de respaldo
    if (isNetflixWatch) {
      if (!resolvedManifestUrl) return null;
      return (
        <iframe
          key={`${resolvedManifestUrl}-${retrySeed}`}
          src={resolvedManifestUrl}
          title={activeMedia.title || 'Netflix Watch'}
          width="100%"
          height="100%"
          frameBorder="0"
          allow="autoplay; encrypted-media; fullscreen"
          allowFullScreen
          className={playerClassName}
        />
      );
    } else if (isLocal || isMp4) {
      // Usar video tag nativo para MP4 local
      if (!mp4Src) return null;
      return (
        <video
          key={`${manifestUrl || mp4Src}-${retrySeed}`}
          id="flixhn-onnet-player"
          data-path={displaySourceUrl}
          data-watch-url={watchUrl || undefined}
          src={mp4Src}
          controls
          autoPlay
          playsInline
          preload="auto"
          poster={poster}
          onError={() => {
            setErrorDetail(`No se pudo reproducir el video desde ${mp4Src}.`);
            setLoadError(true);
          }}
          className={playerClassName}
        >
          Tu navegador no soporta video HTML5.
        </video>
      );
    } else if (isDash) {
      // Usar Shaka Player para DASH
      if (!resolvedManifestUrl) return null;
      return (
        <ShakaPlayer
          key={`${resolvedManifestUrl}-${retrySeed}`}
          manifestUrl={resolvedManifestUrl}
          poster={poster}
          displaySourceUrl={displaySourceUrl}
          watchUrl={watchUrl}
          onError={handlePlayerError}
          className={playerClassName}
        />
      );
    } else if (isHls) {
      // Usar HLS.js para HLS
      if (!resolvedManifestUrl) return null;
      return (
        <HlsPlayer
          key={`${resolvedManifestUrl}-${retrySeed}`}
          manifestUrl={resolvedManifestUrl}
          poster={poster}
          displaySourceUrl={displaySourceUrl}
          watchUrl={watchUrl}
          onError={handlePlayerError}
          className={playerClassName}
        />
      );
    }

    return null;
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
            {isNetflixWatch ? (
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-red-600/20 text-red-400 border border-red-500/40 shrink-0">
                <ExternalLink className="w-3 h-3" />
                ▶ Netflix Watch
              </span>
            ) : isDashMode ? (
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

        {/* Contenedor de Video Embebido (HTML5 MP4 / Shaka DASH / HLS.js) */}
        <div className="relative w-full aspect-video bg-black flex items-center justify-center overflow-hidden">
          {renderPlayer()}

          {loadingToken && !loadError && (
            <div className="text-center p-8 space-y-3 max-w-md">
              <RefreshCw className="w-10 h-10 text-amber-400 mx-auto animate-spin" />
              <h3 className="text-sm font-bold text-zinc-200">
                Obteniendo fuente de reproducción...
              </h3>
              <p className="text-xs text-zinc-400">
                Consultando flujo de video al backend para el título{' '}
                <span className="font-mono text-zinc-200">{titleId}</span>.
              </p>
            </div>
          )}

          {loadError && (
            <div className="text-center p-8 space-y-3 max-w-md">
              <Film className="w-12 h-12 text-zinc-600 mx-auto" />
              <h3 className="text-sm font-bold text-zinc-200">
                {isNetflixWatch
                  ? 'Reproducción externa en Netflix Watch'
                  : isDashMode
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
              {isNetflixWatch ? (
                <ExternalLink className="w-4 h-4 text-red-400 shrink-0" />
              ) : isDashMode ? (
                <Radio className="w-4 h-4 text-amber-400 shrink-0" />
              ) : isHlsMode ? (
                <Radio className="w-4 h-4 text-red-400 shrink-0" />
              ) : (
                <HardDrive className="w-4 h-4 text-sky-400 shrink-0" />
              )}
              <span className="font-semibold text-zinc-300 shrink-0">
                {isNetflixWatch
                  ? 'URL Netflix Watch:'
                  : isDashMode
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
                  <span>{isNetflixWatch || isAdaptiveMode ? 'Copiar URL' : 'Copiar Ruta'}</span>
                </>
              )}
            </button>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 border-t border-zinc-800/80 text-[11px] text-zinc-400">
            <div>
              <span className="text-zinc-500 block">Protocolo:</span>
              <span className="font-mono font-medium text-zinc-300">
                {isNetflixWatch
                  ? 'Netflix Watch (Externo / Iframe)'
                  : isDashMode
                    ? 'Shaka Player (DASH / mpd)'
                    : isHlsMode
                      ? 'HLS.js (MSE / m3u8)'
                      : 'HTTP 206 Partial Content'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Entrega:</span>
              <span className="font-mono font-medium text-emerald-400">
                {isNetflixWatch
                  ? 'URL Directa Netflix'
                  : isDashMode
                    ? 'Manifiesto DASH Adaptativo'
                    : isHlsMode
                      ? 'Manifiesto HLS Adaptativo'
                      : 'Nodo Perimetral ISP'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">ID / Origen:</span>
              <span className="font-mono font-medium text-zinc-300">
                {titleId || activeMedia.netflixId || activeMedia.netflix_id || 'H.264 / AAC 5.1'}
              </span>
            </div>
            <div>
              <span className="text-zinc-500 block">Motor:</span>
              <span className="font-mono font-medium text-sky-400">
                {isNetflixWatch
                  ? 'Netflix Web Player'
                  : isDashMode
                    ? 'FlixHN Shaka DASH'
                    : isHlsMode
                      ? 'FlixHN HLS Player'
                      : 'HTML5 Native MP4'}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

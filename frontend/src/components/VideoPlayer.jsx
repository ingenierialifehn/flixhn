import React, { useRef, useEffect, useState, useCallback, useMemo } from 'react';
import Hls from 'hls.js';
import shaka from 'shaka-player';
import {
  ArrowLeft,
  Play,
  Pause,
  RotateCcw,
  RotateCw,
  Volume2,
  VolumeX,
  Maximize,
  Minimize,
  SkipForward,
  Layers,
  MessageSquare,
  Gauge,
  Settings,
  X,
  Check,
  Tv,
  DownloadCloud,
  Clock,
  Zap,
  Sparkles,
  ShieldCheck,
  AlertCircle,
} from 'lucide-react';
import api from '../api/axios';
import { useAuth } from '../context/AuthContext';
import useTelemetryHeartbeat from '../hooks/useTelemetryHeartbeat';
import { resolvePosterUrl, handlePosterError } from '../utils/media';
import OttExternalModal from './OttExternalModal';
import ottService from '../services/ottService';

// Loader personalizado de HLS para inyectar obligatoriamente la api_key en los fragmentos .ts y listas m3u8
class EmbyHlsLoader extends (Hls.DefaultConfig?.loader || class {}) {
  load(context, config, callbacks) {
    if (context?.url) {
      const activeKey = window.__FLIXHN_ACTIVE_API_KEY__;
      if (activeKey && !context.url.includes('api_key=')) {
        const sep = context.url.includes('?') ? '&' : '?';
        context.url = `${context.url}${sep}api_key=${encodeURIComponent(activeKey)}`;
      }
    }
    super.load(context, config, callbacks);
  }
}

// Traduce errores de Shaka Player (licencias DRM, red, manifiesto y decodificación) a mensajes legibles
const formatShakaError = (error) => {
  const err = error?.detail || error || {};
  const category = err.category;
  const code = err.code;
  const ErrorCategory = shaka?.util?.Error?.Category || {};

  if (category === ErrorCategory.DRM || (typeof code === 'number' && code >= 6000 && code < 7000)) {
    switch (code) {
      case 6001:
        return 'Tu navegador no soporta el sistema DRM requerido (Widevine / FairPlay) o el nivel de seguridad exigido.';
      case 6002:
      case 6004:
        return 'No se pudo inicializar el módulo de descifrado protegido (CDM) del navegador.';
      case 6007:
      case 6008:
        return 'Error al solicitar o validar la licencia DRM. Verifica tus permisos de reproducción o la sesión activa.';
      case 6010:
      case 6012:
        return 'Falta la configuración o el servidor de licencias DRM requerido para descifrar este stream.';
      case 6014:
        return 'La licencia DRM ha expirado. Cierra y vuelve a abrir el reproductor para renovarla.';
      default:
        return `Error de licencia DRM (código ${code || 'desconocido'}). No fue posible autorizar la reproducción protegida.`;
    }
  }

  if (category === ErrorCategory.NETWORK || (typeof code === 'number' && code >= 1000 && code < 2000)) {
    return `Error de red al cargar el stream DRM o su licencia (código ${code || 'red'}). Verifica la conexión o CORS.`;
  }

  if (category === ErrorCategory.MANIFEST || (typeof code === 'number' && code >= 4000 && code < 5000)) {
    return `No se pudo interpretar el manifiesto del stream protegido (código ${code || 'manifiesto'}).`;
  }

  if (category === ErrorCategory.MEDIA || (typeof code === 'number' && code >= 3000 && code < 4000)) {
    return `Error de decodificación multimedia en el contenido DRM (código ${code || 'media'}).`;
  }

  return err.message || `Error al reproducir contenido DRM con Shaka Player${code ? ` (código ${code})` : ''}.`;
};

const VideoPlayer = ({
  title: initialTitle,
  episode: initialEpisode,
  titleId = null,
  initialTime = 0,
  isDRM = false,
  drmUrl = null,
  sourceType: propSourceType = null,
  drmConfig = null,
  onBack,
  onClose,
}) => {
  const { user, activeProfile } = useAuth();
  const isAdmin = user?.role === 'admin';
  const videoRef = useRef(null);
  const playerContainerRef = useRef(null);
  const hlsRef = useRef(null);
  const shakaRef = useRef(null);
  const syncIntervalRef = useRef(null);
  const controlsTimeoutRef = useRef(null);
  const playSessionIdRef = useRef(null);
  const apiKeyRef = useRef('');
  const progressBarRef = useRef(null);

  const [title, setTitle] = useState(initialTitle);
  const [currentEpisode, setCurrentEpisode] = useState(initialEpisode);
  const [fullSeriesData, setFullSeriesData] = useState(null);

  useEffect(() => {
    setTitle(initialTitle);
  }, [initialTitle]);

  useEffect(() => {
    setCurrentEpisode(initialEpisode);
  }, [initialEpisode]);

  // Medio activo evaluado al inicio para evitar ReferenceError por Temporal Dead Zone
  const activeMedia = currentEpisode || title;
  const resolvedTitleId = title?.id ?? titleId ?? null;
  const API_BASE_URL = (import.meta.env.VITE_API_URL || import.meta.env.VITE_API_BASE_URL || '').replace(/\/api\/?$/, '');

  // URL de descarga FlixGrab del título o episodio activo
  const currentDownloadUrl = useMemo(() => {
    return (
      activeMedia?.download_url ||
      title?.download_url ||
      activeMedia?.source_url ||
      title?.source_url ||
      null
    );
  }, [activeMedia?.download_url, activeMedia?.source_url, title?.download_url, title?.source_url]);

  // Detección de contenido protegido con DRM basada en prop isDRM, prop sourceType o metadatos del título/episodio
  const isDrmContent = useMemo(() => {
    const incomingSourceType = propSourceType || activeMedia?.source_type || activeMedia?.playback_type || '';
    return Boolean(
      isDRM ||
      activeMedia?.is_drm ||
      activeMedia?.isDRM ||
      (typeof incomingSourceType === 'string' && /drm/i.test(incomingSourceType))
    );
  }, [isDRM, propSourceType, activeMedia?.is_drm, activeMedia?.isDRM, activeMedia?.source_type, activeMedia?.playback_type]);

  const [isPlaying, setIsPlaying] = useState(false);
  const [currentTime, setCurrentTime] = useState(0);
  const [duration, setDuration] = useState(0);
  const [buffered, setBuffered] = useState(0);
  const [volume, setVolume] = useState(1);
  const [isMuted, setIsMuted] = useState(false);
  const [isFullscreen, setIsFullscreen] = useState(false);
  const [showControls, setShowControls] = useState(true);
  const [isLoading, setIsLoading] = useState(true);
  const [isDrmLoading, setIsDrmLoading] = useState(false);
  const [loadingMessage, setLoadingMessage] = useState('');
  const [playbackError, setPlaybackError] = useState(null);
  const [playbackMode, setPlaybackMode] = useState(isDrmContent ? 'drm' : 'direct'); // 'direct' | 'hls' | 'drm'
  const [sourceType, setSourceType] = useState(propSourceType || (isDrmContent ? 'DRM-HLS' : 'LOCAL-HLS')); // 'LOCAL-HLS' | 'DRM-HLS' | 'OTT-HLS-AUTHORIZED' | 'OTT-DASH-AUTHORIZED' | 'OTT-EXTERNAL' | 'OTT-UNAVAILABLE'
  const [ottPlaybackInfo, setOttPlaybackInfo] = useState(null);

  // Estado del Motor de Clon FlixGrab
  const [downloadJobId, setDownloadJobId] = useState(null);
  const [isDownloading, setIsDownloading] = useState(false);
  const [downloadProgress, setDownloadProgress] = useState(0);
  const [downloadStatus, setDownloadStatus] = useState('idle'); // idle, downloading, ready, error
  const [downloadError, setDownloadError] = useState(null);
  const [downloadPhase, setDownloadPhase] = useState(''); // QUEUED, DOWNLOADING, PROCESSING, READY, ERROR

  // Referencias y telemetría para streaming progresivo inteligente FlixGrab
  const fallbackProgressiveUrlRef = useRef(null);
  const hasFallenBackToProgressiveRef = useRef(false);
  const progressiveSourceLoadedRef = useRef(null);
  const hlsSourceLoadedRef = useRef(null);
  const downloadPollIntervalRef = useRef(null);
  const playbackSpeedRef = useRef(1);
  const downloadJobIdRef = useRef(null);
  const progressiveJobIdRef = useRef(null);

  const [progressiveInfo, setProgressiveInfo] = useState({
    active: false,
    jobId: null,
    status: null,
    progress: 0,
    downloadSpeed: '0.0 MB/s',
    eta: '--:--',
    segmentsReady: 0,
    canPlayProgressive: false,
    streamUrl: null,
  });
  const progressiveTimerRef = useRef(null);

  const handleCancelDownload = useCallback(async () => {
    const activeJobToCancel = downloadJobId || progressiveInfo.jobId;
    if (activeJobToCancel) {
      try {
        await api.post(`/download/${activeJobToCancel}/cancel`);
      } catch (e) {}
    }
    if (downloadPollIntervalRef.current) {
      clearInterval(downloadPollIntervalRef.current);
      downloadPollIntervalRef.current = null;
    }
    if (progressiveTimerRef.current) {
      clearInterval(progressiveTimerRef.current);
      progressiveTimerRef.current = null;
    }
    setIsDownloading(false);
    setDownloadJobId(null);
    setDownloadProgress(0);
    setDownloadStatus('idle');
    setDownloadError(null);
    setDownloadPhase('');
    progressiveSourceLoadedRef.current = null;
    hlsSourceLoadedRef.current = null;
    setProgressiveInfo((prev) => ({ ...prev, active: false }));
    if (typeof onBack === 'function') {
      onBack();
    } else if (typeof onClose === 'function') {
      onClose();
    }
  }, [downloadJobId, progressiveInfo.jobId, onBack, onClose]);

  // Limpieza de instancia HLS sin perturbar el elemento de video subyacente
  const cleanupHls = useCallback(() => {
    if (hlsRef.current) {
      try {
        hlsRef.current.stopLoad();
        hlsRef.current.destroy();
      } catch (e) {}
      hlsRef.current = null;
    }
  }, []);

  // Limpieza de instancia Shaka Player para liberar sesiones EME/DRM
  const cleanupShaka = useCallback(() => {
    if (shakaRef.current) {
      const instance = shakaRef.current;
      shakaRef.current = null;
      try {
        const destroyPromise = instance.destroy();
        if (destroyPromise && typeof destroyPromise.catch === 'function') {
          destroyPromise.catch(() => {});
        }
      } catch (e) {}
    }
  }, []);

  // Limpieza unificada de instancia de medios (HLS, Shaka DRM y Video) accesible en todo el componente
  const cleanupMediaInstance = useCallback(() => {
    cleanupHls();
    cleanupShaka();
    if (videoRef.current) {
      try {
        videoRef.current.pause();
        videoRef.current.removeAttribute('src');
        videoRef.current.load();
      } catch (e) {}
    }
  }, [cleanupHls, cleanupShaka]);

  // Conmutador fluido a stream progresivo MP4 sin interrupciones de reproducción
  const switchToProgressiveFallback = useCallback((fallbackUrl) => {
    if (!fallbackUrl || hasFallenBackToProgressiveRef.current || !videoRef.current) return;
    hasFallenBackToProgressiveRef.current = true;
    console.info('[VideoPlayer] Conmutando a reproducción progresiva MP4 directa:', fallbackUrl);

    cleanupHls();
    setPlaybackError(null);
    setPlaybackMode('direct');
    setSourceType('LOCAL-DIRECT');

    const video = videoRef.current;

    const startPlay = () => {
      video.removeEventListener('loadedmetadata', startPlay);
      video.removeEventListener('canplay', startPlay);
      const promise = video.play();
      if (promise !== undefined) {
        promise
          .then(() => {
            setIsPlaying(true);
            setIsLoading(false);
            setPlaybackError(null);
          })
          .catch((err) => {
            console.warn('[VideoPlayer] Autoplay esperando interacción del usuario:', err.name);
            setIsLoading(false);
            setIsPlaying(false);
          });
      }
    };

    video.addEventListener('loadedmetadata', startPlay, { once: true });
    video.addEventListener('canplay', startPlay, { once: true });

    video.src = fallbackUrl;
    video.load();
  }, [cleanupHls]);

  useEffect(() => {
    return () => {
      if (progressiveTimerRef.current) {
        clearInterval(progressiveTimerRef.current);
        progressiveTimerRef.current = null;
      }
      if (downloadPollIntervalRef.current) {
        clearInterval(downloadPollIntervalRef.current);
        downloadPollIntervalRef.current = null;
      }
    };
  }, []);

  // Reiniciar estado FlixGrab al cambiar de título o episodio
  useEffect(() => {
    if (downloadPollIntervalRef.current) {
      clearInterval(downloadPollIntervalRef.current);
      downloadPollIntervalRef.current = null;
    }
    setDownloadJobId(null);
    setIsDownloading(false);
    setDownloadProgress(0);
    setDownloadStatus('idle');
    setDownloadError(null);
    setDownloadPhase('');
    progressiveSourceLoadedRef.current = null;
    hlsSourceLoadedRef.current = null;
    hasFallenBackToProgressiveRef.current = false;
  }, [resolvedTitleId, currentEpisode?.id]);


  // Menús desplegables de controles
  const [showEpisodeDrawer, setShowEpisodeDrawer] = useState(false);
  const [showAudioMenu, setShowAudioMenu] = useState(false);
  const [showSpeedMenu, setShowSpeedMenu] = useState(false);
  const [showQualityMenu, setShowQualityMenu] = useState(false);

  // Niveles y selector de calidad dinámica (Punto 4)
  const [qualityLevels, setQualityLevels] = useState([]);
  const [selectedQuality, setSelectedQuality] = useState(-1); // -1 = Auto
  const [activeResolution, setActiveResolution] = useState('');

  // Control estricto de la barra de progreso y tooltip de previsualización (Puntos 2 & 3)
  const [isDragging, setIsDragging] = useState(false);
  const [dragPercent, setDragPercent] = useState(0);
  const [hoverPosition, setHoverPosition] = useState(null); // { percent, time }

  // Velocidad de reproducción (0.75x, 1x, 1.25x, 1.5x)
  const [playbackSpeed, setPlaybackSpeed] = useState(1);
  const speedOptions = [0.75, 1, 1.25, 1.5];

  useEffect(() => {
    playbackSpeedRef.current = playbackSpeed;
  }, [playbackSpeed]);

  useEffect(() => {
    downloadJobIdRef.current = downloadJobId;
  }, [downloadJobId]);

  useEffect(() => {
    progressiveJobIdRef.current = progressiveInfo.jobId;
  }, [progressiveInfo.jobId]);

  // Pistas de Audio y Subtítulos
  const [audioTracks, setAudioTracks] = useState([]);
  const [currentAudioTrack, setCurrentAudioTrack] = useState(0);
  const [subtitleTracks, setSubtitleTracks] = useState([]);
  const [currentSubtitleTrack, setCurrentSubtitleTrack] = useState(-1); // -1 = Desactivado

  // Telemetría en tiempo real: Invocación en bloque superior sin condiciones ni alerts
  const mediaTitle = currentEpisode
    ? `${title?.name || 'Serie'} - T${currentEpisode.season_number || 1}:E${currentEpisode.episode_number || 1} ${currentEpisode.name || ''}`
    : (title?.name || 'Película');

  const mediaPoster = resolvePosterUrl(title?.poster_url || title?.backdrop_url || '');

  useTelemetryHeartbeat({
    mediaType: 'vod',
    mediaId: currentEpisode?.id || resolvedTitleId,
    title: mediaTitle,
    poster: mediaPoster,
    currentTime: () => videoRef.current?.currentTime || currentTime || 0,
    duration: () => videoRef.current?.duration || duration || 0,
    playbackState: isPlaying ? 'playing' : 'paused',
    onRemoteCommand: (command) => {
      if (command === 'pause') {
        videoRef.current?.pause();
        setIsPlaying(false);
      } else if (command === 'resume') {
        videoRef.current?.play().catch(() => {});
        setIsPlaying(true);
      } else if (command === 'stop' || command === 'kick') {
        if (typeof onClose === 'function') onClose();
        else if (typeof onBack === 'function') onBack();
      }
    },
    onBlocked: () => {
      console.warn('[VideoPlayer] El acceso a la transmisión ha sido suspendido para este dispositivo por el administrador.');
      setPlaybackError('El acceso a la transmisión ha sido suspendido para este dispositivo por el administrador.');
      if (typeof onClose === 'function') onClose();
      else if (typeof onBack === 'function') onBack();
    },
    enabled: Boolean(title || resolvedTitleId),
  });

  // Identificación estricta de Serie vs Película: Si es película NUNCA se trata como serie
  const isSeries = useMemo(() => {
    if (title?.type === 'movie' || activeMedia?.type === 'movie') return false;
    return title?.type === 'series' || Boolean(currentEpisode?.title_id);
  }, [title?.type, activeMedia?.type, currentEpisode?.title_id]);

  // Cargar información completa de temporadas y episodios exclusivamente si es una serie legítima
  useEffect(() => {
    const seriesId = title?.id || currentEpisode?.title_id;
    const isNumericSeriesId = seriesId && !String(seriesId).startsWith('ott_') && !isNaN(Number(seriesId));
    if (isSeries && isNumericSeriesId && title?.type !== 'movie') {
      api.get(`/titles/${seriesId}`)
        .then((res) => {
          if (res.data?.title) {
            setFullSeriesData(res.data.title);
          }
        })
        .catch((err) => console.warn('No se pudo cargar la lista completa de episodios:', err));
    } else {
      setFullSeriesData(null);
    }
  }, [isSeries, title?.id, title?.type, currentEpisode?.title_id]);

  // Cerrar el reproductor y redirigir al catálogo inmediatamente si el contenido fue eliminado
  useEffect(() => {
    const handleMediaRemoved = (e) => {
      const { id } = e.detail || {};
      if (!id) return;
      const idStr = String(id);
      if (String(title?.id) === idStr || String(currentEpisode?.id) === idStr) {
        if (typeof onBack === 'function') {
          onBack();
        } else if (typeof onClose === 'function') {
          onClose();
        }
      }
    };
    window.addEventListener('media:removed', handleMediaRemoved);
    return () => window.removeEventListener('media:removed', handleMediaRemoved);
  }, [title?.id, currentEpisode?.id, onBack, onClose]);

  // Token de autorización del servidor para autorizar streams y fragmentos .ts (Punto 2)
  const apiKey = useMemo(() => {
    if (currentEpisode?.api_key) return currentEpisode.api_key;
    if (title?.api_key) return title.api_key;
    const raw = currentEpisode
      ? (currentEpisode.stream_path || currentEpisode.stream_url)
      : (title?.stream_url || title?.stream_path);
    if (raw) {
      try {
        const parsed = new URL(raw, window.location.origin);
        const key = parsed.searchParams.get('api_key');
        if (key) return key;
      } catch (e) {}
    }
    return localStorage.getItem('media_server_api_key') || localStorage.getItem('emby_api_key') || '0fe0eb20e78f431d9fa474e05ab2d82f';
  }, [currentEpisode, title]);

  useEffect(() => {
    if (apiKey) {
      apiKeyRef.current = apiKey;
      window.__FLIXHN_ACTIVE_API_KEY__ = apiKey;
    }
  }, [apiKey]);

  // Lista plana ordenada de temporadas válidas
  const seasonsList = useMemo(() => {
    if (!isSeries || title?.type === 'movie') return [];
    const seasonsData = fullSeriesData?.seasons || title?.seasons;
    if (Array.isArray(seasonsData) && seasonsData.length > 0) {
      return seasonsData
        .filter((s) => {
          const sNum = parseInt(s.season_number, 10);
          return sNum > 0 && !/^(especiales|trailers|temporada\s*0\b)/i.test(s.title || '');
        })
        .sort((a, b) => (parseInt(a.season_number, 10) || 1) - (parseInt(b.season_number, 10) || 1));
    }
    const directEps = fullSeriesData?.episodes || title?.episodes;
    if (Array.isArray(directEps) && directEps.length > 0) {
      const seasonMap = new Map();
      directEps.forEach((ep) => {
        const sNum = parseInt(ep.season_number, 10) || 1;
        if (!seasonMap.has(sNum)) {
          seasonMap.set(sNum, {
            id: sNum,
            season_number: sNum,
            title: `Temporada ${sNum}`,
            episodes: [],
          });
        }
        seasonMap.get(sNum).episodes.push(ep);
      });
      return Array.from(seasonMap.values()).sort((a, b) => a.season_number - b.season_number);
    }
    return [];
  }, [isSeries, fullSeriesData, title]);

  const [selectedSeasonNumber, setSelectedSeasonNumber] = useState(1);

  // Sincronizar automáticamente la temporada seleccionada con el episodio actual
  useEffect(() => {
    if (currentEpisode?.season_number) {
      setSelectedSeasonNumber(Number(currentEpisode.season_number));
    } else if (seasonsList.length > 0) {
      setSelectedSeasonNumber(Number(seasonsList[0].season_number));
    }
  }, [currentEpisode?.season_number, seasonsList]);

  // Lista plana ordenada de episodios para navegación sencilla
  const allEpisodes = useMemo(() => {
    if (!isSeries || title?.type === 'movie') return [];

    const seasonsData = fullSeriesData?.seasons || title?.seasons;
    if (!seasonsData || !Array.isArray(seasonsData) || seasonsData.length === 0) {
      const directEps = fullSeriesData?.episodes || title?.episodes;
      if (directEps && Array.isArray(directEps) && directEps.length > 0) {
        return directEps;
      }
      return currentEpisode ? [currentEpisode] : [];
    }

    const list = [];
    const sortedSeasons = [...seasonsData].sort((a, b) => (parseInt(a.season_number, 10) || 1) - (parseInt(b.season_number, 10) || 1));
    sortedSeasons.forEach((s) => {
      const sNum = parseInt(s.season_number, 10);
      if (sNum === 0 || /^(especiales|trailers|temporada\s*0\b)/i.test(s.title || '')) return;
      if (s.episodes && Array.isArray(s.episodes)) {
        const sortedEps = [...s.episodes]
          .filter((ep) => {
            const epNum = parseInt(ep.episode_number, 10);
            if (!isNaN(epNum) && epNum === 0) return false;
            const epTitle = (ep.title || ep.name || '').trim();
            if (/^(trailer|tráiler|especial\b|cap[ií]tulo\s*0+\b|episodio\s*0+\b)/i.test(epTitle)) return false;
            return true;
          })
          .sort((a, b) => (parseInt(a.episode_number, 10) || 1) - (parseInt(b.episode_number, 10) || 1));

        sortedEps.forEach((ep) => {
          list.push({ ...ep, season_number: s.season_number || 1 });
        });
      }
    });

    if (list.length === 0 && currentEpisode) {
      return [currentEpisode];
    }
    return list;
  }, [isSeries, fullSeriesData, title, currentEpisode]);

  // Episodios de la temporada seleccionada para el selector estilo Netflix
  const currentSeasonEpisodes = useMemo(() => {
    if (!isSeries || title?.type === 'movie') return [];
    if (seasonsList.length === 0) {
      return allEpisodes;
    }
    const targetSeason = seasonsList.find((s) => Number(s.season_number) === Number(selectedSeasonNumber)) || seasonsList[0];
    if (targetSeason && Array.isArray(targetSeason.episodes)) {
      return targetSeason.episodes
        .filter((ep) => {
          const epNum = parseInt(ep.episode_number, 10);
          if (!isNaN(epNum) && epNum === 0) return false;
          const epTitle = (ep.title || ep.name || '').trim();
          if (/^(trailer|tráiler|especial\b|cap[ií]tulo\s*0+\b|episodio\s*0+\b)/i.test(epTitle)) return false;
          return true;
        })
        .sort((a, b) => (parseInt(a.episode_number, 10) || 1) - (parseInt(b.episode_number, 10) || 1))
        .map((ep) => ({ ...ep, season_number: targetSeason.season_number || 1 }));
    }
    return allEpisodes;
  }, [isSeries, title?.type, seasonsList, selectedSeasonNumber, allEpisodes]);

  // Encontrar el siguiente episodio si existe (solo en series)
  const nextEpisode = useMemo(() => {
    if (!isSeries || !currentEpisode || allEpisodes.length <= 1) return null;
    const currentIndex = allEpisodes.findIndex((e) => e.id === currentEpisode.id);
    if (currentIndex !== -1 && currentIndex < allEpisodes.length - 1) {
      return allEpisodes[currentIndex + 1];
    }
    return null;
  }, [isSeries, allEpisodes, currentEpisode]);

  // Determinar la ruta base y parámetros del servidor de medios
  const rawStreamPath = currentEpisode
    ? (currentEpisode.stream_path || currentEpisode.stream_url)
    : (title?.stream_url || title?.stream_path);
  const defaultMediaBase = `${window.location.protocol}//${window.location.hostname}:7000/media`;
  const streamBase = import.meta.env.VITE_STREAM_URL || defaultMediaBase;

  const isDownloadedOtt = Boolean(
    (title?.provider && title.provider !== 'local' && title.provider !== 'emby') ||
    (title?.stream_path && (title.stream_path.includes('storage/media/') || title.stream_path.includes('/storage/media/'))) ||
    (activeMedia?.stream_path && (activeMedia.stream_path.includes('storage/media/') || activeMedia.stream_path.includes('/storage/media/'))) ||
    progressiveInfo?.active ||
    isDownloading
  );

  // Extraer el ID de ítem del servidor de medios (Emby Item ID)
  const targetItemId = useMemo(() => {
    if (isDownloadedOtt) return null;
    const media = currentEpisode || title;
    if (
      media?.provider === 'local' ||
      media?.source_type === 'local' ||
      (media?.source_path && (media.source_path.startsWith('/mnt/') || media.source_path.startsWith('/storage/'))) ||
      (media?.file_path && (media.file_path.startsWith('/mnt/') || media.file_path.startsWith('/storage/')))
    ) {
      return null;
    }

    if (currentEpisode) {
      if (currentEpisode.emby_id && currentEpisode.emby_id !== 'undefined' && currentEpisode.emby_id !== 'null') {
        return currentEpisode.emby_id;
      }
      const epPath = currentEpisode.stream_path || currentEpisode.stream_url || '';
      const m = epPath.match(/\/Videos\/([a-zA-Z0-9_-]+)/i) || epPath.match(/\/Items\/([a-zA-Z0-9_-]+)/i);
      if (m && m[1] !== 'undefined' && m[1] !== 'null') return m[1];
    }
    if (title) {
      if (title.emby_id && title.emby_id !== 'undefined' && title.emby_id !== 'null') {
        return title.emby_id;
      }
      if (title.source_path) {
        const m = title.source_path.match(/remote:\/\/([a-zA-Z0-9_-]+)/i);
        if (m && m[1] !== 'undefined' && m[1] !== 'null') return m[1];
      }
      const tPath = title.stream_path || title.stream_url || '';
      const m = tPath.match(/\/Videos\/([a-zA-Z0-9_-]+)/i) || tPath.match(/\/Items\/([a-zA-Z0-9_-]+)/i);
      if (m && m[1] !== 'undefined' && m[1] !== 'null') return m[1];
    }
    return null;
  }, [title, currentEpisode, isDownloadedOtt]);

  const serverHost = useMemo(() => {
    if (rawStreamPath && rawStreamPath.startsWith('http')) {
      try {
        const parsed = new URL(rawStreamPath);
        return `${parsed.protocol}//${parsed.host}`;
      } catch (e) {}
    }
    const custom = localStorage.getItem('media_server_url') || localStorage.getItem('emby_server_url');
    if (custom) return custom;
    return window.location.origin;
  }, [rawStreamPath]);

  const isOtt = isDownloadedOtt || (!activeMedia?.emby_id && !targetItemId);
  const ottStreamUrl = activeMedia?.id ? `${API_BASE_URL}/api/media/${activeMedia.id}/stream` : '';

  // Resolución de URL de video: valida si el item posee emby_id antes de construir URL de Emby
  const streamUrl = useMemo(() => {
    const media = currentEpisode || title;
    if (!media) return '';

    // Si media.stream_path ya es una ruta /api/stream/...
    if (media.stream_path && media.stream_path.startsWith('/api/stream/')) {
      return `${window.location.origin}${media.stream_path}`;
    }

    // Si es contenido local directo comprobado, usar los endpoints nativos de streaming de FlixHN
    if (media.source_type === 'local' || media.provider === 'local' || media.is_local || media.is_available_locally) {
      if (currentEpisode?.id) {
        return `${window.location.origin}/api/stream/episode/${currentEpisode.id}`;
      }
      if (title?.id) {
        return `${window.location.origin}/api/stream/title/${title.id}`;
      }
    }

    // Si posee emby_id válido, construir la URL de Emby
    if (targetItemId) {
      let url = rawStreamPath && rawStreamPath.startsWith('http')
        ? rawStreamPath
        : `${streamBase.replace(/\/$/, '')}/${(rawStreamPath || '').replace(/^\//, '')}`;

      if (apiKey && !url.includes('api_key=')) {
        const sep = url.includes('?') ? '&' : '?';
        url = `${url}${sep}api_key=${encodeURIComponent(apiKey)}`;
      }
      return url;
    }

    // Fallback estándar
    let mediaUrl = media.stream_url;
    if (!mediaUrl || mediaUrl.includes('/undefined') || (mediaUrl.startsWith('/media/') && !mediaUrl.startsWith('/api/'))) {
      if (currentEpisode?.id) {
        mediaUrl = `/api/episodes/${currentEpisode.id}/stream`;
      } else if (media.id) {
        mediaUrl = `/api/media/${media.id}/stream`;
      }
    }

    if (mediaUrl) {
      if (mediaUrl.startsWith('http://') || mediaUrl.startsWith('https://')) {
        return mediaUrl;
      }
      const cleanPath = mediaUrl.startsWith('/') ? mediaUrl : `/${mediaUrl}`;
      return `${window.location.origin}${cleanPath}`;
    }

    if (media.file_path) {
      return media.file_path;
    }

    return '';
  }, [currentEpisode, title, targetItemId, rawStreamPath, streamBase, apiKey]);

  // Formateador de tiempo HH:MM:SS
  const formatTime = (timeInSeconds) => {
    if (isNaN(timeInSeconds) || timeInSeconds < 0) return '00:00';
    const hrs = Math.floor(timeInSeconds / 3600);
    const mins = Math.floor((timeInSeconds % 3600) / 60);
    const secs = Math.floor(timeInSeconds % 60);
    if (hrs > 0) {
      return `${hrs}:${mins < 10 ? '0' : ''}${mins}:${secs < 10 ? '0' : ''}${secs}`;
    }
    return `${mins < 10 ? '0' : ''}${mins}:${secs < 10 ? '0' : ''}${secs}`;
  };

  // Sincronizar progreso con el Backend
  const syncProgress = useCallback(async (currentSecs, totalSecs) => {
    if (!activeProfile || !resolvedTitleId || !currentSecs || !totalSecs) return;
    try {
      await api.post('/playback/progress', {
        profile_id: activeProfile.id,
        title_id: resolvedTitleId,
        episode_id: currentEpisode ? currentEpisode.id : null,
        current_seconds: Math.floor(currentSecs),
        duration_seconds: Math.floor(totalSecs),
      });
    } catch (e) {
      // Ignorar errores silenciosamente
    }
  }, [activeProfile, resolvedTitleId, currentEpisode]);

  // URL resuelta para streams DRM (prioriza la prop drmUrl)
  const resolvedDrmUrl = useMemo(() => {
    return (
      drmUrl ||
      activeMedia?.drm_url ||
      activeMedia?.drmUrl ||
      title?.drm_url ||
      title?.drmUrl ||
      streamUrl ||
      ''
    );
  }, [drmUrl, activeMedia?.drm_url, activeMedia?.drmUrl, title?.drm_url, title?.drmUrl, streamUrl]);

  // Resuelve la URL HLS reproducible a partir de hls_path, hls_playlist_url o stream_url
  const resolveHlsStreamUrl = useCallback((payload, fallbackJobId) => {
    const job = payload?.job || {};
    const rawHlsPath = payload?.hls_path || job.hls_path || null;
    const playlistUrl = payload?.hls_playlist_url || job.hls_playlist_url || null;
    const streamUrlCandidate = payload?.stream_url || null;

    const toAbsoluteUrl = (candidate) => {
      if (!candidate || typeof candidate !== 'string') return null;
      if (/^https?:\/\//i.test(candidate)) return candidate;
      if (candidate.startsWith('/')) return `${API_BASE_URL}${candidate}`;
      return null;
    };

    if (rawHlsPath && typeof rawHlsPath === 'string') {
      if (/^https?:\/\//i.test(rawHlsPath) || rawHlsPath.startsWith('/api/')) {
        return toAbsoluteUrl(rawHlsPath);
      }
      if (playlistUrl) {
        return toAbsoluteUrl(playlistUrl);
      }
      const normalizedPath = rawHlsPath.replace(/\\/g, '/');
      const liveMatch = normalizedPath.match(/hls_live\/([^/]+)\/?$/i);
      if (liveMatch && liveMatch[1]) {
        return `${API_BASE_URL}/api/streaming/hls/${liveMatch[1]}/playlist.m3u8`;
      }
      if (normalizedPath.endsWith('.m3u8')) {
        return toAbsoluteUrl(normalizedPath.startsWith('/') ? normalizedPath : `/${normalizedPath}`);
      }
    }

    if (playlistUrl) {
      return toAbsoluteUrl(playlistUrl);
    }

    if (streamUrlCandidate && (streamUrlCandidate.includes('.m3u8') || streamUrlCandidate.includes('/hls/'))) {
      return toAbsoluteUrl(streamUrlCandidate);
    }

    if (fallbackJobId) {
      return `${API_BASE_URL}/api/streaming/hls/${fallbackJobId}/playlist.m3u8`;
    }

    return toAbsoluteUrl(streamUrlCandidate);
  }, [API_BASE_URL]);

  // Carga un stream HLS (hls.js o soporte nativo Safari) a nivel de componente
  const loadHlsStream = useCallback((hlsSourceUrl, resumeSeconds = 0, isCancelledCheck = () => false) => {
    const video = videoRef.current;
    if (!video || !hlsSourceUrl || isCancelledCheck()) return;

    cleanupMediaInstance();
    setPlaybackMode('hls');
    setPlaybackError(null);

    if (Hls.isSupported()) {
      const hls = new Hls({
        capLevelToPlayerSize: true,
        autoStartLoad: true,
        loader: EmbyHlsLoader,
        fLoader: EmbyHlsLoader,
        pLoader: EmbyHlsLoader,
        xhrSetup: function (xhr) {
          const token = window.__FLIXHN_ACTIVE_API_KEY__ || apiKeyRef.current;
          if (token) {
            xhr.setRequestHeader('X-Emby-Token', token);
            xhr.setRequestHeader('X-MediaBrowser-Token', token);
          }
        },
      });
      hlsRef.current = hls;

      hls.loadSource(hlsSourceUrl);
      hls.attachMedia(video);

      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        if (isCancelledCheck()) return;
        setIsLoading(false);

        if (hls.levels && hls.levels.length > 0) {
          const lvls = hls.levels.map((lvl, index) => {
            const h = lvl.height || 0;
            let label = h > 0 ? `${h}p` : `${Math.round((lvl.bitrate || 0) / 1000)}k`;
            if (h >= 2160) label = '4K (2160p)';
            else if (h >= 1440) label = '2K (1440p)';
            else if (h >= 1080) label = '1080p';
            else if (h >= 720) label = '720p';
            else if (h >= 480) label = '480p';
            return { id: index, height: h, bitrate: lvl.bitrate, label };
          });
          setQualityLevels(lvls);
          const current = hls.currentLevel;
          if (current >= 0 && lvls[current]) {
            setActiveResolution(lvls[current].label);
          } else if (lvls[0]) {
            setActiveResolution(lvls[0].label);
          }
        }

        if (hls.audioTracks && hls.audioTracks.length > 0) {
          setAudioTracks(hls.audioTracks.map((t, idx) => ({
            id: idx,
            name: t.name || `Pista ${idx + 1}`,
            lang: t.lang || 'es',
          })));
          setCurrentAudioTrack(hls.audioTrack || 0);
        }

        if (hls.subtitleTracks && hls.subtitleTracks.length > 0) {
          setSubtitleTracks(hls.subtitleTracks.map((s, idx) => ({
            id: idx,
            name: s.name || `Subtítulo ${idx + 1}`,
          })));
        }

        if (resumeSeconds > 0) {
          video.currentTime = resumeSeconds;
        }

        video.playbackRate = playbackSpeedRef.current;
        video.play().then(() => {
          if (!isCancelledCheck()) setIsPlaying(true);
        }).catch(() => {});
      });

      hls.on(Hls.Events.LEVEL_SWITCHED, (event, data) => {
        if (hls.levels && hls.levels[data.level]) {
          const h = hls.levels[data.level].height || 0;
          let label = h > 0 ? `${h}p` : 'Auto';
          if (h >= 2160) label = '4K';
          else if (h >= 1080) label = '1080p';
          else if (h >= 720) label = '720p';
          else if (h >= 480) label = '480p';
          setActiveResolution(label);
        }
      });

      let mediaRecoveryCount = 0;
      hls.on(Hls.Events.ERROR, (event, data) => {
        if (data.fatal) {
          switch (data.type) {
            case Hls.ErrorTypes.NETWORK_ERROR:
              console.warn('Error de red HLS fatal, reintentando carga...', data);
              hls.startLoad();
              break;
            case Hls.ErrorTypes.MEDIA_ERROR:
              mediaRecoveryCount++;
              if (mediaRecoveryCount === 1) {
                console.warn('Error de medios HLS (intento 1/2), recuperando...');
                hls.recoverMediaError();
              } else if (mediaRecoveryCount === 2) {
                console.warn('Error de medios HLS (intento 2/2), intercambiando audio codec...');
                hls.swapAudioCodec();
                hls.recoverMediaError();
              } else {
                console.warn('Falla irrecuperable en HLS MSE. Conmutando automáticamente a stream progresivo MP4 directo...');
                const activeFallbackJobId = downloadJobIdRef.current || progressiveJobIdRef.current;
                const fallbackUrl =
                  fallbackProgressiveUrlRef.current ||
                  (activeFallbackJobId ? `${API_BASE_URL}/api/streaming/progressive/${activeFallbackJobId}` : null);
                if (fallbackUrl && videoRef.current) {
                  switchToProgressiveFallback(fallbackUrl);
                } else {
                  setIsLoading(false);
                  setPlaybackError('Error de decodificación en el flujo HLS.');
                }
              }
              break;
            default:
              console.warn('Error HLS fatal no recuperable:', data);
              const defaultFallbackJobId = downloadJobIdRef.current || progressiveJobIdRef.current;
              const fallbackUrl =
                fallbackProgressiveUrlRef.current ||
                (defaultFallbackJobId ? `${API_BASE_URL}/api/streaming/progressive/${defaultFallbackJobId}` : null);
              if (fallbackUrl && videoRef.current) {
                switchToProgressiveFallback(fallbackUrl);
              } else {
                setIsLoading(false);
                setPlaybackError('No se pudo procesar la transmisión desde el servidor de medios.');
              }
              break;
          }
        }
      });
    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
      video.src = hlsSourceUrl;
      video.addEventListener('loadedmetadata', () => {
        if (isCancelledCheck()) return;
        setIsLoading(false);
        if (resumeSeconds > 0) video.currentTime = resumeSeconds;
        video.playbackRate = playbackSpeedRef.current;
        video.play().then(() => {
          if (!isCancelledCheck()) setIsPlaying(true);
        }).catch(() => {});
      }, { once: true });
    }
  }, [API_BASE_URL, cleanupMediaInstance, switchToProgressiveFallback]);

  // Configura el <video ref={videoRef}> con la fuente progresiva /api/streaming/progressive/{downloadJobId}
  const attachProgressiveStream = useCallback((jobId) => {
    const video = videoRef.current;
    if (!video || !jobId) return;

    const progressiveUrl = `${API_BASE_URL}/api/streaming/progressive/${jobId}`;
    if (progressiveSourceLoadedRef.current === progressiveUrl && video.src) {
      return;
    }

    progressiveSourceLoadedRef.current = progressiveUrl;
    hasFallenBackToProgressiveRef.current = false;
    fallbackProgressiveUrlRef.current = `${progressiveUrl}?transcode=1`;

    cleanupHls();
    cleanupShaka();
    setPlaybackError(null);
    setPlaybackMode('direct');
    setSourceType('LOCAL-DIRECT');

    video.src = progressiveUrl;
    video.load();
    video.play()
      .then(() => {
        setIsPlaying(true);
        setIsLoading(false);
      })
      .catch((err) => {
        console.warn('[VideoPlayer][FlixGrab] Reproducción progresiva esperando interacción del usuario:', err?.name);
        setIsLoading(false);
      });
  }, [API_BASE_URL, cleanupHls, cleanupShaka]);

  // Consulta el estado del trabajo FlixGrab mediante GET /api/download/{downloadJobId}/status
  const checkDownloadStatus = useCallback(async (jobId) => {
    if (!jobId) return null;

    try {
      const res = await api.get(`/download/${jobId}/status`);
      const data = res.data || {};
      const job = data.job || {};

      const resolvedJobId = data.job_id || job.job_id || job.id || data.id || jobId;
      const rawStatus = String(data.status || job.status || '').toUpperCase();
      const rawProgress = Number(data.progress ?? job.progress ?? 0);
      const safeProgress = Number.isFinite(rawProgress) ? Math.max(0, Math.min(100, rawProgress)) : 0;

      if (resolvedJobId) {
        setDownloadJobId((prev) => (prev !== resolvedJobId ? resolvedJobId : prev));
      }
      setDownloadProgress(safeProgress);
      setDownloadPhase(rawStatus);

      const progressiveUrl = `${API_BASE_URL}/api/streaming/progressive/${resolvedJobId}`;
      setProgressiveInfo((prev) => ({
        ...prev,
        active: ['QUEUED', 'DOWNLOADING', 'PROCESSING'].includes(rawStatus),
        jobId: resolvedJobId,
        status: rawStatus || prev.status,
        progress: safeProgress,
        downloadSpeed: data.download_speed || job.download_speed || prev.downloadSpeed || '0.0 MB/s',
        eta: data.eta || job.eta || prev.eta || '--:--',
        segmentsReady: data.segments_ready ?? job.segments_ready ?? prev.segmentsReady ?? 0,
        canPlayProgressive: Boolean(
          data.can_play_progressive ??
          job.can_play_progressive ??
          ['DOWNLOADING', 'PROCESSING', 'READY'].includes(rawStatus)
        ),
        streamUrl: progressiveUrl,
      }));

      if (rawStatus === 'READY') {
        if (downloadPollIntervalRef.current) {
          clearInterval(downloadPollIntervalRef.current);
          downloadPollIntervalRef.current = null;
        }
        setDownloadProgress(100);
        setDownloadStatus('ready');
        setDownloadError(null);
        setIsDownloading(false);

        const hlsUrl = resolveHlsStreamUrl(data, resolvedJobId);
        if (hlsUrl && hlsSourceLoadedRef.current !== hlsUrl) {
          hlsSourceLoadedRef.current = hlsUrl;
          fallbackProgressiveUrlRef.current = progressiveUrl;
          const resumeAt = videoRef.current?.currentTime > 0 ? videoRef.current.currentTime : 0;
          setSourceType('LOCAL-HLS');
          loadHlsStream(hlsUrl, resumeAt);
        }
      } else if (rawStatus === 'DOWNLOADING' || rawStatus === 'PROCESSING') {
        setDownloadStatus('downloading');
        setDownloadError(null);
        setIsDownloading(true);
        // Reproducción progresiva inmediata mientras continúa la descarga en segundo plano
        attachProgressiveStream(resolvedJobId);
      } else if (rawStatus === 'QUEUED') {
        setDownloadStatus('downloading');
        setDownloadError(null);
        setIsDownloading(true);
      } else if (rawStatus === 'ERROR' || rawStatus === 'FAILED' || rawStatus === 'CANCELLED') {
        if (downloadPollIntervalRef.current) {
          clearInterval(downloadPollIntervalRef.current);
          downloadPollIntervalRef.current = null;
        }
        setIsDownloading(false);
        setDownloadStatus('error');
        setIsLoading(false);
        setDownloadError(
          data.error_message ||
          job.error_message ||
          data.message ||
          'Ocurrió un error durante la descarga en el motor FlixGrab.'
        );
      }

      return data;
    } catch (err) {
      console.error('[VideoPlayer][FlixGrab] Error consultando estado de descarga:', err);
      const errMsg = err?.response?.data?.message || 'Error al consultar el estado de la descarga FlixGrab.';
      if (err?.response?.status === 404 || err?.response?.status >= 500) {
        if (downloadPollIntervalRef.current) {
          clearInterval(downloadPollIntervalRef.current);
          downloadPollIntervalRef.current = null;
        }
        setIsDownloading(false);
        setDownloadStatus('error');
        setIsLoading(false);
        setDownloadError(errMsg);
      }
      return null;
    }
  }, [API_BASE_URL, attachProgressiveStream, loadHlsStream, resolveHlsStreamUrl]);

  // Polling de estado cada 2 segundos mientras isDownloading es true
  useEffect(() => {
    if (!isDownloading || !downloadJobId) {
      if (downloadPollIntervalRef.current) {
        clearInterval(downloadPollIntervalRef.current);
        downloadPollIntervalRef.current = null;
      }
      return;
    }

    // Consulta inmediata y sondeo periódico cada 2 segundos
    checkDownloadStatus(downloadJobId);

    downloadPollIntervalRef.current = setInterval(() => {
      checkDownloadStatus(downloadJobId);
    }, 2000);

    return () => {
      if (downloadPollIntervalRef.current) {
        clearInterval(downloadPollIntervalRef.current);
        downloadPollIntervalRef.current = null;
      }
    };
  }, [isDownloading, downloadJobId, checkDownloadStatus]);

  // Función handlePlayClick actualizada para integrar el Motor de Clon FlixGrab
  const handlePlayClick = useCallback(async () => {
    const video = videoRef.current;

    // Si ya hay un video cargado y listo (local, DRM o descarga completada), reanudar reproducción
    if (
      video &&
      video.src &&
      !video.error &&
      (downloadStatus === 'ready' || (!currentDownloadUrl && !downloadJobId && downloadStatus !== 'error'))
    ) {
      try {
        await video.play();
        setIsPlaying(true);
      } catch (err) {
        console.warn('[VideoPlayer] No se pudo iniciar/reanudar la reproducción:', err?.name);
      }
      return;
    }

    // Si ya hay un job de descarga activo, consultar su estado
    if (downloadJobId && downloadStatus !== 'error') {
      await checkDownloadStatus(downloadJobId);
      if (video && video.src && video.paused) {
        video.play().then(() => setIsPlaying(true)).catch(() => {});
      }
      return;
    }

    // Si no hay job activo, solicitar la descarga a POST /api/download/request
    const targetDownloadUrl = currentDownloadUrl || activeMedia?.stream_url || title?.stream_url || '';
    if (!targetDownloadUrl && !resolvedTitleId) {
      if (video && video.src) {
        video.play().then(() => setIsPlaying(true)).catch(() => {});
      }
      return;
    }

    try {
      setDownloadError(null);
      setPlaybackError(null);
      setDownloadStatus('downloading');
      setDownloadPhase('QUEUED');
      setDownloadProgress(0);
      setIsDownloading(true);
      progressiveSourceLoadedRef.current = null;
      hlsSourceLoadedRef.current = null;

      const res = await api.post('/download/request', {
        title_id: resolvedTitleId,
        download_url: targetDownloadUrl,
        source_url: targetDownloadUrl,
        content_id: resolvedTitleId ? String(resolvedTitleId) : (activeMedia?.id ? String(activeMedia.id) : undefined),
        title: activeMedia?.name || activeMedia?.title || title?.name,
        provider: activeMedia?.provider || title?.provider || 'flixgrab',
      });

      const data = res.data || {};
      const job = data.job || {};
      const returnedJobId = data.job_id || job.job_id || job.id || data.id || null;

      if (!returnedJobId) {
        throw new Error(data.message || 'El servidor no retornó un jobId válido.');
      }

      const initialStatus = String(data.status || job.status || 'QUEUED').toUpperCase();
      const initialProgress = Number(data.progress ?? job.progress ?? 0);
      const safeProgress = Number.isFinite(initialProgress) ? Math.max(0, Math.min(100, initialProgress)) : 0;

      setDownloadJobId(returnedJobId);
      setDownloadProgress(safeProgress);
      setDownloadPhase(initialStatus);

      if (initialStatus === 'READY') {
        setIsDownloading(false);
        setDownloadStatus('ready');
        const hlsUrl = resolveHlsStreamUrl(data, returnedJobId);
        if (hlsUrl) {
          hlsSourceLoadedRef.current = hlsUrl;
          setSourceType('LOCAL-HLS');
          loadHlsStream(hlsUrl, 0);
        }
      } else {
        setIsDownloading(true);
        setDownloadStatus('downloading');
        if (initialStatus === 'DOWNLOADING' || initialStatus === 'PROCESSING') {
          attachProgressiveStream(returnedJobId);
        }
      }
    } catch (err) {
      console.error('[VideoPlayer][FlixGrab] Error en POST /api/download/request:', err);
      setIsDownloading(false);
      setDownloadStatus('error');
      setDownloadPhase('ERROR');
      setIsLoading(false);
      setDownloadError(
        err?.response?.data?.message ||
        err?.message ||
        'No se pudo iniciar la descarga con el motor FlixGrab.'
      );
    }
  }, [
    activeMedia?.id,
    activeMedia?.name,
    activeMedia?.provider,
    activeMedia?.stream_url,
    activeMedia?.title,
    attachProgressiveStream,
    checkDownloadStatus,
    currentDownloadUrl,
    downloadJobId,
    downloadStatus,
    loadHlsStream,
    resolveHlsStreamUrl,
    resolvedTitleId,
    title?.name,
    title?.provider,
    title?.stream_url,
  ]);

  // Inicialización de Reproducción (Shaka Player para DRM o HLS.js / Direct Play para streams estándar)
  useEffect(() => {
    const video = videoRef.current;
    if (!video) return;
    if (!streamUrl && !targetItemId && !(isDrmContent && resolvedDrmUrl)) {
      if (currentDownloadUrl) {
        setIsLoading(false);
      }
      return;
    }

    let resumeSeconds = initialTime || 0;
    let isCancelled = false;

    setIsLoading(true);
    setIsDrmLoading(false);
    setLoadingMessage('');
    setPlaybackError(null);

    cleanupMediaInstance();

    // Inicializador de Shaka Player para contenido protegido con DRM (Widevine en Chrome/Firefox, FairPlay en Safari)
    const startDrmPlayback = async (drmSourceUrl) => {
      if (isCancelled || !videoRef.current) return;

      if (!drmSourceUrl) {
        setIsLoading(false);
        setIsDrmLoading(false);
        setLoadingMessage('');
        setPlaybackError('No se proporcionó una URL de stream DRM válida (drmUrl).');
        return;
      }

      cleanupMediaInstance();
      setPlaybackMode('drm');
      setSourceType(propSourceType || 'DRM-HLS');
      setPlaybackError(null);
      setIsLoading(true);
      setIsDrmLoading(true);
      setLoadingMessage('Cargando licencia DRM...');

      try {
        // Instalar polyfills requeridos por Shaka Player para EME/MSE
        shaka.polyfill.installAll();

        if (!shaka.Player.isBrowserSupported()) {
          throw {
            category: shaka.util.Error.Category.DRM,
            code: 6001,
            message: 'Este navegador no soporta la reproducción protegida DRM (Shaka Player / EME).',
          };
        }

        const player = new shaka.Player();
        shakaRef.current = player;

        const handleShakaErrorEvent = (event) => {
          if (isCancelled) return;
          const shakaErr = event?.detail || event;
          console.error('[VideoPlayer][Shaka DRM] Error en sesión DRM:', shakaErr);
          setIsLoading(false);
          setIsDrmLoading(false);
          setLoadingMessage('');
          setPlaybackError(formatShakaError(shakaErr));
        };

        const handleShakaBuffering = (event) => {
          if (isCancelled) return;
          setIsLoading(Boolean(event?.buffering));
        };

        const handleShakaAdaptation = () => {
          if (isCancelled || !shakaRef.current) return;
          const activeTrack = shakaRef.current.getVariantTracks().find((t) => t.active);
          if (activeTrack?.height) {
            const h = activeTrack.height;
            let label = `${h}p`;
            if (h >= 2160) label = '4K';
            else if (h >= 1080) label = '1080p';
            else if (h >= 720) label = '720p';
            else if (h >= 480) label = '480p';
            setActiveResolution(label);
          }
        };

        player.addEventListener('error', handleShakaErrorEvent);
        player.addEventListener('buffering', handleShakaBuffering);
        player.addEventListener('adaptation', handleShakaAdaptation);

        await player.attach(video);
        if (isCancelled) {
          cleanupShaka();
          return;
        }

        // Detectar sistema DRM nativo del navegador: FairPlay en Safari, Widevine en Chrome/Firefox/Edge
        let support = null;
        try {
          support = await shaka.Player.probeSupport();
        } catch (probeErr) {
          console.debug('[VideoPlayer][Shaka DRM] probeSupport omitido:', probeErr);
        }

        const isSafari =
          /^((?!chrome|android).)*safari/i.test(navigator.userAgent) ||
          Boolean(support?.drm?.['com.apple.fps'] || support?.drm?.['com.apple.fps.1_0']);

        const defaultAdvancedDrm = {
          'com.widevine.alpha': {
            videoRobustness: ['SW_SECURE_CRYPTO'],
            audioRobustness: ['SW_SECURE_CRYPTO'],
          },
          'com.apple.fps': {
            videoRobustness: [],
            audioRobustness: [],
          },
          'com.microsoft.playready': {
            videoRobustness: ['SW_SECURE_CRYPTO'],
            audioRobustness: ['SW_SECURE_CRYPTO'],
          },
        };

        const shakaDrmConfiguration = {
          retryParameters: {
            maxAttempts: 4,
            baseDelay: 1000,
            backoffFactor: 2,
            fuzzFactor: 0.5,
          },
          defaultVideoRobustnessForWidevine: 'SW_SECURE_CRYPTO',
          defaultAudioRobustnessForWidevine: 'SW_SECURE_CRYPTO',
          preferredKeySystems: isSafari
            ? ['com.apple.fps', 'com.apple.fps.1_0', 'com.widevine.alpha']
            : ['com.widevine.alpha', 'com.microsoft.playready', 'com.apple.fps'],
          advanced: {
            ...defaultAdvancedDrm,
            ...(drmConfig?.advanced || {}),
          },
        };

        // Incorporar servidores de licencia o clearKeys opcionales si el padre los provee
        if (drmConfig?.servers && Object.keys(drmConfig.servers).length > 0) {
          shakaDrmConfiguration.servers = drmConfig.servers;
        }
        if (drmConfig?.clearKeys && Object.keys(drmConfig.clearKeys).length > 0) {
          shakaDrmConfiguration.clearKeys = drmConfig.clearKeys;
        }

        player.configure({
          drm: shakaDrmConfiguration,
          abr: {
            enabled: true,
          },
          streaming: {
            bufferingGoal: 30,
            rebufferingGoal: 2,
            retryParameters: {
              maxAttempts: 4,
              baseDelay: 1000,
              backoffFactor: 2,
            },
          },
        });

        // Filtro opcional de red para credenciales o cabeceras de autorización en peticiones de licencia
        const networkingEngine = player.getNetworkingEngine();
        if (networkingEngine && (drmConfig?.headers || drmConfig?.withCredentials)) {
          networkingEngine.registerRequestFilter((type, request) => {
            if (drmConfig.withCredentials) {
              request.allowCrossSiteCredentials = true;
            }
            if (drmConfig.headers) {
              const isLicense = type === shaka.net.NetworkingEngine.RequestType.LICENSE;
              if (isLicense || drmConfig.applyHeadersToAllRequests) {
                Object.entries(drmConfig.headers).forEach(([headerName, headerValue]) => {
                  request.headers[headerName] = headerValue;
                });
              }
            }
          });
        }

        // Cargar el stream protegido (ej. HLS protegido .m3u8 o DASH .mpd) y adquirir licencia DRM
        await player.load(drmSourceUrl, resumeSeconds > 0 ? resumeSeconds : null);

        if (isCancelled) {
          cleanupShaka();
          return;
        }

        // Poblar niveles de calidad desde Shaka Player
        const variants = player.getVariantTracks() || [];
        if (variants.length > 0) {
          const uniqueByHeight = new Map();
          variants.forEach((v) => {
            const key = v.height || v.bandwidth || v.id;
            const existing = uniqueByHeight.get(key);
            if (!existing || (v.bandwidth || 0) > (existing.bandwidth || 0)) {
              uniqueByHeight.set(key, v);
            }
          });

          const lvls = Array.from(uniqueByHeight.values())
            .sort((a, b) => (b.height || 0) - (a.height || 0))
            .map((v) => {
              const h = v.height || 0;
              let label = h > 0 ? `${h}p` : `${Math.round((v.bandwidth || 0) / 1000)}k`;
              if (h >= 2160) label = '4K (2160p)';
              else if (h >= 1440) label = '2K (1440p)';
              else if (h >= 1080) label = '1080p';
              else if (h >= 720) label = '720p';
              else if (h >= 480) label = '480p';
              return { id: v.id, height: h, bitrate: v.bandwidth, label };
            });

          setQualityLevels(lvls);
          setSelectedQuality(-1);

          const activeVariant = variants.find((v) => v.active) || Array.from(uniqueByHeight.values())[0];
          if (activeVariant?.height) {
            setActiveResolution(activeVariant.height >= 2160 ? '4K' : `${activeVariant.height}p`);
          }
        }

        // Poblar pistas de audio desde Shaka Player
        const shakaAudios = typeof player.getAudioTracks === 'function' ? player.getAudioTracks() : [];
        if (shakaAudios.length > 0) {
          setAudioTracks(
            shakaAudios.map((t, idx) => ({
              id: t.id ?? idx,
              name: t.label || (t.language ? `${t.language.toUpperCase()}${t.channelsCount ? ` (${t.channelsCount}ch)` : ''}` : `Pista ${idx + 1}`),
              lang: t.language || 'es',
            }))
          );
          const activeAudio = shakaAudios.find((t) => t.active);
          if (activeAudio) {
            setCurrentAudioTrack(activeAudio.id);
          }
        }

        // Poblar subtítulos desde Shaka Player
        const shakaTexts = typeof player.getTextTracks === 'function' ? player.getTextTracks() : [];
        if (shakaTexts.length > 0) {
          setSubtitleTracks(
            shakaTexts.map((s, idx) => ({
              id: s.id ?? idx,
              name: s.label || (s.language ? s.language.toUpperCase() : `Subtítulo ${idx + 1}`),
            }))
          );
          const activeText = shakaTexts.find((s) => s.active);
          setCurrentSubtitleTrack(activeText ? activeText.id : -1);
        }

        setIsDrmLoading(false);
        setLoadingMessage('');
        setIsLoading(false);

        video.playbackRate = playbackSpeed;
        video.play().then(() => {
          if (!isCancelled) setIsPlaying(true);
        }).catch((playErr) => {
          console.warn('[VideoPlayer][Shaka DRM] Autoplay esperando interacción del usuario:', playErr?.name);
        });
      } catch (err) {
        if (isCancelled) return;
        console.error('[VideoPlayer][Shaka DRM] Error cargando stream DRM o licencia:', err);
        cleanupShaka();
        setIsDrmLoading(false);
        setLoadingMessage('');
        setIsLoading(false);
        setPlaybackError(formatShakaError(err));
      }
    };

    // Inicializador de HLS.js con loader autenticado e inyección de token en cada fragmento .ts
    const startHlsPlayback = (hlsSourceUrl) => {
      if (isCancelled || !videoRef.current) return;

      // REGLA: Si la URL es stream local y no termina en .m3u8, NO usar hls.js ni mpegts.js; asignar directamente a src nativo
      if (hlsSourceUrl && (hlsSourceUrl.includes('/api/stream/title/') || hlsSourceUrl.includes('/api/stream/episode/') || hlsSourceUrl.includes('/api/media/') || hlsSourceUrl.includes('/api/episodes/')) && !hlsSourceUrl.includes('.m3u8')) {
        cleanupMediaInstance();
        setPlaybackMode('direct');
        video.src = hlsSourceUrl;
        video.addEventListener('loadedmetadata', handleReady, { once: true });
        video.addEventListener('error', handleNativeError, { once: true });
        video.load();
        video.play().catch(() => {});
        return;
      }

      loadHlsStream(hlsSourceUrl, resumeSeconds, () => isCancelled);
    };

    
    // Sincroniza cualquier descarga FlixGrab detectada en initializeStream con el estado unificado y el polling useEffect
    const startProgressivePolling = (jobId, initialStreamUrl = null, initialStatus = 'DOWNLOADING', initialProgress = 0) => {
      if (!jobId || isCancelled) return;
      const upperStatus = String(initialStatus || 'DOWNLOADING').toUpperCase();
      setDownloadJobId(jobId);
      setDownloadProgress(Number.isFinite(Number(initialProgress)) ? Number(initialProgress) : 0);
      setDownloadPhase(upperStatus);
      setDownloadError(null);
      setDownloadStatus('downloading');
      setIsDownloading(true);
      if (upperStatus === 'DOWNLOADING' || upperStatus === 'PROCESSING') {
        attachProgressiveStream(jobId);
      } else if (initialStreamUrl && !video.src) {
        fallbackProgressiveUrlRef.current = `${API_BASE_URL}/api/streaming/progressive/${jobId}`;
      }
    };

    // handleCancelDownload está disponible a nivel de componente

    const initializeStream = async () => {
      // 1. Reanudar progreso previo
      const isNumericTitleId = resolvedTitleId && !String(resolvedTitleId).startsWith('ott_') && !isNaN(Number(resolvedTitleId));
      if (resumeSeconds <= 0 && activeProfile && isNumericTitleId) {
        try {
          const res = await api.get('/playback/progress', {
            params: {
              profile_id: activeProfile.id,
              title_id: resolvedTitleId,
              episode_id: currentEpisode ? currentEpisode.id : null,
            },
          });
          if (!isCancelled && res.data?.resume_seconds && res.data.resume_seconds > 5) {
            resumeSeconds = res.data.resume_seconds;
          }
        } catch (e) {}
      }

      if (isCancelled || !videoRef.current) return;

      // 1.5 Rama DRM: si el contenido está marcado con protección DRM (prop isDRM o sourceType), usar Shaka Player
      if (isDrmContent) {
        await startDrmPlayback(resolvedDrmUrl);
        return;
      }

      // 0. Resolución Dinámica OTT para proveedores externos o enlaces autorizados
      const activeMedia = currentEpisode || title;

      // Consulta inteligente de disponibilidad FlixGrab & Streaming Progresivo
      const mediaIdToCheck = activeMedia?.id || activeMedia?.content_id;
      let serverAvailability = null;
      if (mediaIdToCheck) {
        try {
          const availRes = await api.get(`/media/${encodeURIComponent(mediaIdToCheck)}/availability`);
          serverAvailability = availRes.data?.availability;
          if (serverAvailability) {
            // Contenido en descarga activa o en cola
            if (['DOWNLOADING', 'PROCESSING', 'QUEUED'].includes(serverAvailability.status)) {
              const currentJobId = serverAvailability.download_job_id || serverAvailability.job_id;
              const liveUrl = serverAvailability.progressive_url || serverAvailability.direct_url || serverAvailability.stream_url || `${API_BASE_URL}/api/streaming/progressive/${currentJobId}`;
              fallbackProgressiveUrlRef.current = `${liveUrl}${liveUrl.includes('?') ? '&' : '?'}transcode=1`;

              setProgressiveInfo({
                active: true,
                jobId: currentJobId,
                status: serverAvailability.status,
                progress: serverAvailability.progress || 0,
                downloadSpeed: serverAvailability.download_speed || '0.0 MB/s',
                eta: serverAvailability.eta || '--:--',
                segmentsReady: serverAvailability.segments_ready || 0,
                canPlayProgressive: true,
                streamUrl: liveUrl,
              });

              if (serverAvailability.status === 'DOWNLOADING' || serverAvailability.status === 'PROCESSING') {
                attachProgressiveStream(currentJobId);
              } else {
                setIsLoading(false);
              }
              startProgressivePolling(currentJobId, liveUrl, serverAvailability.status, serverAvailability.progress || 0);
              return;
            }

            // Contenido ya completado y listo en almacenamiento FlixGrab
            if (serverAvailability.status === 'READY') {
              const readyUrl = serverAvailability.progressive_url || serverAvailability.direct_url || serverAvailability.stream_url;
              if (readyUrl) {
                fallbackProgressiveUrlRef.current = `${readyUrl}${readyUrl.includes('?') ? '&' : '?'}transcode=1`;
                setPlaybackMode('direct');
                setSourceType('LOCAL-DIRECT');
                video.src = readyUrl;
                video.load();
                video.play().then(() => {
                  if (!isCancelled) {
                    setIsPlaying(true);
                    setIsLoading(false);
                  }
                }).catch(() => {
                  setIsLoading(false);
                });
              }
              setIsLoading(false);
              return;
            }

            // Contenido remoto disponible que cuenta con download_url / source_url o es fuente autorizada
            const sourceUrlToUse = activeMedia?.download_url || title?.download_url || activeMedia?.source_url || serverAvailability?.source_url;
            if (serverAvailability.status === 'REMOTE' && sourceUrlToUse) {
              setIsLoading(true);
              const reqRes = await api.post('/download/request', {
                title_id: resolvedTitleId,
                download_url: sourceUrlToUse,
                source_url: sourceUrlToUse,
                title: activeMedia.name || activeMedia.title,
                content_id: String(mediaIdToCheck),
                provider: activeMedia.provider || 'flixgrab',
                priority: 1,
              });
              if (reqRes.data?.job || reqRes.data?.job_id) {
                const j = reqRes.data.job || {};
                const jId = reqRes.data.job_id || j.job_id || j.id;
                const jStatus = j.status || reqRes.data.status || 'QUEUED';
                const jProgress = j.progress ?? reqRes.data.progress ?? 0;
                setProgressiveInfo({
                  active: true,
                  jobId: jId,
                  status: jStatus,
                  progress: jProgress,
                  downloadSpeed: j.download_speed || 'Iniciando...',
                  eta: j.eta || '--:--',
                  segmentsReady: j.segments_ready || 0,
                  canPlayProgressive: Boolean(j.can_play_progressive),
                  streamUrl: null,
                });
                setIsLoading(false);
                startProgressivePolling(jId, null, jStatus, jProgress);
                return;
              }
            }
          }
        } catch (err) {
          console.debug('Verificación de disponibilidad FlixGrab omitida:', err);
        }
      }

      const isExternalOtt = Boolean(
        activeMedia?.playback_type === 'OTT-EXTERNAL' ||
        activeMedia?.requires_external_app ||
        activeMedia?.is_ott ||
        (activeMedia?.provider && !['local', 'emby', 'flixhn'].includes(String(activeMedia.provider).toLowerCase())) ||
        (typeof activeMedia?.id === 'string' && /^(ott_|nflx_|disney_|max_|hls_)/.test(activeMedia.id))
      );

      if (isExternalOtt) {
        try {
          const ottRes = await ottService.getStreamLink({
            content_id: String(activeMedia?.id || ''),
            provider: activeMedia?.provider,
            title: activeMedia?.title || activeMedia?.name || title?.name,
            original_title: activeMedia?.original_title || activeMedia?.metadata?.original_title || title?.original_title,
            web_url: activeMedia?.web_url || activeMedia?.metadata?.web_url || title?.web_url,
            app_url: activeMedia?.app_url || activeMedia?.metadata?.app_url || title?.app_url,
            poster_url: activeMedia?.poster_url || title?.poster_url,
            type: activeMedia?.type || (currentEpisode ? 'episode' : 'movie'),
          });

          if (isCancelled) return;

          // 0. Si el contenido es DRM oficial en la plataforma OTT vinculada, mostrar modal oficial directo
          if (ottRes?.playback_type === 'OTT-EXTERNAL' || ottRes?.requires_external_app) {
            setSourceType('OTT-EXTERNAL');
            setOttPlaybackInfo(ottRes);
            setIsLoading(false);
            setPlaybackError(null);
            return;
          }

          // 1. Si el archivo ya está en disco local o es LOCAL-DIRECT, reproducir inmediatamente
          if ((ottRes?.playback_type === 'LOCAL-DIRECT' || ottRes?.playback_type === 'LOCAL-HLS') && ottRes?.stream_url) {
            const isHls = ottRes.stream_url.includes('.m3u8') || ottRes.stream_url.includes('/hls/');
            if (isHls) {
              setPlaybackMode('hls');
              setSourceType('LOCAL-HLS');
              setOttPlaybackInfo(ottRes);
              startHlsPlayback(ottRes.stream_url);
            } else {
              setPlaybackMode('direct');
              setSourceType('LOCAL-DIRECT');
              setOttPlaybackInfo(ottRes);
              video.src = ottRes.stream_url;
              video.load();
              video.play().then(() => {
                if (!isCancelled) setIsPlaying(true);
              }).catch(() => {});
              setIsLoading(false);
            }
            return;
          }

          // 2. Si es reproducción progresiva (FlixGrab Engine en segundo plano)
          if (ottRes?.playback_type === 'PROGRESSIVE-HLS' || ottRes?.job_id) {
            setSourceType('LOCAL-DIRECT');
            setOttPlaybackInfo(ottRes);
            const currentJobId = ottRes.download_job_id || ottRes.job_id;
            const progDirect = ottRes.progressive_url || ottRes.direct_url || ottRes.stream_url || `${API_BASE_URL}/api/streaming/progressive/${currentJobId}`;
            fallbackProgressiveUrlRef.current = `${progDirect}${progDirect.includes('?') ? '&' : '?'}transcode=1`;

            setProgressiveInfo({
              active: ottRes.status !== 'READY',
              jobId: currentJobId,
              status: ottRes.status || 'DOWNLOADING',
              progress: ottRes.progress || 0,
              downloadSpeed: ottRes.download_speed || 'Iniciando...',
              eta: ottRes.eta || '--:--',
              segmentsReady: ottRes.segments_ready || 0,
              canPlayProgressive: true,
              streamUrl: progDirect,
            });

            setPlaybackMode('direct');
            video.src = progDirect;
            video.load();
            video.play().then(() => {
              if (!isCancelled) {
                setIsPlaying(true);
                setIsLoading(false);
              }
            }).catch(() => {
              setIsLoading(false);
            });

            if (currentJobId && ottRes.status !== 'READY') {
              startProgressivePolling(currentJobId, progDirect);
            }
            return;
          }

          if (ottRes?.playback_type === 'OTT-HLS-AUTHORIZED' && ottRes?.stream_url) {
            setSourceType('OTT-HLS-AUTHORIZED');
            setOttPlaybackInfo(ottRes);
            startHlsPlayback(ottRes.stream_url);
            return;
          }

          if (ottRes?.playback_type === 'OTT-DASH-AUTHORIZED' && ottRes?.stream_url) {
            setSourceType('OTT-DASH-AUTHORIZED');
            setOttPlaybackInfo(ottRes);
            startHlsPlayback(ottRes.stream_url);
            return;
          }

          // 3. Fallback: Iniciar descarga en segundo plano con on-demand-play hacia disco
          try {
            const onDemandRes = await api.post('/ott/on-demand-play', {
              title: activeMedia?.name || activeMedia?.title || title?.name,
              provider: activeMedia?.provider || title?.provider || 'netflix',
              type: activeMedia?.type || (currentEpisode ? 'episode' : 'movie'),
              poster_url: activeMedia?.poster_url || title?.poster_url,
              backdrop_url: activeMedia?.backdrop_url || title?.backdrop_url,
            });

            if (isCancelled) return;

            if (onDemandRes.data?.ready && onDemandRes.data?.stream_url) {
              setSourceType('LOCAL-HLS');
              startHlsPlayback(onDemandRes.data.stream_url);
              return;
            }

            const jId = onDemandRes.data?.job_id || onDemandRes.data?.task_id;
            if (jId) {
              const hlsUrl = onDemandRes.data?.stream_url || `/api/streaming/hls/${jId}/playlist.m3u8`;
              setSourceType('PROGRESSIVE-HLS');
              setProgressiveInfo({
                active: true,
                jobId: jId,
                status: 'DOWNLOADING',
                progress: onDemandRes.data?.progress || 0,
                downloadSpeed: onDemandRes.data?.speed || 'Iniciando...',
                eta: onDemandRes.data?.eta || '--:--',
                segmentsReady: 0,
                canPlayProgressive: false,
                streamUrl: hlsUrl,
              });
              setIsLoading(false);
              startProgressivePolling(jId, hlsUrl);
              return;
            }
          } catch (onDemandErr) {
            console.warn('Error en fallback on-demand FlixGrab:', onDemandErr);
          }

          setIsLoading(false);
          setSourceType('OTT-UNAVAILABLE');
          setPlaybackError(ottRes?.message || 'Iniciando conexión con el motor de streaming...');
          return;
        } catch (ottErr) {
          console.warn('Error resolviendo stream OTT dinámico:', ottErr);
          if (isCancelled) return;

          try {
            const onDemandRes = await api.post('/ott/on-demand-play', {
              title: activeMedia?.name || activeMedia?.title || title?.name,
              provider: activeMedia?.provider || title?.provider || 'netflix',
              type: activeMedia?.type || (currentEpisode ? 'episode' : 'movie'),
            });
            const jId = onDemandRes.data?.job_id || onDemandRes.data?.task_id;
            if (jId) {
              const hlsUrl = onDemandRes.data?.stream_url || `/api/streaming/hls/${jId}/playlist.m3u8`;
              setSourceType('PROGRESSIVE-HLS');
              setProgressiveInfo({
                active: true,
                jobId: jId,
                status: 'DOWNLOADING',
                progress: onDemandRes.data?.progress || 0,
                downloadSpeed: onDemandRes.data?.speed || 'Iniciando...',
                eta: onDemandRes.data?.eta || '--:--',
                segmentsReady: 0,
                canPlayProgressive: false,
                streamUrl: hlsUrl,
              });
              setIsLoading(false);
              startProgressivePolling(jId, hlsUrl);
              return;
            }
          } catch (e) {}

          setIsLoading(false);
          setSourceType('OTT-UNAVAILABLE');
          setPlaybackError('No se pudo conectar con el motor de streaming para este título.');
          return;
        }
      }

      // Detección directa de contenido local FlixHN verificado
      const hasPhysicalLocalPath = Boolean(
        (activeMedia?.source_path && (activeMedia.source_path.startsWith('/mnt/') || activeMedia.source_path.startsWith('/storage/') || activeMedia.source_path.startsWith('/var/'))) ||
        (activeMedia?.file_path && (activeMedia.file_path.startsWith('/mnt/') || activeMedia.file_path.startsWith('/storage/') || activeMedia.file_path.startsWith('/var/')))
      );

      const isLocalMedia = Boolean(
        serverAvailability?.status === 'LOCAL' ||
        activeMedia?.source_type === 'local' ||
        activeMedia?.provider === 'local' ||
        activeMedia?.is_local === true ||
        activeMedia?.is_available_locally === true ||
        hasPhysicalLocalPath ||
        Boolean(targetItemId)
      );

      const directLocalUrl = currentEpisode?.id
        ? `${window.location.origin}/api/stream/episode/${currentEpisode.id}`
        : (title?.id ? `${window.location.origin}/api/stream/title/${title.id}` : (streamUrl || ''));

      if (isLocalMedia && directLocalUrl && !directLocalUrl.includes('.m3u8')) {
        setPlaybackMode('direct');
        setPlaybackError(null);
        video.src = directLocalUrl;

        const handleLocalReady = () => {
          if (isCancelled) return;
          setIsLoading(false);
          if (video.videoHeight) {
            const h = video.videoHeight;
            let label = `${h}p`;
            if (h >= 2160) label = '4K';
            else if (h >= 1080) label = 'Full HD (1080p)';
            else if (h >= 720) label = 'HD (720p)';
            else if (h >= 480) label = 'SD (480p)';
            setActiveResolution(label);
          }
          if (resumeSeconds > 0) {
            video.currentTime = resumeSeconds;
          }
          video.playbackRate = playbackSpeed;
          video.play().then(() => {
            if (!isCancelled) setIsPlaying(true);
          }).catch((e) => {
            console.warn('Autoplay prevented:', e);
          });
        };

        const handleLocalError = (e) => {
          if (isCancelled) return;
          const currentSrc = video.currentSrc || video.src || '';
          if (currentSrc && !currentSrc.includes('transcode=1') && !hasFallenBackToProgressiveRef.current) {
            const transcodeTarget = `${currentSrc}${currentSrc.includes('?') ? '&' : '?'}transcode=1`;
            switchToProgressiveFallback(transcodeTarget);
            return;
          }
          setIsLoading(false);
          const errCode = video.error?.code;
          let msg = 'No se pudo reproducir el archivo de video local.';
          if (errCode === 4) {
            msg = 'El formato de video no es compatible con el navegador o el archivo físico no fue encontrado en el servidor.';
          } else if (errCode === 2) {
            msg = 'Error de red al recibir el flujo de video.';
          }
          setPlaybackError(msg);
        };

        video.addEventListener('loadedmetadata', handleLocalReady, { once: true });
        video.addEventListener('error', handleLocalError, { once: true });
        video.addEventListener('canplay', () => {
          if (!isCancelled) setIsLoading(false);
        }, { once: true });
        video.addEventListener('playing', () => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        });
        video.addEventListener('waiting', () => {
          if (!isCancelled) setIsLoading(true);
        });

        video.load();
        video.play().then(() => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        }).catch((e) => {
          console.warn('video.play() local inicial esperando interacción:', e);
        });

        return;
      }

      // 2. Consultar PlaybackInfo antes de montar el stream (vía Backend y fallback a Emby)
      let playInfo = null;
      try {
        const res = await api.get('/playback/info', {
          params: {
            title_id: title?.id,
            episode_id: currentEpisode?.id,
            item_id: (targetItemId && targetItemId !== 'undefined' && targetItemId !== 'null') ? targetItemId : undefined,
          },
        });
        if (res.data && (res.data.status === 'success' || res.data.status === 'fallback')) {
          playInfo = res.data;
        }
      } catch (err) {
        console.warn('No se pudo obtener PlaybackInfo del backend, evaluando fuente directa...', err);
      }

      const activeKey = playInfo?.api_key || apiKey;
      window.__FLIXHN_ACTIVE_API_KEY__ = activeKey;
      apiKeyRef.current = activeKey;

      if (!playInfo && targetItemId && targetItemId !== 'undefined' && targetItemId !== 'null') {
        const cleanBaseUrl = serverHost.replace(/\/emby\/?$/i, '');
        try {
          const embyRes = await fetch(`${cleanBaseUrl}/emby/Items/${targetItemId}/PlaybackInfo?api_key=${activeKey}`, {
            headers: {
              'Accept': 'application/json',
              'X-Emby-Token': activeKey,
            },
          });
          if (embyRes.ok) {
            const embyData = await embyRes.json();
            const pSessionId = embyData.PlaySessionId;
            const ms = embyData.MediaSources?.[0];
            const msId = ms?.Id || targetItemId;
            const container = (ms?.Container || '').toLowerCase();
            const isDirect = ['mp4', 'm4v', 'webm'].includes(container);

            playInfo = {
              play_session_id: pSessionId,
              media_source_id: msId,
              container,
              is_direct_playable: isDirect,
              hls_url: `${cleanBaseUrl}/emby/Videos/${targetItemId}/master.m3u8?MediaSourceId=${msId}&DeviceId=flixhn-web-client&VideoCodec=h264&AudioCodec=aac&TranscodingMaxAudioChannels=2&SegmentContainer=ts&PlaySessionId=${pSessionId}&api_key=${activeKey}`,
              direct_url: `${cleanBaseUrl}/emby/Videos/${targetItemId}/stream?static=true&MediaSourceId=${msId}&DeviceId=flixhn-web-client&PlaySessionId=${pSessionId}&api_key=${activeKey}`,
              media_source: ms,
            };
          }
        } catch (embyErr) {
          console.warn('Error en consulta directa PlaybackInfo a Emby:', embyErr);
        }
      }

      if (isCancelled || !videoRef.current) return;

      // 3. Fallback: Manejar contenido Emby vs contenido Local / OTT
      if (!playInfo) {
        if (targetItemId && targetItemId !== 'undefined' && targetItemId !== 'null') {
          const cleanBase = serverHost.replace(/\/emby\/?$/i, '');
          const fallbackSession = 'flixhn_' + Math.random().toString(36).substring(2, 10);
          playInfo = {
            play_session_id: fallbackSession,
            media_source_id: targetItemId,
            container: 'unknown',
            is_direct_playable: false,
            hls_url: `${cleanBase}/emby/Videos/${targetItemId}/master.m3u8?MediaSourceId=${targetItemId}&DeviceId=flixhn-web-client&VideoCodec=h264&AudioCodec=aac&TranscodingMaxAudioChannels=2&SegmentContainer=ts&api_key=${activeKey}`,
            direct_url: `${cleanBase}/emby/Videos/${targetItemId}/stream?static=true&MediaSourceId=${targetItemId}&DeviceId=flixhn-web-client&api_key=${activeKey}`,
          };
        } else {
          // Si no es Emby ni archivo local físico verificado, pero posee download_url FlixGrab, esperar clic en Reproducir
          if (!isLocalMedia) {
            setIsLoading(false);
            if (currentDownloadUrl) {
              return;
            }
            setPlaybackError('El archivo físico de este título no se encuentra en el almacenamiento local del servidor ni cuenta con flujo de transmisión activo.');
            return;
          }

          const fallbackDirectUrl = streamUrl || (activeMedia?.id ? (currentEpisode?.id ? `/api/stream/episode/${currentEpisode.id}` : `/api/stream/title/${activeMedia.id}`) : '');
          const isHls = fallbackDirectUrl.includes('.m3u8');
          playInfo = {
            is_local: true,
            is_ott: false,
            play_session_id: null,
            media_source_id: null,
            container: isHls ? 'm3u8' : 'mp4',
            is_direct_playable: !isHls,
            hls_url: fallbackDirectUrl,
            direct_url: fallbackDirectUrl,
          };
        }
      }

      if (playInfo.play_session_id) {
        playSessionIdRef.current = playInfo.play_session_id;
      }

      setPlaybackError(null);

      // Si el servidor confirmó que el archivo está físicamente ausente (404)
      if (playInfo.is_available === false) {
        setIsLoading(false);
        setPlaybackError('Este archivo no se encuentra disponible temporalmente en el almacenamiento del servidor remoto.');
        return;
      }

      // Configurar pistas de audio y subtítulos disponibles desde el media_source
      if (playInfo.media_source?.MediaStreams) {
        const audios = playInfo.media_source.MediaStreams
          .filter((s) => s.Type === 'Audio')
          .map((s) => ({
            id: s.Index,
            name: s.DisplayTitle || `${s.Language || 'Pista'} (${s.Codec})`,
            lang: s.Language || 'es',
          }));
        if (audios.length > 0) setAudioTracks(audios);

        const subs = playInfo.media_source.MediaStreams
          .filter((s) => s.Type === 'Subtitle')
          .map((s) => ({
            id: s.Index,
            name: s.DisplayTitle || `${s.Language || 'Subtítulo'} (${s.Codec})`,
          }));
        if (subs.length > 0) setSubtitleTracks(subs);
      }

      // 4. Decidir estrategia de reproducción:
      // Si el formato es MP4/WebM nativo sin audio multicanal no soportado -> Reproducción directa
      // En caso contrario (MKV, TS, AC3, etc.) -> Iniciar directamente HLS transcodificado con PlaySessionId oficial

      const handleReady = () => {
        if (isCancelled) return;
        setIsLoading(false);

        // Detección de resolución nativa para Direct Play MP4 (Punto 4)
        if (video.videoHeight) {
          const h = video.videoHeight;
          let label = `${h}p`;
          if (h >= 2160) label = '4K';
          else if (h >= 1080) label = 'Full HD (1080p)';
          else if (h >= 720) label = 'HD (720p)';
          else if (h >= 480) label = 'SD (480p)';
          setActiveResolution(label);
        }

        if (resumeSeconds > 0) {
          video.currentTime = resumeSeconds;
        }
        video.playbackRate = playbackSpeed;
        video.play().then(() => {
          if (!isCancelled) setIsPlaying(true);
        }).catch(() => {});
      };

      const handleNativeError = (e) => {
        if (isCancelled) return;
        console.warn('Reproducción directa arrojó advertencia/error, evaluando fallback...', e);

        // Si es título local/OTT sin Emby ID, no intentar consultar rutas de Emby (/original o hls_url de emby)
        if (!targetItemId) {
          if (playInfo?.hls_url && playInfo.hls_url.includes('.m3u8')) {
            startHlsPlayback(playInfo.hls_url);
          } else {
            setIsLoading(false);
            const errCode = video.error?.code;
            let msg = 'No se pudo reproducir el archivo de video en este navegador.';
            if (errCode === 4) {
              msg = 'El formato de video no es compatible con el navegador o el archivo físico no fue encontrado en el servidor.';
            } else if (errCode === 2) {
              msg = 'Error de conexión de red al recibir los paquetes de video desde el servidor.';
            } else if (errCode === 3) {
              msg = 'Error de decodificación: el códec de video/audio no es soportado.';
            }
            setPlaybackError(msg);
          }
          return;
        }

        // Si falló en reproducción directa de Emby, probar ruta /original correctamente construida
        try {
          const urlObj = new URL(playInfo.direct_url, window.location.origin);
          urlObj.pathname = urlObj.pathname.replace(/\/stream(?:\.mp4)?$/i, '/original');
          urlObj.searchParams.delete('static');
          urlObj.searchParams.delete('MediaSourceId');
          urlObj.searchParams.delete('DeviceId');
          urlObj.searchParams.delete('PlaySessionId');
          if (activeKey) {
            urlObj.searchParams.set('api_key', activeKey);
          }
          const originalUrl = urlObj.toString();

          cleanupMediaInstance();
          if (videoRef.current) {
            videoRef.current.src = originalUrl;
            videoRef.current.load();
            videoRef.current.play().then(() => {
              if (!isCancelled) setIsPlaying(true);
            }).catch(() => {
              if (playInfo.hls_url && !playInfo.hls_url.includes('/Videos/undefined')) {
                startHlsPlayback(playInfo.hls_url);
              }
            });
            return;
          }
        } catch (err) {}

        if (playInfo.hls_url && !playInfo.hls_url.includes('/Videos/undefined')) {
          startHlsPlayback(playInfo.hls_url);
        } else {
          setIsLoading(false);
          setPlaybackError('No se pudo procesar la transmisión.');
        }
      };

      // Detección de URL de stream local (/api/stream/title/..., /api/stream/episode/..., etc.)
      const isLocalStreamUrl = (url) => {
        if (!url || typeof url !== 'string') return false;
        if (url.includes('.m3u8')) return false;
        return url.includes('/api/stream/title/') ||
               url.includes('/api/stream/episode/') ||
               url.includes('/api/media/') ||
               url.includes('/api/episodes/');
      };

      const directCandidate = playInfo?.direct_url || playInfo?.stream_url || streamUrl;
      const isLocalStream = isLocalStreamUrl(directCandidate) || isLocalStreamUrl(playInfo?.hls_url);

      if (isLocalStream) {
        // CORRECCIÓN 1: Stream local directo nativo (sin HLS ni MPEGTS)
        setPlaybackMode('direct');
        const finalLocalUrl = isLocalStreamUrl(directCandidate)
          ? directCandidate
          : (isLocalStreamUrl(playInfo?.hls_url) ? playInfo.hls_url : streamUrl);

        video.src = finalLocalUrl;
        video.addEventListener('loadedmetadata', handleReady, { once: true });
        video.addEventListener('error', handleNativeError, { once: true });
        video.addEventListener('canplay', () => {
          if (!isCancelled) setIsLoading(false);
        }, { once: true });
        video.addEventListener('playing', () => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        });
        video.addEventListener('waiting', () => {
          if (!isCancelled) setIsLoading(true);
        });

        video.load();
        video.play().then(() => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        }).catch(() => {});
      } else if (playInfo.is_direct_playable && playInfo.direct_url) {
        setPlaybackMode('direct');
        video.src = playInfo.direct_url;

        video.addEventListener('loadedmetadata', handleReady, { once: true });
        video.addEventListener('error', handleNativeError, { once: true });
        video.addEventListener('canplay', () => {
          if (!isCancelled) setIsLoading(false);
        }, { once: true });
        video.addEventListener('playing', () => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        });
        video.addEventListener('waiting', () => {
          if (!isCancelled) setIsLoading(true);
        });

        video.load();
        video.play().then(() => {
          if (!isCancelled) {
            setIsLoading(false);
            setIsPlaying(true);
          }
        }).catch(() => {});
      } else {
        // MKV, TS o formatos que el navegador no soporta de forma nativa: HLS inmediato
        if (playInfo.hls_url && playInfo.hls_url.includes('.m3u8') && !playInfo.hls_url.includes('/Videos/undefined')) {
          startHlsPlayback(playInfo.hls_url);
        } else if (playInfo.direct_url) {
          setPlaybackMode('direct');
          video.src = playInfo.direct_url;
          video.addEventListener('loadedmetadata', handleReady, { once: true });
          video.addEventListener('error', handleNativeError, { once: true });
          video.play().then(() => {
            if (!isCancelled) setIsPlaying(true);
          }).catch(() => {});
        } else {
          setIsLoading(false);
          setPlaybackError('No se pudo procesar la transmisión para este título.');
        }
      }
    };

    initializeStream();

    // Sincronizar periódicamente cada 6 segundos
    syncIntervalRef.current = setInterval(() => {
      if (video && !video.paused && video.duration) {
        syncProgress(video.currentTime, video.duration);
      }
    }, 6000);

    return () => {
      isCancelled = true;
      if (syncIntervalRef.current) {
        clearInterval(syncIntervalRef.current);
        syncIntervalRef.current = null;
      }
      if (videoRef.current) {
        try {
          if (videoRef.current.currentTime > 0 && videoRef.current.duration) {
            syncProgress(videoRef.current.currentTime, videoRef.current.duration);
          }
        } catch (e) {}
      }
      cleanupMediaInstance();
    };
  }, [
    streamUrl,
    targetItemId,
    currentEpisode?.id,
    resolvedTitleId,
    initialTime,
    activeProfile,
    syncProgress,
    playbackSpeed,
    serverHost,
    apiKey,
    isDrmContent,
    resolvedDrmUrl,
    propSourceType,
    drmConfig,
    cleanupMediaInstance,
    cleanupShaka,
    currentDownloadUrl,
    attachProgressiveStream,
    loadHlsStream,
  ]);

  // Actualización de tiempo y barra de progreso
  const handleTimeUpdate = () => {
    const video = videoRef.current;
    if (video) {
      if (!isDragging) {
        setCurrentTime(video.currentTime);
      }
      setDuration(video.duration || 0);

      if (video.buffered.length > 0) {
        const bufferedEnd = video.buffered.end(video.buffered.length - 1);
        setBuffered((bufferedEnd / video.duration) * 100);
      }
    }
  };

  // Alternar Reproducción / Pausa (delegando el inicio/descarga FlixGrab a handlePlayClick)
  const togglePlay = useCallback(() => {
    const video = videoRef.current;
    if (video && !video.paused) {
      video.pause();
      setIsPlaying(false);
      syncProgress(video.currentTime, video.duration);
    } else {
      handlePlayClick();
    }
  }, [handlePlayClick, syncProgress]);

  // Adelantar / Retroceder 10 segundos
  const handleSkip = (seconds) => {
    const video = videoRef.current;
    if (video) {
      const targetTime = Math.max(0, Math.min(video.duration, video.currentTime + seconds));
      video.currentTime = targetTime;
      setCurrentTime(targetTime);
    }
  };

  // Barra de progreso y scrubber en tiempo real (Puntos 2 & 3)
  const handleSeek = (e) => {
    const video = videoRef.current;
    if (video && duration > 0 && progressBarRef.current) {
      const rect = progressBarRef.current.getBoundingClientRect();
      const pos = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
      const targetTime = pos * duration;
      video.currentTime = targetTime;
      setCurrentTime(targetTime);
      setDragPercent(pos * 100);
    }
  };

  const handleProgressBarMouseDown = (e) => {
    setIsDragging(true);
    handleSeek(e);
  };

  const handleProgressBarMouseMove = (e) => {
    if (!progressBarRef.current || duration <= 0) return;
    const rect = progressBarRef.current.getBoundingClientRect();
    const pos = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
    const targetTime = pos * duration;
    setHoverPosition({
      percent: pos * 100,
      time: targetTime,
    });
    if (isDragging) {
      setDragPercent(pos * 100);
      setCurrentTime(targetTime);
      if (videoRef.current) {
        videoRef.current.currentTime = targetTime;
      }
    }
  };

  const handleProgressBarMouseLeave = () => {
    setHoverPosition(null);
  };

  useEffect(() => {
    const handleGlobalMouseUp = () => {
      if (isDragging) {
        setIsDragging(false);
      }
    };
    window.addEventListener('mouseup', handleGlobalMouseUp);
    return () => window.removeEventListener('mouseup', handleGlobalMouseUp);
  }, [isDragging]);

  // Cambio de Calidad (Punto 4 - compatible con HLS.js y Shaka Player DRM)
  const handleQualityChange = (levelId) => {
    setSelectedQuality(levelId);
    if (shakaRef.current) {
      if (levelId === -1) {
        shakaRef.current.configure({ abr: { enabled: true } });
        const activeTrack = shakaRef.current.getVariantTracks().find((t) => t.active);
        if (activeTrack?.height) {
          setActiveResolution(activeTrack.height >= 2160 ? '4K' : `${activeTrack.height}p`);
        }
      } else {
        shakaRef.current.configure({ abr: { enabled: false } });
        const targetTrack = shakaRef.current.getVariantTracks().find((t) => t.id === levelId);
        if (targetTrack) {
          shakaRef.current.selectVariantTrack(targetTrack, true);
          const matchedLevel = qualityLevels.find((q) => q.id === levelId);
          if (matchedLevel) setActiveResolution(matchedLevel.label);
        }
      }
    } else if (hlsRef.current) {
      hlsRef.current.currentLevel = levelId;
      if (levelId === -1) {
        const curr = hlsRef.current.currentLevel;
        if (curr >= 0 && qualityLevels[curr]) {
          setActiveResolution(qualityLevels[curr].label);
        }
      } else if (qualityLevels[levelId]) {
        setActiveResolution(qualityLevels[levelId].label);
      }
    }
    setShowQualityMenu(false);
  };

  // Control de Volumen
  const handleVolumeChange = (e) => {
    const newVol = parseFloat(e.target.value);
    setVolume(newVol);
    if (videoRef.current) {
      videoRef.current.volume = newVol;
      videoRef.current.muted = newVol === 0;
      setIsMuted(newVol === 0);
    }
  };

  const toggleMute = () => {
    if (videoRef.current) {
      videoRef.current.muted = !isMuted;
      setIsMuted(!isMuted);
    }
  };

  // Pantalla Completa
  const toggleFullscreen = () => {
    if (!document.fullscreenElement) {
      playerContainerRef.current?.requestFullscreen();
      setIsFullscreen(true);
    } else {
      document.exitFullscreen();
      setIsFullscreen(false);
    }
  };

  // Cambio de Velocidad
  const handleSpeedChange = (speed) => {
    setPlaybackSpeed(speed);
    if (videoRef.current) {
      videoRef.current.playbackRate = speed;
    }
    setShowSpeedMenu(false);
  };

  // Cambio de Audio (HLS.js y Shaka Player DRM)
  const handleAudioTrackChange = (trackId) => {
    setCurrentAudioTrack(trackId);
    if (shakaRef.current && typeof shakaRef.current.getAudioTracks === 'function') {
      const targetAudio = shakaRef.current.getAudioTracks().find((t) => t.id === trackId);
      if (targetAudio && typeof shakaRef.current.selectAudioTrack === 'function') {
        shakaRef.current.selectAudioTrack(targetAudio);
      }
    } else if (hlsRef.current && hlsRef.current.audioTracks?.length > 0) {
      hlsRef.current.audioTrack = trackId;
    }
    setShowAudioMenu(false);
  };

  // Cambio de Subtítulo (HLS.js y Shaka Player DRM)
  const handleSubtitleTrackChange = (subId) => {
    setCurrentSubtitleTrack(subId);
    if (shakaRef.current && typeof shakaRef.current.getTextTracks === 'function') {
      if (subId === -1) {
        shakaRef.current.setTextTrackVisibility(false);
      } else {
        const targetSub = shakaRef.current.getTextTracks().find((s) => s.id === subId);
        if (targetSub) {
          shakaRef.current.setTextTrackVisibility(true);
          shakaRef.current.selectTextTrack(targetSub);
        }
      }
    } else if (hlsRef.current && hlsRef.current.subtitleTracks?.length > 0) {
      hlsRef.current.subtitleTrack = subId;
    }
    setShowAudioMenu(false);
  };

  // Cambiar a otro episodio directamente
  const handleSwitchEpisode = (ep) => {
    if (videoRef.current && duration > 0) {
      syncProgress(videoRef.current.currentTime, duration);
    }
    setCurrentEpisode(ep);
    setShowEpisodeDrawer(false);
  };

  // Ocultar controles automáticamente tras inactividad
  const handleMouseMove = () => {
    setShowControls(true);
    if (controlsTimeoutRef.current) clearTimeout(controlsTimeoutRef.current);
    controlsTimeoutRef.current = setTimeout(() => {
      if (isPlaying && !showEpisodeDrawer && !showAudioMenu && !showSpeedMenu) {
        setShowControls(false);
      }
    }, 4000);
  };

  // Salir limpiamente del reproductor sin dejar el audio sonando
  const handleClose = useCallback((e) => {
    if (e) {
      e.preventDefault();
      e.stopPropagation();
    }
    if (syncIntervalRef.current) {
      clearInterval(syncIntervalRef.current);
      syncIntervalRef.current = null;
    }
    if (downloadPollIntervalRef.current) {
      clearInterval(downloadPollIntervalRef.current);
      downloadPollIntervalRef.current = null;
    }
    if (progressiveTimerRef.current) {
      clearInterval(progressiveTimerRef.current);
      progressiveTimerRef.current = null;
    }
    cleanupHls();
    cleanupShaka();
    if (videoRef.current) {
      try {
        if (duration && videoRef.current.currentTime > 0) {
          syncProgress(videoRef.current.currentTime, duration);
        }
        videoRef.current.pause();
        videoRef.current.removeAttribute('src');
        videoRef.current.load();
      } catch (err) {}
    }
    if (typeof onClose === 'function') {
      onClose();
    } else if (typeof onBack === 'function') {
      onBack();
    } else if (typeof window !== 'undefined' && window.history) {
      window.history.back();
    }
  }, [duration, onBack, onClose, syncProgress, cleanupHls, cleanupShaka]);

  // Atajos de teclado
  useEffect(() => {
    const handleKeyDown = (e) => {
      if (e.code === 'Space') {
        e.preventDefault();
        togglePlay();
      } else if (e.code === 'KeyF') {
        toggleFullscreen();
      } else if (e.code === 'ArrowRight') {
        handleSkip(10);
      } else if (e.code === 'ArrowLeft') {
        handleSkip(-10);
      } else if (e.code === 'Escape') {
        if (showEpisodeDrawer) {
          setShowEpisodeDrawer(false);
        } else if (showAudioMenu) {
          setShowAudioMenu(false);
        } else if (showSpeedMenu) {
          setShowSpeedMenu(false);
        } else if (!document.fullscreenElement) {
          handleClose();
        }
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isPlaying, showEpisodeDrawer, showAudioMenu, showSpeedMenu, handleClose, togglePlay]);

  // Texto central: Título + T[X] E[Y] - Nombre del Episodio
  const episodeLabel = currentEpisode
    ? `T${currentEpisode.season_number || 1} E${currentEpisode.episode_number || 1} - ${currentEpisode.title || currentEpisode.name || ''}`
    : null;



  return (
    <div
      ref={playerContainerRef}
      onMouseMove={handleMouseMove}
      className="fixed inset-0 z-50 bg-black flex items-center justify-center select-none overflow-hidden"
    >
      {/* Elemento de Video HTML5 */}
      <video
        ref={videoRef}
        onClick={togglePlay}
        onTimeUpdate={handleTimeUpdate}
        onPlay={() => setIsPlaying(true)}
        onPause={() => setIsPlaying(false)}
        onWaiting={() => setIsLoading(true)}
        onPlaying={() => {
          setIsPlaying(true);
          setIsLoading(false);
        }}
        onCanPlay={() => setIsLoading(false)}
        onError={() => {
          // En modo DRM, Shaka Player gestiona los errores de EME/licencia/red mediante su propio evento 'error'
          if (playbackMode === 'drm' || shakaRef.current) {
            return;
          }

          const err = videoRef.current?.error;
          const errCode = err?.code;
          console.warn('[VideoPlayer] Video element error caught, code:', errCode);

          const currentSrc = videoRef.current?.currentSrc || videoRef.current?.src || '';
          let fallback = fallbackProgressiveUrlRef.current || (progressiveInfo.jobId ? `${API_BASE_URL}/api/streaming/progressive/${progressiveInfo.jobId}?transcode=1` : null);
          if ((!fallback || fallback === currentSrc) && currentSrc && !currentSrc.includes('transcode=1')) {
            fallback = `${currentSrc}${currentSrc.includes('?') ? '&' : '?'}transcode=1`;
          }

          if (fallback && fallback !== currentSrc && !hasFallenBackToProgressiveRef.current) {
            switchToProgressiveFallback(fallback);
            return;
          }

          setIsLoading(false);
          if (!playbackError) {
            let msg = 'Error al reproducir el flujo de video.';
            if (errCode === 4) {
              msg = 'El formato de video no es compatible con el navegador o el archivo físico no fue encontrado (404).';
            } else if (errCode === 2) {
              msg = 'Error de conexión de red al recibir el archivo de video.';
            } else if (errCode === 3) {
              msg = 'Error de decodificación en el reproductor de video.';
            }
            setPlaybackError(msg);
          }
        }}
        className="w-full h-full object-contain cursor-pointer"
        autoPlay
        playsInline
      />

      {/* Botón Central de Reproducción si el navegador pausó o espera interacción */}
      {!isPlaying && !isLoading && !isDrmLoading && !isDownloading && !playbackError && downloadStatus !== 'error' && sourceType !== 'OTT-EXTERNAL' && (
        <button
          onClick={handlePlayClick}
          className="absolute inset-0 flex items-center justify-center bg-black/20 hover:bg-black/35 transition-colors z-20 cursor-pointer group"
          title="Reproducir"
          type="button"
        >
          <div className="w-20 h-20 rounded-full bg-[#E50914] flex items-center justify-center shadow-2xl group-hover:scale-110 transition-transform">
            <Play className="w-10 h-10 fill-white text-white ml-1.5" />
          </div>
        </button>
      )}

      {/* Indicador de Carga (estándar y estado de licencia DRM) */}
      {(isLoading || isDrmLoading) && !isDownloading && !playbackError && downloadStatus !== 'error' && (
        <div className="absolute inset-0 flex flex-col items-center justify-center gap-4 bg-black/60 backdrop-blur-[2px] pointer-events-none z-30">
          <div className="w-16 h-16 border-4 border-[#E50914] border-t-transparent rounded-full animate-spin"></div>
          {(isDrmLoading || loadingMessage) && (
            <div className="flex items-center gap-2 px-4 py-2 rounded-full bg-zinc-950/90 border border-zinc-800 shadow-2xl">
              <ShieldCheck className="w-4 h-4 text-[#E50914] animate-pulse" />
              <span className="text-sm font-medium text-zinc-100 tracking-wide">
                {loadingMessage || 'Cargando licencia DRM...'}
              </span>
            </div>
          )}
        </div>
      )}

      {/* UI de Descarga FlixGrab: Overlay completo mientras inicia / Barra flotante durante reproducción progresiva */}
      {isDownloading && downloadStatus !== 'error' && (
        isPlaying ? (
          <div className="absolute top-6 left-1/2 -translate-x-1/2 z-40 w-[92%] max-w-md pointer-events-auto select-none animate-fadeIn">
            <div className="rounded-xl bg-zinc-950/85 border border-zinc-700/80 backdrop-blur-md px-4 py-3 shadow-2xl">
              <div className="flex items-center justify-between gap-3 text-xs mb-2">
                <div className="flex items-center gap-2 min-w-0">
                  <DownloadCloud className="w-4 h-4 text-[#E50914] animate-pulse shrink-0" />
                  <span className="font-semibold text-zinc-100 truncate">
                    {downloadPhase === 'PROCESSING'
                      ? 'Procesando stream HLS...'
                      : 'Descargando en segundo plano (Reproducción progresiva)'}
                  </span>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                  <span className="font-mono font-bold text-[#E50914]">
                    {Number(downloadProgress || 0).toFixed(1)}%
                  </span>
                  <button
                    onClick={handleCancelDownload}
                    title="Cancelar descarga"
                    className="text-zinc-400 hover:text-red-400 transition-colors p-0.5 cursor-pointer"
                    type="button"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                </div>
              </div>
              <div className="w-full h-1.5 bg-zinc-800 rounded-full overflow-hidden">
                <div
                  className="h-full bg-gradient-to-r from-[#E50914] to-red-400 rounded-full transition-all duration-500 ease-out"
                  style={{ width: `${Math.min(100, Math.max(0, Number(downloadProgress || 0)))}%` }}
                />
              </div>
            </div>
          </div>
        ) : (
          <div className="absolute inset-0 z-30 flex items-center justify-center bg-black/75 backdrop-blur-sm p-6 select-none">
            <div className="w-full max-w-md rounded-2xl bg-zinc-950/95 border border-zinc-800 p-6 shadow-2xl space-y-4">
              <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                  <div className="w-11 h-11 rounded-full bg-[#E50914]/15 border border-[#E50914]/40 flex items-center justify-center">
                    <DownloadCloud className="w-5 h-5 text-[#E50914] animate-pulse" />
                  </div>
                  <div>
                    <h3 className="text-sm font-bold text-white tracking-wide">
                      Motor FlixGrab
                    </h3>
                    <p className="text-xs text-zinc-400">
                      {downloadPhase === 'QUEUED'
                        ? 'En cola de descarga...'
                        : downloadPhase === 'PROCESSING'
                        ? 'Procesando segmentos HLS...'
                        : 'Descargando y preparando stream progresivo...'}
                    </p>
                  </div>
                </div>
                <span className="text-lg font-mono font-bold text-[#E50914]">
                  {Number(downloadProgress || 0).toFixed(1)}%
                </span>
              </div>

              <div className="w-full h-2.5 bg-zinc-800 rounded-full overflow-hidden shadow-inner">
                <div
                  className="h-full bg-gradient-to-r from-[#E50914] via-red-500 to-rose-400 rounded-full transition-all duration-500 ease-out"
                  style={{ width: `${Math.min(100, Math.max(0, Number(downloadProgress || 0)))}%` }}
                />
              </div>

              <div className="flex items-center justify-between text-[11px] font-mono text-zinc-400 pt-1">
                <span>
                  {progressiveInfo.downloadSpeed && progressiveInfo.downloadSpeed !== '0.0 MB/s'
                    ? `Velocidad: ${progressiveInfo.downloadSpeed}`
                    : 'Conectando con el motor...'}
                </span>
                {progressiveInfo.eta && progressiveInfo.eta !== '--:--' && (
                  <span>ETA: {progressiveInfo.eta}</span>
                )}
              </div>

              <div className="flex items-center justify-end gap-2 pt-2 border-t border-zinc-800/80">
                <button
                  onClick={handleCancelDownload}
                  className="px-4 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 border border-zinc-700 text-xs font-semibold text-zinc-200 transition-colors cursor-pointer"
                  type="button"
                >
                  Cancelar Descarga
                </button>
              </div>
            </div>
          </div>
        )
      )}

      {/* Mensaje de Error de Descarga FlixGrab */}
      {downloadStatus === 'error' && sourceType !== 'OTT-EXTERNAL' && (
        <div className="absolute inset-0 flex flex-col items-center justify-center bg-black/90 backdrop-blur-sm z-50 p-6 text-center">
          <div className="w-16 h-16 rounded-full bg-red-950/80 border border-red-600/50 flex items-center justify-center text-red-500 mb-4 shadow-lg">
            <AlertCircle className="w-8 h-8" />
          </div>
          <h2 className="text-xl font-bold text-white mb-2">Error en la Descarga FlixGrab</h2>
          <p className="text-sm text-neutral-300 max-w-md mb-6">
            {downloadError || 'No se pudo completar la descarga del video. Verifica la conexión o inténtalo nuevamente.'}
          </p>
          <div className="flex items-center gap-3">
            <button
              onClick={handlePlayClick}
              className="px-6 py-2.5 bg-[#E50914] hover:bg-red-700 text-white font-semibold rounded-md transition-all shadow-lg active:scale-95 cursor-pointer flex items-center gap-2"
              type="button"
            >
              <Play className="w-4 h-4 fill-white" />
              Reintentar
            </button>
            <button
              onClick={handleClose}
              className="px-5 py-2.5 bg-zinc-800 hover:bg-zinc-700 text-zinc-200 font-medium rounded-md transition-all cursor-pointer"
              type="button"
            >
              Volver al Catálogo
            </button>
          </div>
        </div>
      )}

      
      {/* Indicador Flotante Exclusivo para Administradores (Streaming Progresivo FlixGrab) */}
      {isAdmin && progressiveInfo.active && (
        <div className="absolute top-16 right-6 z-40 animate-fadeIn pointer-events-auto select-none">
          <div className="flex items-center gap-2.5 px-3.5 py-2 rounded-xl bg-black/85 border border-red-500/40 text-xs font-mono text-zinc-200 backdrop-blur-md shadow-2xl">
            <span className="w-2 h-2 rounded-full bg-[#E50914] animate-ping" />
            <span className="text-[#E50914] font-bold">FlixGrab Admin:</span>
            <span>{Math.round(progressiveInfo.progress)}%</span>
            <span className="text-zinc-500">•</span>
            <span className="text-emerald-400 font-semibold">{progressiveInfo.downloadSpeed || '0.0 MB/s'}</span>
            {progressiveInfo.eta && progressiveInfo.eta !== '--:--' && (
              <>
                <span className="text-zinc-500">•</span>
                <span className="text-blue-400">ETA {progressiveInfo.eta}</span>
              </>
            )}
            <button
              onClick={handleCancelDownload}
              title="Cancelar descarga en segundo plano"
              className="ml-1 text-zinc-400 hover:text-red-400 transition-colors p-1 cursor-pointer"
              type="button"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      )}


      {/* Modal Oficial de Interoperabilidad OTT (Netflix, Disney+, Prime Video, Max) */}
      {sourceType === 'OTT-EXTERNAL' && ottPlaybackInfo && (
        <OttExternalModal
          title={title}
          playbackInfo={ottPlaybackInfo}
          onClose={handleClose}
        />
      )}

      {/* Mensaje de Error de Reproducción */}
      {playbackError && sourceType !== 'OTT-EXTERNAL' && (
        <div className="absolute inset-0 flex flex-col items-center justify-center bg-black/90 z-50 p-6 text-center">
          <div className="w-16 h-16 rounded-full bg-red-950/80 border border-red-600/50 flex items-center justify-center text-red-500 mb-4">
            <X className="w-8 h-8" />
          </div>
          <h2 className="text-xl font-bold text-white mb-2">Error de Reproducción</h2>
          <p className="text-sm text-neutral-400 max-w-md mb-6">{playbackError}</p>
          <button
            onClick={handleClose}
            className="px-6 py-2.5 bg-[#E50914] hover:bg-red-700 text-white font-medium rounded-md transition-all shadow-lg active:scale-95 cursor-pointer"
          >
            Volver al Catálogo
          </button>
        </div>
      )}

      {/* Botón Superior Izquierdo: Salir limpiamente del reproductor */}
      <div
        className={`absolute top-0 left-0 right-0 p-6 bg-gradient-to-b from-black/90 via-black/40 to-transparent flex items-center justify-between transition-opacity duration-300 z-40 ${
          showControls ? 'opacity-100' : 'opacity-0 pointer-events-none'
        }`}
      >
        <button
          onClick={handleClose}
          className="w-11 h-11 rounded-full bg-black/60 hover:bg-neutral-800 text-white flex items-center justify-center transition-all shadow-md active:scale-95 cursor-pointer hover:text-[#E50914]"
          title="Salir del reproductor"
          type="button"
        >
          <ArrowLeft className="w-6 h-6 stroke-[2.5]" />
        </button>
      </div>

      {/* Barra Inferior Estilo Netflix (Imagen 3 de referencia) */}
      <div
        className={`absolute bottom-0 left-0 right-0 p-4 md:p-8 bg-gradient-to-t from-black/95 via-black/70 to-transparent transition-opacity duration-300 z-40 space-y-3 ${
          showControls ? 'opacity-100' : 'opacity-0 pointer-events-none'
        }`}
      >
        {/* Barra de Progreso Superior Roja #E50914 con Tiempo al Extremo Derecho */}
        <div className="flex items-center gap-4">
          <div
            ref={progressBarRef}
            onMouseDown={handleProgressBarMouseDown}
            onMouseMove={handleProgressBarMouseMove}
            onMouseLeave={handleProgressBarMouseLeave}
            className="relative flex-1 h-2 hover:h-2.5 bg-neutral-700/80 rounded-full cursor-pointer transition-all group py-1 -my-1"
          >
            {/* Tooltip de Previsualización estilo Netflix en hover (Punto 3) */}
            {hoverPosition && duration > 0 && (
              <div
                className="absolute bottom-6 pointer-events-none z-50 flex flex-col items-center -translate-x-1/2 transition-opacity duration-100 select-none"
                style={{ left: `${Math.max(6, Math.min(94, hoverPosition.percent))}%` }}
              >
                <div className="bg-zinc-950/95 border border-zinc-700/80 rounded-lg p-1.5 shadow-2xl flex flex-col items-center gap-1 backdrop-blur-md">
                  {(currentEpisode?.thumbnail_url || title?.backdrop_url || title?.poster_url) ? (
                    <div className="w-36 h-20 bg-zinc-900 rounded overflow-hidden relative shadow-inner">
                      <img
                        src={resolvePosterUrl(currentEpisode?.thumbnail_url || title?.backdrop_url || title?.poster_url)}
                        alt="Preview"
                        onError={handlePosterError}
                        className="w-full h-full object-cover"
                      />
                      <div className="absolute inset-0 bg-gradient-to-t from-black/80 via-transparent to-transparent flex items-end justify-center pb-1">
                        <span className="font-mono text-[11px] font-bold text-white drop-shadow">
                          {formatTime(hoverPosition.time)}
                        </span>
                      </div>
                    </div>
                  ) : (
                    <div className="w-28 h-14 bg-zinc-900/90 rounded flex flex-col items-center justify-center border border-zinc-800">
                      <Play className="w-4 h-4 text-[#E50914] mb-0.5 fill-[#E50914]" />
                      <span className="font-mono text-xs font-bold text-white">
                        {formatTime(hoverPosition.time)}
                      </span>
                    </div>
                  )}
                  <span className="font-mono text-xs font-bold text-zinc-200">
                    {formatTime(hoverPosition.time)}
                  </span>
                </div>
                <div className="w-0 h-0 border-x-4 border-x-transparent border-t-4 border-t-zinc-700" />
              </div>
            )}

            {/* Buffer precargado */}
            <div
              className="absolute top-0 left-0 bottom-0 bg-neutral-500/50 rounded-full pointer-events-none"
              style={{ width: `${buffered}%` }}
            />
            {/* Tiempo reproducido en rojo #E50914 - estricto (currentTime / duration) * 100 o dragPercent (Punto 2) */}
            <div
              className="absolute top-0 left-0 bottom-0 bg-[#E50914] rounded-full pointer-events-none"
              style={{ width: `${isDragging ? dragPercent : (duration > 0 ? (currentTime / duration) * 100 : 0)}%` }}
            >
              <div className="absolute right-0 top-1/2 -translate-y-1/2 w-4 h-4 bg-white rounded-full shadow-md scale-0 group-hover:scale-100 transition-transform pointer-events-none" />
            </div>
          </div>

          {/* Tiempo restante / duración total al extremo derecho */}
          <div className="text-xs font-mono text-zinc-300 font-semibold whitespace-nowrap">
            <span>{formatTime(currentTime)}</span>
            <span className="mx-1 text-zinc-500">/</span>
            <span>{formatTime(duration)}</span>
          </div>
        </div>

        {/* Fila de Controles Inferiores */}
        <div className="flex items-center justify-between text-white pt-1">
          {/* LADO IZQUIERDO: Play/Pause, -10s, +10s, Volumen con slider */}
          <div className="flex items-center gap-3 md:gap-5">
            {/* Play / Pausa */}
            <button
              onClick={isPlaying ? togglePlay : handlePlayClick}
              className="text-white hover:text-[#E50914] transition-colors p-1 cursor-pointer"
              title={isPlaying ? 'Pausa (Espacio)' : 'Reproducir (Espacio)'}
              type="button"
            >
              {isPlaying ? <Pause className="w-6 h-6 md:w-7 md:h-7" /> : <Play className="w-6 h-6 md:w-7 md:h-7 fill-white" />}
            </button>

            {/* Retroceder 10s */}
            <button
              onClick={() => handleSkip(-10)}
              className="text-white hover:text-[#E50914] transition-colors p-1 cursor-pointer"
              title="Retroceder 10 segundos"
              type="button"
            >
              <RotateCcw className="w-5 h-5 md:w-6 md:h-6" />
            </button>

            {/* Adelantar 10s */}
            <button
              onClick={() => handleSkip(10)}
              className="text-white hover:text-[#E50914] transition-colors p-1 cursor-pointer"
              title="Adelantar 10 segundos"
              type="button"
            >
              <RotateCw className="w-5 h-5 md:w-6 md:h-6" />
            </button>

            {/* Control de Volumen con Slider */}
            <div className="flex items-center gap-2 group/vol">
              <button
                onClick={toggleMute}
                className="text-white hover:text-[#E50914] transition-colors p-1 cursor-pointer"
                type="button"
              >
                {isMuted || volume === 0 ? (
                  <VolumeX className="w-5 h-5 md:w-6 md:h-6" />
                ) : (
                  <Volume2 className="w-5 h-5 md:w-6 md:h-6" />
                )}
              </button>
              <input
                type="range"
                min="0"
                max="1"
                step="0.05"
                value={isMuted ? 0 : volume}
                onChange={handleVolumeChange}
                className="w-16 md:w-24 h-1 accent-[#E50914] cursor-pointer"
              />
            </div>
          </div>

          {/* CENTRO: Título de la Serie + "T[X] E[Y] - Nombre del Episodio" */}
          <div className="hidden sm:flex flex-col items-center text-center px-4 max-w-md truncate">
            <span className="font-bold text-sm md:text-base text-zinc-100 truncate">
              {title?.name}
            </span>
            {episodeLabel && (
              <span className="text-xs text-zinc-400 font-medium truncate">
                {episodeLabel}
              </span>
            )}
          </div>

          {/* LADO DERECHO: Siguiente Episodio, Selector de Capítulos, Audio y Subtítulos, Velocidad, Fullscreen */}
          <div className="flex items-center gap-2 md:gap-4">
            {/* Botón 'Siguiente Episodio' (si aplica) */}
            {nextEpisode && (
              <button
                onClick={() => handleSwitchEpisode(nextEpisode)}
                className="text-white hover:text-[#E50914] transition-colors p-1.5 cursor-pointer"
                title={`Siguiente: ${nextEpisode.title}`}
                type="button"
              >
                <SkipForward className="w-5 h-5 md:w-6 md:h-6" />
              </button>
            )}

            {/* Botón Selector de Episodios (ícono de capas/episodios) - EXCLUSIVO PARA SERIES */}
            {isSeries && allEpisodes.length > 1 && (
              <div className="relative">
                <button
                  onClick={() => {
                    setShowEpisodeDrawer(!showEpisodeDrawer);
                    setShowAudioMenu(false);
                    setShowSpeedMenu(false);
                  }}
                  className={`p-1.5 rounded transition-colors cursor-pointer ${
                    showEpisodeDrawer ? 'text-[#E50914]' : 'text-white hover:text-[#E50914]'
                  }`}
                  title="Episodios"
                  type="button"
                >
                  <Layers className="w-5 h-5 md:w-6 md:h-6" />
                </button>

                {/* Panel Flotante Oscuro con Selector de Temporada y Lista de Capítulos Estilo Netflix */}
                {showEpisodeDrawer && (
                  <div className="absolute right-0 bottom-12 w-80 sm:w-96 max-h-[28rem] flex flex-col bg-zinc-950/95 border border-zinc-800 rounded-xl shadow-2xl p-3.5 z-50 animate-fadeIn no-scrollbar backdrop-blur-md">
                    <div className="flex items-center justify-between pb-2 mb-2 border-b border-zinc-800">
                      <span className="font-bold text-xs text-zinc-200 uppercase tracking-wider flex items-center gap-1.5">
                        <Tv className="w-4 h-4 text-[#E50914]" />
                        Episodios Disponibles
                      </span>
                      <button
                        onClick={() => setShowEpisodeDrawer(false)}
                        className="text-zinc-400 hover:text-white p-1 rounded hover:bg-zinc-800"
                        type="button"
                      >
                        <X className="w-4 h-4" />
                      </button>
                    </div>

                    {/* Selector de Temporadas estilo Netflix si hay más de 1 temporada */}
                    {seasonsList.length > 1 && (
                      <div className="mb-2.5">
                        <select
                          value={selectedSeasonNumber}
                          onChange={(e) => setSelectedSeasonNumber(Number(e.target.value))}
                          className="w-full bg-zinc-900 border border-zinc-700 hover:border-zinc-500 text-white text-xs font-bold rounded-lg px-3 py-2 focus:outline-none focus:ring-1 focus:ring-[#E50914] cursor-pointer transition-colors shadow-inner"
                        >
                          {seasonsList.map((s) => (
                            <option key={s.id || s.season_number} value={s.season_number}>
                              {s.title || `Temporada ${s.season_number}`}
                            </option>
                          ))}
                        </select>
                      </div>
                    )}

                    {/* Lista Vertical de Episodios Filtrados por Temporada */}
                    <div className="space-y-1.5 overflow-y-auto max-h-72 pr-1 no-scrollbar">
                      {currentSeasonEpisodes.map((ep) => {
                        const isCurrent = currentEpisode?.id === ep.id;
                        return (
                          <div
                            key={ep.id || `${ep.season_number}-${ep.episode_number}`}
                            onClick={() => handleSwitchEpisode(ep)}
                            className={`flex items-center gap-3 p-2.5 rounded-lg cursor-pointer transition-all text-xs ${
                              isCurrent
                                ? 'bg-[#E50914]/20 border border-[#E50914]/50 text-white font-bold shadow-md'
                                : 'hover:bg-zinc-800/80 text-zinc-300'
                            }`}
                          >
                            <span className="w-11 text-center font-mono text-zinc-400 font-bold text-xs shrink-0">
                              T{ep.season_number || selectedSeasonNumber || 1}:E{ep.episode_number}
                            </span>
                            <div className="flex-1 min-w-0">
                              <p className="truncate font-medium text-white">{ep.title || `Episodio ${ep.episode_number}`}</p>
                              {ep.duration_seconds > 0 && (
                                <span className="text-[10px] text-zinc-500 font-mono">
                                  {formatTime(ep.duration_seconds)}
                                </span>
                              )}
                            </div>
                            {isCurrent && (
                              <span className="text-[10px] text-[#E50914] uppercase tracking-wider font-bold shrink-0">
                                Reproduciendo
                              </span>
                            )}
                          </div>
                        );
                      })}
                    </div>
                  </div>
                )}
              </div>
            )}

            {/* Botón de Audio y Subtítulos (ícono MessageSquare) */}
            <div className="relative">
              <button
                onClick={() => {
                  setShowAudioMenu(!showAudioMenu);
                  setShowEpisodeDrawer(false);
                  setShowSpeedMenu(false);
                }}
                className={`p-1.5 rounded transition-colors cursor-pointer ${
                  showAudioMenu ? 'text-[#E50914]' : 'text-white hover:text-[#E50914]'
                }`}
                title="Audio y Subtítulos"
                type="button"
              >
                <MessageSquare className="w-5 h-5 md:w-6 md:h-6" />
              </button>

              {/* Menú Desplegable Oscuro de Audio y Subtítulos */}
              {showAudioMenu && (
                <div className="absolute right-0 bottom-12 w-64 bg-zinc-950/95 border border-zinc-800 rounded-xl shadow-2xl p-3 z-50 text-xs animate-fadeIn space-y-3">
                  <div>
                    <h4 className="font-bold text-zinc-400 pb-1 mb-1 border-b border-zinc-800 uppercase tracking-wider text-[10px]">
                      Pistas de Audio
                    </h4>
                    <div className="space-y-1">
                      {audioTracks.map((track) => (
                        <button
                          key={track.id}
                          onClick={() => handleAudioTrackChange(track.id)}
                          className={`w-full flex items-center justify-between px-2.5 py-1.5 rounded text-left transition-colors cursor-pointer ${
                            currentAudioTrack === track.id
                              ? 'bg-[#E50914]/20 text-[#E50914] font-bold'
                              : 'text-zinc-300 hover:bg-zinc-800'
                          }`}
                          type="button"
                        >
                          <span>{track.name}</span>
                          {currentAudioTrack === track.id && <Check className="w-3.5 h-3.5" />}
                        </button>
                      ))}
                    </div>
                  </div>

                  <div>
                    <h4 className="font-bold text-zinc-400 pb-1 mb-1 border-b border-zinc-800 uppercase tracking-wider text-[10px]">
                      Subtítulos
                    </h4>
                    <div className="space-y-1">
                      <button
                        onClick={() => handleSubtitleTrackChange(-1)}
                        className={`w-full flex items-center justify-between px-2.5 py-1.5 rounded text-left transition-colors cursor-pointer ${
                          currentSubtitleTrack === -1
                            ? 'bg-[#E50914]/20 text-[#E50914] font-bold'
                            : 'text-zinc-300 hover:bg-zinc-800'
                        }`}
                        type="button"
                      >
                        <span>Desactivados</span>
                        {currentSubtitleTrack === -1 && <Check className="w-3.5 h-3.5" />}
                      </button>
                      {subtitleTracks.map((sub) => (
                        <button
                          key={sub.id}
                          onClick={() => handleSubtitleTrackChange(sub.id)}
                          className={`w-full flex items-center justify-between px-2.5 py-1.5 rounded text-left transition-colors cursor-pointer ${
                            currentSubtitleTrack === sub.id
                              ? 'bg-[#E50914]/20 text-[#E50914] font-bold'
                              : 'text-zinc-300 hover:bg-zinc-800'
                          }`}
                          type="button"
                        >
                          <span>{sub.name}</span>
                          {currentSubtitleTrack === sub.id && <Check className="w-3.5 h-3.5" />}
                        </button>
                      ))}
                    </div>
                  </div>
                </div>
              )}
            </div>

            {/* Velocidad de Reproducción (0.75x, 1x, 1.25x, 1.5x) */}
            <div className="relative">
              <button
                onClick={() => {
                  setShowSpeedMenu(!showSpeedMenu);
                  setShowEpisodeDrawer(false);
                  setShowAudioMenu(false);
                }}
                className={`p-1.5 rounded transition-colors text-xs font-mono font-bold flex items-center gap-1 cursor-pointer ${
                  showSpeedMenu ? 'text-[#E50914]' : 'text-white hover:text-[#E50914]'
                }`}
                title="Velocidad de reproducción"
                type="button"
              >
                <Gauge className="w-4 h-4 md:w-5 md:h-5" />
                <span>{playbackSpeed}x</span>
              </button>

              {showSpeedMenu && (
                <div className="absolute right-0 bottom-12 w-32 bg-zinc-950/95 border border-zinc-800 rounded-xl shadow-2xl p-1.5 z-50 text-xs animate-fadeIn">
                  <div className="px-2 py-1 font-bold text-zinc-400 border-b border-zinc-800 text-[10px] uppercase">
                    Velocidad
                  </div>
                  {speedOptions.map((speed) => (
                    <button
                      key={speed}
                      onClick={() => handleSpeedChange(speed)}
                      className={`w-full flex items-center justify-between px-2 py-1.5 rounded text-left transition-colors cursor-pointer ${
                        playbackSpeed === speed
                          ? 'text-[#E50914] font-bold bg-[#E50914]/15'
                          : 'text-zinc-300 hover:bg-zinc-800'
                      }`}
                      type="button"
                    >
                      <span>{speed === 1 ? 'Normal (1x)' : `${speed}x`}</span>
                      {playbackSpeed === speed && <Check className="w-3 h-3" />}
                    </button>
                  ))}
                </div>
              )}
            </div>

            {/* Selector de Calidad Dinámico (Punto 4) */}
            <div className="relative">
              <button
                onClick={() => {
                  setShowQualityMenu(!showQualityMenu);
                  setShowEpisodeDrawer(false);
                  setShowAudioMenu(false);
                  setShowSpeedMenu(false);
                }}
                className={`p-1.5 rounded transition-colors text-xs font-mono font-bold flex items-center gap-1 cursor-pointer ${
                  showQualityMenu ? 'text-[#E50914]' : 'text-white hover:text-[#E50914]'
                }`}
                title="Calidad de reproducción"
                type="button"
              >
                <Settings className="w-4 h-4 md:w-5 md:h-5" />
                <span className="hidden sm:inline">
                  {(playbackMode === 'hls' || playbackMode === 'drm')
                    ? (selectedQuality === -1 ? (activeResolution ? `Auto (${activeResolution})` : 'Auto') : (qualityLevels.find(q => q.id === selectedQuality)?.label || 'Auto'))
                    : (activeResolution || 'HD')}
                </span>
              </button>

              {showQualityMenu && (
                <div className="absolute right-0 bottom-12 w-48 bg-zinc-950/95 border border-zinc-800 rounded-xl shadow-2xl p-2 z-50 text-xs animate-fadeIn space-y-1">
                  <div className="px-2 py-1 font-bold text-zinc-400 border-b border-zinc-800 text-[10px] uppercase">
                    Calidad de Video
                  </div>

                  {(playbackMode === 'hls' || playbackMode === 'drm') ? (
                    <>
                      <button
                        onClick={() => handleQualityChange(-1)}
                        className={`w-full flex items-center justify-between px-2.5 py-1.5 rounded text-left transition-colors cursor-pointer ${
                          selectedQuality === -1
                            ? 'text-[#E50914] font-bold bg-[#E50914]/15'
                            : 'text-zinc-300 hover:bg-zinc-800'
                        }`}
                        type="button"
                      >
                        <span>Auto {activeResolution ? `(${activeResolution})` : ''}</span>
                        {selectedQuality === -1 && <Check className="w-3.5 h-3.5" />}
                      </button>
                      {qualityLevels.map((lvl) => (
                        <button
                          key={lvl.id}
                          onClick={() => handleQualityChange(lvl.id)}
                          className={`w-full flex items-center justify-between px-2.5 py-1.5 rounded text-left transition-colors cursor-pointer ${
                            selectedQuality === lvl.id
                              ? 'text-[#E50914] font-bold bg-[#E50914]/15'
                              : 'text-zinc-300 hover:bg-zinc-800'
                          }`}
                          type="button"
                        >
                          <span>{lvl.label}</span>
                          {selectedQuality === lvl.id && <Check className="w-3.5 h-3.5" />}
                        </button>
                      ))}
                    </>
                  ) : (
                    <div className="px-2.5 py-2 text-zinc-300">
                      <p className="text-zinc-400 text-[10px] mb-1">DirectPlay Nativo</p>
                      <div className="flex items-center justify-between text-[#E50914] font-bold">
                        <span>{activeResolution || 'HD Directo'}</span>
                        <Check className="w-3.5 h-3.5" />
                      </div>
                    </div>
                  )}
                </div>
              )}
            </div>

            {/* Pantalla Completa */}
            <button
              onClick={toggleFullscreen}
              className="text-white hover:text-[#E50914] transition-colors p-1.5 cursor-pointer"
              title="Pantalla completa (F)"
              type="button"
            >
              {isFullscreen ? <Minimize className="w-5 h-5 md:w-6 md:h-6" /> : <Maximize className="w-5 h-5 md:w-6 md:h-6" />}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
};

export default VideoPlayer;
